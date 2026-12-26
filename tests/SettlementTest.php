<?php

declare(strict_types=1);

/**
 * From the address of an invoice to the payment in WHMCS, and every case in which a payment does not simply arrive.
 * The chain and WHMCS are fakes; the gateway code runs unchanged.
 */

// ---- Exact payment on time -----------------------------------------------------------------------------------
$rig = new Rig();
$a = $rig->open(1);
assertEquals(ADDRESS_0, $a, 'The first invoice gets m/0/0');
$tx = $rig->pay($a, Q_SATS);
$r = $rig->poll(1);
assertTrue($r['state'] === 'seen' && Whmcs::payments(1) === [] && Whmcs::status(1) === 'Unpaid', 'Unconfirmed payment: seen, nothing recorded, invoice unpaid');
assertEquals(['Payment detected'], Whmcs::gatewayLog(), 'The Gateway Log has the detected payment');
$rig->confirm($tx);
$r = $rig->poll(1);
assertTrue($r['state'] === 'paid' && Whmcs::status(1) === 'Paid', 'One confirmation: the invoice is paid');
assertEquals([['transid' => $tx . ':0', 'amountin' => 10.0]], Whmcs::payments(1), 'One payment with the transaction id and the invoice amount');
assertEquals(['Payment detected', 'Successful'], Whmcs::gatewayLog(), 'The Gateway Log has the payment');
$row = $rig->row(1);
assertTrue($row['state'] === 'paid' && (int) $row['credited'] === 1 && $row['pay_ref'] === $tx . ':0', 'The row is paid and keeps the transaction id');
for ($i = 0; $i < 3; $i++) {
    $rig->poll(1);
    $rig->cron(1900);
}
assertEquals(1, count(Whmcs::payments(1)), 'More polls and cron runs record nothing again');
$view = $rig->engine->pageView(1);
assertTrue($view['state'] === 'paid' && $view['address'] === null, 'The page of a paid invoice shows no address');

// ---- Cron alone, page closed ---------------------------------------------------------------------------------
$rig = new Rig();
$a = $rig->open(2);
$tx = $rig->pay($a, Q_SATS);
$rig->cron();
assertEquals('Unpaid', Whmcs::status(2), 'Cron: unconfirmed payment waits');
$rig->confirm($tx);
$rig->cron(300);
assertTrue(Whmcs::status(2) === 'Paid' && count(Whmcs::payments(2)) === 1, 'Cron: the invoice is paid with the page closed');

// ---- WHMCS fails while the payment is recorded ---------------------------------------------------------------
$rig = new Rig();
$a = $rig->open(3);
$rig->pay($a, Q_SATS, true);
Whmcs::$payFault = 'before';
$r = $rig->poll(3);
assertTrue($r['state'] === 'seen' && $r['delayed'] === true && Whmcs::payments(3) === [], 'WHMCS throws before the record: seen and delayed');
assertTrue((int) $rig->row(3)['credited'] === 0 && $rig->row(3)['pay_ref'] === null, 'The mark is taken back');
assertEquals(1, $rig->logged('WHMCS did not record the payment'), 'The Activity Log says it');
Whmcs::$payFault = '';
assertTrue($rig->poll(3)['state'] === 'paid' && count(Whmcs::payments(3)) === 1, 'The next check records it, once');

$rig = new Rig();
$a = $rig->open(4);
$rig->pay($a, Q_SATS, true);
Whmcs::$payFault = 'silent';
assertTrue($rig->poll(4)['delayed'] === true && Whmcs::status(4) === 'Unpaid', 'WHMCS records nothing and says nothing: not taken as paid');
Whmcs::$payFault = '';
assertEquals('paid', $rig->poll(4)['state'], 'The next check records it');

$rig = new Rig();
$a = $rig->open(5);
$rig->pay($a, Q_SATS, true);
Whmcs::$payFault = 'after';
assertTrue($rig->poll(5)['state'] === 'paid' && count(Whmcs::payments(5)) === 1, 'WHMCS throws after the record: paid, one payment');
assertEquals(1, $rig->logged('was recorded, but WHMCS reported an error: A provisioning module failed'), 'The error of WHMCS is in the Activity Log');

// ---- PHP stops between the mark and the record, or right after the record ------------------------------------
$rig = new Rig();
$a = $rig->open(6);
$tx = $rig->pay($a, Q_SATS, true);
$marked = [];
Whmcs::$onPay = static function (int $id) use ($rig, &$marked): void {
    $marked = [(int) $rig->row($id)['credited'], $rig->row($id)['pay_ref'], $rig->row($id)['state']];
};
$rig->poll(6, 61);
assertEquals([1, $tx . ':0', 'open'], $marked, 'The row carries the mark and the transaction id before WHMCS is asked to record');
$store = $rig->engine->store();
// As if PHP had stopped after the record: the row is still open with its mark.
$store->updateInvoiceRow((int) $rig->row(6)['id'], ['state' => 'open', 'paid_at' => null, 'next_check_at' => 0]);
$rig->cron();
assertTrue($rig->row(6)['state'] === 'paid' && count(Whmcs::payments(6)) === 1, 'Stopped after the record: the next check finds the payment and records nothing again');
assertEquals(1, $rig->logged('before all the tasks of a paid invoice were done'), 'The merchant is told to look at that invoice');

$rig = new Rig();
$a = $rig->open(7);
$tx = $rig->pay($a, Q_SATS, true);
$store = $rig->engine->store();
$rig->chain->failNext('history', 503, 1);
$store->updateInvoiceRow((int) $rig->row(7)['id'], ['credited' => 1, 'pay_ref' => $tx . ':0']);
$rig->cron();
assertTrue((int) $rig->row(7)['credited'] === 0 && Whmcs::payments(7) === [], 'Stopped before the record: the mark is taken back');
$rig->cron(400);
assertTrue($rig->row(7)['state'] === 'paid' && count(Whmcs::payments(7)) === 1, 'The payment is recorded by the next check');
assertEquals(0, $rig->logged('PHP stopped'), 'A payment that was not recorded before needs no such line');

// ---- The payment is in WHMCS already, also under another gateway name ----------------------------------------
$rig = new Rig();
$a = $rig->open(8);
$tx = $rig->pay($a, Q_SATS, true);
addInvoicePayment(8, $tx . ':0', 10.0, 0.0, 'banktransfer');
Whmcs::setInvoice(8, 'status', 'Unpaid');
Whmcs::setInvoice(8, 'total', 20.0);
$rig->poll(8);
assertEquals(1, count(Whmcs::payments(8)), 'A transaction id that WHMCS knows is never added again, whatever its gateway');

// ---- Two visitors at the same time ---------------------------------------------------------------------------
$rig = new Rig();
$a = $rig->open(9);
$rig->pay($a, Q_SATS, true);
$lock = callPrivate($rig->host, 'lockName', 'ord:9');
if (property_exists(\WHMCS\Database\Capsule::class, 'busy')) {
    \WHMCS\Database\Capsule::$busy[$lock] = true;
    $calls = count($rig->chain->log);
    $r = $rig->poll(9);
    assertTrue(count($rig->chain->log) === $calls && $r['retry_in'] === 5 && Whmcs::payments(9) === [], 'Another check holds the invoice: no call, no record, ask again in 5 seconds');
    \WHMCS\Database\Capsule::$busy = [];
    assertTrue($rig->poll(9)['state'] === 'paid' && \WHMCS\Database\Capsule::$locks === [], 'Then it is paid, and every lock is released');
}

