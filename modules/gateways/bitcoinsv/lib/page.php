<?php

declare(strict_types=1);
/**
 * The pages of the Bitcoin SV (BSV) gateway that a browser calls: the payment page, its status calls and Test Setup.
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
use BsvData\Gateway\Qr;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class Page
{
    private const JSON = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * Before any network call: the session is let go, so the other tabs of the client do not wait for this one,
     * and a payment that is being recorded is finished even when the browser goes away.
     */
    private static function release(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
    }

    private static function method(): string
    {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? ''));
    }

    /** @param array<mixed> $data */
    private static function sendJson(array $data, int $status = 200): void
    {
        // Anything that another add-on printed would break the answer.
        while (ob_get_level() > 0 && ob_end_clean()) {
            continue;
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, self::JSON);
    }

    // ------------------------------------------------------------------
    // Payment page
    // ------------------------------------------------------------------

    public static function pay(): void
    {
        $post = self::method() === 'POST';
        $input = $post ? $_POST : $_GET;
        $invoiceId = is_scalar($input['invoice'] ?? null) ? (int) $input['invoice'] : 0;
        $key = is_scalar($input['key'] ?? null) ? (string) $input['key'] : '';
        $texts = Module::texts();
        self::release();

        try {
            $valid = Module::keyIsValid($invoiceId, $key);
        } catch (\Throwable $e) {
            $valid = false;
            Module::host()->log('error', $e->getMessage());
        }
        if (!$valid) {
            http_response_code(404);
            self::html(self::view($invoiceId, '', self::unavailable('bad_link', 1), $texts, false));

            return;
        }

        $engine = null;
        $view = null;
        try {
            $settings = Module::settings();
            if ($settings !== null) {
                $engine = Module::engine($settings);
                if ($post) {
                    // The Pay Now button. The page itself is a plain link, so that a reload starts nothing new.
                    $engine->startPayment($invoiceId);
                    header('Cache-Control: no-store');
                    header('Location: pay.php?invoice=' . $invoiceId . '&key=' . rawurlencode($key), true, 303);

                    return;
                }
                $view = $engine->pageView($invoiceId);
            }
        } catch (ConfigError $e) {
            Module::logSettings($e);
        } catch (\Throwable $e) {
            Module::host()->log('error', 'Bitcoin SV (BSV) payment page of invoice #' . $invoiceId . ': ' . $e->getMessage());
        }
        $view ??= self::unavailable('unavailable', $engine?->confirmations() ?? 1);

        self::html(self::view($invoiceId, $key, $view, $texts, true));
    }

    private static function html(string $html): void
    {
        while (ob_get_level() > 0 && ob_end_clean()) {
            continue;
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header('X-Robots-Tag: noindex, nofollow');
        header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; connect-src 'self'; form-action 'none'; base-uri 'none'; frame-ancestors 'self'");
        echo $html;
    }

    /** @return array<string, mixed> a view without an address */
    private static function unavailable(string $msg, int $confirmations): array
    {
        return [
            'v' => 1, 'state' => 'unavailable', 'delayed' => false, 'now' => time(), 'deadline' => null, 'address' => null,
            'currency' => null, 'fiat_total' => null, 'rate' => null, 'rate_currency' => null, 'quote_bsv' => null,
            'received_bsv' => '0.00000000', 'due_bsv' => null, 'uri' => null, 'qr' => null, 'qr_address' => null,
            'confirmations' => $confirmations, 'msg' => $msg, 'retry_in' => 0,
            'can_requote' => false, 'refreshes' => false, 'dropped' => false, 'txid' => null, 'outcome' => null,
        ];
    }

    /**
     * @param array<string, string> $texts
     *
     * @return array<string, string> the texts with the confirmations and the minutes filled in
     */
    private static function labels(array $texts, int $confirmations): array
    {
        $count = $confirmations === 1 ? $texts['confirmation'] : strtr($texts['confirmations'], [':count' => (string) $confirmations]);
        $fill = [
            ':confirmations' => $count,
            ':minutes' => (string) intdiv(Engine::QUOTE_TTL, 60),
        ];

        return array_map(static fn (string $text): string => strtr($text, $fill), array_diff_key($texts, ['confirmation' => 1, 'confirmations' => 1]));
    }

    /** @param array<string, mixed> $view */
    private static function fill(string $text, array $view): string
    {
        $received = (string) ($view['received_bsv'] ?? '0.00000000');
        $due = $view['due_bsv'] ?? null;
        $txid = (string) ($view['txid'] ?? '');

        return strtr($text, [':received' => $received, ':due' => (string) $due, ':txid' => $txid === '' ? 'unavailable' : self::shortTxid($txid)]);
    }

    /** The first 10 and the last 6 characters of a transaction id, with an ellipsis between. */
    private static function shortTxid(string $txid): string
    {
        return strlen($txid) > 20 ? substr($txid, 0, 10) . "\u{2026}" . substr($txid, -6) : $txid;
    }

    /**
     * @param array<string, mixed>  $view
     * @param array<string, string> $texts
     */
    private static function view(int $invoiceId, string $key, array $view, array $texts, bool $known): string
    {
        $labels = self::labels($texts, (int) ($view['confirmations'] ?? 1));
        $state = (string) $view['state'];
        $msg = (string) $view['msg'];
        $base = Module::systemUrl();
        $invoiceUrl = $base . ($known ? 'viewinvoice.php?id=' . $invoiceId : 'clientarea.php?action=invoices');
        $paidUrl = $base . 'viewinvoice.php?id=' . $invoiceId . '&paymentsuccess=true';
        $counting = $view['deadline'] !== null && in_array($state, ['waiting', 'partial'], true);
        $left = $counting ? max(0, (int) $view['deadline'] - (int) $view['now']) : 0;
        $time = sprintf('%02d:%02d', intdiv($left, 60), $left % 60);

        $payload = $view;
        $payload['next'] = $invoiceUrl;
        $payload['next_paid'] = $paidUrl;
        $payload['labels'] = $labels;
        $payload['poll'] = $known && ($view['address'] !== null || in_array($state, ['not_ready', 'expired', 'seen'], true)) ? 'status.php' : '';
        $payload['poll_body'] = ['invoice' => $invoiceId, 'key' => $key];

        $d = [
            'view' => $view,
            'labels' => $labels,
            'state' => preg_match('/^[a-z_]+$/D', $state) === 1 ? $state : 'unavailable',
            'store' => Module::companyName(),
            'invoice' => $known ? $labels['invoice_label'] . $invoiceId : '',
            'status_text' => self::fill((string) ($labels[$msg] ?? ''), $view),
            'detail_text' => self::fill((string) ($labels[$msg . '_detail'] ?? ''), $view),
            'show_details' => $view['address'] !== null && in_array($state, ['waiting', 'partial'], true),
            'show_switch' => $view['uri'] !== null && $view['qr_address'] !== null,
            'show_continue' => in_array($state, ['paid', 'closed'], true),
            'qr_svg' => $view['uri'] !== null ? Qr::svg((string) $view['uri']) : '',
            // Without JavaScript nothing updates the price, so the page prints the plain rate line; the script adds the update time.
            'rate_line' => $view['rate'] !== null ? strtr($labels['rate_line'], [':rate' => (string) $view['rate'], ':currency' => (string) ($view['rate_currency'] ?: $view['currency'])]) : '',
            'countdown' => $counting && empty($view['refreshes']) ? strtr($labels['time_left'], [':time' => $time]) : '',
            'noscript_limit' => $counting && !empty($view['refreshes']) ? strtr($labels['time_left'], [':time' => $time]) . '.' : '',
            'txid_short' => self::shortTxid((string) ($view['txid'] ?? '')),
            'next' => $state === 'paid' ? $paidUrl : $invoiceUrl,
            'invoice_url' => $invoiceUrl,
            'contact_url' => $base . 'contact.php',
            'payload' => (string) json_encode($payload, self::JSON),
            'version' => BITCOINSV_GATEWAY_VERSION,
        ];
        $e = static fn (mixed $value): string => Module::e($value);

        ob_start();
        require __DIR__ . '/pay-view.php';

        return (string) ob_get_clean();
    }

    // ------------------------------------------------------------------
    // Status of a payment
    // ------------------------------------------------------------------

    public static function status(): void
    {
        self::release();
        $body = json_decode((string) file_get_contents('php://input', false, null, 0, 4096), true);
        $body = is_array($body) ? $body : [];
        $invoiceId = is_scalar($body['invoice'] ?? null) ? (int) $body['invoice'] : 0;
        $key = is_scalar($body['key'] ?? null) ? (string) $body['key'] : '';
        try {
            if (self::method() !== 'POST' || !Module::keyIsValid($invoiceId, $key)) {
                self::sendJson(['result' => ['stale' => true]]);

                return;
            }
            $settings = Module::settings();
            $result = $settings === null
                ? ['stale' => true]
                : Module::engine($settings)->pollView($invoiceId, ($body['action'] ?? '') === 'requote' ? 'requote' : '');
        } catch (\Throwable $e) {
            Module::host()->log('error', 'Bitcoin SV (BSV) status of invoice #' . $invoiceId . ': ' . $e->getMessage());
            self::sendJson(['error' => 'unavailable'], 503);

            return;
        }
        self::sendJson(['result' => $result]);
    }

    // ------------------------------------------------------------------
    // Test Setup
    // ------------------------------------------------------------------

    public static function testSetup(): void
    {
        $token = is_string($_POST['token'] ?? null) ? $_POST['token'] : '';
        if (self::method() !== 'POST' || !Module::adminMayConfigure() || !hash_equals(Module::adminToken(), $token)) {
            self::sendJson(['error' => 'Log in as an administrator who may configure payment gateways, then reload the settings page.'], 403);

            return;
        }
        $address = is_string($_POST['address'] ?? null) ? substr(trim($_POST['address']), 0, 100) : '';
        self::release();
        try {
            self::sendJson(['checks' => Module::testSetup($address)]);
        } catch (\Throwable $e) {
            self::sendJson(['error' => $e->getMessage()]);
        }
    }
}
