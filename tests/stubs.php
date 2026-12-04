<?php
// WordPress stubs, a fake HTTP queue and a fake wpdb, shared by the test files. Included, not run.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
error_reporting(-1);
ini_set('display_errors', '1');
set_error_handler(function ($no, $str, $file, $line) { throw new ErrorException($str, 0, $no, $file, $line); });
define('ABSPATH', '/tmp/wp/');
define('DAY_IN_SECONDS', 86400);
define('MINUTE_IN_SECONDS', 60);
define('EP_ROOT', 64);
define('ARRAY_A', 'ARRAY_A');

// ---------- WP stubs ----------
$GLOBALS['opts'] = []; $GLOBALS['trans'] = []; $GLOBALS['http'] = []; $GLOBALS['http_log'] = []; $GLOBALS['doing_wrong'] = 0;
function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['opts']) ? $GLOBALS['opts'][$k] : $d; }
function update_option($k, $v, $a = null) { $GLOBALS['opts'][$k] = $v; $GLOBALS['autoload'][$k] = $a; return true; }
function delete_option($k) { unset($GLOBALS['opts'][$k]); return true; }
function get_transient($k) { return $GLOBALS['trans'][$k] ?? false; }
function set_transient($k, $v, $e = 0) { $GLOBALS['trans'][$k] = $v; $GLOBALS['trans_exp'][$k] = $e; return true; }
function delete_transient($k) { unset($GLOBALS['trans'][$k]); return true; }
function add_action($hook = '', $cb = null, ...$a) { $GLOBALS['actions'][$hook][] = $cb; } function add_filter(...$a) {}
// Settings errors as WordPress collects them: [setting, code, message, type].
$GLOBALS['settings_errors'] = [];
function add_settings_error($setting, $code, $message, $type = 'error') { $GLOBALS['settings_errors'][] = [$setting, $code, $message, $type]; }
function admin_url($p = '') { return 'https://shop.example.test/wp-admin/' . ltrim($p, '/'); }
// A redirect or status page ends the request; the test sees it as this exception instead of exit().
class TestRequestEnded extends Exception {}
function wp_redirect($loc, $status = 302) { throw new TestRequestEnded('redirect ' . $loc); }
function status_header($code) { throw new TestRequestEnded('status ' . $code); }
function plugin_dir_path($f) { return dirname($f) . '/'; }
function plugin_dir_url($f) { return 'https://example.test/wp-content/plugins/coinsnap-core/'; }
function __($s, $d = null) { return $s; }
function esc_html__($s, $d = null) { return $s; }
function get_home_url() { return 'https://shop.example.test'; }
function wp_parse_url($u) { return parse_url($u); }
function home_url($p = '') { return ($GLOBALS['home_scheme'] ?? 'https') . '://shop.example.test/' . ltrim($p, '/'); }
function rest_url($p = '') { return home_url('wp-json/' . ltrim($p, '/')); }
function wp_json_encode($v) { return json_encode($v); }
function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
function sanitize_url($s) { return trim((string) $s); }
function esc_url_raw($s) { return trim((string) $s); }
function wp_unslash($s) { return $s; }
function _doing_it_wrong(...$a) { $GLOBALS['doing_wrong']++; }
function do_action(...$a) {}
function is_wp_error($x) { return $x instanceof WP_Error; }
class WP_Error { public $c; public $m; function __construct($c = '', $m = '') { $this->c = $c; $this->m = $m; } function get_error_code() { return $this->c; } function get_error_message() { return $this->m; } }
function wp_upload_dir() { return ['basedir' => $GLOBALS['UPLOADS']]; }
function wp_mkdir_p($d) { return is_dir($d) || mkdir($d, 0777, true); }
function wp_hash($s) { return hash_hmac('md5', $s, 'site-salt'); }
function current_time($f) { return gmdate('Y-m-d H:i:s'); }
// Fake HTTP: queue of responses matched by substring of "METHOD url"; '' matches every request (strpos() warns on it in PHP 7.4)
function wp_remote_request($url, $args = []) {
    $GLOBALS['http_log'][] = ($args['method'] ?? 'GET') . ' ' . $url;
    foreach ($GLOBALS['http'] as $i => [$match, $resp]) {
        if ('' === $match || strpos(($args['method'] ?? 'GET') . ' ' . $url, $match) !== false) {
            return is_callable($resp) ? $resp($url, $args) : $resp;
        }
    }
    return new WP_Error('http', 'no route');
}
function wp_remote_retrieve_response_code($r) { return is_array($r) ? ($r['code'] ?? 0) : ''; }
function wp_remote_retrieve_body($r) { return is_array($r) ? ($r['body'] ?? '') : ''; }
function resp(int $code, $body) { return ['code' => $code, 'body' => is_string($body) ? $body : json_encode($body)]; }

