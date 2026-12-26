<?php

declare(strict_types=1);
/**
 * Bitcoin SV (BSV) payment engine by BSV Data. Platform neutral: the shop platform
 * gives it a database, a cache, HTTP and its orders through the Host and Platform interfaces.
 *
 * @author    BSV Data
 * @link      https://github.com/bitcoinsv-data/whmcs-bsv-gateway
 * @copyright 2026 BSV Data
 * @license   https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 * SPDX-License-Identifier: Apache-2.0
 */

namespace BsvData\Gateway;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * The invoices of the billing platform, as the engine sees them.
 */
interface Platform
{
    /**
     * One invoice, or null when it does not exist (any more).
     *
     * total and currency are what the price is set in. amount and amount_currency are what the platform is
     * credited with when that price is paid. They differ only when the merchant converts to another currency.
     *
     * state: "payable" while the invoice waits for a payment, "paid" once it is paid (by this engine or by hand),
     * "closed" for anything else (cancelled, refunded). selected: the customer chose this payment method.
     *
     * @return ?array{total: float, currency: string, amount: float, amount_currency: string, state: string, status: string, selected: bool}
     */
    public function order(int $orderId): ?array;

    /**
     * Something happened to the payment of an invoice. $event is one of:
     * seen, settled, settled_over, extra, expired, requoted, short, late, unconfirmed, invalid, valid_again, note.
     * $text is the record for the merchant. settled, settled_over and extra carry the payment to record.
     * Returns false when the invoice could not be updated: the engine then tries again on the next check.
     *
     * @param array{id?: string, amount?: float} $payment
     */
    public function event(int $orderId, string $event, string $text, array $payment = []): bool;

    /** Whether a payment with this id is already recorded on the platform. */
    public function recorded(int $orderId, string $paymentId): bool;
}
