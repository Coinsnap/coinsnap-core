<?php
// Tests for the newest-wins loader: several bundled copies of the core, in any include order.
// Each scenario runs in its own PHP process, because constants and functions cannot be reset.
// Usage: php tests/loader-test.php [/path/to/coinsnap-core]
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
error_reporting(-1);
ini_set('display_errors', '1');

$CORE = rtrim($argv[1] ?? dirname(__DIR__), '/');
$pass = 0; $fail = 0;
function t(string $name, bool $ok) { global $pass, $fail; if ($ok) { $pass++; } else { $fail++; echo "FAIL: $name\n"; } }

// The repo's own version, read from its bootstrap so a later version bump needs no test change.
preg_match('/^\s*\*\s*Version:\s*(\S+)/m', (string) file_get_contents("$CORE/coinsnap-core.php"), $m);
$REPO_VERSION = $m[1] ?? '';
t('repo version read from coinsnap-core.php', $REPO_VERSION !== '');

$TMP = sys_get_temp_dir() . '/coinsnap-loader-test-' . getmypid();
@mkdir($TMP, 0777, true);

function copy_tree(string $from, string $to): void {
    @mkdir($to, 0777, true);
    foreach (scandir($from) as $f) {
        if ($f === '.' || $f === '..') { continue; }
        is_dir("$from/$f") ? copy_tree("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
    }
}
function remove_tree(string $dir): void {
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') { continue; }
        is_dir("$dir/$f") ? remove_tree("$dir/$f") : unlink("$dir/$f");
    }
    rmdir($dir);
}
// Rewrite the version in a bootstrap: the header line and every quoted literal of the repo's version.
function set_version(string $php, string $from, string $to): string {
    $php = preg_replace('/^(\s*\*\s*Version:\s*)' . preg_quote($from, '/') . '\s*$/m', '${1}' . $to, $php);
    return str_replace("'" . $from . "'", "'" . $to . "'", $php);
}
// Mark the copy's PluginInstance so a scenario can tell which copy a class came from.
function mark_copy(string $dir, string $marker): void {
    $file = "$dir/src/class-plugin-instance.php";
    $src = rtrim((string) file_get_contents($file));
    $src = substr($src, 0, -1) . "\n\tconst FIXTURE = '" . $marker . "';\n}\n";
    file_put_contents($file, $src);
}
// A copy of the current core at $version, in <tmp>/<name>/, optionally with another minimum PHP version.
function make_copy(string $version, string $name = '', string $php_min = ''): string {
    global $CORE, $TMP, $REPO_VERSION;
    $dir = "$TMP/" . ($name !== '' ? $name : "copy-$version");
    copy_tree("$CORE/src", "$dir/src");
    copy_tree("$CORE/assets", "$dir/assets");
    $php = set_version((string) file_get_contents("$CORE/coinsnap-core.php"), $REPO_VERSION, $version);
    if ($php_min !== '') {
        // The minimum PHP is the last argument of the registration call: ( '<version>', __FILE__, '<php min>' ).
        $php = preg_replace("/(__FILE__,\\s*)'[^']*'(\\s*\\)\\s*;)/", "\${1}'" . $php_min . "'\${2}", $php, 1, $n);
        t("fixture $version: minimum PHP rewritten to $php_min", $n === 1);
    }
    file_put_contents("$dir/coinsnap-core.php", $php);
    mark_copy($dir, $name !== '' ? $name : $version);
    return $dir;
}
// A copy with an old bootstrap (1.0.0 or 1.1.1), which returns early when COINSNAP_CORE_VERSION is defined.
// It loads the current src/: the old autoloader maps PluginInstance to the same file name, which is all the scenarios use.
function make_old_copy(string $version): string {
    global $CORE, $TMP;
    $fixture = $version === '1.0.0' ? '1.0.0' : '1.1.1';
    $dir = "$TMP/copy-$version";
    copy_tree("$CORE/src", "$dir/src");
    copy_tree("$CORE/assets", "$dir/assets");
    file_put_contents("$dir/coinsnap-core.php", set_version((string) file_get_contents(__DIR__ . "/fixtures/coinsnap-core-$fixture.php.txt"), $fixture, $version));
    mark_copy($dir, $version);
    return $dir;
}

