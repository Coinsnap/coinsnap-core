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
 * Creating a webhook (and deleting an old one of this plugin) replaces the webhook secret. Call ensure()
 * only on a request by a user with the manage_options capability (after checking the nonce), or from
 * cron/CLI code that decided so itself: this class does not check the capability.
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

	/** How long a non-forced ensure() waits after a refused or failed request (guide 6.15: writes are limited per day). */
	public const BACKOFF_SECONDS = 300;

	/**
	 * Make sure the provider has this plugin's webhook with a secret the site knows.
	 *
	 * Reads the provider's webhook list. "Ours" is a listed webhook whose URL is exactly url(); the
	 * "record's" webhook is the listed one with the saved record's id, under url() or another URL of this
	 * plugin's own route. A usable record has a secret and names this store (or, written before store_id
	 * existed, no store).
	 *  - Usable record, its webhook under url(), not forced: no API call (an old record is tied to the store).
	 *  - Usable record, its webhook under an older URL of our route (permalinks, site URL or ngrok_url
	 *    changed), not forced: any other webhook under url() is deleted, then the record's webhook is moved
	 *    to url() with a PUT of the URL and the events only; the saved secret is kept.
	 *  - Otherwise (also when $force): every webhook under url() and the record's own webhook under our
	 *    route are deleted (the record's last), then one is created (POST) with a new secret.
	 * A secret is never sent in a PUT. Nothing else is ever deleted: never another plugin's webhook. A
	 * DELETE answered 2xx or 404 counts as done; any other answer stops the run before the create, with the
	 * record left as it is. When a DELETE was done and the create then fails, the record for this provider
	 * is removed (its webhook is gone). A list that can't be read never leads to any write.
	 *
	 * @param PluginInstance $instance Plugin config.
	 * @param bool           $force    Delete our webhook(s) and create a new one with a new secret, even when everything matches.
	 * @return array { ok: bool, changed: bool, reason: string, status: int } reason is '' on success, else
	 *               the provider's message (plain text, at most 200 characters), 'not configured',
	 *               'API unavailable' or 'refused'. A reply that contains the secret, the saved secret
	 *               or the API key gives 'refused'. status is the HTTP status of the answer that refused or
	 *               could not be read, 0 for a network error or when nothing was refused.
	 *               After the webhook, whatever the outcome, old amount records are removed with
	 *               InvoiceCheck::purge() at most once a day; that never changes the result.
	 *
	 * Back-off: when a POST, PUT or DELETE is refused or fails, or the list can't be read, the transient
	 * "<menu_slug>_webhook_backoff" ( [ reason, status ] ) is set for BACKOFF_SECONDS. While it is set, a
	 * call without $force asks nothing and returns ok false with the saved reason and status. $force
	 * ignores and clears it; a success clears it; SettingsPage clears it when the credentials change.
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
		if ( $force ) {
			delete_transient( self::backoff_key( $instance ) );
		} else {
			$backoff = get_transient( self::backoff_key( $instance ) );
			if ( is_array( $backoff ) ) {
				return array(
					'ok'      => false,
					'changed' => false,
					'reason'  => (string) ( $backoff['reason'] ?? self::API_UNAVAILABLE ),
					'status'  => (int) ( $backoff['status'] ?? 0 ),
				);
			}
		}
		$url = self::url( $instance, $cfg['provider'] );

		$record = self::record( $instance, $cfg['provider'] );
		$answer = self::api( $cfg, 'GET', '' );
		$list   = self::list_from( $cfg['provider'], $answer );
		if ( null === $list ) {
			// An API error is never "no webhook": write nothing, keep the record.
			self::log( $instance, 'error', 'webhook list failed', $answer, self::message( $answer['body'], self::known_secrets( $cfg, $record ) ) );
			return self::refused( $instance, self::API_UNAVAILABLE, $answer['code'] );
		}

		$route   = '/' . $instance->rest_namespace() . '/webhook/' . $cfg['provider'];
		$own_id  = ( isset( $record['id'] ) && is_string( $record['id'] ) ) ? $record['id'] : '';
		$own_url = self::own_listed_url( $list, $own_id, $url, $route );
		$ours    = self::ids_under( $list, $url, $own_id );

		if ( ! $force && null !== $own_url && self::usable( $record, $cfg['store_id'] ) ) {
			if ( $own_url === $url ) {
				if ( ! isset( $record['store_id'] ) || '' === $record['store_id'] ) {
					self::bind_old_record( $instance, $cfg, $url, $record );
				}
				return self::succeeded( $instance, false );
			}
			// Our URL changed: clear url() for it, then move it there; its secret stays.
			$stop = self::delete_webhooks( $instance, $cfg, $record, $ours );
			return $stop ?? self::move( $instance, $cfg, $url, $record );
		}

		// Our webhooks are replaced: the record's own one last, so a failure before it leaves the record valid.
		if ( null !== $own_url ) {
			$ours[] = $own_id;
		}
		$stop = self::delete_webhooks( $instance, $cfg, $record, $ours );
		return $stop ?? self::create( $instance, $cfg, $url, $record, array() !== $ours );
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
	 * Delete these webhooks of ours, in order. A 2xx or 404 answer counts as done. Any other answer or a
	 * network error stops: the failure result is returned (record left as it is); null when all are done.
	 *
	 * @param string[] $ids Only ids under url() or the record's own id under our route (see ensure_webhook()).
	 */
	private static function delete_webhooks( PluginInstance $instance, array $cfg, array $record, array $ids ): ?array {
		foreach ( $ids as $id ) {
			$answer = self::api( $cfg, 'DELETE', '/' . rawurlencode( $id ) );
			if ( 404 === $answer['code'] || ( $answer['code'] >= 200 && $answer['code'] < 300 ) ) {
				self::log( $instance, 'info', 'webhook deleted', $answer );
				continue;
			}
			$reason = self::reason( $answer, self::known_secrets( $cfg, $record ) );
			self::log( $instance, 'error', 'webhook delete failed', $answer, $reason );
			return self::refused( $instance, $reason, $answer['code'] );
		}
		return null;
	}

	/**
	 * Move the record's own webhook to $url with a PUT of the URL and the events only. The provider keeps
	 * the secret it signs with, so the saved secret is kept; a refusal leaves the record as it is.
	 */
	private static function move( PluginInstance $instance, array $cfg, string $url, array $record ): array {
		$answer = self::api( $cfg, 'PUT', '/' . rawurlencode( (string) $record['id'] ), self::webhook_body( $instance, $cfg['provider'], $url ) );
		if ( $answer['code'] < 200 || $answer['code'] >= 300 ) {
			$reason = self::reason( $answer, self::known_secrets( $cfg, $record ) );
			self::log( $instance, 'error', 'webhook update failed', $answer, $reason );
			return self::refused( $instance, $reason, $answer['code'] );
		}
		$record['url'] = $url;
		if ( ! isset( $record['store_id'] ) || '' === $record['store_id'] ) {
			$record['store_id'] = $cfg['store_id'];
		}
		self::save_record( $instance, $cfg['provider'], $record );
		self::log( $instance, 'info', 'webhook updated', $answer );
		return self::succeeded( $instance, true );
	}

	/**
	 * Create (POST) the webhook with a new secret, and save the record. When the create fails after
	 * $deleted (a webhook of ours was deleted first), the record for this provider is removed.
	 */
	private static function create( PluginInstance $instance, array $cfg, string $url, array $record, bool $deleted ): array {
		$secret = bin2hex( random_bytes( 32 ) );
		$answer = self::api( $cfg, 'POST', '', self::webhook_body( $instance, $cfg['provider'], $url, $secret ) );

		$reply = json_decode( $answer['body'], true );
		$id    = '';
		if ( is_array( $reply ) && isset( $reply['id'] ) && ( is_string( $reply['id'] ) || is_int( $reply['id'] ) ) ) {
			$id = (string) $reply['id'];
		}
		if ( $answer['code'] < 200 || $answer['code'] >= 300 || '' === $id ) {
			$reason = self::reason( $answer, array_merge( array( $secret ), self::known_secrets( $cfg, $record ) ) );
			self::log( $instance, 'error', 'webhook create failed', $answer, $reason );
			if ( $deleted ) {
				self::remove_record( $instance, $cfg['provider'] );
			}
			return self::refused( $instance, $reason, $answer['code'] );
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
		self::log( $instance, 'info', 'webhook created', $answer );
		return self::succeeded( $instance, true );
	}

	/** A successful run: the last error and the back-off are cleared. */
	private static function succeeded( PluginInstance $instance, bool $changed ): array {
		delete_transient( self::error_key( $instance ) );
		delete_transient( self::backoff_key( $instance ) );
		return array( 'ok' => true, 'changed' => $changed, 'reason' => '', 'status' => 0 );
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
	 * Ids of the listed webhooks with exactly $url, in list order, without $except (the record's own id).
	 */
	private static function ids_under( array $list, string $url, string $except ): array {
		$ids = array();
		foreach ( $list as $webhook ) {
			if ( $webhook['url'] === $url && '' !== $webhook['id'] && $webhook['id'] !== $except && ! in_array( $webhook['id'], $ids, true ) ) {
				$ids[] = $webhook['id'];
			}
		}
		return $ids;
	}

	/**
	 * The listed URL of the record's own webhook when it is $url or another URL of this plugin's route
	 * ($route at its end, e.g. after a site URL or permalink change); null otherwise. A webhook with the
	 * record's id under any other URL is not ours and is never touched.
	 */
	private static function own_listed_url( array $list, string $id, string $url, string $route ): ?string {
		if ( '' === $id ) {
			return null;
		}
		foreach ( $list as $webhook ) {
			if ( $webhook['id'] !== $id ) {
				continue;
			}
			if ( $webhook['url'] === $url || substr( rtrim( $webhook['url'], '/' ), -strlen( $route ) ) === $route ) {
				return $webhook['url'];
			}
		}
		return null;
	}

	private static function record( PluginInstance $instance, string $provider ): array {
		$all = get_option( $instance->webhook_key() );
		return ( is_array( $all ) && isset( $all[ $provider ] ) && is_array( $all[ $provider ] ) ) ? $all[ $provider ] : array();
	}

	/**
	 * The record holds a secret and is for this store or, written before store_id existed, for no store.
	 */
	private static function usable( array $record, string $store_id ): bool {
		$bound = $record['store_id'] ?? '';
		return isset( $record['secret'] )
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

	/** Remove this provider's record (its webhook no longer exists); the other provider's stays. */
	private static function remove_record( PluginInstance $instance, string $provider ): void {
		$all = get_option( $instance->webhook_key(), array() );
		if ( ! is_array( $all ) || ! isset( $all[ $provider ] ) ) {
			return;
		}
		unset( $all[ $provider ] );
		if ( array() === $all ) {
			delete_option( $instance->webhook_key() );
			return;
		}
		update_option( $instance->webhook_key(), $all, false );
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
	 * "InvoiceCreated" for "New" and "Invoice<Name>" for the others. The secret only for a create (POST):
	 * an update (PUT) never carries one.
	 */
	private static function webhook_body( PluginInstance $instance, string $provider, string $url, ?string $secret = null ): array {
		$events = array_values( array_filter( (array) $instance->get( 'webhook_events', array() ), 'is_string' ) );
		if ( 'btcpay' === $provider ) {
			$body = array(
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
			);
		} else {
			$body = array(
				'url'    => $url,
				'events' => $events,
			);
		}
		if ( null !== $secret ) {
			$body['secret'] = $secret;
		}
		return $body;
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

	/** A request was refused or failed: fail(), and no new attempt without $force for BACKOFF_SECONDS. */
	private static function refused( PluginInstance $instance, string $reason, int $status ): array {
		set_transient(
			self::backoff_key( $instance ),
			array(
				'reason' => $reason,
				'status' => $status,
			),
			self::BACKOFF_SECONDS
		);
		return self::fail( $instance, $reason, $status );
	}

	private static function error_key( PluginInstance $instance ): string {
		return $instance->get( 'menu_slug' ) . '_webhook_error';
	}

	/**
	 * Transient that holds the back-off after a refused or failed request.
	 *
	 * @internal Also cleared by SettingsPage::sanitize_for() when the credentials change.
	 */
	public static function backoff_key( PluginInstance $instance ): string {
		return $instance->get( 'menu_slug' ) . '_webhook_backoff';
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
