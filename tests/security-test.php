<?php
// Unit tests for coinsnap-core security classes, with minimal WordPress stubs.
// Usage: php tests/security-test.php [/path/to/coinsnap-core]
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }

$CORE = rtrim($argv[1] ?? dirname(__DIR__), '/');
require __DIR__ . '/stubs.php';

require $CORE . '/coinsnap-core.php';

use CoinsnapCore\PluginInstance;
use CoinsnapCore\Webhook\Signature;
use CoinsnapCore\Webhook\InvoiceCheck;
use CoinsnapCore\Database\PaymentTable;
use CoinsnapCore\Rest\WebhookHelper;
use CoinsnapCore\Auth\BTCPayAuthorizer;
use CoinsnapCore\Admin\SettingsPage;
use CoinsnapCore\Providers\CoinsnapProvider;
use CoinsnapCore\Providers\BTCPayProvider;
use CoinsnapCore\Util\Logger;
use CoinsnapCore\Webhook\Registrar;

$pass = 0; $fail = 0;
function t(string $name, bool $ok) { global $pass, $fail; if ($ok) { $pass++; } else { $fail++; echo "FAIL: $name\n"; } }
function reset_state() { $GLOBALS['opts'] = []; $GLOBALS['trans'] = []; $GLOBALS['http'] = []; $GLOBALS['http_log'] = []; $GLOBALS['wpdb']->tables = []; $GLOBALS['wpdb']->created = []; $GLOBALS['wpdb']->throw_on = ''; $GLOBALS['wpdb']->fail_on = ''; $GLOBALS['wpdb']->last_error = ''; $GLOBALS['wpdb']->log = []; }
function log_text(PluginInstance $i) { $d = $GLOBALS['UPLOADS'] . '/' . $i->get('log_dir_name'); $s = ''; foreach (glob($d . '/*.log') ?: [] as $f) { $s .= file_get_contents($f); } return $s; }
function clear_logs(PluginInstance $i) { foreach (glob($GLOBALS['UPLOADS'] . '/' . $i->get('log_dir_name') . '/*.log') ?: [] as $f) { unlink($f); } }
function csig($secret, $body, $t) { return 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $body, $secret); }

$A = new PluginInstance(['option_key' => 'plugA_settings', 'webhook_key' => 'plugA_webhook', 'table_suffix' => 'plugA_payments', 'rest_namespace' => 'plugA/v1', 'log_dir_name' => 'plugA-logs', 'log_file_name' => 'plugA.log']);
$B = new PluginInstance(['option_key' => 'plugB_settings', 'webhook_key' => 'plugB_webhook', 'table_suffix' => 'plugB_payments', 'rest_namespace' => 'plugB/v1', 'log_dir_name' => 'plugB-logs', 'log_file_name' => 'plugB.log']);

// ---------- Signature: Coinsnap ----------
$now = time(); $body = '{"invoiceId":"inv1","type":"Settled"}'; $sec = 'whsec_A';
t('cs valid', null === Signature::coinsnapProblem(csig($sec, $body, $now), $body, $sec, $now));
t('cs valid 299s old', null === Signature::coinsnapProblem(csig($sec, $body, $now - 299), $body, $sec, $now));
t('cs valid 300s old (boundary)', null === Signature::coinsnapProblem(csig($sec, $body, $now - 300), $body, $sec, $now));
t('cs stale 301s', 'stale timestamp' === Signature::coinsnapProblem(csig($sec, $body, $now - 301), $body, $sec, $now));
t('cs stale 10min', 'stale timestamp' === Signature::coinsnapProblem(csig($sec, $body, $now - 600), $body, $sec, $now));
t('cs future 301s', 'stale timestamp' === Signature::coinsnapProblem(csig($sec, $body, $now + 301), $body, $sec, $now));
t('cs wrong secret', 'bad signature' === Signature::coinsnapProblem(csig('other', $body, $now), $body, $sec, $now));
t('cs modified body', 'bad signature' === Signature::coinsnapProblem(csig($sec, $body, $now), $body . ' ', $sec, $now));
t('cs changed t', 'bad signature' === Signature::coinsnapProblem('t=' . ($now - 1) . ',v1=' . hash_hmac('sha256', $now . '.' . $body, $sec), $body, $sec, $now));
t('cs missing header', 'bad signature' === Signature::coinsnapProblem('', $body, $sec, $now));
t('cs empty secret, sig with empty key', 'bad signature' === Signature::coinsnapProblem(csig('', $body, $now), $body, '', $now));
t('cs no t', 'bad signature' === Signature::coinsnapProblem('v1=' . hash_hmac('sha256', '0.' . $body, $sec), $body, $sec, $now));
t('cs old X-Coinsnap-Sig format sha256=', 'bad signature' === Signature::coinsnapProblem('sha256=' . hash_hmac('sha256', $body, $sec), $body, $sec, $now));
t('cs v1 array', 'bad signature' === Signature::coinsnapProblem('t=' . $now . ',v1[]=x', $body, $sec, $now));
t('cs uppercase hex rejected', 'bad signature' === Signature::coinsnapProblem('t=' . $now . ',v1=' . strtoupper(hash_hmac('sha256', $now . '.' . $body, $sec)), $body, $sec, $now));
t('cs stale + wrong sig reports bad signature', 'bad signature' === Signature::coinsnapProblem(csig('x', $body, $now - 900), $body, $sec, $now));
// ---------- Signature: BTCPay ----------
$bs = 'sha256=' . hash_hmac('sha256', $body, $sec);
t('btc valid', null === Signature::btcpayProblem($bs, $body, $sec));
t('btc without prefix', 'bad signature' === Signature::btcpayProblem(hash_hmac('sha256', $body, $sec), $body, $sec));
t('btc wrong secret', 'bad signature' === Signature::btcpayProblem('sha256=' . hash_hmac('sha256', $body, 'x'), $body, $sec));
t('btc empty secret', 'bad signature' === Signature::btcpayProblem('sha256=' . hash_hmac('sha256', $body, ''), $body, ''));
t('btc missing', 'bad signature' === Signature::btcpayProblem('', $body, $sec));

// ---------- check_request ----------
reset_state(); clear_logs($A);
$GLOBALS['opts']['plugA_webhook'] = ['coinsnap' => ['id' => 'wh1', 'secret' => 'secA'], 'btcpay' => ['id' => 'wh2', 'secret' => 'secAb']];
$GLOBALS['opts']['plugB_webhook'] = ['coinsnap' => ['id' => 'wh3', 'secret' => 'secB']];
t('check_request valid', WebhookHelper::check_request($A, 'coinsnap', new FakeRequest($body, ['X-Coinsnap-Signature' => csig('secA', $body, time())])));
t('check_request other plugin secret refused', !WebhookHelper::check_request($A, 'coinsnap', new FakeRequest($body, ['X-Coinsnap-Signature' => csig('secB', $body, time())])));
t('check_request old header only refused', !WebhookHelper::check_request($A, 'coinsnap', new FakeRequest($body, ['X-Coinsnap-Sig' => 'sha256=' . hash_hmac('sha256', $body, 'secA')])));
t('check_request stale refused', !WebhookHelper::check_request($A, 'coinsnap', new FakeRequest($body, ['X-Coinsnap-Signature' => csig('secA', $body, time() - 400)])));
t('check_request empty body refused', !WebhookHelper::check_request($A, 'coinsnap', new FakeRequest('', ['X-Coinsnap-Signature' => csig('secA', '', time())])));
t('check_request btcpay valid', WebhookHelper::check_request($A, 'btcpay', new FakeRequest($body, ['BTCPay-Sig' => 'sha256=' . hash_hmac('sha256', $body, 'secAb')])));
t('check_request btcpay with coinsnap secret refused', !WebhookHelper::check_request($A, 'btcpay', new FakeRequest($body, ['BTCPay-Sig' => 'sha256=' . hash_hmac('sha256', $body, 'secA')])));
$GLOBALS['opts']['plugC_webhook'] = ['coinsnap' => ['secret' => '']];
$C = new PluginInstance(['option_key' => 'plugC', 'webhook_key' => 'plugC_webhook', 'log_dir_name' => 'plugC-logs']);
t('check_request empty stored secret refused', !WebhookHelper::check_request($C, 'coinsnap', new FakeRequest($body, ['X-Coinsnap-Signature' => csig('', $body, time())])));
$log = log_text($A);
t('log has SECURITY bad signature', strpos($log, 'SECURITY webhook reason=bad signature') !== false);
t('log has SECURITY stale timestamp', strpos($log, 'SECURITY webhook reason=stale timestamp') !== false);
t('log has no secret', strpos($log, 'secA') === false && strpos($log, 'secB') === false);
// memo: same request object checked twice logs once
clear_logs($A); $GLOBALS['trans'] = [];
$r = new FakeRequest($body, ['X-Coinsnap-Signature' => 'bogus']);
WebhookHelper::check_request($A, 'coinsnap', $r); WebhookHelper::check_request($A, 'coinsnap', $r);
t('check_request logs once per request', 1 === substr_count(log_text($A), 'SECURITY'));
// cap 10 a minute + one summary line
clear_logs($A); $GLOBALS['trans'] = [];
for ($i = 0; $i < 25; $i++) { WebhookHelper::check_request($A, 'coinsnap', new FakeRequest($body, ['X-Coinsnap-Signature' => 'bogus'])); }
$l = log_text($A);
t('security log capped at 10 + summary', 10 === substr_count($l, 'reason=bad signature') && 1 === substr_count($l, 'more rejections'));

// ---------- InvoiceCheck ----------
reset_state();
$tbl = 'wp_plugA_payments';
$GLOBALS['wpdb']->tables[$tbl] = ['inv1' => 'unpaid'];
InvoiceCheck::record($A, 'inv1', '10.00000000', 'EUR');
$inv = ['id' => 'inv1', 'status' => 'Settled', 'currency' => 'EUR', 'fiatAmount' => 10, 'amount' => 25000, 'additionalStatus' => 'None'];
t('ic settled exact', InvoiceCheck::is_paid($A, 'inv1', $inv, false));
t('ic invoiceAmount used first', InvoiceCheck::is_paid($A, 'inv1', ['invoiceAmount' => '10.00', 'fiatAmount' => 3] + $inv, false));
t('ic underpaid', !InvoiceCheck::is_paid($A, 'inv1', ['fiatAmount' => 9.98] + $inv, false));
t('ic within 1 cent', InvoiceCheck::is_paid($A, 'inv1', ['fiatAmount' => '9.99'] + $inv, false));
t('ic 2 cents over refused?', !InvoiceCheck::is_paid($A, 'inv1', ['fiatAmount' => '10.02'] + $inv, false));
t('ic wrong currency', !InvoiceCheck::is_paid($A, 'inv1', ['currency' => 'USD'] + $inv, false));
t('ic currency case-insensitive', InvoiceCheck::is_paid($A, 'inv1', ['currency' => 'eur'] + $inv, false));
t('ic empty fiatAmount', !InvoiceCheck::is_paid($A, 'inv1', ['fiatAmount' => ''] + $inv, false));
t('ic missing fiatAmount', !InvoiceCheck::is_paid($A, 'inv1', array_diff_key($inv, ['fiatAmount' => 1]), false));
t('ic sats amount not used for coinsnap', !InvoiceCheck::is_paid($A, 'inv1', ['fiatAmount' => null, 'amount' => 10] + $inv, false));
foreach (['New', 'Processing', 'Expired', 'Invalid', 'settled', ''] as $st) { t("ic status $st", !InvoiceCheck::is_paid($A, 'inv1', ['status' => $st] + $inv, false)); }
t('ic overpaid ok? (fiatAmount equals price)', InvoiceCheck::is_paid($A, 'inv1', ['additionalStatus' => 'Overpaid'] + $inv, false));
t('ic btcpay amount', InvoiceCheck::is_paid($A, 'inv1', ['amount' => '10.00'] + $inv, true));
t('ic btcpay Marked refused', !InvoiceCheck::is_paid($A, 'inv1', ['amount' => '10.00', 'additionalStatus' => 'Marked'] + $inv, true));
t('ic coinsnap Marked field ignored', InvoiceCheck::is_paid($A, 'inv1', ['additionalStatus' => 'Marked'] + $inv, false));
t('ic no payment row', !InvoiceCheck::is_paid($A, 'inv-other', $inv, false));
InvoiceCheck::record($B, 'invB', '10.00000000', 'EUR');
$GLOBALS['wpdb']->tables[$tbl]['invB'] = 'unpaid';
t('ic other plugin record not counted (no record, window closed)', !InvoiceCheck::is_paid($A, 'invB', $inv, false));
$GLOBALS['opts']['coinsnap_core_records_since'] = time() - 3600;
t('ic legacy invoice in 1-day window accepted', InvoiceCheck::is_paid($A, 'invB', $inv, false));
$GLOBALS['opts']['coinsnap_core_records_since'] = time() - DAY_IN_SECONDS - 5;
t('ic legacy invoice after window refused', !InvoiceCheck::is_paid($A, 'invB', $inv, false));
unset($GLOBALS['opts']['coinsnap_core_records_since']);
InvoiceCheck::record($A, 'inv0', '0.00000000', 'EUR'); $GLOBALS['wpdb']->tables[$tbl]['inv0'] = 'unpaid';
t('ic zero price never paid', !InvoiceCheck::is_paid($A, 'inv0', ['fiatAmount' => 0] + $inv, false));
// plugin without a table: relies on record
$N = new PluginInstance(['option_key' => 'plugN', 'table_suffix' => 'plugN_none']);
InvoiceCheck::record($N, 'invN', '5.00000000', 'USD');
t('ic no-table plugin with record', InvoiceCheck::is_paid($N, 'invN', ['currency' => 'USD', 'fiatAmount' => 5] + $inv, false));
t('ic no-table plugin without record', !InvoiceCheck::is_paid($N, 'invX', ['currency' => 'USD', 'fiatAmount' => 5] + $inv, false));
// SATS / BTC
InvoiceCheck::record($A, 'invS', '1000.00000000', 'SATS'); $GLOBALS['wpdb']->tables[$tbl]['invS'] = 'unpaid';
t('ic SATS exact', InvoiceCheck::is_paid($A, 'invS', ['currency' => 'SATS', 'fiatAmount' => 1000] + $inv, false));
t('ic SATS 1 short', !InvoiceCheck::is_paid($A, 'invS', ['currency' => 'SATS', 'fiatAmount' => 999] + $inv, false));
t('to_minor_units "10.5"', 1050000000 === InvoiceCheck::to_minor_units('10.5'));
t('to_minor_units float', 1000000 === InvoiceCheck::to_minor_units(0.01));
t('to_minor_units negative null', null === InvoiceCheck::to_minor_units('-1'));
t('to_minor_units junk null', null === InvoiceCheck::to_minor_units('1e3'));
t('to_minor_units array null', null === InvoiceCheck::to_minor_units(['1']));

// ---------- mark_paid_once ----------
$GLOBALS['wpdb']->tables[$tbl] = ['p1' => 'unpaid', 'p2' => 'refunded', 'p3' => 'failed', 'p4' => 'paid'];
t('mpo first call true', PaymentTable::mark_paid_once($A, 'p1'));
t('mpo second call false', !PaymentTable::mark_paid_once($A, 'p1'));
t('mpo refunded unchanged', !PaymentTable::mark_paid_once($A, 'p2') && 'refunded' === $GLOBALS['wpdb']->tables[$tbl]['p2']);
t('mpo failed -> paid', PaymentTable::mark_paid_once($A, 'p3'));
t('mpo already paid false', !PaymentTable::mark_paid_once($A, 'p4'));
t('mpo empty id false', !PaymentTable::mark_paid_once($A, ''));
t('mpo unknown id false', !PaymentTable::mark_paid_once($A, 'nope'));

// ---------- InvoiceCheck: clean-up ----------
reset_state();
function rkey(PluginInstance $i, string $id) { return 'coinsnap_core_inv_' . md5($i->option_key() . '|' . $id); }
function ikey(PluginInstance $i) { return 'coinsnap_core_inv_index_' . md5($i->option_key()); }
function ckey(PluginInstance $i) { return 'coinsnap_core_inv_legacy_' . md5($i->option_key()); }
// A record (and index entry) written $days ago; $legacy: as 1.1.x/1.2.0 wrote it, without 't' and not indexed.
function old_record(PluginInstance $i, string $id, int $days, bool $legacy = false) {
    $t = time() - $days * DAY_IN_SECONDS;
    $GLOBALS['opts'][rkey($i, $id)] = ['amount' => '10.00000000', 'currency' => 'EUR'] + ($legacy ? [] : ['t' => $t]);
    if (!$legacy) { $ix = get_option(ikey($i), []); $ix[$id] = $t; $GLOBALS['opts'][ikey($i)] = $ix; }
}
function old_row(string $tbl, string $id, string $status, int $days) { $GLOBALS['wpdb']->tables[$tbl][$id] = $status; $GLOBALS['wpdb']->created[$tbl][$id] = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS); }
$tbl = 'wp_plugA_payments'; $tblB = 'wp_plugB_payments';
$inv = ['status' => 'Settled', 'currency' => 'EUR', 'fiatAmount' => 10, 'additionalStatus' => 'None'];

InvoiceCheck::record($A, 'c1', '10.00000000', 'EUR');
$rec = get_option(rkey($A, 'c1')); $ix = get_option(ikey($A));
t('cu record has amount, currency, t within 2 s', is_array($rec) && '10.00000000' === $rec['amount'] && 'EUR' === $rec['currency'] && is_int($rec['t'] ?? null) && abs($rec['t'] - time()) <= 2);
t('cu record has no other key', ['amount', 'currency', 't'] === array_keys($rec));
t('cu record not autoloaded', false === ($GLOBALS['autoload'][rkey($A, 'c1')] ?? null));
t('cu index has the invoice id with its time', is_array($ix) && isset($ix['c1']) && abs($ix['c1'] - time()) <= 2);
t('cu index not autoloaded', false === ($GLOBALS['autoload'][ikey($A)] ?? null));
t('cu record written before the index', array_search(rkey($A, 'c1'), array_keys($GLOBALS['opts']), true) < array_search(ikey($A), array_keys($GLOBALS['opts']), true));
InvoiceCheck::record($A, 'c2', '5.00000000', 'USD');
t('cu index keeps earlier ids', ['c1', 'c2'] === array_keys(get_option(ikey($A))));
t('cu index ids are per plugin', false === get_option(ikey($B)));

// Plugin A with a payment table; plugin B has records of the same invoice ids.
reset_state();
$GLOBALS['opts']['coinsnap_core_records_since'] = time() - 100 * DAY_IN_SECONDS;
old_record($A, 'paid', 100);         old_row($tbl, 'paid', 'paid', 100);
old_record($A, 'open', 100);         old_row($tbl, 'open', 'unpaid', 100);
old_record($A, 'recent', 10);        old_row($tbl, 'recent', 'paid', 10);
old_record($A, 'failed', 100);       old_row($tbl, 'failed', 'failed', 100);
old_record($A, 'norow', 100);
old_record($A, 'lpaid', 0, true);    old_row($tbl, 'lpaid', 'paid', 100);
old_record($A, 'lopen', 0, true);    old_row($tbl, 'lopen', 'unpaid', 100);
old_record($A, 'lrecent', 0, true);  old_row($tbl, 'lrecent', 'paid', 10);
old_record($A, 'fresh', 1);          old_row($tbl, 'fresh', 'paid', 100); // record newer than its row: the record's time counts
foreach (['paid', 'open', 'lpaid'] as $id) { old_record($B, $id, 100, 'lpaid' === $id); old_row($tblB, $id, 'paid', 100); }
$before_B = array_filter($GLOBALS['opts'], function ($k) use ($B) { return strpos($k, 'coinsnap_core_inv_') === 0 && in_array($k, [rkey($B, 'paid'), rkey($B, 'open'), rkey($B, 'lpaid'), ikey($B)], true); }, ARRAY_FILTER_USE_KEY);
$n = InvoiceCheck::purge($A, 90);
$ix = get_option(ikey($A));
t('cu purge: 100 days old, row paid: deleted', false === get_option(rkey($A, 'paid')));
t('cu purge: its index entry gone', !isset($ix['paid']));
t('cu purge: 100 days old, row unpaid: kept', is_array(get_option(rkey($A, 'open'))) && isset($ix['open']));
t('cu purge: 10 days old: kept', is_array(get_option(rkey($A, 'recent'))) && isset($ix['recent']));
t('cu purge: 100 days old, row failed: deleted', false === get_option(rkey($A, 'failed')));
t('cu purge: 100 days old, no row: deleted', false === get_option(rkey($A, 'norow')) && !isset($ix['norow']));
t('cu purge: without t, records_since 100 days ago, row paid: deleted', false === get_option(rkey($A, 'lpaid')));
t('cu purge: without t, row unpaid 100 days old: kept, cursor past it', is_array(get_option(rkey($A, 'lopen'))) && 'done' === get_option(ckey($A)));
t('cu purge: without t, row 10 days old: kept', is_array(get_option(rkey($A, 'lrecent'))));
t('cu purge: record 1 day old, row 100 days old: kept', is_array(get_option(rkey($A, 'fresh'))) && isset($ix['fresh']));
t('cu purge: returns how many were deleted', 4 === $n);
t('cu purge: plugin B records and index untouched', $before_B === array_intersect_key($GLOBALS['opts'], $before_B) && 4 === count($before_B));
t('cu purge: second run deletes nothing', 0 === InvoiceCheck::purge($A, 90));
t('cu purge: open invoice still paid with a matching Settled invoice', InvoiceCheck::is_paid($A, 'open', $inv, false));
t('cu purge: open invoice still refused with a wrong amount', !InvoiceCheck::is_paid($A, 'open', ['fiatAmount' => 9] + $inv, false));
t('cu purge: unpaid under 365 days protected whatever $days; legacy rows not walked again', 1 === InvoiceCheck::purge($A, 5) && false === get_option(rkey($A, 'recent')) && is_array(get_option(rkey($A, 'open'))) && is_array(get_option(rkey($A, 'lopen'))) && is_array(get_option(rkey($A, 'lrecent'))));
t('cu purge: paid invoice without record: what is_paid answers for no record', !InvoiceCheck::is_paid($A, 'paid', $inv, false));
t('cu purge: B still paid', InvoiceCheck::is_paid($B, 'paid', $inv, false));