// Runs $body after including each copy's bootstrap in order. Returns [decoded JSON or null, raw output].
// An entry ['php' => '...'] in $dirs is code run at that point, between the includes.
function run_scenario(array $dirs, string $body): array {
    global $TMP;
    $includes = '';
    foreach ($dirs as $d) {
        $includes .= is_array($d) ? $d['php'] . "\n" : 'require ' . var_export("$d/coinsnap-core.php", true) . ";\n";
    }
    $script = <<<'PHP'
<?php
error_reporting(-1);
ini_set('display_errors', '1');
define('ABSPATH', '/tmp/wp/');
$GLOBALS['opts'] = [];
function add_action($hook, $cb = null, ...$a) { $GLOBALS['actions'][$hook][] = $cb; }
function get_option($k, $d = false) { return $GLOBALS['opts'][$k] ?? $d; }
function update_option($k, $v, $a = null) { $GLOBALS['opts'][$k] = $v; return true; }
function plugin_dir_path($f) { return dirname($f) . '/'; }
function plugin_dir_url($f) { return 'https://example.test/' . basename(dirname($f)) . '/'; }
function esc_html__($s, $d = null) { return $s; }
function esc_html($s) { return $s; }
function current_user_can($c) { return ($GLOBALS['can'] ?? true) && $c === 'manage_options'; }
function active() { return function_exists('coinsnap_core_active') ? coinsnap_core_active() : null; }
function notices() { ob_start(); foreach ($GLOBALS['actions']['admin_notices'] ?? [] as $cb) { $cb(); } return ob_get_clean(); }

PHP;
    $file = "$TMP/scenario-" . md5($includes . $body) . '.php';
    file_put_contents($file, $script . $includes . $body . "\n");
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $out);
    $raw = implode("\n", $out);
    $json = count($out) === 1 ? json_decode($out[0], true) : null;
    return [is_array($json) ? $json : null, $raw];
}
function check_clean(string $name, ?array $r, string $raw): void {
    t("$name: one JSON line, no other output", $r !== null);
    if ($r === null) { echo "  output: $raw\n"; }
}

$report = 'echo json_encode(["fixture" => \CoinsnapCore\PluginInstance::FIXTURE, "active" => active(), "version_const" => COINSNAP_CORE_VERSION]);';

// new 1.2.0 then new 1.3.0
[$r, $raw] = run_scenario([make_copy('1.2.0'), make_copy('1.3.0')], $report);
check_clean('1.2.0 then 1.3.0', $r, $raw);
t('1.2.0 then 1.3.0: class from 1.3.0', ($r['fixture'] ?? null) === '1.3.0');
t('1.2.0 then 1.3.0: active version 1.3.0', ($r['active']['version'] ?? null) === '1.3.0');
t('1.2.0 then 1.3.0: legacy false', ($r['active']['legacy'] ?? null) === false);

// new 1.3.0 then new 1.2.0
[$r, $raw] = run_scenario([make_copy('1.3.0'), make_copy('1.2.0')], $report);
check_clean('1.3.0 then 1.2.0', $r, $raw);
t('1.3.0 then 1.2.0: class from 1.3.0', ($r['fixture'] ?? null) === '1.3.0');
t('1.3.0 then 1.2.0: active dir is copy-1.3.0/', substr((string) ($r['active']['dir'] ?? ''), -strlen('copy-1.3.0/')) === 'copy-1.3.0/');

// same version twice
[$r, $raw] = run_scenario([make_copy('1.2.0', 'copy-a'), make_copy('1.2.0', 'copy-b')], $report);
check_clean('same version twice (no warning output)', $r, $raw);
t('same version twice: class from copy-a', ($r['fixture'] ?? null) === 'copy-a');