// Fake wpdb that understands the queries the core issues.
class FakeWpdb {
    public $prefix = 'wp_'; public $tables = []; // table => [invoice_id => status]
    public $created = []; // table => [invoice_id => 'Y-m-d H:i:s' created_at]; a row without one was created now
    public $throw_on = ''; // a query containing this text throws, to test that a failure stays contained
    public $log = []; // every query run, in order
    // A query containing this text fails as real wpdb fails: no exception, last_error set, and an empty
    // result (null from get_var, [] from get_col and get_results). Every query clears last_error first, as wpdb::flush() does.
    public $fail_on = ''; public $last_error = '';
    function prepare($q, ...$args) {
        foreach ($args as $a) { $q = preg_replace_callback('/%[sd]/', function ($m) use ($a) { return $m[0] === '%d' ? (string) (int) $a : "'" . addslashes((string) $a) . "'"; }, $q, 1); }
        return $q;
    }
    private function created_at($t, $id) { return $this->created[$t][$id] ?? gmdate('Y-m-d H:i:s'); }
    private function run($q) {
        $this->log[] = $q; $this->last_error = '';
        if ('' !== $this->throw_on && strpos($q, $this->throw_on) !== false) { throw new RuntimeException("failing query: $q"); }
        if ('' !== $this->fail_on && strpos($q, $this->fail_on) !== false) { $this->last_error = 'Simulated database error'; return false; }
        return true;
    }
    function get_col($q) {
        if (!$this->run($q)) { return []; }
        if (preg_match("/^SELECT payment_invoice_id FROM (\S+) WHERE payment_status = '([^']*)' AND payment_invoice_id IN \((.+)\)$/", $q, $m)) {
            preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $m[3], $ids);
            $want = array_map('stripslashes', $ids[1]);
            return array_values(array_filter(array_map('strval', array_keys($this->tables[$m[1]] ?? [])), function ($id) use ($m, $want) { return in_array($id, $want, true) && $this->tables[$m[1]][$id] === $m[2]; }));
        }
        if (preg_match("/^SELECT payment_invoice_id FROM (\S+)$/", $q, $m)) { return array_map('strval', array_keys($this->tables[$m[1]] ?? [])); }
        throw new RuntimeException("unexpected get_col: $q");
    }
    // A row's id is its position in $tables[table] (1-based), so rows added later get higher ids.
    function get_results($q, $output = null) {
        if (!$this->run($q)) { return []; }
        if ($output === ARRAY_A && preg_match("/^SELECT id, payment_invoice_id, payment_status, created_at FROM (\S+) WHERE id > (\d+) ORDER BY id ASC LIMIT (\d+)$/", $q, $m)) {
            $rows = []; $id = 0;
            foreach ($this->tables[$m[1]] ?? [] as $inv => $status) {
                if (++$id > (int) $m[2]) { $rows[] = ['id' => (string) $id, 'payment_invoice_id' => (string) $inv, 'payment_status' => $status, 'created_at' => $this->created_at($m[1], $inv)]; }
            }
            return array_slice($rows, 0, (int) $m[3]);
        }
        throw new RuntimeException("unexpected get_results: $q");
    }
    function get_var($q) {
        if (!$this->run($q)) { return null; }
        if (preg_match("/^SHOW TABLES LIKE '([^']+)'/", $q, $m)) { return isset($this->tables[$m[1]]) ? $m[1] : null; }
        if (preg_match("/SELECT id FROM (\S+) WHERE payment_invoice_id = '([^']*)'/", $q, $m)) { return isset($this->tables[$m[1]][$m[2]]) ? '1' : null; }
        throw new RuntimeException("unexpected get_var: $q");
    }
    function query($q) {
        $this->log[] = $q;
        if (preg_match("/UPDATE (\S+) SET payment_status = 'paid' WHERE payment_invoice_id = '([^']*)' AND payment_status IN \('unpaid', 'failed'\)/", $q, $m)) {
            $s = $this->tables[$m[1]][$m[2]] ?? null;
            if ($s === 'unpaid' || $s === 'failed') { $this->tables[$m[1]][$m[2]] = 'paid'; return 1; }
            return 0;
        }
        throw new RuntimeException("unexpected query: $q");
    }
}
$GLOBALS['wpdb'] = new FakeWpdb();
class FakeRequest { private $b; private $h; function __construct($b, $h) { $this->b = $b; $this->h = array_change_key_case($h); }
    function get_body() { return $this->b; } function get_header($n) { return $this->h[strtolower($n)] ?? null; } }

$GLOBALS['UPLOADS'] = sys_get_temp_dir() . '/core-test-uploads-' . getmypid();