// ---- Older payments and own spends never count ---------------------------------------------------------------
$rig = new Rig();
$rig->pay(ADDRESS_0, Q_SATS);
$a = $rig->open(10);
assertTrue($a !== ADDRESS_0, 'An address with an older payment is not given out');
$rig->chain->addTx([[$a, Q_SATS]], $rig->chain->tip - 10);
assertEquals('waiting', $rig->poll(10)['state'], 'A transaction mined before the address was issued is ignored');
$first = $rig->pay($a, 69_000_000, true);
$rig->poll(10);
$rig->chain->addTx([[$a, 50_000_000]], $rig->chain->tip, null, [[$first, 0]]);
assertEquals('0.69000000', $rig->poll(10)['received_bsv'], 'Change of a spend from the address is not a payment');

// ---- Split payment, top-up, tolerance ------------------------------------------------------------------------
$rig = new Rig();
$a = $rig->open(11);
$rig->pay($a, 69_000_000, true);
$r = $rig->poll(11);
assertTrue($r['state'] === 'partial' && $r['due_bsv'] === '0.02428572' && $r['uri'] === 'bitcoin:' . $a . '?sv&amount=0.02428572', 'Short payment in time: the page asks for the rest');
assertEquals([], Whmcs::payments(11), 'A part payment is not recorded');
$rig->pay($a, 2_428_572, true);
assertTrue($rig->poll(11)['state'] === 'paid' && Whmcs::payments(11)[0]['amountin'] === 10.0 && count(Whmcs::payments(11)) === 1, 'The rest completes it: one payment of the full amount');

$rig = new Rig(['underpaymentTolerance' => '1']);
$a = $rig->open(12);
$rig->pay($a, 71_000_000, true);
assertTrue($rig->poll(12)['state'] === 'paid' && Whmcs::status(12) === 'Paid', '99.4 percent is inside a tolerance of 1 percent: paid in full');

// ---- Paid over -----------------------------------------------------------------------------------------------
$rig = new Rig();
$a = $rig->open(13);
$rig->pay($a, 80_000_000, true);
$rig->poll(13);
assertTrue(Whmcs::status(13) === 'Paid' && Whmcs::payments(13)[0]['amountin'] === 10.0 && Whmcs::credit() === 0.0, 'Paid over: the invoice amount is recorded, no credit');
assertEquals(1, $rig->logged('Paid over: 8571428 satoshis (1.20 USD) more than due.'), 'The surplus is in the Activity Log');
assertTrue(in_array('Successful (paid over)', Whmcs::gatewayLog(), true), 'The Gateway Log says paid over');

// ---- Short at the deadline -----------------------------------------------------------------------------------
$rig = new Rig();
$a = $rig->open(14);
$tx = $rig->pay($a, 69_000_000, true);
$rig->poll(14);
$r = $rig->poll(14, 1200);
assertTrue($r['state'] === 'closed' && $r['msg'] === 'closed_short' && $r['address'] === null, 'Short when the price expires: the page closes and shows no address');
assertTrue(Whmcs::status(14) === 'Unpaid' && Whmcs::payments(14) === [], 'Nothing is recorded, the invoice stays unpaid');
assertEquals(1, $rig->logged('underpayment: received 0.69000000 BSV of 0.71428572 BSV expected to ' . $a . ' (tx ' . $tx . ')'), 'The Activity Log has the underpayment, once');
assertTrue(in_array('Paid partial', Whmcs::gatewayLog(), true), 'The Gateway Log says Paid partial');
$rig->cron(1900);
assertEquals(1, $rig->logged('underpayment'), 'The next cron run writes it only once');

// The rest arrives late: noted, never paid by itself
$rig->pay($a, 2_428_572, true);
$rig->cron(1900);
assertTrue($rig->row(14)['outcome'] === 'late' && Whmcs::status(14) === 'Unpaid', 'The late rest makes it Paid late; the invoice stays unpaid');
assertTrue($rig->logged('Paid late: the full payment arrived after the price expired.') >= 1, 'The Activity Log says Paid late');

// Pay Now again: a new address for the full balance, the old one stays watched
$r = $rig->press(14);
assertTrue($r['state'] === 'waiting' && $r['address'] !== $a && (int) $rig->row(14)['attempt'] === 2, 'Pay Now after a closed request gives a new address');
$rig->pay((string) $r['address'], Q_SATS, true);
assertTrue($rig->poll(14)['state'] === 'paid' && count(Whmcs::payments(14)) === 1, 'The new request is paid');

// ---- Late payment --------------------------------------------------------------------------------------------
$rig = new Rig();
$a = $rig->open(15);
$rig->cron(1000);
$rig->advance(2000);
$tx = $rig->pay($a, Q_SATS, true);
$rig->cron();
assertTrue($rig->row(15)['outcome'] === 'late' && Whmcs::status(15) === 'Unpaid' && Whmcs::payments(15) === [], 'A full payment after the price expired never pays the invoice');
$r = $rig->poll(15);
assertTrue($r['msg'] === 'closed_late' && $r['txid'] === $tx, 'The page says it with the transaction id');
assertTrue(in_array('Paid late', Whmcs::gatewayLog(), true), 'The Gateway Log says Paid late');

// A cron gap across the deadline: what the first check after it finds is on time
$rig = new Rig();
$a = $rig->open(16);
$rig->cron(600);
$rig->advance(600);
$rig->pay($a, Q_SATS, true);
$rig->cron();
assertEquals('Paid', Whmcs::status(16), 'Found by the first check after a 10-minute gap across the deadline: paid');

// ---- Not confirmed within the monitoring period --------------------------------------------------------------
$rig = new Rig();
$a = $rig->open(17);
$tx = $rig->pay($a, Q_SATS);
$rig->poll(17);
$rig->cron(86400 + 1000);
assertTrue($rig->row(17)['outcome'] === 'unconfirmed' && in_array('Invalid', Whmcs::gatewayLog(), true), '24 hours without a confirmation: Invalid');
$rig->confirm($tx);
$rig->cron(1900);
assertTrue(Whmcs::status(17) === 'Unpaid' && Whmcs::payments(17) === [], 'A block after that does not pay the invoice');
assertEquals('closed_unconfirmed', $rig->poll(17)['msg'], 'The page says that the payment was not confirmed in time');

// ---- A payment that drops ------------------------------------------------------------------------------------
$rig = new Rig();
$a = $rig->open(18);
$tx = $rig->pay($a, Q_SATS);
$rig->poll(18);
$rig->chain->txs[$tx]['dropped'] = true;
assertEquals('seen', $rig->poll(18)['state'], 'One answer without the payment does not hide it');
$rig->poll(18);
$r = $rig->poll(18);
assertTrue($r['state'] === 'waiting' && $r['dropped'] === true && $r['address'] === $a, 'Gone for 2 minutes: waiting again, with a line about it');
assertEquals(1, $rig->logged('transaction reverted or dropped: 0.71428572 BSV'), 'The Activity Log has it once');
$rig->chain->txs[$tx]['dropped'] = false;
assertEquals('seen', $rig->poll(18)['state'], 'It is back: seen again');

// Dropped, and the price runs out: Pay Now gives a new address, and the first payment still counts when it returns
$rig = new Rig();
$a = $rig->open(31);
$tx = $rig->pay($a, Q_SATS);
$rig->poll(31);
$rig->chain->txs[$tx]['dropped'] = true;
$rig->poll(31);
$rig->poll(31);
assertTrue($rig->press(31)['address'] === $a, 'While the price is valid, Pay Now keeps the address');
assertEquals('invoice_expired', $rig->poll(31, 1000)['msg'], 'The price ran out without the payment');
$r = $rig->press(31);
assertTrue($r['state'] === 'waiting' && $r['address'] !== $a, 'Pay Now gives a new address');
$rig->chain->txs[$tx]['dropped'] = false;
$rig->confirm($tx);
$rig->cron();
assertTrue(Whmcs::status(31) === 'Paid' && count(Whmcs::payments(31)) === 1, 'The first payment is back on the chain with its first time: the cron records it once');

