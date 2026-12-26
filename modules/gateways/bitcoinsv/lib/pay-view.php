<?php
/**
 * The HTML of the payment page.
 *
 * @license https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 * SPDX-License-Identifier: Apache-2.0
 *
 * @var array<string, mixed>    $d
 * @var \Closure(mixed): string $e
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

$view = $d['view'];
$labels = $d['labels'];
$hide = static fn (bool $show): string => $show ? '' : ' hidden';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($labels['heading']) ?></title>
<link rel="icon" type="image/png" href="logo.png">
<link rel="stylesheet" href="assets/pay.css?v=<?= $e($d['version']) ?>">
</head>
<body>
<main id="bsv-pay">
  <p class="store"><?= $e($d['store']) ?></p>
  <div class="card">
    <header>
      <img src="logo.png" alt="" width="40" height="40">
      <div>
        <h1><?= $e($labels['heading']) ?></h1>
        <p class="muted" id="bsv-pay-invoice"><?= $e($d['invoice']) ?></p>
      </div>
    </header>
    <div id="bsv-pay-banner" class="note is-partial"<?= $hide(!empty($view['dropped'])) ?>><?= $e($labels['dropped_banner']) ?></div>
    <section id="bsv-pay-details"<?= $hide($d['show_details']) ?>>
      <p class="total"><span class="muted"><?= $e($labels['amount_label']) ?></span> <strong id="bsv-pay-fiat"><?= $e(trim($view['fiat_total'] . ' ' . $view['currency'])) ?></strong></p>
      <div id="bsv-pay-amount-row" class="field"<?= $hide($view['due_bsv'] !== null) ?>>
        <input id="bsv-pay-amount" readonly aria-label="<?= $e($labels['amount_label']) ?> (BSV)" value="<?= $e($view['due_bsv']) ?>">
        <span class="unit">BSV</span>
        <button type="button" data-bsv-copy="bsv-pay-amount"><?= $e($labels['copy']) ?></button>
      </div>
      <label class="muted" for="bsv-pay-address"><?= $e($labels['address_label']) ?></label>
      <div class="field stack">
        <input id="bsv-pay-address" class="address" readonly value="<?= $e($view['address']) ?>">
        <button type="button" data-bsv-copy="bsv-pay-address"><?= $e($labels['copy']) ?></button>
      </div>
      <p class="muted" id="bsv-pay-rate"><?= $e($d['rate_line']) ?></p>
      <div id="bsv-pay-qr-switch" class="switch" role="group"<?= $hide($d['show_switch']) ?>>
        <button type="button" data-bsv-qr="address" aria-pressed="false" aria-label="<?= $e($labels['qr_address_title']) ?>"><?= $e($labels['qr_address']) ?></button>
        <button type="button" data-bsv-qr="amount" aria-pressed="true" aria-label="<?= $e($labels['qr_amount_title']) ?>"><?= $e($labels['qr_amount']) ?></button>
      </div>
      <div id="bsv-pay-qr"<?= $hide($d['qr_svg'] !== '') ?>><?= $d['qr_svg'] ?></div>
      <a id="bsv-pay-wallet" class="button" href="<?= $e($view['uri']) ?>"<?= $hide($view['uri'] !== null) ?>><?= $e($labels['open_wallet']) ?></a>
      <p class="muted" id="bsv-pay-note"><?= $e($labels['note_confirm']) ?></p>
      <p class="muted" id="bsv-pay-countdown"><?= $e($d['countdown']) ?></p>
    </section>
    <div id="bsv-pay-status" class="note is-<?= $e($d['state']) ?>" role="status" aria-live="polite"><?= $e($d['status_text']) ?></div>
    <p class="muted" id="bsv-pay-detail"><?= $e($d['detail_text']) ?></p>
    <p class="muted" id="bsv-pay-txn"<?= $hide($d['txid_short'] !== '') ?>><?= $e($labels['txn_label']) ?>: <span id="bsv-pay-txid" class="mono"><?= $e($d['txid_short']) ?></span></p>
    <p class="muted" id="bsv-pay-conn" hidden></p>
    <a id="bsv-pay-continue" class="button" href="<?= $e($d['next']) ?>"<?= $hide($d['show_continue']) ?>><?= $e($labels['continue']) ?></a>
    <noscript><p class="muted"><?= $e(trim($d['noscript_limit'] . ' ' . $labels['noscript'])) ?></p></noscript>
  </div>
  <p class="links"><a id="bsv-pay-back" href="<?= $e($d['invoice_url']) ?>"<?= $hide(!$d['show_continue']) ?>><?= $e($labels['continue']) ?></a> <a id="bsv-pay-contact" href="<?= $e($d['contact_url']) ?>"><?= $e($labels['contact']) ?></a></p>
</main>
<script type="application/json" id="bsv-pay-data"><?= $d['payload'] ?></script>
<script src="assets/pay.js?v=<?= $e($d['version']) ?>"></script>
</body>
</html>
