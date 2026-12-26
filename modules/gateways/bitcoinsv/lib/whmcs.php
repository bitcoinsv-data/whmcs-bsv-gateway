<?php

declare(strict_types=1);
/**
 * The WHMCS side of the Bitcoin SV (BSV) payment engine: its database, cache, HTTP, log and invoices.
 *
 * @author    BSV Data
 * @link      https://github.com/bitcoinsv-data/whmcs-bsv-gateway
 * @copyright 2026 BSV Data
 * @license   https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 * SPDX-License-Identifier: Apache-2.0
 */

namespace BsvData\Gateway\Whmcs;

use BsvData\Gateway\Host;
use BsvData\Gateway\Platform;
use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Database, cache, locks, HTTP and log of WHMCS.
 */
class WhmcsHost implements Host
{
    private const CACHE = 'bitcoinsv_cache';

    /** The clock of the cache. */
    protected function now(): int
    {
        return time();
    }

    public function table(string $name): string
    {
        return 'mod_' . $name;
    }

    public function query(string $sql, array $params = []): array
    {
        $db = Capsule::connection();
        if (preg_match('/^\s*SELECT\b/i', $sql) === 1) {
            return array_values(array_map(static fn ($row): array => (array) $row, $db->select($sql, $params)));
        }
        if (preg_match('/^\s*CREATE\b/i', $sql) === 1) {
            $db->statement($sql, $params);
        } else {
            $db->affectingStatement($sql, $params);
        }

        return [];
    }

    public function lastInsertId(): int
    {
        return (int) Capsule::connection()->getPdo()->lastInsertId();
    }

    /** MySQL lock names are shared by every database of the server: the name carries the database of this WHMCS. */
    private function lockName(string $name): string
    {
        return 'bsv:' . substr(hash('sha256', Capsule::connection()->getDatabaseName() . '|' . $name), 0, 40);
    }

    public function lock(string $name, int $timeout): bool
    {
        $rows = $this->query('SELECT GET_LOCK(:name, :timeout) AS `l`', ['name' => $this->lockName($name), 'timeout' => max(0, $timeout)]);

        return isset($rows[0]['l']) && (int) $rows[0]['l'] === 1;
    }

    public function unlock(string $name): void
    {
        $this->query('SELECT RELEASE_LOCK(:name) AS `l`', ['name' => $this->lockName($name)]);
    }

    // ------------------------------------------------------------------
    // Cache: one small table, because WHMCS documents no cache for modules
    // ------------------------------------------------------------------

    private function cacheTable(): string
    {
        return '`' . $this->table(self::CACHE) . '`';
    }