// Two providers agree that a settled payment is gone: invalid, and valid again when it returns
$rig = new Rig();
$a = $rig->open(19);
$tx = $rig->pay($a, Q_SATS, true);
$rig->poll(19);
$rig->chain->txs[$tx]['dropped'] = true;
for ($i = 0; $i < 4; $i++) {
    $rig->cron(1900);
}
assertTrue(Whmcs::status(19) === 'Paid' && count(Whmcs::payments(19)) === 1, 'A settled payment that disappears: WHMCS is not changed');

// ---- The price -----------------------------------------------------------------------------------------------
$rig = new Rig();
$a = $rig->open(20);
assertEquals(Q_SATS, (int) $rig->row(20)['quote_sats'], 'The amount is rounded up to the next satoshi');
$r = $rig->poll(20, 1260);
assertTrue($r['state'] === 'expired' && $r['can_requote'] === true && $r['address'] === null, 'After 15 minutes without a payment: expired, a new price is offered');
$rig->setRate(15.0);
$r = $rig->poll(20, 1, 'requote');
assertTrue($r['state'] === 'waiting' && $r['quote_bsv'] === '0.66666667' && $r['address'] === $a, 'The new price keeps the address');
$rig->pay($a, 10_000_000, true);
$rig->poll(20);
$rig->setRate(20.0);
$rig->poll(20, 2000, 'requote');
$rig->engine->pageView(20);
assertEquals(66_666_667, (int) $rig->row(20)['quote_sats'], 'No new price once a payment was seen');

$rig = new Rig();
$a = $rig->open(21);
Whmcs::setInvoice(21, 'total', 20.0);
$r = $rig->press(21);
assertTrue($r['address'] === $a && (float) $rig->row(21)['quote_fiat'] === 20.0 && (float) $rig->row(21)['order_fiat'] === 20.0, 'A changed invoice total gives a new amount on the next page load');

// ---- The rate service does not answer ------------------------------------------------------------------------
$rig = new Rig();
$rig->chain->rates = [];
Whmcs::invoice(22);
assertTrue($rig->press(22)['msg'] === 'not_ready_rate' && Whmcs::status(22) === 'Unpaid', 'No price: the page says so and shows no address');
$rig->chain->rates = ['USD' => 14.0];
assertEquals('waiting', $rig->poll(22, 61)['state'], 'With a price it goes on');

$rig = new Rig();
$rig->chain->failNext('history', 503, 20);
Whmcs::invoice(23);
assertEquals('not_ready_chain', $rig->press(23)['msg'], 'No chain data: no address is shown');
$rig->chain->fail = [];
$r = $rig->poll(23, 400);
assertTrue($r['state'] === 'waiting' && $r['address'] !== null, 'The open page goes on by itself when the data is back');
assertEquals(['stale' => true], $rig->poll(999, 1, 'requote'), 'No new price for an invoice without a payment request');

// ---- Convert To For Processing, client currency, currency without decimals -----------------------------------
$rig = new Rig();
$a = $rig->open(24, 9.0, 2);
$row = $rig->row(24);
assertTrue($row['quote_currency'] === 'EUR' && $row['order_currency'] === 'EUR' && (int) $row['quote_sats'] === Q_SATS, 'An invoice in EUR is priced in EUR');
$rig->pay($a, Q_SATS, true);
$rig->poll(24);
assertEquals(9.0, Whmcs::payments(24)[0]['amountin'], 'It is recorded in EUR');

$rig = new Rig(['convertto' => '1']);
$a = $rig->open(25, 9.0, 2);
$row = $rig->row(25);
assertTrue($row['quote_currency'] === 'USD' && (float) $row['quote_fiat'] === 10.0 && $row['order_currency'] === 'EUR' && (float) $row['order_fiat'] === 9.0, 'Convert To: priced in USD at the rate of WHMCS');
$rig->pay($a, Q_SATS, true);
$rig->poll(25);
assertTrue(Whmcs::status(25) === 'Paid' && Whmcs::payments(25)[0]['amountin'] === 9.0, 'It is recorded in the currency of the invoice');

$rig = new Rig();
$rig->open(26, 1500.0, 3);
$view = $rig->engine->pageView(26);
assertTrue($view['fiat_total'] === '1500' && $view['currency'] === 'JPY', 'JPY shows no decimals');

// ---- An invoice with a part payment made another way ---------------------------------------------------------
$rig = new Rig();
Whmcs::invoice(27, 25.0);
addInvoicePayment(27, 'CHEQUE-1', 15.0, 0.0, 'mailin');
$a = (string) $rig->press(27)['address'];
assertEquals(Q_SATS, (int) $rig->row(27)['quote_sats'], 'Only the balance is asked for');
$rig->pay($a, Q_SATS, true);
$rig->poll(27);
assertTrue(Whmcs::status(27) === 'Paid' && Whmcs::payments(27)[1]['amountin'] === 10.0, 'The balance is recorded and the invoice is paid');

// The total grew after the price was set: the payment is recorded, the rest can be paid with a new request
$rig = new Rig();
$a = $rig->open(28);
$rig->pay($a, Q_SATS, true);
Whmcs::setInvoice(28, 'total', 30.0);
$rig->poll(28);
assertTrue(Whmcs::status(28) === 'Unpaid' && Whmcs::balance(28) === 20.0 && $rig->row(28)['state'] === 'paid', 'The total grew: the payment is recorded, a balance is left');
$r = $rig->press(28);
assertTrue($r['state'] === 'waiting' && $r['address'] !== $a && $r['fiat_total'] === '20.00', 'Pay Now asks for the rest at a new address');
$rig->pay((string) $r['address'], (int) $rig->row(28)['quote_sats'], true);
$rig->poll(28);
assertTrue(Whmcs::status(28) === 'Paid' && count(Whmcs::payments(28)) === 2, 'Both payments are on the invoice');

// ---- More money after the invoice was paid -------------------------------------------------------------------
$rig = new Rig();
$a = $rig->open(29);
$rig->pay($a, Q_SATS, true);
$rig->poll(29);
$second = $rig->pay($a, 35_714_286);
$rig->cron(1900);
assertEquals(1, count(Whmcs::payments(29)), 'A second payment waits for its confirmation');
$rig->confirm($second);
$rig->cron(1900);
$rig->cron(1900);
assertEquals([$second . ':0', 5.0], array_values(Whmcs::payments(29)[1] ?? []), 'Then it is recorded once at its value');
assertTrue(count(Whmcs::payments(29)) === 2 && Whmcs::credit() === 5.0, 'The client has it as credit');
assertEquals(1, $rig->logged('Another Bitcoin SV (BSV) payment arrived'), 'The Activity Log says it once');

$rig = new Rig();
$a = $rig->open(30);
$rig->pay($a, Q_SATS, true);
$rig->poll(30);
$rig->pay($a, 1000, true);
$rig->cron(1900);
assertTrue(count(Whmcs::payments(30)) === 1 && Whmcs::credit() === 0.0, 'Money worth less than 0.01 is never recorded: WHMCS reads an amount of 0 as the full balance');

// ---- Invoice paid another way, cancelled, refunded, deleted --------------------------------------------------
$rig = new Rig();
$a = $rig->open(31);
addInvoicePayment(31, 'CARD-1', 10.0, 0.0, 'card');
$rig->pay($a, Q_SATS, true);
$r = $rig->poll(31);
assertTrue($r['msg'] === 'closed_paid' && count(Whmcs::payments(31)) === 1 && $rig->logged('was not recorded, because the invoice is already paid') === 1, 'Paid another way: the BSV payment is not recorded and staff can see it');