// old 1.1.1 then new 1.2.0
[$r, $raw] = run_scenario([make_old_copy('1.1.1'), make_copy('1.2.0')], $report);
check_clean('old 1.1.1 then 1.2.0', $r, $raw);
t('old 1.1.1 then 1.2.0: class from 1.2.0', ($r['fixture'] ?? null) === '1.2.0');
t('old 1.1.1 then 1.2.0: legacy false', ($r['active']['legacy'] ?? null) === false);
t('old 1.1.1 then 1.2.0: COINSNAP_CORE_VERSION is 1.1.1', ($r['version_const'] ?? null) === '1.1.1');

// new 1.2.0 then old 1.1.1
[$r, $raw] = run_scenario([make_copy('1.2.0'), make_old_copy('1.1.1')], $report);
check_clean('1.2.0 then old 1.1.1', $r, $raw);
t('1.2.0 then old 1.1.1: class from 1.2.0', ($r['fixture'] ?? null) === '1.2.0');
t('1.2.0 then old 1.1.1: COINSNAP_CORE_VERSION is 1.2.0', ($r['version_const'] ?? null) === '1.2.0');

// single copy: url and the PluginInstance defaults come from the active copy
[$r, $raw] = run_scenario([make_copy('1.2.0')], 'echo json_encode(["active" => active(), "url" => (new \CoinsnapCore\PluginInstance([]))->get("plugin_url"), "dir" => (new \CoinsnapCore\PluginInstance([]))->get("plugin_dir")]);');
check_clean('single copy', $r, $raw);
t('single copy: active url', ($r['active']['url'] ?? null) === 'https://example.test/copy-1.2.0/');
t('single copy: plugin_url default is the active url', isset($r['active']['url']) && ($r['url'] ?? null) === $r['active']['url']);
t('single copy: plugin_dir default is the active dir', isset($r['active']['dir']) && ($r['dir'] ?? null) === $r['active']['dir']);
t('single copy: active dir ends with a slash', substr((string) ($r['active']['dir'] ?? ''), -1) === '/');

// class not in the map
[$r, $raw] = run_scenario([make_copy('1.2.0')], 'echo json_encode(["exists" => class_exists("CoinsnapCore\\\\Nope")]);');
check_clean('unknown class', $r, $raw);
t('unknown class: class_exists false', ($r['exists'] ?? null) === false);

// version_compare, not string compare
[$r, $raw] = run_scenario([make_copy('1.9.0'), make_copy('1.10.0')], $report);
check_clean('1.9.0 and 1.10.0', $r, $raw);
t('1.9.0 and 1.10.0: class from 1.10.0', ($r['fixture'] ?? null) === '1.10.0');
t('1.9.0 and 1.10.0: active version 1.10.0', ($r['active']['version'] ?? null) === '1.10.0');

// Minimum PHP of the active copy is enforced: no class loads and the admin notice names both versions.
$minimum = 'echo json_encode(["exists" => class_exists("CoinsnapCore\\\\PluginInstance"), "notice" => notices(), "active" => active()]);';
[$r, $raw] = run_scenario([make_copy('1.2.0', 'copy-php99', '99.0')], $minimum);
check_clean('active copy needs PHP 99.0', $r, $raw);
t('active copy needs PHP 99.0: no class loads', ($r['exists'] ?? null) === false);
t('active copy needs PHP 99.0: notice names required and running PHP', strpos((string) ($r['notice'] ?? ''), 'requires PHP 99.0') !== false && strpos((string) ($r['notice'] ?? ''), 'running ' . PHP_VERSION) !== false);

