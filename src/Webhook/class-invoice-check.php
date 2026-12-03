<?php
/**
 * Whether an invoice, as the payment server's API reports it, pays one of this plugin's payments.
 *
 * @package coinsnap-core
 */

declare(strict_types=1);

namespace CoinsnapCore\Webhook;

use CoinsnapCore\Database\PaymentTable;
use CoinsnapCore\PluginInstance;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class InvoiceCheck {

    /** An unpaid invoice's amount record is kept this long, whatever purge()'s $days. */
    public const UNPAID_KEEP_DAYS = 365;

    /** record() keeps the index at most this long; past it, the oldest entries are dropped from the index ... */
    public const INDEX_MAX = 5000;

    /** ... until this many remain. Their records stay (not cleaned up any more, as in 1.2.0). */
    public const INDEX_KEEP = 4000;

    private const INDEX_BATCH  = 1000;
    private const LEGACY_BATCH = 500;
    private const STATUS_CHUNK = 200;

    /**
     * Settled, not marked paid by hand in BTCPay, and created through this plugin (it has a payment row).
     *
     * @param PluginInstance $instance   Plugin config.
     * @param string         $invoice_id Invoice id.
     * @param array          $invoice    Invoice as returned by the API.
     * @param bool           $is_btcpay  Whether the invoice comes from BTCPay Server.
     */
    public static function is_paid( PluginInstance $instance, string $invoice_id, array $invoice, bool $is_btcpay ): bool {
        if ( 'Settled' !== ( $invoice['status'] ?? '' ) ) {
            return false;
        }
        if ( $is_btcpay && 'Marked' === ( $invoice['additionalStatus'] ?? '' ) ) {
            return false;
        }
        if ( ! self::created_here( $instance, $invoice_id ) ) {
            return false;
        }
        $expected = get_option( self::record_key( $instance, $invoice_id ) );
        if ( ! is_array( $expected ) ) {
            // No record: only invoices open at the upgrade to 1.1.0, for one day after it.
            $since = (int) get_option( 'coinsnap_core_records_since', 0 );
            return $since > 0 && time() - $since < DAY_IN_SECONDS;
        }
        $paid = $is_btcpay ? ( $invoice['amount'] ?? null ) : ( $invoice['invoiceAmount'] ?? $invoice['fiatAmount'] ?? null );
        return self::same_amount( $paid, (string) ( $invoice['currency'] ?? '' ), (string) ( $expected['amount'] ?? '' ), (string) ( $expected['currency'] ?? '' ) );
    }

    /**
     * Remember the amount and currency an invoice was created for, for this plugin only.
     *
     * The record is [ 'amount', 'currency', 't' => time() ]; the invoice id also goes into this plugin's
     * index (not autoloaded) so purge() can find it. The record is written first: two calls at the same
     * moment may lose an index entry, which only leaves that record in place.
     *
     * The index is bounded even when nothing calls purge(): when it would exceed INDEX_MAX entries, the
     * oldest (lowest time) are dropped from the index only, until INDEX_KEEP remain. Their records stay
     * and still answer is_paid(); they are just not cleaned up any more.
     */
    public static function record( PluginInstance $instance, string $invoice_id, string $amount, string $currency ): void {
        $now = time();
        // An option, not a transient: an object cache may evict transients, and a missing record refuses the payment.
        update_option( self::record_key( $instance, $invoice_id ), array( 'amount' => $amount, 'currency' => $currency, 't' => $now ), false );
        $index = self::index( $instance );
        if ( ! isset( $index[ $invoice_id ] ) && count( $index ) >= self::INDEX_MAX ) {
            asort( $index, SORT_NUMERIC );
            $index = array_slice( $index, -self::INDEX_KEEP, null, true ); // Keys (also numeric ids) kept.
        }
        $index[ $invoice_id ] = $now;
        update_option( self::index_key( $instance ), $index, false );
    }

    /**
     * Delete this plugin's old amount records. Small enough to run inside an admin request: at most
     * 1000 index entries and 500 payment-table rows per run.
     *
     * Indexed records (written since core 1.3.0), oldest first: a record older than $days is deleted,
     * unless the invoice's row in the payment table is 'unpaid': then it is kept until it is
     * UNPAID_KEEP_DAYS old, whatever $days is. A plugin without a payment table has no status to read:
     * its records are deleted at $days, unpaid or not. The record's own 't' decides; the time in the index
     * only chooses what to look at, so a lost or wrong index entry never deletes a record that should stay.
     * Entries record() dropped from a full index (see INDEX_MAX) are not looked at: their records stay.
     *
     * Records written before the index existed (core 1.1.x/1.2.0, no 't') are found once, by walking the
     * plugin's payment table 500 rows per run (cursor option coinsnap_core_inv_legacy_<md5(option_key)>);
     * a record is deleted when its row is not 'unpaid' and was created more than $days ago. Rows still
     * unpaid or younger at that time keep their record until delete_all(). A plugin without a payment
     * table keeps its records from before the index: their ids are unknown.
     * Another plugin's records are never touched: the key includes the option_key.
     *
     * A database error (wpdb sets last_error and returns an empty result, it does not throw) is "unknown",
     * never "no table" or "not unpaid": the run stops there, deletes nothing further, leaves the scan
     * cursor where it was and writes back only the index work done before the error. The next run retries.
     *
     * @param PluginInstance $instance Plugin config.
     * @param int            $days     Minimum age in days, at least 1.
     * @return int How many records were deleted.
     */
    public static function purge( PluginInstance $instance, int $days = 90 ): int {
        $cutoff = time() - max( 1, $days ) * DAY_IN_SECONDS;
        $table  = self::table( $instance );
        if ( false === $table ) {
            return 0;
        }
        $index   = self::index( $instance );
        $failed  = false;
        $deleted = self::purge_indexed( $instance, $table, $index, $cutoff, $failed );
        if ( ! $failed ) {
            $deleted += self::purge_legacy( $instance, $table, $index, $cutoff );
        }
        if ( self::index( $instance ) !== $index ) {
            update_option( self::index_key( $instance ), $index, false );
        }
        return $deleted;
    }

    /**
     * Delete every amount record of this plugin, its index and its scan cursor, for uninstall.php.
     * Records written before the index existed are found through every row of the payment table; a
     * plugin without one keeps those. When the database reports an error while looking for the table or
     * reading it, only the indexed records are deleted and the scan cursor is kept, so it is not taken as done.
     *
     * @param PluginInstance $instance Plugin config.
     * @return int How many records were deleted.
     */
    public static function delete_all( PluginInstance $instance ): int {
        $table   = self::table( $instance );
        $ids     = array_keys( self::index( $instance ) );
        $deleted = 0;
        $walked  = false !== $table;
        if ( is_string( $table ) ) {
            $rows   = self::invoice_ids( $table, '' );
            $walked = null !== $rows;
            $ids    = array_merge( $ids, $rows ?? array() );
        }
        foreach ( array_unique( array_map( 'strval', $ids ) ) as $invoice_id ) {
            $key = self::record_key( $instance, $invoice_id );
            if ( false !== get_option( $key ) ) {
                delete_option( $key );
                ++$deleted;
            }
        }
        delete_option( self::index_key( $instance ) );
        if ( $walked ) {
            delete_option( self::cursor_key( $instance ) );
        }
        return $deleted;
    }

    /**
     * The oldest INDEX_BATCH index entries older than $cutoff, STATUS_CHUNK at a time; $index loses the
     * entries deleted. A status lookup that fails sets $failed and ends the run before that chunk.
     */
    private static function purge_indexed( PluginInstance $instance, ?string $table, array &$index, int $cutoff, bool &$failed ): int {
        $old = array_filter(
            $index,
            function ( $t ) use ( $cutoff ) {
                return (int) $t < $cutoff;
            }
        );
        asort( $old );
        $ids       = array_map( 'strval', array_keys( array_slice( $old, 0, self::INDEX_BATCH, true ) ) );
        $keep_open = time() - self::UNPAID_KEEP_DAYS * DAY_IN_SECONDS;
        $deleted   = 0;
        foreach ( array_chunk( $ids, self::STATUS_CHUNK ) as $chunk ) {
            $open = null === $table ? array() : self::unpaid_among( $table, $chunk );
            if ( null === $open ) {
                $failed = true; // Unknown which are unpaid: none of this chunk or later is deleted.
                break;
            }
            foreach ( $chunk as $invoice_id ) {
                $record = get_option( self::record_key( $instance, $invoice_id ) );
                if ( ! is_array( $record ) ) {
                    unset( $index[ $invoice_id ] );
                    continue;
                }
                $t = self::created_at( $record );
                if ( $t >= $cutoff ) {
                    $index[ $invoice_id ] = $t;
                    continue;
                }
                if ( isset( $open[ $invoice_id ] ) && $t >= $keep_open ) {
                    // Look again when it is UNPAID_KEEP_DAYS old, so open invoices never crowd out the batch.
                    $index[ $invoice_id ] = $t + ( $cutoff - $keep_open );
                    continue;
                }
                delete_option( self::record_key( $instance, $invoice_id ) );
                unset( $index[ $invoice_id ] );
                ++$deleted;
            }
        }
        return $deleted;
    }

    /** One batch of the one-time walk over the payment table for records written before the index. */
    private static function purge_legacy( PluginInstance $instance, ?string $table, array $index, int $cutoff ): int {
        global $wpdb;
        $cursor = get_option( self::cursor_key( $instance ), 0 );
        if ( 'done' === $cursor ) {
            return 0;
        }
        if ( null === $table ) {
            update_option( self::cursor_key( $instance ), 'done', false );
            return 0;
        }
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- table name comes from the plugin config.
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, payment_invoice_id, payment_status, created_at FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d", (int) $cursor, self::LEGACY_BATCH ), ARRAY_A );
        if ( ! is_array( $rows ) || self::db_error() ) {
            return 0; // Not read (an error gives an empty result, not the end of the table): try again next time, never mark it done.
        }
        $old     = gmdate( 'Y-m-d H:i:s', $cutoff );
        $deleted = 0;
        foreach ( $rows as $row ) {
            $cursor     = max( (int) $cursor, (int) $row['id'] );
            $invoice_id = (string) $row['payment_invoice_id'];
            if ( 'unpaid' === $row['payment_status'] || (string) $row['created_at'] >= $old || isset( $index[ $invoice_id ] ) ) {
                continue;
            }
            $record = get_option( self::record_key( $instance, $invoice_id ) );
            if ( ! is_array( $record ) || ( isset( $record['t'] ) && (int) $record['t'] >= $cutoff ) ) {
                continue;
            }
            delete_option( self::record_key( $instance, $invoice_id ) );
            ++$deleted;
        }
        update_option( self::cursor_key( $instance ), count( $rows ) < self::LEGACY_BATCH ? 'done' : $cursor, false );
        return $deleted;
    }

    /** @return array<string, int>|null the ids among $ids (at most STATUS_CHUNK) whose row is 'unpaid', as keys; null on a database error. */
    private static function unpaid_among( string $table, array $ids ): ?array {
        $in   = implode( ', ', array_fill( 0, count( $ids ), '%s' ) );
        $open = self::invoice_ids( $table, "WHERE payment_status = %s AND payment_invoice_id IN ({$in})", 'unpaid', ...$ids );
        return null === $open ? null : array_flip( $open );
    }

    // Keyed by plugin as well, so another Coinsnap plugin on the same site and store never counts this plugin's invoices as its own (6.4).
    private static function record_key( PluginInstance $instance, string $invoice_id ): string {
        return 'coinsnap_core_inv_' . md5( $instance->option_key() . '|' . $invoice_id );
    }

    private static function index_key( PluginInstance $instance ): string {
        return 'coinsnap_core_inv_index_' . md5( $instance->option_key() );
    }

    private static function cursor_key( PluginInstance $instance ): string {
        return 'coinsnap_core_inv_legacy_' . md5( $instance->option_key() );
    }

    /** @return array<string, int> invoice id => time recorded (later for an open invoice already looked at). */
    private static function index( PluginInstance $instance ): array {
        $index = get_option( self::index_key( $instance ), array() );
        return is_array( $index ) ? $index : array();
    }

    private static function created_at( array $record ): int {
        return isset( $record['t'] ) ? (int) $record['t'] : (int) get_option( 'coinsnap_core_records_since', 0 );
    }

    /**
     * The plugin's payment table, null when it has none, false when the database reported an error.
     *
     * @return string|null|false
     */
    private static function table( PluginInstance $instance ) {
        global $wpdb;
        $table            = PaymentTable::table_name( $instance, $wpdb );
        $wpdb->last_error = '';
        $found            = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        if ( self::db_error() ) {
            return false;
        }
        return $found === $table ? $table : null;
    }

    /** @return string[]|null payment_invoice_id of the rows matching $where (with placeholders for $values); null on a database error. */
    private static function invoice_ids( string $table, string $where, string ...$values ): ?array {
        global $wpdb;
        $sql              = trim( "SELECT payment_invoice_id FROM {$table} {$where}" );
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- table name comes from the plugin config, values are prepared.
        $ids = $wpdb->get_col( $values ? $wpdb->prepare( $sql, ...$values ) : $sql );
        if ( ! is_array( $ids ) || self::db_error() ) {
            return null;
        }
        return array_map( 'strval', $ids );
    }

    /** Whether the last wpdb query failed: wpdb then returns null or an empty result instead of throwing. Cleared before each read. */
    private static function db_error(): bool {
        global $wpdb;
        return '' !== (string) ( $wpdb->last_error ?? '' );
    }

    private static function same_amount( $paid, string $paid_currency, string $expected, string $expected_currency ): bool {
        $paid_units     = self::to_minor_units( $paid );
        $expected_units = self::to_minor_units( $expected );
        if ( null === $paid_units || null === $expected_units || $expected_units <= 0 ) {
            return false;
        }
        if ( strtoupper( $paid_currency ) !== strtoupper( $expected_currency ) ) {
            return false;
        }
        // One unit of the 8th decimal for BTC, a cent otherwise.
        $tolerance = 'BTC' === strtoupper( $expected_currency ) ? 1 : 1000000;
        return abs( $paid_units - $expected_units ) <= $tolerance;
    }

    /**
     * Amount as an integer of 10^-8 units, parsed from the decimal string so it is never compared as a float.
     */
    public static function to_minor_units( $value ): ?int {
        if ( is_int( $value ) || is_float( $value ) ) {
            $value = number_format( (float) $value, 8, '.', '' );
        }
        if ( ! is_string( $value ) || ! preg_match( '/^(\d+)(?:\.(\d+))?$/', trim( $value ), $match ) ) {
            return null;
        }
        $fraction = str_pad( $match[2] ?? '', 9, '0' );
        return (int) $match[1] * 100000000 + (int) substr( $fraction, 0, 8 ) + ( (int) $fraction[8] >= 5 ? 1 : 0 );
    }

    /**
     * An invoice with no payment row was not created by this plugin. Plugins that keep no table rely on the amount record.
     */
    public static function created_here( PluginInstance $instance, string $invoice_id ): bool {
        global $wpdb;
        $table = PaymentTable::table_name( $instance, $wpdb );
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
            return true;
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from the plugin config.
        return null !== $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE payment_invoice_id = %s", $invoice_id ) );
    }
}