// A lost index entry (two record() calls at the same moment) never deletes a record that should stay.
reset_state();
InvoiceCheck::record($A, 'lost', '10.00000000', 'EUR'); $GLOBALS['wpdb']->tables[$tbl]['lost'] = 'paid';
InvoiceCheck::record($A, 'lost2', '10.00000000', 'EUR'); old_row($tbl, 'lost2', 'paid', 100);
InvoiceCheck::record($A, 'lost3', '10.00000000', 'EUR'); $GLOBALS['wpdb']->tables[$tbl]['lost3'] = 'unpaid';
$GLOBALS['opts'][ikey($A)] = [];
t('cu lost index entry: nothing deleted', 0 === InvoiceCheck::purge($A, 90) && is_array(get_option(rkey($A, 'lost'))) && is_array(get_option(rkey($A, 'lost2'))));
t('cu lost index entry: is_paid unchanged', InvoiceCheck::is_paid($A, 'lost3', $inv, false) && !InvoiceCheck::is_paid($A, 'lost3', ['fiatAmount' => 9] + $inv, false));
// An index entry older than its record (written again): the record's own time counts.
$GLOBALS['opts'][ikey($A)] = ['lost' => time() - 100 * DAY_IN_SECONDS];
t('cu old index entry, new record: kept', 0 === InvoiceCheck::purge($A, 90) && is_array(get_option(rkey($A, 'lost'))));
// Index entry without its record: the entry is dropped, nothing counted.
$GLOBALS['opts'][ikey($A)] = ['gone' => time() - 100 * DAY_IN_SECONDS, 'lost' => time()];
t('cu index entry without record dropped', 0 === InvoiceCheck::purge($A, 90) && ['lost'] === array_keys(get_option(ikey($A))));
$GLOBALS['opts'][ikey($A)] = 'junk';
t('cu unreadable index: no error, nothing deleted', 0 === InvoiceCheck::purge($A, 90) && is_array(get_option(rkey($A, 'lost'))));
t('cu purge(0) keeps a record made now', 0 === InvoiceCheck::purge($A, 0) && is_array(get_option(rkey($A, 'lost'))));

// A plugin without a payment table: age alone decides; records made before the index stay.
reset_state();
$N2 = new PluginInstance(['option_key' => 'plugN2', 'table_suffix' => 'plugN2_none']);
$GLOBALS['opts']['coinsnap_core_records_since'] = time() - 100 * DAY_IN_SECONDS;
old_record($N2, 'old', 100); old_record($N2, 'new', 10); old_record($N2, 'legacy', 0, true);
old_record($A, 'old', 100);
t('cu no table: purge returns 1', 1 === InvoiceCheck::purge($N2, 90));
t('cu no table: old record deleted', false === get_option(rkey($N2, 'old')) && !isset(get_option(ikey($N2))['old']));
t('cu no table: new record kept', is_array(get_option(rkey($N2, 'new'))));
t('cu no table: record from before the index stays', is_array(get_option(rkey($N2, 'legacy'))));
t('cu no table: other plugin same id untouched', is_array(get_option(rkey($A, 'old'))));

// delete_all(): every record of this plugin and its index; other plugins' stay.
reset_state();
old_record($A, 'd1', 1); old_row($tbl, 'd1', 'unpaid', 1);
old_record($A, 'd2', 100); old_row($tbl, 'd2', 'paid', 100);
old_record($A, 'd3', 0, true); old_row($tbl, 'd3', 'unpaid', 0);
old_record($A, 'd4', 5);
$GLOBALS['wpdb']->tables[$tbl]['d5'] = 'paid'; // row without a record
foreach (['d1', 'd2', 'd3'] as $id) { old_record($B, $id, 1, 'd3' === $id); old_row($tblB, $id, 'unpaid', 1); }
$GLOBALS['opts']['coinsnap_core_records_since'] = time();
$GLOBALS['opts'][ckey($A)] = 3; $GLOBALS['opts'][ckey($B)] = 'done';
$n = InvoiceCheck::delete_all($A);
$left = array_keys(array_filter($GLOBALS['opts'], function ($k) { return strpos($k, 'coinsnap_core_inv_') === 0; }, ARRAY_FILTER_USE_KEY));
sort($left); $want = [rkey($B, 'd1'), rkey($B, 'd2'), rkey($B, 'd3'), ikey($B), ckey($B)]; sort($want);
t('cu delete_all: none of this plugin\'s records or index remain, the other plugin\'s do', $want === $left);
t('cu delete_all: returns the records removed', 4 === $n);
t('cu delete_all: cursor option removed', false === get_option(ckey($A)) && 'done' === get_option(ckey($B)));
t('cu delete_all: other options untouched', isset($GLOBALS['opts']['coinsnap_core_records_since']));
t('cu delete_all: again removes nothing', 0 === InvoiceCheck::delete_all($A));

// ---------- InvoiceCheck: the index stays bounded without purge() ----------
// record() keeps the index at most 5000 entries: past that, the oldest (lowest time) are dropped from the
// index only, down to 4000; their records stay (they are then not cleaned up, as in 1.2.0).
reset_state();
$X = new PluginInstance(['option_key' => 'plugX', 'table_suffix' => 'plugX_none']);
$ix = []; $base = time() - 100000;
$order = range(1, 5000); mt_srand(7); shuffle($order); // index order is not time order
foreach ($order as $n) { $id = 'X' . $n; $ix[$id] = $base + $n; $GLOBALS['opts'][rkey($X, $id)] = ['amount' => '10.00000000', 'currency' => 'EUR', 't' => $base + $n]; }
$GLOBALS['opts'][ikey($X)] = $ix;
InvoiceCheck::record($X, 'X5001', '10.00000000', 'EUR');
$ix = get_option(ikey($X));
$kept = 0; for ($n = 1001; $n <= 5000; $n++) { $kept += isset($ix['X' . $n]) ? 1 : 0; }
$gone = 0; $recs = 0; for ($n = 1; $n <= 1000; $n++) { $gone += isset($ix['X' . $n]) ? 0 : 1; $recs += is_array(get_option(rkey($X, 'X' . $n))) ? 1 : 0; }
t('ix cap: 5000 entries + 1 -> 4001', 4001 === count($ix));
t('ix cap: the newest is present', isset($ix['X5001']) && is_array(get_option(rkey($X, 'X5001'))));
t('ix cap: the 4000 next-newest are kept', 4000 === $kept);
t('ix cap: the oldest 1000 are gone from the index', 1000 === $gone);
t('ix cap: their records all still exist', 1000 === $recs);
t('ix cap: is_paid still answers for a dropped one', InvoiceCheck::is_paid($X, 'X1', ['status' => 'Settled', 'currency' => 'EUR', 'fiatAmount' => 10, 'additionalStatus' => 'None'], false) && !InvoiceCheck::is_paid($X, 'X1', ['status' => 'Settled', 'currency' => 'EUR', 'fiatAmount' => 9, 'additionalStatus' => 'None'], false));
t('ix cap: limits are class constants', defined(InvoiceCheck::class . '::INDEX_MAX') && defined(InvoiceCheck::class . '::INDEX_KEEP') && 5000 === constant(InvoiceCheck::class . '::INDEX_MAX') && 4000 === constant(InvoiceCheck::class . '::INDEX_KEEP'));
// Up to the limit nothing is dropped.
reset_state();
$ix = []; for ($n = 1; $n <= 4999; $n++) { $ix['Y' . $n] = $base + $n; }
$GLOBALS['opts'][ikey($X)] = $ix;
InvoiceCheck::record($X, 'Y5000', '10.00000000', 'EUR');
t('ix cap: 4999 + 1 -> 5000, nothing dropped', 5000 === count(get_option(ikey($X))) && isset(get_option(ikey($X))['Y1']));
InvoiceCheck::record($X, 'Y1', '10.00000000', 'EUR');
t('ix cap: an id recorded again at 5000 drops nothing', 5000 === count(get_option(ikey($X))) && isset(get_option(ikey($X))['Y2']));
// Numeric invoice ids keep their keys when entries are dropped.
reset_state();
$ix = []; for ($n = 1; $n <= 5000; $n++) { $ix[(string) (100000 + $n)] = $base + $n; }
$GLOBALS['opts'][ikey($X)] = $ix;
InvoiceCheck::record($X, '999999', '10.00000000', 'EUR');
$ix = get_option(ikey($X));
t('ix cap: numeric ids keep their keys', 4001 === count($ix) && isset($ix[105000], $ix[101001], $ix[999999]) && !isset($ix[101000]));
reset_state();

// ---------- InvoiceCheck: clean-up stays bounded ----------
// Every query purge() sends to a payment table is bounded by a LIMIT or an IN list of at most 200 ids.
function table_queries(string $tbl): array { return array_values(array_filter($GLOBALS['wpdb']->log, function ($q) use ($tbl) { return strpos($q, "FROM $tbl") !== false; })); }
function bounded(string $tbl): bool {
    foreach (table_queries($tbl) as $q) {
        if (preg_match('/ LIMIT (\d+)$/', $q, $m)) { if ((int) $m[1] > 500) { return false; } continue; }
        if (preg_match('/ IN \((.*)\)$/', $q, $m)) { if (substr_count($m[1], "'") / 2 > 200) { return false; } continue; }
        return false;
    }
    return true;
}
// Legacy records: one walk over the table, 500 rows per run, past unpaid rows too.
reset_state();
for ($i = 1; $i <= 1200; $i++) { $id = "L$i"; old_record($A, $id, 0, true); old_row($tbl, $id, 0 === $i % 10 ? 'unpaid' : 'paid', 100); }
foreach (['L1', 'L500', 'L501'] as $id) { old_record($B, $id, 0, true); old_row($tblB, $id, 'paid', 100); }
$GLOBALS['opts'][ckey($B)] = 7;
$before_B = array_filter($GLOBALS['opts'], function ($k) use ($B) { return in_array($k, [rkey($B, 'L1'), rkey($B, 'L500'), rkey($B, 'L501'), ckey($B)], true); }, ARRAY_FILTER_USE_KEY);
$runs = [];
for ($r = 1; $r <= 3; $r++) { $GLOBALS['wpdb']->log = []; $runs[] = [InvoiceCheck::purge($A, 90), get_option(ckey($A)), bounded($tbl)]; if (1 === $r) { $after1 = [get_option(rkey($A, 'L499')), get_option(rkey($A, 'L500')), get_option(rkey($A, 'L501'))]; } }
t('cu legacy: 1200 rows take three runs (500, 500, 200 rows; unpaid every 10th kept)', [450, 450, 180] === array_column($runs, 0));
t('cu legacy: cursor 500, 1000, then done', [500, 1000, 'done'] === array_column($runs, 1));
t('cu legacy: first run stops at row 500, past the unpaid row 500', false === $after1[0] && is_array($after1[1]) && is_array($after1[2]));
t('cu legacy: table queries bounded', [true, true, true] === array_column($runs, 2));
$GLOBALS['wpdb']->log = [];
t('cu legacy: fourth run deletes nothing', 0 === InvoiceCheck::purge($A, 90));
t('cu legacy: fourth run issues no table scan', [] === array_filter($GLOBALS['wpdb']->log, function ($q) { return strpos($q, 'WHERE id >') !== false; }));
$kept = 0; for ($i = 10; $i <= 1200; $i += 10) { $kept += is_array(get_option(rkey($A, "L$i"))) ? 1 : 0; }
t('cu legacy: all 120 unpaid rows kept their record', 120 === $kept);
t('cu legacy: plugin B records and cursor untouched', $before_B === array_intersect_key($GLOBALS['opts'], $before_B) && 4 === count($before_B));
// A legacy record whose row is unpaid and 100 days old survives; the cursor moves past it.
reset_state();
old_row($tbl, 'x1', 'paid', 100); old_record($A, 'x1', 0, true);
old_row($tbl, 'x2', 'unpaid', 100); old_record($A, 'x2', 0, true);
old_row($tbl, 'x3', 'paid', 100); old_record($A, 'x3', 0, true);
t('cu legacy unpaid row: only the paid ones deleted', 2 === InvoiceCheck::purge($A, 90));
t('cu legacy unpaid row: record survives, cursor advanced', is_array(get_option(rkey($A, 'x2'))) && 'done' === get_option(ckey($A)));
reset_state();
old_row($tbl, 'x4', 'paid', 100); old_record($A, 'x4', 100); $GLOBALS['opts'][ikey($A)]['x4'] = time();
t('cu legacy: a record in the index is left to the index path', 0 === InvoiceCheck::purge($A, 90) && is_array(get_option(rkey($A, 'x4'))) && 'done' === get_option(ckey($A)));
// No payment table: done at once, no scan.
reset_state();
$GLOBALS['wpdb']->log = [];
InvoiceCheck::purge($N, 90);
t('cu legacy: plugin without a table is done at once', 'done' === get_option(ckey($N)) && [] === array_filter($GLOBALS['wpdb']->log, function ($q) { return strpos($q, 'SELECT ') === 0; }));
// A table read that fails is tried again, never marked done.
reset_state();
old_row($tbl, 'y1', 'paid', 100); old_record($A, 'y1', 0, true);
$GLOBALS['wpdb']->throw_on = 'WHERE id >';
try { InvoiceCheck::purge($A, 90); } catch (RuntimeException $e) {}
$GLOBALS['wpdb']->throw_on = '';
t('cu legacy: failed scan leaves the cursor', false === get_option(ckey($A)) && is_array(get_option(rkey($A, 'y1'))));

// Unpaid invoices: kept 365 days, then purged.
reset_state();
old_record($A, 'u100', 100); old_row($tbl, 'u100', 'unpaid', 100);
old_record($A, 'u400', 400); old_row($tbl, 'u400', 'unpaid', 400);
old_record($A, 'u364', 364); old_row($tbl, 'u364', 'unpaid', 364);
t('cu unpaid: purge(90) deletes the 400-day one only', 1 === InvoiceCheck::purge($A, 90));
t('cu unpaid: 100 days old survives purge(90)', is_array(get_option(rkey($A, 'u100'))) && isset(get_option(ikey($A))['u100']));
t('cu unpaid: 364 days old survives', is_array(get_option(rkey($A, 'u364'))));
t('cu unpaid: 400 days old purged, out of the index', false === get_option(rkey($A, 'u400')) && !isset(get_option(ikey($A))['u400']));
t('cu unpaid: 100 days old survives purge(1)', 0 === InvoiceCheck::purge($A, 1) && is_array(get_option(rkey($A, 'u100'))));
t('cu unpaid: survives purge(90) again', 0 === InvoiceCheck::purge($A, 90) && is_array(get_option(rkey($A, 'u100'))) && is_array(get_option(rkey($A, 'u364'))));
t('cu unpaid: open invoice still paid', InvoiceCheck::is_paid($A, 'u100', $inv, false));
t('cu unpaid: 365+ days without a table row status: age alone', 1 === (function () use ($N) { old_record($N, 'n400', 400); return InvoiceCheck::purge($N, 90); })());

// Index path: 1000 entries per run, oldest first; the status lookup is per chunk of ids.
reset_state();
$GLOBALS['opts'][ckey($A)] = 'done';
$GLOBALS['opts'][ckey($B)] = 'done';
$ix = [];
for ($i = 1; $i <= 2500; $i++) { $id = "P$i"; $t = time() - (100 * DAY_IN_SECONDS) - $i * 60; $GLOBALS['opts'][rkey($A, $id)] = ['amount' => '1', 'currency' => 'EUR', 't' => $t]; $ix[$id] = $t; $GLOBALS['wpdb']->tables[$tbl][$id] = 'paid'; }
$GLOBALS['opts'][ikey($A)] = $ix;
old_record($B, 'P1', 100); $GLOBALS['wpdb']->tables[$tblB]['P1'] = 'paid';
$before_B = array_filter($GLOBALS['opts'], function ($k) use ($B) { return in_array($k, [rkey($B, 'P1'), ikey($B), ckey($B)], true); }, ARRAY_FILTER_USE_KEY);
$counts = []; $sizes = []; $ok = true; $ins = [];
for ($r = 1; $r <= 3; $r++) {
    $GLOBALS['wpdb']->log = [];
    $counts[] = InvoiceCheck::purge($A, 90);
    $sizes[] = count(get_option(ikey($A)));
    $ok = $ok && bounded($tbl);
    $ins[] = count(array_filter(table_queries($tbl), function ($q) { return strpos($q, ' IN (') !== false; }));
    if (1 === $r) { $oldest_gone = false === get_option(rkey($A, 'P2500')) && false === get_option(rkey($A, 'P1501')) && is_array(get_option(rkey($A, 'P1500'))); }
}
t('cu index: 2500 old paid entries, exactly 1000 per run', [1000, 1000, 500] === $counts);
t('cu index: purged entries leave the index in the same run', [1500, 500, 0] === $sizes);
t('cu index: oldest first', $oldest_gone);
t('cu index: status lookup bounded (LIMIT or IN of at most 200)', $ok);
t('cu index: status lookup one IN query per 200 ids', [5, 5, 3] === $ins);
t('cu index: plugin B untouched', $before_B === array_intersect_key($GLOBALS['opts'], $before_B) && 3 === count($before_B));
// Open invoices never crowd out the batch: 1000 old unpaid entries older than one old paid one.
reset_state();
$GLOBALS['opts'][ckey($A)] = 'done';
$ix = [];
for ($i = 1; $i <= 1000; $i++) { $id = "O$i"; $t = time() - 200 * DAY_IN_SECONDS - $i; $GLOBALS['opts'][rkey($A, $id)] = ['amount' => '1', 'currency' => 'EUR', 't' => $t]; $ix[$id] = $t; $GLOBALS['wpdb']->tables[$tbl][$id] = 'unpaid'; }
$GLOBALS['opts'][ikey($A)] = $ix;
old_record($A, 'Q', 100); $GLOBALS['wpdb']->tables[$tbl]['Q'] = 'paid';
t('cu index: first run looks at the 1000 open ones, keeps them', 0 === InvoiceCheck::purge($A, 90) && is_array(get_option(rkey($A, 'O1'))));
t('cu index: next run reaches the paid one', 1 === InvoiceCheck::purge($A, 90) && false === get_option(rkey($A, 'Q')));
t('cu index: open ones all still there', 1000 === count(get_option(ikey($A))) && is_array(get_option(rkey($A, 'O1000'))));

// ---------- InvoiceCheck: a database error is "unknown", never "not unpaid" ----------
// Real wpdb does not throw: it sets last_error and returns null or an empty result.
function purge_quiet(PluginInstance $i, int $days) { try { return InvoiceCheck::purge($i, $days); } catch (Throwable $e) { return 'threw: ' . get_class($e); } }
function delete_all_quiet(PluginInstance $i) { try { return InvoiceCheck::delete_all($i); } catch (Throwable $e) { return 'threw: ' . get_class($e); } }
// 300 old paid indexed records (E1 oldest, so E1..E200 are the first status chunk), and three legacy records.
function db_error_setup(string $tbl, PluginInstance $A) {
    reset_state();
    $ix = [];
    for ($i = 1; $i <= 300; $i++) { $id = "E$i"; $t = time() - 100 * DAY_IN_SECONDS - (1000 - $i) * 60; $GLOBALS['opts'][rkey($A, $id)] = ['amount' => '1', 'currency' => 'EUR', 't' => $t]; $ix[$id] = $t; $GLOBALS['wpdb']->tables[$tbl][$id] = 'paid'; }
    $GLOBALS['opts'][ikey($A)] = $ix;
    foreach (['G1', 'G2', 'G3'] as $id) { old_record($A, $id, 0, true); old_row($tbl, $id, 'paid', 100); }
    $GLOBALS['opts']['coinsnap_core_records_since'] = time() - 100 * DAY_IN_SECONDS;
}
function records_left(PluginInstance $A, array $ids): int { $n = 0; foreach ($ids as $id) { $n += is_array(get_option(rkey($A, $id))) ? 1 : 0; } return $n; }
$E = array_map(function ($i) { return "E$i"; }, range(1, 300));
$E1 = array_slice($E, 0, 200); $E2 = array_slice($E, 200);

// The table-existence check fails: not read as "no table".
db_error_setup($tbl, $A); $ix0 = get_option(ikey($A));
$GLOBALS['wpdb']->fail_on = 'SHOW TABLES';
$r = purge_quiet($A, 90);
t('db error: table check fails: nothing thrown, 0 returned', 0 === $r);
t('db error: table check fails: nothing deleted', 300 === records_left($A, $E) && 3 === records_left($A, ['G1', 'G2', 'G3']));
t('db error: table check fails: legacy cursor not done, not moved', false === get_option(ckey($A)));
t('db error: table check fails: index unchanged', $ix0 === get_option(ikey($A)));

// The status lookup fails on the first chunk: no record of that run deleted.
db_error_setup($tbl, $A); $ix0 = get_option(ikey($A));
$GLOBALS['wpdb']->fail_on = "'E1'";
$r = purge_quiet($A, 90);
t('db error: first status chunk fails: nothing thrown, 0 returned', 0 === $r);
t('db error: first status chunk fails: no record deleted', 300 === records_left($A, $E) && 3 === records_left($A, ['G1', 'G2', 'G3']));
t('db error: first status chunk fails: index unchanged', $ix0 === get_option(ikey($A)));
t('db error: first status chunk fails: legacy cursor not moved', false === get_option(ckey($A)));
t('db error: first status chunk fails: no later table query', [] === array_filter($GLOBALS['wpdb']->log, function ($q) { return strpos($q, 'WHERE id >') !== false || strpos($q, "'E201'") !== false; }));

