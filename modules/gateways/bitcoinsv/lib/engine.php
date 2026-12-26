<?php

declare(strict_types=1);
/**
 * Bitcoin SV (BSV) payment engine by BSV Data. Platform neutral: the shop platform
 * gives it a database, a cache, HTTP and its orders through the Host and Platform interfaces.
 *
 * Each payment request of an invoice gets its own P2PKH address derived from the merchant's account xpub.
 * The server reads the chain through WhatsOnChain, BananaBlocks or Bitails, adds up every output paid to
 * that address since it was issued, and settles the invoice once the amount, timing and confirmation
 * rules are met.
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
 * The payment lifecycle of one invoice: address, price, checks, settlement, and the watch after it.
 */
class Engine
{
    public const QUOTE_TTL = 900;
    private const SATOSHIS_PER_BSV = 100_000_000;
    private const DEFAULT_TOLERANCE_PCT = 0.0;
    private const MAX_TOLERANCE_PCT = 100.0;
    private const RECHECK_ACTIVE = 20;
    private const RECHECK_SEEN = 60;
    private const PAGE_RECHECK_MIN_AGE = 10;
    private const ACTION_RECHECK_MIN_AGE = 5;
    private const MAX_NEW_TXIDS_PER_CHECK = 20;
    private const BATCH_CHUNK = 20;
    private const BATCH_MIN_INTERVAL = 60;
    /** A cron pass starts no new group of addresses after this many seconds. */
    private const BATCH_SECONDS = 45;
    public const MONITOR = 86400;
    private const WATCH_INTERVAL = 1800;
    private const MISSING_AFTER = 120;
    /** A payment is tracked until it has six confirmations, whatever the Policy Speed. */
    private const SETTLED_CONFIRMATIONS = 6;
    /** The Paid late, Paid partial and Invalid records for the merchant. */
    private const LATE_TEXT = 'Paid late: the full payment arrived after the price expired. The invoice stays unpaid until you take action.';
    private const PARTIAL_TEXT = 'Paid partial: the detected payments total less than the requested amount.';
    private const INVALID_TEXT = 'Invalid: a fully paid invoice did not meet its settlement conditions within the monitoring period (24 hours). Verify the payment independently before changing the status or refunding it.';
    /** Policy Speed choice => confirmations. */
    public const POLICY_SPEEDS = ['SPEED_MEDIUM' => 1, 'SPEED_LOWMEDIUM' => 2, 'SPEED_LOW' => 6];

    private ?Store $store = null;
    /** @var array<string, Api> */
    private array $apis = [];
    private ?\Closure $clock = null;
    private ?\Closure $sleeper = null;
    private ?float $batchStart = null;

    /** @var array<int, true> rows with an event that failed in this pass */
    private array $untold = [];
    /** @var array<string, array> history answers read while an address was chosen, by address */
    private array $scanned = [];

    private int $minConfirmations = 1;
    private float $tolerancePct = self::DEFAULT_TOLERANCE_PCT;
    private bool $testMode;
    private string $key;
    private string $apiBaseUrl;
    /** @var ?\Closure(string): int decimals of a currency */
    private ?\Closure $decimals;

    /**
     * @param array{xpub?: string, tpub?: string, test_mode?: bool, policy_speed?: string, tolerance?: string|float, api_base_url?: string, decimals?: \Closure} $config
     *
     * @throws ConfigError when a setting cannot work
     */
    public function __construct(private Host $host, private Platform $platform, array $config)
    {
        if (!extension_loaded('gmp')) {
            throw new ConfigError('Bitcoin SV (BSV) needs the PHP GMP extension.');
        }
        $this->testMode = !empty($config['test_mode']);
        $this->key = trim((string) ($config[$this->testMode ? 'tpub' : 'xpub'] ?? ''));
        if ($this->key === '') {
            throw new ConfigError($this->testMode ? 'Enter the Test account extended public key (tpub).' : 'Enter the Account extended public key (xpub).');
        }
        Keys::validateExtendedPublicKey($this->key, $this->testMode);

        $tol = trim((string) ($config['tolerance'] ?? ''));
        if ($tol === '') {
            $this->tolerancePct = self::DEFAULT_TOLERANCE_PCT;
        } elseif (is_numeric($tol) && (float) $tol >= 0.0 && (float) $tol <= self::MAX_TOLERANCE_PCT) {
            $this->tolerancePct = (float) $tol;
        } else {
            throw new ConfigError('Underpayment Tolerance (%) must be a number from 0 to 100.');
        }

        $speed = trim((string) ($config['policy_speed'] ?? ''));
        if ($speed === '') {
            $this->minConfirmations = self::POLICY_SPEEDS['SPEED_MEDIUM'];
        } elseif (isset(self::POLICY_SPEEDS[$speed])) {
            $this->minConfirmations = self::POLICY_SPEEDS[$speed];
        } else {
            throw new ConfigError('Choose a Policy Speed.');
        }
        $this->apiBaseUrl = (string) ($config['api_base_url'] ?? '');
        $this->decimals = $config['decimals'] ?? null;
    }

    /** Tests only: a fixed clock and no real waits. */
    public function useClock(\Closure $clock, ?\Closure $sleeper = null): void
    {
        $this->clock = $clock;
        $this->sleeper = $sleeper;
        $this->apis = [];
    }

    public function confirmations(): int
    {
        return $this->minConfirmations;
    }

