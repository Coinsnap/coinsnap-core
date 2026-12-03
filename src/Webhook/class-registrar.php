<?php
/**
 * Webhook registration: creates or updates this plugin's webhook at the payment provider and keeps its secret.
 *
 * @package coinsnap-core
 */

declare(strict_types=1);

namespace CoinsnapCore\Webhook;

use CoinsnapCore\PluginInstance;
use CoinsnapCore\CoinsnapConstants;
use CoinsnapCore\Admin\SettingsPage;
use CoinsnapCore\Util\Logger;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the webhook of one consuming plugin for the provider chosen in its settings.
 *
 * Registering replaces the webhook secret. Call ensure() only on a request by a user with the
 * manage_options capability (after checking the nonce), or from cron/CLI code that decided so itself:
 * this class does not check the capability.
 *
 * The record is kept in the option $instance->webhook_key() (not autoloaded):
 *     [ 'coinsnap' | 'btcpay' => [ 'id' => string, 'secret' => string, 'url' => string, 'store_id' => string ] ]
 * Records written before store_id existed keep working.
 */
class Registrar {

	public const NOT_CONFIGURED  = 'not configured';
	public const API_UNAVAILABLE = 'API unavailable';
	public const REFUSED         = 'refused';

	/** Coinsnap's answer to the webhook list of a store without webhooks (guide 6.15). */
	private const NO_WEBHOOKS = 'No webhooks found.';

	/** Longest provider message passed on to the admin. */
	private const MAX_REASON = 200;

	/**
	 * Make sure the provider has this plugin's webhook with a secret the site knows.
	 *
	 * Reads the provider's webhook list. When a webhook for url() is there and the saved record names it
	 * (same id, same store, a secret), nothing changes unless $force. A record without store_id (written
	 * before store_id existed) that names it also matches: the store, and the url if empty, are added to
	 * the record without any API write, and the secret is kept. Otherwise that webhook is updated
	 * (PUT), or one is created (POST), with a new secret, and the record is saved. When no webhook has
	 * url() but the record's own webhook is listed under an older URL of this plugin's route (permalinks
	 * or ngrok_url changed), that webhook is moved to url() with a PUT instead of creating a second one.
	 * A list that can't be read never leads to a create or update. Nothing is ever deleted.
	 *
	 * @param PluginInstance $instance Plugin config.
	 * @param bool           $force    Replace the secret even when everything matches.
	 * @return array { ok: bool, changed: bool, reason: string, status: int } reason is '' on success, else
	 *               the provider's message (plain text, at most 200 characters), 'not configured',
	 *               'API unavailable' or 'refused'. A reply that contains the secret, the saved secret
	 *               or the API key gives 'refused'. status is the HTTP status of the answer that refused or
	 *               could not be read, 0 for a network error or when nothing was refused.
	 *               After the webhook, whatever the outcome, old amount records are removed with
	 *               InvoiceCheck::purge() at most once a day; that never changes the result.
	 */
	public static function ensure( PluginInstance $instance, bool $force = false ): array {
		$result = self::ensure_webhook( $instance, $force );
		self::purge_daily( $instance );
		return $result;
	}

	/** Runs InvoiceCheck::purge() once a day per plugin; a failure there stays there. */
	private static function purge_daily( PluginInstance $instance ): void {
		$key = $instance->get( 'menu_slug' ) . '_inv_purged';
		if ( false !== get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, DAY_IN_SECONDS );
		try {
			InvoiceCheck::purge( $instance );
		} catch ( \Throwable $e ) {
			unset( $e ); // Old records stay until the next day; the webhook result is not affected.
		}
	}

