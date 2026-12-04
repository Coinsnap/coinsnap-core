<?php
/**
 * Class map for the autoloader: class name relative to CoinsnapCore\ => file under src/, without .php.
 *
 * @package coinsnap-core
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'PluginInstance'                       => 'class-plugin-instance',
	'CoinsnapConstants'                    => 'class-coinsnap-constants',
	'Interfaces\\PaymentProviderInterface' => 'Interfaces/class-payment-provider-interface',
	'Providers\\CoinsnapProvider'           => 'Providers/class-coinsnap-provider',
	'Providers\\BTCPayProvider'             => 'Providers/class-btcpay-provider',
	'Admin\\AjaxHandlers'                   => 'Admin/class-ajax-handlers',
	'Admin\\SettingsPage'                   => 'Admin/class-settings-page',
	'Admin\\TransactionsPage'               => 'Admin/class-transactions-page',
	'Admin\\LogsPage'                       => 'Admin/class-logs-page',
	'Auth\\BTCPayAuthorizer'                => 'Auth/class-btcpay-authorizer',
	'Util\\HttpClient'                      => 'Util/class-http-client',
	'Util\\ExchangeRates'                   => 'Util/class-exchange-rates',
	'Util\\Logger'                          => 'Util/class-logger',
	'Util\\LogLevels'                       => 'Util/class-log-levels',
	'Util\\ProviderFactory'                 => 'Util/class-provider-factory',
	'Util\\InvoiceMetadata'                 => 'Util/class-invoice-metadata',
	'Database\\PaymentTable'                => 'Database/class-payment-table',
	'Rest\\WebhookHelper'                   => 'Rest/class-webhook-helper',
	'Webhook\\Signature'                    => 'Webhook/class-signature',
	'Webhook\\InvoiceCheck'                 => 'Webhook/class-invoice-check',
	'Webhook\\Registrar'                    => 'Webhook/class-registrar',
);
