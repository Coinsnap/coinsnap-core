<?php
/**
 * Invoice metadata builder shared by the Coinsnap and BTCPay providers.
 *
 * @package coinsnap-core
 */

declare(strict_types=1);

namespace CoinsnapCore\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns the $invoice_data a consuming plugin passes to create_invoice() into the
 * order ID, buyer email and metadata sent to the payment server.
 */
final class InvoiceMetadata {

	/**
	 * Build the order ID and metadata for an invoice.
	 *
	 * $invoice_data keys read here (all optional):
	 * - order_id:     the plugin's ID of what is paid. Sent as top-level orderId (Coinsnap) and metadata.orderId.
	 * - order_number: the number the merchant sees, if it differs from order_id. Defaults to order_id.
	 * - email / buyer_email (legacy alias), name, description: buyer email, buyer name, item description.
	 * - metadata:     any further metadata (strings, numbers, nested arrays such as lineItems or formFields).
	 *                 Its keys are merged last, so they win over the ones built here.
	 *
	 * Empty values ('' and null, and arrays left empty) are left out.
	 *
	 * @param int   $form_id      Form or source ID of the consuming plugin.
	 * @param array $invoice_data Invoice data passed to create_invoice().
	 * @return array{order_id: string, buyer_email: string, metadata: array}
	 */
	public static function build( int $form_id, array $invoice_data ): array {
		$buyer_email  = self::text( $invoice_data['email'] ?? $invoice_data['buyer_email'] ?? '' );
		$buyer_name   = self::text( $invoice_data['name'] ?? '' );
		$item_desc    = self::text( $invoice_data['description'] ?? '' );
		$order_id     = self::text( $invoice_data['order_id'] ?? '' );
		$order_number = self::text( $invoice_data['order_number'] ?? '' );
		$custom_meta  = ( isset( $invoice_data['metadata'] ) && is_array( $invoice_data['metadata'] ) ) ? $invoice_data['metadata'] : array();

		$metadata = self::clean(
			array_merge(
				array(
					'form_id'      => $form_id,
					'email'        => $buyer_email,
					'buyerEmail'   => $buyer_email,
					'buyerName'    => $buyer_name,
					'customerName' => $buyer_name,
					'itemDesc'     => $item_desc,
					'orderId'      => $order_id,
					'orderNumber'  => '' !== $order_number ? $order_number : $order_id,
				),
				$custom_meta
			)
		);

		// One order ID everywhere: the top-level field and metadata.orderId carry the same value.
		$order_id = self::text( $metadata['orderId'] ?? '' );
		if ( '' !== $order_id ) {
			$metadata['orderId'] = $order_id;
		}

		return array(
			'order_id'    => $order_id,
			'buyer_email' => self::text( $metadata['buyerEmail'] ?? '' ),
			'metadata'    => $metadata,
		);
	}

	/**
	 * The return URL and redirect flag from $invoice_data (keys redirect_url, redirect_automatically).
	 *
	 * The URL is used only when its scheme is https or the scheme of home_url() and its host equals the host of home_url():
	 * a payment page must not send the buyer to another site. Anything else gives ''.
	 * 'automatic' is the caller's flag as a bool; true when a URL is used and no flag was given;
	 * null (send nothing) when there is neither a URL nor a flag.
	 *
	 * @param array $invoice_data Invoice data passed to create_invoice().
	 * @return array{url: string, automatic: ?bool}
	 */
	public static function redirect( array $invoice_data ): array {
		$url  = '';
		$cand = $invoice_data['redirect_url'] ?? '';
		if ( is_string( $cand ) ) {
			$cand = trim( $cand );
			// No whitespace, control characters or backslashes: browsers and parsers read those differently.
			if ( '' !== $cand && ! preg_match( '/[\x00-\x20\x7f\\\\]/', $cand ) ) {
				$parts = wp_parse_url( $cand );
				$home  = wp_parse_url( home_url() );
				if ( is_array( $parts ) && is_array( $home ) && isset( $parts['scheme'], $parts['host'], $home['host'] )
					&& in_array( strtolower( $parts['scheme'] ), array( 'https', strtolower( (string) ( $home['scheme'] ?? 'https' ) ) ), true )
					&& in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true )
					&& strtolower( $parts['host'] ) === strtolower( $home['host'] ) ) {
					$url = $cand;
				}
			}
		}

