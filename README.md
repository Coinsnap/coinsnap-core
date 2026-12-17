# Coinsnap Core

**Shared payment infrastructure library for building Bitcoin-powered WordPress plugins.**

Coinsnap Core is a drop-in PHP library that gives your WordPress plugin everything it needs to accept Bitcoin and Lightning payments through either the hosted [Coinsnap](https://coinsnap.io) service or a self-hosted [BTCPay Server](https://btcpayserver.org/) — without reinventing the payment pipeline each time.

If you've ever shipped a WordPress plugin that talks to a payment processor, you know the boring parts: settings pages, API clients, webhook handshakes, transaction tables, log viewers, BTCPay OAuth flows. Coinsnap Core packages all of it behind a simple `PluginInstance` config object so you can focus on the part that actually makes your plugin unique.

---

## Table of Contents

- [Why Coinsnap Core](#why-coinsnap-core)
- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Quick Start](#quick-start)
- [Architecture](#architecture)
- [Core Classes](#core-classes)
- [Full Integration Example](#full-integration-example)
- [Implementation Ideas](#implementation-ideas)
- [Hooks & Filters](#hooks--filters)
- [Database Schema](#database-schema)
- [Webhook Flow](#webhook-flow)
- [Settings](#settings)
- [BTCPay Authorization Flow](#btcpay-authorization-flow)
- [FAQ](#faq)
- [License](#license)

---

## Why Coinsnap Core

Before Coinsnap Core, each of our plugins (Donation, Invoice Form, Paywall, Crowdfunding, Voting) re-implemented the same ~500 lines of payment glue. The result: five subtly different API clients, five BTCPay auth flows, five webhook verifiers, five settings pages that "almost" looked the same.

Coinsnap Core replaces all of that with **one shared library** that each plugin installs with Composer into its own `vendor/coinsnap/coinsnap-core/` directory. When several Coinsnap plugins are active, each bundled copy registers itself and only one copy runs: the newest one that the site's PHP version can run, whatever the plugin load order (see `coinsnap_core_active()`).

The library is **not** a singleton. Every consuming plugin creates its own `PluginInstance` with plugin-specific settings (option key, DB table, REST namespace, referral code, etc.) and passes that instance into the core classes. One library, many plugins, zero collisions.

---

## Features

- **Dual payment provider support** — Coinsnap (hosted) and BTCPay Server (self-hosted) behind one interface
- **Drop-in settings page** with connection check, provider switching, log level selector
- **BTCPay OAuth-style authorization flow** — one line to register, user clicks through BTCPay's `/api-keys/authorize`, the callback merges credentials into your plugin's options
- **Webhook helper** with HMAC-SHA256 signature verification for both providers
- **Transactions admin page** — searchable, sortable payment list with per-plugin filtering
- **Logs admin page** with log level filtering and rotation (5 files × 5MB)
- **Exchange rate utility** pulling BTC rates from Kraken's public API (no auth), kept for ten minutes per site
- **Shared payment DB table schema** via `dbDelta` — one call on activation and you're done
- **WordPress coding standards throughout** — nonce verification, capability checks, output escaping, sanitized inputs

---

## Requirements

- PHP 7.4 or higher (uses `declare(strict_types=1)` and typed properties)
- WordPress 6.0 or higher
- A Coinsnap store ID + API key, **or** a BTCPay Server instance with invoice permissions

---

## Installation

Coinsnap Core is **bundled inside** your plugin, not installed from the WordPress plugin directory. It is a Composer package, `coinsnap/coinsnap-core`, with no dependencies. Add it to your plugin's `composer.json`:

```json
{
  "repositories": [ { "type": "vcs", "url": "https://github.com/Coinsnap/coinsnap-core" } ],
  "require": { "coinsnap/coinsnap-core": "1.4.0" }
}
```

Run `composer install` and **commit `vendor/`** (and `composer.lock`): WordPress sites don't run Composer, so the plugin ships with the core inside it.

Then load it from your main plugin file:

```php
require_once plugin_dir_path( __FILE__ ) . 'vendor/coinsnap/coinsnap-core/coinsnap-core.php';
```

**Do not include `vendor/autoload.php`.** The package deliberately has no Composer autoloading: the core's own loader in `coinsnap-core.php` picks the newest of all copies bundled by the plugins on the site, which an autoloader generated for one plugin cannot do.

To update to a newer release, change the version in `require` and run:

```bash
composer update coinsnap/coinsnap-core
```

### Using core from a plugin

Several active plugins may each bundle a copy of the core. Every copy registers itself, with its minimum PHP version, when its `coinsnap-core.php` is included. The copy that runs is chosen the first time a `CoinsnapCore\` class is used or one of `coinsnap_core_active()`, `coinsnap_core_usable()` and `coinsnap_core_outdated()` is called: it is the newest copy registered by then whose minimum PHP version the site meets. A copy that needs a newer PHP is passed over; only if no registered copy can run on the site's PHP is the newest one chosen, and then no class loads and administrators see a PHP version notice. Copies registered after the choice are ignored for that request, and administrators see a notice naming the plugin folder that carries the older copy.

So include `coinsnap-core.php` when your main plugin file loads, but call `coinsnap_core_active()`, `coinsnap_core_usable()`, `coinsnap_core_outdated()` and any `CoinsnapCore\` class only on `plugins_loaded` or later (as in the examples below), never right after the `require`. All of them freeze the choice. Called on `plugins_loaded` or later, every active plugin has registered its copy before the choice is made.

- `coinsnap_core_active()` returns the running copy: `version`, `dir`, `url`, `legacy` (an older copy's classes were already loaded when this copy was included; that copy keeps running for the request). If such classes were loaded without an old copy's constants, `version` is `'0.0.0'` and `dir` and `url` are empty.
- `coinsnap_core_usable()` returns `false` when the running copy is older than 1.1.0 and cannot take payments safely; don't create invoices then.
- `coinsnap_core_outdated()` returns an empty array when the newest registered copy runs. Otherwise it returns `running` and `newest` (versions), `running_dir` (the running copy's own directory) and `plugin` (the folder directly under the plugins directory that holds the running copy, or the path as `plugin_basename()` returns it for a copy outside the plugins directory). The administrator notice is shown only when updating that plugin helps, that is when a newer copy registered on the site can run on its PHP.
- The constants `COINSNAP_CORE_VERSION`, `COINSNAP_CORE_PLUGIN_FILE`, `COINSNAP_CORE_PLUGIN_DIR`, `COINSNAP_CORE_PLUGIN_URL` and `COINSNAP_CORE_PHP_VERSION` are deprecated: they describe the first copy included, not necessarily the one running.

**Activation and uninstall code.** WordPress runs an activation hook (and `uninstall.php` or an uninstall hook) after the other active plugins have loaded, so the choice has usually been made already: activating your plugin with a newer core next to an active plugin with an older one runs your activation code on that older copy, or on a legacy copy. Activation and uninstall code must therefore check `coinsnap_core_usable()` and must not rely on core API newer than what the site may be running. If it needs newer API, record that the work is pending (an option) and do it on the next normal request, on `plugins_loaded` or later, as the Full Integration Example below does. Register the activation hook at the top level of your main plugin file: registered inside `plugins_loaded`, it never fires on activation.

---

## Quick Start

Here's the minimum viable plugin that creates a Bitcoin invoice:

```php
<?php
/**
 * Plugin Name: My Bitcoin Plugin
 */

require_once plugin_dir_path( __FILE__ ) . 'vendor/coinsnap/coinsnap-core/coinsnap-core.php';

use CoinsnapCore\PluginInstance;
use CoinsnapCore\Util\ProviderFactory;

add_action( 'plugins_loaded', function () {
    $instance = new PluginInstance( array(
        'plugin_name'    => 'My Bitcoin Plugin',
        'option_key'     => 'my_plugin_settings',
        'webhook_key'    => 'my_plugin_webhook',
        'table_suffix'   => 'my_plugin_payments',
        'rest_namespace' => 'myplugin/v1',
        'referral_code'  => 'YOUR_REFERRAL',
        'menu_slug'      => 'my-plugin',
    ) );

    // Somewhere in your code when a user submits a payment form:
    $provider = ProviderFactory::create( $instance );
    $invoice  = $provider->create_invoice(
        $form_id  = 42,
        $amount   = 1500,   // in cents (15.00 EUR)
        $currency = 'EUR',
        $data     = array(
            'order_id'    => '1234',              // your ID of what is paid: sent as orderId
            'email'       => 'buyer@example.com',
            'name'        => 'Jane Doe',
            'description' => 'Ticket for the meetup',
            'metadata'    => array(               // anything else, sent as invoice metadata
                'platform' => 'my-plugin',
                'lineItems' => array( array( 'name' => 'Ticket', 'quantity' => 1, 'price' => 15 ) ),
            ),
        )
    );

    // $invoice['payment_url'] → redirect the user here
    // $invoice['invoice_id'] → save this to match with the webhook later
} );
```

That's it. No custom API client, no curl, no settings page to build.

### Invoice options and payment details

`create_invoice()` also takes these optional `$invoice_data` keys (1.3.0 and later). A plugin that passes none of them sends the same single request as before.

- `redirect_url` — where the checkout sends the buyer after paying. It is sent only when its host is the host of `home_url()` and its scheme is https or the scheme of `home_url()`; any other URL is left out, so a payment page never sends the buyer to another site.
- `redirect_automatically` — bool; `true` by default when a URL is sent.
- `with_details` — BTCPay Server only: `true` sends one more request (`GET …/invoices/{id}/payment-methods`) for the Lightning invoice, payment link, BIP21 and on-chain address. A failure of that request does not fail the invoice.

On success the result has `invoice_id`, `payment_url` and `details`. `details` holds those of `lightningInvoice`, `onchainAddress`, `bip21`, `qrCodes` (`lightningQR`, `bip21QR`, `bitcoinQR`), `paymentLink`, `checkoutLink` and `expiresAt` (an int) that the server's reply contains and that pass core's validation; a value that does not have the expected format is left out. Validation is not escaping: escape every value for the place where you print it.

```php
$invoice = $provider->create_invoice( 42, 1500, 'EUR', array(
    'order_id'               => '1234',
    'redirect_url'           => home_url( '/thank-you/' ),
    'redirect_automatically' => true,
    'with_details'           => true, // BTCPay Server only; ignored by Coinsnap
) );
$details = $invoice['details'] ?? array();
if ( isset( $details['lightningInvoice'] ) ) {
    echo '<code>' . esc_html( $details['lightningInvoice'] ) . '</code>';
}
if ( isset( $details['qrCodes']['lightningQR'] ) ) {
    echo '<img src="' . esc_url( $details['qrCodes']['lightningQR'], array( 'https', 'data' ) ) . '" alt="">';
}
```

---

## Architecture

```
your-plugin/
├── your-plugin.php                  ← requires vendor/coinsnap/coinsnap-core/coinsnap-core.php
├── src/                             ← your plugin-specific code
│   ├── Shortcodes/
│   ├── Webhooks/
│   └── ...
└── vendor/
    └── coinsnap/coinsnap-core/      ← this library (Composer package)
        ├── coinsnap-core.php        ← bootstrap + autoloader
        └── src/
            ├── class-plugin-instance.php
            ├── Providers/           ← Coinsnap + BTCPay implementations
            ├── Admin/               ← settings, transactions, logs, AJAX
            ├── Auth/                ← BTCPay authorization
            ├── Database/            ← payment table schema
            ├── Rest/                ← webhook helpers
            └── Util/                ← HTTP client, rates, logger, factory
```

**Key design principle:** Core classes never read from or write to globals. They always receive a `PluginInstance` and read the plugin's config from there. This is what makes multiple Coinsnap-based plugins co-exist safely.

---

## Core Classes

| Class | Purpose |
|-------|---------|
| `CoinsnapCore\PluginInstance` | Immutable config container. The one thing every consuming plugin creates. |
| `CoinsnapCore\CoinsnapConstants` | API endpoint templates for Coinsnap and BTCPay. |
| `CoinsnapCore\Interfaces\PaymentProviderInterface` | Contract for payment providers (`create_invoice`, `check_invoice_status`, `handle_webhook`, etc.). |
| `CoinsnapCore\Providers\CoinsnapProvider` | Coinsnap (hosted) implementation. |
| `CoinsnapCore\Providers\BTCPayProvider` | BTCPay Server (self-hosted) implementation. |
| `CoinsnapCore\Util\ProviderFactory` | Picks the right provider based on plugin settings. **This is the main entry point you'll use.** |
| `CoinsnapCore\Util\HttpClient` | Thin wrapper around `wp_remote_request` that returns `{status, body, headers}`. |
| `CoinsnapCore\Util\ExchangeRates` | BTC rates from Kraken, kept for ten minutes, + amount/minimum validation. |
| `CoinsnapCore\Util\Logger` | Per-plugin file logger with rotation. |
| `CoinsnapCore\Util\LogLevels` | Log level constants and helpers. |
| `CoinsnapCore\Admin\SettingsPage` | Drop-in settings page renderer and registrar. |
| `CoinsnapCore\Admin\TransactionsPage` | Drop-in transactions list table. |
| `CoinsnapCore\Admin\LogsPage` | Drop-in log viewer. |
| `CoinsnapCore\Admin\AjaxHandlers` | Shared AJAX handlers for connection checks and BTCPay URL wizard. |
| `CoinsnapCore\Auth\BTCPayAuthorizer` | Builds authorization URLs and registers the callback endpoint. |
| `CoinsnapCore\Database\PaymentTable` | Creates/updates the payment table via `dbDelta`. |
| `CoinsnapCore\Rest\WebhookHelper` | Signature verification + webhook parsing for your REST routes. |
| `CoinsnapCore\Webhook\Registrar` | Connects your plugin's webhook at the provider and keeps its secret (`ensure()`): creates, moves or replaces only your own webhook. |
| `CoinsnapCore\Webhook\InvoiceCheck` | Amount records of created invoices; `purge()` of old ones, `delete_all()` for uninstall. |

---

## Full Integration Example

Here's a more complete example showing the canonical way to integrate coinsnap-core into a WordPress plugin.

```php
<?php
/**
 * Plugin Name: My Bitcoin Checkout
 * Version: 1.0.0
 * Requires PHP: 7.4
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'MBC_PLUGIN_FILE', __FILE__ );
define( 'MBC_PLUGIN_DIR',  plugin_dir_path( __FILE__ ) );
define( 'MBC_PLUGIN_URL',  plugin_dir_url( __FILE__ ) );

// 1. Register the bundled core (the newest copy on the site runs; use its classes and functions from plugins_loaded on).
require_once MBC_PLUGIN_DIR . 'vendor/coinsnap/coinsnap-core/coinsnap-core.php';

use CoinsnapCore\PluginInstance;
use CoinsnapCore\Util\ProviderFactory;
use CoinsnapCore\Util\Logger;
use CoinsnapCore\Admin\SettingsPage;
use CoinsnapCore\Admin\TransactionsPage;
use CoinsnapCore\Admin\AjaxHandlers;
use CoinsnapCore\Auth\BTCPayAuthorizer;
use CoinsnapCore\Database\PaymentTable;
use CoinsnapCore\Rest\WebhookHelper;
use CoinsnapCore\Webhook\Registrar;

class My_Bitcoin_Checkout {

    public PluginInstance $core;
    public Logger $logger;

    // 2. The plugin instance — plugin-specific config lives here.
    public static function make_core(): PluginInstance {
        return new PluginInstance( array(
            'plugin_name'              => 'My Bitcoin Checkout',
            'option_key'               => 'mbc_settings',
            'webhook_key'              => 'mbc_webhook',
            'table_suffix'             => 'mbc_payments',
            'rest_namespace'           => 'mbc/v1',
            'referral_code'            => 'YOUR_REFERRAL_CODE',
            'text_domain'              => 'my-bitcoin-checkout',
            'plugin_url'               => MBC_PLUGIN_URL,
            'plugin_dir'               => MBC_PLUGIN_DIR,
            'menu_slug'                => 'mbc',
            'btcpay_callback_endpoint' => 'mbc-btcpay-callback',
            'btcpay_app_name'          => 'My Bitcoin Checkout',
            'source_column'            => 'form_id',
            'log_dir_name'             => 'mbc-logs',
            'log_file_name'            => 'mbc.log',
            'webhook_events'           => array( 'New', 'Expired', 'Settled', 'Processing' ), // the default
            'plugin_icon_url'          => MBC_PLUGIN_URL . 'assets/img/icon.svg',
            'help_links' => array(
                array( 'url' => 'https://example.com/docs',    'label' => 'Documentation' ),
                array( 'url' => 'https://example.com/support', 'label' => 'Support' ),
            ),
        ) );
    }

    public function boot(): void {
        $this->core = self::make_core();

        $settings = SettingsPage::get_settings_for( $this->core );
        $this->logger = new Logger( 'mbc-logs', 'mbc.log', $settings['log_level'] ?? 'error' );

        // 3. Finish an activation that could not run on the core copy running then (see the activation hook below).
        if ( get_option( 'mbc_activation_pending' ) && coinsnap_core_usable() ) {
            PaymentTable::activate( $this->core );
            delete_option( 'mbc_activation_pending' );
        }

        // 4. Register BTCPay OAuth callback (handles the redirect from BTCPay).
        BTCPayAuthorizer::register_callback( $this->core );

        // 5. Register admin pages.
        add_action( 'admin_menu',  array( $this, 'register_admin_menu' ) );
        add_action( 'admin_init',  function () {
            SettingsPage::register_for( $this->core );
        } );
        add_action( 'admin_notices', function () {
            SettingsPage::maybe_show_setup_notice( $this->core );
        } );

        // 6. Register AJAX handlers (connection check + BTCPay URL wizard).
        add_action( 'wp_ajax_mbc_connection_check', function () {
            AjaxHandlers::handle_connection_check( $this->core );
        } );
        add_action( 'wp_ajax_mbc_btcpay_url', function () {
            AjaxHandlers::handle_btcpay_url( $this->core );
        } );

        // 7. Register REST routes for webhooks.
        add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

        // 8. Your plugin's own shortcodes, CPTs, forms, etc.
        add_shortcode( 'mbc_checkout', array( $this, 'render_checkout' ) );
    }

    public function register_admin_menu(): void {
        add_menu_page(
            'My Bitcoin Checkout',
            'Bitcoin Checkout',
            'manage_options',
            'mbc',
            function () { TransactionsPage::render_page_for( $this->core ); },
            'dashicons-money-alt',
            58
        );
        $settings_hook = add_submenu_page(
            'mbc',
            __( 'Settings', 'my-bitcoin-checkout' ),
            __( 'Settings', 'my-bitcoin-checkout' ),
            'manage_options',
            'mbc-settings',
            function () { SettingsPage::render_page_for( $this->core ); }
        );
        // Connect the webhook when an administrator opens the settings page. Creating a webhook replaces
        // the secret, so ensure() runs only for a user with manage_options; it checks nothing itself.
        add_action( 'load-' . $settings_hook, array( $this, 'connect_webhook' ) );
    }

    public function connect_webhook(): void {
        if ( ! current_user_can( 'manage_options' ) || ! SettingsPage::is_configured( $this->core ) ) {
            return;
        }
        // Lists the provider's webhooks; changes only this plugin's own webhook and only when needed
        // (moves it after a site URL change, or deletes it and creates a new one), and saves id, secret,
        // url and store_id under webhook_key. After a refusal it waits 5 minutes before asking again.
        $result = Registrar::ensure( $this->core );
        if ( ! $result['ok'] ) {
            add_action( 'admin_notices', function () use ( $result ) {
                echo '<div class="notice notice-error"><p>' . esc_html( 'Webhook not connected: ' . $result['reason'] ) . '</p></div>';
            } );
        }
    }

    public function register_rest_routes(): void {
        // The route Registrar::url( $this->core, 'coinsnap' ) points to: {rest_namespace}/webhook/{provider}.
        register_rest_route( $this->core->rest_namespace(), '/webhook/coinsnap', array(
            'methods'             => 'POST',
            // Public on purpose, but nothing runs unless the signature is valid. Rejections are logged.
            'permission_callback' => function ( WP_REST_Request $request ) {
                return WebhookHelper::check_request( $this->core, 'coinsnap', $request );
            },
            'callback'            => array( $this, 'handle_coinsnap_webhook' ),
        ) );
    }

    public function handle_coinsnap_webhook( WP_REST_Request $request ) {
        // The signature was checked in permission_callback.
        // Only the invoice id is used from the request; passing the instance makes
        // parse_webhook() ask the API whether the invoice is paid.
        $data   = json_decode( $request->get_body(), true ) ?: array();
        $parsed = WebhookHelper::parse_webhook( 'coinsnap', $data, $this->core );

        if ( $parsed['retry'] ) {
            // The API could not be reached: a 503 makes Coinsnap send the webhook again.
            return new WP_REST_Response( array( 'received' => false ), 503 );
        }
        // Fulfil only if the API says paid AND this call flipped the row (retries and replays change nothing).
        if ( $parsed['paid'] && PaymentTable::mark_paid_once( $this->core, $parsed['invoice_id'] ) ) {
            // Look the payment up by $parsed['invoice_id'] in your own records. Do not trust
            // anything else from the request body.
            do_action( 'mbc_payment_settled', $parsed['invoice_id'] );
        }

        return rest_ensure_response( array( 'received' => true ) );
    }

    public function render_checkout( $atts ): string {
        // Create an invoice when the form is submitted, render the payment QR, etc.
        $provider = ProviderFactory::create( $this->core );
        // ...
        return '<div>checkout form here</div>';
    }
}

add_action( 'plugins_loaded', function () {
    ( new My_Bitcoin_Checkout() )->boot();
} );

// Activation hook — at the top level, because inside plugins_loaded it never fires on activation.
// It runs after the other active plugins have loaded, possibly on an older core copy than yours:
// check coinsnap_core_usable() and use only core API that old copies have; otherwise defer to boot().
register_activation_hook( __FILE__, function () {
    if ( coinsnap_core_usable() ) {
        PaymentTable::activate( My_Bitcoin_Checkout::make_core() ); // creates the payments table
    } else {
        update_option( 'mbc_activation_pending', 1 );
    }
} );
```

On uninstall, remove the amount records core keeps for your invoices. `uninstall.php` runs after the other active plugins have loaded, possibly on an older core copy than yours, so check that the method exists:

```php
<?php
// uninstall.php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) exit;

require_once __DIR__ . '/vendor/coinsnap/coinsnap-core/coinsnap-core.php';

if ( function_exists( 'coinsnap_core_usable' ) && coinsnap_core_usable()
    && method_exists( '\CoinsnapCore\Webhook\InvoiceCheck', 'delete_all' ) ) {
    // Same option_key and table_suffix as in make_core(): they name the records and the payment table.
    $core = new \CoinsnapCore\PluginInstance( array( 'option_key' => 'mbc_settings', 'table_suffix' => 'mbc_payments' ) );
    \CoinsnapCore\Webhook\InvoiceCheck::delete_all( $core ); // records, their index and the scan cursor
}
delete_option( 'mbc_settings' );
delete_option( 'mbc_webhook' );
```

That's a complete plugin skeleton. Everything that's not specific to your product comes from `coinsnap-core`.

---

## Implementation Ideas

Coinsnap Core is the backbone for any plugin where "accept a Bitcoin payment and do something with the result" is part of the flow. Here are ideas to spark your imagination:

### Content & Community
- **Paywall** — gate posts, podcast episodes, or course lessons behind a satoshi payment.
- **Membership site** — recurring satoshi-priced tiers with auto-expiring access rows.
- **Tipping jar** — a "buy me a beer" widget that works with Lightning in <5s.
- **Premium comments** — pay a small fee to post a highlighted comment or AMA question.

### Commerce
- **Simple Bitcoin checkout** for digital downloads without WooCommerce overhead.
- **Invoice form** — freelancers send a link, client pays in BTC, you get notified.
- **Crowdfunding / goal tracker** — pool donations toward a target with a live progress bar.
- **Event ticket sales** with a unique QR code emailed on settlement.

### Engagement & Gamification
- **Bitcoin voting / polls** — pay-to-vote for fundraising or spam resistance.
- **Bounty board** — users post paid bounties, fulfillers claim them.
- **Pay-to-enter giveaways** with on-chain fairness proofs.
- **Shoutout / super-chat** — donors leave a message that appears on a public wall.

### Integrations
- **Gravity Forms / Formidable / WPForms add-on** — attach a Bitcoin payment step to any form.
- **Download Monitor add-on** — Bitcoin-gated downloads.
- **BuddyBoss / BuddyPress tie-in** — Bitcoin tipping between community members.

Each of these reuses the same four moving parts: `create_invoice()` → redirect → webhook → fulfillment. Coinsnap Core handles three of the four for you.

---

## Hooks & Filters

### Actions

| Hook | Args | Fires when |
|------|------|------------|
| `wpbn_coinsnap_response` | `$wp_remote_response`, `$form_id` | After any Coinsnap API call. Useful for debugging. |
| `wpbn_coinsnap_webhook_received` | `$request_body` | When a Coinsnap webhook arrives, before parsing. |
| `wpbn_btcpay_response` | `$wp_remote_response`, `$form_id` | After any BTCPay API call. |
| `wpbn_btcpay_webhook_received` | `$request_body` | When a BTCPay webhook arrives, before parsing. |

### Filters

| Hook | Args | Purpose |
|------|------|---------|
| `coinsnap_core_transaction_sources` | `array $sources` | Provide a list of `{id, title}` source objects for the Transactions page dropdown. |
| `coinsnap_core_transaction_source_label` | `string $label, int $source_id` | Resolve a source ID to a human-readable label. |

Example: if your plugin uses a custom post type as the "source" of each payment (an invoice form, a poll, a campaign), wire it up like this:

```php
add_filter( 'coinsnap_core_transaction_sources', function ( $sources ) {
    $posts = get_posts( array( 'post_type' => 'my_campaign', 'posts_per_page' => -1 ) );
    foreach ( $posts as $p ) {
        $sources[] = array( 'id' => $p->ID, 'title' => $p->post_title );
    }
    return $sources;
} );

add_filter( 'coinsnap_core_transaction_source_label', function ( $label, $source_id ) {
    $post = get_post( $source_id );
    return $post ? $post->post_title : $label;
}, 10, 2 );
```

---

## Database Schema

`PaymentTable::activate( $instance )` creates a table named `{wp_prefix}{table_suffix}` with this schema:

```sql
CREATE TABLE {prefix}{table_suffix} (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    source_id          BIGINT UNSIGNED NOT NULL,
    transaction_id     VARCHAR(190) NOT NULL,
    invoice_number     VARCHAR(190) NULL,
    customer_name      VARCHAR(190) NOT NULL,
    customer_email     VARCHAR(190) NOT NULL,
    customer_company   VARCHAR(190) NULL,
    amount             DOUBLE NOT NULL,
    currency           VARCHAR(10) NOT NULL,
    description        TEXT NULL,
    payment_provider   VARCHAR(50) NOT NULL,
    payment_invoice_id VARCHAR(190) NOT NULL,
    payment_status     VARCHAR(20) NOT NULL DEFAULT 'unpaid',
    payment_url        TEXT NULL,
    ip                 VARCHAR(64) NULL,
    user_agent         TEXT NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY source_id (source_id),
    KEY transaction_id (transaction_id),
    KEY payment_status (payment_status),
    UNIQUE KEY payment_invoice_id (payment_invoice_id)
);
```

`source_id` is where you stash the ID of whatever domain object the payment belongs to (a form, a post, a campaign, a poll option). The `source_column` config key on `PluginInstance` tells the Transactions page how to label this column in the admin UI.

---

## Webhook Flow

1. User submits your form → plugin calls `ProviderFactory::create($instance)->create_invoice(...)`.
2. User gets redirected to the Coinsnap/BTCPay checkout and pays.
3. Coinsnap/BTCPay POSTs to `{site}/wp-json/{rest_namespace}/webhook/{provider}` with a JSON body and an HMAC signature header.
4. Your REST route's `permission_callback` calls `WebhookHelper::check_request( $instance, $provider, $request )` — `false` (401) if the signature is missing, wrong, older than 5 minutes (Coinsnap), or no secret is stored. Each rejection is logged with a fixed reason. Signature checking cannot be turned off.
5. `WebhookHelper::parse_webhook( 'coinsnap', $data, $instance )` returns `{ invoice_id, paid, retry, type, metadata }`. `paid` comes from the payment server's API (settled, created by this plugin, matching the amount it asked for); without `$instance` it is always `false`. `metadata` is the raw request body and must not be trusted.
6. If `retry` is true, reply 503 so the webhook is sent again. Otherwise, if `paid`, call `PaymentTable::mark_paid_once( $instance, $invoice_id )` and fulfil only when it returns `true`; reply 200.

Webhook **registration**: call `Registrar::ensure( $instance )` (1.3.0 and later) from an admin action (capability and nonce checked first) or an admin page load, only on a request by a user with `manage_options`, never from a visitor's request. Creating a webhook replaces the secret, and `ensure()` does not check the capability itself (so cron or CLI code can decide for itself). The BTCPay "Connect" wizard calls it on its own (not forced).

```php
if ( current_user_can( 'manage_options' ) ) {
    $result = Registrar::ensure( $instance );        // or ensure( $instance, true ): delete ours, create a new one
    // $result: [ 'ok' => bool, 'changed' => bool, 'reason' => string, 'status' => int ]
    // Registrar::last_error( $instance ) keeps the reason of the last failure for a day.
}
```

`ensure()` reads the provider's webhook list and decides (guide rule 6.15: the secret is in the reply to the create call only; delete your old webhook before creating a new one, never leave a second one of your own behind). "Ours" is a listed webhook whose URL is exactly `Registrar::url( $instance, $provider )`; a *usable* saved record has a secret and names this store (or, written before 1.3.0, no store).

| Situation | What `ensure()` does |
|---|---|
| The list cannot be read (network error, 5xx, 401, 403, 429, any other 4xx, a 2xx answer that is not a JSON array) | Nothing is written to the provider or the record. |
| The usable record's webhook is listed under our URL, not forced | No API call (`changed` false). A record from before 1.3.0 is tied to the store. |
| The usable record's webhook is listed under another URL of this plugin's own route (site URL, permalinks or `ngrok_url` changed), not forced | Any other webhook under our URL is deleted, then the record's webhook is moved with a PUT of the URL and the events only. The saved secret is kept. |
| Nothing of ours is listed | One POST (create) with a new secret; the record is saved. |
| Ours is listed but no usable record names it (no record, another id, no secret, another store), or the record's own webhook is listed under our route while the record is not usable | Those webhooks are deleted, then one POST. |
| `ensure( $instance, true )` | Every webhook under our URL and the record's own webhook under our route are deleted (the record's last), then one POST. |

A PUT never carries a secret. Only webhooks under our exact URL, and the saved record's own id under this plugin's own route, are ever deleted: never another plugin's webhook. A DELETE answered 2xx or 404 counts as done; any other answer stops the run before the create and leaves the record as it is. If a DELETE was done and the create is then refused, the record for this provider is removed (`is_connected()` turns false) and `reason` says why. A created webhook's secret is 32 random bytes as 64 hex characters, or the one in the provider's reply when it sends one; the record `[ $provider => [ id, secret, url, store_id ] ]` is saved under the instance's `webhook_key` option (not autoloaded).

After a refused or failed request (or an unreadable list), `ensure()` waits: for 5 minutes (`Registrar::BACKOFF_SECONDS`, transient `<menu_slug>_webhook_backoff`) a call without `$force` asks nothing and returns `ok` false with the saved `reason` and `status`. A forced call ignores and clears the wait, a success clears it, and saving the settings with a changed provider, store ID, API key or host clears it (so does a key saved by the BTCPay "Connect" wizard). On failure `reason` says why (`API unavailable`, `refused`, `not configured`, or the provider's message as plain text, at most 200 characters, never containing a secret or the API key). The events come from the `webhook_events` config key (default `New`, `Expired`, `Settled`, `Processing`, in Coinsnap's names; BTCPay Server gets `InvoiceCreated` for `New` and `Invoice<Name>` for the others). Use a `webhook_key` unique to your plugin; another Coinsnap plugin using the same option name would overwrite your secret. `check_request()` refuses a webhook when the saved record belongs to another store than the one in the settings.

Plugins written for 1.2.0 and older call the provider's `check_webhook()` / `register_webhook()` and save the secret themselves; those methods are unchanged. A plugin that adopts `ensure()` stops calling them.

`ensure()` also runs `InvoiceCheck::purge( $instance )` at most once a day: it removes amount records older than 90 days (unpaid invoices' records are kept 365 days), with bounded work per run. A plugin without a payment table has no status to read, so its records are removed at `$days` (90 by default), unpaid or not; pass a larger `$days` if invoices may stay open longer. `InvoiceCheck::record()` keeps the per-plugin index at most 5000 entries even when nothing calls `purge()`: the oldest are then dropped from the index (down to 4000); their records stay and still count, but are no longer cleaned up.

---

## Settings

`SettingsPage::register_for()` registers the option with `sanitize_for()` as its sanitize callback (1.3.0 and later):

- Keys the form did not send keep their stored values; an empty API key field keeps the stored key.
- BTCPay host, store ID and API key change together. A BTCPay key typed into the form is checked with the server (`GET /api/v1/api-keys/current`) when it or the host differs from the stored one, by the same rule as the "Connect" wizard (`BTCPayAuthorizer::acceptable_key_store()`). If the key has more rights than the plugin needs, not the ones it needs, belongs to another store than the one set, or the server cannot be reached, none of the three changes and a settings error says why; the form's other fields are saved. A new host without a key drops the stored key; it is never sent to the new host.
- A changed provider, store ID, API key or host clears the webhook back-off of `Registrar::ensure()`, so corrected credentials are tried at once.
- `SettingsPage::update_settings_for()` in an admin request runs the same callback: with a changed `btcpay_host` and the stored key kept, that key is sent to the new host to be checked. Clear `btcpay_api_key` in the data if it must not be.

---

## BTCPay Authorization Flow

1. Admin enters their BTCPay server URL on the settings page and clicks "Authorize".
2. JS calls the `mbc_btcpay_url` AJAX action → `AjaxHandlers::handle_btcpay_url()` builds the `/api-keys/authorize` URL with the required permissions and a redirect back to your site.
3. Admin clicks through on BTCPay's site, approves the requested permissions, and is redirected to `{site}/?{btcpay_callback_endpoint}=1` with the new API key in the POST body.
4. `BTCPayAuthorizer::register_callback( $instance )` handles the redirect, merges `btcpay_api_key` and `btcpay_store_id` into your plugin's options, connects the webhook with `Registrar::ensure( $instance )` (1.3.0 and later, not forced: a webhook of ours that the saved record already names is kept), and bounces back to the settings page. Only a one-time `state` handed out to an administrator is accepted; a missing, unknown or reused one gets 403 and nothing else happens.

Required BTCPay permissions (set in `BTCPayAuthorizer::REQUIRED_PERMISSIONS`):

- `btcpay.store.canviewinvoices`
- `btcpay.store.cancreateinvoice`
- `btcpay.store.canviewstoresettings`
- `btcpay.store.webhooks.canmodifywebhooks`

The callback accepts the key only with the one-time `state` issued by `handle_btcpay_url()`, reads the key's permissions from BTCPay (`GET /api/v1/api-keys/current`), and saves it only if every permission is one of the above for a single store (`BTCPayAuthorizer::acceptable_key_store()`). Unrestricted, server-wide or multi-store keys are refused.

---

## FAQ

**Can I use just one piece of Coinsnap Core without adopting the whole thing?**
Yes. The classes are loosely coupled. You can use only `HttpClient` and `ExchangeRates` without ever touching `SettingsPage` or `TransactionsPage`. Start small, adopt more as you need it.

**What happens if two plugins bundle different versions of coinsnap-core?**
The newest copy that the site's PHP version can run is used, whatever the plugin load order, provided no plugin uses a `CoinsnapCore\` class or calls `coinsnap_core_active()`, `coinsnap_core_usable()` or `coinsnap_core_outdated()` before `plugins_loaded` (see [Using core from a plugin](#using-core-from-a-plugin)). If an older copy runs anyway, for example a plugin with core 1.1.1 or older loaded its classes first, administrators see a notice naming that plugin's folder, and `coinsnap_core_usable()` tells your plugin whether the running copy can take payments. Keep your bundled version up to date with `composer update coinsnap/coinsnap-core`.

**Does this work with WooCommerce?**
Coinsnap publishes a separate WooCommerce gateway plugin — don't use `coinsnap-core` for that. Use `coinsnap-core` when you're building *non-WooCommerce* payment experiences (paywalls, donations, custom checkouts).

**Can I add a third payment provider (e.g. OpenNode, Strike)?**
Yes. Implement `CoinsnapCore\Interfaces\PaymentProviderInterface` in your own class, then override `ProviderFactory::create()` or fork it. The interface is deliberately thin.

**Why Kraken for exchange rates?**
Public, no auth, reliable uptime. The rates are kept for ten minutes per site (1.4.0 and later), so a page with a payment form does not wait on Kraken. If Kraken is down or rate-limited, `ExchangeRates::load_rates()` returns the last rates it got and asks again a minute later; on a site that never got rates it returns `{ result: false, error: 'ratesLoadingError' }` — your plugin should handle that gracefully.

**How do I test webhooks locally?**
Run your dev site through ngrok, then set the `ngrok_url` setting value temporarily. `Registrar::url()` then puts that address in place of the site's home address in the webhook URL (`rest_url()` otherwise), and the next `Registrar::ensure()` moves your webhook there; set it back and run `ensure()` again afterwards. Plugins still on the older `CoinsnapProvider::register_webhook()` get the same override there (BTCPay's `register_webhook()` has none).

---

## Contributing

Issues and pull requests are welcome. Please:

- Follow WordPress coding standards.
- Add/update PHPDoc for public methods.
- Keep the registration contract stable: `$GLOBALS['coinsnap_core_copies']`, `$GLOBALS['coinsnap_core_php_min']` and the meaning of `coinsnap_core_active()`, `coinsnap_core_usable()` and `coinsnap_core_outdated()`. The first copy of 1.2.0 or later included on a site defines these functions for every later copy, so core must remain safe to bundle in many plugins.
- Don't introduce a singleton. `PluginInstance` is the only "identity" the core has.

---

## License

GPL-2.0-or-later. See [LICENSE](LICENSE) for details.

---

## Credits

Built by the [Coinsnap](https://coinsnap.io) team. Kraken public API used for exchange rates. BTCPay Server is an independent project — thanks to its maintainers for an excellent open-source payment processor.