// It fails on the second chunk: the first chunk's work stands, the second chunk is untouched.
db_error_setup($tbl, $A);
$GLOBALS['wpdb']->fail_on = "'E201'";
$r = purge_quiet($A, 90);
t('db error: second status chunk fails: first chunk deleted, count returned', 200 === $r && 0 === records_left($A, $E1));
t('db error: second status chunk fails: second chunk untouched', 100 === records_left($A, $E2) && 3 === records_left($A, ['G1', 'G2', 'G3']));
t('db error: second status chunk fails: index written for the first chunk only', $E2 === array_keys(get_option(ikey($A))));
t('db error: second status chunk fails: legacy cursor not moved', false === get_option(ckey($A)));
// The error clears: the next run finishes the work.
$GLOBALS['wpdb']->fail_on = '';
$r = purge_quiet($A, 90);
t('db error: next run completes', 103 === $r && 0 === records_left($A, $E) && 0 === records_left($A, ['G1', 'G2', 'G3']) && [] === get_option(ikey($A)) && 'done' === get_option(ckey($A)));

// An unpaid record 100 days old survives a run in which its status could not be read.
reset_state();
$GLOBALS['opts'][ckey($A)] = 'done';
old_record($A, 'u100', 100); old_row($tbl, 'u100', 'unpaid', 100);
$GLOBALS['wpdb']->fail_on = "'u100'";
t('db error: unpaid 100 days old survives a failed status lookup', 0 === purge_quiet($A, 90) && is_array(get_option(rkey($A, 'u100'))) && isset(get_option(ikey($A))['u100']));
$GLOBALS['wpdb']->fail_on = '';
t('db error: unpaid 100 days old still survives once the lookup works', 0 === purge_quiet($A, 90) && is_array(get_option(rkey($A, 'u100'))));
t('db error: open invoice still paid', InvoiceCheck::is_paid($A, 'u100', $inv, false));

// The legacy walk's read fails (wpdb returns an empty result): not read as "end of table".
reset_state();
foreach (['G1', 'G2'] as $id) { old_record($A, $id, 0, true); old_row($tbl, $id, 'paid', 100); }
$GLOBALS['opts']['coinsnap_core_records_since'] = time() - 100 * DAY_IN_SECONDS;
$GLOBALS['wpdb']->fail_on = 'WHERE id >';
t('db error: legacy read fails: nothing deleted, cursor not done', 0 === purge_quiet($A, 90) && 2 === records_left($A, ['G1', 'G2']) && false === get_option(ckey($A)));
$GLOBALS['opts'][ckey($A)] = 1;
t('db error: legacy read fails: cursor kept where it was', 0 === purge_quiet($A, 90) && 1 === get_option(ckey($A)));
$GLOBALS['wpdb']->fail_on = '';
t('db error: legacy read works again: walk resumes from the cursor', 1 === purge_quiet($A, 90) && is_array(get_option(rkey($A, 'G1'))) && false === get_option(rkey($A, 'G2')) && 'done' === get_option(ckey($A)));

// delete_all(): on a database error it removes the indexed records and keeps the legacy cursor.
foreach (['SHOW TABLES' => 'table check', "FROM $tbl" => 'table read'] as $failing => $what) {
    db_error_setup($tbl, $A);
    $GLOBALS['opts'][ckey($A)] = 2;
    $GLOBALS['wpdb']->fail_on = $failing;
    $r = delete_all_quiet($A);
    t("db error: delete_all, $what fails: indexed records deleted and counted", 300 === $r && 0 === records_left($A, $E));
    t("db error: delete_all, $what fails: legacy records and cursor kept", 3 === records_left($A, ['G1', 'G2', 'G3']) && 2 === get_option(ckey($A)));
    $GLOBALS['wpdb']->fail_on = '';
    t("db error: delete_all, $what fails: a later delete_all removes the rest", 3 === delete_all_quiet($A) && 0 === records_left($A, ['G1', 'G2', 'G3']) && false === get_option(ckey($A)) && false === get_option(ikey($A)));
}

// ---------- BTCPay key acceptance ----------
$S = 'Store1';
$good = ['btcpay.store.canviewinvoices:' . $S, 'btcpay.store.cancreateinvoice:' . $S, 'btcpay.store.canviewstoresettings:' . $S, 'btcpay.store.webhooks.canmodifywebhooks:' . $S];
t('key good', $S === BTCPayAuthorizer::acceptable_key_store($good));
t('key empty', '' === BTCPayAuthorizer::acceptable_key_store([]));
t('key unrestricted', '' === BTCPayAuthorizer::acceptable_key_store(['unrestricted']));
t('key all stores (no store id)', '' === BTCPayAuthorizer::acceptable_key_store(array_map(fn($p) => explode(':', $p)[0], $good)));
t('key two stores', '' === BTCPayAuthorizer::acceptable_key_store(array_merge($good, ['btcpay.store.canviewinvoices:Store2'])));
t('key pull payments extra', '' === BTCPayAuthorizer::acceptable_key_store(array_merge($good, ['btcpay.store.cancreatenonapprovedpullpayments:' . $S])));
t('key canmodifystoresettings extra', '' === BTCPayAuthorizer::acceptable_key_store(array_merge($good, ['btcpay.store.canmodifystoresettings:' . $S])));
t('key server perm', '' === BTCPayAuthorizer::acceptable_key_store(array_merge($good, ['btcpay.server.canmodifyserversettings'])));
t('key missing one', '' === BTCPayAuthorizer::acceptable_key_store(array_slice($good, 0, 3)));
t('key empty store id', '' === BTCPayAuthorizer::acceptable_key_store(array_map(fn($p) => explode(':', $p)[0] . ':', $good)));
$u = BTCPayAuthorizer::get_authorize_url('https://btcpay.test/', BTCPayAuthorizer::REQUIRED_PERMISSIONS, 'App', true, true, 'https://shop/cb', 'id');
t('authorize url strict + minimal perms', strpos($u, 'strict=true') !== false && 4 === substr_count($u, 'permissions=') && strpos($u, 'pullpayment') === false);

// ---------- Settings ----------
reset_state();
$GLOBALS['opts']['plugA_settings'] = ['coinsnap_api_key' => 'csk_SECRET1234', 'btcpay_host' => 'https://btc.one', 'btcpay_api_key' => 'btk_SECRET5678', 'disable_webhook_verification' => true];
t('settings: old disable switch ignored', false === SettingsPage::get_settings_for($A)['disable_webhook_verification']);
$s = SettingsPage::sanitize_for($A, ['coinsnap_api_key' => '', 'btcpay_api_key' => '', 'btcpay_host' => 'https://btc.one', 'disable_webhook_verification' => '1']);
t('settings: empty coinsnap key keeps stored', 'csk_SECRET1234' === $s['coinsnap_api_key']);
t('settings: empty btcpay key same host keeps', 'btk_SECRET5678' === $s['btcpay_api_key']);
t('settings: disable switch cannot be saved', false === $s['disable_webhook_verification']);
$s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => '', 'btcpay_host' => 'https://evil.example']);
t('settings 6.14: new host + empty key drops key', '' === $s['btcpay_api_key']);
$s = SettingsPage::sanitize_for($A, ['coinsnap_api_key' => 'newkey', 'coinsnap_webhook_secret' => 'x', 'btcpay_webhook_secret' => 'y']);
t('settings: new key saved', 'newkey' === $s['coinsnap_api_key']);
t('settings: webhook secrets not writable', !isset($s['coinsnap_webhook_secret']) && !isset($s['btcpay_webhook_secret']));

// ---------- check_webhook ----------
$hook = 'https://shop.example.test/wp-json/plugA/v1/webhook/coinsnap';
foreach (['coinsnap', 'btcpay'] as $prov) {
    reset_state();
    $GLOBALS['opts']['plugA_settings'] = ['coinsnap_api_key' => 'k', 'coinsnap_store_id' => 's', 'btcpay_host' => 'https://btc.test', 'btcpay_api_key' => 'k', 'btcpay_store_id' => 's'];
    $GLOBALS['opts']['plugA_webhook'] = [$prov => ['id' => 'W1', 'secret' => 'sec']];
    $p = $prov === 'btcpay' ? new BTCPayProvider($A) : new CoinsnapProvider($A);
    $url = $prov === 'btcpay' ? str_replace('coinsnap', 'btcpay', $hook) : $hook;
    t("$prov check_webhook network error = true (keep)", true === $p->check_webhook());
    $GLOBALS['http'] = [['GET', resp(502, 'bad gateway')]];
    t("$prov check_webhook 5xx = true (keep)", true === $p->check_webhook());
    $GLOBALS['http'] = [['GET', resp(200, [['id' => 'W1', 'url' => $url]])]];
    t("$prov check_webhook present = true", true === $p->check_webhook());
    $GLOBALS['http'] = [['GET', resp(200, [])]];
    t("$prov check_webhook missing = false", false === $p->check_webhook());
    $GLOBALS['http'] = [['GET', resp(401, ['error' => 'x'])]];
    // 6.15: 401 is "could not be asked", not "missing" (was false until 1.2.0).
    t("$prov check_webhook 401 = true (keep)", true === $p->check_webhook());
}
// Coinsnap answers the list of a store without webhooks with 400 {"message":"No webhooks found."}, not 200 [].
// That is "missing" (register a new one), and a first connection registers without asking for the list.
reset_state();
$GLOBALS['opts']['plugA_settings'] = ['coinsnap_api_key' => 'k', 'coinsnap_store_id' => 's'];
$GLOBALS['opts']['plugA_webhook'] = ['coinsnap' => ['id' => 'W1', 'secret' => 'sec']];
$GLOBALS['http'] = [['GET', resp(400, ['message' => 'No webhooks found.'])]];
t('coinsnap check_webhook 400 "No webhooks found." = false (register)', false === (new CoinsnapProvider($A))->check_webhook());
$GLOBALS['opts']['plugA_webhook'] = ['coinsnap' => ['id' => '', 'secret' => '']]; // after a secret rotation
t('coinsnap check_webhook 400 with a forgotten webhook = false (register)', false === (new CoinsnapProvider($A))->check_webhook());
unset($GLOBALS['opts']['plugA_webhook']);
$GLOBALS['http_log'] = [];
t('coinsnap check_webhook first connection = false (register)', false === (new CoinsnapProvider($A))->check_webhook());
t('coinsnap check_webhook first connection does not ask for the list', [] === $GLOBALS['http_log']);
$GLOBALS['http'] = [['POST', resp(200, ['id' => '7', 'secret' => 'NEW', 'url' => $hook, 'events' => ['New']])]];
$r = (new CoinsnapProvider($A))->register_webhook();
t('coinsnap register_webhook on an empty store returns id and secret', !isset($r['error']) && $r['result']['id'] === '7' && $r['result']['secret'] === 'NEW');

// ---------- check_webhook: rule 6.15 ----------
// Only a readable list without our webhook, or Coinsnap's exact 400 reply, means "register one".
function cw615(string $prov, $answer) {
    global $A;
    reset_state();
    $GLOBALS['opts']['plugA_settings'] = ['coinsnap_api_key' => 'k', 'coinsnap_store_id' => 's', 'btcpay_host' => 'https://btc.test', 'btcpay_api_key' => 'k', 'btcpay_store_id' => 's'];
    $GLOBALS['opts']['plugA_webhook'] = [$prov => ['id' => 'wh1', 'secret' => 's']];
    $GLOBALS['http'] = null === $answer ? [] : [['GET', $answer]];
    $p   = $prov === 'btcpay' ? new BTCPayProvider($A) : new CoinsnapProvider($A);
    $res = $p->check_webhook();
    $bad = 0;
    foreach ($GLOBALS['http_log'] as $e) { if (strpos($e, 'DELETE ') === 0 || strpos($e, 'POST ') === 0) { $bad++; } }
    return [$res, 0 === $bad];
}
$hook615 = 'https://shop.example.test/wp-json/plugA/v1/webhook/';
$cases615 = [
    ['coinsnap', '400 No webhooks found.', resp(400, ['message' => 'No webhooks found.']), false],
    ['coinsnap', '400 other message', resp(400, ['message' => 'Store not found']), true],
    ['coinsnap', '400 not json', resp(400, 'not json'), true],
    ['coinsnap', '401', resp(401, ['message' => 'Unauthorized']), true],
    ['coinsnap', '403', resp(403, []), true],
    ['coinsnap', '429', resp(429, []), true],
    ['coinsnap', '404', resp(404, []), true],
    ['coinsnap', '500', resp(500, []), true],
    ['coinsnap', 'network error', null, true],
    ['coinsnap', '200 empty list', resp(200, []), false],
    ['coinsnap', '200 list with our webhook', resp(200, [['id' => 'wh1', 'url' => $hook615 . 'coinsnap']]), true],
    ['btcpay', '401', resp(401, []), true],
    ['btcpay', '400 No webhooks found. (not a BTCPay reply)', resp(400, ['message' => 'No webhooks found.']), true],
    ['btcpay', '200 empty list', resp(200, []), false],
    ['coinsnap', '200 not json', resp(200, 'not json'), true],
    ['coinsnap', '200 empty body', resp(200, ''), true],
    ['coinsnap', '200 object body', resp(200, ['message' => 'x']), true],
    ['btcpay', '200 not json', resp(200, 'not json'), true],
    ['btcpay', '200 empty body', resp(200, ''), true],
    ['btcpay', '200 object body', resp(200, ['message' => 'x']), true],
    ['coinsnap', '200 empty object {}', resp(200, '{}'), true],
    ['btcpay', '200 empty object {}', resp(200, '{}'), true],
    ['coinsnap', '200 empty object with whitespace', resp(200, " \n{ }"), true],
    ['btcpay', '200 empty object with whitespace', resp(200, " \n{ }"), true],
    ['coinsnap', '200 "[]" body', resp(200, '[]'), false],
    ['btcpay', '200 "[]" body', resp(200, '[]'), false],
    ['coinsnap', '200 "[]" body with whitespace', resp(200, "\n [ ] \n"), false],
    ['btcpay', '200 "[]" body with whitespace', resp(200, "\n [ ] \n"), false],
];
foreach ($cases615 as [$prov, $label, $answer, $expect]) {
    [$res, $clean] = cw615($prov, $answer);
    t("6.15 $prov $label = " . ($expect ? 'true' : 'false'), $expect === $res);
    if ($expect) { t("6.15 $prov $label: no DELETE or POST", $clean); }
}
// The matcher above is live: a readable list holding our URL under another id makes check_webhook() delete that webhook.
foreach (['coinsnap', 'btcpay'] as $prov) {
    [$res, $clean] = cw615($prov, resp(200, [['id' => 'other', 'url' => $hook615 . $prov]]));
    t("6.15 $prov 200 list with our URL under another id = false", false === $res);
    t("6.15 $prov 200 list with our URL under another id: the DELETE is seen", false === $clean);
    t("6.15 $prov 200 list with our URL under another id: logged as DELETE", 1 === count(array_filter($GLOBALS['http_log'], function ($e) { return strpos($e, 'DELETE ') === 0 && substr($e, -strlen('/other')) === '/other'; })));
}

// ---------- exchange rates: not needed for Coinsnap ----------
reset_state();
$GLOBALS['http_log'] = [];
$r = \CoinsnapCore\Util\ExchangeRates::check_payment_data(0.0, 'EUR', 'coinsnap', 'calculation');
t('rates down: the Coinsnap minimum amount is still known', true === $r['result'] && 0.01 === $r['min_value']);
$r = \CoinsnapCore\Util\ExchangeRates::check_payment_data(5.0, 'SATS', 'coinsnap');
t('rates down: a Coinsnap amount is accepted', true === $r['result']);
$r = \CoinsnapCore\Util\ExchangeRates::check_payment_data(0.001, 'EUR', 'coinsnap');
t('rates down: a Coinsnap amount under the minimum is still refused', false === $r['result'] && 'amountError' === $r['error']);
$r = \CoinsnapCore\Util\ExchangeRates::check_payment_data(5.0, 'XYZ', 'coinsnap');
t('rates down: an unsupported Coinsnap currency is still refused', false === $r['result'] && 'currencyError' === $r['error']);
t('Coinsnap checks make no rates request', [] === $GLOBALS['http_log']);
$r = \CoinsnapCore\Util\ExchangeRates::check_payment_data(5.0, 'EUR', 'lightning');
t('rates down: BTCPay gets an error result', false === $r['result'] && 'ratesLoadingError' === $r['error']);
t('BTCPay asks for rates once', 1 === count($GLOBALS['http_log']));

// ---------- parse_webhook ----------
function setup_api(array $routes) {
    reset_state();
    $GLOBALS['opts']['plugA_settings'] = ['coinsnap_api_key' => 'csk_SECRET1234', 'coinsnap_store_id' => 'STOREID9876', 'btcpay_host' => 'https://btc.test', 'btcpay_api_key' => 'btk_SECRET', 'btcpay_store_id' => 'STOREID9876', 'log_level' => 'info'];
    $GLOBALS['wpdb']->tables['wp_plugA_payments'] = ['invP' => 'unpaid'];
    InvoiceCheck::record($GLOBALS['A'], 'invP', '10.00000000', 'EUR');
    $GLOBALS['http'] = $routes;
}
$settled = ['id' => 'invP', 'status' => 'Settled', 'currency' => 'EUR', 'fiatAmount' => '10.00', 'amount' => '10.00', 'additionalStatus' => 'None'];
clear_logs($A);
setup_api([['/invoices/invP', resp(200, $settled)]]);
$r = WebhookHelper::parse_webhook('coinsnap', ['invoiceId' => 'invP', 'type' => 'Settled'], $A);
t('pw real payment paid', true === $r['paid'] && false === $r['retry']);
setup_api([['/invoices/', resp(400, ['error' => 'not found'])]]);
$r = WebhookHelper::parse_webhook('coinsnap', ['invoiceId' => 'testinv', 'type' => 'Settled'], $A);
t('pw dashboard test webhook: not paid, no retry', false === $r['paid'] && false === $r['retry']);
setup_api([['/invoices/', resp(503, 'down')]]);
$r = WebhookHelper::parse_webhook('coinsnap', ['invoiceId' => 'invP', 'type' => 'Settled'], $A);
t('pw coinsnap 5xx -> retry', false === $r['paid'] && true === $r['retry']);
setup_api([]);
$r = WebhookHelper::parse_webhook('coinsnap', ['invoiceId' => 'invP', 'type' => 'Settled'], $A);
t('pw coinsnap network down -> retry', false === $r['paid'] && true === $r['retry']);
setup_api([['/api/v1/stores/', resp(503, 'down')], ['/api/stores/', resp(404, 'no such route')]]);
$r = WebhookHelper::parse_webhook('coinsnap', ['invoiceId' => 'invP', 'type' => 'Settled'], $A);
t('pw coinsnap v1 5xx + legacy path 404 -> retry', false === $r['paid'] && true === $r['retry']);
setup_api([['/invoices/invP', resp(200, ['status' => 'New'] + $settled)]]);
$r = WebhookHelper::parse_webhook('coinsnap', ['invoiceId' => 'invP', 'type' => 'Settled'], $A);
t('pw forged Settled (API says New) not paid', false === $r['paid']);
foreach (['New', 'Expired', 'Invalid', 'Processing'] as $st) { setup_api([['/invoices/invP', resp(200, ['status' => $st] + $settled)]]); t("pw status $st not paid", false === WebhookHelper::parse_webhook('coinsnap', ['invoiceId' => 'invP', 'type' => $st], $A)['paid']); }
setup_api([['/invoices/invP', resp(200, ['fiatAmount' => '1.00'] + $settled)]]);
t('pw underpaid not paid', false === WebhookHelper::parse_webhook('coinsnap', ['invoiceId' => 'invP'], $A)['paid']);
setup_api([['/invoices/invP', resp(200, ['currency' => 'USD'] + $settled)]]);
t('pw wrong currency not paid', false === WebhookHelper::parse_webhook('coinsnap', ['invoiceId' => 'invP'], $A)['paid']);
setup_api([['/invoices/invP', resp(200, $settled)]]);
t('pw no instance -> never paid', false === WebhookHelper::parse_webhook('coinsnap', ['invoiceId' => 'invP', 'type' => 'Settled'])['paid'] && $GLOBALS['doing_wrong'] > 0);
t('pw invoiceId non-string ignored', '' === WebhookHelper::parse_webhook('coinsnap', ['invoiceId' => ['x']], $A)['invoice_id']);
setup_api([['/invoices/invP', resp(200, $settled)]]);
t('pw btcpay paid', true === WebhookHelper::parse_webhook('btcpay', ['invoiceId' => 'invP', 'type' => 'InvoiceSettled'], $A)['paid']);
setup_api([['/invoices/invP', resp(200, ['additionalStatus' => 'Marked'] + $settled)]]);
t('pw btcpay Marked not paid', false === WebhookHelper::parse_webhook('btcpay', ['invoiceId' => 'invP', 'type' => 'InvoiceSettled'], $A)['paid']);
setup_api([['/invoices/', resp(404, '')]]);
$r = WebhookHelper::parse_webhook('btcpay', ['invoiceId' => 'nope'], $A);
t('pw btcpay 404: no retry', false === $r['paid'] && false === $r['retry']);
setup_api([['/invoices/', resp(500, '')]]);
t('pw btcpay 500: retry', true === WebhookHelper::parse_webhook('btcpay', ['invoiceId' => 'invP'], $A)['retry']);
$l = log_text($A);
t('pw logs forged status', strpos($l, 'SECURITY webhook reason=forged status invoice=invP') !== false);
t('pw logs unknown invoice', strpos($l, 'reason=unknown invoice') !== false);
t('pw logs retry', strpos($l, 'reason=retry: API unavailable') !== false);
t('pw logs status New', strpos($l, 'reason=status New') !== false);
t('pw log has no key/store id', strpos($l, 'SECRET') === false && strpos($l, 'STOREID') === false);

