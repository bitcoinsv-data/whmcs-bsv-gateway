<?php
/**
 * Test Setup: checks the saved settings, the data services, the prices and the cron. For admins only.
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
    exit('{"error":"unavailable"}');
}

\BsvData\Gateway\Whmcs\Page::testSetup();
