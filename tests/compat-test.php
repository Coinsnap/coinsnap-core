<?php
// Compatibility test: code written against the public API of core 1.0.0 and 1.1.1 still finds every class and method it calls.
// The fixtures list every public method of every class and interface under src/ of those releases.
// Usage: php tests/compat-test.php [/path/to/coinsnap-core]
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }

$CORE = rtrim($argv[1] ?? dirname(__DIR__), '/');
require __DIR__ . '/stubs.php';
require $CORE . '/coinsnap-core.php';

use CoinsnapCore\PluginInstance;
use CoinsnapCore\Rest\WebhookHelper;
use CoinsnapCore\Admin\SettingsPage;

$pass = 0; $fail = 0;
function t(string $name, bool $ok) { global $pass, $fail; if ($ok) { $pass++; } else { $fail++; echo "FAIL: $name\n"; } }

// ---------- Every public method of 1.0.0 and 1.1.1 ----------
foreach (['1.0.0', '1.1.1'] as $version) {
    $api = json_decode((string) file_get_contents(__DIR__ . "/fixtures/public-api-$version.json"), true);
    t("$version fixture loaded", is_array($api) && count($api) > 0);
    foreach ($api as $class => $methods) {
        t("$version $class exists", class_exists($class) || interface_exists($class));
        if (!class_exists($class) && !interface_exists($class)) { continue; }
        foreach ($methods as $method => $f) {
            $name = "$version $class::$method";
            $exists = method_exists($class, $method);
            t("$name exists", $exists);
            if (!$exists) { continue; }
            $m = new ReflectionMethod($class, $method);
            t("$name still public", $m->isPublic());
            t("$name static unchanged", $m->isStatic() === $f['static']);
            t("$name callable with the old arguments (required)", $m->getNumberOfRequiredParameters() <= $f['required']);
            t("$name callable with the old arguments (total)", $m->getNumberOfParameters() >= $f['total']);
        }
    }
}

// ---------- Behaviour an old caller depends on ----------
$r = WebhookHelper::parse_webhook('coinsnap', ['type' => 'Settled', 'invoiceId' => 'x']);
t('1.0.0-style: parse_webhook without an instance does not mark paid', $r['paid'] === false);

$old = new PluginInstance(['option_key' => 'o']);
t('1.0.0-style: PluginInstance without plugin_url uses the active copy url', $old->get('plugin_url') === coinsnap_core_active()['url']);

$GLOBALS['opts'] = [];
$s = SettingsPage::get_settings_for($old);
t('1.1.0-style: get_settings_for keeps webhook verification on', $s['disable_webhook_verification'] === false);

echo "\n$pass passed, $fail failed (PHP " . PHP_VERSION . ")\n";
exit($fail > 0 ? 1 : 0);
