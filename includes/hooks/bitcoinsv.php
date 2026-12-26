<?php
/**
 * Bitcoin SV (BSV) payment gateway for WHMCS: the payment check of the WHMCS cron.
 *
 * WHMCS loads this file on every request, so it stays readable for every PHP version that WHMCS runs on,
 * and it does nothing when the gateway is not there.
 *
 * @author    BSV Data
 * @link      https://github.com/bitcoinsv-data/whmcs-bsv-gateway
 * @copyright 2026 BSV Data
 * @license   https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 * SPDX-License-Identifier: Apache-2.0
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

if (!function_exists('bitcoinsv_hook')) {
    /**
     * Runs one task of the gateway. An error never reaches WHMCS.
     *
     * @param string $task cron, cancel or footer
     * @param array  $vars
     *
     * @return mixed
     */
    function bitcoinsv_hook($task, $vars)
    {
        $loader = dirname(dirname(__DIR__)) . '/modules/gateways/bitcoinsv/lib/load.php';
        if (!is_file($loader)) {
            return null;
        }
        try {
            require_once $loader;
            if (!bitcoinsv_load()) {
                return null;
            }
            if ($task === 'cron') {
                \BsvData\Gateway\Whmcs\Module::cron();
            } elseif ($task === 'cancel') {
                return \BsvData\Gateway\Whmcs\Module::paymentWaiting(isset($vars['invoiceid']) ? (int) $vars['invoiceid'] : 0)
                    ? array('abortCancel' => true)
                    : null;
            } elseif ($task === 'footer') {
                return \BsvData\Gateway\Whmcs\Module::adminScript();
            }
        } catch (\Throwable $e) {
            if (class_exists('BsvData\Gateway\Whmcs\Module', false)) {
                // The same line at most once an hour.
                \BsvData\Gateway\Whmcs\Module::host()->log('error', $e->getMessage());
            }
        }

        return null;
    }

    // Every run of the WHMCS cron, after its own tasks.
    add_hook('AfterCronJob', 1, function ($vars = array()) {
        bitcoinsv_hook('cron', $vars);
    });

    // Before the daily tasks: a payment that is confirmed by now counts before invoices are cancelled or services suspended.
    add_hook('PreCronJob', 1, function ($vars = array()) {
        bitcoinsv_hook('cron', $vars);
    });

    // An invoice with a payment that waits for its confirmations is not cancelled automatically.
    add_hook('PreInvoiceAutomaticCancellation', 1, function ($vars = array()) {
        return bitcoinsv_hook('cancel', $vars);
    });

    // The Test Setup button of the gateway settings.
    if (defined('ADMINAREA') && ADMINAREA) {
        add_hook('AdminAreaFooterOutput', 1, function ($vars = array()) {
            return (string) bitcoinsv_hook('footer', $vars);
        });
    }
}
