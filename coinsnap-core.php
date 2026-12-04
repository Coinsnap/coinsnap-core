<?php
/**
 * Plugin Name: Coinsnap Core
 * Description: Shared payment infrastructure for Coinsnap WordPress plugins.
 * Version: 1.3.0
 * Requires PHP: 7.4
 * Author: Coinsnap
 * Author URI: https://coinsnap.io
 * License: GPL-2.0-or-later
 * Text Domain: coinsnap-core
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Several plugins may each bundle a copy of this library. Every copy registers itself here,
 * with the minimum PHP version it needs; the newest registered copy that the running PHP can run is
 * the one whose classes are loaded (see coinsnap_core_active()).
 */
( static function ( string $version, string $file, string $php_min ): void {
	$dir = dirname( $file );
	if ( ! isset( $GLOBALS['coinsnap_core_copies'][ $version ] ) ) {
		$GLOBALS['coinsnap_core_copies'][ $version ] = $dir;
		$GLOBALS['coinsnap_core_php_min'][ $version ] = $php_min;
	}

	/*
	 * Deprecated: these describe the first bundled copy included, not necessarily the active one.
	 * Use coinsnap_core_active() instead.
	 */
	if ( ! defined( 'COINSNAP_CORE_VERSION' ) ) {
		define( 'COINSNAP_CORE_VERSION', $version );
		define( 'COINSNAP_CORE_PLUGIN_FILE', $file );
		define( 'COINSNAP_CORE_PLUGIN_DIR', plugin_dir_path( $file ) );
		define( 'COINSNAP_CORE_PLUGIN_URL', plugin_dir_url( $file ) );
	}
	if ( ! defined( 'COINSNAP_CORE_PHP_VERSION' ) ) {
		define( 'COINSNAP_CORE_PHP_VERSION', $php_min );
	}
} )( '1.3.0', __FILE__, '7.4' );