foreach (['Cancelled', 'Refunded', 'Draft', 'Collections', 'Payment Pending'] as $i => $status) {
    $rig = new Rig();
    $id = 32 + $i;
    $a = $rig->open($id);
    $rig->pay($a, Q_SATS, true);
    Whmcs::setInvoice($id, 'status', $status);
    $r = $rig->poll($id);
    assertTrue($r['state'] === 'closed' && Whmcs::payments($id) === [] && $rig->logged('arrived while the invoice is "' . $status . '"') === 1, $status . ' invoice: the payment is not recorded and staff can see it');
    Whmcs::setInvoice($id, 'status', 'Unpaid');
    $rig->advance(61);
    $rig->press($id);
    assertTrue(Whmcs::status($id) === 'Paid' && count(Whmcs::payments($id)) === 1, $status . ' invoice set back to Unpaid: the payment counts when the page is opened');
}

$rig = new Rig();
$a = $rig->open(40);
\WHMCS\Database\Capsule::connection()->statement('DELETE FROM `tblinvoices` WHERE `id` = 40');
$rig->pay($a, Q_SATS, true);
$rig->cron();
assertTrue($rig->row(40)['state'] === 'review' && $rig->logged('arrived while the invoice is "deleted"') === 1, 'Deleted invoice: noted for staff');

$rig = new Rig();
$a = $rig->open(41);
Whmcs::setInvoice(41, 'status', 'Cancelled');
$rig->cron();
assertEquals('closed', $rig->row(41)['state'], 'Cancelled without a payment: closed');

// ---- Invoices this gateway never touches ---------------------------------------------------------------------
$rig = new Rig();
Whmcs::invoice(42, 0.0);
assertTrue($rig->press(42)['address'] === null && $rig->row(42) === null, 'A total of 0 gets no address');
Whmcs::invoice(43, 10.0, 1, 'mailin');
assertTrue($rig->press(43)['address'] === null && $rig->row(43) === null, 'Another payment method: no address');
assertTrue($rig->press(99)['address'] === null, 'An invoice that does not exist: no address');

// The client changes the payment method after the address was shown, then pays it
$a = $rig->open(44);
Whmcs::setInvoice(44, 'paymentmethod', 'mailin');
$rig->pay($a, Q_SATS, true);
$rig->cron();
assertEquals('Paid', Whmcs::status(44), 'A payment to an address that was given out still counts');

// ---- WHMCS cannot read an invoice: nothing is decided, the others go on --------------------------------------
$rig = new Rig();
$a = $rig->open(45);
$rig->pay($a, Q_SATS, true);
Whmcs::$apiFails = true;
$rig->cron();
assertTrue($rig->row(45)['state'] === 'open' && Whmcs::payments(45) === [], 'GetInvoice fails: the row stays open');
Whmcs::$apiFails = false;
$rig->cron();
assertEquals('Paid', Whmcs::status(45), 'It is paid on the next run');

// ---- Currency of the client changed after the price ----------------------------------------------------------
$rig = new Rig();
$a = $rig->open(46);
$rig->pay($a, Q_SATS, true);
\WHMCS\Database\Capsule::connection()->statement('UPDATE `tblclients` SET `currency` = 2 WHERE `id` = 1');
$rig->poll(46);
assertTrue(Whmcs::payments(46) === [] && $rig->logged('The currency of the invoice changed after the payment was requested') === 1, 'The client got another currency: no payment in the wrong currency, staff can see it');

// ---- Policy Speed, test mode, changed key --------------------------------------------------------------------
foreach (['SPEED_LOWMEDIUM' => 2, 'SPEED_LOW' => 6] as $speed => $needed) {
    $rig = new Rig(['policySpeed' => $speed]);
    $a = $rig->open(47);
    $tx = $rig->pay($a, Q_SATS);
    $rig->confirm($tx, $needed - 1);
    assertTrue($rig->poll(47)['state'] === 'seen' && Whmcs::status(47) === 'Unpaid', $speed . ': ' . ($needed - 1) . ' confirmations are not enough');
    $rig->blocks(1);
    assertTrue($rig->poll(47)['state'] === 'paid' && Whmcs::status(47) === 'Paid', $speed . ': paid at ' . $needed);
}

$rig = new Rig(['tpub' => TEST_TPUB, 'testMode' => 'on']);
Whmcs::invoice(48);
$r = $rig->press(48);
assertTrue($r['address'] === 'mrSeAixYDXL17YZm6VEcxn9REZ6jK8DDgL' && $rig->chain->count('/v1/bsv/test/') > 0 && $rig->chain->count('/v1/bsv/main/') === 0, 'Test Mode uses the tpub and the test network');

$rig = new Rig();
$a = $rig->open(49);
$rig->configure(['xpub' => OTHER_XPUB]);
$r = $rig->press(49);
assertTrue($r['address'] !== $a && $r['address'] !== null, 'A new xpub: an invoice without a payment gets an address of the new wallet');
$rig->configure(['xpub' => TEST_XPUB]);
$b = $rig->open(50);
$rig->pay($b, Q_SATS);
$rig->poll(50);
$rig->configure(['xpub' => OTHER_XPUB]);
assertEquals($b, (string) ($rig->press(50)['address']), 'An invoice with a payment on its way keeps its address');

// ---- One transaction that pays two invoices ------------------------------------------------------------------
$rig = new Rig();
$a = $rig->open(51);
$b = $rig->open(52);
$tx = $rig->chain->addTx([[$a, Q_SATS], [$b, Q_SATS]]);
$rig->confirm($tx);
$rig->cron();
assertTrue(Whmcs::payments(51)[0]['transid'] === $tx . ':0' && Whmcs::payments(52)[0]['transid'] === $tx . ':1', 'One transaction for two invoices: each has its own id');

// ---- Many open invoices in one cron run ----------------------------------------------------------------------
$rig = new Rig();
$addresses = [];
for ($i = 100; $i < 145; $i++) {
    $addresses[$i] = $rig->open($i);
}
assertEquals(45, count(array_unique($addresses)), 'Every invoice has its own address');
foreach ($addresses as $address) {
    $tx = $rig->chain->addTx([[$address, Q_SATS]], $rig->chain->tip + 1);
}
$rig->blocks(1);
$before = $rig->chain->count('/addresses/history/all');
$rig->cron();
assertEquals(3, $rig->chain->count('/addresses/history/all') - $before, '45 addresses take 3 calls of 20');
for ($i = 0; $i < 3; $i++) {
    $rig->cron();
}
$paid = count(array_filter(array_keys($addresses), static fn (int $id): bool => Whmcs::status($id) === 'Paid' && count(Whmcs::payments($id)) === 1));
assertEquals(45, $paid, 'All 45 are paid, each once');

// ---- An address without a payment is watched for 24 hours ----------------------------------------------------
$rig = new Rig();
$rig->open(60);
$rig->cron(7200);
assertEquals('open', $rig->row(60)['state'], 'Two hours after the price expired it is still watched');
$rig->cron(23 * 3600);
$calls = $rig->chain->count('/addresses/history/all');
$rig->cron(400);
assertTrue($rig->row(60)['state'] === 'expired' && $rig->chain->count('/addresses/history/all') === $calls, 'After 24 hours the cron leaves it alone');
assertEquals('waiting', $rig->press(60)['state'], 'Pay Now opens it again with a new price');

// ---- The cron did not run for a day --------------------------------------------------------------------------
$rig = new Rig();
$a = $rig->open(41);
$rig->advance(5);
$rig->pay($a, Q_SATS, true);
$rig->cron(25 * 3600);
assertTrue(Whmcs::status(41) === 'Paid' && count(Whmcs::payments(41)) === 1, 'Paid in time, first check 25 hours later: paid');

