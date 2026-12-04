<?php
/**
 * Payment provider interface.
 *
 * @package coinsnap-core
 */

declare(strict_types=1);

namespace CoinsnapCore\Interfaces;

/**
 * Payment providers must implement invoice creation and webhook handling.
 */
interface PaymentProviderInterface {
	/**
	 * Create a payment invoice.
	 *
	 * @param int    $form_id        Form ID.
	 * @param int    $amount         Amount.
	 * @param string $currency       Currency code.
	 * @param array  $invoice_data   Invoice data: order_id (sent as orderId), order_number, email, name,
	 *                               description, and metadata (any further keys, nested arrays allowed;
	 *                               they win over the built ones). See Util\InvoiceMetadata::build().
	 *                               Also optional: redirect_url (sent only when http/https and on the
	 *                               host of home_url(), https or the scheme of home_url()) and
	 *                               redirect_automatically (bool; true when a URL is sent); with_details
	 *                               (BTCPay only: one more request for the Lightning invoice and BIP21).
	 * @return array { invoice_id: string, payment_url: string, details: array, expires_at?: int };
	 *               details holds those of lightningInvoice, onchainAddress, bip21, qrCodes,
	 *               paymentLink, checkoutLink, expiresAt that the reply contains and that pass validation (not
	 *               sanitize_text_field: URI/invoice/address formats, no whitespace, quotes or brackets; qrCodes
	 *               only lightningQR/bip21QR/bitcoinQR as data:image/ or https://; expiresAt as int); when Coinsnap
	 *               refused the request (400/422), { error: 'invoice_refused', status: int,
	 *               message: string } with the server's message as plain text ('' if none);
	 *               an empty array on any other failure.
	 */
	public function create_invoice( int $form_id, int $amount, string $currency, array $invoice_data ): array;

	/**
	 * Validate webhook or callback.
	 *
	 * @param array $request Parsed request body.
	 * @return array { invoice_id: string, paid: bool, metadata: array }
	 */
	public function handle_webhook( array $request ): array;

	/**
	 * Check invoice payment status.
	 *
	 * @param string $invoice_id Invoice ID to check.
	 * @return array { invoice_id: string, paid: bool, status: string, metadata: array }
	 */
	public function check_invoice_status( string $invoice_id ): array;

	/**
	 * Check webhook.
	 *
	 * @return bool
	 */
	public function check_webhook(): bool;

	/**
	 * Webhook registration.
	 *
	 * @return array
	 */
	public function register_webhook(): array;

	/**
	 * Getting Store data.
	 *
	 * @return array
	 */
	public function get_store(): array;
}
