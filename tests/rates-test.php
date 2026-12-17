<?php
// Exchange rates: one request per ten minutes for the whole site, the last good rates while Kraken does not answer,
// a wait after a failure, and no request at all for a check that needs no rate table.
// Usage: php tests/rates-test.php [/path/to/coinsnap-core]
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }

$CORE = rtrim($argv[1] ?? dirname(__DIR__), '/');
require __DIR__ . '/stubs.php';
// HttpClient reads the response headers; the fake responses have none.
function wp_remote_retrieve_headers($r) { return new class { function getAll() { return []; } }; }
require $CORE . '/coinsnap-core.php';

use CoinsnapCore\Util\ExchangeRates;

$pass = 0; $fail = 0;
function t(string $name, bool $ok) { global $pass, $fail; if ($ok) { $pass++; } else { $fail++; echo "FAIL: $name\n"; } }
function kraken(array $prices) {
    $pairs = ['EUR' => 'XXBTZEUR', 'USD' => 'XXBTZUSD', 'GBP' => 'XXBTZGBP', 'CAD' => 'XXBTZCAD', 'JPY' => 'XXBTZJPY', 'CHF' => 'XBTCHF'];
    $result = [];
    foreach ($prices as $code => $price) { $result[$pairs[$code]] = ['c' => [(string) $price, '0.1']]; }
    return resp(200, ['error' => [], 'result' => $result]);
}
function requests(): int { return count($GLOBALS['http_log']); }
function fresh_site() { $GLOBALS['opts'] = []; $GLOBALS['trans'] = []; $GLOBALS['trans_exp'] = []; $GLOBALS['autoload'] = []; $GLOBALS['http'] = []; $GLOBALS['http_log'] = []; }
// The transient has run out; options stay.
function cache_expired() { $GLOBALS['trans'] = []; }

// ---------- A successful request is kept ----------
fresh_site();
$GLOBALS['http'] = [['api.kraken.com', kraken(['EUR' => 90000, 'USD' => 100000])]];
$r = ExchangeRates::load_rates();
t('rates loaded', true === $r['result'] && 90000.0 === $r['data']['eur']['value'] && 100000.0 === $r['data']['usd']['value']);
t('sats, btc and rub are in the table as before', 100000000.0 === $r['data']['sats']['value'] && 1.0 === $r['data']['btc']['value'] && 9000000.0 === $r['data']['rub']['value']);
t('one request', 1 === requests());
t('kept for ten minutes', 600 === ($GLOBALS['trans_exp'][ExchangeRates::RATES_CACHE] ?? null));
t('last good rates stored, not autoloaded', is_array($GLOBALS['opts'][ExchangeRates::RATES_LAST_GOOD] ?? null) && false === $GLOBALS['autoload'][ExchangeRates::RATES_LAST_GOOD]);
$again = ExchangeRates::load_rates();
t('second call: same rates, no new request', $again === $r && 1 === requests());
ExchangeRates::check_payment_data(10.0, 'EUR', 'bitcoin');
ExchangeRates::check_payment_data(0.0, 'USD', 'lightning', 'calculation');
t('amount checks use the kept rates', 1 === requests());

// ---------- Kraken fails after it worked: the last good rates, and a wait ----------
cache_expired();
$GLOBALS['http'] = [['api.kraken.com', resp(500, 'down')]];
$r = ExchangeRates::load_rates();
t('failure with earlier rates: the earlier rates', true === $r['result'] && 90000.0 === $r['data']['eur']['value']);
t('one new request', 2 === requests());
t('the earlier rates are kept for a minute only', 60 === ($GLOBALS['trans_exp'][ExchangeRates::RATES_CACHE] ?? null));
ExchangeRates::load_rates();
t('no request during that minute', 2 === requests());
cache_expired();
$GLOBALS['http'] = [['api.kraken.com', kraken(['EUR' => 91000, 'USD' => 101000])]];
$r = ExchangeRates::load_rates();
t('after the wait Kraken is asked again and the new rates are used', 3 === requests() && 91000.0 === $r['data']['eur']['value']);
t('last good rates updated', 91000.0 === $GLOBALS['opts'][ExchangeRates::RATES_LAST_GOOD]['eur']['value']);