		$automatic = null;
		if ( isset( $invoice_data['redirect_automatically'] ) ) {
			$automatic = filter_var( $invoice_data['redirect_automatically'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
		}
		if ( null === $automatic && '' !== $url ) {
			$automatic = true;
		}

		return array(
			'url'       => $url,
			'automatic' => $automatic,
		);
	}

	/**
	 * The payment details of a create-invoice reply that the plugin may show to the buyer.
	 *
	 * Only lightningInvoice, onchainAddress, bip21, qrCodes, paymentLink, checkoutLink and expiresAt
	 * are taken, and each is validated, not sanitized (sanitize_text_field would strip %XX octets from
	 * a BIP21 label or link); a value that does not match is dropped:
	 * - every string: no whitespace, control character, backslash, quote or angle bracket;
	 * - checkoutLink: http(s) URL, equal to $payment_url when that is given; paymentLink: http(s), lightning: or bitcoin:;
	 *   bip21: bitcoin:; lightningInvoice: ln + letters/digits; onchainAddress: 14-100 letters/digits;
	 * - expiresAt: int or digits, returned as int;
	 * - qrCodes: only lightningQR, bip21QR, bitcoinQR, each a data:image/ or https:// string.
	 *
	 * @param array  $reply       Decoded reply of the provider.
	 * @param string $payment_url The payment_url returned to the caller (checkoutLink of the same reply).
	 * @return array
	 */
	public static function details( array $reply, string $payment_url = '' ): array {
		$out = array();
		foreach ( array( 'lightningInvoice', 'onchainAddress', 'bip21', 'paymentLink', 'checkoutLink', 'expiresAt' ) as $key ) {
			$value = self::detail( $key, $reply[ $key ] ?? null );
			if ( null === $value || ( 'checkoutLink' === $key && '' !== $payment_url && $value !== $payment_url ) ) {
				continue;
			}
			$out[ $key ] = $value;
		}
		if ( isset( $reply['qrCodes'] ) && is_array( $reply['qrCodes'] ) ) {
			$codes = array();
			foreach ( array( 'lightningQR', 'bip21QR', 'bitcoinQR' ) as $key ) {
				$value = $reply['qrCodes'][ $key ] ?? null;
				if ( self::safe( $value ) && preg_match( '#^(data:image/|https://)#i', $value ) ) {
					$codes[ $key ] = $value;
				}
			}
			if ( array() !== $codes ) {
				$out['qrCodes'] = $codes;
			}
		}
		return $out;
	}

	/**
	 * Add what BTCPay's payment-methods list tells: a lightning: link gives paymentLink and lightningInvoice;
	 * a bitcoin: link gives bip21 (when none yet) and onchainAddress from its destination (when none yet);
	 * otherwise the first link gives paymentLink. Every value is validated like in details().
	 *
	 * @param array $details Details so far.
	 * @param array $methods Decoded payment-methods list.
	 * @return array
	 */
	public static function details_from_methods( array $details, array $methods ): array {
		foreach ( $methods as $method ) {
			if ( ! is_array( $method ) ) {
				continue;
			}
			$link = self::detail( 'paymentLink', $method['paymentLink'] ?? null );
			if ( null === $link ) {
				continue;
			}
			if ( 0 === stripos( $link, 'lightning:' ) ) {
				$details['paymentLink'] = $link;
				$invoice                = self::detail( 'lightningInvoice', substr( $link, strlen( 'lightning:' ) ) );
				if ( null !== $invoice ) {
					$details['lightningInvoice'] = $invoice;
				}
				break;
			}
			if ( ! isset( $details['bip21'] ) && 0 === stripos( $link, 'bitcoin:' ) ) {
				$details['bip21'] = $link;
				$address          = self::detail( 'onchainAddress', $method['destination'] ?? null );
				if ( ! isset( $details['onchainAddress'] ) && null !== $address ) {
					$details['onchainAddress'] = $address;
				}
			}
			if ( ! isset( $details['paymentLink'] ) ) {
				$details['paymentLink'] = $link;
			}
		}
		return $details;
	}

	/**
	 * One validated detail, or null.
	 *
	 * @param string $key   Detail name.
	 * @param mixed  $value Value from the provider.
	 * @return string|int|null
	 */
	private static function detail( string $key, $value ) {
		if ( 'expiresAt' === $key ) {
			if ( is_int( $value ) ) {
				return $value;
			}
			return ( is_string( $value ) && preg_match( '/^[0-9]{1,15}\z/', $value ) ) ? (int) $value : null;
		}
		if ( ! self::safe( $value ) ) {
			return null;
		}
		$patterns = array(
			'checkoutLink'     => '#^https?://#i',
			'paymentLink'      => '#^(https?://|lightning:|bitcoin:)#i',
			'bip21'            => '#^bitcoin:#i',
			'lightningInvoice' => '/^ln[a-z0-9]+\z/i',
			'onchainAddress'   => '/^[A-Za-z0-9]{14,100}\z/',
		);
		return ( isset( $patterns[ $key ] ) && preg_match( $patterns[ $key ], $value ) ) ? $value : null;
	}

	/**
	 * A non-empty string without whitespace, control characters, backslash, quotes or angle brackets.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function safe( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[^\x00-\x20\x7f\\\\"\'<>]+\z/', $value );
	}

	/**
	 * A scalar as a trimmed string; anything else as ''.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function text( $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? '1' : '';
		}
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Drop null, '' and empty arrays, also inside nested arrays. Objects are dropped too.
	 * A list (such as lineItems) stays a list.
	 *
	 * @param array $data Metadata.
	 * @return array
	 */
	private static function clean( array $data ): array {
		$is_list = array() === $data || array_keys( $data ) === range( 0, count( $data ) - 1 );
		$out     = array();
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$value = self::clean( $value );
				if ( array() === $value ) {
					continue;
				}
			} elseif ( null === $value || ( is_string( $value ) && '' === trim( $value ) ) || is_object( $value ) || is_resource( $value ) ) {
				continue;
			}
			$out[ $key ] = $value;
		}
		return $is_list ? array_values( $out ) : $out;
	}
}