[$r, $raw] = run_scenario([make_copy('1.2.0', 'copy-1.2.0-php74', '7.4'), make_copy('1.3.0', 'copy-1.3.0-php99', '99.0')], $minimum);
check_clean('1.2.0 (PHP 7.4) then 1.3.0 (PHP 99.0)', $r, $raw);
t('1.2.0 (PHP 7.4) then 1.3.0 (PHP 99.0): 1.3.0 is active', ($r['active']['version'] ?? null) === '1.3.0');
t('1.2.0 (PHP 7.4) then 1.3.0 (PHP 99.0): its minimum is enforced, no class loads', ($r['exists'] ?? null) === false);
t('1.2.0 (PHP 7.4) then 1.3.0 (PHP 99.0): notice names PHP 99.0', strpos((string) ($r['notice'] ?? ''), 'requires PHP 99.0') !== false);

[$r, $raw] = run_scenario([make_copy('1.3.0', 'copy-1.3.0-php74', '7.4'), make_copy('1.2.0', 'copy-1.2.0-php99', '99.0')], $minimum);
check_clean('1.3.0 (PHP 7.4) then 1.2.0 (PHP 99.0)', $r, $raw);
t('1.3.0 (PHP 7.4) then 1.2.0 (PHP 99.0): classes load', ($r['exists'] ?? null) === true);
t('1.3.0 (PHP 7.4) then 1.2.0 (PHP 99.0): no notice', ($r['notice'] ?? null) === '');

// An older copy is already running: its classes were loaded before the first new copy was included.
$use_class = ['php' => 'class_exists("CoinsnapCore\\\\PluginInstance");'];
$outdated  = 'echo json_encode(["fixture" => \CoinsnapCore\PluginInstance::FIXTURE, "active" => active(), "usable" => coinsnap_core_usable(), "outdated" => coinsnap_core_outdated(), "notice" => notices()]);';

$old100 = make_old_copy('1.0.0');
$old100_real = realpath($old100); // The bootstrap's __FILE__ is the resolved path (the temp dir may be behind a symlink).
[$r, $raw] = run_scenario([$old100, $use_class, make_copy('1.2.0')], $outdated);
check_clean('old 1.0.0 used, then 1.2.0', $r, $raw);
t('old 1.0.0 used, then 1.2.0: class from 1.0.0', ($r['fixture'] ?? null) === '1.0.0');
t('old 1.0.0 used, then 1.2.0: legacy true', ($r['active']['legacy'] ?? null) === true);
t('old 1.0.0 used, then 1.2.0: active version 1.0.0', ($r['active']['version'] ?? null) === '1.0.0');
t('old 1.0.0 used, then 1.2.0: active dir and url of the old copy', ($r['active']['dir'] ?? null) === "$old100_real/" && ($r['active']['url'] ?? null) === 'https://example.test/copy-1.0.0/');
t('old 1.0.0 used, then 1.2.0: not usable', ($r['usable'] ?? null) === false);
t('old 1.0.0 used, then 1.2.0: outdated', ($r['outdated'] ?? null) === ['running' => '1.0.0', 'newest' => '1.2.0', 'running_dir' => "$old100_real/"]);

$old111 = make_old_copy('1.1.1');
[$r, $raw] = run_scenario([$old111, $use_class, make_copy('1.2.0')], $outdated);
check_clean('old 1.1.1 used, then 1.2.0', $r, $raw);
t('old 1.1.1 used, then 1.2.0: class from 1.1.1', ($r['fixture'] ?? null) === '1.1.1');
t('old 1.1.1 used, then 1.2.0: legacy true', ($r['active']['legacy'] ?? null) === true);
t('old 1.1.1 used, then 1.2.0: usable', ($r['usable'] ?? null) === true);
t('old 1.1.1 used, then 1.2.0: outdated newest 1.2.0', ($r['outdated']['newest'] ?? null) === '1.2.0' && ($r['outdated']['running'] ?? null) === '1.1.1');

// Review Focus 1: the choice was frozen by a class load before a newer copy was included.
[$r, $raw] = run_scenario([make_copy('1.2.0'), $use_class, make_copy('1.3.0')], $outdated);
check_clean('1.2.0 used, then 1.3.0', $r, $raw);
t('1.2.0 used, then 1.3.0: active stays 1.2.0', ($r['active']['version'] ?? null) === '1.2.0' && ($r['fixture'] ?? null) === '1.2.0');
t('1.2.0 used, then 1.3.0: legacy false', ($r['active']['legacy'] ?? null) === false);
t('1.2.0 used, then 1.3.0: outdated newest 1.3.0', ($r['outdated']['newest'] ?? null) === '1.3.0' && ($r['outdated']['running'] ?? null) === '1.2.0');

