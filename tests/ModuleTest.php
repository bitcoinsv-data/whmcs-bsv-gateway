<?php

declare(strict_types=1);

/**
 * What WHMCS calls: the settings, the Pay Now button, the hooks, and the pages behind them.
 */

use BsvData\Gateway\Whmcs\Module;
use BsvData\Gateway\Whmcs\Page;
use BsvData\Gateway\Whmcs\WhmcsPlatform;
use WHMCS\Database\Capsule;

require_once __DIR__ . '/../includes/hooks/bitcoinsv.php';

// ---- Settings ------------------------------------------------------------------------------------------------
$meta = bitcoinsv_MetaData();
assertEquals(['Bitcoin SV (BSV)', '1.1', true, false], [$meta['DisplayName'], $meta['APIVersion'], $meta['DisableLocalCreditCardInput'], $meta['TokenisedStorage']], 'MetaData');

$rig = new Rig();
$fields = bitcoinsv_config();
assertEquals(['FriendlyName', 'xpub', 'policySpeed', 'underpaymentTolerance', 'testMode', 'tpub'], array_keys($fields), 'Fields outside the admin area');
assertEquals(['Type' => 'System', 'Value' => 'Bitcoin SV (BSV)'], $fields['FriendlyName'], 'FriendlyName');
assertEquals(['SPEED_MEDIUM', 'SPEED_LOWMEDIUM', 'SPEED_LOW'], array_keys($fields['policySpeed']['Options']), 'Policy Speed choices');
assertTrue(!str_contains($fields['tpub']['Description'], 'data-bitcoinsv-setup') && $rig->chain->log === [], 'No Test Setup outside the admin area, no network call');

// WHMCS passes invoice values under their own names: a setting never has the same name.
$reserved = ['invoiceid', 'invoicenum', 'description', 'amount', 'currency', 'clientdetails', 'companyname', 'systemurl', 'returnurl', 'langpaynow', 'whmcsVersion', 'name', 'type', 'visible', 'convertto', 'paymentmethod', 'basecurrency', 'basecurrencyamount', 'dueDate'];
assertEquals([], array_values(array_intersect(array_map('strtolower', array_keys($fields)), array_map('strtolower', $reserved))), 'No setting has the name of a WHMCS value');

define('ADMINAREA', true);
$panel = bitcoinsv_config()['tpub']['Description'];
assertTrue(str_contains($panel, 'data-url="/modules/gateways/bitcoinsv/testsetup.php"') && str_contains($panel, 'Powered by CoinGecko'), 'The admin area has the Test Setup panel');
assertTrue(preg_match('/data-token="([0-9a-f]{64})"/', $panel, $m) === 1 && $m[1] === Module::adminToken(), 'With the token of the admin session');
assertTrue(preg_match('/<(input|button)[^>]*\sname=/', $panel) === 0, 'Nothing of it is saved with the settings');
assertTrue($rig->chain->log === [], 'Opening the settings makes no network call');
WHMCS\Config\Setting::$values['SystemURL'] = 'https://billing.example/clients/';
assertTrue(str_contains(bitcoinsv_config()['tpub']['Description'], 'data-url="/clients/modules/gateways/bitcoinsv/testsetup.php"'), 'WHMCS in a folder');
WHMCS\Config\Setting::$values['SystemURL'] = 'https://billing.example/';

// ---- Validation on save --------------------------------------------------------------------------------------------
$ok = ['xpub' => TEST_XPUB, 'tpub' => TEST_TPUB, 'underpaymentTolerance' => '2.5', 'policySpeed' => 'SPEED_LOW'];
bitcoinsv_config_validate($ok);
bitcoinsv_config_validate(['xpub' => '', 'tpub' => '', 'underpaymentTolerance' => '']);
bitcoinsv_config_validate(['xpub' => '**********', 'tpub' => '']);
assertTrue(str_contains(Module::settingsError(['xpub' => '**********', 'tpub' => TEST_XPUB]), 'Paste it in the box "Account extended public key (xpub)"'), 'An xpub in the tpub box: the message names the right box');
assertTrue(str_contains(Module::settingsError(['xpub' => TEST_TPUB]), 'Paste it in the box "Test account extended public key (tpub)"'), 'A tpub in the xpub box: the same');
assertTrue(true, 'Good settings, empty settings and a masked key are accepted');
foreach ([
    'a private key' => ['xpub' => 'xprv9s21ZrQH143K3QTDL4LXw2F7HEK3wJUD2nW2nRk4stbPy6cq3jPPqjiChkVvvNKmPGJxWUtg6LnF5kejMRNNU3TGtRBeJgk33yuGBxrMPHi'],
    'a tpub in the xpub field' => ['xpub' => TEST_TPUB],
    'a mistyped xpub' => ['xpub' => substr(TEST_XPUB, 0, -1) . 'N'],
    'a tolerance above 100' => ['xpub' => TEST_XPUB, 'underpaymentTolerance' => '101'],
    'a tolerance that is not a number' => ['xpub' => TEST_XPUB, 'underpaymentTolerance' => 'two'],
] as $what => $params) {
    try {
        bitcoinsv_config_validate($params);
        assertTrue(false, 'Refused: ' . $what);
    } catch (WHMCS\Exception\Module\InvalidConfiguration $e) {
        assertTrue($e->getMessage() !== '' && !str_contains($e->getMessage(), 'xprv9s21'), 'Refused: ' . $what . ' (' . $e->getMessage() . ')');
    }
}

