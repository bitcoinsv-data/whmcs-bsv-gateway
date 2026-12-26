<?php

declare(strict_types=1);
/**
 * What the WHMCS files of the Bitcoin SV (BSV) gateway have in common: settings, engine, links, cron and Test Setup.
 *
 * @author    BSV Data
 * @link      https://github.com/bitcoinsv-data/whmcs-bsv-gateway
 * @copyright 2026 BSV Data
 * @license   https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 * SPDX-License-Identifier: Apache-2.0
 */

namespace BsvData\Gateway\Whmcs;

use BsvData\Gateway\ConfigError;
use BsvData\Gateway\Engine;
use WHMCS\Config\Setting;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class Module
{
    public const NAME = 'bitcoinsv';
    public const LABEL = 'Bitcoin SV (BSV)';
    private const UNAVAILABLE = 'Bitcoin SV (BSV) payments are not available right now. Please choose another payment method.';
    private const CRON_KEY = 'cron.last';

    private static ?WhmcsHost $host = null;

    public static function host(): WhmcsHost
    {
        return self::$host ??= new WhmcsHost();
    }

    // ------------------------------------------------------------------
    // Settings and engine
    // ------------------------------------------------------------------

    /** Loads the WHMCS functions that read gateway settings and record payments. */
    private static function loadFunctions(): void
    {
        if (!function_exists('getGatewayVariables') || !function_exists('logTransaction')) {
            \App::load_function('gateway');
        }
        if (!function_exists('addInvoicePayment')) {
            \App::load_function('invoice');
        }
    }

    /** The saved settings, or null while the gateway is not active: WHMCS throws when it is asked for them then. */
    public static function settings(): ?array
    {
        if (self::host()->query("SELECT `setting` FROM `tblpaymentgateways` WHERE `gateway` = :g AND `setting` = 'type' LIMIT 1", ['g' => self::NAME]) === []) {
            return null;
        }
        self::loadFunctions();
        $params = getGatewayVariables(self::NAME);

        return is_array($params) && !empty($params['type']) ? $params : null;
    }

    /**
     * @throws ConfigError when a setting cannot work
     */
    public static function engine(array $params): Engine
    {
        $host = self::host();

        return new Engine($host, new WhmcsPlatform($host), [
            'xpub' => (string) ($params['xpub'] ?? ''),
            'tpub' => (string) ($params['tpub'] ?? ''),
            'test_mode' => self::isOn($params['testMode'] ?? ''),
            'policy_speed' => (string) ($params['policySpeed'] ?? ''),
            'tolerance' => (string) ($params['underpaymentTolerance'] ?? ''),
            'api_base_url' => defined('BITCOINSV_API_BASE_URL') ? (string) constant('BITCOINSV_API_BASE_URL') : '',
            'decimals' => static fn (string $code): int => $host->decimals($code),
        ]);
    }

    /** Customers cannot pay until the merchant corrects the settings. */
    public static function logSettings(ConfigError $e): void
    {
        self::host()->log('error', 'Bitcoin SV (BSV): the gateway settings need a correction. ' . $e->getMessage());
    }

    private static function isOn(mixed $value): bool
    {
        return in_array(strtolower((string) $value), ['on', '1', 'yes', 'true'], true);
    }

    /** The reason why settings cannot be saved, or an empty string. An empty key is allowed while the gateway is set up. */
    public static function settingsError(array $params): string
    {
        foreach (['xpub' => false, 'tpub' => true] as $field => $testnet) {
            $key = trim((string) ($params[$field] ?? ''));
            if ($key === '' || trim($key, "*\u{2022}") === '') {
                // Empty, or the mask of a saved key.
                continue;
            }
            if (str_starts_with($key, $testnet ? 'xpub' : 'tpub')) {
                return $testnet
                    ? 'You pasted a live key (xpub) in the box for the test key. Paste it in the box "Account extended public key (xpub)" and empty this one.'
                    : 'You pasted a test key (tpub) in the box for the live key. Paste it in the box "Test account extended public key (tpub)".';
            }
            try {
                \BsvData\Gateway\Keys::validateExtendedPublicKey($key, $testnet);
            } catch (\Throwable $e) {
                return ($testnet ? 'Test account extended public key (tpub): ' : 'Account extended public key (xpub): ') . $e->getMessage();
            }
        }
        $tolerance = trim((string) ($params['underpaymentTolerance'] ?? ''));
        if ($tolerance !== '' && (!is_numeric($tolerance) || (float) $tolerance < 0 || (float) $tolerance > 100)) {
            return 'Underpayment Tolerance (%) must be a number from 0 to 100.';
        }

        return '';
    }

    // ------------------------------------------------------------------
    // Links
    // ------------------------------------------------------------------

    public static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** The address of this WHMCS, from its general settings, with a slash at the end. */
    public static function systemUrl(): string
    {
        return rtrim((string) Setting::getValue('SystemURL'), '/') . '/';
    }

    public static function companyName(): string
    {
        $name = trim(html_entity_decode((string) Setting::getValue('CompanyName'), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return $name !== '' ? $name : 'the store';
    }

    /** The signature that opens the payment page of one invoice. */
    public static function key(int $invoiceId): string
    {
        return substr(hash_hmac('sha256', 'pay|' . $invoiceId, self::host()->secret()), 0, 40);
    }

    public static function keyIsValid(int $invoiceId, string $key): bool
    {
        return $invoiceId > 0 && $key !== '' && hash_equals(self::key($invoiceId), $key);
    }

    /**
     * The form of the Pay Now button. WHMCS shows it on an unpaid invoice, and sends it by itself after
     * checkout when the merchant chose that.
     */
    public static function payButton(array $params): string
    {
        $invoiceId = (int) ($params['invoiceid'] ?? 0);
        try {
            self::engine($params);
            $key = self::key($invoiceId);
        } catch (ConfigError $e) {
            self::logSettings($e);

            return self::e(self::UNAVAILABLE);
        } catch (\Throwable $e) {
            self::host()->log('error', $e->getMessage());

            return self::e(self::UNAVAILABLE);
        }
        $base = trim((string) ($params['systemurl'] ?? ''));
        $base = $base !== '' ? rtrim($base, '/') . '/' : self::systemUrl();

        return '<form method="post" action="' . self::e($base . 'modules/gateways/' . self::NAME . '/pay.php') . '">'
            . '<input type="hidden" name="invoice" value="' . $invoiceId . '">'
            . '<input type="hidden" name="key" value="' . self::e($key) . '">'
            . '<input type="submit" class="btn btn-success" value="' . self::e($params['langpaynow'] ?? 'Pay Now') . '">'
            . '</form>';
    }

    // ------------------------------------------------------------------
    // Cron
    // ------------------------------------------------------------------

    public static function cron(): void
    {
        $params = self::settings();
        if ($params === null) {
            return;
        }
        $host = self::host();
        $host->ensureCacheTable();
        $host->keep(self::CRON_KEY, time());
        try {
            self::engine($params)->runBatch();
        } catch (ConfigError $e) {
            self::logSettings($e);
        }
        $host->cacheClean();
    }

    /** A payment of this invoice was seen and waits for its confirmations. */
    public static function paymentWaiting(int $invoiceId): bool
    {
        if ($invoiceId <= 0) {
            return false;
        }

        try {
            if (self::settings() === null) {
                // Nobody checks the payment any more.
                return false;
            }

            return self::host()->query(
                'SELECT `id` FROM `' . self::host()->table('bitcoinsv_invoice') . "` WHERE `order_id` = :id AND `state` = 'open' AND `received_sats` > 0 LIMIT 1",
                ['id' => $invoiceId]
            ) !== [];
        } catch (\Throwable) {
            // No tables yet: the gateway was never set up.
            return false;
        }
    }

    // ------------------------------------------------------------------
    // Test Setup
    // ------------------------------------------------------------------

    /** The controls of Test Setup, for the description of a setting. The tables are created here, with an admin present. */
    public static function setupPanel(): string
    {
        $problem = '';
        try {
            self::host()->ensureCacheTable();
            (new \BsvData\Gateway\Store(self::host()))->ensureSchema();
        } catch (\Throwable $e) {
            $problem = 'The tables of the gateway could not be created: ' . $e->getMessage();
        }
        $path = (string) parse_url(self::systemUrl(), PHP_URL_PATH);

        return '<div data-bitcoinsv-setup style="margin-top:14px" data-url="' . self::e(rtrim($path, '/') . '/modules/gateways/' . self::NAME . '/testsetup.php')
            . '" data-token="' . self::e(self::adminToken()) . '">'
            . ($problem === '' ? '' : '<div style="color:#c62828">' . self::e($problem) . '</div>')
            . '<label>Your address <input type="text" class="form-control input-400" size="44" autocomplete="off" data-bitcoinsv-address placeholder="Address from your wallet (optional)"></label><br>'
            . '<button type="button" class="btn btn-default" data-bitcoinsv-test>Test Setup</button> '
            . '<span>Save the settings first.</span>'
            . '<div data-bitcoinsv-result role="status" aria-live="polite" style="margin-top:8px"></div>'
            . '<div style="margin-top:8px"><a href="https://www.coingecko.com" target="_blank" rel="noopener noreferrer">Powered by CoinGecko</a></div>'
            . '</div>';
    }

    /** The token of the Test Setup button, kept in the session of the admin. */
    public static function adminToken(): string
    {
        if (!isset($_SESSION['bitcoinsv_setup_token']) || !is_string($_SESSION['bitcoinsv_setup_token']) || $_SESSION['bitcoinsv_setup_token'] === '') {
            $_SESSION['bitcoinsv_setup_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['bitcoinsv_setup_token'];
    }

    /** The person is an admin who may configure payment gateways. */
    public static function adminMayConfigure(): bool
    {
        try {
            $admin = \WHMCS\User\Admin::getAuthenticatedUser();

            return $admin && $admin->isAllowedToAuthenticate() && $admin->hasPermission('Configure Payment Gateways');
        } catch (\Throwable) {
            return false;
        }
    }

    public static function adminScript(): string
    {
        $script = dirname(__DIR__) . '/assets/admin.js';

        return is_readable($script) ? '<script>' . file_get_contents($script) . '</script>' : '';
    }

    /**
     * @return list<array{name: string, ok: ?bool, message: string, details?: list<string>, marks?: list<array{label: string, ok: bool}>}>
     */
    public static function testSetup(string $sampleAddress): array
    {
        $params = self::settings();
        if ($params === null) {
            return [['name' => 'Settings', 'ok' => false, 'message' => 'The gateway is not active.']];
        }
        try {
            $engine = self::engine($params);
        } catch (ConfigError $e) {
            return [['name' => 'Settings', 'ok' => false, 'message' => $e->getMessage()]];
        }
        self::host()->ensureCacheTable();
        $checks = $engine->testSetup($sampleAddress);
        $checks[] = self::cronCheck();
        try {
            $rows = self::host()->query('SELECT COUNT(*) AS `n` FROM `' . self::host()->table('bitcoinsv_invoice') . "` WHERE `state` = 'open'");
            $checks[] = ['name' => 'Open payments', 'ok' => null, 'message' => (string) (int) ($rows[0]['n'] ?? 0)];
        } catch (\Throwable) {
            // The line about the tables says what is wrong.
        }

        return $checks;
    }

    private static function cronCheck(): array
    {
        if (!is_file(dirname(__DIR__, 4) . '/includes/hooks/' . self::NAME . '.php')) {
            return ['name' => 'Cron', 'ok' => false, 'message' => 'The file includes/hooks/' . self::NAME . '.php is missing. Upload it from the release ZIP.'];
        }
        $last = self::host()->cacheGet(self::CRON_KEY);
        if (!is_int($last)) {
            return ['name' => 'Cron', 'ok' => false, 'message' => 'On every WHMCS cron run (its last run: never. Is the WHMCS cron job running?)'];
        }

        return ['name' => 'Cron', 'ok' => time() - $last <= 7200, 'message' => 'On every WHMCS cron run (its last run: ' . date('Y-m-d H:i:s', $last) . ')'];
    }

    // ------------------------------------------------------------------
    // Texts of the payment page
    // ------------------------------------------------------------------

    /** @return array<string, string> */
    public static function texts(): array
    {
        $dir = dirname(__DIR__) . '/lang/';
        $texts = require $dir . 'english.php';
        // The session has a language only when the client chose one.
        $language = strtolower((string) (($_SESSION['Language'] ?? '') ?: Setting::getValue('Language')));
        if ($language !== 'english' && preg_match('/^[a-z][a-z-]{1,30}$/D', $language) === 1 && is_file($dir . $language . '.php')) {
            $texts = array_merge($texts, (array) require $dir . $language . '.php');
        }

        return $texts;
    }
}
