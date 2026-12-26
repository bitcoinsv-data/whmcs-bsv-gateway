<?php
/**
 * The texts of the Bitcoin SV (BSV) payment page.
 *
 * For another language, copy this file to a file with the name of the WHMCS language (for example french.php)
 * and translate the texts. Keep the words that start with a colon.
 *
 * @license https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 * SPDX-License-Identifier: Apache-2.0
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

return array(
    'heading' => 'Pay with Bitcoin SV (BSV)',
    'confirmation' => '1 confirmation',
    'confirmations' => ':count confirmations',
    'copy' => 'Copy',
    'copied' => 'Copied',
    'continue' => 'View invoice',
    'stopped' => 'Still pending. Please check your invoice later.',
    'offline' => 'Connection issue. Retrying.',
    'stale' => 'This payment changed while the page was open. Reload the page and try again.',
    'time_left' => 'This payment will expire in :time',
    'rate_line' => '1 BSV = :rate :currency',
    'rate_line_refresh' => '1 BSV = :rate :currency, updates in :time',
    'invoice_label' => 'Invoice #',
    'txn_label' => 'Txn ID',
    'dropped_banner' => 'Your previous transaction was reverted or dropped and did not settle this invoice.',
    'waiting' => 'Awaiting payment',
    'waiting_detail' => 'Keep this page open while we confirm your payment.',
    'expired' => 'The price quote for your invoice has expired.',
    'expired_detail' => '',
    'invoice_expired' => 'Payment Expired',
    'invoice_expired_detail' => 'A payment is only valid for :minutes minutes. Return to the invoice if you would like to resubmit a payment.',
    'seen' => 'Payment detected, confirming',
    'seen_detail' => 'You can safely close this page. Your invoice will be marked paid after :confirmations.',
    'finalizing' => 'Finalizing',
    'finalizing_detail' => 'You can safely close this page. Your invoice will be marked paid after :confirmations.',
    'finalizing_late' => 'Finalizing',
    'finalizing_late_detail' => 'Your payment is confirmed on the network, but the invoice hasn\'t updated yet. It\'s safe to close this page. If it isn\'t marked paid within a few minutes, please contact us with Txn ID :txid.',
    'partial' => 'Amount was short',
    'partial_detail' => 'Please send :due BSV to the address above.',
    'closed_short' => 'Payment received, amount was short',
    'closed_short_detail' => 'Your previous crypto payment was below the required amount and did not settle this invoice. Please contact us.',
    'closed_late' => 'Payment Expired',
    'closed_late_detail' => 'A payment is only valid for :minutes minutes. This invoice was fully paid after expiration. Please contact us.',
    'closed_unconfirmed' => 'Payment Expired',
    'closed_unconfirmed_detail' => 'Your payment did not confirm in time. Please contact us.',
    'paid' => 'Payment confirmed',
    'paid_detail' => 'Your payment was successful. Taking you to your invoice.',
    'closed_paid' => 'Invoice Paid',
    'closed_paid_detail' => 'This invoice is paid.',
    'closed_other' => 'Invoice can no longer be paid',
    'closed_other_detail' => 'This invoice can no longer be paid.',
    'not_ready_chain' => 'Crypto payment is not available right now. Please try again in a minute or choose another payment method.',
    'not_ready_rate' => 'Crypto payment is not available right now. Please try again in a minute or choose another payment method.',
    'zero_total' => 'This invoice is not awaiting payment.',
    'unavailable' => 'Bitcoin SV (BSV) payments are not available right now. Please choose another payment method.',
    'bad_link' => 'This payment link is not valid. Open the invoice in your client area and click the payment button again.',
    'address_label' => 'BSV address',
    'note_confirm' => 'The invoice is marked paid after :confirmations.',
    'amount_label' => 'Amount',
    'open_wallet' => 'Open in wallet',
    'qr_address' => 'ADDRESS',
    'qr_amount' => 'WITH AMOUNT',
    'qr_address_title' => 'Show QR Code without value',
    'qr_amount_title' => 'Show QR Code with value',
    'contact' => 'Contact us',
    'noscript' => 'JavaScript is currently disabled in your browser. Please enable JavaScript and refresh this page for the best experience.',
);