$rig = new Rig();
$a = $rig->open(42);
$rig->cron(10 * 3600);
$rig->advance(3600);
$rig->pay($a, Q_SATS, true);
$rig->cron(24 * 3600);
assertTrue(Whmcs::status(42) === 'Unpaid' && $rig->row(42)['outcome'] === 'late' && in_array('Paid late', Whmcs::gatewayLog(), true), 'A cron that runs once a day still notes a late payment');

$rig = new Rig();
$rig->open(43);
$rig->cron(25 * 3600);
assertEquals('open', $rig->row(43)['state'], 'Nothing paid: one last check after the 24 hours');
$rig->cron();
assertEquals('expired', $rig->row(43)['state'], 'Then the address is left alone');
$calls = count($rig->chain->log);
$rig->cron(3600);
assertEquals($calls, count($rig->chain->log), 'It costs no more requests');

// ---- WHMCS takes minutes to record another invoice of the same pass ------------------------------------------
$rig = new Rig();
$a1 = $rig->open(44);
$rig->advance(100);
$a2 = $rig->open(45);
$rig->advance(700);
$rig->pay($a1, Q_SATS, true);
$rig->advance(80);
Whmcs::$onPay = static function (int $id) use ($rig, $a2): void {
    if ($id === 44) {
        $rig->advance(30);
        $rig->pay($a2, Q_SATS, true);
        $rig->advance(150);
    }
};
$rig->cron(2);
assertTrue(Whmcs::status(44) === 'Paid' && Whmcs::status(45) === 'Unpaid', 'The second invoice was read before its payment arrived');
$rig->cron();
assertTrue(Whmcs::status(45) === 'Paid' && count(Whmcs::payments(45)) === 1, 'Its payment came in time, so it is paid on the next pass');

// ---- More money for an invoice that was closed after a first payment -----------------------------------------
$rig = new Rig();
$a = $rig->open(46);
$rig->pay($a, 20_000_000, true);
$rig->poll(46);
Whmcs::setInvoice(46, 'status', 'Cancelled');
$rig->cron();
assertEquals(1, $rig->logged('0.20000000 BSV'), 'A part payment, then the invoice is cancelled: noted');
$rig->pay($a, Q_SATS - 20_000_000, true);
$rig->cron(1900);
$rig->cron(1900);
assertEquals(1, $rig->logged('0.51428572 BSV'), 'The rest arrives after that: noted once too');
assertTrue(Whmcs::payments(46) === [] && Whmcs::status(46) === 'Cancelled', 'Nothing is recorded on a cancelled invoice');
$rig->host->query('UPDATE mod_bitcoinsv_output SET noted = 0 WHERE sats = 20000000');
$rig->cron(1900);
$rig->cron(1900);
assertEquals(2, $rig->logged('0.20000000 BSV'), 'A note that PHP could not write any more is written by the next watch pass, once');

$rig = new Rig();
$a = $rig->open(47);
$rig->pay($a, 20_000_000, true);
$rig->poll(47);
Whmcs::setInvoice(47, 'status', 'Cancelled');
$rig->cron();
Whmcs::setInvoice(47, 'status', 'Unpaid');
$rig->pay($a, Q_SATS - 20_000_000, true);
$rig->cron(400);
$rig->cron(1900);
$rig->cron();
assertTrue(Whmcs::status(47) === 'Paid' && count(Whmcs::payments(47)) === 1, 'Set back to Unpaid, and the rest arrived in time: the cron judges both parts and the invoice is paid');

// ---- PHP stops, or a service fails, at a bad moment ----------------------------------------------------------
$rig = new Rig();
$a = $rig->open(51);
$tx = $rig->pay($a, Q_SATS, true);
$rig->chain->failNext('history', 503, 1);
// As if PHP had stopped between the mark of the row and the marks of its payments.
$rig->engine->store()->updateInvoiceRow((int) $rig->row(51)['id'], ['credited' => 1, 'pay_ref' => $tx . ':0']);
Whmcs::setInvoice(51, 'status', 'Cancelled');
$rig->cron();
$rig->cron(400);
assertTrue(Whmcs::payments(51) === [] && $rig->logged($tx) === 1, 'Stopped between two marks, then the invoice is cancelled: the payment is noted');

$rig = new Rig();
$a = $rig->open(52);
$rig->pay($a, 20_000_000, true);
$rig->poll(52);
$rig->cron(1000);
assertEquals('short', $rig->row(52)['outcome'], 'A part payment, and the price ran out');
$two = new Rig();
$b = $two->open(56);
$first = $two->pay($b, 20_000_000, true);
$second = $two->pay($b, 10_000_000, true);
$two->poll(56);
$two->cron(1000);
assertTrue($two->row(56)['outcome'] === 'short' && $two->logged($first) === 1 && $two->logged($second) === 1, 'Two part payments: the note names both transactions');
$rig = new Rig();
$a = $rig->open(52);
$rig->pay($a, 20_000_000, true);
$rig->poll(52);
$rig->cron(1000);
$tx = $rig->pay($a, 10_000_000, true);
$rig->cron(1900);
assertEquals(1, $rig->logged($tx), 'More money after that: noted');
$rig->host->query('UPDATE mod_bitcoinsv_output SET noted = 0 WHERE sats = 10000000');
$rig->cron(1900);
$rig->cron(1900);
assertEquals(2, $rig->logged($tx), 'Stopped before that note: the next watch pass writes it, once');
assertEquals(1, $rig->logged('0.20000000 BSV of'), 'The part payment itself is not noted again');

$rig = new Rig();
$a = $rig->open(53);
$tx = $rig->pay($a, Q_SATS);
$rig->poll(53);
$rig->chain->txs[$tx]['dropped'] = true;
$rig->poll(53);
$rig->poll(53);
Whmcs::setInvoice(53, 'status', 'Cancelled');
$rig->cron();
assertEquals('closed', $rig->row(53)['state'], 'A dropped payment, then the invoice is cancelled');
$before = $rig->logged($tx);
$rig->chain->txs[$tx]['dropped'] = false;
$rig->confirm($tx);
$rig->cron(1900);
$rig->cron(1900);
assertTrue($rig->logged($tx) === $before + 1 && Whmcs::payments(53) === [], 'The dropped payment is back on the chain: noted once');

$rig = new Rig();
$a = $rig->open(54);
$tx = $rig->pay($a, Q_SATS);
$rig->poll(54);
$rig->confirm($tx);
$rig->chain->failNext('history', 503, 6);
$rig->poll(54, 86400 + 1000);
assertTrue($rig->row(54)['state'] === 'open' && !in_array('Invalid', Whmcs::gatewayLog(), true), 'No data service answers after 24 hours: nothing is decided');
$rig->chain->fail = [];
$rig->cron(400);
assertTrue(Whmcs::status(54) === 'Paid' && count(Whmcs::payments(54)) === 1, 'The next answer shows the confirmation: paid');

$rig = new Rig();
$a = $rig->open(55);
$rig->pay($a, Q_SATS, true);
$rig->poll(55);
$row = $rig->row(55);
callPrivate($rig->engine, 'afterWatch', $row, null, null);
assertEquals((int) $row['last_check_ok_at'], (int) $rig->row(55)['last_check_ok_at'], 'An answer that is not complete does not count as a check');

// ---- More bad moments ----------------------------------------------------------------------------------------
$rig = new Rig();
$a = $rig->open(61);
$tx = $rig->pay($a, 2 * Q_SATS, true);
$rig->poll(61);
Whmcs::rows('SELECT 1 AS `a`');
$rig->host->query('DELETE FROM `tblactivitylog`');
$rig->engine->store()->updateInvoiceRow((int) $rig->row(61)['id'], ['state' => 'open', 'paid_at' => null, 'next_check_at' => 0]);
$rig->cron();
assertTrue($rig->logged('before all the tasks of a paid invoice') === 1 && $rig->logged('Paid over: 71428572 satoshis') === 1, 'Stopped after the record of too much money: the note also names the surplus');

