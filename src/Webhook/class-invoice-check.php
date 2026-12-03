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
     */
    public static function record( PluginInstance $instance, string $invoice_id, string $amount, string $currency ): void {
        $now = time();
        // An option, not a transient: an object cache may evict transients, and a missing record refuses the payment.
        update_option( self::record_key( $instance, $invoice_id ), array( 'amount' => $amount, 'currency' => $currency, 't' => $now ), false );
        $index                = self::index( $instance );
        $index[ $invoice_id ] = $now;
        update_option( self::index_key( $instance ), $index, false );
    }

    /**
     * Delete this plugin's amount records older than $days, except where the invoice's row in the
     * plugin's payment table is 'unpaid' (an open invoice keeps its record, whatever its age).
     *
     * A record's age is its 't'; a record without 't' (written by core 1.1.x/1.2.0) counts as created at
     * coinsnap_core_records_since. Records are found through the index and, when the plugin has a
     * payment table, through the table's rows that are not 'unpaid' and were created more than $days
     * ago (this finds the records written before the index existed). A plugin without a payment table
     * decides by age alone, and its records written before the index existed stay: their ids are unknown.
     * Another plugin's records are never touched: the key includes the option_key.
     *
     * @param PluginInstance $instance Plugin config.
     * @param int            $days     Minimum age in days, at least 1.
     * @return int How many records were deleted.
     */
    public static function purge( PluginInstance $instance, int $days = 90 ): int {
        $cutoff  = time() - max( 1, $days ) * DAY_IN_SECONDS;
        $table   = self::table( $instance );
        $open    = null === $table ? array() : array_flip( self::invoice_ids( $table, 'WHERE payment_status = %s', 'unpaid' ) );
        $index   = self::index( $instance );
        $ids     = array_keys( $index );
        $deleted = 0;
        if ( null !== $table ) {
            $ids = array_merge( $ids, self::invoice_ids( $table, 'WHERE payment_status <> %s AND created_at < %s', 'unpaid', gmdate( 'Y-m-d H:i:s', $cutoff ) ) );
        }
        foreach ( array_unique( array_map( 'strval', $ids ) ) as $invoice_id ) {
            $record = get_option( self::record_key( $instance, $invoice_id ) );
            if ( ! is_array( $record ) ) {
                unset( $index[ $invoice_id ] );
                continue;
            }
            if ( isset( $open[ $invoice_id ] ) || self::created_at( $record ) >= $cutoff ) {
                continue;
            }
            delete_option( self::record_key( $instance, $invoice_id ) );
            unset( $index[ $invoice_id ] );
            ++$deleted;
        }
        if ( self::index( $instance ) !== $index ) {
            update_option( self::index_key( $instance ), $index, false );
        }
        return $deleted;
    }

    /**
     * Delete every amount record of this plugin and its index, for uninstall.php. Records written before
     * the index existed are found through the payment table; a plugin without one keeps those.
     *
     * @param PluginInstance $instance Plugin config.
     * @return int How many records were deleted.
     */
    public static function delete_all( PluginInstance $instance ): int {
        $table   = self::table( $instance );
        $ids     = array_keys( self::index( $instance ) );
        $deleted = 0;
        if ( null !== $table ) {
            $ids = array_merge( $ids, self::invoice_ids( $table, '' ) );
        }
        foreach ( array_unique( array_map( 'strval', $ids ) ) as $invoice_id ) {
            $key = self::record_key( $instance, $invoice_id );
            if ( false !== get_option( $key ) ) {
                delete_option( $key );
                ++$deleted;
            }
        }
        delete_option( self::index_key( $instance ) );
        return $deleted;
    }

    // Keyed by plugin as well, so another Coinsnap plugin on the same site and store never counts this plugin's invoices as its own (6.4).
    private static function record_key( PluginInstance $instance, string $invoice_id ): string {
        return 'coinsnap_core_inv_' . md5( $instance->option_key() . '|' . $invoice_id );
    }

    private static function index_key( PluginInstance $instance ): string {
        return 'coinsnap_core_inv_index_' . md5( $instance->option_key() );
    }

    /** @return array<string, int> invoice id => time recorded. */
    private static function index( PluginInstance $instance ): array {
        $index = get_option( self::index_key( $instance ), array() );
        return is_array( $index ) ? $index : array();
    }

    private static function created_at( array $record ): int {
        return isset( $record['t'] ) ? (int) $record['t'] : (int) get_option( 'coinsnap_core_records_since', 0 );
    }

    /** The plugin's payment table, or null when it has none. */
    private static function table( PluginInstance $instance ): ?string {
        global $wpdb;
        $table = PaymentTable::table_name( $instance, $wpdb );
        return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ? $table : null;
    }

    /** @return string[] payment_invoice_id of the rows matching $where (with placeholders for $values). */
    private static function invoice_ids( string $table, string $where, string ...$values ): array {
        global $wpdb;
        $sql = trim( "SELECT payment_invoice_id FROM {$table} {$where}" );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- table name comes from the plugin config, values are prepared.
        $ids = $wpdb->get_col( $values ? $wpdb->prepare( $sql, ...$values ) : $sql );
        return is_array( $ids ) ? array_map( 'strval', $ids ) : array();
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