// ---------- create_invoice: orderId and metadata ----------
// Captures the create-invoice request body for both providers (fake HTTP, no real API).
function capture_create(string $prov, array $invoice_data, string $currency = 'EUR', int $amount = 1500): array {
    setup_api([]);
    $GLOBALS['captured'] = null;
    $GLOBALS['http'] = [['POST ', function ($url, $args) { $GLOBALS['captured'] = json_decode($args['body'], true); return resp(200, ['id' => 'invNew', 'checkoutLink' => 'https://pay.test/i/invNew']); }]];
    $p = $prov === 'btcpay' ? new BTCPayProvider($GLOBALS['A']) : new CoinsnapProvider($GLOBALS['A']);
    $r = $p->create_invoice(42, $amount, $currency, $invoice_data);
    return [$r, $GLOBALS['captured'] ?? []];
}
$full = [
    'order_id'    => 'donation_123',
    'email'       => 'jane@example.test',
    'name'        => 'Jane Doe',
    'description' => 'Thank you',
    'metadata'    => [
        'platform'   => 'wordpress',
        'campaignId' => '7',
        'publicDonor' => '0',
        'satsamount' => '',
        'lineItems'  => [['name' => 'Donation', 'quantity' => 1, 'price' => 15, 'sku' => ''], ['name' => '', 'quantity' => null]],
        'formFields' => ['Company' => 'ACME', 'Empty' => ''],
        'nothing'    => [],
    ],
];
foreach (['coinsnap', 'btcpay'] as $prov) {
    [$r, $b] = capture_create($prov, $full);
    $m = $b['metadata'] ?? [];
    t("ci $prov invoice returned", ($r['invoice_id'] ?? '') === 'invNew');
    t("ci $prov metadata.orderId", ($m['orderId'] ?? null) === 'donation_123');
    t("ci $prov metadata.orderNumber defaults to order_id", ($m['orderNumber'] ?? null) === 'donation_123');
    t("ci $prov buyer fields", ($m['buyerEmail'] ?? '') === 'jane@example.test' && ($m['buyerName'] ?? '') === 'Jane Doe' && ($m['customerName'] ?? '') === 'Jane Doe' && ($m['itemDesc'] ?? '') === 'Thank you');
    t("ci $prov legacy keys kept", ($m['form_id'] ?? null) === 42 && ($m['email'] ?? '') === 'jane@example.test');
    t("ci $prov custom metadata passed through", ($m['platform'] ?? '') === 'wordpress' && ($m['campaignId'] ?? '') === '7' && ($m['publicDonor'] ?? null) === '0');
    t("ci $prov nested arrays passed, empties dropped", ($m['lineItems'] ?? null) === [['name' => 'Donation', 'quantity' => 1, 'price' => 15]] && ($m['formFields'] ?? null) === ['Company' => 'ACME']);
    t("ci $prov empty values not sent", !array_key_exists('satsamount', $m) && !array_key_exists('nothing', $m));
    t("ci $prov amount", (string) ($b['amount'] ?? '') === '15');
}
[, $b] = capture_create('coinsnap', $full);
t('ci coinsnap top-level orderId', ($b['orderId'] ?? null) === 'donation_123');
t('ci coinsnap top-level buyerEmail', ($b['buyerEmail'] ?? null) === 'jane@example.test');
t('ci coinsnap referralCode kept', array_key_exists('referralCode', $b));
[, $b] = capture_create('btcpay', $full);
t('ci btcpay no top-level orderId/buyerEmail (BTCPay reads metadata)', !array_key_exists('orderId', $b) && !array_key_exists('buyerEmail', $b));
// Caller metadata wins; top-level orderId follows metadata.orderId.
[, $b] = capture_create('coinsnap', ['order_id' => 'A1', 'metadata' => ['orderId' => 'B2', 'orderNumber' => 'No. 5']]);
t('ci metadata.orderId wins and top-level matches', ($b['orderId'] ?? '') === 'B2' && ($b['metadata']['orderId'] ?? '') === 'B2' && ($b['metadata']['orderNumber'] ?? '') === 'No. 5');
[, $b] = capture_create('btcpay', ['order_id' => 'A1', 'order_number' => '1001']);
t('ci order_number sets orderNumber', ($b['metadata']['orderId'] ?? '') === 'A1' && ($b['metadata']['orderNumber'] ?? '') === '1001');
[, $b] = capture_create('coinsnap', ['metadata' => ['orderId' => 77]]);
t('ci numeric orderId sent as string', ($b['orderId'] ?? null) === '77' && ($b['metadata']['orderId'] ?? null) === '77');
// Nothing given: no orderId/buyerEmail sent (Coinsnap then makes its own), no empty strings in metadata.
[, $b] = capture_create('coinsnap', []);
t('ci empty data: no orderId, no buyerEmail', !array_key_exists('orderId', $b) && !array_key_exists('buyerEmail', $b));
t('ci empty data: metadata has no empty strings', $b['metadata'] === ['form_id' => 42]);
[, $b] = capture_create('coinsnap', ['buyer_email' => 'old@example.test']);
t('ci buyer_email alias still works', ($b['buyerEmail'] ?? '') === 'old@example.test' && ($b['metadata']['buyerEmail'] ?? '') === 'old@example.test');
[, $b] = capture_create('btcpay', ['order_id' => 'S1'], 'SATS', 2100);
t('ci btcpay SATS amount unchanged', ($b['amount'] ?? '') === '2100' && ($b['metadata']['orderId'] ?? '') === 'S1');
[$r, $b] = capture_create('coinsnap', ['order_id' => 'R1']);
$rec = get_option('coinsnap_core_inv_' . md5('plugA_settings|invNew'));
t('ci amount record still written', is_array($rec) && $rec['amount'] === '15.00000000' && $rec['currency'] === 'EUR');

// ---------- create_invoice: the server's refusal reaches the caller ----------
$dust = ['message' => 'Amount is below the on-chain dust threshold. Enable Lightning on this store to accept smaller amounts.'];
setup_api([['/api/v1/stores/', resp(400, $dust)], ['/api/stores/', resp(404, '<pre>Cannot POST</pre>')]]);
$r = (new CoinsnapProvider($A))->create_invoice(42, 100, 'SATS', []);
t('ci 400 with message: invoice_refused + message', ($r['error'] ?? '') === 'invoice_refused' && ($r['status'] ?? 0) === 400 && ($r['message'] ?? '') === $dust['message'] && empty($r['invoice_id']));
t('ci 400: legacy path not tried', 1 === count($GLOBALS['http_log']));
setup_api([['/api/v1/stores/', resp(422, ['message' => '<b>Bad</b> currency'])]]);
$r = (new CoinsnapProvider($A))->create_invoice(42, 100, 'SATS', []);
t('ci 422 message is plain text', ($r['error'] ?? '') === 'invoice_refused' && ($r['message'] ?? '') === 'Bad currency');
setup_api([['/api/v1/stores/', resp(400, ['error' => 'x'])]]);
$r = (new CoinsnapProvider($A))->create_invoice(42, 100, 'SATS', []);
t('ci 400 without message: invoice_refused, empty message', ($r['error'] ?? '') === 'invoice_refused' && ($r['message'] ?? null) === '');
// Auth and server errors stay an empty result (nothing from them is shown to visitors).
foreach ([[401, ['message' => 'Invalid API key']], [403, ['message' => 'Forbidden']], [500, ['message' => 'boom']]] as [$code, $b]) {
    setup_api([['/api/v1/stores/', resp($code, $b)], ['/api/stores/', resp(404, 'nope')]]);
    t("ci $code -> empty result", [] === (new CoinsnapProvider($A))->create_invoice(42, 100, 'SATS', []));
}

// ---------- create_invoice: redirect and details ----------
// Old callers: the exact body, nothing new in it.
[, $b] = capture_create('coinsnap', ['order_id' => 'R1']);
t('rd coinsnap old caller: exact body', $b === ['amount' => 15, 'currency' => 'EUR', 'referralCode' => $b['referralCode'] ?? null, 'metadata' => ['form_id' => 42, 'orderId' => 'R1', 'orderNumber' => 'R1'], 'checkout' => ['defaultPaymentMethod' => 'LightningNetwork'], 'orderId' => 'R1']);
t('rd coinsnap no redirect keys', !array_key_exists('redirectUrl', $b) && !array_key_exists('redirectAutomatically', $b) && !array_key_exists('redirectURL', $b['checkout']));
[, $b] = capture_create('btcpay', ['order_id' => 'R1']);
t('rd btcpay old caller: exact body', $b === ['amount' => '15', 'currency' => 'EUR', 'metadata' => ['form_id' => 42, 'orderId' => 'R1', 'orderNumber' => 'R1']]);
t('rd btcpay no checkout block', !array_key_exists('checkout', $b));

$ret = 'https://shop.example.test/thanks?x=1';
[, $b] = capture_create('coinsnap', ['redirect_url' => $ret]);
t('rd coinsnap redirectUrl sent, automatic true', ($b['redirectUrl'] ?? null) === $ret && ($b['redirectAutomatically'] ?? null) === true);
t('rd coinsnap keeps defaultPaymentMethod', ($b['checkout']['defaultPaymentMethod'] ?? '') === 'LightningNetwork' && !isset($b['checkout']['redirectURL']));
[, $b] = capture_create('btcpay', ['redirect_url' => $ret]);
t('rd btcpay checkout.redirectURL sent, automatic true', ($b['checkout']['redirectURL'] ?? null) === $ret && ($b['checkout']['redirectAutomatically'] ?? null) === true);
t('rd btcpay nothing top-level', !array_key_exists('redirectUrl', $b) && !array_key_exists('redirectAutomatically', $b));
foreach (['coinsnap', 'btcpay'] as $prov) {
    foreach (['https://evil.example/', 'https://shop.example.test.evil.example/', 'https://shop.example.test@evil.example/', 'javascript:alert(1)', '//evil.example/x', 'ftp://shop.example.test/x', '/relative', 'https://shop.example.test\\@evil.example/', "https://shop.example.test/a b", '', 42, ['https://shop.example.test/']] as $bad) {
        [, $b] = capture_create($prov, ['redirect_url' => $bad]);
        $sent = $prov === 'btcpay' ? ($b['checkout'] ?? []) : $b;
        t("rd $prov bad url not sent: " . json_encode($bad), !isset($sent['redirectUrl']) && !isset($sent['redirectURL']) && !isset($sent['redirectAutomatically']));
    }
    [, $b] = capture_create($prov, ['redirect_url' => 'HTTPS://Shop.Example.Test/x']);
    $sent = $prov === 'btcpay' ? $b['checkout'] : $b;
    t("rd $prov host and scheme compared case-insensitively", ($sent['redirectUrl'] ?? $sent['redirectURL'] ?? '') === 'HTTPS://Shop.Example.Test/x');
}
[, $b] = capture_create('coinsnap', ['redirect_url' => $ret, 'redirect_automatically' => false]);
t('rd coinsnap automatic false sent', ($b['redirectUrl'] ?? null) === $ret && array_key_exists('redirectAutomatically', $b) && $b['redirectAutomatically'] === false);
[, $b] = capture_create('btcpay', ['redirect_url' => $ret, 'redirect_automatically' => false]);
t('rd btcpay automatic false sent', ($b['checkout']['redirectURL'] ?? null) === $ret && $b['checkout']['redirectAutomatically'] === false);
[, $b] = capture_create('coinsnap', ['redirect_automatically' => true]);
t('rd coinsnap automatic true without URL', ($b['redirectAutomatically'] ?? null) === true && !array_key_exists('redirectUrl', $b));
[, $b] = capture_create('btcpay', ['redirect_automatically' => true]);
t('rd btcpay automatic true without URL', ($b['checkout'] ?? null) === ['redirectAutomatically' => true]);
[, $b] = capture_create('coinsnap', ['redirect_url' => 'https://evil.example/', 'redirect_automatically' => true]);
t('rd evil URL with flag: flag only', ($b['redirectAutomatically'] ?? null) === true && !array_key_exists('redirectUrl', $b));
foreach (['coinsnap', 'btcpay'] as $prov) {
    [, $b] = capture_create($prov, ['redirect_url' => $ret, 'redirect_automatically' => true, 'order_id' => 'R1']);
    t("rd $prov new keys do not leak into metadata", $b['metadata'] === ['form_id' => 42, 'orderId' => 'R1', 'orderNumber' => 'R1']);
}

// Details from the reply.
function capture_reply(string $prov, array $reply): array {
    setup_api([]);
    $GLOBALS['http'] = [['POST ', resp(200, $reply)]];
    $p = $prov === 'btcpay' ? new BTCPayProvider($GLOBALS['A']) : new CoinsnapProvider($GLOBALS['A']);
    return $p->create_invoice(42, 1500, 'EUR', []);
}
$reply = ['id' => 'invD', 'checkoutLink' => 'https://pay.test/i/invD', 'lightningInvoice' => 'lnbc1x', 'bip21' => 'bitcoin:bc1qabc?amount=0.001',
    'qrCodes' => ['lightningQR' => 'data:image/png;base64,AAA', 'bip21QR' => 'data:image/png;base64,BBB', 'junk' => 'https://x.test/q.png'], 'apiKey' => 'SECRET', 'storeId' => 'S', 'expiresAt' => 1900000000];
foreach (['coinsnap', 'btcpay'] as $prov) {
    $r = capture_reply($prov, $reply);
    $d = $r['details'] ?? [];
    t("rd $prov invoice_id and payment_url unchanged", ($r['invoice_id'] ?? '') === 'invD' && ($r['payment_url'] ?? '') === 'https://pay.test/i/invD');
    t("rd $prov details lightningInvoice, bip21, qrCodes", ($d['lightningInvoice'] ?? '') === 'lnbc1x' && ($d['bip21'] ?? '') === 'bitcoin:bc1qabc?amount=0.001' && ($d['qrCodes'] ?? null) === ['lightningQR' => 'data:image/png;base64,AAA', 'bip21QR' => 'data:image/png;base64,BBB']);
    t("rd $prov details no apiKey or other fields", !array_key_exists('apiKey', $d) && !array_key_exists('storeId', $d) && !array_key_exists('id', $d));
    t("rd $prov details checkoutLink and expiresAt", ($d['checkoutLink'] ?? '') === 'https://pay.test/i/invD' && ($d['expiresAt'] ?? null) === 1900000000);
    $r = capture_reply($prov, ['id' => 'invE', 'checkoutLink' => 'https://pay.test/i/invE']);
    t("rd $prov reply without payment fields: details is only checkoutLink", ($r['details'] ?? null) === ['checkoutLink' => 'https://pay.test/i/invE']);
    $r = capture_reply($prov, ['id' => 'invF', 'checkoutLink' => 'https://pay.test/i/invF', 'qrCodes' => 'x', 'bip21' => ['a'], 'onchainAddress' => '', 'paymentLink' => 'lightning:lnbc2']);
    t("rd $prov wrong-typed or empty fields dropped", ($r['details'] ?? null) === ['paymentLink' => 'lightning:lnbc2', 'checkoutLink' => 'https://pay.test/i/invF']);
}
[$r] = capture_create('coinsnap', ['order_id' => 'R1']);
$rec = get_option('coinsnap_core_inv_' . md5('plugA_settings|invNew'));
t('rd amount record still written', is_array($rec) && $rec['amount'] === '15.00000000');

// ---------- create_invoice: validated details, scheme, with_details ----------
// Redirect scheme: https, or the scheme of home_url().
foreach (['coinsnap', 'btcpay'] as $prov) {
    $sentf = function (array $b) use ($prov) { $x = $prov === 'btcpay' ? ($b['checkout'] ?? []) : $b; return $x['redirectUrl'] ?? $x['redirectURL'] ?? null; };
    [, $b] = capture_create($prov, ['redirect_url' => 'http://shop.example.test/x']);
    t("rv $prov http URL on https site not sent", null === $sentf($b));
    [, $b] = capture_create($prov, ['redirect_url' => 'https://shop.example.test/x']);
    t("rv $prov https URL on https site sent", 'https://shop.example.test/x' === $sentf($b));
    $GLOBALS['home_scheme'] = 'http';
    [, $b] = capture_create($prov, ['redirect_url' => 'http://shop.example.test/x']);
    t("rv $prov http URL on http site sent", 'http://shop.example.test/x' === $sentf($b));
    [, $b] = capture_create($prov, ['redirect_url' => 'https://shop.example.test/x']);
    t("rv $prov https URL on http site sent", 'https://shop.example.test/x' === $sentf($b));
    unset($GLOBALS['home_scheme']);
    foreach (["https://shop.example.test/a\tb", "https://shop.example.test/a\nb", "https://shop.example.test/a\0b", "https://shop.example.test/x\r\nSet-Cookie: a=b"] as $bad) {
        [, $b] = capture_create($prov, ['redirect_url' => $bad]);
        t("rv $prov control char URL not sent: " . json_encode($bad), null === $sentf($b));
    }
}

// qrCodes: allowed keys, data:image/ or https:// only, no markup.
$qr = fn(array $codes) => capture_reply('coinsnap', ['id' => 'q', 'checkoutLink' => 'https://pay.test/i/q', 'qrCodes' => $codes])['details']['qrCodes'] ?? null;
t('rq data URI kept', ['lightningQR' => 'data:image/png;base64,AAA='] === $qr(['lightningQR' => 'data:image/png;base64,AAA=']));
t('rq https URL kept', ['bip21QR' => 'https://pay.test/qr/1.png'] === $qr(['bip21QR' => 'https://pay.test/qr/1.png']));
t('rq bitcoinQR kept', ['bitcoinQR' => 'https://pay.test/qr/2.png'] === $qr(['bitcoinQR' => 'https://pay.test/qr/2.png']));
t('rq svg markup dropped', null === $qr(['lightningQR' => '<svg onload=alert(1)>']));
t('rq javascript: dropped', null === $qr(['lightningQR' => 'javascript:alert(1)']));
t('rq data:text/html dropped', null === $qr(['lightningQR' => 'data:text/html;base64,PHNjcmlwdD4=']));
t('rq http (not https) dropped', null === $qr(['lightningQR' => 'http://pay.test/q.png']));
t('rq quote dropped', null === $qr(['lightningQR' => 'https://pay.test/q.png" onerror="x']));
t('rq apostrophe, space, backslash, bracket dropped', null === $qr(['a' => 1, 'lightningQR' => "https://p.test/'x", 'bip21QR' => 'https://p.test/a b', 'bitcoinQR' => 'https://p.test/a\\b']) && null === $qr(['lightningQR' => 'https://p.test/<x']));
t('rq unknown key dropped', null === $qr(['evilQR' => 'https://pay.test/q.png']));
t('rq nested/non-string dropped', null === $qr(['lightningQR' => ['https://pay.test/q.png'], 'bip21QR' => 5, 'bitcoinQR' => null]));
t('rq mixed: only valid kept', ['bip21QR' => 'data:image/png;base64,B'] === $qr(['lightningQR' => '<svg>', 'bip21QR' => 'data:image/png;base64,B', 'x' => 'https://a.test/']));
t('rq all dropped: no qrCodes key', !array_key_exists('qrCodes', capture_reply('btcpay', ['id' => 'q', 'checkoutLink' => 'https://pay.test/i/q', 'qrCodes' => ['lightningQR' => 'x']])['details']));

// Other fields: validated, not sanitized.
$bip = 'bitcoin:bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq?amount=0.001&label=My%20Shop';
$dd = capture_reply('coinsnap', ['id' => 'v', 'checkoutLink' => 'https://pay.test/i/v', 'bip21' => $bip, 'paymentLink' => 'lightning:lnbc1abc', 'lightningInvoice' => 'lnbc1abc', 'onchainAddress' => 'bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq'])['details'];
t('rv BIP21 with %20 label byte-identical', ($dd['bip21'] ?? null) === $bip);
t('rv valid fields kept', ($dd['paymentLink'] ?? '') === 'lightning:lnbc1abc' && ($dd['lightningInvoice'] ?? '') === 'lnbc1abc' && ($dd['onchainAddress'] ?? '') === 'bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq');
foreach (['lightningInvoice', 'onchainAddress', 'bip21', 'paymentLink'] as $k) {
    $dd = capture_reply('coinsnap', ['id' => 'v', 'checkoutLink' => 'https://pay.test/i/v', $k => '<script>alert(1)</script>'])['details'];
    t("rv $k with script dropped", !array_key_exists($k, $dd));
}
$dd = capture_reply('coinsnap', ['id' => 'v', 'checkoutLink' => 'https://pay.test/i/v', 'lightningInvoice' => 'lnbc1 abc', 'bip21' => 'https://x.test', 'onchainAddress' => 'short', 'paymentLink' => 'javascript:alert(1)'])['details'];
t('rv wrong format dropped', $dd === ['checkoutLink' => 'https://pay.test/i/v']);
t('rv checkoutLink with markup dropped', !array_key_exists('checkoutLink', capture_reply('coinsnap', ['id' => 'v', 'checkoutLink' => 'https://pay.test/i/v"<b>'])['details'] ?? []));
t('rv checkoutLink javascript: dropped', !array_key_exists('checkoutLink', capture_reply('coinsnap', ['id' => 'v', 'checkoutLink' => 'javascript:alert(1)'])['details'] ?? []));
t('rv expiresAt digit string becomes int', 1712345678 === capture_reply('coinsnap', ['id' => 'v', 'checkoutLink' => 'https://pay.test/i/v', 'expiresAt' => '1712345678'])['details']['expiresAt']);
t('rv expiresAt "soon" dropped', !array_key_exists('expiresAt', capture_reply('coinsnap', ['id' => 'v', 'checkoutLink' => 'https://pay.test/i/v', 'expiresAt' => 'soon'])['details']));
$r = capture_reply('btcpay', ['id' => 'v', 'checkoutLink' => 'https://pay.test/i/v']);
t('rv checkoutLink equals payment_url', $r['details']['checkoutLink'] === $r['payment_url']);