$rig = new Rig();
$a = $rig->open(62);
$rig->pay($a, Q_SATS, true);
$rig->poll(62);
$rig->blocks(8);
$rig->cron(1900);
$rig->pay($a, Q_SATS, true);
$rig->blocks(8);
Whmcs::$payFault = 'before';
$rig->cron(86400 + 1200);
Whmcs::$payFault = '';
$rig->cron(1900);
assertEquals(2, count(Whmcs::payments(62)), 'WHMCS fails to record in the last pass of the watch: the next pass tries again');
$calls = count($rig->chain->log);
$rig->cron(1900);
$rig->cron(1900);
assertEquals($calls, count($rig->chain->log), 'After that the watch is over');

$rig = new Rig();
$a = $rig->open(63);
$rig->cron(86400 + 1200);
$row = $rig->row(63);
$rig->engine->store()->updateInvoiceRow((int) $row['id'], ['state' => 'expired']);
$row = callPrivate($rig->engine, 'ensureQuote', $row, (new BsvData\Gateway\Whmcs\WhmcsPlatform($rig->host))->order(63), true);
assertEquals('open', $row['state'], 'An address that gets a new price is watched, also when the cron retired it a moment ago');

$rig = new Rig();
$a = $rig->open(64);
$rig->pay($a, Q_SATS, true);
$second = $rig->pay($a, Q_SATS);
Whmcs::setInvoice(64, 'status', 'Cancelled');
$rig->cron();
Whmcs::setInvoice(64, 'status', 'Unpaid');
$rig->cron(1900);
$rig->cron();
$rig->confirm($second);
$rig->cron(1900);
assertTrue(count(Whmcs::payments(64)) === 2 && Whmcs::status(64) === 'Paid', 'Cancelled and set back: both payments are judged again, the second is recorded too');

$rig = new Rig();
$a1 = $rig->open(65);
$a2 = $rig->open(66);
$rig->pay($a1, Q_SATS, true);
$rig->poll(65);
$rig->pay($a2, Q_SATS, true);
$rig->poll(66);
$rig->pay($a1, Q_SATS, true);
$stray = $rig->pay($a2, Q_SATS, true);
Whmcs::$onPay = static function (int $id): void {
    if ($id === 65) {
        Whmcs::setInvoice(66, 'status', 'Refunded');
    }
};
$rig->cron(1900);
assertTrue(count(Whmcs::payments(65)) === 2 && count(Whmcs::payments(66)) === 1 && $rig->logged($stray) === 1, 'Refunded while the pass records another invoice: later money is noted, not recorded');

$rig = new Rig();
$a = $rig->open(67);
$rig->pay($a, Q_SATS, true);
$rig->poll(67);
$stray = $rig->pay($a, Q_SATS, true);
$rig->cron(1900);
$rig->host->query('UPDATE mod_bitcoinsv_output SET noted = 0 WHERE counted = 0');
$rig->host->query('DELETE FROM `tblactivitylog`');
Whmcs::setInvoice(67, 'status', 'Cancelled');
$rig->cron(1900);
assertTrue($rig->logged('It was not marked paid') === 0 && $rig->logged($stray . ':0 was recorded') === 1 && count(Whmcs::payments(67)) === 2, 'Stopped after WHMCS recorded a second payment, then cancelled: the note does not say that it is missing');

$rig = new Rig();
$a = $rig->open(68);
$tx = $rig->chain->addTx([[$a, 35_714_286], [$a, 35_714_286]]);
$rig->confirm($tx);
// As if PHP had stopped between the two outputs.
$rig->engine->store()->insertOutputs([['bsv_invoice_id' => (int) $rig->row(68)['id'], 'txid' => $tx, 'vout' => 0, 'sats' => 35_714_286, 'first_seen_at' => $rig->host->time, 'prev_check_at' => $rig->host->time - 1,
    'last_seen_at' => $rig->host->time, 'present' => 1, 'height' => null, 'block_time' => null, 'created_at' => '2027-01-01 00:00:00', 'updated_at' => '2027-01-01 00:00:00']]);
$rig->cron();
$rig->cron();
assertTrue(count($rig->outputs(68)) === 2 && Whmcs::status(68) === 'Paid', 'Two outputs in one transaction, one stored before a stop: the other one is found');

$rig = new Rig(['policySpeed' => 'SPEED_LOWMEDIUM']);
$a = $rig->open(69);
$tx = $rig->pay($a, Q_SATS);
$rig->poll(69);
$rig->confirm($tx, 150);
$rig->chain->failNext('chain', 503, 6);
$rig->cron(86400 + 1000);
assertEquals('open', $rig->row(69)['state'], 'The chain height is not known after 24 hours: nothing is decided');
$rig->chain->fail = [];
$rig->cron(400);
assertEquals('Paid', Whmcs::status(69), 'With the height the payment has its confirmations: paid');

$rig = new Rig();
$a = $rig->open(70);
$tx = $rig->pay($a, Q_SATS);
$rig->poll(70);
$rig->confirm($tx);
$rig->chain->failNext('txs', 404, 6);
$rig->cron(86400 + 1000);
assertEquals('open', $rig->row(70)['state'], 'The history names a block but the transaction cannot be read: nothing is decided');
$rig->chain->fail = [];
$rig->cron(400);
assertEquals('Paid', Whmcs::status(70), 'It can be read again: paid');

$rig = new Rig();
$a = $rig->open(71);
$rig->pay($a, 40_000_000, true);
$tx = $rig->pay($a, Q_SATS - 40_000_000);
$rig->poll(71);
$rig->chain->txs[$tx]['dropped'] = true;
$rig->poll(71, 700);
$rig->poll(71, 150);
$rig->cron(200);
assertEquals('short', $rig->row(71)['outcome'] ?? '', 'One of two part payments is gone when the price runs out: short');
$rig->chain->txs[$tx]['dropped'] = false;
$rig->confirm($tx);
$rig->cron(1900);
$rig->cron();
assertTrue(Whmcs::status(71) === 'Paid' && count(Whmcs::payments(71)) === 1 && $rig->logged('Paid late') === 0, 'It is back, and both were made in time: paid, not late');

$rig = new Rig();
Whmcs::invoice(72);
$rig->chain->failNext('chain', 503, 6);
$rig->press(72);
Whmcs::setInvoice(72, 'status', 'Cancelled');
$rig->poll(72, 400);
$rig->chain->fail = [];
Whmcs::setInvoice(72, 'status', 'Unpaid');
$rig->chain->rates = [];
$rig->press(72);
assertTrue($rig->row(72)['issued_at'] !== null, 'An address that was never ready is read again when the invoice can be paid again');

// ---- The log of WHMCS cannot be written for a moment ---------------------------------------------------------
/** The next $n lines for a log of WHMCS fail. */
function failLogs(int $n): void
{
    Whmcs::$onLog = static function () use (&$n): void {
        if ($n-- > 0) {
            throw new RuntimeException('Test failure of a log');
        }
    };
}

$rig = new Rig();
$a = $rig->open(81);
$tx = $rig->pay($a, 20_000_000, true);
$rig->poll(81);
failLogs(1);
$rig->cron(1000);
assertTrue($rig->logged($tx) === 0 && $rig->row(81)['state'] === 'open', 'The note of a part payment cannot be written: the payment is not put aside');
$rig->cron(400);
assertTrue($rig->logged($tx) === 1 && $rig->row(81)['outcome'] === 'short', 'The next check writes it');