	private static function ensure_webhook( PluginInstance $instance, bool $force ): array {
		$cfg = self::config( $instance );
		if ( ! self::is_configured( $cfg ) ) {
			return self::fail( $instance, self::NOT_CONFIGURED );
		}
		$url = self::url( $instance, $cfg['provider'] );

		$record = self::record( $instance, $cfg['provider'] );
		$answer = self::api( $cfg, 'GET', '' );
		$list   = self::list_from( $cfg['provider'], $answer );
		if ( null === $list ) {
			// An API error is never "no webhook": create nothing, keep the record.
			self::log( $instance, 'error', 'webhook list failed', $answer, self::message( $answer['body'], self::known_secrets( $cfg, $record ) ) );
			return self::fail( $instance, self::API_UNAVAILABLE, $answer['code'] );
		}

		$existing = self::find( $list, $url, $record );
		if ( '' !== $existing && ! $force && self::record_matches( $record, $existing, $cfg['store_id'] ) ) {
			if ( ! isset( $record['store_id'] ) || '' === $record['store_id'] ) {
				self::bind_old_record( $instance, $cfg, $url, $record );
			}
			delete_transient( self::error_key( $instance ) );
			return array( 'ok' => true, 'changed' => false, 'reason' => '', 'status' => 0 );
		}
		if ( '' === $existing ) {
			$existing = self::moved_webhook( $list, $record, $cfg['store_id'], '/' . $instance->rest_namespace() . '/webhook/' . $cfg['provider'] );
		}
		return self::register( $instance, $cfg, $url, $existing, $record );
	}

	/**
	 * The URL the provider sends this plugin's webhooks to: rest_url() of the plugin's namespace,
	 * with the home address replaced by the ngrok_url setting when one is saved.
	 *
	 * @param PluginInstance $instance Plugin config.
	 * @param string         $provider 'coinsnap' or 'btcpay'.
	 * @return string
	 */
	public static function url( PluginInstance $instance, string $provider ): string {
		$url   = (string) rest_url( $instance->rest_namespace() . '/webhook/' . $provider );
		$s     = SettingsPage::get_settings_for( $instance );
		$ngrok = isset( $s['ngrok_url'] ) && is_string( $s['ngrok_url'] ) ? rtrim( trim( $s['ngrok_url'] ), '/' ) : '';
		$home  = rtrim( (string) home_url( '/' ), '/' );
		if ( '' !== $ngrok && 0 === strpos( $url, $home ) ) {
			$url = $ngrok . substr( $url, strlen( $home ) );
		}
		return $url;
	}

	/**
	 * Why the last ensure() failed, kept for a day; '' after a success.
	 *
	 * @param PluginInstance $instance Plugin config.
	 * @return string Plain text, for the admin only.
	 */
	public static function last_error( PluginInstance $instance ): string {
		$reason = get_transient( self::error_key( $instance ) );
		return is_string( $reason ) ? $reason : '';
	}

	/**
	 * Whether a webhook secret is saved for the chosen provider and belongs to the store in the settings
	 * (or names no store, as records written before store_id existed).
	 *
	 * @param PluginInstance $instance Plugin config.
	 * @return bool
	 */
	public static function is_connected( PluginInstance $instance ): bool {
		$cfg    = self::config( $instance );
		$record = self::record( $instance, $cfg['provider'] );
		if ( ! isset( $record['secret'] ) || ! is_string( $record['secret'] ) || '' === $record['secret'] ) {
			return false;
		}
		$bound = isset( $record['store_id'] ) && is_string( $record['store_id'] ) ? $record['store_id'] : '';
		return '' === $bound || $bound === $cfg['store_id'];
	}

	/**
	 * Whether a webhook list answer is Coinsnap's reply for a store without webhooks:
	 * exactly HTTP 400 with {"message":"No webhooks found."} (guide 6.15).
	 *
	 * @internal Shared with the providers' check_webhook().
	 * @param int    $code HTTP status.
	 * @param string $body Raw response body.
	 * @return bool
	 */
	public static function is_no_webhooks_reply( int $code, string $body ): bool {
		$decoded = json_decode( $body, true );
		return 400 === $code && is_array( $decoded ) && isset( $decoded['message'] ) && self::NO_WEBHOOKS === $decoded['message'];
	}