// Defined once, by the first copy of 1.2.0 or later that is included. Must keep its meaning in later versions.
if ( ! function_exists( 'coinsnap_core_active' ) ) {

	/*
	 * Legacy: an old (<= 1.1.1) copy was included before this one and some of its classes are already in memory.
	 * That copy keeps running for this request, so no class may come from a newer copy. Captured once, here.
	 */
	$GLOBALS['coinsnap_core_legacy'] = ( static function (): bool {
		foreach ( array_merge( get_declared_classes(), get_declared_interfaces() ) as $declared ) {
			if ( 0 === strncasecmp( $declared, 'CoinsnapCore\\', 13 ) ) {
				return true;
			}
		}
		return false;
	} )();

	/**
	 * The bundled copy whose classes are loaded: the highest registered version whose minimum PHP is met
	 * (the highest registered version if none can run; then nothing loads), or, in the legacy case, the
	 * old copy already running. The first call freezes the choice.
	 *
	 * @return array{version: string, dir: string, url: string, legacy: bool} dir and url end with a slash
	 *         (legacy without the old copy's constants: version '0.0.0', dir and url '').
	 */
	function coinsnap_core_active(): array {
		static $active = null;
		if ( null === $active && ! empty( $GLOBALS['coinsnap_core_legacy'] ) ) {
			// The old bootstrap defined these constants. If this file defined them, the classes came from elsewhere.
			$known = defined( 'COINSNAP_CORE_VERSION' ) && defined( 'COINSNAP_CORE_PLUGIN_DIR' ) && defined( 'COINSNAP_CORE_PLUGIN_URL' )
				&& ! ( defined( 'COINSNAP_CORE_PLUGIN_FILE' ) && __FILE__ === COINSNAP_CORE_PLUGIN_FILE );
			$active = array(
				'version' => $known ? (string) COINSNAP_CORE_VERSION : '0.0.0',
				'dir'     => $known ? (string) COINSNAP_CORE_PLUGIN_DIR : '',
				'url'     => $known ? (string) COINSNAP_CORE_PLUGIN_URL : '',
				'legacy'  => true,
			);
		}
		if ( null === $active ) {
			$version  = '';
			$runnable = '';
			foreach ( array_keys( $GLOBALS['coinsnap_core_copies'] ) as $candidate ) {
				$candidate = (string) $candidate;
				if ( '' === $version || version_compare( $candidate, $version, '>' ) ) {
					$version = $candidate;
				}
				$php_min = (string) ( $GLOBALS['coinsnap_core_php_min'][ $candidate ] ?? '' );
				if ( version_compare( PHP_VERSION, $php_min, '>=' ) && ( '' === $runnable || version_compare( $candidate, $runnable, '>' ) ) ) {
					$runnable = $candidate;
				}
			}
			if ( '' !== $runnable ) {
				$version = $runnable;
			}
			$dir    = $GLOBALS['coinsnap_core_copies'][ $version ];
			$active = array(
				'version' => $version,
				'dir'     => $dir . '/',
				'url'     => plugin_dir_url( $dir . '/coinsnap-core.php' ),
				'legacy'  => false,
			);
		}
		return $active;
	}

	/**
	 * Whether the running copy is recent enough for a plugin to take payments with it (1.1.0 or later).
	 */
	function coinsnap_core_usable(): bool {
		return version_compare( coinsnap_core_active()['version'], '1.1.0', '>=' );
	}

	/**
	 * A copy newer than the running one is registered: an old copy is running (legacy), the choice was
	 * frozen before the newer copy was included, or the newer copy needs a newer PHP.
	 *
	 * plugin: the folder directly under the plugins directory that holds the running copy; for a copy
	 * outside the plugins directory, its path as plugin_basename() returns it.
	 *
	 * @return array{running: string, newest: string, running_dir: string, plugin: string}|array{} Empty when the newest copy runs.
	 */
	function coinsnap_core_outdated(): array {
		$active = coinsnap_core_active();
		$newest = $active['version'];
		foreach ( array_keys( $GLOBALS['coinsnap_core_copies'] ) as $candidate ) {
			$candidate = (string) $candidate;
			if ( version_compare( $candidate, $newest, '>' ) ) {
				$newest = $candidate;
			}
		}
		if ( $newest === $active['version'] ) {
			return array();
		}
		$plugin = '';
		if ( '' !== $active['dir'] ) {
			$plugin = plugin_basename( $active['dir'] );
			$folder = explode( '/', $plugin )[0];
			$real   = realpath( $active['dir'] );
			if ( '' !== $folder && false !== $real && defined( 'WP_PLUGIN_DIR' ) && realpath( WP_PLUGIN_DIR . '/' . $plugin ) === $real ) {
				$plugin = $folder;
			}
		}
		return array(
			'running'     => $active['version'],
			'newest'      => $newest,
			'running_dir' => $active['dir'],
			'plugin'      => $plugin,
		);
	}

	// Outdated copy running: tell administrators which plugin carries it, if updating that plugin helps.
	add_action( 'admin_notices', function () {
		$outdated = coinsnap_core_outdated();
		if ( array() === $outdated || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// The newest copy newer than the running one that this PHP can run; none: updating would not help.
		$target = '';
		foreach ( array_keys( $GLOBALS['coinsnap_core_copies'] ) as $candidate ) {
			$candidate = (string) $candidate;
			if ( version_compare( $candidate, $outdated['running'], '>' )
				&& version_compare( PHP_VERSION, (string) ( $GLOBALS['coinsnap_core_php_min'][ $candidate ] ?? '' ), '>=' )
				&& ( '' === $target || version_compare( $candidate, $target, '>' ) ) ) {
				$target = $candidate;
			}
		}
		if ( '' === $target ) {
			return;
		}
		$usable = coinsnap_core_usable();
		echo '<div class="notice ' . ( $usable ? 'notice-warning' : 'notice-error' ) . '"><p>';
		printf(
			/* translators: 1: plugin folder name 2: running library version 3: newest library version */
			esc_html__( 'The plugin in the folder "%1$s" carries an older Coinsnap payment library (%2$s). Update it, so that all Coinsnap plugins on this site use version %3$s.', 'coinsnap-core' ),
			esc_html( $outdated['plugin'] ),
			esc_html( $outdated['running'] ),
			esc_html( $target )
		);
		if ( ! $usable ) {
			echo ' ' . esc_html__( 'Until then, Coinsnap plugins that need the newer library do not take payments.', 'coinsnap-core' );
		}
		echo '</p></div>';
	} );

	// PHP version check: when no registered copy can run on this PHP, nothing loads and admins see a notice.
	// A legacy copy has no entry here; it checks its own minimum.
	add_action( 'admin_notices', function () {
		$php_min = $GLOBALS['coinsnap_core_php_min'][ coinsnap_core_active()['version'] ] ?? null;
		if ( null === $php_min || version_compare( PHP_VERSION, $php_min, '>=' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>';
		printf(
			/* translators: 1: required PHP version 2: current PHP version */
			esc_html__( 'Coinsnap Core requires PHP %1$s or higher. You are running %2$s.', 'coinsnap-core' ),
			esc_html( $php_min ),
			esc_html( PHP_VERSION )
		);
		echo '</p></div>';
	} );

	// Shared constants for backward compatibility with existing plugins.
	if ( ! defined( 'COINSNAP_SERVER_URL' ) ) {
		define( 'COINSNAP_SERVER_URL', 'https://app.coinsnap.io' );
	}
	if ( ! defined( 'COINSNAP_API_PATH' ) ) {
		define( 'COINSNAP_API_PATH', '/api/v1/' );
	}
	if ( ! defined( 'COINSNAP_SERVER_PATH' ) ) {
		define( 'COINSNAP_SERVER_PATH', 'stores' );
	}
	if ( ! defined( 'COINSNAP_CURRENCIES' ) ) {
		define( 'COINSNAP_CURRENCIES', array( 'EUR', 'USD', 'SATS', 'BTC', 'CAD', 'JPY', 'GBP', 'CHF', 'RUB' ) );
	}

	// When invoice records started: invoices created before then are accepted only shortly after (see InvoiceCheck).
	add_action( 'init', function () {
		if ( ! get_option( 'coinsnap_core_records_since' ) ) {
			update_option( 'coinsnap_core_records_since', time(), true );
		}
	} );

	// Autoloader, prepended so it runs before the autoloader of an old (<= 1.1.1) copy.
	spl_autoload_register( function ( $class ) {
		static $map = null;

		$prefix = 'CoinsnapCore\\';
		if ( strpos( $class, $prefix ) !== 0 ) {
			return;
		}
		$active = coinsnap_core_active();
		// Legacy: the old copy's own autoloader loads its classes, from its src/ (which has no class-map.php).
		if ( $active['legacy'] ) {
			return;
		}
		if ( version_compare( PHP_VERSION, $GLOBALS['coinsnap_core_php_min'][ $active['version'] ], '<' ) ) {
			return;
		}

		$src = $active['dir'] . 'src/';
		if ( null === $map ) {
			$map = require $src . 'class-map.php';
		}

		$relative = substr( $class, strlen( $prefix ) );
		if ( isset( $map[ $relative ] ) ) {
			$file = $src . $map[ $relative ] . '.php';
		} else {
			// Fallback: convert namespace separators to directory separators.
			$file = $src . str_replace( '\\', '/', $relative ) . '.php';
		}

		if ( file_exists( $file ) ) {
			require_once $file;
		}
	}, true, true );
}
