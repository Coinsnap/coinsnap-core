<?php
/**
 * Exchange rate utilities.
 *
 * @package coinsnap-core
 */

declare(strict_types=1);

namespace CoinsnapCore\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exchange rate fetching and payment validation utilities.
 * Uses Kraken public API for BTC rates (no auth required). The rates are kept for ten minutes and shared
 * by every Coinsnap plugin on the site, so that rendering a form does not wait on Kraken.
 */
class ExchangeRates {

	/** Transient with the rates of the last successful request (also holds the last good rates for a minute after a failure). */
	public const RATES_CACHE = 'coinsnap_core_rates';

	/** Option (not autoloaded) with the last rates Kraken returned, used while Kraken does not answer. */
	public const RATES_LAST_GOOD = 'coinsnap_core_rates_last';

	/** Transient with the error code of a failed request when there are no earlier rates: no new request while it lasts. */
	public const RATES_FAILED = 'coinsnap_core_rates_failed';

	/** How long fetched rates are used, in seconds. */
	public const RATES_TTL = 600;

	/** How long after a failed request the next one waits, in seconds. */
	public const RATES_RETRY = 60;

	/** Kraken public ticker API. */
	private const KRAKEN_URL = 'https://api.kraken.com/0/public/Ticker';

	/** Map of our currency codes to Kraken pair names. */
	private const KRAKEN_PAIRS = array(
		'EUR' => 'XXBTZEUR',
		'USD' => 'XXBTZUSD',
		'GBP' => 'XXBTZGBP',
		'CAD' => 'XXBTZCAD',
		'JPY' => 'XXBTZJPY',
		'CHF' => 'XBTCHF',
	);

	/**
	 * Get supported currencies list.
	 *
	 * @return array Currency codes.
	 */
	public static function get_currencies(): array {
		if ( defined( 'COINSNAP_CURRENCIES' ) ) {
			return COINSNAP_CURRENCIES;
		}
		return array( 'EUR', 'USD', 'SATS', 'BTC', 'CAD', 'JPY', 'GBP', 'CHF', 'RUB' );
	}

	/**
	 * Load BTC exchange rates: units of each currency per 1 BTC, keyed by lower-case currency code.
	 *
	 * Rates are requested from Kraken at most once in RATES_TTL seconds per site. When a request fails,
	 * the last rates Kraken returned are used and the next request waits RATES_RETRY seconds; without
	 * earlier rates the error is returned, and repeated for RATES_RETRY seconds without a new request.
	 *
	 * @return array { result: true, data: array<string, array{value: float}> } or { result: false, error: string }
	 */
	public static function load_rates(): array {
		$cached = get_transient( self::RATES_CACHE );
		if ( is_array( $cached ) && array() !== $cached ) {
			return array( 'result' => true, 'data' => $cached );
		}

		$failed = get_transient( self::RATES_FAILED );
		if ( is_string( $failed ) && '' !== $failed ) {
			return array( 'result' => false, 'error' => $failed );
		}

		$fresh = self::fetch_rates();
		if ( is_array( $fresh ) ) {
			set_transient( self::RATES_CACHE, $fresh, self::RATES_TTL );
			update_option( self::RATES_LAST_GOOD, $fresh, false );
			return array( 'result' => true, 'data' => $fresh );
		}

		$last = get_option( self::RATES_LAST_GOOD );
		if ( is_array( $last ) && array() !== $last ) {
			set_transient( self::RATES_CACHE, $last, self::RATES_RETRY );
			return array( 'result' => true, 'data' => $last );
		}

		set_transient( self::RATES_FAILED, $fresh, self::RATES_RETRY );
		return array( 'result' => false, 'error' => $fresh );
	}