// BTCPay with_details: second request only on ask.
$pmurl = '/api/v1/stores/STOREID/invoices/invW/payment-methods';
$mk = function ($pm, array $data) {
    setup_api([]);
    $GLOBALS['http'] = [['POST ', resp(200, ['id' => 'invW', 'checkoutLink' => 'https://pay.test/i/invW'])], ['GET ', $pm]];
    return (new BTCPayProvider($GLOBALS['A']))->create_invoice(42, 1500, 'EUR', $data);
};
$list = [['paymentLink' => 'bitcoin:bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq?amount=0.001', 'destination' => 'bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq'], ['paymentLink' => 'lightning:LNBC10U1PABC', 'destination' => 'LNBC10U1PABC']];
$r = $mk(resp(200, $list), []);
t('wd absent: exactly one request (the POST)', 1 === count($GLOBALS['http_log']) && 0 === strpos($GLOBALS['http_log'][0], 'POST ') && $r['details'] === ['checkoutLink' => 'https://pay.test/i/invW']);
$r = $mk(resp(200, $list), ['with_details' => true]);
$d = $r['details'] ?? [];
t('wd true: two requests, GET payment-methods of the new invoice', 2 === count($GLOBALS['http_log']) && 0 === strpos($GLOBALS['http_log'][1], 'GET ') && substr($GLOBALS['http_log'][1], -strlen('/invoices/invW/payment-methods')) === '/invoices/invW/payment-methods');
t('wd true: paymentLink, lightningInvoice, bip21, onchainAddress', ($d['paymentLink'] ?? '') === 'lightning:LNBC10U1PABC' && ($d['lightningInvoice'] ?? '') === 'LNBC10U1PABC' && ($d['bip21'] ?? '') === $list[0]['paymentLink'] && ($d['onchainAddress'] ?? '') === 'bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq');
t('wd true: invoice_id and payment_url as before', ($r['invoice_id'] ?? '') === 'invW' && ($r['payment_url'] ?? '') === 'https://pay.test/i/invW');
$r = $mk(resp(200, [['paymentLink' => 'bitcoin:bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq', 'destination' => 'bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq']]), ['with_details' => true]);
t('wd bitcoin only: bip21, onchainAddress and paymentLink, no lightningInvoice', ($r['details']['bip21'] ?? '') === 'bitcoin:bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq' && ($r['details']['paymentLink'] ?? '') === $r['details']['bip21'] && !isset($r['details']['lightningInvoice']));
foreach (['500' => resp(500, 'boom'), 'WP_Error' => new WP_Error('x', 'y'), 'object' => resp(200, ['paymentLink' => 'lightning:lnbc1x']), 'not json' => resp(200, 'nope'), '404' => resp(404, $list)] as $name => $pm) {
    $r = $mk($pm, ['with_details' => true]);
    t("wd second call $name: invoice still returned, no error", ($r['invoice_id'] ?? '') === 'invW' && ($r['payment_url'] ?? '') === 'https://pay.test/i/invW' && !isset($r['error']) && ($r['details'] ?? null) === ['checkoutLink' => 'https://pay.test/i/invW']);
}
$r = $mk(resp(200, [['paymentLink' => 'lightning:lnbc1"><script>'], ['paymentLink' => '<b>x</b>', 'destination' => '<i>'], ['paymentLink' => 'https://pay.test/c/1']]), ['with_details' => true]);
t('wd link with markup dropped; later valid link used', ($r['details'] ?? null) === ['checkoutLink' => 'https://pay.test/i/invW', 'paymentLink' => 'https://pay.test/c/1']);
setup_api([]);
$GLOBALS['http'] = [['POST ', resp(500, 'x')]];
$r = (new BTCPayProvider($GLOBALS['A']))->create_invoice(42, 1500, 'EUR', ['with_details' => true]);
t('wd create failed: empty result, no second call', [] === $r && 1 === count($GLOBALS['http_log']));
$r = $mk(resp(200, $list), ['with_details' => true]);
setup_api([]);
$GLOBALS['http'] = [['POST ', resp(200, ['id' => 'invC', 'checkoutLink' => 'https://pay.test/i/invC'])]];
(new CoinsnapProvider($GLOBALS['A']))->create_invoice(42, 1500, 'EUR', ['with_details' => true]);
t('wd ignored on Coinsnap: one request', 1 === count($GLOBALS['http_log']));

// ---------- create_invoice: no trailing line break passes validation ----------
$okv = ['checkoutLink' => 'https://pay.test/i/n', 'paymentLink' => 'lightning:lnbc1abc', 'bip21' => 'bitcoin:bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq?amount=0.001', 'lightningInvoice' => 'lnbc1abc', 'onchainAddress' => 'bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq', 'expiresAt' => '1712345678'];
foreach ($okv as $k => $v) {
    $d = capture_reply('coinsnap', array_merge(['id' => 'n', 'checkoutLink' => 'https://pay.test/i/n'], [$k => $v]))['details'];
    t("rn $k valid value kept", array_key_exists($k, $d));
    foreach (["\n", "\r\n"] as $tail) {
        $d = capture_reply('coinsnap', array_merge(['id' => 'n', 'checkoutLink' => 'https://pay.test/i/n'], [$k => $v . $tail]))['details'] ?? [];
        t("rn $k + " . json_encode($tail) . ' dropped', !array_key_exists($k, $d));
    }
}
foreach (['lightningQR' => 'data:image/png;base64,AAA=', 'bip21QR' => 'https://pay.test/q.png', 'bitcoinQR' => 'https://pay.test/q.png'] as $k => $v) {
    foreach (["\n", "\r\n"] as $tail) {
        t("rn qrCodes.$k + " . json_encode($tail) . ' dropped', null === $qr([$k => $v . $tail]));
    }
}
// BTCPay: the payment-methods GET carries the same auth header as the POST.
$hdr = [];
setup_api([]);
$GLOBALS['http'] = [['POST ', function ($u, $a) use (&$hdr) { $hdr['POST'] = $a['headers']; return resp(200, ['id' => 'invH', 'checkoutLink' => 'https://pay.test/i/invH']); }], ['GET ', function ($u, $a) use (&$hdr) { $hdr['GET'] = $a['headers']; return resp(200, []); }]];
(new BTCPayProvider($GLOBALS['A']))->create_invoice(42, 1500, 'EUR', ['with_details' => true]);
t('wd GET carries the same headers as the POST', isset($hdr['GET'], $hdr['POST']) && $hdr['GET'] === $hdr['POST'] && strpos($hdr['GET']['Authorization'] ?? '', 'token ') === 0);

// ---------- Logger ----------
$lg = new Logger('plugZ-logs', 'plugZ.log', 'debug');
$lg->error('ctx test', ['api_key' => 'K1', 'nested' => ['webhookSecret' => 'S1', 'Authorization' => 'token T1'], 'BTCPay-Sig' => 'sha256=abc', 'note' => 'fine']);
$f = $lg->get_log_file_path();
$c = (string) file_get_contents($f);
t('logger redacts keys/secrets/auth', strpos($c, 'K1') === false && strpos($c, 'S1') === false && strpos($c, 'T1') === false && strpos($c, 'fine') !== false);
t('logger file name not guessable', basename($f) !== 'plugZ.log' && preg_match('/^plugZ-[0-9a-f]{20}\.log$/', basename($f)) === 1);
t('logger .htaccess present', is_file(dirname($f) . '/.htaccess'));
// old public log moved
$d = $GLOBALS['UPLOADS'] . '/plugY-logs'; @mkdir($d, 0777, true); file_put_contents("$d/plugY.log", "old\n");
$ly = new Logger('plugY-logs', 'plugY.log');
t('logger moves old public log', !file_exists("$d/plugY.log") && strpos((string) file_get_contents($ly->get_log_file_path()), 'old') === 0);

// ---------- Registrar ----------
// Webhook registration in core, against a fake API that answers like guide 6.15 describes.
$R = new PluginInstance(['option_key' => 'plugR_settings', 'webhook_key' => 'plugR_webhook', 'rest_namespace' => 'plugR/v1', 'menu_slug' => 'plugR', 'log_dir_name' => 'plugR-logs', 'log_file_name' => 'plugR.log']);
$RS = new PluginInstance(['option_key' => 'plugR_settings', 'webhook_key' => 'plugR_webhook', 'rest_namespace' => 'plugR/v1', 'menu_slug' => 'plugR', 'log_dir_name' => 'plugR-logs', 'log_file_name' => 'plugR.log', 'webhook_events' => ['Settled']]);
$GLOBALS['reg_secrets'] = []; // every secret seen in this section, to check none reaches the log
// Settings for store STORE_B and an API that answers the list with $list; POST/PUT/DELETE are captured
// (DELETE answers $delete, 200 by default). Every PUT body of the section is kept in put_bodies.
$GLOBALS['put_bodies'] = [];
function reg_setup(string $prov, $list, $write = null, ?array $record = null, $delete = null) {
    reset_state();
    $GLOBALS['opts']['plugR_settings'] = ['payment_provider' => $prov, 'coinsnap_api_key' => 'csk_KEY', 'coinsnap_store_id' => 'STORE_B', 'btcpay_host' => 'https://btc.test', 'btcpay_api_key' => 'btk_KEY', 'btcpay_store_id' => 'STORE_B', 'log_level' => 'debug'];
    if (null !== $record) { $GLOBALS['opts']['plugR_webhook'] = [$prov => $record]; $GLOBALS['reg_secrets'][] = $record['secret']; }
    $GLOBALS['sent'] = [];
    $write = $write ?? resp(200, ['id' => 'NEW1', 'url' => 'x']);
    $capture = function ($url, $args) use ($write) {
        $b = json_decode($args['body'] ?? 'null', true);
        $GLOBALS['sent'][] = ['method' => $args['method'], 'url' => $url, 'body' => $b, 'raw' => (string) ($args['body'] ?? '')];
        if (is_array($b) && isset($b['secret'])) { $GLOBALS['reg_secrets'][] = $b['secret']; }
        if ('PUT' === $args['method']) { $GLOBALS['put_bodies'][] = (string) ($args['body'] ?? ''); }
        return is_callable($write) ? $write($url, $args) : $write;
    };
    $delete = $delete ?? resp(200, []);
    $del = function ($url, $args) use ($delete) {
        $GLOBALS['sent'][] = ['method' => 'DELETE', 'url' => $url, 'body' => null, 'raw' => ''];
        return is_callable($delete) ? $delete($url, $args) : $delete;
    };
    $GLOBALS['http'] = array_merge(null === $list ? [] : [['GET ', $list]], [['POST ', $capture], ['PUT ', $capture], ['DELETE ', $del]]);
}
// The methods and webhook ids of the writes, in order: e.g. ['DELETE W1', 'POST'].
function writes(): array { return array_map(function ($e) { return $e['method'] . ('POST' === $e['method'] ? '' : ' ' . substr($e['url'], strrpos($e['url'], '/') + 1)); }, $GLOBALS['sent']); }
// Logged requests that start with METHOD, optionally containing $part.
function reqs(string $method, string $part = ''): int {
    return count(array_filter($GLOBALS['http_log'], function ($e) use ($method, $part) { return strpos($e, $method . ' ') === 0 && ('' === $part || strpos($e, $part) !== false); }));
}
// Keeps what was logged so far for the final secret check, then empties the log.
function reg_clear_logs() { $GLOBALS['reg_log'] = ($GLOBALS['reg_log'] ?? '') . log_text($GLOBALS['R']); clear_logs($GLOBALS['R']); }
function rec(string $prov) { return $GLOBALS['opts']['plugR_webhook'][$prov] ?? null; }
// Body of the first POST or PUT.
function sent_body() { foreach ($GLOBALS['sent'] as $e) { if ('DELETE' !== $e['method']) { return $e['body'] ?? []; } } return []; }
function is_secret($s): bool { return is_string($s) && 1 === preg_match('/^[0-9a-f]{64}$/', $s); }
$empty_list = ['coinsnap' => resp(400, ['message' => 'No webhooks found.']), 'btcpay' => resp(200, [])];
$ev_default = ['coinsnap' => ['New', 'Expired', 'Settled', 'Processing'], 'btcpay' => ['InvoiceCreated', 'InvoiceExpired', 'InvoiceSettled', 'InvoiceProcessing']];
$ev_settled = ['coinsnap' => ['Settled'], 'btcpay' => ['InvoiceSettled']];
function sent_events(string $prov) { $b = sent_body(); return $prov === 'btcpay' ? ($b['authorizedEvents']['specificEvents'] ?? null) : ($b['events'] ?? null); }

t('reg PluginInstance default webhook_events', ['New', 'Expired', 'Settled', 'Processing'] === (new PluginInstance([]))->get('webhook_events'));
reset_state();
t('reg url() is rest_url of the namespace', 'https://shop.example.test/wp-json/plugR/v1/webhook/coinsnap' === Registrar::url($R, 'coinsnap'));
$GLOBALS['opts']['plugR_settings'] = ['ngrok_url' => 'https://tun.ngrok.test/'];
t('reg url() with the ngrok_url override', 'https://tun.ngrok.test/wp-json/plugR/v1/webhook/btcpay' === Registrar::url($R, 'btcpay'));

// No settings: nothing is asked.
reset_state();
$r = Registrar::ensure($R);
t('reg no settings: not configured', false === $r['ok'] && false === $r['changed'] && 'not configured' === $r['reason'] && 0 === ($r["status"] ?? null));
t('reg no settings: no HTTP call', [] === $GLOBALS['http_log']);
t('reg no settings: last_error', 'not configured' === Registrar::last_error($R) && 'not configured' === ($GLOBALS['trans']['plugR_webhook_error'] ?? null));
$GLOBALS['opts']['plugR_settings'] = ['payment_provider' => 'btcpay', 'btcpay_api_key' => 'k', 'btcpay_store_id' => 's'];
t('reg btcpay without host: not configured, no HTTP call', 'not configured' === Registrar::ensure($R)['reason'] && [] === $GLOBALS['http_log']);