// ---- The Pay Now button ------------------------------------------------------------------------------------------------
$rig = new Rig();
Whmcs::invoice(1);
$params = getGatewayVariables('bitcoinsv') + ['invoiceid' => 1, 'amount' => '10.00', 'currency' => 'USD', 'systemurl' => 'https://billing.example/', 'langpaynow' => 'Pay "Now"', 'returnurl' => 'https://billing.example/viewinvoice.php?id=1'];
$html = bitcoinsv_link($params);
assertTrue(str_starts_with($html, '<form method="post" action="https://billing.example/modules/gateways/bitcoinsv/pay.php">') && substr_count($html, '<form') === 1, 'One plain form, first in the output');
assertTrue(str_contains($html, 'value="Pay &quot;Now&quot;"') && !str_contains($html, 'xpub'), 'Text of WHMCS, escaped; no key of the merchant');
assertTrue(preg_match('/name="key" value="([0-9a-f]{40})"/', $html, $m) === 1 && Module::keyIsValid(1, $m[1]) && !Module::keyIsValid(2, $m[1]), 'The link key opens this invoice only');
assertTrue(!Module::keyIsValid(1, '') && !Module::keyIsValid(0, Module::key(0)), 'No key, no invoice: refused');
assertTrue($rig->chain->log === [] && $rig->engine->store() !== null && Whmcs::payments(1) === [], 'Showing the button makes no network call');
$bad = bitcoinsv_link(['xpub' => 'nonsense'] + $params);
assertTrue(!str_contains($bad, '<form') && str_contains($bad, 'choose another payment method') && !str_contains($bad, 'nonsense'), 'Settings that cannot work: a plain text, no button');

// ---- The secret and the cache ------------------------------------------------------------------------------------------------
$key = Module::key(1);
$rig->advance(10 * 365 * 86400);
$rig->host->cacheClean();
assertEquals($key, Module::key(1), 'The link key does not change with the time');
$rig->host->cachePut('x', ['a' => 1.0], 60);
assertEquals(['a' => 1.0], $rig->host->cacheGet('x'), 'The cache keeps types');
$rig->advance(61);
assertEquals(null, $rig->host->cacheGet('x'), 'The cache forgets');
$long = str_repeat('k', 300);
$rig->host->cachePut($long, 5, 60);
assertEquals(5, $rig->host->cacheGet($long), 'A long key works');
Capsule::connection()->statement('DROP TABLE `mod_bitcoinsv_cache`');
assertEquals(null, $rig->host->cacheGet('x'), 'No cache table: nothing is found, nothing breaks');
assertTrue(Module::keyIsValid(1, Module::key(1)), 'The secret makes its table when it is missing');

// ---- The platform on its own ------------------------------------------------------------------------------------------------------
$rig = new Rig();
Whmcs::invoice(2);
$platform = new WhmcsPlatform($rig->host);
assertTrue($platform->event(2, 'settled', 'x', ['id' => 'abc:0', 'amount' => 0.0]) === false && $platform->event(2, 'settled', 'x', ['id' => 'abc:0', 'amount' => 0.004]) === false && Whmcs::payments(2) === [], 'An amount of 0 is never sent to WHMCS');
assertTrue($platform->event(2, 'settled', 'x', ['id' => '', 'amount' => 10.0]) === false && Whmcs::payments(2) === [], 'A payment without a transaction id is never sent');
assertTrue($platform->event(2, 'settled', 'x', ['id' => 'abc:0', 'amount' => 10.0]) && $platform->event(2, 'settled', 'x', ['id' => 'abc:0', 'amount' => 10.0]) && count(Whmcs::payments(2)) === 1, 'The same transaction id twice: one payment');
$count = count(Whmcs::gatewayLog());
assertTrue($platform->event(2, 'expired', 'x') && $platform->event(2, 'requoted', '') && count(Whmcs::gatewayLog()) === $count, 'An expired price writes nothing');
assertEquals(null, $platform->order(999), 'An invoice that does not exist');