	/**
	 * Request the rates from Kraken.
	 *
	 * @return array|string The rates, or the error code ('ratesLoadingError', 'ratesListError').
	 */
	private static function fetch_rates() {
		$pairs = implode( ',', array_values( self::KRAKEN_PAIRS ) );
		$url   = self::KRAKEN_URL . '?pair=' . $pairs;

		$response = HttpClient::request( 'GET', $url );

		if ( isset( $response['error'] ) || ! isset( $response['status'] ) || 200 !== $response['status'] ) {
			return 'ratesLoadingError';
		}

		$body = $response['body'];
		if ( ! is_array( $body ) || ! empty( $body['error'] ) || empty( $body['result'] ) ) {
			return 'ratesListError';
		}

		$kraken_data = $body['result'];
		$rates       = array();

		// Convert Kraken format to our standard format
		foreach ( self::KRAKEN_PAIRS as $currency => $pair ) {
			if ( isset( $kraken_data[ $pair ] ) && isset( $kraken_data[ $pair ]['c'][0] ) ) {
				$price = (float) $kraken_data[ $pair ]['c'][0];
				if ( $price > 0 ) {
					$rates[ strtolower( $currency ) ] = array( 'value' => $price );
				}
			}
		}

		// Add BTC (1 BTC = 1 BTC)
		$rates['btc'] = array( 'value' => 1.0 );

		// Add SATS (1 BTC = 100,000,000 SATS)
		$rates['sats'] = array( 'value' => 100000000.0 );

		// Add RUB estimate via USD if available (Kraken doesn't have BTC/RUB)
		if ( isset( $rates['usd'] ) ) {
			// Approximate RUB/USD rate — this is a rough estimate
			$rates['rub'] = array( 'value' => $rates['usd']['value'] * 90 );
		}

		if ( empty( $rates ) ) {
			return 'ratesListError';
		}

		return $rates;
	}

	/**
	 * Validate payment amount and get exchange rate info.
	 *
	 * @param float  $amount   Payment amount (0 for calculation mode).
	 * @param string $currency Currency code.
	 * @param string $provider Provider type: 'coinsnap', 'bitcoin', or 'lightning'.
	 * @param string $mode     'invoice' to validate amount, 'calculation' to just get min/rate.
	 * @return array { result: bool, error?: string, min_value?: float, rate?: float }
	 */
	public static function check_payment_data( float $amount, string $currency, string $provider = 'coinsnap', string $mode = 'invoice' ): array {
		// Coinsnap converts the amount itself, so its check needs no exchange rates: a rates
		// service that is slow, down or rate-limited must not delay or change a Coinsnap payment.
		$rate  = null;
		$rates = array( 'result' => false, 'data' => array() );
		// SATS and BTC convert without a rate table; only the on-chain minimum (priced in EUR) needs one.
		$fixed = array( 'SATS' => 0.00000001, 'BTC' => 1.0 );
		if ( 'lightning' === $provider && isset( $fixed[ strtoupper( $currency ) ] ) ) {
			$rate = $fixed[ strtoupper( $currency ) ];
		} elseif ( 'coinsnap' !== $provider ) {
			$rates = self::load_rates();

			if ( ! $rates['result'] ) {
				return array( 'result' => false, 'error' => $rates['error'], 'min_value' => '' );
			}

			$currency_lower = strtolower( $currency );
			if ( ! isset( $rates['data'][ $currency_lower ] ) || $rates['data'][ $currency_lower ]['value'] <= 0 ) {
				return array( 'result' => false, 'error' => 'currencyError', 'min_value' => '' );
			}

			$rate = 1 / $rates['data'][ $currency_lower ]['value'];
		}

		// BTCPay on-chain or lightning.
		if ( 'bitcoin' === $provider || 'lightning' === $provider ) {
			$eur_btc        = isset( $rates['data']['eur']['value'] ) ? 1 / $rates['data']['eur']['value'] * 0.50 : 0.000005;
			$min_value_btc  = ( 'bitcoin' === $provider ) ? $eur_btc : 0.0000001;
			$min_value      = $min_value_btc / $rate;

			if ( 'calculation' === $mode ) {
				return array( 'result' => true, 'min_value' => round( $min_value, 2 ), 'rate' => $rate );
			}

			if ( round( $amount * $rate * 1000000 ) < round( $min_value_btc * 1000000 ) ) {
				return array( 'result' => false, 'error' => 'amountError', 'min_value' => round( $min_value, 2 ) );
			}

			return array( 'result' => true, 'rate' => $rate );
		}

		// Coinsnap provider.
		$supported = self::get_currencies();
		if ( ! is_array( $supported ) || ! in_array( $currency, $supported, true ) ) {
			return array( 'result' => false, 'error' => 'currencyError', 'min_value' => '' );
		}

		$min_values = array( 'SATS' => 1, 'JPY' => 1, 'RUB' => 1, 'BTC' => 0.000001 );
		$min_value  = $min_values[ $currency ] ?? 0.01;

		if ( 'calculation' === $mode ) {
			return array( 'result' => true, 'min_value' => $min_value );
		}

		if ( null === $amount || 0 === $amount ) {
			return array( 'result' => false, 'error' => 'amountError' );
		}

		if ( $amount < $min_value ) {
			return array( 'result' => false, 'error' => 'amountError', 'min_value' => $min_value );
		}

		return array( 'result' => true, 'rate' => $rate );
	}
}