$sig_ok = function (string $secret, string $prov) use ($body) {
    return $prov === 'btcpay' ? ['BTCPay-Sig' => 'sha256=' . hash_hmac('sha256', $body, $secret)] : ['X-Coinsnap-Signature' => csig($secret, $body, time())];
};
foreach (['coinsnap', 'btcpay'] as $prov) {
    $url = Registrar::url($R, $prov);

    // A store without webhooks (Coinsnap 400 "No webhooks found.", BTCPay 200 []): one POST, record saved.
    reg_setup($prov, $empty_list[$prov]);
    $r = Registrar::ensure($R);
    $w = rec($prov);
    t("reg $prov empty store: ok, changed", true === $r['ok'] && true === $r['changed'] && '' === $r['reason'] && 0 === ($r["status"] ?? null));
    t("reg $prov empty store: one POST to the store's webhooks", 1 === reqs('POST') && 1 === reqs('POST', '/stores/STORE_B/webhooks') && 0 === reqs('PUT') && 0 === reqs('DELETE'));
    t("reg $prov empty store: record id from the reply", 'NEW1' === ($w['id'] ?? null));
    t("reg $prov empty store: record secret is 64 hex", is_secret($w['secret'] ?? null));
    t("reg $prov empty store: secret sent in the body", ($w['secret'] ?? '') === (sent_body()['secret'] ?? null));
    t("reg $prov empty store: record url === url()", $url === ($w['url'] ?? null) && $url === (sent_body()['url'] ?? null));
    t("reg $prov empty store: record store_id", 'STORE_B' === ($w['store_id'] ?? null));
    t("reg $prov empty store: default events", $ev_default[$prov] === sent_events($prov));
    t("reg $prov empty store: option not autoloaded", false === ($GLOBALS['autoload']['plugR_webhook'] ?? null));
    t("reg $prov empty store: is_connected", Registrar::is_connected($R));
    t("reg $prov empty store: last_error empty", '' === Registrar::last_error($R) && !isset($GLOBALS['trans']['plugR_webhook_error']));

    // The plugin's own event list.
    reg_setup($prov, $empty_list[$prov]);
    Registrar::ensure($RS);
    t("reg $prov webhook_events ['Settled'] sent", $ev_settled[$prov] === sent_events($prov));

    // Our webhook exists and the record matches: nothing is changed.
    $old = ['id' => 'W1', 'secret' => str_repeat('a1', 32), 'url' => $url, 'store_id' => 'STORE_B'];
    reg_setup($prov, resp(200, [['id' => 'W0', 'url' => 'https://other.test/hook'], ['id' => 'W1', 'url' => $url]]), null, $old);
    $r = Registrar::ensure($R);
    t("reg $prov record matches: ok, not changed", true === $r['ok'] && false === $r['changed'] && '' === $r['reason']);
    t("reg $prov record matches: no PUT, no POST, no DELETE", 0 === reqs('PUT') && 0 === reqs('POST') && 0 === reqs('DELETE') && 1 === reqs('GET'));
    t("reg $prov record matches: record unchanged", $old === rec($prov));

    // Same, forced: the webhook is deleted, then a new one is created (never a PUT with a secret).
    reg_setup($prov, resp(200, [['id' => 'W1', 'url' => $url]]), null, $old);
    $r = Registrar::ensure($R, true);
    t("reg $prov force: ok, changed", true === $r['ok'] && true === $r['changed']);
    t("reg $prov force: DELETE W1, then one POST, no PUT", ['DELETE W1', 'POST'] === writes() && 1 === reqs('DELETE', '/stores/STORE_B/webhooks/W1') && 1 === reqs('POST', '/stores/STORE_B/webhooks') && 0 === reqs('PUT'));
    t("reg $prov force: the POST's secret saved", 'NEW1' === (rec($prov)['id'] ?? null) && is_secret(rec($prov)['secret'] ?? null) && $old['secret'] !== rec($prov)['secret'] && rec($prov)['secret'] === (sent_body()['secret'] ?? null));

    // Our webhook exists, but no usable record for it (no record, another id, no secret, another store):
    // that webhook is deleted, then one is created.
    foreach (['no record' => null, 'record with another id' => ['id' => 'W0', 'secret' => str_repeat('b2', 32), 'url' => $url, 'store_id' => 'STORE_B'], 'record without secret' => ['id' => 'W1', 'secret' => '', 'url' => $url, 'store_id' => 'STORE_B'], 'record of another store' => ['id' => 'W1', 'secret' => str_repeat('b3', 32), 'url' => $url, 'store_id' => 'STORE_A']] as $label => $record) {
        reg_setup($prov, resp(200, [['id' => 'W1', 'url' => $url], ['id' => 'OTHER', 'url' => 'https://shop.example.test/wp-json/plugO/v1/webhook/' . $prov]]), null, $record);
        $r = Registrar::ensure($R);
        $w = rec($prov);
        t("reg $prov our URL, $label: ok, changed", true === $r['ok'] && true === $r['changed']);
        t("reg $prov our URL, $label: DELETE W1, then one POST, no PUT", ['DELETE W1', 'POST'] === writes() && 0 === reqs('PUT') && 0 === reqs('DELETE', 'OTHER'));
        t("reg $prov our URL, $label: record saved", 'NEW1' === ($w['id'] ?? null) && 'STORE_B' === ($w['store_id'] ?? null) && $url === ($w['url'] ?? null) && is_secret($w['secret'] ?? null) && $w['secret'] === (sent_body()['secret'] ?? null));
    }

    // A record written before store_id existed, whose webhook is in the list under our URL: kept as it is,
    // only the store (and url) are added; no API write, the working secret stays.
    reg_setup($prov, resp(200, [['id' => 'wh1', 'url' => $url]]), null, ['id' => 'wh1', 'secret' => 's']);
    $r = Registrar::ensure($R);
    t("reg $prov old record found: ok, not changed", true === $r['ok'] && false === $r['changed'] && '' === $r['reason']);
    t("reg $prov old record found: no PUT, no POST, no DELETE", 0 === reqs('PUT') && 0 === reqs('POST') && 0 === reqs('DELETE') && 1 === reqs('GET'));
    t("reg $prov old record found: secret kept, store_id and url added", ['id' => 'wh1', 'secret' => 's', 'store_id' => 'STORE_B', 'url' => $url] == rec($prov) && 's' === rec($prov)['secret']);
    reg_setup($prov, resp(200, [['id' => 'wh1', 'url' => $url]]), null, ['id' => 'wh1', 'secret' => 's', 'url' => 'https://old.example/hook']);
    Registrar::ensure($R);
    t("reg $prov old record found: a saved url is left as it is", 'https://old.example/hook' === rec($prov)['url'] && 'STORE_B' === rec($prov)['store_id'] && 0 === reqs('PUT') + reqs('POST'));
    reg_setup($prov, resp(200, [['id' => 'wh1', 'url' => $url]]), null, ['id' => 'wh1', 'secret' => 's']);
    $r = Registrar::ensure($R, true);
    t("reg $prov old record found, force: DELETE wh1, then POST with a new secret", true === $r['changed'] && ['DELETE wh1', 'POST'] === writes() && 0 === reqs('PUT') && is_secret(rec($prov)['secret'] ?? null) && 'NEW1' === rec($prov)['id'] && 'STORE_B' === rec($prov)['store_id']);
    reg_setup($prov, resp(200, [['id' => 'OTHER', 'url' => 'https://shop.example.test/wp-json/plugO/v1/webhook/' . $prov]]), null, ['id' => 'wh1', 'secret' => 's']);
    $r = Registrar::ensure($R);
    t("reg $prov old record, its webhook gone: one POST, new record", true === $r['changed'] && 1 === reqs('POST') && 0 === reqs('PUT') && 'NEW1' === rec($prov)['id'] && is_secret(rec($prov)['secret']) && 'STORE_B' === rec($prov)['store_id']);
    reg_setup($prov, resp(200, [['id' => 'W9', 'url' => $url]]), null, ['id' => 'wh1', 'secret' => 's']);
    $r = Registrar::ensure($R);
    t("reg $prov old record, our URL under another id: DELETE W9, then POST", true === $r['changed'] && ['DELETE W9', 'POST'] === writes() && 0 === reqs('PUT') && 'NEW1' === rec($prov)['id'] && is_secret(rec($prov)['secret']));

    // Our URL changed (permalinks, ngrok_url): the record's own webhook is moved to the new URL with a PUT
    // of the URL and the events only (no secret); the saved secret is kept and still verifies.
    $sec7 = str_repeat('a7', 32);
    foreach (['another host' => 'https://old-host.test/wp-json/plugR/v1/webhook/' . $prov, 'plain permalinks' => 'https://shop.example.test/?rest_route=/plugR/v1/webhook/' . $prov] as $how => $old_url) {
        reg_setup($prov, resp(200, [['id' => 'wh1', 'url' => $old_url], ['id' => 'OTHER', 'url' => 'https://shop.example.test/wp-json/plugO/v1/webhook/' . $prov]]), resp(200, ['id' => 'wh1', 'url' => $url]), ['id' => 'wh1', 'secret' => $sec7, 'url' => $old_url, 'store_id' => 'STORE_B']);
        $r = Registrar::ensure($R);
        t("reg $prov URL moved ($how): one PUT to wh1 with our URL, no POST", true === $r['ok'] && true === $r['changed'] && 1 === reqs('PUT') && 1 === reqs('PUT', '/webhooks/wh1') && 0 === reqs('POST') && 0 === reqs('DELETE') && $url === (sent_body()['url'] ?? null));
        t("reg $prov URL moved ($how): PUT body has url and events, no secret", !array_key_exists('secret', sent_body()) && $ev_default[$prov] === sent_events($prov));
        t("reg $prov URL moved ($how): record url updated, secret kept", $url === (rec($prov)['url'] ?? null) && 'wh1' === rec($prov)['id'] && $sec7 === rec($prov)['secret'] && 'STORE_B' === rec($prov)['store_id']);
        t("reg $prov URL moved ($how): a webhook signed with the unchanged secret passes", WebhookHelper::check_request($R, $prov, new FakeRequest($body, $sig_ok($sec7, $prov))));
    }
    // A record from before store_id, moved: the store is added, the secret kept.
    reg_setup($prov, resp(200, [['id' => 'wh1', 'url' => 'https://old-host.test/wp-json/plugR/v1/webhook/' . $prov]]), resp(200, ['id' => 'wh1']), ['id' => 'wh1', 'secret' => $sec7]);
    Registrar::ensure($R);
    t("reg $prov URL moved, record without store_id: PUT, store added, secret kept", ['PUT wh1'] === writes() && ['id' => 'wh1', 'secret' => $sec7, 'store_id' => 'STORE_B', 'url' => $url] == rec($prov));
    // The move is refused: the record stays as it was (its webhook still exists under the old URL).
    $moved_rec = ['id' => 'wh1', 'secret' => $sec7, 'url' => 'https://old-host.test/wp-json/plugR/v1/webhook/' . $prov, 'store_id' => 'STORE_B'];
    reg_setup($prov, resp(200, [['id' => 'wh1', 'url' => $moved_rec['url']]]), resp(429, ['message' => 'Too many webhook URL changes today.']), $moved_rec);
    $r = Registrar::ensure($R);
    t("reg $prov URL move refused: reason, status, record unchanged", false === $r['ok'] && 'Too many webhook URL changes today.' === $r['reason'] && 429 === $r['status'] && $moved_rec === rec($prov) && ['PUT wh1'] === writes());
    // Ruling 1: moved, and another webhook sits under our current URL: that one is deleted, then the record's is moved.
    reg_setup($prov, resp(200, [['id' => 'wh1', 'url' => $moved_rec['url']], ['id' => 'wh2', 'url' => $url], ['id' => 'OTHER', 'url' => 'https://shop.example.test/wp-json/plugO/v1/webhook/' . $prov]]), resp(200, ['id' => 'wh1', 'url' => $url]), $moved_rec);
    $r = Registrar::ensure($R);
    t("reg $prov URL moved + a webhook under our URL: DELETE wh2, then PUT wh1, no POST", true === $r['ok'] && true === $r['changed'] && ['DELETE wh2', 'PUT wh1'] === writes() && !array_key_exists('secret', sent_body()));
    t("reg $prov URL moved + a webhook under our URL: record wh1, secret kept", 'wh1' === rec($prov)['id'] && $sec7 === rec($prov)['secret'] && $url === rec($prov)['url']);
    foreach (['500' => resp(500, ['message' => 'boom']), '403' => resp(403, ['message' => 'Forbidden']), 'WP_Error' => function () { return new WP_Error('http', 'timeout'); }] as $label => $answer) {
        reg_setup($prov, resp(200, [['id' => 'wh1', 'url' => $moved_rec['url']], ['id' => 'wh2', 'url' => $url]]), resp(200, ['id' => 'wh1']), $moved_rec, $answer);
        $r = Registrar::ensure($R);
        t("reg $prov URL moved + DELETE of wh2 answers $label: stop, nothing moved, record unchanged", false === $r['ok'] && ['DELETE wh2'] === writes() && $moved_rec === rec($prov) && '' !== $r['reason'] && ('WP_Error' === $label ? 0 : (int) $label) === $r['status']);
    }
    reg_setup($prov, resp(200, [['id' => 'wh1', 'url' => $moved_rec['url']], ['id' => 'wh2', 'url' => $url]]), resp(400, ['message' => "Webhook doesn't exist"]), $moved_rec);
    $r = Registrar::ensure($R);
    t("reg $prov URL moved + DELETE ok, PUT refused: record unchanged, reason", false === $r['ok'] && ['DELETE wh2', 'PUT wh1'] === writes() && $moved_rec === rec($prov) && "Webhook doesn't exist" === $r['reason'] && 400 === $r['status']);
    // Ruling 3: an unusable record (another store, or no secret) whose webhook is under an old URL of our route: DELETE it, then POST.
    foreach (['record of another store' => ['id' => 'wh1', 'secret' => $sec7, 'store_id' => 'STORE_A'], 'record without secret' => ['id' => 'wh1', 'secret' => '', 'store_id' => 'STORE_B']] as $label => $record) {
        reg_setup($prov, resp(200, [['id' => 'wh1', 'url' => 'https://old-host.test/wp-json/plugR/v1/webhook/' . $prov], ['id' => 'OTHER', 'url' => 'https://shop.example.test/wp-json/plugO/v1/webhook/' . $prov]]), null, $record);
        $r = Registrar::ensure($R);
        t("reg $prov URL moved, $label: DELETE wh1, then one POST", true === $r['ok'] && ['DELETE wh1', 'POST'] === writes() && 'NEW1' === rec($prov)['id'] && 'STORE_B' === rec($prov)['store_id']);
    }
    // The saved id under a URL that is not our route (another plugin's): never deleted or moved.
    reg_setup($prov, resp(200, [['id' => 'wh1', 'url' => 'https://shop.example.test/wp-json/plugO/v1/webhook/' . $prov]]), null, ['id' => 'wh1', 'secret' => $sec7, 'store_id' => 'STORE_B']);
    Registrar::ensure($R);
    t("reg $prov record id under another plugin's route: POST only, wh1 untouched", ['POST'] === writes());
    reg_setup($prov, resp(200, [['id' => 'wh1', 'url' => 'https://shop.example.test/wp-json/plugO/v1/webhook/' . $prov]]), null, ['id' => 'wh1', 'secret' => $sec7, 'store_id' => 'STORE_B']);
    Registrar::ensure($R, true);
    t("reg $prov record id under another plugin's route, force: POST only, wh1 untouched", ['POST'] === writes());

    // Ruling 2: the record's webhook under our URL plus a duplicate under the same URL: no call; force removes both.
    $dup = ['id' => 'W1', 'secret' => str_repeat('a2', 32), 'url' => $url, 'store_id' => 'STORE_B'];
    $dup_list = resp(200, [['id' => 'W2', 'url' => $url], ['id' => 'W1', 'url' => $url], ['id' => 'OTHER', 'url' => 'https://shop.example.test/wp-json/plugO/v1/webhook/' . $prov]]);
    reg_setup($prov, $dup_list, null, $dup);
    $r = Registrar::ensure($R);
    t("reg $prov record's webhook + duplicate under our URL: no write, record kept", true === $r['ok'] && false === $r['changed'] && [] === writes() && $dup === rec($prov));
    reg_setup($prov, $dup_list, null, $dup);
    $r = Registrar::ensure($R, true);
    t("reg $prov force with two of ours: DELETE W2, DELETE W1 (record's last), then one POST", true === $r['ok'] && ['DELETE W2', 'DELETE W1', 'POST'] === writes() && 0 === reqs('DELETE', 'OTHER') && 0 === reqs('PUT'));
    t("reg $prov force with two of ours: record holds the POST's secret", 'NEW1' === rec($prov)['id'] && rec($prov)['secret'] === sent_body()['secret'] && is_secret(rec($prov)['secret']));
    // Ruling 4: no usable record and two webhooks under our URL: both deleted, then one POST.
    reg_setup($prov, resp(200, [['id' => 'W1', 'url' => $url], ['id' => 'W2', 'url' => $url]]), null, null);
    $r = Registrar::ensure($R);
    t("reg $prov no record, two under our URL: DELETE W1, DELETE W2, then one POST", true === $r['ok'] && ['DELETE W1', 'DELETE W2', 'POST'] === writes() && 'NEW1' === rec($prov)['id']);

    // Force: a DELETE answered 404 counts as done; any other answer stops before the POST.
    reg_setup($prov, resp(200, [['id' => 'W1', 'url' => $url]]), null, $dup, resp(404, ''));
    $r = Registrar::ensure($R, true);
    t("reg $prov force, DELETE 404: POST still made", true === $r['ok'] && ['DELETE W1', 'POST'] === writes() && 'NEW1' === rec($prov)['id']);
    foreach (['500' => resp(500, ['message' => 'boom']), '403' => resp(403, ['message' => 'Forbidden']), 'WP_Error' => function () { return new WP_Error('http', 'timeout'); }] as $label => $answer) {
        reg_setup($prov, resp(200, [['id' => 'W1', 'url' => $url]]), null, $dup, $answer);
        $r = Registrar::ensure($R, true);
        t("reg $prov force, DELETE $label: no POST, record unchanged, reason reported", false === $r['ok'] && false === $r['changed'] && ['DELETE W1'] === writes() && $dup === rec($prov) && ['500' => 'boom', '403' => 'Forbidden', 'WP_Error' => 'API unavailable'][$label] === $r['reason'] && ('WP_Error' === $label ? 0 : (int) $label) === $r['status'] && $r['reason'] === Registrar::last_error($R));
    }
    // Two DELETEs, the second fails: stop, no POST, the record is left as it is.
    reg_setup($prov, $dup_list, null, $dup, function ($u) { return false !== strpos($u, '/W1') ? resp(500, ['message' => 'boom']) : resp(200, []); });
    $r = Registrar::ensure($R, true);
    t("reg $prov force, second DELETE fails: no POST, record unchanged", false === $r['ok'] && ['DELETE W2', 'DELETE W1'] === writes() && $dup === rec($prov));
    // DELETE ok, then the POST is refused: the record of this provider is removed, its webhook is gone.
    reg_setup($prov, resp(200, [['id' => 'W1', 'url' => $url]]), resp(403, ['message' => 'This store has reached its webhook limit.']), $dup);
    $GLOBALS['opts']['plugR_webhook'][$prov === 'btcpay' ? 'coinsnap' : 'btcpay'] = ['id' => 'X', 'secret' => 'other provider'];
    $r = Registrar::ensure($R, true);
    t("reg $prov force, DELETE ok, POST refused: reason and status", false === $r['ok'] && 'This store has reached its webhook limit.' === $r['reason'] && 403 === $r['status'] && ['DELETE W1', 'POST'] === writes());
    t("reg $prov force, DELETE ok, POST refused: record removed, not connected", null === rec($prov) && false === Registrar::is_connected($R) && isset($GLOBALS['opts']['plugR_webhook'][$prov === 'btcpay' ? 'coinsnap' : 'btcpay']));
    reg_setup($prov, resp(200, [['id' => 'W1', 'url' => $url]]), function () { return new WP_Error('http', 'timeout'); }, ['id' => 'W0', 'secret' => $sec7, 'store_id' => 'STORE_B']);
    $r = Registrar::ensure($R);
    t("reg $prov own webhook without usable record, DELETE ok, POST network error: record removed", false === $r['ok'] && 'API unavailable' === $r['reason'] && ['DELETE W1', 'POST'] === writes() && null === rec($prov));
    // After a forced reconnect, the old secret is refused and the new one passes.
    reg_setup($prov, resp(200, [['id' => 'W1', 'url' => $url]]), null, $dup);
    Registrar::ensure($R, true);
    t("reg $prov after force: a webhook signed with the old secret is refused", false === WebhookHelper::check_request($R, $prov, new FakeRequest($body, $sig_ok($dup['secret'], $prov))));
    t("reg $prov after force: a webhook signed with the new secret passes", true === WebhookHelper::check_request($R, $prov, new FakeRequest($body, $sig_ok(rec($prov)['secret'], $prov))));

    // Only another plugin's webhook (other namespace, or a URL that merely contains ours): POST, never touch theirs.
    $others = [['id' => 'OTHER', 'url' => 'https://shop.example.test/wp-json/plugO/v1/webhook/' . $prov], ['id' => 'OTHER2', 'url' => 'https://evil.test/?u=' . $url]];
    reg_setup($prov, resp(200, $others), null, ['id' => 'OTHER', 'secret' => str_repeat('c3', 32), 'url' => $url, 'store_id' => 'STORE_B']);
    $r = Registrar::ensure($R);
    t("reg $prov other plugin's webhook: ok, one POST", true === $r['ok'] && 1 === reqs('POST'));
    t("reg $prov other plugin's webhook: no PUT/DELETE to it", 0 === reqs('PUT') && 0 === reqs('DELETE') && 0 === reqs('PUT', 'OTHER') && 0 === reqs('DELETE', 'OTHER'));
    t("reg $prov other plugin's webhook: record is ours", 'NEW1' === (rec($prov)['id'] ?? null));

    // The list can't be read: nothing is created or changed.
    $old = ['id' => 'W1', 'secret' => str_repeat('d4', 32), 'url' => $url, 'store_id' => 'STORE_B'];
    $bad = ['401' => resp(401, ['message' => 'Unauthorized']), '403' => resp(403, ['message' => 'Forbidden']), '429' => resp(429, ['message' => 'Too many requests']), '500' => resp(500, ['message' => 'boom']), 'WP_Error' => null, '400 other text' => resp(400, ['message' => 'Store not found']), '200 object {}' => resp(200, '{}'), '200 not json' => resp(200, 'not json')];
    if ($prov === 'btcpay') { $bad['400 No webhooks found. (not a BTCPay reply)'] = resp(400, ['message' => 'No webhooks found.']); }
    foreach ($bad as $label => $answer) {
        reg_setup($prov, $answer, null, $old);
        $r = Registrar::ensure($R, true);
        t("reg $prov list $label: ok false, API unavailable", false === $r['ok'] && false === $r['changed'] && 'API unavailable' === $r['reason']);
        t("reg $prov list $label: no POST, no PUT, no DELETE", 1 === reqs('GET') && 0 === reqs('POST') && 0 === reqs('PUT') && 0 === reqs('DELETE'));
        t("reg $prov list $label: old record unchanged", $old === rec($prov));
        t("reg $prov list $label: status", (null === $answer ? 0 : $answer['code']) === ($r["status"] ?? null));
    }
    t("reg $prov list 401: status 401", 401 === $bad['401']['code']);
    // The list's message is logged, unless it repeats the API key or the saved secret.
    foreach (['the API key' => $prov === 'btcpay' ? 'btk_KEY' : 'csk_KEY', 'the saved secret' => $old['secret']] as $what => $leak) {
        reg_setup($prov, resp(401, ['message' => 'Unauthorized: ' . $leak]), null, $old);
        reg_clear_logs();
        $r = Registrar::ensure($R);
        t("reg $prov list 401 echoing $what: API unavailable, status 401, not logged", 'API unavailable' === $r['reason'] && 401 === ($r["status"] ?? null) && false === strpos(log_text($R), $leak) && false !== strpos(log_text($R), 'webhook list failed status=401'));
    }
    t("reg $prov list failure: last_error", 'API unavailable' === Registrar::last_error($R));

    // The provider refuses the webhook: its message reaches the admin, the record stays.
    reg_setup($prov, $empty_list[$prov], resp(400, ['message' => 'Webhook limit reached']), $old);
    $r = Registrar::ensure($R);
    t("reg $prov POST refused: ok false, the provider's message", false === $r['ok'] && false === $r['changed'] && 'Webhook limit reached' === $r['reason']);
    t("reg $prov POST refused: last_error returns it", 'Webhook limit reached' === Registrar::last_error($R));
    t("reg $prov POST refused: record unchanged", $old === rec($prov) && 1 === reqs('POST'));
    t("reg $prov POST refused: status 400", 400 === ($r["status"] ?? null));
    $GLOBALS['http'] = [['GET ', $empty_list[$prov]], ['POST ', resp(200, ['id' => 'NEW2'])]];
    unset($GLOBALS['trans']['plugR_webhook_backoff']); // the 5-minute back-off has run out
    t("reg $prov success after a refusal clears last_error", true === Registrar::ensure($R)['ok'] && '' === Registrar::last_error($R));
    reg_setup($prov, $empty_list[$prov], resp(403, ['message' => '<b>Store</b> limit ' . str_repeat('x', 400)]));
    $r = Registrar::ensure($R);
    t("reg $prov refusal message: plain text, at most 200 characters", 200 === strlen($r['reason']) && 0 === strpos($r['reason'], 'Store limit x') && 403 === ($r["status"] ?? null));
    reg_setup($prov, $empty_list[$prov], resp(422, [['path' => 'url', 'message' => 'Webhook URL must be a valid HTTPS URL.']]));
    t("reg $prov BTCPay-style validation error message", 'Webhook URL must be a valid HTTPS URL.' === Registrar::ensure($R)['reason']);
    reg_setup($prov, $empty_list[$prov], resp(400, ''));
    t("reg $prov refusal without a message: refused", 'refused' === Registrar::ensure($R)['reason'] && null === rec($prov));
    reg_setup($prov, $empty_list[$prov], function () { return new WP_Error('http', 'timeout'); });
    t("reg $prov POST network error: API unavailable", 'API unavailable' === Registrar::ensure($R)['reason'] && null === rec($prov));
    reg_setup($prov, $empty_list[$prov], function ($u, $a) { return resp(400, ['message' => 'bad body ' . $a['body']]); });
    $r = Registrar::ensure($R);
    t("reg $prov a refusal that echoes the secret is not shown", false === $r['ok'] && false === strpos($r['reason'], (string) (sent_body()['secret'] ?? 'x')) && false === strpos(Registrar::last_error($R), (string) (sent_body()['secret'] ?? 'x')));
    // Nothing from a reply that repeats the secret just sent, the saved secret or the API key: decided on the raw body.
    $secret_of = function ($a) { return (string) (json_decode($a['body'], true)['secret'] ?? ''); };
    $echoes = [
        'the secret, cut at 200 inside it' => function ($u, $a) use ($secret_of) { return resp(400, ['message' => str_repeat('u', 190) . $secret_of($a)]); },
        'the secret outside the message' => function ($u, $a) use ($secret_of) { return resp(400, ['message' => 'Invalid webhook', 'echo' => $secret_of($a)]); },
        'the saved secret' => resp(400, ['message' => 'Conflicts with ' . $old['secret']]),
        'the API key' => resp(401, ['message' => 'Invalid API key ' . ($prov === 'btcpay' ? 'btk_KEY' : 'csk_KEY')]),
        'the secret in a plain-text 500' => function ($u, $a) use ($secret_of) { return resp(500, 'Internal error while saving ' . $secret_of($a)); },
    ];
    foreach ($echoes as $what => $reply) {
        reg_setup($prov, $empty_list[$prov], $reply, $old);
        reg_clear_logs();
        $r = Registrar::ensure($R);
        $sent_secret = (string) (sent_body()['secret'] ?? 'x');
        $l = log_text($R);
        t("reg $prov reply echoing $what: refused", false === $r['ok'] && 'refused' === $r['reason'] && 'refused' === Registrar::last_error($R) && $old === rec($prov));
        t("reg $prov reply echoing $what: nothing of the body logged", false === strpos($l, substr($sent_secret, 0, 8)) && false === strpos($l, 'uuuuuuuu') && false === strpos($l, 'KEY') && false === strpos($l, substr($old['secret'], 0, 8)) && false !== strpos($l, 'message=refused'));
    }
    // The real shape: the provider echoes the request body, and a long URL puts the 200-character cut inside the secret.
    if ($prov === 'coinsnap') {
        $echo_body = function ($u, $a) { return resp(400, ['message' => 'Invalid webhook: ' . $a['body']]); };
        reg_setup($prov, $empty_list[$prov], $echo_body);
        Registrar::ensure($R);
        $pos = strlen('Invalid webhook: ') + (int) strpos($GLOBALS['sent'][0]['raw'] ?? '', (string) sent_body()['secret']);
        reg_setup($prov, $empty_list[$prov], $echo_body);
        $GLOBALS['opts']['plugR_settings']['ngrok_url'] = 'https://t' . str_repeat('x', max(0, 190 - $pos)) . '.ngrok.test';
        reg_clear_logs();
        $r = Registrar::ensure($R);
        $sent_secret = (string) sent_body()['secret'];
        $at = strlen('Invalid webhook: ') + (int) strpos($GLOBALS['sent'][0]['raw'], $sent_secret);
        t("reg $prov long URL: the cut lands inside the secret (precondition)", $at < 200 && $at + 64 > 200);
        t("reg $prov long URL echo: refused, no prefix of the secret anywhere", 'refused' === $r['reason'] && false === strpos(Registrar::last_error($R), substr($sent_secret, 0, 6)) && false === strpos(log_text($R), substr($sent_secret, 0, 6)));
    }

    $old_moved = ['url' => 'https://old-host.test/wp-json/plugR/v1/webhook/' . $prov] + $old;
    reg_setup($prov, resp(200, [['id' => 'W1', 'url' => $old_moved['url']]]), resp(400, ['message' => "Webhook doesn't exist"]), $old_moved);
    $r = Registrar::ensure($R);
    t("reg $prov PUT refused: message, record unchanged", "Webhook doesn't exist" === $r['reason'] && $old_moved === rec($prov) && 1 === reqs('PUT'));

    // Which secret is kept: the reply's when it carries one, else the one sent.
    $theirs = str_repeat('abc0', 16);
    $GLOBALS['reg_secrets'][] = $theirs;
    reg_setup($prov, $empty_list[$prov], resp(200, ['id' => 'NEW3', 'url' => $url, 'secret' => $theirs]));
    Registrar::ensure($R);
    t("reg $prov POST reply with a secret: record keeps the reply's", $theirs === (rec($prov)['secret'] ?? null) && $theirs !== (sent_body()['secret'] ?? null));
    reg_setup($prov, $empty_list[$prov], resp(200, ['id' => 'NEW3', 'url' => $url]));
    Registrar::ensure($R);
    t("reg $prov POST reply without a secret: record keeps the one sent", is_secret(rec($prov)['secret'] ?? null) && rec($prov)['secret'] === (sent_body()['secret'] ?? null));
    reg_setup($prov, $empty_list[$prov], resp(200, ['url' => $url]));
    $r = Registrar::ensure($R);
    t("reg $prov POST reply without an id: not ok, nothing saved", false === $r['ok'] && null === rec($prov));

    // A secret saved for store A while the settings now name store B (review focus 1).
    $secA = str_repeat('e5', 32);
    reg_setup($prov, $empty_list[$prov], null, ['id' => 'WA', 'secret' => $secA, 'url' => $url, 'store_id' => 'STORE_A']);
    reg_clear_logs();
    t("reg $prov secret of store A, settings store B: not connected", false === Registrar::is_connected($R));
    t("reg $prov secret of store A: check_request refuses a correctly signed body", false === WebhookHelper::check_request($R, $prov, new FakeRequest($body, $sig_ok($secA, $prov))));
    t("reg $prov secret of store A: logged as secret for another store", strpos(log_text($R), 'SECURITY webhook reason=secret for another store') !== false);
    reg_clear_logs(); $GLOBALS['trans'] = [];
    $prov === 'btcpay' ? WebhookHelper::verify_btcpay_signature($R) : WebhookHelper::verify_coinsnap_signature($R);
    t("reg $prov secret of store A: verify_{$prov}_signature logs secret for another store", strpos(log_text($R), 'reason=secret for another store') !== false);
    $GLOBALS['http_log'] = [];
    $r = Registrar::ensure($R);
    $w = rec($prov);
    t("reg $prov then ensure(): registered for store B", true === $r['ok'] && 1 === reqs('POST', '/stores/STORE_B/webhooks') + reqs('PUT', '/stores/STORE_B/webhooks'));
    t("reg $prov then ensure(): no request to store A", 0 === count(array_filter($GLOBALS['http_log'], function ($e) { return strpos($e, 'STORE_A') !== false; })));
    t("reg $prov then ensure(): record store_id B, new secret", 'STORE_B' === ($w['store_id'] ?? null) && $secA !== ($w['secret'] ?? $secA));
    t("reg $prov then ensure(): connected, the new secret is accepted", Registrar::is_connected($R) && WebhookHelper::check_request($R, $prov, new FakeRequest($body, $sig_ok($w['secret'], $prov))));

    // A record written by a plugin before store_id existed keeps working.
    $secOld = str_repeat('f6', 32);
    reg_setup($prov, null, null, ['id' => 'WO', 'secret' => $secOld]);
    t("reg $prov record without store_id: connected", true === Registrar::is_connected($R));
    t("reg $prov record without store_id: check_request accepts a correctly signed body", true === WebhookHelper::check_request($R, $prov, new FakeRequest($body, $sig_ok($secOld, $prov))));
    t("reg $prov record without store_id: a wrong signature is still refused", false === WebhookHelper::check_request($R, $prov, new FakeRequest($body, $sig_ok('nope', $prov))));
    reg_setup($prov, null);
    t("reg $prov no record: not connected", false === Registrar::is_connected($R));
}
// No PUT anywhere in the section carried a secret.
t('reg no PUT body contains a secret (' . count($GLOBALS['put_bodies']) . ' PUT bodies checked)', count($GLOBALS['put_bodies']) >= 10 && [] === array_filter($GLOBALS['put_bodies'], function ($b) { $d = json_decode($b, true); return !is_array($d) || array_key_exists('secret', $d) || false !== stripos($b, 'secret'); }));
// The other provider's record does not count for the chosen one.
reg_setup('btcpay', null);
$GLOBALS['opts']['plugR_webhook'] = ['coinsnap' => ['id' => 'W1', 'secret' => str_repeat('a1', 32), 'store_id' => 'STORE_B']];
t('reg is_connected looks at the chosen provider only', false === Registrar::is_connected($R));