	/**
	 * The webhooks in a list answer, or null when the body is not a readable list: a JSON array
	 * (`{}` decodes to an empty array too, but is an object) whose every element has a string id and url.
	 *
	 * @internal Shared with the providers' check_webhook().
	 * @param string $body Raw response body.
	 * @return array|null
	 */
	public static function readable_list( string $body ): ?array {
		$list = json_decode( $body, true );
		if ( ! is_array( $list ) || '[' !== substr( ltrim( $body ), 0, 1 ) ) {
			return null;
		}
		foreach ( $list as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['id'], $item['url'] ) || ! is_string( $item['id'] ) || ! is_string( $item['url'] ) ) {
				return null;
			}
		}
		return $list;
	}

	/**
	 * Create (POST) or update (PUT) the webhook with a new secret, and save the record.
	 */
	private static function register( PluginInstance $instance, array $cfg, string $url, string $existing, array $record ): array {
		$secret = bin2hex( random_bytes( 32 ) );
		$body   = self::webhook_body( $instance, $cfg['provider'], $url, $secret );
		$answer = ( '' !== $existing )
			? self::api( $cfg, 'PUT', '/' . rawurlencode( $existing ), $body )
			: self::api( $cfg, 'POST', '', $body );

		$reply = json_decode( $answer['body'], true );
		$id    = $existing;
		if ( '' === $id && is_array( $reply ) && isset( $reply['id'] ) && ( is_string( $reply['id'] ) || is_int( $reply['id'] ) ) ) {
			$id = (string) $reply['id'];
		}
		if ( $answer['code'] < 200 || $answer['code'] >= 300 || '' === $id ) {
			$reason = self::reason( $answer, array_merge( array( $secret ), self::known_secrets( $cfg, $record ) ) );
			self::log( $instance, 'error', ( '' !== $existing ? 'webhook update failed' : 'webhook create failed' ), $answer, $reason );
			return self::fail( $instance, $reason, $answer['code'] );
		}

		// The secret the provider will sign with: the one in the reply when it carries one, else the one sent.
		if ( is_array( $reply ) && isset( $reply['secret'] ) && is_string( $reply['secret'] ) && '' !== $reply['secret'] ) {
			$secret = $reply['secret'];
		}
		self::save_record(
			$instance,
			$cfg['provider'],
			array(
				'id'       => $id,
				'secret'   => $secret,
				'url'      => $url,
				'store_id' => $cfg['store_id'],
			)
		);
		delete_transient( self::error_key( $instance ) );
		self::log( $instance, 'info', ( '' !== $existing ? 'webhook updated' : 'webhook created' ), $answer );
		return array( 'ok' => true, 'changed' => true, 'reason' => '', 'status' => 0 );
	}

	/**
	 * Provider, API base, key and store from the plugin's settings.
	 *
	 * @return array { provider: string, base: string, api_key: string, store_id: string }
	 */
	private static function config( PluginInstance $instance ): array {
		$s = SettingsPage::get_settings_for( $instance );
		if ( 'btcpay' === $s['payment_provider'] ) {
			return array(
				'provider' => 'btcpay',
				'base'     => rtrim( self::str( $s['btcpay_host'] ), '/' ),
				'api_key'  => self::str( $s['btcpay_api_key'] ),
				'store_id' => self::str( $s['btcpay_store_id'] ),
			);
		}
		$base = self::str( $s['coinsnap_api_base'] );
		return array(
			'provider' => 'coinsnap',
			'base'     => rtrim( '' !== $base ? $base : CoinsnapConstants::DEFAULT_API_BASE, '/' ),
			'api_key'  => self::str( $s['coinsnap_api_key'] ),
			'store_id' => self::str( $s['coinsnap_store_id'] ),
		);
	}

	private static function is_configured( array $cfg ): bool {
		return '' !== $cfg['base'] && '' !== $cfg['api_key'] && '' !== $cfg['store_id'];
	}

	private static function str( $value ): string {
		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * Call the store's webhooks endpoint.
	 *
	 * @return array { code: int, body: string } code 0 = network error.
	 */
	private static function api( array $cfg, string $method, string $path, ?array $body = null ): array {
		$endpoint = ( 'btcpay' === $cfg['provider'] ) ? CoinsnapConstants::BTCPAY_WEBHOOKS : CoinsnapConstants::COINSNAP_WEBHOOKS_V1;
		$headers  = array(
			'Authorization' => 'token ' . $cfg['api_key'],
			'Content-Type'  => 'application/json',
			'accept'        => 'application/json',
		);
		if ( 'coinsnap' === $cfg['provider'] ) {
			$headers['X-Api-Key'] = $cfg['api_key'];
		}
		$args = array(
			'method'  => $method,
			'headers' => $headers,
			'timeout' => 20,
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$res = wp_remote_request( $cfg['base'] . sprintf( $endpoint, rawurlencode( $cfg['store_id'] ) ) . $path, $args );
		if ( is_wp_error( $res ) ) {
			return array( 'code' => 0, 'body' => '' );
		}
		return array(
			'code' => (int) wp_remote_retrieve_response_code( $res ),
			'body' => (string) wp_remote_retrieve_body( $res ),
		);
	}

	/**
	 * The webhooks in a list answer; [] for Coinsnap's "No webhooks found." reply; null when unreadable.
	 */
	private static function list_from( string $provider, array $answer ): ?array {
		if ( 'coinsnap' === $provider && self::is_no_webhooks_reply( $answer['code'], $answer['body'] ) ) {
			return array();
		}
		if ( $answer['code'] < 200 || $answer['code'] >= 300 ) {
			return null;
		}
		return self::readable_list( $answer['body'] );
	}

	/**
	 * Id of the webhook with exactly our URL ('' if none); the record's own webhook when there are several.
	 */
	private static function find( array $list, string $url, array $record ): string {
		$found = '';
		foreach ( $list as $webhook ) {
			if ( $webhook['url'] !== $url || '' === $webhook['id'] ) {
				continue;
			}
			if ( isset( $record['id'] ) && $record['id'] === $webhook['id'] ) {
				return $webhook['id'];
			}
			if ( '' === $found ) {
				$found = $webhook['id'];
			}
		}
		return $found;
	}

	/**
	 * The record's own webhook when it is listed under another URL of this plugin's route (the site's URL
	 * changed), for this store or for no store; '' otherwise. Another plugin's webhook is never taken.
	 */
	private static function moved_webhook( array $list, array $record, string $store_id, string $route ): string {
		$id    = ( isset( $record['id'] ) && is_string( $record['id'] ) ) ? $record['id'] : '';
		$bound = $record['store_id'] ?? '';
		if ( '' === $id || ( '' !== $bound && $bound !== $store_id ) ) {
			return '';
		}
		foreach ( $list as $webhook ) {
			$listed = rtrim( $webhook['url'], '/' );
			if ( $webhook['id'] === $id && substr( $listed, -strlen( $route ) ) === $route ) {
				return $id;
			}
		}
		return '';
	}

	private static function record( PluginInstance $instance, string $provider ): array {
		$all = get_option( $instance->webhook_key() );
		return ( is_array( $all ) && isset( $all[ $provider ] ) && is_array( $all[ $provider ] ) ) ? $all[ $provider ] : array();
	}

	/**
	 * The record names this webhook and holds a secret, and is for this store or, written before
	 * store_id existed, for no store.
	 */
	private static function record_matches( array $record, string $id, string $store_id ): bool {
		$bound = $record['store_id'] ?? '';
		return isset( $record['id'], $record['secret'] )
			&& $record['id'] === $id
			&& ( '' === $bound || $bound === $store_id )
			&& is_string( $record['secret'] ) && '' !== $record['secret'];
	}

	/**
	 * Tie a record written before store_id existed to the store in the settings, without any API call:
	 * its webhook is listed under our URL and its secret works, so the secret is kept.
	 */
	private static function bind_old_record( PluginInstance $instance, array $cfg, string $url, array $record ): void {
		$record['store_id'] = $cfg['store_id'];
		if ( ! isset( $record['url'] ) || ! is_string( $record['url'] ) || '' === $record['url'] ) {
			$record['url'] = $url;
		}
		self::save_record( $instance, $cfg['provider'], $record );
	}

	private static function save_record( PluginInstance $instance, string $provider, array $record ): void {
		$all = get_option( $instance->webhook_key(), array() );
		if ( ! is_array( $all ) ) {
			$all = array();
		}
		$all[ $provider ] = $record;
		update_option( $instance->webhook_key(), $all, false );
	}

	/**
	 * Create/update body. Events come from the plugin config in Coinsnap's names; BTCPay gets
	 * "InvoiceCreated" for "New" and "Invoice<Name>" for the others.
	 */
	private static function webhook_body( PluginInstance $instance, string $provider, string $url, string $secret ): array {
		$events = array_values( array_filter( (array) $instance->get( 'webhook_events', array() ), 'is_string' ) );
		if ( 'btcpay' === $provider ) {
			return array(
				'url'                 => $url,
				'enabled'             => true,
				'automaticRedelivery' => true,
				'authorizedEvents'    => array(
					'everything'     => false,
					'specificEvents' => array_map(
						function ( string $event ): string {
							return 'New' === $event ? 'InvoiceCreated' : 'Invoice' . $event;
						},
						$events
					),
				),
				'secret'              => $secret,
			);
		}
		return array(
			'url'    => $url,
			'events' => $events,
			'secret' => $secret,
		);
	}

	/** The API key and the saved secret: a reply that contains either is never shown or logged. */
	private static function known_secrets( array $cfg, array $record ): array {
		$secret = ( isset( $record['secret'] ) && is_string( $record['secret'] ) ) ? $record['secret'] : '';
		return array( $cfg['api_key'], $secret );
	}

	/**
	 * Why a create/update failed, for the admin: the provider's message as plain text (at most 200
	 * characters), or a fixed reason; 'refused' when the reply contains any of $secrets.
	 */
	private static function reason( array $answer, array $secrets ): string {
		if ( self::contains_any( $answer['body'], $secrets ) ) {
			return self::REFUSED;
		}
		$message = self::message( $answer['body'], $secrets );
		if ( '' !== $message ) {
			return $message;
		}
		return ( 0 === $answer['code'] || $answer['code'] >= 500 || $answer['code'] < 300 ) ? self::API_UNAVAILABLE : self::REFUSED;
	}

	/**
	 * Whether the raw body, before any decoding, sanitising or cutting, or any string in its decoded JSON
	 * (escapes undone) contains one of $needles.
	 */
	private static function contains_any( string $body, array $needles ): bool {
		$haystacks = array( $body );
		$decoded   = json_decode( $body, true );
		if ( is_array( $decoded ) ) {
			array_walk_recursive(
				$decoded,
				function ( $value ) use ( &$haystacks ) {
					if ( is_string( $value ) ) {
						$haystacks[] = $value;
					}
				}
			);
		}
		foreach ( $needles as $needle ) {
			if ( ! is_string( $needle ) || '' === $needle ) {
				continue;
			}
			foreach ( $haystacks as $haystack ) {
				if ( false !== strpos( $haystack, $needle ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * The provider's message in a reply body: message, error, errors[0].message, or [0].message (BTCPay
	 * validation errors). Plain text, at most 200 characters; '' if none, or if the body contains any of
	 * $secrets (checked on the raw body first).
	 */
	private static function message( string $body, array $secrets ): string {
		if ( self::contains_any( $body, $secrets ) ) {
			return '';
		}
		$b          = json_decode( $body, true );
		$candidates = is_array( $b )
			? array( $b['message'] ?? null, $b['error'] ?? null, $b['errors'][0]['message'] ?? null, $b[0]['message'] ?? null )
			: array();
		foreach ( $candidates as $candidate ) {
			if ( is_string( $candidate ) && '' !== trim( sanitize_text_field( $candidate ) ) ) {
				return mb_substr( trim( sanitize_text_field( $candidate ) ), 0, self::MAX_REASON );
			}
		}
		return '';
	}

	private static function fail( PluginInstance $instance, string $reason, int $status = 0 ): array {
		set_transient( self::error_key( $instance ), $reason, DAY_IN_SECONDS );
		return array( 'ok' => false, 'changed' => false, 'reason' => $reason, 'status' => $status );
	}

	private static function error_key( PluginInstance $instance ): string {
		return $instance->get( 'menu_slug' ) . '_webhook_error';
	}

	/**
	 * Log the outcome with the HTTP status and, on failure, $reason (already checked for secrets).
	 * Never the secret, the API key or the request or reply body.
	 */
	private static function log( PluginInstance $instance, string $level, string $what, array $answer, string $reason = '' ): void {
		$line   = sprintf( 'webhook registration: %s status=%d', $what, $answer['code'] );
		$line  .= ( 'error' === $level ) ? ' message=' . ( '' !== $reason ? $reason : '-' ) : '';
		$logger = new Logger(
			(string) $instance->get( 'log_dir_name' ),
			(string) $instance->get( 'log_file_name' ),
			(string) ( SettingsPage::get_settings_for( $instance )['log_level'] ?? 'error' )
		);
		if ( 'error' === $level ) {
			$logger->error( $line );
		} else {
			$logger->info( $line );
		}
	}
}