    /** Creates the cache table when it is missing. A table that exists is left alone. */
    public function ensureCacheTable(): void
    {
        try {
            $this->query('SELECT `k` FROM ' . $this->cacheTable() . ' LIMIT 1');

            return;
        } catch (\Throwable) {
            // It is created below.
        }
        $this->query('CREATE TABLE IF NOT EXISTS ' . $this->cacheTable() . ' (
  `k` VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `v` MEDIUMTEXT NOT NULL,
  `expires_at` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`k`),
  KEY `bsv_cache_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    private static function cacheKey(string $key): string
    {
        return strlen($key) <= 190 ? $key : 'h.' . hash('sha256', $key);
    }

    public function cacheGet(string $key): mixed
    {
        try {
            $rows = $this->query(
                'SELECT `v` FROM ' . $this->cacheTable() . ' WHERE `k` = :k AND (`expires_at` = 0 OR `expires_at` > :now)',
                ['k' => self::cacheKey($key), 'now' => $this->now()]
            );
        } catch (\Throwable) {
            return null;
        }
        $value = isset($rows[0]['v']) ? json_decode((string) $rows[0]['v'], true) : null;

        return is_array($value) && array_key_exists('v', $value) ? $value['v'] : null;
    }

    public function cachePut(string $key, mixed $value, int $ttl): void
    {
        $this->cacheWrite($key, $value, $this->now() + max(1, $ttl));
    }

    /** Keeps a value until it is written again. */
    public function keep(string $key, mixed $value): void
    {
        $this->cacheWrite($key, $value, 0);
    }

    private function cacheWrite(string $key, mixed $value, int $expiresAt): void
    {
        $this->query(
            'REPLACE INTO ' . $this->cacheTable() . ' (`k`, `v`, `expires_at`) VALUES (:k, :v, :e)',
            ['k' => self::cacheKey($key), 'v' => (string) json_encode(['v' => $value], JSON_PRESERVE_ZERO_FRACTION), 'e' => $expiresAt]
        );
    }

    public function cacheClean(): void
    {
        $this->query('DELETE FROM ' . $this->cacheTable() . ' WHERE `expires_at` > 0 AND `expires_at` <= :now', ['now' => $this->now()]);
    }

    /** The random secret that signs the links to the payment page. It is made once. */
    public function secret(): string
    {
        $secret = $this->cacheGet('secret');
        if (is_string($secret) && $secret !== '') {
            return $secret;
        }
        $this->ensureCacheTable();
        $this->query(
            'INSERT IGNORE INTO ' . $this->cacheTable() . ' (`k`, `v`, `expires_at`) VALUES (:k, :v, 0)',
            ['k' => 'secret', 'v' => (string) json_encode(['v' => bin2hex(random_bytes(32))])]
        );
        $secret = $this->cacheGet('secret');
        if (!is_string($secret) || $secret === '') {
            throw new \RuntimeException('The table ' . $this->table(self::CACHE) . ' cannot be written.');
        }

        return $secret;
    }

    // ------------------------------------------------------------------
    // HTTP, log, currencies
    // ------------------------------------------------------------------

    public function http(string $method, string $url, ?array $json, int $timeout, int $maxDuration): array
    {
        $fail = ['status' => 0, 'body' => '', 'headers' => []];
        if (!function_exists('curl_init')) {
            return $fail;
        }
        $headers = [];
        $ch = curl_init($url);
        if ($ch === false) {
            return $fail;
        }
        $send = ['Accept: application/json'];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $maxDuration,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_USERAGENT => 'BSV-Data-WHMCS-Gateway/' . BITCOINSV_GATEWAY_VERSION,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }

                return strlen($line);
            },
        ]);
        if ($json !== null) {
            $send[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($json));
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $send);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (!is_string($body)) {
            return $fail;
        }

        return ['status' => $status, 'body' => $body, 'headers' => $headers];
    }

    /** Warnings and errors go to the Activity Log, the same line at most once an hour. */
    public function log(string $level, string $message): void
    {
        if ($level === 'info') {
            return;
        }
        $message = str_starts_with($message, 'Bitcoin SV (BSV)') ? $message : 'Bitcoin SV (BSV): ' . $message;
        $key = 'log.' . hash('sha256', $message);
        if ($this->cacheGet($key) !== null) {
            return;
        }
        try {
            $this->cachePut($key, 1, 3600);
        } catch (\Throwable) {
            // The line is written all the same.
        }
        logActivity($message);
    }

    /** The currencies that need a price: the one of Convert To For Processing, or every currency of WHMCS. */
    public function currencyCodes(): array
    {
        $convert = $this->convertTo();
        if ($convert !== null) {
            return [$convert['code']];
        }
        $codes = [];
        foreach ($this->query('SELECT `code` FROM `tblcurrencies` ORDER BY `id`') as $row) {
            $codes[] = strtoupper((string) $row['code']);
        }

        return $codes;
    }

    /**
     * The currency of the setting Convert To For Processing, or null when it is off.
     *
     * @return ?array{code: string, rate: float}
     */
    public function convertTo(): ?array
    {
        $rows = $this->query(
            "SELECT `value` FROM `tblpaymentgateways` WHERE `gateway` = :g AND `setting` = 'convertto' LIMIT 1",
            ['g' => Module::NAME]
        );
        $id = (int) ($rows[0]['value'] ?? 0);
        if ($id <= 0) {
            return null;
        }
        $rows = $this->query('SELECT `code`, `rate` FROM `tblcurrencies` WHERE `id` = :id', ['id' => $id]);

        return isset($rows[0]) && (float) $rows[0]['rate'] > 0
            ? ['code' => strtoupper((string) $rows[0]['code']), 'rate' => (float) $rows[0]['rate']]
            : null;
    }

    /** The decimals WHMCS shows for a currency. Its fourth format has none. */
    public function decimals(string $code): int
    {
        $rows = $this->query('SELECT `format` FROM `tblcurrencies` WHERE `code` = :code LIMIT 1', ['code' => $code]);

        return isset($rows[0]['format']) && (int) $rows[0]['format'] === 4 ? 0 : 2;
    }
}

/**
 * The invoices of WHMCS. A payment is recorded with WHMCS's own addInvoicePayment(). The tables of WHMCS are only read.
 */
class WhmcsPlatform implements Platform
{
    /** Event => result shown in Billing > Gateway Log, and whether the Activity Log gets it too. */
    private const RESULTS = [
        'seen' => ['Payment detected', false],
        'settled' => ['Successful', false],
        'settled_over' => ['Successful (paid over)', true],
        'extra' => ['Successful (another payment)', true],
        'short' => ['Paid partial', true],
        'late' => ['Paid late', true],
        'unconfirmed' => ['Invalid', true],
        'invalid' => ['Invalid', true],
        'valid_again' => ['Valid again', true],
        'note' => ['Needs review', true],
    ];

    public function __construct(private WhmcsHost $host)
    {
    }

    /** @return ?array{userid: int, status: string, code: string, rate: float, method: string} */
    private function invoiceRow(int $invoiceId): ?array
    {
        $rows = $this->host->query(
            'SELECT i.`userid`, i.`status`, i.`paymentmethod`, c.`code`, c.`rate` FROM `tblinvoices` i'
            . ' LEFT JOIN `tblclients` u ON u.`id` = i.`userid` LEFT JOIN `tblcurrencies` c ON c.`id` = u.`currency` WHERE i.`id` = :id',
            ['id' => $invoiceId]
        );
        if (!isset($rows[0])) {
            return null;
        }

        return [
            'userid' => (int) $rows[0]['userid'],
            'status' => (string) $rows[0]['status'],
            'code' => strtoupper((string) $rows[0]['code']),
            'rate' => (float) $rows[0]['rate'],
            'method' => (string) $rows[0]['paymentmethod'],
        ];
    }

    public function order(int $orderId): ?array
    {
        $row = $this->invoiceRow($orderId);
        if ($row === null) {
            return null;
        }
        $reply = localAPI('GetInvoice', ['invoiceid' => $orderId]);
        if (!is_array($reply) || ($reply['result'] ?? '') !== 'success' || !is_numeric($reply['balance'] ?? null)) {
            throw new \RuntimeException('WHMCS did not give the balance of invoice #' . $orderId . '.');
        }
        $balance = round((float) $reply['balance'], 2);
        $total = $balance;
        $currency = $row['code'];
        $convert = $this->host->convertTo();
        if ($convert !== null && $convert['code'] !== $currency && $row['rate'] > 0) {
            $total = round($balance / $row['rate'] * $convert['rate'], 2);
            $currency = $convert['code'];
        }
        $state = match (true) {
            $row['status'] === 'Paid' => 'paid',
            // An invoice with nothing to pay is never paid by this gateway.
            $row['status'] === 'Unpaid' && $balance > 0 && (float) ($reply['total'] ?? 0) > 0 && $total > 0 => 'payable',
            default => 'closed',
        };

        return [
            'total' => $total,
            'currency' => $currency,
            'amount' => $balance,
            'amount_currency' => $row['code'],
            'state' => $state,
            'status' => $row['status'],
            'selected' => $row['method'] === Module::NAME,
        ];
    }

    public function event(int $orderId, string $event, string $text, array $payment = []): bool
    {
        if (!isset(self::RESULTS[$event])) {
            // expired and requoted change nothing on a WHMCS invoice.
            return true;
        }
        if (in_array($event, ['settled', 'settled_over', 'extra'], true) && !$this->record($orderId, $payment, $text)) {
            return false;
        }
        [$result, $activity] = self::RESULTS[$event];
        if ($activity && !$this->activity($orderId, $text)) {
            // The merchant was not told: the engine does it again on the next check.
            return false;
        }
        $this->gatewayLog($orderId, $result, $text, $payment);

        return true;
    }

    /**
     * The transaction id is looked up on its own: when a merchant turns a gateway off, WHMCS moves its
     * transactions to another gateway.
     */
    public function recorded(int $orderId, string $paymentId): bool
    {
        return $paymentId !== ''
            && $this->host->query('SELECT `id` FROM `tblaccounts` WHERE `transid` = :t LIMIT 1', ['t' => $paymentId]) !== [];
    }

    /**
     * Adds the payment to the invoice once. An amount of 0 is never sent: WHMCS would take it as the full balance.
     */
    private function record(int $orderId, array $payment, string $text): bool
    {
        $id = (string) ($payment['id'] ?? '');
        $amount = round((float) ($payment['amount'] ?? 0), 2);
        if ($id === '' || $amount < 0.01) {
            return false;
        }
        if ($this->recorded($orderId, $id)) {
            return true;
        }
        $error = '';
        try {
            addInvoicePayment($orderId, $id, $amount, 0.00, Module::NAME);
        } catch (\Throwable $e) {
            // A task that WHMCS starts when an invoice is paid can fail after the payment was recorded.
            $error = $e->getMessage();
        }
        if ($this->recorded($orderId, $id)) {
            return $error === '' || $this->activity($orderId, 'The payment ' . $id . ' was recorded, but WHMCS reported an error: ' . $error);
        }
        $this->host->log('error', 'Bitcoin SV (BSV): WHMCS did not record the payment ' . $id . ' of invoice #' . $orderId . '.' . ($error === '' ? '' : ' ' . $error));

        return false;
    }

    private function gatewayLog(int $orderId, string $result, string $text, array $payment): void
    {
        $data = ['Invoice ID' => $orderId];
        if (isset($payment['id'])) {
            $data['Transaction ID'] = (string) $payment['id'];
            $data['Amount'] = number_format((float) ($payment['amount'] ?? 0), 2, '.', '');
        }
        $data['Details'] = $text;
        try {
            logTransaction(Module::LABEL, $data, $result);
        } catch (\Throwable) {
            // A failed log write is ignored.
        }
    }

    private function activity(int $orderId, string $text): bool
    {
        $prefix = 'Bitcoin SV (BSV) - Invoice ID: ' . $orderId . ' - ';
        try {
            logActivity($prefix . $text, $this->invoiceRow($orderId)['userid'] ?? 0);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