// The secret never reaches the log (which is written at debug level here).
reg_setup('coinsnap', resp(500, 'down'));
Registrar::ensure($R);
$rl = ($GLOBALS['reg_log'] ?? '') . log_text($R);
t('reg log is written', strpos($rl, 'webhook') !== false);
$leaks = array_filter(array_unique($GLOBALS['reg_secrets']), function ($s) use ($rl) { return is_string($s) && strlen($s) >= 8 && strpos($rl, $s) !== false; });
t('reg no secret in the log (' . count(array_unique($GLOBALS['reg_secrets'])) . ' secrets checked)', [] === $leaks && count($GLOBALS['reg_secrets']) > 20);

// ---------- Registrar: back-off after a refused write ----------
// A refused or failed POST, PUT or DELETE, or an unreadable list, sets <menu_slug>_webhook_backoff for 5 minutes;
// while it is set a non-forced ensure() asks nothing and returns the saved reason and status (guide 6.15:
// creates and URL changes are limited per day, "Do not re-register on every page view").
function backoff() { return $GLOBALS['trans']['plugR_webhook_backoff'] ?? null; }
foreach (['coinsnap', 'btcpay'] as $prov) {
    $url = Registrar::url($R, $prov);
    $limit = 'This store has reached its webhook limit.';
    reg_setup($prov, $empty_list[$prov], resp(403, ['message' => $limit]));
    $r1 = Registrar::ensure($R);
    t("bo $prov refused POST: the first call asked the provider", 1 === starts('GET ') && 1 === starts('POST '));
    t("bo $prov refused POST: back-off set for 5 minutes with reason and status", ['reason' => $limit, 'status' => 403] === backoff() && 300 === ($GLOBALS['trans_exp']['plugR_webhook_backoff'] ?? null));
    $GLOBALS['http_log'] = [];
    $r2 = Registrar::ensure($R);
    t("bo $prov second call, not forced: no request", 0 === starts('GET ') && 0 === starts('POST ') && 0 === starts('PUT ') && 0 === starts('DELETE ') && [] === $GLOBALS['http_log']);
    t("bo $prov second call, not forced: same reason and status", ['ok' => false, 'changed' => false, 'reason' => $limit, 'status' => 403] === $r2 && $r1 === $r2);
    // Forced: the back-off is ignored and cleared; requests are made.
    $GLOBALS['http'] = [['GET ', $empty_list[$prov]], ['POST ', resp(200, ['id' => 'NEW5'])]];
    $GLOBALS['http_log'] = [];
    $r = Registrar::ensure($R, true);
    t("bo $prov forced call: requests made, ok", 1 === starts('GET ') && 1 === starts('POST ') && true === $r['ok'] && 'NEW5' === rec($prov)['id']);
    t("bo $prov success clears the back-off", null === backoff());
    // A forced call that fails sets it again with its own reason.
    reg_setup($prov, $empty_list[$prov], resp(400, ['message' => 'Webhook URL must be a valid HTTPS URL.']));
    $GLOBALS['trans']['plugR_webhook_backoff'] = ['reason' => 'older', 'status' => 429];
    $r = Registrar::ensure($R, true);
    t("bo $prov forced call ignores the back-off, a new refusal replaces it", 1 === starts('POST ') && ['reason' => 'Webhook URL must be a valid HTTPS URL.', 'status' => 400] === backoff() && 400 === $r['status']);
    // A non-forced success (no back-off set) clears a stale one? Only when none is set can it run: check the clean state.
    reg_setup($prov, $empty_list[$prov]);
    t("bo $prov success leaves no back-off", true === Registrar::ensure($R)['ok'] && null === backoff());
    // Every kind of failure sets it.
    $kinds = [
        'unreadable list (500)' => [resp(500, ['message' => 'boom']), null, null, null, false, 500],
        'list network error' => [function () { return new WP_Error('http', 'timeout'); }, null, null, null, false, 0],
        'POST network error' => [$empty_list[$prov], function () { return new WP_Error('http', 'timeout'); }, null, null, false, 0],
        'refused DELETE (force)' => [resp(200, [['id' => 'W1', 'url' => $url]]), null, ['id' => 'W1', 'secret' => str_repeat('a3', 32), 'store_id' => 'STORE_B'], resp(403, ['message' => 'Forbidden']), true, 403],
        'refused PUT (URL move)' => [resp(200, [['id' => 'W1', 'url' => 'https://old-host.test/wp-json/plugR/v1/webhook/' . $prov]]), resp(429, ['message' => 'Too many webhook URL changes today.']), ['id' => 'W1', 'secret' => str_repeat('a3', 32), 'store_id' => 'STORE_B'], null, false, 429],
    ];
    foreach ($kinds as $label => [$list, $write, $record, $delete, $force, $status]) {
        reg_setup($prov, $list, $write, $record, $delete);
        $r = Registrar::ensure($R, $force);
        t("bo $prov $label: back-off set", false === $r['ok'] && is_array(backoff()) && $r['reason'] === backoff()['reason'] && $status === backoff()['status']);
        $GLOBALS['http_log'] = [];
        t("bo $prov $label: next non-forced call asks nothing", $r === Registrar::ensure($R) && [] === $GLOBALS['http_log']);
    }
}
reset_state();
Registrar::ensure($R);
t('bo not configured: no back-off', null === backoff());
// Saving settings with changed credentials clears it, so a corrected key is tried at once; other saves keep it.
$bo_stored = ['payment_provider' => 'coinsnap', 'coinsnap_api_key' => 'csk_KEY', 'coinsnap_store_id' => 'STORE_B', 'coinsnap_api_base' => 'https://app.coinsnap.io', 'btcpay_host' => 'https://btc.test', 'btcpay_api_key' => 'btk_OLDKEY', 'btcpay_store_id' => 'STORE_B', 'log_level' => 'debug'];
$bo_saves = [
    'provider' => ['payment_provider' => 'btcpay'],
    'Coinsnap store ID' => ['coinsnap_store_id' => 'STORE_C'],
    'Coinsnap API key' => ['coinsnap_api_key' => 'csk_NEW'],
    'Coinsnap API host' => ['coinsnap_api_base' => 'https://api2.coinsnap.test'],
    'BTCPay store ID' => ['btcpay_store_id' => 'STORE_C'],
    'BTCPay host' => ['btcpay_host' => 'https://new.test'],
    'BTCPay API key' => ['btcpay_api_key' => 'btk_NEWKEY'],
];
foreach ($bo_saves as $label => $input) {
    reset_state(); ss_forget();
    $GLOBALS['opts']['plugR_settings'] = $bo_stored;
    key_answer(resp(200, ['permissions' => perms('STORE_B')]));
    $GLOBALS['trans']['plugR_webhook_backoff'] = ['reason' => 'Forbidden', 'status' => 403];
    SettingsPage::sanitize_for($R, $input);
    t("bo settings: changed $label clears the back-off", null === backoff());
}
foreach (['log level only' => ['log_level' => 'error'], 'same credentials, empty key fields' => ['coinsnap_store_id' => 'STORE_B', 'coinsnap_api_key' => '', 'btcpay_api_key' => ''], 'a BTCPay key BTCPay refuses' => ['btcpay_api_key' => 'btk_BAD']] as $label => $input) {
    reset_state(); ss_forget();
    $GLOBALS['opts']['plugR_settings'] = $bo_stored;
    key_answer(resp(401, ['message' => 'Unauthorized']));
    $GLOBALS['trans']['plugR_webhook_backoff'] = ['reason' => 'Forbidden', 'status' => 403];
    SettingsPage::sanitize_for($R, $input);
    t("bo settings: $label keeps the back-off", ['reason' => 'Forbidden', 'status' => 403] === backoff());
}
$GLOBALS['settings_errors'] = [];

// ---------- Registrar: daily clean-up of amount records ----------
// ensure() calls InvoiceCheck::purge() on every outcome, at most once a day; purge() never changes ensure()'s result.
reg_setup('coinsnap', $empty_list['coinsnap']);
old_record($R, 'r1', 100); old_record($R, 'r2', 10);
$r = Registrar::ensure($R);
t('reg purge: ensure ok', true === $r['ok']);
t('reg purge: old record removed, new kept', false === get_option(rkey($R, 'r1')) && is_array(get_option(rkey($R, 'r2'))));
t('reg purge: transient set for a day', isset($GLOBALS['trans']['plugR_inv_purged']));
old_record($R, 'r3', 100);
Registrar::ensure($R);
t('reg purge: not again the same day', is_array(get_option(rkey($R, 'r3'))));
unset($GLOBALS['trans']['plugR_inv_purged']);
$GLOBALS['opts']['plugR_settings'] = [];
t('reg purge: on a failure as well', 'not configured' === Registrar::ensure($R)['reason'] && false === get_option(rkey($R, 'r3')));
reg_setup('coinsnap', $empty_list['coinsnap']);
$expect = Registrar::ensure($R);
reg_setup('coinsnap', $empty_list['coinsnap']);
$GLOBALS['wpdb']->throw_on = 'SHOW TABLES';
$got = Registrar::ensure($R);
t('reg purge: an exception in purge() does not change the result', true === $expect['ok'] && $expect === $got && is_secret(rec('coinsnap')['secret'] ?? null));
t('reg purge: transient stays set after purge() threw', isset($GLOBALS['trans']['plugR_inv_purged']));
reset_state();
$expect = Registrar::ensure($R);
reset_state();
$GLOBALS['wpdb']->throw_on = 'SHOW TABLES';
t('reg purge: an exception in purge() does not change a failure', $expect === Registrar::ensure($R) && 'not configured' === $expect['reason']);
$GLOBALS['wpdb']->throw_on = '';

// ---------- settings save, BTCPay setup ----------
// Saving keeps what the form did not send; a typed or pasted BTCPay key is checked with BTCPay like the
// "Connect" wizard's key; the wizard connects the webhook at its end.
$ERR_RIGHTS = 'This BTCPay API key has more rights than the plugin needs, or not the ones it needs. Create it with the "Connect" button.';
$ERR_REACH  = 'BTCPay Server could not be reached to check the API key. Nothing was changed.';
$KEY_URL    = 'GET https://btc.test/api/v1/api-keys/current';
function perms(string $store, array $extra = []): array { return array_merge(array_map(function ($p) use ($store) { return $p . ':' . $store; }, BTCPayAuthorizer::REQUIRED_PERMISSIONS), $extra); }
// Logged requests whose "METHOD url" starts with $prefix.
function starts(string $prefix): int { return count(array_filter($GLOBALS['http_log'], function ($e) use ($prefix) { return strpos($e, $prefix) === 0; })); }
function ss_setup(array $stored = []) {
    reset_state();
    $GLOBALS['settings_errors'] = [];
    $GLOBALS['opts']['plugA_settings'] = array_merge(['payment_provider' => 'btcpay', 'btcpay_host' => 'https://btc.test', 'btcpay_api_key' => 'btk_OLDKEY', 'btcpay_store_id' => 'STORE_B'], $stored);
    ss_forget();
}
// A new request: the per-request memo of key checks is empty again.
function ss_forget() { if (!property_exists(SettingsPage::class, 'key_checks')) { return; } $p = new ReflectionProperty(SettingsPage::class, 'key_checks'); if (PHP_VERSION_ID < 80100) { $p->setAccessible(true); } $p->setValue(null, []); }
// BTCPay answers the key check with $answer ($answer_new at https://new.test); the Authorization header sent is kept.
// Every request, to any URL, is kept with its Authorization header in all_auth ("METHOD url|header").
function key_answer($answer, $answer_new = null) {
    $GLOBALS['key_auth'] = []; $GLOBALS['new_auth'] = []; $GLOBALS['all_auth'] = [];
    $answer_new = $answer_new ?? $answer;
    $GLOBALS['http'] = [['GET https://btc.test/api/v1/api-keys/current', function ($url, $args) use ($answer) { $GLOBALS['all_auth'][] = 'GET ' . $url . '|' . ($args['headers']['Authorization'] ?? ''); $GLOBALS['key_auth'][] = $args['headers']['Authorization'] ?? ''; return $answer; }],
                        ['GET https://new.test/api/v1/api-keys/current', function ($url, $args) use ($answer_new) { $GLOBALS['all_auth'][] = 'GET ' . $url . '|' . ($args['headers']['Authorization'] ?? ''); $GLOBALS['new_auth'][] = $args['headers']['Authorization'] ?? ''; return $answer_new; }],
                        ['', function ($url, $args) { $GLOBALS['all_auth'][] = ($args['method'] ?? 'GET') . ' ' . $url . '|' . ($args['headers']['Authorization'] ?? ''); return new WP_Error('http', 'no route'); }]];
}
// Whether any request to $host carried $key.
function sent_to(string $host, string $key): bool { foreach ($GLOBALS['all_auth'] ?? [] as $e) { if (strpos(explode(' ', $e, 2)[1], $host) === 0 && substr($e, -strlen('|token ' . $key)) === '|token ' . $key) { return true; } } return false; }
function errs(): array { return array_map(function ($e) { return $e[2]; }, $GLOBALS['settings_errors']); }

// Keys the form did not send keep their stored values.
reset_state();
$GLOBALS['opts']['plugA_settings'] = ['theme' => 'dark', 'log_level' => 'debug', 'coinsnap_store_id' => 'S', 'coinsnap_api_key' => 'csk_STORED', 'ngrok_url' => 'https://tun.test'];
$s = SettingsPage::sanitize_for($A, ['coinsnap_store_id' => 'T']);
t('ss: form without theme keeps theme', 'dark' === ($s['theme'] ?? null));
t('ss: form without log_level keeps log_level', 'debug' === ($s['log_level'] ?? null));
t('ss: submitted store saved', 'T' === ($s['coinsnap_store_id'] ?? null));
t('ss: absent API key and ngrok_url kept', 'csk_STORED' === ($s['coinsnap_api_key'] ?? null) && 'https://tun.test' === ($s['ngrok_url'] ?? null));
t('ss: forced value stays forced', false === $s['disable_webhook_verification']);
$s = SettingsPage::sanitize_for($A, ['coinsnap_store_id' => '', 'ngrok_url' => '']);
t('ss: a field sent empty is cleared', '' === ($s['coinsnap_store_id'] ?? null) && '' === ($s['ngrok_url'] ?? null) && 'dark' === ($s['theme'] ?? null));
$s = SettingsPage::sanitize_for($A, ['coinsnap_api_key' => '']);
t('ss: an empty API key field still keeps the key', 'csk_STORED' === $s['coinsnap_api_key']);
t('ss: no settings error for a plain save', [] === $GLOBALS['settings_errors']);
t('ss: no key check without a BTCPay key', 0 === starts('GET ') && [] === $GLOBALS['http_log']);

// A pasted BTCPay key with exactly the four permissions for one store: saved.
ss_setup();
key_answer(resp(200, ['permissions' => perms('STORE_B')]));
$s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_NEWKEY']);
t('ss key: good key saved', 'btk_NEWKEY' === $s['btcpay_api_key']);
t('ss key: BTCPay asked once, with the new key', 1 === starts($KEY_URL) && ['token btk_NEWKEY'] === $GLOBALS['key_auth']);
t('ss key: good key, no settings error', [] === $GLOBALS['settings_errors']);
t('ss key: one way of asking BTCPay', perms('STORE_B') === BTCPayAuthorizer::key_permissions('https://btc.test/', 'btk_NEWKEY'));

// More rights than needed: not saved, the old key stays, the error says so.
ss_setup();
key_answer(resp(200, ['permissions' => perms('STORE_B', ['btcpay.store.cancreatenonapprovedpullpayments:STORE_B'])]));
$s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_NEWKEY']);
t('ss key: pull-payment key not saved, old kept', 'btk_OLDKEY' === $s['btcpay_api_key']);
t('ss key: pull-payment key error text', [$ERR_RIGHTS] === errs());
t('ss key: error is for this option', 'plugA_settings' === $GLOBALS['settings_errors'][0][0] && 'error' === $GLOBALS['settings_errors'][0][3]);
t('ss key: request was made', 1 === starts($KEY_URL));
foreach (['unrestricted' => ['unrestricted'], 'missing one' => array_slice(perms('STORE_B'), 0, 3), 'two stores' => array_merge(perms('STORE_B'), ['btcpay.store.canviewinvoices:STORE_C'])] as $name => $p) {
    ss_setup();
    key_answer(resp(200, ['permissions' => $p]));
    $s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_NEWKEY']);
    t("ss key: $name key refused", 'btk_OLDKEY' === $s['btcpay_api_key'] && [$ERR_RIGHTS] === errs());
}
// A key BTCPay does not accept (401) is refused the same way.
ss_setup();
key_answer(resp(401, ['code' => 'unauthenticated']));
$s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_NEWKEY']);
t('ss key: 401 refused, old kept', 'btk_OLDKEY' === $s['btcpay_api_key'] && [$ERR_RIGHTS] === errs());
// A key for another store than the one in the settings is refused; with no store saved, the key's store is taken.
ss_setup();
key_answer(resp(200, ['permissions' => perms('STORE_C')]));
$s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_NEWKEY']);
t('ss key: key for another store refused', 'btk_OLDKEY' === $s['btcpay_api_key'] && 'STORE_B' === $s['btcpay_store_id'] && [$ERR_RIGHTS] === errs());
ss_setup(['btcpay_store_id' => '']);
key_answer(resp(200, ['permissions' => perms('STORE_C')]));
$s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_NEWKEY']);
t('ss key: no store saved, the key\'s store is used', 'btk_NEWKEY' === $s['btcpay_api_key'] && 'STORE_C' === $s['btcpay_store_id'] && [] === errs());
ss_setup();
key_answer(resp(200, ['permissions' => perms('STORE_C')]));
$s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_NEWKEY', 'btcpay_store_id' => 'STORE_C']);
t('ss key: store submitted with the key matches', 'btk_NEWKEY' === $s['btcpay_api_key'] && 'STORE_C' === $s['btcpay_store_id'] && [] === errs());

