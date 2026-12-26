<?php
/**
 * Loads the Bitcoin SV (BSV) payment engine when the server can run it.
 *
 * This file is read by every PHP version that WHMCS runs on, so it uses no newer syntax.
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

if (!defined('BITCOINSV_GATEWAY_VERSION')) {
    define('BITCOINSV_GATEWAY_VERSION', '1.0.0');
}

if (!function_exists('bitcoinsv_requirements')) {
    /**
     * What is missing on this server, as text for the settings page, or an empty string.
     *
     * @return string
     */
    function bitcoinsv_requirements()
    {
        if (PHP_VERSION_ID < 80100) {
            return 'Bitcoin SV (BSV) requires PHP 8.1 or newer. This server runs PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.';
        }
        if (!extension_loaded('gmp')) {
            return 'Bitcoin SV (BSV) requires PHP\'s GMP extension. Learn more about it <a href="https://www.php.net/manual/en/book.gmp.php" target="_blank" rel="noopener noreferrer">here</a>.';
        }
        if (!extension_loaded('curl')) {
            return 'Bitcoin SV (BSV) requires PHP\'s cURL extension. Learn more about it <a href="https://www.php.net/manual/en/book.curl.php" target="_blank" rel="noopener noreferrer">here</a>.';
        }

        return '';
    }

    /**
     * @return bool false when this server cannot run the engine
     */
    function bitcoinsv_load()
    {
        if (bitcoinsv_requirements() !== '') {
            return false;
        }
        foreach (array('errors', 'host', 'platform', 'keys', 'qr', 'rules', 'providers', 'api', 'store', 'engine', 'whmcs', 'module', 'page') as $file) {
            require_once __DIR__ . '/' . $file . '.php';
        }

        return true;
    }

    /**
     * The Test Setup part of the settings page. Empty outside the admin area. Never throws: an error here
     * would blank the page with the payment gateways.
     *
     * @return string
     */
    function bitcoinsv_setup_panel()
    {
        try {
            if (!defined('ADMINAREA') || !ADMINAREA || !bitcoinsv_load()) {
                return '';
            }

            return \BsvData\Gateway\Whmcs\Module::setupPanel();
        } catch (\Throwable $e) {
            return '';
        }
    }
}