$rig = new Rig();
$a = $rig->open(82);
$rig->pay($a, 2 * Q_SATS, true);
failLogs(1);
$view = $rig->poll(82);
assertTrue(count(Whmcs::payments(82)) === 1 && $view['state'] === 'seen' && $view['msg'] === 'finalizing', 'Paid with a surplus, and the note fails: recorded, and the page says that it is finalizing');
failLogs(1);
$rig->cron(400);
assertTrue($rig->row(82)['state'] === 'open' && $rig->logged('Paid over') === 0, 'The note fails once more: nothing else happens to the payment');
$rig->cron(400);
assertTrue($rig->row(82)['state'] === 'paid' && $rig->logged('Paid over: 71428572 satoshis') === 1 && count(Whmcs::payments(82)) === 1, 'The third time it is written: the surplus is told and nothing is recorded twice');

$rig = new Rig();
$a = $rig->open(83);
$rig->pay($a, Q_SATS, true);
$rig->poll(83);
Whmcs::setInvoice(83, 'status', 'Unpaid');
Whmcs::setInvoice(83, 'total', 15.0);
$tx = $rig->pay($a, intdiv(Q_SATS, 2), true);
failLogs(1);
$rig->cron(1900);
$rig->cron(1900);
assertTrue(count(Whmcs::payments(83)) === 2 && $rig->logged($tx) === 1 && $rig->logged('credit') === 0, 'A second payment is recorded but its note fails: told on the next pass, without a wrong word about credit');

$rig = new Rig();
$a = $rig->open(84);
$tx = $rig->pay($a, Q_SATS);
$rig->poll(84);
$rig->chain->txs[$tx]['dropped'] = true;
$rig->poll(84);
failLogs(1);
$rig->poll(84, 130);
assertEquals(0, $rig->logged('reverted or dropped'), 'The note of a dropped payment fails');
$rig->poll(84);
assertEquals(1, $rig->logged('reverted or dropped'), 'The next check writes it, once');
$rig->poll(84);
assertEquals(1, $rig->logged('reverted or dropped'), 'And not again');

$rig = new Rig();
$a = $rig->open(85);
$tx = $rig->pay($a, Q_SATS, true);
Whmcs::setInvoice(85, 'status', 'Cancelled');
failLogs(1);
$rig->cron();
$rig->cron(1900);
$rig->cron(1900);
assertEquals(1, $rig->logged($tx), 'Money for a cancelled invoice, and the note fails: written on the next pass, once');
Whmcs::$onLog = null;

// ---- Very many payments to one address -----------------------------------------------------------------------
$rig = new Rig();
$a = $rig->open(86);
for ($i = 0; $i < 25; $i++) {
    $rig->pay($a, 1_000_000, true);
}
$rig->cron();
$rig->cron();
$rig->cron();
$rig->cron(1000);
$rig->cron(1900);
$lines = array_values(array_filter(Whmcs::activityLog(), static fn (string $l): bool => str_contains($l, 'underpayment')));
assertTrue(count($rig->outputs(86)) === 25 && count($lines) === 1 && str_contains($lines[0], 'received 0.25000000 BSV') && str_contains($lines[0], ' and 5 more)'), '25 part payments: one note with the total, 20 transactions and how many more there are');
$rig = new Rig();
$a = $rig->open(87);
for ($i = 0; $i < 30; $i++) {
    $rig->pay($a, 3_000_000, true);
}
$rig->cron();
$rig->cron();
$rig->cron();
$log = implode("\n", Whmcs::rows('SELECT `data` FROM `tblgatewaylog`') === [] ? [] : array_column(Whmcs::rows('SELECT `data` FROM `tblgatewaylog`'), 'data'));
assertTrue(Whmcs::status(87) === 'Paid' && count(Whmcs::payments(87)) === 1 && preg_match('/; and \d+ more/', $log) === 1, '30 payments that reach the amount: paid once, and the note says how many more there are');

// ---- A block is replaced: a payment leaves the chain ---------------------------------------------------------
/** The other data services know no transaction, so a payment that is not listed any more is really gone. */
class DenyHost extends TestHost
{
    public function http(string $method, string $url, ?array $json, int $timeout, int $maxDuration): array
    {
        return str_contains($url, 'whatsonchain.com') || str_contains($url, 'coingecko.com')
            ? parent::http($method, $url, $json, $timeout, $maxDuration)
            : ['status' => 404, 'body' => '', 'headers' => []];
    }
}

/** @param array<string, string> $settings */
function denyRig(array $settings = []): Rig
{
    $rig = new Rig($settings);
    $host = new DenyHost($rig->chain);
    $host->time = $rig->host->time;
    $rig->host = $host;
    (new ReflectionProperty(BsvData\Gateway\Whmcs\Module::class, 'host'))->setValue(null, $host);
    $rig->configure($settings + ['xpub' => TEST_XPUB]);

    return $rig;
}

foreach (['SPEED_LOWMEDIUM', 'SPEED_LOW'] as $n => $speed) {
    $id = 101 + $n;
    $rig = denyRig(['policySpeed' => $speed]);
    $a = $rig->open($id);
    $tx = $rig->pay($a, Q_SATS, true);
    $rig->poll($id);
    $rig->chain->txs[$tx]['dropped'] = true;
    $rig->blocks(8);
    $rig->poll($id);
    assertTrue(Whmcs::status($id) === 'Unpaid' && Whmcs::payments($id) === [], $speed . ': a payment with one confirmation leaves the chain and new blocks come in: they do not count for it');
    failLogs(3);
    $rig->poll($id, 130);
    $rig->blocks(8);
    $rig->poll($id);
    assertTrue(Whmcs::payments($id) === [], $speed . ': also not while its note cannot be written');
    failLogs(0);
    $rig->poll($id);
    $rig->poll($id);
    assertTrue(Whmcs::payments($id) === [] && $rig->logged('reverted or dropped') === 1, $speed . ': the note is written later, once');
    $rig->chain->txs[$tx]['dropped'] = false;
    $rig->confirm($tx, 6);
    $rig->poll($id);
    $rig->poll($id);
    assertEquals('Paid', Whmcs::status($id), $speed . ': it is back in a new block: paid');
}

$rig = denyRig();
$a = $rig->open(103);
$tx = $rig->pay($a, 40_000_000, true);
$rig->poll(103);
$rig->chain->txs[$tx]['dropped'] = true;
$rig->pay($a, Q_SATS - 40_000_000, true);
$rig->poll(103);
$rig->poll(103, 130);
assertTrue(Whmcs::payments(103) === [] && Whmcs::status(103) === 'Unpaid', 'The first part leaves the chain when the rest arrives: not paid');

$rig = denyRig(['policySpeed' => 'SPEED_LOWMEDIUM']);
$a = $rig->open(104);
$tx = $rig->pay($a, Q_SATS, true);
$rig->poll(104);
$rig->chain->txs[$tx]['height'] = null;
$rig->chain->failNext('txs', 404, 1);
$rig->blocks(3);
$rig->poll(104);
assertTrue($rig->outputs(104)[0]['height'] === null && Whmcs::payments(104) === [], 'The history says that the payment is in no block any more: its old block is forgotten at once');

foreach ([0 => 'the log works', 1 => 'one note fails'] as $fails => $what) {
    $rig = denyRig();
    $a = $rig->open(105);
    $tx = $rig->pay($a, Q_SATS, true);
    $rig->poll(105);
    $rig->chain->txs[$tx]['dropped'] = true;
    $rig->blocks(6);
    $rig->cron(1900);
    failLogs($fails);
    for ($i = 0; $i < 5; $i++) {
        $rig->blocks(3);
        $rig->cron(1900);
    }
    assertEquals(1, $rig->logged('Payment invalid: transaction ' . $tx), 'A payment that settled an invoice is gone while blocks come in (' . $what . '): told once');
    $rig->chain->txs[$tx]['dropped'] = false;
    $rig->confirm($tx, 1);
    $rig->cron(1900);
    $rig->blocks(8);
    $rig->cron(1900);
    $rig->cron(1900);
    assertTrue($rig->logged('Payment valid again: transaction ' . $tx) === 1 && $rig->row(105)['invalid_at'] === null, 'It is back (' . $what . '): told once');
}