// ---- Log ------------------------------------------------------------------------------------------------------------------------------
$rig->host->log('info', 'nothing to see');
$rig->host->log('error', 'A problem');
$rig->host->log('error', 'A problem');
assertEquals(1, $rig->logged('A problem'), 'The same line is written once an hour');
assertEquals(0, $rig->logged('nothing to see'), 'Information is not written to the Activity Log');
$rig->advance(3601);
$rig->host->log('error', 'A problem');
assertEquals(2, $rig->logged('Bitcoin SV (BSV): A problem'), 'An hour later it is written again');

// ---- Hooks ------------------------------------------------------------------------------------------------------------------------------
assertEquals(['AfterCronJob', 'PreCronJob', 'PreInvoiceAutomaticCancellation'], array_values(array_diff(array_keys(Whmcs::$hooks), ['AdminAreaFooterOutput'])), 'The hooks are there');
$rig = new Rig();
Whmcs::runHook('AfterCronJob');
assertTrue(is_int($rig->host->cacheGet('cron.last')), 'A cron run notes its time');
Whmcs::deactivate();
$rig = new Rig();
Whmcs::deactivate();
Whmcs::runHook('AfterCronJob');
assertTrue($rig->host->cacheGet('cron.last') === null && $rig->chain->log === [] && Whmcs::activityLog() === [], 'The gateway is not active: the cron does nothing and writes nothing');
assertEquals(null, Module::settings(), 'No settings while the gateway is not active');

$rig = new Rig();
$a = $rig->open(3);
assertEquals([null], Whmcs::runHook('PreInvoiceAutomaticCancellation', ['invoiceid' => 3]), 'No payment seen: WHMCS may cancel the invoice');
$tx = $rig->pay($a, Q_SATS);
$rig->poll(3);
assertEquals([['abortCancel' => true]], Whmcs::runHook('PreInvoiceAutomaticCancellation', ['invoiceid' => 3]), 'A payment waits for its confirmation: the invoice is not cancelled');
$settings = Whmcs::rows("SELECT `setting`, `value` FROM `tblpaymentgateways` WHERE `gateway` = 'bitcoinsv'");
Whmcs::deactivate();
assertEquals([null], Whmcs::runHook('PreInvoiceAutomaticCancellation', ['invoiceid' => 3]), 'The gateway is turned off: nobody checks the payment, so WHMCS may cancel');
Whmcs::activate(array_column($settings, 'value', 'setting'));
$rig->confirm($tx);
$rig->poll(3);
assertEquals([null], Whmcs::runHook('PreInvoiceAutomaticCancellation', ['invoiceid' => 3]), 'After it: no answer');
assertEquals([null], Whmcs::runHook('PreInvoiceAutomaticCancellation', []), 'A call without an invoice breaks nothing');
$rig = new Rig();
Whmcs::deactivate();
assertTrue(Whmcs::runHook('PreInvoiceAutomaticCancellation', ['invoiceid' => 3]) === [null] && Whmcs::activityLog() === [], 'The files are there but the gateway was never set up: no answer and no log line');
$rig = new Rig();
Whmcs::setting('xpub', 'nonsense');
Whmcs::runHook('AfterCronJob');
assertTrue($rig->logged('the gateway settings need a correction') === 1, 'Settings that cannot work: the cron writes one line and goes on');

// ---- Test Setup ------------------------------------------------------------------------------------------------------------------------------
$rig = new Rig();
$checks = array_column(Module::testSetup(ADDRESS_0), null, 'name');
assertTrue($checks['xpub']['ok'] && $checks['Your address']['ok'] && $checks['Tables']['ok'] && $checks['Blockchain data']['ok'], 'Test Setup: key, address, tables and data are fine');
assertEquals(['USD', 'EUR', 'JPY'], array_column($checks['Price feed']['marks'], 'label'), 'Test Setup asks a price for every currency of WHMCS');
assertTrue($checks['Cron']['ok'] === false && str_contains($checks['Cron']['message'], 'never'), 'Test Setup says that the cron never ran');
Whmcs::runHook('AfterCronJob');
$rig->open(4);
$checks = array_column(Module::testSetup('1BoatSLRHtKNngkdXEeobR76b53LETtpyT'), null, 'name');
assertTrue($checks['Cron']['ok'] === true && $checks['Your address']['ok'] === false && $checks['Open payments']['message'] === '1', 'Test Setup: cron ran, a foreign address is found out, one open payment');
Whmcs::setting('convertto', '2');
assertEquals(['EUR'], array_column(array_column(Module::testSetup(''), null, 'name')['Price feed']['marks'], 'label'), 'With Convert To only that currency needs a price');
Whmcs::setting('xpub', '');
assertEquals('Enter the Account extended public key (xpub).', Module::testSetup('')[0]['message'], 'An empty key is named');