// BTCPay cannot be reached: not saved, the old key stays.
foreach (['500' => resp(500, 'oops'), 'WP_Error' => new WP_Error('http', 'timeout'), 'unreadable 200' => resp(200, 'not json')] as $name => $answer) {
    ss_setup();
    key_answer($answer);
    $s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_NEWKEY']);
    t("ss key: $name not saved, old kept", 'btk_OLDKEY' === $s['btcpay_api_key']);
    t("ss key: $name error text", [$ERR_REACH] === errs());
}
// The server URL in the form is the one asked; a refused key is never kept for a new server.
ss_setup();
key_answer(resp(200, ['permissions' => perms('STORE_B')]));
$s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_NEWKEY', 'btcpay_host' => 'https://new.test']);
t('ss key: submitted host is asked', 1 === starts('GET https://new.test/api/v1/api-keys/current') && 0 === starts($KEY_URL) && 'btk_NEWKEY' === $s['btcpay_api_key']);
ss_setup();
key_answer(resp(500, 'oops'));
$s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_NEWKEY', 'btcpay_host' => 'https://new.test']);
t('ss key: refused on a new server, BTCPay settings unchanged', 'btk_OLDKEY' === $s['btcpay_api_key'] && 'https://btc.test' === $s['btcpay_host'] && 'STORE_B' === $s['btcpay_store_id'] && [$ERR_REACH] === errs());
// No BTCPay server at all: nothing is asked, nothing saved.
ss_setup(['btcpay_host' => '', 'btcpay_api_key' => '']);
key_answer(resp(200, ['permissions' => perms('STORE_B')]));
$s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_NEWKEY']);
t('ss key: no server, not saved', '' === $s['btcpay_api_key'] && [$ERR_REACH] === errs() && [] === $GLOBALS['http_log']);

// Fix round 1: a key is stored only with a host BTCPay at that host confirmed it for; the three BTCPay
// credentials (host, store, key) change together or not at all.
$A_ = 'https://btc.test'; $B_ = 'https://new.test';
$good_B = resp(200, ['permissions' => perms('STORE_B')]);
$pull_B = resp(200, ['permissions' => perms('STORE_B', ['btcpay.store.cancreatenonapprovedpullpayments:STORE_B'])]);
function unchanged(array $s): bool { return 'https://btc.test' === $s['btcpay_host'] && 'STORE_B' === $s['btcpay_store_id'] && 'btk_OLDKEY' === $s['btcpay_api_key']; }
// Stored key K re-submitted with host B, B accepts: saved for B, the check went to B.
ss_setup(); key_answer(resp(500, 'A must not be asked'), $good_B);
$s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_OLDKEY', 'btcpay_host' => $B_]);
t('fx1 K+B accepted: host B, key K', $B_ === $s['btcpay_host'] && 'btk_OLDKEY' === $s['btcpay_api_key'] && 'STORE_B' === $s['btcpay_store_id'] && [] === errs());
t('fx1 K+B accepted: the check went to B with K, nothing to A', ['token btk_OLDKEY'] === $GLOBALS['new_auth'] && 0 === starts('GET https://btc.test'));
// K with host B, B refuses: everything stays; other fields are saved.
ss_setup(); key_answer(resp(500, 'x'), $pull_B);
$s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_OLDKEY', 'btcpay_host' => $B_, 'theme' => 'dark']);
t('fx1 K+B refused: host, store, key unchanged', unchanged($s) && [$ERR_RIGHTS] === errs());
t('fx1 K+B refused: other fields still saved', 'dark' === $s['theme']);
t('fx1 K+B refused: only the check itself went to B', 1 === starts('GET https://new.test') && ['token btk_OLDKEY'] === $GLOBALS['new_auth'] && 1 === count($GLOBALS['http_log']));
// K with host B, B unreachable.
ss_setup(); key_answer(resp(500, 'x'), new WP_Error('http', 'timeout'));
$s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_OLDKEY', 'btcpay_host' => $B_]);
t('fx1 K+B unreachable: unchanged, "could not be reached"', unchanged($s) && [$ERR_REACH] === errs());
// New key N with host B, refused: unchanged, K never sent to B.
foreach (['refused' => $pull_B, 'unreachable' => resp(503, 'x')] as $name => $answer) {
    ss_setup(); key_answer(resp(500, 'x'), $answer);
    $s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_NEWKEY', 'btcpay_host' => $B_, 'btcpay_store_id' => 'STORE_B']);
    t("fx2 N+B $name: host, store, key unchanged", unchanged($s) && 1 === count(errs()));
    t("fx2 N+B $name: K never sent to B, N only for the check", !sent_to($B_, 'btk_OLDKEY') && ['token btk_NEWKEY'] === $GLOBALS['new_auth']);
}
// New store ID with a key for another store: refused, the stored store ID stays.
ss_setup(); key_answer(resp(200, ['permissions' => perms('STORE_C')]));
$s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_NEWKEY', 'btcpay_store_id' => 'STORE_D']);
t('fx2 new store + key for another store: refused, store unchanged', unchanged($s) && [$ERR_RIGHTS] === errs());
// Same key, host differs only by a trailing slash or case: same host, no request, nothing changed.
foreach (['https://btc.test/', ' HTTPS://BTC.Test/ ', 'https://btc.test'] as $h) {
    ss_setup(); key_answer(resp(500, 'x'));
    $s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_OLDKEY', 'btcpay_host' => $h]);
    t("fx3 same key, host '$h': no request", [] === $GLOBALS['http_log'] && [] === errs());
    t("fx3 same key, host '$h': key and store unchanged", 'btk_OLDKEY' === $s['btcpay_api_key'] && 'STORE_B' === $s['btcpay_store_id']);
}
ss_setup(['btcpay_host' => 'https://btc.test/']); key_answer(resp(500, 'x'));
$s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_OLDKEY', 'btcpay_host' => 'https://btc.test']);
t('fx3 stored with slash, sent without: no request, key kept', [] === $GLOBALS['http_log'] && 'btk_OLDKEY' === $s['btcpay_api_key']);
ss_setup(); key_answer(resp(500, 'x'), resp(500, 'x'));
SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_OLDKEY', 'btcpay_host' => 'https://btc.test/x']);
t('fx3 a different path is a different host: checked', 1 === count($GLOBALS['http_log']));
// Fix round 2: the same host written differently keeps the key, with an empty key field or none at all.
foreach (['https://btc.test/', 'HTTPS://BTC.TEST', ' https://btc.test '] as $h) {
    foreach (['empty key field' => ['btcpay_api_key' => '', 'btcpay_host' => $h], 'no key field' => ['btcpay_host' => $h]] as $name => $in) {
        ss_setup(); key_answer(resp(500, 'x'));
        $s = SettingsPage::sanitize_for($A, $in);
        t("fx3 $name, host '$h': key kept, no request, no error", 'btk_OLDKEY' === $s['btcpay_api_key'] && 'STORE_B' === $s['btcpay_store_id'] && [] === $GLOBALS['http_log'] && [] === errs());
    }
}
// Empty key field + changed host: as before this round (6.14): host B saved, the stored key dropped, nothing asked.
ss_setup(); key_answer(resp(500, 'x'));
$s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => '', 'btcpay_host' => $B_]);
t('fx4 empty key + new host: host B, key dropped, store kept, no request, no error', $B_ === $s['btcpay_host'] && '' === $s['btcpay_api_key'] && 'STORE_B' === $s['btcpay_store_id'] && [] === $GLOBALS['http_log'] && [] === errs());
// No key field at all + changed host: the stored key is not kept for B and never sent there.
ss_setup(); key_answer(resp(500, 'x'));
$s = SettingsPage::sanitize_for($A, ['btcpay_host' => $B_]);
t('fx4 no key field + new host: key dropped, no request', $B_ === $s['btcpay_host'] && '' === $s['btcpay_api_key'] && [] === $GLOBALS['http_log']);
// One question per request for the same host and key.
ss_setup(); key_answer($good_B);
SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_NEWKEY']);
$s = SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_NEWKEY']);
t('fx5 same host and key twice: one GET', 1 === starts($KEY_URL) && 'btk_NEWKEY' === $s['btcpay_api_key']);
SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_OTHERKEY']);
t('fx5 a different key: a second GET', 2 === starts($KEY_URL));
SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_NEWKEY', 'btcpay_host' => 'https://btc.test/']);
t('fx5 same key, same host written with a slash: still one GET for it', 2 === starts($KEY_URL));
$memo = [];
if (property_exists(SettingsPage::class, 'key_checks')) { $p = new ReflectionProperty(SettingsPage::class, 'key_checks'); if (PHP_VERSION_ID < 80100) { $p->setAccessible(true); } $memo = $p->getValue(); }
t('fx5 memo holds no key', strpos(json_encode($memo) . implode('|', array_keys($memo)), 'btk_') === false && 2 === count($memo));
ss_forget();

// The check runs only for a new, non-empty BTCPay key.
foreach (['empty key' => ['btcpay_api_key' => ''], 'same key' => ['btcpay_api_key' => 'btk_OLDKEY'], 'coinsnap key' => ['coinsnap_api_key' => 'csk_NEW'], 'no key field' => ['btcpay_store_id' => 'STORE_B']] as $name => $in) {
    ss_setup();
    key_answer(resp(500, 'oops'));
    $s = SettingsPage::sanitize_for($A, $in);
    t("ss key: $name, no request", 0 === starts($KEY_URL) && 0 === starts('GET '));
    t("ss key: $name, old BTCPay key kept, no error", 'btk_OLDKEY' === $s['btcpay_api_key'] && [] === $GLOBALS['settings_errors']);
}
t('ss key: coinsnap key saved unchecked', 'csk_NEW' === SettingsPage::sanitize_for($A, ['coinsnap_api_key' => 'csk_NEW'])['coinsnap_api_key']);
// No key in any settings error.
$all_errs = '';
foreach ([resp(500, 'x'), resp(200, ['permissions' => ['unrestricted']])] as $answer) {
    ss_setup(); key_answer($answer);
    SettingsPage::sanitize_for($A, ['btcpay_api_key' => 'btk_NEWKEY']);
    $all_errs .= implode('|', errs());
}
t('ss key: no key in a settings error', '' !== $all_errs && strpos($all_errs, 'btk_') === false);

// Changing store or provider leaves the webhook record; is_connected() turns false and ensure() fixes it.
reg_setup('coinsnap', $empty_list['coinsnap']);
Registrar::ensure($R);
$record = get_option('plugR_webhook');
t('ss hook: connected before', Registrar::is_connected($R) && is_array($record));
$GLOBALS['opts']['plugR_settings'] = SettingsPage::sanitize_for($R, ['coinsnap_store_id' => 'STORE_C']);
t('ss hook: store change keeps the record', $record === get_option('plugR_webhook'));
t('ss hook: store change, not connected', false === Registrar::is_connected($R));
$GLOBALS['opts']['plugR_settings'] = SettingsPage::sanitize_for($R, ['payment_provider' => 'btcpay', 'btcpay_store_id' => 'STORE_D']);
t('ss hook: provider and BTCPay store change keep the record', $record === get_option('plugR_webhook'));
$GLOBALS['opts']['plugR_settings'] = SettingsPage::sanitize_for($R, ['payment_provider' => 'coinsnap']);
t('ss hook: ensure() reconnects', true === Registrar::ensure($R)['ok'] && Registrar::is_connected($R) && 'STORE_C' === rec('coinsnap')['store_id']);

// The "Connect" wizard: a working key is saved, then the webhook is connected (not forced).
$hook_b = Registrar::url($R, 'btcpay');
function wizard(PluginInstance $inst, array $routes, string $key = 'btk_WIZ'): string {
    $GLOBALS['trans'][BTCPayAuthorizer::state_key('ST1')] = 'https://btc.test';
    return wizard_call($inst, $routes, 'ST1', $key);
}
// The real callback closure, with $state as ?state= (null: no state parameter); nothing is seeded.
function wizard_call(PluginInstance $inst, array $routes, ?string $state, string $key = 'btk_WIZ'): string {
    $GLOBALS['http'] = $routes;
    $GLOBALS['http_log'] = [];
    unset($_GET['state']);
    if (null !== $state) { $_GET['state'] = $state; }
    $_POST['apiKey'] = $key;
    $GLOBALS['wp_query'] = (object) ['query_vars' => [$inst->get('btcpay_callback_endpoint') => true]];
    $GLOBALS['actions']['template_redirect'] = [];
    BTCPayAuthorizer::register_callback($inst);
    $ended = '';
    try { $GLOBALS['actions']['template_redirect'][0](); } catch (TestRequestEnded $e) { $ended = $e->getMessage(); }
    unset($_GET['state'], $_POST['apiKey']);
    return $ended;
}
function wiz_routes($perms, $write, array $list): array {
    $GLOBALS['sent'] = [];
    $capture = function ($url, $args) use ($write) { $b = json_decode($args['body'] ?? 'null', true); $GLOBALS['sent'][] = ['method' => $args['method'], 'body' => $b]; if (is_array($b) && isset($b['secret'])) { $GLOBALS['reg_secrets'][] = $b['secret']; } return $write; };
    return [['GET https://btc.test/api/v1/stores/STORE_B/webhooks', resp(200, $list)], ['POST https://btc.test/api/v1/stores/STORE_B/webhooks', $capture], ['PUT https://btc.test/api/v1/stores/STORE_B/webhooks', $capture], ['DELETE https://btc.test/api/v1/stores/STORE_B/webhooks', resp(200, [])],
            ['GET https://btc.test/api/v1/stores', resp(200, [['id' => 'STORE_B']])], ['GET https://btc.test/api/v1/api-keys/current', resp(200, ['permissions' => $perms])]];
}
$old_secret = str_repeat('ab', 32);
$GLOBALS['reg_secrets'][] = $old_secret;
// The webhook is already there and the record matches: the wizard does not force, nothing is written to the provider.
reset_state();
$GLOBALS['opts']['plugR_settings'] = ['payment_provider' => 'coinsnap', 'log_level' => 'debug'];
$GLOBALS['opts']['plugR_webhook'] = ['btcpay' => ['id' => 'WH1', 'secret' => $old_secret, 'url' => $hook_b, 'store_id' => 'STORE_B']];
$ended = wizard($R, wiz_routes(perms('STORE_B'), resp(200, ['id' => 'WH1']), [['id' => 'WH1', 'url' => $hook_b]]));
$st = $GLOBALS['opts']['plugR_settings'];
t('wiz: ends with the redirect to the settings', 'redirect https://shop.example.test/wp-admin/admin.php?page=plugR-settings' === $ended);
t('wiz: key, store and provider saved', 'btk_WIZ' === $st['btcpay_api_key'] && 'STORE_B' === $st['btcpay_store_id'] && 'btcpay' === $st['payment_provider'] && 'https://btc.test' === $st['btcpay_host']);
t('wiz: ensure() called once (one webhook list read)', 1 === starts('GET https://btc.test/api/v1/stores/STORE_B/webhooks'));
t('wiz: not forced: the matching webhook is left alone (no PUT, POST or DELETE)', 0 === starts('PUT ') && 0 === starts('POST ') && 0 === starts('DELETE '));
t('wiz: record and its secret kept', $old_secret === (rec('btcpay')['secret'] ?? null) && 'WH1' === rec('btcpay')['id'] && 'STORE_B' === rec('btcpay')['store_id'] && Registrar::is_connected($R));
t('wiz: no error', '' === Registrar::last_error($R));
// No webhook yet: one is created.
reset_state();
$GLOBALS['opts']['plugR_settings'] = ['log_level' => 'debug'];
wizard($R, wiz_routes(perms('STORE_B'), resp(200, ['id' => 'WH9']), []));
t('wiz: no webhook yet, one is created', 1 === starts('POST https://btc.test/api/v1/stores/STORE_B/webhooks') && 'WH9' === (rec('btcpay')['id'] ?? null) && Registrar::is_connected($R));
t('wiz: no webhook yet: exactly one POST, no PUT, no DELETE', 1 === starts('POST ') && 0 === starts('PUT ') && 0 === starts('DELETE '));
// The wizard saves credentials BTCPay just confirmed: a back-off from an earlier refusal does not block it.
reset_state();
$GLOBALS['opts']['plugR_settings'] = ['log_level' => 'debug'];
$GLOBALS['trans']['plugR_webhook_backoff'] = ['reason' => 'Forbidden', 'status' => 403];
wizard($R, wiz_routes(perms('STORE_B'), resp(200, ['id' => 'WH8']), []));
t('wiz: new credentials clear the back-off, the webhook is created', 1 === starts('GET https://btc.test/api/v1/stores/STORE_B/webhooks') && 1 === starts('POST ') && 'WH8' === (rec('btcpay')['id'] ?? null) && !isset($GLOBALS['trans']['plugR_webhook_backoff']));
// A key the wizard refuses leaves the back-off as it is.
reset_state();
$GLOBALS['opts']['plugR_settings'] = ['log_level' => 'debug'];
$GLOBALS['trans']['plugR_webhook_backoff'] = ['reason' => 'Forbidden', 'status' => 403];
wizard($R, wiz_routes(perms('STORE_B', ['btcpay.store.cancreatenonapprovedpullpayments:STORE_B']), resp(200, ['id' => 'WH8']), []));
t('wiz bad key: back-off kept', ['reason' => 'Forbidden', 'status' => 403] === ($GLOBALS['trans']['plugR_webhook_backoff'] ?? null) && 0 === starts('POST '));
// The provider refuses the webhook: the key stays saved, the reason is kept.
reset_state();
$GLOBALS['opts']['plugR_settings'] = ['log_level' => 'debug'];
$ended = wizard($R, wiz_routes(perms('STORE_B'), resp(403, ['message' => 'Forbidden']), []));
$st = $GLOBALS['opts']['plugR_settings'];
t('wiz refused: still redirects', 0 === strpos($ended, 'redirect '));
t('wiz refused: key still saved', 'btk_WIZ' === $st['btcpay_api_key'] && 'STORE_B' === $st['btcpay_store_id']);
t('wiz refused: last_error() not empty', '' !== Registrar::last_error($R) && strpos(Registrar::last_error($R), 'btk_') === false);
t('wiz refused: no record', null === rec('btcpay') && false === Registrar::is_connected($R));
// A key the wizard refuses saves nothing and connects nothing.
reset_state();
$GLOBALS['opts']['plugR_settings'] = ['log_level' => 'debug'];
$ended = wizard($R, wiz_routes(perms('STORE_B', ['btcpay.store.cancreatenonapprovedpullpayments:STORE_B']), resp(200, ['id' => 'WH9']), []));
t('wiz bad key: redirect, nothing saved', 0 === strpos($ended, 'redirect ') && !isset($GLOBALS['opts']['plugR_settings']['btcpay_api_key']));
t('wiz bad key: permissions asked, no webhook request', 1 === starts('GET https://btc.test/api/v1/api-keys/current') && 0 === starts('GET https://btc.test/api/v1/stores/STORE_B/webhooks') && 0 === starts('POST ') && 0 === starts('PUT '));
// The one-time state is the only gate on this webhook-changing request: missing, unknown or reused → 403,
// no request to any server, no settings change, Registrar::ensure() not reached.
$gate_routes = function () { return wiz_routes(perms('STORE_B'), resp(200, ['id' => 'WHG']), []); };
// [state sent, preparation run before the measured call]
$gate_cases = [
    'missing state' => [null, null],
    'empty state' => ['', null],
    'unknown state' => ['NOPE1', null],
    'state presented a second time' => ['ST2', function () use ($gate_routes) {
        $GLOBALS['trans'][BTCPayAuthorizer::state_key('ST2')] = 'https://btc.test';
        $first = wizard_call($GLOBALS['R'], $gate_routes(), 'ST2', 'btk_FIRST');
        t('wiz state, second time: the first presentation was accepted', 0 === strpos($first, 'redirect ') && 'btk_FIRST' === ($GLOBALS['opts']['plugR_settings']['btcpay_api_key'] ?? null));
        unset($GLOBALS['trans']['plugR_inv_purged'], $GLOBALS['trans']['plugR_webhook_error']);
    }],
];
foreach ($gate_cases as $label => [$state, $prepare]) {
    reset_state();
    $GLOBALS['opts']['plugR_settings'] = ['log_level' => 'debug'];
    $GLOBALS['opts']['plugR_webhook'] = ['btcpay' => ['id' => 'WH1', 'secret' => $old_secret, 'url' => $hook_b, 'store_id' => 'STORE_B']];
    if (null !== $prepare) { $prepare(); }
    $before = $GLOBALS['opts'];
    $ended = wizard_call($R, $gate_routes(), $state);
    t("wiz state, $label: 403", 'status 403' === $ended);
    t("wiz state, $label: no HTTP request", [] === $GLOBALS['http_log']);
    t("wiz state, $label: no settings or record change", $before === $GLOBALS['opts']);
    t("wiz state, $label: Registrar::ensure() not reached", !isset($GLOBALS['trans']['plugR_inv_purged']) && !isset($GLOBALS['trans']['plugR_webhook_error']));
}
// A valid state is accepted once: deleted on its first presentation.
reset_state();
$GLOBALS['opts']['plugR_settings'] = ['log_level' => 'debug'];
$GLOBALS['trans'][BTCPayAuthorizer::state_key('ST3')] = 'https://btc.test';
$ended = wizard_call($R, wiz_routes(perms('STORE_B'), resp(200, ['id' => 'WHG']), []), 'ST3');
t('wiz state valid: accepted (redirect, key saved, webhook created)', 0 === strpos($ended, 'redirect ') && 'btk_WIZ' === ($GLOBALS['opts']['plugR_settings']['btcpay_api_key'] ?? null) && 1 === starts('POST '));
t('wiz state valid: deleted on first presentation', !isset($GLOBALS['trans'][BTCPayAuthorizer::state_key('ST3')]));
reg_clear_logs();
$leak = false;
foreach (array_merge($GLOBALS['reg_secrets'], ['btk_WIZ', 'btk_NEWKEY', 'btk_OLDKEY']) as $sec) { if (is_string($sec) && strlen($sec) >= 7 && strpos($GLOBALS['reg_log'], $sec) !== false) { $leak = true; } }
t('wiz: no key or secret in the log', !$leak);

echo "\n$pass passed, $fail failed (PHP " . PHP_VERSION . ")\n";
exit($fail ? 1 : 0);