$rig = denyRig();
$a = $rig->open(106);
$old = $rig->pay($a, 30_000_000);
$rig->poll(106);
$rig->chain->txs[$old]['dropped'] = true;
$rig->poll(106);
$rig->poll(106, 130);
$one = $rig->pay($a, 40_000_000, true);
$two = $rig->pay($a, Q_SATS - 40_000_000, true);
$rig->poll(106);
$rig->poll(106);
assertEquals('Paid', Whmcs::status(106), 'One payment dropped, then two that pay the invoice');
$rig->chain->txs[$one]['dropped'] = $rig->chain->txs[$two]['dropped'] = true;
$rig->cron(1900);
$rig->cron(1900);
$rig->chain->txs[$one]['dropped'] = $rig->chain->txs[$two]['dropped'] = false;
$rig->cron(1900);
$rig->cron(1900);
assertEquals([1, 1, 1, 1], [$rig->logged('invalid: transaction ' . $one), $rig->logged('invalid: transaction ' . $two), $rig->logged('valid again: transaction ' . $one), $rig->logged('valid again: transaction ' . $two)], 'Both leave the chain and come back: each is told both times');

// ---- The merchant already added a part by hand ---------------------------------------------------------------
$rig = new Rig();
$a = $rig->open(107);
$rig->pay($a, 40_000_000, true);
$tx = $rig->pay($a, Q_SATS - 40_000_000);
$rig->poll(107);
$rig->chain->txs[$tx]['dropped'] = true;
$rig->poll(107, 700);
$rig->poll(107, 150);
$rig->cron(200);
assertEquals('short', $rig->row(107)['outcome'] ?? '', 'A part payment is left when the price runs out: short');
addInvoicePayment(107, 'by hand', 5.6, 0.0, 'mailin');
$rig->chain->txs[$tx]['dropped'] = false;
$rig->confirm($tx);
$rig->cron(1900);
$rig->cron();
$rig->cron(1900);
assertTrue(count(Whmcs::payments(107)) === 1 && Whmcs::status(107) === 'Unpaid' && $rig->logged($tx) >= 1, 'The merchant added the first part by hand, then the other part is back: a note, and nothing is recorded twice');

// ---- The notes of WHMCS errors, and a log that stays broken --------------------------------------------------
$rig = new Rig();
$a = $rig->open(108);
$rig->pay($a, Q_SATS, true);
Whmcs::$payFault = 'after';
failLogs(1);
$rig->poll(108);
Whmcs::$payFault = '';
$rig->cron(400);
$rig->cron(400);
assertTrue(count(Whmcs::payments(108)) === 1 && $rig->logged('before all the tasks of a paid invoice') === 1 && $rig->logged('settlement of invoice') === 0, 'A task of WHMCS fails and the note about it too: told on the next check, and nothing says that the payment failed');

$rig = new Rig();
$a = $rig->open(109);
$tx = $rig->pay($a, 20_000_000);
$rig->poll(109);
$rig->cron(1000);
$rig->chain->txs[$tx]['dropped'] = true;
failLogs(500);
for ($i = 0; $i < 60; $i++) {
    $rig->cron(1900);
}
failLogs(0);
$rig->cron(1900);
$rig->cron(1900);
assertEquals(1, $rig->logged('reverted or dropped'), 'The log is broken for longer than the address is watched: the note is written when it works again');
$calls = count($rig->chain->log);
$rig->cron(1900);
$rig->cron(1900);
assertEquals($calls, count($rig->chain->log), 'Then the watch ends');
Whmcs::$onLog = null;

// ---- One transaction, two outputs, not confirmed -------------------------------------------------------------
$rig = new Rig();
$a = $rig->open(110);
$tx = $rig->chain->addTx([[$a, 35_714_286], [$a, 35_714_286]]);
$rig->poll(110);
$inserts = 0;
assertTrue(count($rig->outputs(110)) === 2 && $rig->poll(110)['state'] === 'seen', 'Both outputs of an unconfirmed transaction are stored together');
assertEquals([$tx . ':1'], $rig->engine->store()->insertOutputs([
    array_merge(array_fill_keys(['bsv_invoice_id', 'sats', 'first_seen_at', 'prev_check_at', 'last_seen_at', 'present'], 1), ['txid' => $tx, 'vout' => 1, 'height' => null, 'block_time' => null, 'created_at' => '2027-01-01 00:00:00', 'updated_at' => '2027-01-01 00:00:00']),
    array_merge(array_fill_keys(['bsv_invoice_id', 'sats', 'first_seen_at', 'prev_check_at', 'last_seen_at', 'present'], 1), ['txid' => $tx, 'vout' => 7, 'height' => null, 'block_time' => null, 'created_at' => '2027-01-01 00:00:00', 'updated_at' => '2027-01-01 00:00:00']),
]), 'An output that is stored already is named, the other one is stored');

// ---- One invoice that fails does not stop the others ---------------------------------------------------------
$rig = new Rig();
$a1 = $rig->open(111);
$a2 = $rig->open(112);
$rig->pay($a1, Q_SATS, true);
$rig->pay($a2, Q_SATS, true);
$broken = new class($rig->chain) extends TestHost {
    public string $bad = '';

    public function query(string $sql, array $params = []): array
    {
        if ($this->bad !== '' && preg_match('/^SELECT .*mod_bitcoinsv_output. WHERE .bsv_invoice_id/s', $sql) === 1 && in_array($this->bad, array_map('strval', $params), true)) {
            throw new RuntimeException('Test failure of one row');
        }

        return parent::query($sql, $params);
    }
};
$broken->time = $rig->host->time;
$broken->bad = (string) $rig->row(111)['id'];
$rig->host = $broken;
(new ReflectionProperty(BsvData\Gateway\Whmcs\Module::class, 'host'))->setValue(null, $broken);
$rig->configure(['xpub' => TEST_XPUB]);
$rig->cron();
assertTrue(Whmcs::status(112) === 'Paid' && Whmcs::status(111) === 'Unpaid', 'The check of one invoice fails with a database error: the invoice behind it is paid');
$broken->bad = '';
$rig->cron(400);
assertEquals('Paid', Whmcs::status(111), 'And the first one when its error is gone');

// ---- The page after a late payment was dropped, and without a fresh check ------------------------------------
$rig = new Rig();
$a = $rig->open(113);
$rig->cron(1000);
$tx = $rig->pay($a, Q_SATS);
$rig->cron();
assertEquals('closed_late', $rig->poll(113)['msg'], 'Paid late');
$rig->chain->txs[$tx]['dropped'] = true;
$rig->cron(1900);
$rig->cron(1900);
$view = $rig->poll(113);
assertTrue($view['msg'] === 'invoice_expired' && $view['dropped'] === true && $view['outcome'] === 'late', 'The late payment was dropped: the page says so, and not that the invoice was paid');
assertTrue($rig->press(113)['state'] === 'waiting', 'Pay Now gives a new address');

$rig = new Rig();
$a = $rig->open(114);
$rig->cron(1000);
$rig->pay($a, Q_SATS, true);
$rig->advance(300);
$rig->chain->failNext('history', 503, 3);
$view = $rig->engine->pageView(114);
assertTrue($view['state'] === 'expired' && empty($view['address']), 'The page is opened again and no data service answers: no new price, because the client may have paid');
$rig->chain->fail = [];
$view = $rig->poll(114);
assertTrue(in_array($view['msg'], ['closed_late', 'paid', 'finalizing', 'seen'], true) || $view['state'] === 'paid', 'With an answer the payment is found');