// ---------- Kraken fails on a site that never had rates ----------
fresh_site();
$r = ExchangeRates::load_rates(); // no route: a WP_Error
t('no answer, no earlier rates: ratesLoadingError', false === $r['result'] && 'ratesLoadingError' === $r['error']);
t('one request', 1 === requests());
$r = ExchangeRates::load_rates();
t('the error is repeated without a new request', false === $r['result'] && 'ratesLoadingError' === $r['error'] && 1 === requests());
t('for a minute', 60 === ($GLOBALS['trans_exp'][ExchangeRates::RATES_FAILED] ?? null));
t('nothing stored as rates', !isset($GLOBALS['trans'][ExchangeRates::RATES_CACHE]) && !isset($GLOBALS['opts'][ExchangeRates::RATES_LAST_GOOD]));

fresh_site();
$GLOBALS['http'] = [['api.kraken.com', resp(200, ['error' => ['EGeneral:Too many requests'], 'result' => []])]];
$r = ExchangeRates::load_rates();
t('Kraken answers with an error list: ratesListError', false === $r['result'] && 'ratesListError' === $r['error']);
fresh_site();
$GLOBALS['http'] = [['api.kraken.com', resp(200, 'not json')]];
$r = ExchangeRates::load_rates();
t('an answer that is not the ticker: ratesListError', false === $r['result'] && 'ratesListError' === $r['error']);
t('a stored value that is not rates is not served', (function () {
    fresh_site();
    $GLOBALS['trans'][ExchangeRates::RATES_CACHE] = 'x';
    $GLOBALS['opts'][ExchangeRates::RATES_LAST_GOOD] = [];
    $r = ExchangeRates::load_rates();
    return false === $r['result'] && 1 === requests();
})());

// ---------- Checks that need no rate table make no request ----------
fresh_site();
$r = ExchangeRates::check_payment_data(5.0, 'EUR', 'coinsnap');
t('Coinsnap: no request', true === $r['result'] && 0 === requests());
$r = ExchangeRates::check_payment_data(100.0, 'SATS', 'lightning');
t('Lightning in SATS: no request, rate 1e-8', true === $r['result'] && 0.00000001 === $r['rate'] && 0 === requests());
$r = ExchangeRates::check_payment_data(0.0, 'sats', 'lightning', 'calculation');
t('Lightning in sats (lower case), calculation: minimum 10 sats', true === $r['result'] && 10.0 === $r['min_value'] && 0 === requests());
$r = ExchangeRates::check_payment_data(0.001, 'BTC', 'lightning');
t('Lightning in BTC: no request, rate 1', true === $r['result'] && 1.0 === $r['rate'] && 0 === requests());
$r = ExchangeRates::check_payment_data(100.0, 'SATS', 'bitcoin');
t('on-chain in SATS still needs the rates (minimum is priced in EUR)', false === $r['result'] && 'ratesLoadingError' === $r['error'] && 1 === requests());
fresh_site();
$r = ExchangeRates::check_payment_data(5.0, 'EUR', 'lightning');
t('Lightning in EUR without rates: the error, as before', false === $r['result'] && 'ratesLoadingError' === $r['error'] && '' === $r['min_value']);

// ---------- Same results as 1.3.0 when Kraken answers ----------
fresh_site();
$GLOBALS['http'] = [['api.kraken.com', kraken(['EUR' => 100000, 'USD' => 110000])]];
$r = ExchangeRates::check_payment_data(100.0, 'SATS', 'lightning');
$rates = ExchangeRates::load_rates();
t('SATS rate equals the table rate', abs($r['rate'] - 1 / $rates['data']['sats']['value']) < 1e-20);
$r = ExchangeRates::check_payment_data(1.0, 'EUR', 'bitcoin');
t('on-chain 1 EUR at 100000 EUR/BTC: over the 0.50 EUR minimum', true === $r['result'] && abs($r['rate'] - 0.00001) < 1e-12);
$r = ExchangeRates::check_payment_data(0.4, 'EUR', 'bitcoin');
t('on-chain 0.40 EUR: amountError, minimum 0.5', false === $r['result'] && 'amountError' === $r['error'] && 0.5 === $r['min_value']);
$r = ExchangeRates::check_payment_data(1.0, 'XYZ', 'lightning');
t('unknown currency: currencyError', false === $r['result'] && 'currencyError' === $r['error']);

echo "$pass passed, $fail failed (PHP " . PHP_VERSION . ")\n";
exit($fail > 0 ? 1 : 0);