WHMCS\User\Admin::$permissions = null;
assertTrue(!Module::adminMayConfigure(), 'No admin: Test Setup refuses');
WHMCS\User\Admin::$permissions = ['List Invoices'];
assertTrue(!Module::adminMayConfigure(), 'An admin without the permission: refused');
WHMCS\User\Admin::$permissions = ['Configure Payment Gateways'];
assertTrue(Module::adminMayConfigure(), 'An admin with the permission: allowed');

// ---- The payment page ------------------------------------------------------------------------------------------------------------------------------
$rig = new Rig();
$a = $rig->open(5);
$view = $rig->engine->pageView(5);
$page = callPrivate(Page::class, 'view', 5, 'thekey', $view, Module::texts(), true);
assertTrue(str_contains($page, 'value="' . $a . '"') && str_contains($page, 'value="0.71428572"') && str_contains($page, '<svg'), 'The page has the address, the amount and the QR code');
assertTrue(str_contains($page, 'Example &amp; Co') && !str_contains($page, '&amp;amp;'), 'The company name is shown once escaped');
assertTrue(preg_match('/<(script|link|img)[^>]+(src|href)="https?:/', $page) === 0, 'The page loads nothing from another server');
assertTrue(!str_contains($page, 'xpub'), 'The key of the merchant is not in the page');
assertTrue(preg_match('#<script type="application/json" id="bsv-pay-data">(.*?)</script>#s', $page, $m) === 1, 'The page carries its data');
$data = json_decode($m[1], true);
assertEquals(['status.php', ['invoice' => 5, 'key' => 'thekey']], [$data['poll'], $data['poll_body']], 'The script knows what to ask');
assertEquals(['https://billing.example/viewinvoice.php?id=5', 'https://billing.example/viewinvoice.php?id=5&paymentsuccess=true'], [$data['next'], $data['next_paid']], 'Where the client goes next');
assertTrue(preg_match('#<noscript><p class="muted">This payment will expire in 1[45]:\d\d\. JavaScript#', $page) === 1, 'Without a script the page says how long the amount is valid');
$allTexts = implode("\n", Module::texts());
// A translation next to the English file: used for the default language of WHMCS, and for the language a client chose.
$lang = dirname(__DIR__) . '/modules/gateways/bitcoinsv/lang/testish.php';
file_put_contents($lang, "<?php\nreturn array('contact' => 'Testish');\n");
try {
    assertEquals('Contact us', Module::texts()['contact'], 'English when WHMCS names no other language');
    WHMCS\Config\Setting::$values['Language'] = 'testish';
    assertEquals(['Testish', 'Copy'], [Module::texts()['contact'], Module::texts()['copy']], 'The default language of WHMCS, and English for what is not translated');
    $_SESSION['Language'] = 'english';
    assertEquals('Contact us', Module::texts()['contact'], 'The language the client chose comes first');
} finally {
    unset(WHMCS\Config\Setting::$values['Language'], $_SESSION['Language']);
    unlink($lang);
}
assertTrue(!preg_match('/<|\bBTC\b|Bitcoin(?! SV)/', $allTexts), 'The texts have no HTML and always say Bitcoin SV');
foreach (['heading', 'expired', 'paid', 'closed_short', 'closed_late', 'closed_unconfirmed', 'closed_other', 'closed_paid', 'not_ready_chain', 'not_ready_rate', 'zero_total', 'unavailable', 'bad_link', 'finalizing', 'invoice_expired', 'seen', 'partial', 'waiting'] as $msg) {
    $texts = Module::texts();
    assertTrue(($texts[$msg] ?? '') !== '', 'Text for ' . $msg);
}
$rig->pay($a, Q_SATS, true);
$rig->poll(5);
$page = callPrivate(Page::class, 'view', 5, 'thekey', $rig->engine->pageView(5), Module::texts(), true);
assertTrue(str_contains($page, 'Payment confirmed') && !str_contains($page, $a) && str_contains($page, 'viewinvoice.php?id=5&amp;paymentsuccess=true'), 'Paid: no address, and the way to the invoice');