[$r, $raw] = run_scenario([make_copy('1.2.0'), make_copy('1.3.0'), $use_class], $outdated);
check_clean('1.2.0 and 1.3.0, then used', $r, $raw);
t('1.2.0 and 1.3.0, then used: not outdated', ($r['outdated'] ?? null) === []);
t('1.2.0 and 1.3.0, then used: no notice', ($r['notice'] ?? null) === '');

// The notice: only for users who can manage options, worded by whether the running copy is usable.
[$r, $raw] = run_scenario([['php' => '$GLOBALS["can"] = false;'], $old100, $use_class, make_copy('1.2.0')], $outdated);
check_clean('notice, cannot manage options', $r, $raw);
t('notice, cannot manage options: outdated', ($r['outdated'] ?? []) !== []);
t('notice, cannot manage options: prints nothing', ($r['notice'] ?? null) === '');

[$r, $raw] = run_scenario([$old100, $use_class, make_copy('1.2.0')], $outdated);
check_clean('notice, running 1.0.0', $r, $raw);
$notice = (string) ($r['notice'] ?? '');
t('notice, running 1.0.0: names folder and versions', strpos($notice, 'folder "copy-1.0.0"') !== false && strpos($notice, '(1.0.0)') !== false && strpos($notice, 'version 1.2.0') !== false);
t('notice, running 1.0.0: says payments stop', strpos($notice, 'do not take payments') !== false);

[$r, $raw] = run_scenario([$old111, $use_class, make_copy('1.2.0')], $outdated);
check_clean('notice, running 1.1.1', $r, $raw);
$notice = (string) ($r['notice'] ?? '');
t('notice, running 1.1.1: names folder', strpos($notice, 'folder "copy-1.1.1"') !== false);
t('notice, running 1.1.1: does not say payments stop', $notice !== '' && strpos($notice, 'do not take payments') === false);

remove_tree($TMP);

// The Composer package: plugins require coinsnap/coinsnap-core and include its bootstrap, never vendor/autoload.php.
$composer = json_decode((string) @file_get_contents("$CORE/composer.json"), true);
t('composer.json decodes', is_array($composer));
$composer = is_array($composer) ? $composer : [];
t('composer.json: name', ($composer['name'] ?? null) === 'coinsnap/coinsnap-core');
t('composer.json: type library', ($composer['type'] ?? null) === 'library');
t('composer.json: require php >=7.4', ($composer['require']['php'] ?? null) === '>=7.4');
t('composer.json: license', ($composer['license'] ?? null) === 'GPL-2.0-or-later');
t('composer.json: no autoload', !array_key_exists('autoload', $composer));
$attributes = preg_split('/\R/', (string) @file_get_contents("$CORE/.gitattributes"));
foreach (['/tests export-ignore', '/.gitignore export-ignore', '/.gitattributes export-ignore'] as $line) {
    t(".gitattributes: $line", in_array($line, $attributes, true));
}
$bootstrap = (string) file_get_contents("$CORE/coinsnap-core.php");
t('version 1.2.0 in the header', $REPO_VERSION === '1.2.0');
t('version 1.2.0 registered', preg_match("/\\}\\s*\\)\\(\\s*'1\\.2\\.0',\\s*__FILE__,/", $bootstrap) === 1);
preg_match('/^##\s+(\S+)/m', (string) file_get_contents("$CORE/CHANGELOG.md"), $m);
t('version 1.2.0 at the top of CHANGELOG.md', ($m[1] ?? null) === '1.2.0');

echo "\n$pass passed, $fail failed (PHP " . PHP_VERSION . ")\n";
exit($fail ? 1 : 0);