    // ------------------------------------------------------------------
    // Small helpers
    // ------------------------------------------------------------------

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }

    private function network(): string
    {
        return $this->testMode ? 'test' : 'main';
    }

    private function xpubFingerprint(): string
    {
        return substr(hash('sha256', $this->key), 0, 16);
    }

    public function store(): Store
    {
        return $this->store ??= new Store($this->host);
    }

    private function api(): Api
    {
        return $this->apiFor($this->network());
    }

    /**
     * One API client for each network, so that every row is checked on its own chain.
     */
    private function apiFor(?string $network): Api
    {
        $network = $network === 'test' ? 'test' : 'main';
        if (!isset($this->apis[$network])) {
            $api = new Api($this->host, $network, $this->apiBaseUrl);
            if ($this->clock !== null) {
                $api->useClock($this->clock);
                if ($this->sleeper !== null) {
                    $api->useSleeper($this->sleeper);
                }
            }
            $this->apis[$network] = $api;
        }

        return $this->apis[$network];
    }

    private function log(string $level, string $message, string ...$args): void
    {
        try {
            $this->host->log($level, vsprintf($message, $args));
        } catch (\Throwable) {
            // A failed log write is ignored.
        }
    }

    private static function bsv(?int $sats): ?string
    {
        return $sats === null ? null : number_format($sats / self::SATOSHIS_PER_BSV, 8, '.', '');
    }

    /** A fiat amount with the decimals of its currency, 2 for a currency that is not known. */
    private function moneyFormat(float $amount, ?string $currency): string
    {
        $digits = 2;
        if ($this->decimals !== null && $currency !== null && $currency !== '') {
            try {
                $digits = max(0, min(8, (int) ($this->decimals)($currency)));
            } catch (\Throwable) {
                $digits = 2;
            }
        }

        return number_format($amount, $digits, '.', '');
    }

    private function orderLockName(int $orderId): string
    {
        return 'ord:' . $orderId;
    }

    /** The invoice of a row, as the platform sees it now. Throws when it cannot be read: nothing is decided then. */
    private function order(int $orderId): ?array
    {
        return $this->platform->order($orderId);
    }

    private static function payable(?array $order): bool
    {
        return $order !== null && ($order['state'] ?? '') === 'payable';
    }

    /** Tells the platform. Never throws. */
    private function event(array $row, string $event, string $text, array $payment = []): bool
    {
        try {
            $done = $this->platform->event((int) $row['order_id'], $event, $text, $payment);
        } catch (\Throwable $e) {
            $this->log('warning', 'Bitcoin SV (BSV): could not update invoice #%s: %s', (string) $row['order_id'], $e->getMessage());
            $done = false;
        }
        if (!$done) {
            $this->untold[(int) $row['id']] = true;
        }

        return $done;
    }

    private function note(array $row, string $text): bool
    {
        return $this->event($row, 'note', $text);
    }

    // ------------------------------------------------------------------
    // Payment page
    // ------------------------------------------------------------------

    /**
     * The customer asks to pay. When the current payment request of the invoice is finished (the invoice was paid
     * and has a balance again, or the request ended short, late, unconfirmed or dropped), the payment page starts a new one
     * with a new address. The old address stays watched. A request that still waits for its payment is kept.
     */
    public function startPayment(int $orderId): void
    {
        $store = $this->store();
        $store->ensureSchema();
        if ($store->findInvoiceRow($orderId, $this->network()) === null || !self::payable($this->order($orderId))) {
            return;
        }
        $lock = $this->orderLockName($orderId);
        if (!$store->lock($lock, 5)) {
            return;
        }
        try {
            $row = $store->findInvoiceRow($orderId, $this->network());
            if ($row !== null && $this->finished($row)) {
                $store->updateInvoiceRow((int) $row['id'], ['replaced' => 1]);
            }
        } finally {
            $store->unlock($lock);
        }
    }

    private function finished(array $row): bool
    {
        $state = (string) $row['state'];
        if ($state === 'paid' || ($state === 'review' && !empty($row['outcome']))) {
            return true;
        }

        if ($this->store()->listOutputs((int) $row['id']) === []) {
            // The merchant changed the key and nothing was paid to the address of the old one.
            return (string) $row['xpub_fp'] !== $this->xpubFingerprint();
        }

        // The payment was dropped and the price has run out: this request gets no new price.
        return in_array($state, ['open', 'expired'], true) && $row['quote_at'] !== null
            && $this->now() > (int) $row['quote_at'] + self::QUOTE_TTL
            && $this->presentOutputs((int) $row['id']) === [];
    }

    /**
     * The view of the payment page of an invoice: issues the address and sets the price when needed.
     */
    public function pageView(int $orderId): array
    {
        $this->store()->ensureSchema();
        $order = $this->order($orderId);
        $existing = $this->store()->findInvoiceRow($orderId, $this->network());
        if (!self::payable($order)) {
            if ($existing !== null) {
                return $this->viewForBrowser($this->viewFromStored($existing, $order));
            }

            return $this->plainView('closed', ($order['state'] ?? '') === 'paid' ? 'closed_paid' : 'closed_other');
        }
        if ((float) $order['total'] <= 0) {
            return $this->plainView('unavailable', 'zero_total');
        }
        if ($existing === null && empty($order['selected'])) {
            return $this->plainView('closed', 'closed_other');
        }

        $row = $existing ?? $this->issueAddress($orderId);
        if ($row === null) {
            return $this->plainView('not_ready', 'not_ready_chain');
        }

        $startedAt = $this->now();
        $view = $this->checkRow($row, 'page');
        $row = $this->store()->findInvoiceRowById((int) $row['id']) ?? $row;
        if ($row['state'] === 'open') {
            $locked = $this->store()->lock($this->orderLockName($orderId), 0);
            if ($locked) {
                try {
                    $row = $this->store()->findInvoiceRowById((int) $row['id']) ?? $row;
                    if (in_array((string) $row['state'], ['open', 'expired'], true) && count($this->store()->listOutputs((int) $row['id'])) === 0) {
                        $order = $this->order($orderId);
                        if (self::payable($order)) {
                            $before = $row['quote_at'] ?? null;
                            // Without a fresh answer a client who paid already could be asked to pay again.
                            $row = $this->ensureQuote($row, $order, (int) ($row['last_check_ok_at'] ?? 0) >= $startedAt - self::PAGE_RECHECK_MIN_AGE);
                            if (($row['quote_at'] ?? null) !== $before) {
                                $view = $this->viewFromStored($row, $order, ['_history_ok' => true]);
                            }
                        }
                    }
                } finally {
                    $this->store()->unlock($this->orderLockName($orderId));
                }
            }
        }

        return $this->viewForBrowser($view);
    }

    /**
     * The state of one invoice for the script of the payment page. Reads and checks the chain within the usual limits.
     *
     * @return array the page view, or ['stale' => true] when a new price is asked for an invoice without a payment row
     */
    public function pollView(int $orderId, string $action): array
    {
        $this->store()->ensureSchema();
        $row = $orderId > 0 ? $this->store()->findInvoiceRow($orderId, $this->network()) : null;
        if ($row === null) {
            // No address could be given out yet: the open page tries again, as a reload would.
            return $orderId > 0 && $action === '' ? $this->pageView($orderId) : ['stale' => true];
        }
        $mode = $action === 'requote' ? 'requote' : 'poll';
        if ($action === 'requote' && !$this->requoteDue($row)) {
            // A new price is only possible for an open row without a payment, after the old one expired.
            return $this->viewForBrowser($this->viewFromStored($row));
        }
        $startedAt = $this->now();
        $view = $this->checkRow($row, $mode);
        if ($action === 'requote') {
            $view = $this->requoteIfAllowed($row, $view, $startedAt);
        }

        return $this->viewForBrowser($view);
    }

    /** Internal keys (they start with an underscore) never leave the server. */
    private function viewForBrowser(array $view): array
    {
        foreach (array_keys($view) as $k) {
            if (is_string($k) && str_starts_with($k, '_')) {
                unset($view[$k]);
            }
        }

        return $view;
    }

    private function plainView(string $state, string $msg): array
    {
        return [
            'v' => 1, 'state' => $state, 'delayed' => false, 'now' => $this->now(), 'deadline' => null,
            'address' => null, 'currency' => null, 'fiat_total' => null, 'rate' => null, 'rate_currency' => null, 'quote_bsv' => null,
            'received_bsv' => '0.00000000', 'due_bsv' => null, 'uri' => null, 'qr' => null, 'qr_address' => null,
            'confirmations' => $this->minConfirmations, 'msg' => $msg,
            'retry_in' => $state === 'not_ready' ? 60 : 0, 'can_requote' => false, 'refreshes' => false,
            'dropped' => false, 'txid' => null, 'outcome' => null,
        ];
    }

    // ------------------------------------------------------------------
    // Address issue, baseline, quote
    // ------------------------------------------------------------------

    private function issueAddress(int $orderId): ?array
    {
        $store = $this->store();
        $network = $this->network();
        $row = $store->findInvoiceRow($orderId, $network);
        if ($row !== null) {
            return $row;
        }

        $fp = $this->xpubFingerprint();
        $lockName = 'alloc:' . $fp;
        if (!$store->lock($lockName, 10)) {
            return null;
        }

        try {
            $row = $store->findInvoiceRow($orderId, $network);
            if ($row !== null) {
                return $row;
            }

            $max = $store->maxIndex($fp);
            try {
                $index = $this->firstUnusedIndex($fp, $max === null ? 0 : $max + 1);
            } catch (TemporaryError) {
                // The history of the next address cannot be read. No address is shown and the page waits.
                return null;
            }

            $address = Keys::deriveAddressFromXpub($this->key, 0, $index, $this->testMode);
            $stamp = date('Y-m-d H:i:s');
            try {
                $id = $store->insertInvoiceRow([
                    'order_id' => $orderId,
                    'network' => $network,
                    'attempt' => $store->nextAttempt($orderId, $network),
                    'xpub_fp' => $fp,
                    'addr_index' => $index,
                    'address' => $address,
                    'state' => 'new',
                    'next_check_at' => 0,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ]);
            } catch (\Throwable $e) {
                $existing = $store->findInvoiceRow($orderId, $network);
                if ($existing !== null) {
                    return $existing;
                }
                throw $e;
            }

            return $store->findInvoiceRowById($id);
        } finally {
            $store->unlock($lockName);
        }
    }

    /**
     * The first index from $start on whose address has no transaction at all. Used addresses are
     * skipped and never shown. At most 30 addresses are read in one call of this method, and the
     * place reached is kept, so a wallet with many used addresses is passed over a few calls.
     *
     * @throws TemporaryError when a history cannot be read in full
     */
    private function firstUnusedIndex(string $fp, int $start): int
    {
        $api = $this->api();
        $progressKey = 'bsv_gateway.next.' . $this->network() . '.' . $fp;
        $saved = $api->cacheGet($progressKey);
        if (is_numeric($saved) && (int) $saved > $start) {
            $start = (int) $saved;
        }
        $index = $start;
        for ($chunk = 0; $chunk < 3; $chunk++) {
            $addresses = [];
            for ($i = 0; $i < 10 && $index + $i <= Keys::MAX_INDEX; $i++) {
                $addresses[$index + $i] = Keys::deriveAddressFromXpub($this->key, 0, $index + $i, $this->testMode);
            }
            if ($addresses === []) {
                break;
            }
            $hist = $api->historyAll(array_values($addresses));
            foreach ($addresses as $at => $address) {
                $h = $hist[$address] ?? null;
                if ($h === null || empty($h['ok']) || !($h['complete'] ?? true)) {
                    throw new TemporaryError('The chain data provider returned no complete history for the address.');
                }
                if ($h['unconfirmed'] === [] && $h['confirmed'] === []) {
                    $this->scanned[$address] = $h;

                    return $at;
                }
                $index = $at + 1;
            }
            $api->cachePut($progressKey, $index, 30 * 86400);
        }
        if ($index > Keys::MAX_INDEX) {
            throw new ConfigError('The address range of this xpub is used up. Use a new xpub.');
        }

        throw new TemporaryError('Many addresses of this xpub are already used. The search goes on at the next try.');
    }

    /**
     * Records the chain height and the transactions already at the address.
     * The address is shown to nobody before this succeeds.
     *
     * @throws TemporaryError
     */
    private function ensureBaseline(array $row): array
    {
        $api = $this->apiFor((string) $row['network']);
        $address = (string) $row['address'];
        $hist = $this->scanned[$address] ?? null;
        unset($this->scanned[$address]);
        $hist ??= $api->historyAll([$address])[$address] ?? null;
        if ($hist === null || empty($hist['ok']) || !($hist['complete'] ?? true)) {
            // A provider that cannot see the mempool cannot set the baseline.
            throw new TemporaryError('The chain data provider returned no complete history for the address.');
        }
        $tip = $api->tipHeight();
        $txids = array_values(array_unique(array_merge($hist['unconfirmed'], array_map('strval', array_keys($hist['confirmed'])))));
        $now = $this->now();
        $this->store()->updateInvoiceRow((int) $row['id'], [
            'baseline_txids' => json_encode(array_slice($txids, 0, 1000)),
            'issued_height' => $tip,
            'issued_at' => $now,
            'last_check_ok_at' => $now,
            'next_check_at' => $now + self::RECHECK_ACTIVE,
            'check_errors' => 0,
            'last_error' => null,
            'state' => 'open',
        ]);

        return $this->store()->findInvoiceRowById((int) $row['id']);
    }

    private function ensureQuote(array $row, array $order, bool $allowRequote): array
    {
        $store = $this->store();
        $now = $this->now();
        $total = (float) $order['total'];
        $currency = strtoupper((string) $order['currency']);

        $need = $row['quote_sats'] === null;
        if (!$need && $allowRequote && count($store->listOutputs((int) $row['id'])) === 0) {
            $settled = (int) $row['quote_at'] + self::QUOTE_TTL;
            $need = ($now > $settled && (int) ($row['last_check_ok_at'] ?? 0) > $settled)
                || $currency !== (string) $row['quote_currency']
                || abs((float) $row['quote_fiat'] - $total) >= 0.005
                || (string) $order['amount_currency'] !== (string) $row['order_currency']
                || abs((float) $row['order_fiat'] - (float) $order['amount']) >= 0.005;
        }
        if (!$need) {
            return $row;
        }

        $quoted = $this->api()->rateQuote($currency);
        if ($quoted === null) {
            return $row;
        }
        $rate = $quoted['rate'];
        $hadQuote = $row['quote_sats'] !== null;

        $store->updateInvoiceRow((int) $row['id'], [
            'quote_sats' => max(1, (int) ceil($total / $rate * self::SATOSHIS_PER_BSV - 1e-6)),
            'quote_fiat' => number_format(round($total, 2), 2, '.', ''),
            'quote_currency' => $currency,
            'quote_rate' => rtrim(rtrim(number_format($rate, 10, '.', ''), '0'), '.'),
            'quote_source' => $quoted['source'],
            'quote_at' => $now,
            'order_fiat' => number_format(round((float) $order['amount'], 2), 2, '.', ''),
            'order_currency' => (string) $order['amount_currency'],
            'dropped_at' => null,
            // An address that gets a price is watched, whatever the cron did in the meantime.
            'state' => 'open',
        ]);
        $row = $store->findInvoiceRowById((int) $row['id']);
        if ($hadQuote) {
            // An invoice that was marked expired waits for payment again.
            $this->event($row, 'requoted', '');
        }

        return $row;
    }

    // ------------------------------------------------------------------
    // Checks
    // ------------------------------------------------------------------

    /**
     * Checks one invoice row under its lock. Returns the status view.
     * Modes: page, poll, requote, admin.
     */
    private function checkRow(array $row, string $mode): array
    {
        $store = $this->store();
        $lock = $this->orderLockName((int) $row['order_id']);
        // A payment page that is opened twice at once: the second one waits for the address and the price of the first.
        $wait = $mode === 'page' && ($row['state'] === 'new' || $row['quote_sats'] === null) ? 10 : 0;
        if (!$store->lock($lock, $wait)) {
            $fresh = $store->findInvoiceRowById((int) $row['id']) ?? $row;

            return $this->viewFromStored($fresh, null, ['retry_in' => 5]);
        }

        try {
            return $this->checkLocked($row, $mode);
        } finally {
            $store->unlock($lock);
        }
    }

    private function shouldCall(array $row, string $mode, int $now): bool
    {
        $last = (int) ($row['last_check_ok_at'] ?? 0);
        $errors = (int) $row['check_errors'];
        $due = $now >= (int) $row['next_check_at'];

        return match ($mode) {
            'page' => $errors === 0 ? $now - $last >= self::PAGE_RECHECK_MIN_AGE : $due,
            'poll' => $due,
            'requote' => $now - $last >= self::ACTION_RECHECK_MIN_AGE && ($errors === 0 || $due),
            default => true,
        };
    }

    private function checkLocked(array $row, string $mode): array
    {
        $store = $this->store();
        $now = $this->now();
        $row = $this->finishRecorded($store->findInvoiceRowById((int) $row['id']) ?? $row);
        $order = $this->order((int) $row['order_id']);
        $state = (string) $row['state'];
        if (self::awaitsNote($row)) {
            return $this->buildView($row, $this->evaluateRow($row, $order), ['delayed' => true, '_history_ok' => false]);
        }

        $payable = self::payable($order);
        if ($state === 'closed' && $payable && $this->presentOutputs((int) $row['id']) === []) {
            // The invoice can be paid again.
            $row = $this->reopen($row);
            $state = (string) $row['state'];
        }
        if ($state === 'paid' || $state === 'closed') {
            return $this->viewFromStored($row, $order);
        }
        if ($state === 'review') {
            if (in_array($mode, ['admin', 'page'], true) && $payable && empty($row['outcome'])) {
                // The merchant set the invoice back to waiting for payment.
                $row = $this->reopen($row);
            } else {
                return $this->viewFromStored($row, $order);
            }
        }
        if (!$payable) {
            $row = $this->refreshThenClose($row, $order, $mode);

            return $this->viewFromStored($row, $order);
        }
        if ($state === 'expired') {
            $store->updateInvoiceRow((int) $row['id'], ['state' => 'open']);
            $row = $store->findInvoiceRowById((int) $row['id']);
        }

        $flags = ['mode' => $mode, 'checked' => false, 'resolved' => null, 'delayed' => false, 'history_ok' => false];

        if ($row['state'] === 'new') {
            if ((int) $row['check_errors'] > 0 && $now < (int) $row['next_check_at'] && $mode !== 'admin') {
                return $this->notReadyView($row, 'not_ready_chain');
            }
            try {
                $row = $this->ensureBaseline($row);
                $flags['history_ok'] = true;
                $flags['baseline'] = true;
            } catch (TemporaryError $e) {
                $row = $this->noteTemporary($row, $e);

                return $this->notReadyView($row, 'not_ready_chain');
            }
        } elseif ($this->shouldCall($row, $mode, $now)) {
            $flags['checked_at'] = $this->now();
            try {
                $address = (string) $row['address'];
                $hist = $this->apiFor((string) $row['network'])->historyAll([$address])[$address] ?? null;
                if ($hist === null || empty($hist['ok'])) {
                    throw new TemporaryError('The chain data provider returned no history for the address.');
                }
                [$row, $resolved] = $this->processHistory($row, $hist, null);
                $complete = (bool) ($hist['complete'] ?? true);
                if (!$complete) {
                    // Only a confirmed-only provider answered: show the delay and ask again later.
                    $row = $this->noteTemporary($row, new TemporaryError('Only a provider that sees confirmed payments answered.'));
                    $flags['delayed'] = true;
                }
                // An incomplete answer keeps the wait that noteTemporary() set.
                $flags['checked'] = $complete;
                $flags['resolved'] = $resolved;
                $flags['history_ok'] = $resolved;
            } catch (TemporaryError $e) {
                $row = $this->noteTemporary($row, $e);
                $flags['delayed'] = true;
            }
        } elseif ((int) $row['check_errors'] > 0) {
            $flags['delayed'] = true;
        }

        return $this->evaluateAndSettle($row, $order, $flags);
    }

    /**
     * A finished row waits for its payment again: the payments on it are judged again, and get their note or record
     * again. The state comes last, so that a stop in between is made good by the next check.
     */
    private function reopen(array $row): array
    {
        $store = $this->store();
        foreach ($store->listOutputs((int) $row['id']) as $o) {
            if ((int) $o['counted'] !== 1 && (int) $o['noted'] === 1) {
                $store->updateOutput((int) $o['id'], ['noted' => 0]);
            }
        }
        $store->updateInvoiceRow((int) $row['id'], [
            // Without a baseline the address was never shown: it is read first, as for a new row.
            'state' => $row['issued_at'] === null ? 'new' : 'open',
            'outcome' => null,
            'watch_until' => null,
            'next_check_at' => 0,
        ]);

        return $store->findInvoiceRowById((int) $row['id']) ?? $row;
    }

    private function noteTemporary(array $row, TemporaryError $e): array
    {
        $errors = (int) $row['check_errors'] + 1;
        $backoff = min(300, 15 * (2 ** min($errors, 10)));
        $backoff = max($backoff, min(300, $e->getRetryAfter()));
        $this->store()->updateInvoiceRow((int) $row['id'], [
            'check_errors' => $errors,
            'next_check_at' => $this->now() + $backoff,
            'last_error' => substr($e->getMessage(), 0, 255),
        ]);

        return $this->store()->findInvoiceRowById((int) $row['id']);
    }

    /**
     * Applies one successful history reply. $txs is a shared transaction
     * lookup from the batch, or null to fetch what is needed.
     *
     * @return array{0: array, 1: bool} [row, resolved]
     *
     * @throws TemporaryError
     */
    private function processHistory(array $row, array $hist, ?array $txs): array
    {
        $fetch = $this->txidsToFetch($row, $hist);
        if ($fetch !== [] && $txs === null) {
            $txs = $this->apiFor((string) $row['network'])->txDetails($fetch);
        }
        $resolved = $this->applyChainData($row, $hist, $txs ?? []) && ($hist['complete'] ?? true);

        return [$this->store()->findInvoiceRowById((int) $row['id']), $resolved];
    }

    /**
     * @return array<string, ?int> txid => height (null when unconfirmed)
     */
    private function candidates(array $row, array $hist): array
    {
        $baseline = array_flip(self::decodeList($row['baseline_txids'] ?? null));
        $floor = $row['issued_height'] === null ? 0 : (int) $row['issued_height'];
        $out = [];
        foreach ($hist['unconfirmed'] as $txid) {
            if (!isset($baseline[$txid])) {
                $out[$txid] = null;
            }
        }
        foreach ($hist['confirmed'] as $txid => $height) {
            $txid = (string) $txid;
            if (!isset($baseline[$txid]) && (int) $height > $floor) {
                $out[$txid] = (int) $height;
            }
        }

        return $out;
    }

    /**
     * @return list<array>
     */
    private function presentOutputs(int $rowId): array
    {
        return array_values(array_filter(
            $this->store()->listOutputs($rowId),
            static fn (array $o): bool => (int) $o['present'] === 1
        ));
    }

    private static function decodeList(?string $json): array
    {
        $list = $json === null || $json === '' ? [] : json_decode($json, true);

        return is_array($list) ? array_values($list) : [];
    }

    /**
     * Writes presence flags and returns the txids that need a lookup.
     *
     * @return list<string>
     */
    private function txidsToFetch(array $row, array $hist): array
    {
        $store = $this->store();
        $now = $this->now();
        $cand = $this->candidates($row, $hist);
        $known = array_flip(self::decodeList($row['nomatch_txids'] ?? null));
        $changed = [];

        $complete = (bool) ($hist['complete'] ?? true);
        foreach ($store->listOutputs((int) $row['id']) as $o) {
            $txid = (string) $o['txid'];
            $known[$txid] = true;
            $present = array_key_exists($txid, $cand) ? 1 : 0;
            if ($present === 1) {
                $fields = ['present' => 1, 'last_seen_at' => $now, 'missing_since' => null];
                if ($cand[$txid] === null) {
                    // Not in a block (any more).
                    $fields += ['height' => null, 'block_time' => null];
                }
                if (((int) $o['present'] === 0 || (string) ($row['invalid_txid'] ?? '') === $txid) && !$this->outputReturned($row, $o)) {
                    continue;
                }
                if ((int) $o['present'] === 0) {
                    // Its confirmations are counted again too.
                    $fields['conf6_at'] = null;
                }
                $store->updateOutput((int) $o['id'], $fields);
            } elseif (!$complete) {
                // An answer that cannot see the mempool never marks a payment as gone.
                continue;
            } elseif ($o['missing_since'] === null) {
                // One answer without the payment is not enough to drop it.
                $store->updateOutput((int) $o['id'], ['missing_since' => $now]);
            } elseif ((int) $o['present'] === 1 && !empty($o['conf6_at'])) {
                // 6 confirmations were reached: the watch of this payment is over.
                continue;
            } elseif ((int) $o['present'] === 1 && $now - (int) $o['missing_since'] >= self::MISSING_AFTER) {
                if ((string) $row['state'] !== 'paid' && (int) $row['credited'] !== 1) {
                    // A payment that did not settle an invoice stops counting.
                    // Here and below the mark comes after the note: until the merchant is told, the next check does it again.
                    if ($this->outputDropped($row, $o)) {
                        $store->updateOutput((int) $o['id'], ['present' => 0]);
                    }
                    continue;
                }
                // The provider that answered no longer lists a payment that settled an invoice. The providers are
                // asked for the transaction itself before it counts as gone.
                $onChain = $this->transactionOnChain($row, $txid, isset($hist['source']) ? (string) $hist['source'] : null);
                if ($onChain === true) {
                    $store->updateOutput((int) $o['id'], ['missing_since' => null]);
                } elseif ($onChain === false && $this->outputGone($row, $txid)) {
                    $store->updateOutput((int) $o['id'], ['present' => 0]);
                }
            }
            if ($present === 1) {
                $stored = $o['height'] === null ? null : (int) $o['height'];
                if ($stored !== $cand[$txid]) {
                    $changed[$txid] = true;
                }
            }
        }

        $confirmed = [];
        $unconfirmed = [];
        foreach ($cand as $txid => $height) {
            if (isset($known[$txid])) {
                continue;
            }
            if ($height === null) {
                $unconfirmed[] = $txid;
            } else {
                $confirmed[$txid] = $height;
            }
        }
        asort($confirmed);
        sort($unconfirmed);
        $list = array_merge(array_map('strval', array_keys($confirmed)), $unconfirmed, array_map('strval', array_keys($changed)));

        return array_slice(array_values(array_unique($list)), 0, self::MAX_NEW_TXIDS_PER_CHECK);
    }

    /**
     * Asks the other providers whether the transaction is still on the chain (mempool or block).
     * Null when no provider could be asked: the payment then stays as it is and is looked at again.
     */
    private function transactionOnChain(array $row, string $txid, ?string $except): ?bool
    {
        try {
            return $this->apiFor((string) $row['network'])->findTransaction($txid, $except);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A recorded output is no longer on the chain. A payment that settled the invoice flags the invoice invalid for
     * the merchant. Money that came after the payment only gets a note.
     */
    private function outputGone(array $row, string $txid): bool
    {
        if ((string) $row['state'] !== 'paid' && (int) $row['credited'] !== 1) {
            return true;
        }
        $outputs = array_values(array_filter(
            $this->store()->listOutputs((int) $row['id']),
            static fn (array $o): bool => (string) $o['txid'] === $txid
        ));
        $counted = array_filter($outputs, static fn (array $o): bool => (int) $o['counted'] === 1);
        if ($outputs !== [] && $counted === []) {
            $sats = array_sum(array_map(static fn (array $o): int => (int) $o['sats'], $outputs));

            return $this->note($row, sprintf(
                'Bitcoin SV (BSV) transaction reverted or dropped: %s BSV to %s (tx %s). It came after the payment of this invoice. If it was kept as the client\'s credit, remove that credit.',
                self::bsv($sats),
                (string) $row['address'],
                $txid
            ));
        }
        try {
            $store = $this->store();
            $current = $store->findInvoiceRowById((int) $row['id']) ?? $row;
            if (!empty($current['invalid_at']) && (string) $current['invalid_txid'] === $txid) {
                // Another output of the same transaction was already reported.
                return true;
            }
            if (!$this->event($row, 'invalid', self::invalidMessage($txid))) {
                return false;
            }
            $store->updateInvoiceRow((int) $row['id'], ['invalid_at' => $this->now(), 'invalid_txid' => $txid]);

            return true;
        } catch (\Throwable $e) {
            $this->log('warning', 'Could not record the invalid BSV payment: %s', $e->getMessage());

            return false;
        }
    }

    /**
     * A payment that was reported as gone is on the chain again. False when the merchant could not be told yet.
     */
    private function outputReturned(array $row, array $o): bool
    {
        $txid = (string) $o['txid'];
        if ((int) $o['counted'] !== 1) {
            return (int) $o['noted'] !== 1 || $this->note($row, sprintf(
                'Bitcoin SV (BSV) transaction %s is on the chain again: %s BSV to %s.',
                $txid,
                self::bsv((int) $o['sats']),
                (string) $row['address']
            ));
        }
        $store = $this->store();
        $current = $store->findInvoiceRowById((int) $row['id']) ?? $row;
        $flagged = (string) ($current['invalid_txid'] ?? '') === $txid;
        if (!$flagged) {
            foreach ($store->listOutputs((int) $row['id']) as $other) {
                if ((int) $other['id'] !== (int) $o['id'] && (string) $other['txid'] === $txid && (int) $other['present'] === 1) {
                    // Told with another output of the same transaction.
                    return true;
                }
            }
        }
        if (!$this->event($row, 'valid_again', 'Payment valid again: transaction ' . $txid . ' is back on the chain.')) {
            return false;
        }
        if ($flagged) {
            $store->updateInvoiceRow((int) $row['id'], ['invalid_at' => null, 'invalid_txid' => null]);
        }

        return true;
    }

    private static function invalidMessage(string $txid): string
    {
        return 'Payment invalid: transaction ' . $txid . ' is no longer on the chain. Do not deliver until it is back on the chain.';
    }

    private static function paidOverMessage(int $sats, float $fiat, string $currency): string
    {
        return 'Paid over: ' . $sats . ' satoshis (' . number_format($fiat, 2, '.', '') . ' ' . $currency . ') more than due.';
    }

    /**
     * A payment that was seen and then dropped out of the answers of the data services while the invoice is unpaid:
     * the invoice gets a note, and the payment page shows a line about it.
     */
    private function outputDropped(array $row, array $o): bool
    {
        try {
            if (!$this->note($row, sprintf(
                'Bitcoin SV (BSV) transaction reverted or dropped: %s BSV to %s (tx %s). Invoice remains unpaid.',
                self::bsv((int) $o['sats']),
                (string) $row['address'],
                (string) $o['txid']
            ))) {
                return false;
            }
            $this->store()->updateInvoiceRow((int) $row['id'], ['dropped_at' => $this->now()]);

            return true;
        } catch (\Throwable $e) {
            $this->log('warning', 'Could not record the dropped BSV payment: %s', $e->getMessage());

            return false;
        }
    }

    /**
     * Records new outputs. Returns true when every candidate txid is known.
     */
    private function applyChainData(array $row, array $hist, array $txs): bool
    {
        $store = $this->store();
        $now = $this->now();
        $cand = $this->candidates($row, $hist);
        $outputs = $store->listOutputs((int) $row['id']);
        $byKey = [];
        $knownTx = [];
        foreach ($outputs as $o) {
            $byKey[$o['txid'] . ':' . $o['vout']] = $o;
            $knownTx[(string) $o['txid']] = true;
        }
        $nomatch = self::decodeList($row['nomatch_txids'] ?? null);
        $nomatchSet = array_flip($nomatch);
        $nomatchChanged = false;
        $script = '76a914' . Keys::addressToPubKeyHashHex((string) $row['address']) . '88ac';

        foreach ($txs as $txid => $tx) {
            $txid = strtolower((string) ($tx['txid'] ?? $txid));
            if (!array_key_exists($txid, $cand) || !is_array($tx)) {
                continue;
            }

            $self = false;
            foreach ((array) ($tx['vin'] ?? []) as $in) {
                if (isset($in['txid'], $in['vout']) && isset($byKey[strtolower((string) $in['txid']) . ':' . (int) $in['vout']])) {
                    $self = true;
                    break;
                }
            }
            if ($self) {
                $nomatchSet[$txid] = true;
                $nomatchChanged = true;
                continue;
            }

            $confirmedTx = (int) ($tx['confirmations'] ?? 0) >= 1;
            $height = $confirmedTx ? (int) ($tx['blockheight'] ?? ($cand[$txid] ?? 0)) : null;
            if ($height === 0) {
                $height = $cand[$txid] ?? null;
            }
            $blockTime = $confirmedTx ? (int) ($tx['blocktime'] ?? $tx['time'] ?? 0) : null;
            if ($blockTime === 0) {
                $blockTime = null;
            }

            $matched = false;
            $new = [];
            foreach ((array) ($tx['vout'] ?? []) as $idx => $out) {
                $hex = strtolower((string) ($out['scriptPubKey']['hex'] ?? ''));
                $value = $out['value'] ?? 0;
                if ($hex !== $script || !is_numeric($value) || (float) $value <= 0) {
                    continue;
                }
                $matched = true;
                $vout = (int) ($out['n'] ?? $idx);
                $sats = (int) round((float) $value * self::SATOSHIS_PER_BSV);
                $key = $txid . ':' . $vout;
                if (isset($byKey[$key])) {
                    continue;
                }
                $stamp = date('Y-m-d H:i:s');
                $new[] = [
                    'bsv_invoice_id' => (int) $row['id'],
                    'txid' => $txid,
                    'vout' => $vout,
                    'sats' => $sats,
                    'first_seen_at' => $now,
                    'prev_check_at' => $row['last_check_ok_at'] === null ? null : (int) $row['last_check_ok_at'],
                    'last_seen_at' => $now,
                    'present' => 1,
                    'height' => null,
                    'block_time' => null,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ];
                $byKey[$key] = ['txid' => $txid, 'vout' => $vout];
            }
            foreach ($store->insertOutputs($new) as $key) {
                $this->log('warning', 'Bitcoin SV (BSV) output %s was already recorded for another invoice and is not counted again.', $key);
            }
            if ($matched) {
                // The block comes last: until then the transaction is read again, so no output of it is missed.
                foreach ($store->listOutputs((int) $row['id']) as $o) {
                    if ((string) $o['txid'] === $txid) {
                        $store->updateOutput((int) $o['id'], ['height' => $height, 'block_time' => $blockTime]);
                    }
                }
            }
            $knownTx[$txid] = true;
            if (!$matched) {
                $nomatchSet[$txid] = true;
                $nomatchChanged = true;
            }
        }

        if ($nomatchChanged) {
            $list = array_slice(array_map('strval', array_keys($nomatchSet)), -200);
            $store->updateInvoiceRow((int) $row['id'], ['nomatch_txids' => json_encode($list)]);
        }
        if (!empty($hist['more']) && empty($row['last_error'])) {
            $this->log('warning', 'The chain data provider returned more history pages for address %s than were read.', (string) $row['address']);
        }
        foreach (array_keys($cand) as $txid) {
            if (!isset($knownTx[(string) $txid]) && !isset($nomatchSet[(string) $txid])) {
                return false;
            }
        }
        foreach ($store->listOutputs((int) $row['id']) as $o) {
            if ($o['height'] === null && isset($cand[(string) $o['txid']])) {
                // The history names a block, but the transaction itself could not be read yet.
                return false;
            }
        }

        return true;
    }

    // ------------------------------------------------------------------
    // Evaluation, view, settlement
    // ------------------------------------------------------------------

    /**
     * The block of an output. Null while it is in none, and also while the last answer did not list the payment: it
     * may have left the chain, so new blocks do not count for it.
     */
    private static function blockOf(array $o): ?int
    {
        return $o['height'] === null || $o['missing_since'] !== null ? null : (int) $o['height'];
    }

    /**
     * $checkOkAt is the time at which the check that answered in full was asked, or null when there was none.
     *
     * @return array{eval: array, outputs: list<array>, total: float, currency: string, quote: ?array, any_outputs: bool, tip: ?int}
     */
    private function evaluateRow(array $row, array $order, ?int $checkOkAt = null): array
    {
        $now = $this->now();
        $lastCheckOkAt = $row['last_check_ok_at'] === null ? null : (int) $row['last_check_ok_at'];
        if ($checkOkAt !== null) {
            $lastCheckOkAt = max($lastCheckOkAt ?? 0, $checkOkAt);
        }
        // The payment is judged against the amount the customer was asked for, also when the invoice changed since.
        $total = $row['quote_sats'] === null ? (float) $order['total'] : (float) $row['quote_fiat'];
        $currency = $row['quote_sats'] === null ? strtoupper((string) $order['currency']) : (string) $row['quote_currency'];
        $allOutputs = $this->store()->listOutputs((int) $row['id']);
        $outputs = array_values(array_filter($allOutputs, static fn (array $o): bool => (int) $o['present'] === 1));
        $quote = $row['quote_sats'] === null ? null : [
            'sats' => (int) $row['quote_sats'],
            'fiat' => (float) $row['quote_fiat'],
            'currency' => (string) $row['quote_currency'],
            'at' => (int) $row['quote_at'],
        ];
        $tip = null;
        if ($this->minConfirmations >= 2 && $outputs !== []) {
            try {
                $tip = $this->apiFor((string) $row['network'])->tipHeight();
            } catch (TemporaryError) {
                // Without the chain height no payment has enough confirmations yet.
            }
        }
        $eval = Rules::evaluate(
            $quote,
            $total,
            $currency,
            array_map(static fn (array $o): array => [
                'txid' => (string) $o['txid'],
                'vout' => (int) $o['vout'],
                'sats' => (int) $o['sats'],
                'first_seen_at' => (int) $o['first_seen_at'],
                'prev_check_at' => $o['prev_check_at'] === null ? null : (int) $o['prev_check_at'],
                'height' => self::blockOf($o),
            ], $outputs),
            $this->minConfirmations,
            $this->tolerancePct,
            $now,
            $tip,
            $lastCheckOkAt
        );

        return [
            'eval' => $eval, 'outputs' => $outputs, 'total' => $total, 'currency' => $currency, 'quote' => $quote,
            'any_outputs' => $allOutputs !== [], 'tip' => $tip,
        ];
    }

    private function evaluateAndSettle(array $row, array $order, array $flags): array
    {
        $store = $this->store();
        $now = $this->now();
        $mode = (string) $flags['mode'];

        if ($row['quote_sats'] === null && $mode !== 'batch') {
            $row = $this->ensureQuote($row, $order, false);
        }
        // Not the time of now: recording the payment of another invoice of the same cron pass can take minutes.
        $checkOkAt = !empty($flags['checked']) && $flags['resolved'] ? (int) $flags['checked_at'] : null;
        $ev = $this->evaluateRow($row, $order, $checkOkAt);
        $eval = $ev['eval'];
        $receivedBefore = (int) $row['received_sats'];

        $fields = [
            'received_sats' => (int) $eval['received_sats'],
            'confirmed_sats' => (int) $eval['confirmed_sats'],
        ];
        if (!empty($flags['checked'])) {
            if ($flags['resolved']) {
                $fields['last_check_ok_at'] = $checkOkAt;
                $fields['check_errors'] = 0;
                $fields['last_error'] = null;
                $fields['next_check_at'] = $now + ($eval['state'] === 'seen' ? self::RECHECK_SEEN : self::RECHECK_ACTIVE);
            } else {
                $fields['next_check_at'] = $now + 5;
            }
        }
        $store->updateInvoiceRow((int) $row['id'], $fields);
        $row = $store->findInvoiceRowById((int) $row['id']);

        if (in_array($eval['state'], ['short', 'late'], true) && $row['state'] === 'open') {
            $row = $this->finishUnsettled($row, $ev, (string) $eval['state']);

            return $this->viewFromStored($row, $order, ['_history_ok' => false]);
        }
        if ($eval['state'] === 'seen' && $row['state'] === 'open' && $row['quote_at'] !== null
            && (int) $row['last_check_ok_at'] > (int) $row['quote_at'] + self::QUOTE_TTL + self::MONITOR
            && ($this->minConfirmations < 2 || $ev['tip'] !== null)
            && array_filter($ev['outputs'], static fn (array $o): bool => $o['missing_since'] !== null) === []) {
            // A full payment in time that did not get its confirmations within the monitoring period, as a check
            // after its end shows.
            $row = $this->finishUnsettled($row, $ev, 'unconfirmed');

            return $this->viewFromStored($row, $order, ['_history_ok' => false]);
        }
        if (!empty($eval['paid']) && $row['state'] === 'open') {
            $row = $this->settle($row, $ev);
            if (in_array($row['state'], ['paid', 'review', 'closed'], true)) {
                return $this->viewFromStored($row, $order, ['_history_ok' => !empty($flags['history_ok'])]);
            }
            $flags['delayed'] = true;
            $ev = $this->evaluateRow($row, $order, $checkOkAt);
        } elseif ($eval['state'] === 'seen' && $row['state'] === 'open' && (int) $eval['received_sats'] !== $receivedBefore) {
            // The full amount reached the address in time: the invoice waits for the confirmations.
            $this->event($row, 'seen', $this->recordNote($row, $ev));
        } elseif ($mode === 'batch' && $row['state'] === 'open' && $eval['state'] === 'expired' && empty($ev['any_outputs'])) {
            // The invoice expired with no payment and nobody has the payment page open.
            $this->event($row, 'expired', sprintf(
                'Bitcoin SV (BSV) price expired without payment to %s. The address is watched for 24 hours; the client can open the payment page again for a new price.',
                (string) $row['address']
            ));
        }

        $row = $store->findInvoiceRowById((int) $row['id']);

        return $this->buildView($row, $ev, [
            'delayed' => !empty($flags['delayed']),
            '_history_ok' => !empty($flags['history_ok']),
        ]);
    }

    private function viewFromStored(array $row, ?array $order = null, array $flags = []): array
    {
        if ($order === null) {
            $order = $this->order((int) $row['order_id']);
        }
        $state = (string) $row['state'];
        if (in_array($state, ['paid', 'closed', 'review'], true) || !self::payable($order)) {
            $paid = $state === 'paid' || ($order !== null && ($order['state'] ?? '') === 'paid');
            $view = $this->plainView('closed', $paid ? 'closed_paid' : 'closed_other');
            if ($state === 'paid') {
                $view = $this->plainView('paid', 'paid');
                $view['received_bsv'] = self::bsv((int) $row['received_sats']);
            }
            // outcome: "short" (the invoice expired with a partial payment), "late" (the full amount
            // arrived, part of it after the invoice expired) or "unconfirmed" (a full payment in time that did not get
            // its confirmations within the monitoring period). The invoice stays unpaid in all three.
            $view['outcome'] = $row['outcome'] ?? null;
            $view['txid'] = $this->firstTxid($row);
            if (!$paid && in_array($view['outcome'], ['short', 'late', 'unconfirmed'], true)) {
                $view['msg'] = 'closed_' . $view['outcome'];
                if ($this->presentOutputs((int) $row['id']) === []) {
                    // Its payments were dropped since: the client can pay again.
                    $view['msg'] = 'invoice_expired';
                    $view['dropped'] = true;
                }
            }

            return $view + ['_history_ok' => false];
        }
        if ($state === 'new') {
            return $this->notReadyView($row, 'not_ready_chain');
        }

        return $this->buildView($row, $this->evaluateRow($row, $order), $flags + ['delayed' => (int) $row['check_errors'] > 0]);
    }

    /** The transaction id of the first payment recorded for the row, or null. */
    private function firstTxid(array $row): ?string
    {
        $present = $this->presentOutputs((int) $row['id']);

        return $present === [] ? null : (string) $present[0]['txid'];
    }

    private function notReadyView(array $row, string $msg): array
    {
        $view = $this->plainView('not_ready', $msg);
        $errors = (int) $row['check_errors'];
        if ($errors > 0) {
            $view['retry_in'] = max(20, (int) $row['next_check_at'] - $this->now());
        }

        return $view + ['_history_ok' => false];
    }

    /**
     * @param array{eval: array, outputs: list<array>, total: float, currency: string, quote: ?array} $ev
     */
    private function buildView(array $row, array $ev, array $flags): array
    {
        $eval = $ev['eval'];
        $now = $this->now();
        $state = (string) $eval['state'];
        $hasOutputs = $ev['outputs'] !== [];

        if ($ev['quote'] === null) {
            return $this->notReadyView($row, 'not_ready_rate');
        }
        if (in_array($state, ['short', 'late'], true)) {
            // The row is finished by evaluateAndSettle(). Until then the page shows no address.
            $view = $this->plainView('closed', 'closed_' . $state);
            $view['outcome'] = $state;
            $view['txid'] = $this->firstTxid($row);

            return $view + ['_history_ok' => false];
        }
        if ($state === 'waiting' && !$hasOutputs && empty($eval['quote_valid'])) {
            $state = 'expired';
        }
        $finalizing = false;
        if ($state === 'paid') {
            // The invoice is marked paid only by settle(); until then the customer sees "finalizing".
            $state = 'seen';
            $finalizing = true;
        }

        $showAddress = in_array($state, ['waiting', 'partial', 'seen'], true);
        $due = $eval['due_sats'];
        if ($state === 'seen' && ($due === null || $due <= 0)) {
            $due = $ev['quote']['sats'];
        }
        $uri = null;
        $qr = null;
        $qrAddress = null;
        if ($showAddress && $due !== null && $due > 0) {
            $uri = 'bitcoin:' . $row['address'] . '?sv&amount=' . number_format($due / self::SATOSHIS_PER_BSV, 8, '.', '');
            $qr = Qr::bits($uri);
            $qrAddress = Qr::bits((string) $row['address']);
        }

        // Same rule as requoteDue(): no new price while any output is recorded, present or not. A new price is
        // possible from the first successful check after the invoice expired.
        $canRequote = $state === 'expired' && !$hasOutputs && empty($ev['any_outputs']) && $ev['quote'] !== null
            && $now > (int) $row['quote_at'] + self::QUOTE_TTL
            && (int) ($row['last_check_ok_at'] ?? 0) > (int) $row['quote_at'] + self::QUOTE_TTL;
        $msg = match ($state) {
            'seen' => $finalizing ? 'finalizing' : 'seen',
            // No new price is ever possible once an output was recorded: the invoice has expired.
            'expired' => empty($ev['any_outputs']) ? 'expired' : 'invoice_expired',
            default => $state,
        };

        $delayed = !empty($flags['delayed']);
        $retry = match ($state) {
            'waiting', 'partial', 'expired' => 20,
            'seen' => 60,
            'paid' => 0,
            default => 60,
        };
        if ($delayed && $state !== 'paid') {
            $retry = max(self::RECHECK_ACTIVE, (int) $row['next_check_at'] - $now);
        }
        if (isset($flags['retry_in'])) {
            $retry = (int) $flags['retry_in'];
        }

        return [
            'v' => 1,
            'state' => $state,
            'delayed' => $delayed,
            'now' => $now,
            'deadline' => in_array($state, ['waiting', 'partial'], true) ? $eval['deadline'] : null,
            'address' => $showAddress ? (string) $row['address'] : null,
            'currency' => $ev['currency'],
            'fiat_total' => $this->moneyFormat($ev['total'], $ev['currency']),
            'rate' => $showAddress && $row['quote_rate'] !== null ? $this->moneyFormat((float) $row['quote_rate'], (string) $row['quote_currency']) : null,
            'rate_currency' => (string) ($row['quote_currency'] ?? ''),
            'quote_bsv' => $showAddress ? self::bsv($ev['quote']['sats']) : null,
            'received_bsv' => self::bsv((int) $eval['received_sats']),
            'due_bsv' => $showAddress ? self::bsv($due) : null,
            'uri' => $uri,
            'qr' => $qr,
            'qr_address' => $qrAddress,
            'confirmations' => $this->minConfirmations,
            'msg' => $msg,
            'retry_in' => $retry,
            'can_requote' => $canRequote,
            // The price of a waiting row with no output ever recorded is set again when its countdown ends.
            'refreshes' => $state === 'waiting' && empty($ev['any_outputs']),
            'dropped' => !empty($row['dropped_at']) && !$hasOutputs,
            'txid' => $this->firstTxid($row),
            '_history_ok' => !empty($flags['_history_ok']),
        ];
    }

    /** The payment record for the merchant: address, amounts, price and outputs. */
    private function recordNote(array $row, array $ev): string
    {
        $required = $this->minConfirmations;
        $tip = $ev['tip'] ?? null;
        $note = sprintf(
            'Bitcoin SV (BSV) payment to %s. Received %s BSV of %s BSV.',
            $row['address'],
            self::bsv((int) $ev['eval']['received_sats']),
            self::bsv($ev['quote'] === null ? 0 : $ev['quote']['sats'])
        );
        if ($row['quote_rate'] !== null) {
            $note .= sprintf(
                ' Rate: 1 BSV = %s %s (%s, %s).',
                $this->moneyFormat((float) $row['quote_rate'], (string) $row['quote_currency']),
                (string) $row['quote_currency'],
                ($row['quote_source'] ?? null) === 'bananablocks' ? 'BananaBlocks' : 'CoinGecko',
                date('Y-m-d H:i:s', (int) $row['quote_at'])
            );
        }
        $note .= ' Outputs: ';
        $first = true;
        foreach (array_values($ev['outputs']) as $i => $o) {
            $block = self::blockOf($o);
            if ($block === null) {
                $state = 'unconfirmed, 0 / ' . $required . ' confirmations';
            } else {
                // The count stops at the confirmations required.
                $count = $tip === null ? 1 : max(1, (int) $tip - $block + 1);
                $state = 'block ' . $block . ', ' . min($required, $count) . ' / ' . $required . ' confirmations';
            }
            $entry = ($first ? '' : '; ') . $o['txid'] . ':' . $o['vout'] . ' ' . $o['sats'] . ' sats (' . $state . ')';
            if (strlen($note) + strlen($entry) > 3000) {
                $note .= '; and ' . (count($ev['outputs']) - $i) . ' more';
                break;
            }
            $note .= $entry;
            $first = false;
        }

        return $note . $this->flagNotes($row);
    }

    /** The lines of the flags that are set on a row, for the end of the record. */
    private function flagNotes(array $row): string
    {
        $out = '';
        if (!empty($row['invalid_at']) && !empty($row['invalid_txid'])) {
            $out .= "\n" . self::invalidMessage((string) $row['invalid_txid']);
        }
        if ((int) ($row['paid_over'] ?? 0) > 0) {
            $out .= "\n" . self::paidOverMessage((int) $row['paid_over'], (float) ($row['paid_over_fiat'] ?? 0), (string) ($row['quote_currency'] ?? ''));
        }

        return $out;
    }

    /**
     * The price expired and the invoice is still unpaid: the payments are short ("short"), the full amount arrived
     * with part of it after the price expired ("late"), or a full payment in time did not get its confirmations
     * within the monitoring period ("unconfirmed"). The invoice gets the matching status and record, and the
     * row stops asking the customer to pay.
     */
    private function finishUnsettled(array $row, array $ev, string $kind): array
    {
        $store = $this->store();
        $received = (int) $ev['eval']['received_sats'];
        $quoted = (int) $ev['quote']['sats'];
        $list = array_values(array_unique(array_column($ev['outputs'], 'txid')));
        $txids = implode(', ', array_slice($list, 0, 20)) . (count($list) > 20 ? ' and ' . (count($list) - 20) . ' more' : '');
        if ($kind === 'unconfirmed') {
            $text = self::INVALID_TEXT . "\n" . $this->recordNote($row, $ev);
            $this->log('warning', 'Bitcoin SV (BSV) invoice #%s has payments that failed to confirm on time.', (string) $row['order_id']);
        } elseif ($kind === 'late') {
            $text = self::LATE_TEXT . "\n" . $this->recordNote($row, $ev);
        } else {
            $text = sprintf(
                'Bitcoin SV (BSV) underpayment: received %s BSV of %s BSV expected to %s (tx %s). The invoice remains unpaid. Settle it with the client.',
                self::bsv($received),
                self::bsv($quoted),
                (string) $row['address'],
                $txids
            );
        }
        // The note comes first: when it fails, or PHP stops here, the next check writes it again instead of never.
        if (!$this->event($row, $kind, $text)) {
            return $row;
        }
        foreach ($ev['outputs'] as $o) {
            $store->updateOutput((int) $o['id'], ['noted' => 1]);
        }
        $store->updateInvoiceRow((int) $row['id'], [
            'state' => 'review',
            'outcome' => $kind,
            'watch_until' => $this->watchEnd($row),
            'next_check_at' => $this->now() + self::WATCH_INTERVAL,
        ]);

        return $store->findInvoiceRowById((int) $row['id']) ?? $row;
    }

    /** The end of the monitoring of an address: 24 hours after the invoice expired, and at least a few more passes. */
    private function watchEnd(array $row): int
    {
        $base = $row['quote_at'] === null ? $this->now() + self::MONITOR : (int) $row['quote_at'] + self::QUOTE_TTL + self::MONITOR;

        return max($base, $this->now() + 2 * self::WATCH_INTERVAL);
    }

    /**
     * Records the payment on the invoice. The lock of the invoice is held.
     *
     * The row is marked before the platform is asked. If PHP stops while the platform works (it can start other
     * tasks when an invoice is paid), the next check finds the mark and looks whether the payment was recorded.
     */
    private function settle(array $row, array $ev): array
    {
        $store = $this->store();
        $fresh = $this->order((int) $row['order_id']);
        if (!self::payable($fresh)) {
            return $this->closeOrReview($row, $fresh);
        }
        if ((string) $fresh['amount_currency'] !== (string) $row['order_currency']) {
            if (!$this->note($row, 'The currency of the invoice changed after the payment was requested. The payment was not recorded; please review.' . "\n" . $this->recordNote($row, $ev))) {
                return $row;
            }
            foreach ($ev['outputs'] as $o) {
                $store->updateOutput((int) $o['id'], ['noted' => 1]);
            }
            $store->updateInvoiceRow((int) $row['id'], [
                'state' => 'review',
                'outcome' => 'currency',
                'watch_until' => $this->watchEnd($row),
                'next_check_at' => $this->now() + self::WATCH_INTERVAL,
            ]);

            return $store->findInvoiceRowById((int) $row['id']) ?? $row;
        }

        // More satoshis than the price asked for: the invoice is paid as usual and the surplus is noted.
        $over = (int) ($ev['eval']['over_sats'] ?? 0);
        $counted = (array) ($ev['eval']['counted'] ?? []);
        $ref = (string) ($counted[0] ?? '');
        $fields = ['credited' => 1, 'pay_ref' => $ref];
        if ($over > 0 && (int) ($row['paid_over'] ?? 0) === 0) {
            $fields += ['paid_over' => $over, 'paid_over_fiat' => number_format((float) $ev['eval']['over_fiat'], 2, '.', '')];
        }
        // The row comes first: finishRecorded() finds its mark and takes back the marks of the outputs.
        $store->updateInvoiceRow((int) $row['id'], $fields);
        $isCounted = array_flip($counted);
        foreach ($ev['outputs'] as $o) {
            if (isset($isCounted[$o['txid'] . ':' . $o['vout']])) {
                $store->updateOutput((int) $o['id'], ['counted' => 1]);
            }
        }
        $row = $store->findInvoiceRowById((int) $row['id']);

        $text = $this->recordNote($row, $ev);
        if (!$this->event($row, $over > 0 ? 'settled_over' : 'settled', $text, ['id' => $ref, 'amount' => (float) $row['order_fiat']])) {
            if ($this->platform->recorded((int) $row['order_id'], $ref)) {
                // Only the note is missing: the mark stays, and finishRecorded() goes on from it.
                return $row;
            }
            $this->log('warning', 'Bitcoin SV (BSV) settlement of invoice #%s failed. The next check tries again.', (string) $row['order_id']);

            return $this->unmark($row);
        }

        return $this->markPaid($row);
    }

    /** The payment is recorded on the invoice. */
    private function markPaid(array $row): array
    {
        $store = $this->store();
        $store->updateInvoiceRow((int) $row['id'], [
            'credited' => 1,
            'state' => 'paid',
            'paid_at' => $this->now(),
            'watch_until' => $this->watchEnd($row),
            'next_check_at' => $this->now() + self::WATCH_INTERVAL,
        ]);
        $this->log('info', 'Bitcoin SV (BSV) payment settled invoice #%s', (string) $row['order_id']);
        // Money that arrived but was not part of the payment (late, or not confirmed enough) is recorded on its own.
        $row = $store->findInvoiceRowById((int) $row['id']) ?? $row;
        $this->recordStrays($row);

        return $row;
    }

    /** The payment was not recorded on the invoice: its outputs are judged again. */
    private function unmark(array $row): array
    {
        $store = $this->store();
        foreach ($store->listOutputs((int) $row['id']) as $o) {
            if ((int) $o['counted'] === 1) {
                $store->updateOutput((int) $o['id'], ['counted' => 0]);
            }
        }
        $store->updateInvoiceRow((int) $row['id'], ['credited' => 0, 'pay_ref' => null, 'paid_over' => 0, 'paid_over_fiat' => null]);

        return $store->findInvoiceRowById((int) $row['id']) ?? $row;
    }

    /**
     * An open row that carries the mark of settle(): PHP stopped before the answer of the platform was stored.
     */
    private function finishRecorded(array $row): array
    {
        if ((string) $row['state'] !== 'open' || (int) $row['credited'] !== 1) {
            return $row;
        }

        if (!$this->platform->recorded((int) $row['order_id'], (string) $row['pay_ref'])) {
            return $this->unmark($row);
        }
        // Without its note the row keeps its mark, and the next check tries again.
        return $this->note($row, self::stoppedMessage((string) $row['pay_ref']) . $this->flagNotes($row)) ? $this->markPaid($row) : $row;
    }

    /** The payment is recorded, but its note could not be written yet: nothing else is decided about the row. */
    private static function awaitsNote(array $row): bool
    {
        return (string) $row['state'] === 'open' && (int) $row['credited'] === 1;
    }

    private static function stoppedMessage(string $paymentId): string
    {
        return 'The payment ' . $paymentId . ' was recorded, but PHP stopped or reported an error before all the tasks of a paid invoice were done. Check that the invoice is marked paid and that its services are set up.';
    }

    /**
     * Money that is not part of the payment of the invoice. After this engine recorded a payment, more money is
     * recorded as a payment of its own once it is confirmed. In any other case it only gets a note.
     */
    private function recordStray(array $row, array $o): void
    {
        if ((int) $o['noted'] === 1 || (int) $o['counted'] === 1) {
            return;
        }
        // Not the invoice as it was at the start of the pass: recording other payments can take minutes.
        $order = $this->order((int) $row['order_id']);
        $txid = (string) $o['txid'];
        $paymentId = $txid . ':' . (int) $o['vout'];
        if ($this->platform->recorded((int) $row['order_id'], $paymentId)) {
            // Recorded by an earlier check that could not write its note.
            if ($this->note($row, self::stoppedMessage($paymentId))) {
                $this->store()->updateOutput((int) $o['id'], ['noted' => 1]);
            }

            return;
        }
        $amount = self::bsv((int) $o['sats']) . ' BSV to ' . (string) $row['address'] . ' (tx ' . $txid . ', '
            . ($o['height'] === null ? 'unconfirmed' : 'block ' . $o['height']) . ')';
        $state = $order === null ? 'deleted' : (string) $order['state'];
        $paidByGateway = (string) $row['state'] === 'paid' || (int) $row['credited'] === 1;
        $value = $this->orderValue($row, (int) $o['sats']);
        if ($paidByGateway && in_array($state, ['paid', 'payable'], true) && $value >= 0.01
            && (string) $order['amount_currency'] === (string) $row['order_currency']) {
            if (!$this->outputSettled($row, $o)) {
                // Not confirmed enough yet: it is looked at again on the next watch pass.
                return;
            }
            $text = 'Another Bitcoin SV (BSV) payment arrived after the payment of this invoice was recorded: ' . $amount . '. '
                . ($state === 'paid'
                    ? 'The invoice was already paid; this payment is kept as the client\'s credit. Send it back from your wallet if they ask.'
                    : 'It was recorded on the invoice, which had a balance left.');
            if ($this->event($row, 'extra', $text, ['id' => $paymentId, 'amount' => $value])) {
                $this->store()->updateOutput((int) $o['id'], ['noted' => 1]);
            }

            return;
        }
        if ($state === 'paid') {
            $text = 'Bitcoin SV (BSV) payment of ' . $amount . ' was not recorded, because the invoice is already paid. Check whether the client paid twice.';
        } else {
            $outcome = $row['outcome'] ?? null;
            if ($state === 'payable' && in_array($outcome, ['short', 'late'], true)) {
                // A payment after the price expired on an invoice that closed short or late.
                $text = ($outcome === 'late' ? self::LATE_TEXT : self::PARTIAL_TEXT) . ' Payment: ' . $amount . '.';
            } else {
                $status = $order === null ? 'deleted' : (string) ($order['status'] ?? $state);
                $text = 'Bitcoin SV (BSV) payment of ' . $amount . ' arrived while the invoice is "' . $status . '". It was not marked paid; please review.';
            }
        }
        if ($this->note($row, $text)) {
            $this->store()->updateOutput((int) $o['id'], ['noted' => 1]);
        }
    }

    /** What satoshis are worth in the currency of the invoice at the price of the row, 2 decimals. */
    private function orderValue(array $row, int $sats): float
    {
        $quoted = (int) ($row['quote_sats'] ?? 0);
        if ($quoted <= 0 || $row['order_fiat'] === null) {
            return 0.0;
        }

        return round($sats / $quoted * (float) $row['order_fiat'], 2);
    }

    /** An output has the confirmations the Policy Speed asks for, counted from the chain height. */
    private function outputSettled(array $row, array $o): bool
    {
        $block = self::blockOf($o);
        if ($block === null) {
            return false;
        }
        if ($this->minConfirmations <= 1) {
            return true;
        }
        try {
            $tip = $this->apiFor((string) $row['network'])->tipHeight();
        } catch (TemporaryError) {
            return false;
        }

        return $tip - $block + 1 >= $this->minConfirmations;
    }

    /**
     * The invoice cannot be paid with this payment method any more. One last chain check
     * finds money that arrived before the invoice was closed, then the row is
     * closed (nothing received) or sent to review (money received).
     */
    private function refreshThenClose(array $row, ?array $order, string $mode): array
    {
        if ($row['state'] === 'open' && $this->shouldCall($row, $mode, $this->now())) {
            try {
                $address = (string) $row['address'];
                $hist = $this->apiFor((string) $row['network'])->historyAll([$address])[$address] ?? null;
                if ($hist === null || empty($hist['ok'])) {
                    throw new TemporaryError('The chain data provider returned no history for the address.');
                }
                [$row] = $this->processHistory($row, $hist, null);
                if (!($hist['complete'] ?? true)) {
                    // A confirmed-only answer can add a payment but cannot show there is none.
                    return $this->noteTemporary($row, new TemporaryError('Only a provider that sees confirmed payments answered.'));
                }
            } catch (TemporaryError $e) {
                return $this->noteTemporary($row, $e);
            }
        } elseif ($row['state'] === 'open') {
            return $row;
        }

        return $this->closeOrReview($row, $order);
    }

    /**
     * The invoice cannot be paid with this payment method any more.
     */
    private function closeOrReview(array $row, ?array $order): array
    {
        $store = $this->store();
        $present = $this->presentOutputs((int) $row['id']);
        if ($present === []) {
            if ($row['state'] !== 'closed') {
                $store->updateInvoiceRow((int) $row['id'], [
                    'state' => 'closed',
                    'watch_until' => $this->watchEnd($row),
                    'next_check_at' => $this->now() + self::WATCH_INTERVAL,
                ]);
            }

            return $store->findInvoiceRowById((int) $row['id']);
        }
        if ($row['state'] === 'paid') {
            return $row;
        }

        $store->updateInvoiceRow((int) $row['id'], [
            'state' => 'review',
            'watch_until' => $this->watchEnd($row),
            'next_check_at' => $this->now() + self::WATCH_INTERVAL,
        ]);
        $row = $store->findInvoiceRowById((int) $row['id']);
        $this->recordStrays($row);

        return $row;
    }

    private function requoteDue(array $row): bool
    {
        $row = $this->store()->findInvoiceRowById((int) $row['id']) ?? $row;

        return $row['state'] === 'open'
            && $row['quote_at'] !== null
            && $this->now() > (int) $row['quote_at'] + self::QUOTE_TTL
            && $this->store()->listOutputs((int) $row['id']) === [];
    }

    /**
     * A new price is set only when the check made for this request answered and found no payment.
     */
    private function requoteIfAllowed(array $row, array $view, int $startedAt): array
    {
        if (empty($view['can_requote'])) {
            return $view;
        }
        $store = $this->store();
        $lock = $this->orderLockName((int) $row['order_id']);
        if (!$store->lock($lock, 0)) {
            return $view;
        }
        try {
            $row = $store->findInvoiceRowById((int) $row['id']) ?? $row;
            $order = $this->order((int) $row['order_id']);
            if (self::payable($order) && $row['state'] === 'open'
                && (int) ($row['last_check_ok_at'] ?? 0) >= $startedAt - self::ACTION_RECHECK_MIN_AGE
                && $store->listOutputs((int) $row['id']) === []) {
                $row = $this->ensureQuote($row, $order, true);

                return $this->viewFromStored($row, $order, ['_history_ok' => true]);
            }
        } finally {
            $store->unlock($lock);
        }

        return $view;
    }

    // ------------------------------------------------------------------
    // Cron batch
    // ------------------------------------------------------------------

    /**
     * Runs one pass over the pending payments. The platform's cron calls it.
     */
    public function runBatch(): void
    {
        $this->store()->ensureSchema();
        $api = $this->api();
        $store = $this->store();
        $now = $this->now();
        if ($api->cacheGet('bsv_gateway.batch') !== null) {
            return;
        }
        $api->cachePut('bsv_gateway.batch', $now, self::BATCH_MIN_INTERVAL);

        $batchLock = 'batch';
        if (!$store->lock($batchLock, 0)) {
            return;
        }

        $this->batchStart = microtime(true);
        try {
            $this->expireDormant($now);
            $this->runBatchRows($store->listDueRows($now), false);
            $this->runBatchRows($store->listWatchRows($now), true);
        } finally {
            $store->unlock($batchLock);
        }
    }

    /**
     * Checks rows in groups of 20 addresses, one group per network.
     * Watched rows are paid or closed rows that are still checked for money that arrives late.
     *
     * @param list<array> $rows
     */
    private function runBatchRows(array $rows, bool $watch): void
    {
        $store = $this->store();
        $byNetwork = [];
        foreach ($rows as $row) {
            $byNetwork[(string) $row['network']][] = $row;
        }
        $this->batchStart ??= microtime(true);

        foreach ($byNetwork as $network => $networkRows) {
            $api = $this->apiFor((string) $network);
            foreach (array_chunk($networkRows, self::BATCH_CHUNK) as $chunk) {
                if (microtime(true) - $this->batchStart > self::BATCH_SECONDS) {
                    return;
                }
                $locked = [];
                $work = [];
                try {
                    foreach ($chunk as $row) {
                        $name = $this->orderLockName((int) $row['order_id']);
                        if (!$store->lock($name, 0)) {
                            continue;
                        }
                        $locked[] = $name;
                        try {
                            $row = $store->findInvoiceRowById((int) $row['id']) ?? $row;
                            $row = $this->finishRecorded($row);
                            $order = $this->order((int) $row['order_id']);
                            if ($watch) {
                                if (in_array($row['state'], ['paid', 'closed', 'review'], true)) {
                                    $work[(string) $row['address']] = [$row, $order];
                                }
                                continue;
                            }
                            if ($row['state'] !== 'open' || self::awaitsNote($row)) {
                                continue;
                            }
                            if (!self::payable($order)) {
                                $this->refreshThenClose($row, $order, 'admin');
                                continue;
                            }
                        } catch (\Throwable $e) {
                            $this->checkFailed($row, $e);
                            continue;
                        }
                        $work[(string) $row['address']] = [$row, $order];
                    }
                    if ($work === []) {
                        continue;
                    }

                    $checkedAt = $this->now();
                    try {
                        $histories = $api->historyAll(array_keys($work));
                    } catch (TemporaryError $e) {
                        foreach ($work as [$row]) {
                            $this->checkLater($row, $e);
                        }
                        $this->logNoProvider($api);
                        break;
                    }

                    $ready = [];
                    $merged = [];
                    foreach ($work as $address => [$row, $order]) {
                        $h = $histories[$address] ?? null;
                        if ($h === null || empty($h['ok'])) {
                            $this->checkLater($row, new TemporaryError('The chain data provider returned no history for the address.'));
                            continue;
                        }
                        try {
                            $fetch = $this->txidsToFetch($row, $h);
                        } catch (\Throwable $e) {
                            $this->checkFailed($row, $e);
                            continue;
                        }
                        $ready[$address] = [$row, $order, $h];
                        foreach ($fetch as $txid) {
                            $merged[$txid] = true;
                        }
                    }

                    $txs = [];
                    if ($merged !== []) {
                        try {
                            $txs = $api->txDetails(array_slice(array_map('strval', array_keys($merged)), 0, self::MAX_NEW_TXIDS_PER_CHECK));
                        } catch (TemporaryError $e) {
                            foreach ($ready as [$row]) {
                                $this->checkLater($row, $e);
                            }
                            break;
                        }
                    }

                    foreach ($ready as [$row, $order, $h]) {
                        try {
                            $resolved = $this->applyChainData($row, $h, $txs) && ($h['complete'] ?? true);
                            $row = $store->findInvoiceRowById((int) $row['id']);
                            if ($watch) {
                                $this->afterWatch($row, $order, $resolved ? $checkedAt : null);
                                continue;
                            }
                            $delayed = !($h['complete'] ?? true);
                            if ($delayed) {
                                $row = $this->noteTemporary($row, new TemporaryError('Only a provider that sees confirmed payments answered.'));
                            }
                            // An incomplete answer keeps the wait that noteTemporary() set.
                            $this->evaluateAndSettle($row, $order, [
                                'mode' => 'batch', 'checked' => !$delayed, 'checked_at' => $checkedAt, 'resolved' => $resolved,
                                'delayed' => $delayed, 'history_ok' => $resolved,
                            ]);
                        } catch (\Throwable $e) {
                            $this->checkFailed($row, $e);
                        }
                    }
                } finally {
                    foreach ($locked as $name) {
                        $store->unlock($name);
                    }
                }
            }
        }
    }

    /** The check of one row stopped with an error: it waits a little, so that it does not stay first in the list. */
    private function checkFailed(array $row, \Throwable $e): void
    {
        $this->log('warning', 'Bitcoin SV (BSV): the check of invoice #%s stopped: %s', (string) $row['order_id'], $e->getMessage());
        $this->checkLater($row, new TemporaryError('The check stopped with an error.'));
    }

    private function checkLater(array $row, TemporaryError $e): void
    {
        try {
            $this->noteTemporary($row, $e);
        } catch (\Throwable $error) {
            $this->log('warning', 'Bitcoin SV (BSV): invoice #%s could not be updated: %s', (string) $row['order_id'], $error->getMessage());
        }
    }

    /**
     * One error line an hour in the log when no chain data provider answered a cron pass.
     */
    private function logNoProvider(Api $api): void
    {
        $key = 'bsv_gateway.noprovider';
        if ($api->cacheGet($key) !== null) {
            return;
        }
        $api->cachePut($key, 1, 3600);
        $this->log('error', 'Bitcoin SV (BSV): no chain data provider answered. Pending payments are checked again on the next cron run.');
    }

    /**
     * A paid or closed row was checked again. New money gets a note of its own.
     */
    private function afterWatch(array $row, ?array $order, ?int $checkedAt): void
    {
        $store = $this->store();
        $now = $this->now();
        $store->updateInvoiceRow((int) $row['id'], ['next_check_at' => $now + self::WATCH_INTERVAL]);
        $waiting = $row['state'] === 'paid' && $this->trackConfirmations($row);
        $this->recordNewOutputs($row, $order);
        $fresh = $store->findInvoiceRowById((int) $row['id']) ?? $row;
        $fields = [];
        $told = !isset($this->untold[(int) $row['id']]);
        unset($this->untold[(int) $row['id']]);
        if ($checkedAt !== null && $told && ($fresh['state'] === 'open' || $this->unhandledOutputs((int) $row['id']) === [])) {
            // The time of the check comes last: a row whose watch is over is listed until its new money is handled and
            // the merchant is told.
            $fields = ['last_check_ok_at' => $checkedAt, 'check_errors' => 0, 'last_error' => null];
        }
        if ($waiting) {
            // Payments of a paid invoice are read until each has 6 confirmations.
            $fields['watch_until'] = max((int) ($fresh['watch_until'] ?? 0), $now + 2 * self::WATCH_INTERVAL);
        }
        if ($fields !== []) {
            $store->updateInvoiceRow((int) $row['id'], $fields);
        }
    }

    private function recordNewOutputs(array $row, ?array $order): void
    {
        $store = $this->store();
        $present = $this->presentOutputs((int) $row['id']);
        if ($present !== [] && self::payable($order) && ($row['state'] === 'closed' || ($row['state'] === 'review' && empty($row['outcome'])))) {
            // The invoice can be paid again and has money: the normal checks take over.
            $this->reopen($row);

            return;
        }

        // Every output without a note or a record is looked at on each pass: it can be new, be back on the chain,
        // wait for its confirmations, or wait for a note that PHP could not write any more.
        if ($this->unhandledOutputs((int) $row['id']) === []) {
            return;
        }

        $received = array_sum(array_map(static fn (array $o): int => (int) $o['sats'], $present));
        $store->updateInvoiceRow((int) $row['id'], [
            'received_sats' => $received,
            'state' => $row['state'] === 'paid' ? 'paid' : 'review',
        ]);
        $row = $store->findInvoiceRowById((int) $row['id']);
        if (($row['outcome'] ?? null) === 'short' && $row['state'] === 'review' && self::payable($order) && $row['quote_sats'] !== null) {
            $row = $this->rejudgeShort($row, $order);
            if ($row === null || $row['state'] !== 'review') {
                // The next pass goes on.
                return;
            }
        }
        $this->recordStrays($row);
    }

    /** The outputs on the chain that are not part of a payment and have no note or record yet. */
    private function unhandledOutputs(int $rowId): array
    {
        return array_values(array_filter(
            $this->presentOutputs($rowId),
            static fn (array $o): bool => (int) $o['counted'] !== 1 && (int) $o['noted'] !== 1
        ));
    }

    /** One note or record for each output on the chain that has none yet. */
    private function recordStrays(array $row): void
    {
        foreach ($this->presentOutputs((int) $row['id']) as $o) {
            try {
                $this->recordStray($row, $o);
            } catch (\Throwable $e) {
                $this->log('warning', 'Could not write the BSV payment record: %s', $e->getMessage());
            }
        }
    }

    /**
     * New money reached a row that closed short: all its payments are judged again. When they now reach the amount,
     * the row is recorded as paid late. When the money in time alone reaches it (a payment was dropped for a while and
     * is back), the row is opened again and the normal checks decide. Null when the note could not be written.
     */
    private function rejudgeShort(array $row, array $order): ?array
    {
        $ev = $this->evaluateRow($row, $order);
        $received = (int) $ev['eval']['received_sats'];
        $minAccept = $ev['eval']['min_accept'] ?? null;
        if ($minAccept === null || $received < (int) $minAccept) {
            return $row;
        }
        if ((int) ($ev['eval']['on_time_sats'] ?? 0) >= (int) $minAccept
            && (string) $order['amount_currency'] === (string) $row['order_currency'] && (float) $order['amount'] + 0.005 >= (float) $row['order_fiat']) {
            // With a lower balance something was already added to the invoice: then the merchant decides.
            return $this->reopen($row);
        }
        if (!$this->event($row, 'late', self::LATE_TEXT . "\n" . $this->recordNote($row, $ev))) {
            return null;
        }
        $this->store()->updateInvoiceRow((int) $row['id'], ['outcome' => 'late']);

        return $this->store()->findInvoiceRowById((int) $row['id']) ?? $row;
    }

    /**
     * Every settling output of a paid invoice is read on each watch pass until it has 6 confirmations.
     * The time of the sixth confirmation is recorded, and the output is not counted again after that.
     *
     * @return bool true while an output still waits for its sixth confirmation
     */
    private function trackConfirmations(array $row): bool
    {
        $store = $this->store();
        $pending = array_values(array_filter(
            $this->presentOutputs((int) $row['id']),
            static fn (array $o): bool => empty($o['conf6_at'])
        ));
        if ($pending === []) {
            return false;
        }
        try {
            $tip = $this->apiFor((string) $row['network'])->tipHeight();
        } catch (TemporaryError) {
            return true;
        }
        $waiting = false;
        foreach ($pending as $o) {
            $block = self::blockOf($o);
            if ($block !== null && $tip - $block + 1 >= self::SETTLED_CONFIRMATIONS) {
                $store->updateOutput((int) $o['id'], ['conf6_at' => $this->now()]);
            } else {
                $waiting = true;
            }
        }

        return $waiting;
    }

    /**
     * An address without any payment is monitored until 24 hours after the invoice expired. Then it is left alone.
     */
    private function expireDormant(int $now): void
    {
        $store = $this->store();
        $monitored = self::QUOTE_TTL + self::MONITOR;
        foreach ($store->listStaleOpenRows($now - $monitored, $monitored) as $row) {
            $lock = $this->orderLockName((int) $row['order_id']);
            if (!$store->lock($lock, 0)) {
                // The payment page works on it: it is looked at on the next pass.
                continue;
            }
            try {
                $fresh = $store->findInvoiceRowById((int) $row['id']);
                if ($fresh !== null && (string) $fresh['state'] === 'open' && $fresh['quote_at'] === $row['quote_at']
                    && $this->presentOutputs((int) $row['id']) === []) {
                    $store->updateInvoiceRow((int) $row['id'], ['state' => 'expired']);
                }
            } catch (\Throwable $e) {
                $this->checkFailed($row, $e);
            } finally {
                $store->unlock($lock);
            }
        }
    }

    // ------------------------------------------------------------------
    // Setup check
    // ------------------------------------------------------------------

    /**
     * The checks of the Test setup button: the key, an optional address of the merchant's wallet, the tables,
     * the chain data providers and the price of each shop currency.
     *
     * @return list<array{name: string, ok: ?bool, message: string, details?: list<string>, marks?: list<array{label: string, ok: bool}>}>
     */
    public function testSetup(string $sampleAddress = ''): array
    {
        $checks = [];
        $add = static function (string $name, ?bool $ok, string $message, array $extra = []) use (&$checks): void {
            $checks[] = ['name' => $name, 'ok' => $ok, 'message' => $message] + $extra;
        };

        $add($this->testMode ? 'tpub' : 'xpub', true, 'Valid for ' . ($this->testMode ? 'the test network' : 'the live network') . '.');

        $sample = trim($sampleAddress);
        if ($sample !== '') {
            $matches = false;
            for ($i = 0; $i < 10 && !$matches; $i++) {
                $matches = $sample === Keys::deriveAddressFromXpub($this->key, 0, $i, $this->testMode);
            }
            if ($matches) {
                $add('Your address', true, 'This address matches your xpub.');
            } else {
                $add('Your address', false, 'This address is not one of m/0/0 to m/0/9 of this xpub. Check that you pasted the account xpub of this wallet.');
            }
        }

        try {
            $this->store()->ensureSchema();
            $add('Tables', true, '');
        } catch (\Throwable $e) {
            // The data lines below still run.
            $add('Tables', false, $e->getMessage());
        }

        $api = $this->api();
        $answered = false;
        $details = [];
        foreach ($api->providers() as $p) {
            if (!$p->supportsNetwork()) {
                continue;
            }
            try {
                $api->probe($p->name());
                $answered = true;
            } catch (TemporaryError $e) {
                $text = $e->getMessage();
                $details[] = str_starts_with($text, $p->label()) ? $text : $p->label() . ': ' . $text;
            } catch (\Throwable) {
                $details[] = $p->label() . ': No answer.';
            }
        }
        $add('Blockchain data', $answered, '', ['details' => $details]);

        try {
            $codes = array_values(array_unique(array_filter(
                array_map(static fn ($c): string => strtoupper(trim((string) $c)), $this->host->currencyCodes()),
                static fn (string $c): bool => $c !== ''
            )));
            $marks = [];
            $details = [];
            $errors = [];
            $quotes = $codes === [] ? [] : $api->freshQuotes($codes, $errors);
            foreach ($codes as $code) {
                $quote = $quotes[$code] ?? null;
                $marks[] = ['label' => $code, 'ok' => $quote !== null];
                if ($quote === null) {
                    $details[] = $code . ': ' . implode(' ', $errors[$code] ?? []);
                }
            }
            $add('Price feed', $details === [] && $marks !== [], '', ['marks' => $marks, 'details' => $details]);
        } catch (\Throwable $e) {
            $add('Price feed', false, $e->getMessage());
        }

        return $checks;
    }
}
