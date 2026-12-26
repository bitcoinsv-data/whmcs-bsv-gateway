<?php
/**
 * The payment page of one invoice: address, amount, QR code and countdown.
 *
 * @author    BSV Data
 * @link      https://github.com/bitcoinsv-data/whmcs-bsv-gateway
 * @copyright 2026 BSV Data
 * @license   https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 * SPDX-License-Identifier: Apache-2.0
 */

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/lib/load.php';

if (!bitcoinsv_load()) {
    http_response_code(503);
    exit('Bitcoin SV (BSV) payments are not available right now. Please choose another payment method.');
}

\BsvData\Gateway\Whmcs\Page::pay();
