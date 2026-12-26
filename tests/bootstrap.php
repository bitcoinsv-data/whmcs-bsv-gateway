<?php

declare(strict_types=1);

/**
 * Test helpers. Nothing here needs a network, a WHMCS install or a licence.
 */

require_once __DIR__ . '/whmcs.php';
require_once __DIR__ . '/../modules/gateways/bitcoinsv.php';
if (!bitcoinsv_load()) {
    fwrite(STDERR, strip_tags(bitcoinsv_requirements()) . "\n");
    exit(1);
}

use BsvData\Gateway\Engine;
use BsvData\Gateway\Keys;
use BsvData\Gateway\Whmcs\WhmcsHost;
use BsvData\Gateway\Whmcs\WhmcsPlatform;

const TEST_XPUB = 'xpub6DSnuwAMMBJWm4XLXkTedi9j3yWFC7SNrD8AqNcgrCa79pZYYjGjSRJ1KTj9XqpCJt7JEfzaioWenqahJus47TCpxZvKtQK17GDMyFV44dM';
const OTHER_XPUB = 'xpub68Gmy5EdvgibQVfPdqkBBCHxA5htiqg55crXYuXoQRKfDBFA1WEjWgP6LHhwBZeNK1VTsfTFUHCdrfp1bgwQ9xv5ski8PX9rL2dZXvgGDnw';
const TEST_TPUB = 'tpubD8eQVK4Kdxg3gHrF62jGP7dKVCoYiEB8dFSpuTawkL5YxTus5j5pf83vaKnii4bc6v2NVEy81P2gYrJczYne3QNNwMTS53p5uzDyHvnw2jm';
const ADDRESS_0 = '1NuJN3KFU3L18DM4aH667FzYF81JzCAUYa';
/** 10.00 USD at 14 USD for 1 BSV, rounded up. */
const Q_SATS = 71_428_572;

$GLOBALS['bsv_test'] = ['passed' => 0, 'failed' => 0, 'name' => ''];

function assertTrue(bool $condition, string $label): void
{
    if ($condition) {
        $GLOBALS['bsv_test']['passed']++;
        echo "[PASS] {$label}\n";
    } else {
        $GLOBALS['bsv_test']['failed']++;
        echo "[FAIL] {$label}\n";
    }
}

function assertEquals(mixed $expected, mixed $actual, string $label): void
{
    assertTrue($expected === $actual, sprintf('%s (expected: %s, got: %s)', $label, var_export($expected, true), var_export($actual, true)));
}

function assertThrows(callable $fn, string $expectedSubstring, string $label, ?int $code = null): void
{
    try {
        $fn();
        assertTrue(false, $label . ' (no exception thrown)');
    } catch (Throwable $e) {
        $ok = str_contains($e->getMessage(), $expectedSubstring) && ($code === null || $e->getCode() === $code);
        assertTrue($ok, sprintf('%s (got message: %s, code %d)', $label, $e->getMessage(), $e->getCode()));
    }
}

function callPrivate(object|string $target, string $method, mixed ...$args): mixed
{
    $ref = new ReflectionMethod($target, $method);

    return $ref->isStatic() ? $ref->invoke(null, ...$args) : $ref->invoke($target, ...$args);
}

/** The blockchain and the price services, with the answers of the real ones. */
class FakeChain
{
    public int $tip = 977_800;
    public int $now = 0;
    private int $seq = 0;
    /** @var array<string, array{outs: list<array{string, int}>, height: ?int, time: int, vin: list<array{string, int}>, dropped: bool}> */
    public array $txs = [];
    /** @var array<string, list<int>> call => HTTP statuses of the next answers (0: no answer) */
    public array $fail = [];
    /** @var array<string, float> */
    public array $rates = ['USD' => 14.0, 'EUR' => 12.6, 'JPY' => 2100.0];
    /** @var list<string> */
    public array $log = [];

    public function addTx(array $outs, ?int $height = null, ?int $time = null, array $vin = []): string
    {
        $txid = hash('sha256', 'fake-tx-' . ++$this->seq);
        $this->txs[$txid] = ['outs' => $outs, 'height' => $height, 'time' => $time ?? $this->now, 'vin' => $vin, 'dropped' => false];

        return $txid;
    }

    public function count(string $contains): int
    {
        return count(array_filter($this->log, static fn (string $url): bool => str_contains($url, $contains)));
    }

    public function failNext(string $call, int $status, int $count = 1): void
    {
        $this->fail[$call] = array_merge($this->fail[$call] ?? [], array_fill(0, $count, $status));
    }

    /** @return array{0: int, 1: mixed} status and JSON */
    public function answer(string $method, string $url, ?array $json): array
    {
        $this->log[] = $url;
        if (str_contains($url, 'coingecko.com')) {
            if (!empty($this->fail['rate'])) {
                return [array_shift($this->fail['rate']), null];
            }
            $list = preg_match('/vs_currencies=([a-zA-Z,%]+)/', $url, $m) ? explode(',', urldecode($m[1])) : ['usd'];
            $prices = [];
            foreach ($list as $code) {
                if (isset($this->rates[strtoupper($code)])) {
                    $prices[$code] = $this->rates[strtoupper($code)];
                }
            }

            return [200, $prices === [] ? new stdClass() : ['bitcoin-cash-sv' => $prices]];
        }
        if (!str_contains($url, 'whatsonchain.com')) {
            return [503, null];
        }
        $call = match (true) {
            str_contains($url, '/addresses/history/all') => 'history',
            str_ends_with($url, '/txs') => 'txs',
            str_ends_with($url, '/chain/info') => 'chain',
            default => '',
        };
        if (!empty($this->fail[$call])) {
            return [array_shift($this->fail[$call]), null];
        }

        return match ($call) {
            'history' => [200, array_map($this->history(...), $json['addresses'])],
            'txs' => [200, array_values(array_filter(array_map($this->tx(...), $json['txids'])))],
            'chain' => [200, ['chain' => 'main', 'blocks' => $this->tip]],
            default => [404, null],
        };
    }

    private function history(string $address): array
    {
        $lists = ['unconfirmed' => [], 'confirmed' => []];
        foreach ($this->txs as $txid => $tx) {
            if (!$tx['dropped'] && in_array($address, array_column($tx['outs'], 0), true)) {
                $lists[$tx['height'] === null ? 'unconfirmed' : 'confirmed'][] = ['tx_hash' => $txid, 'height' => $tx['height'] ?? 0];
            }
        }

        return ['address' => $address, 'unconfirmed' => ['result' => $lists['unconfirmed'], 'error' => ''], 'confirmed' => ['result' => $lists['confirmed'], 'error' => '']];
    }

    private function tx(string $txid): ?array
    {
        $tx = $this->txs[$txid] ?? null;
        if ($tx === null || $tx['dropped']) {
            return null;
        }
        $vout = [];
        foreach ($tx['outs'] as $n => [$address, $sats]) {
            $vout[] = ['value' => $sats / 1e8, 'n' => $n, 'scriptPubKey' => ['hex' => '76a914' . Keys::addressToPubKeyHashHex($address) . '88ac']];
        }
        $out = [
            'txid' => $txid, 'locktime' => 0, 'vout' => $vout,
            'vin' => array_map(static fn (array $v): array => ['txid' => $v[0], 'vout' => $v[1], 'sequence' => 0xFFFFFFFF], $tx['vin']),
        ];
        if ($tx['height'] !== null) {
            $out += ['confirmations' => max(1, $this->tip - $tx['height'] + 1), 'blockheight' => $tx['height'], 'blocktime' => $tx['time'], 'time' => $tx['time']];
        }

        return $out;
    }
}

/** The host of the gateway with the fake chain and a clock that the test moves. */
class TestHost extends WhmcsHost
{
    public int $time = 1_800_000_000;

    public function __construct(public FakeChain $chain)
    {
        $chain->now = $this->time;
    }

    protected function now(): int
    {
        return $this->time;
    }

    public function http(string $method, string $url, ?array $json, int $timeout, int $maxDuration): array
    {
        [$status, $body] = $this->chain->answer($method, $url, $json);

        return ['status' => $status, 'body' => $body === null ? '' : (string) json_encode($body), 'headers' => []];
    }

    public function forget(string $key): void
    {
        $this->query('DELETE FROM `mod_bitcoinsv_cache` WHERE `k` = :k', ['k' => $key]);
    }
}

/** One WHMCS with the gateway active, a chain and a clock. */
class Rig
{
    public FakeChain $chain;
    public TestHost $host;
    public Engine $engine;

    public function __construct(array $settings = [])
    {
        Whmcs::reset($settings + ['xpub' => TEST_XPUB]);
        $this->chain = new FakeChain();
        $this->host = new TestHost($this->chain);
        $this->host->ensureCacheTable();
        (new ReflectionProperty(\BsvData\Gateway\Whmcs\Module::class, 'host'))->setValue(null, $this->host);
        $this->configure($settings + ['xpub' => TEST_XPUB]);
    }

    /** A new engine with these settings, as every request makes one. */
    public function configure(array $settings): void
    {
        $this->engine = new Engine($this->host, new WhmcsPlatform($this->host), [
            'xpub' => $settings['xpub'] ?? '', 'tpub' => $settings['tpub'] ?? '', 'test_mode' => !empty($settings['testMode']),
            'policy_speed' => $settings['policySpeed'] ?? '', 'tolerance' => $settings['underpaymentTolerance'] ?? '',
            'decimals' => fn (string $code): int => $this->host->decimals($code),
        ]);
        $this->engine->useClock(fn (): int => $this->host->time, fn (int $micro) => $this->advance(1));
    }

    public function advance(int $seconds): void
    {
        $this->host->time += $seconds;
        $this->chain->now = $this->host->time;
    }

    /** A new invoice, opened with the Pay Now button. Returns the address. */
    public function open(int $id, float $total = 10.0, int $client = 1): string
    {
        Whmcs::invoice($id, $total, $client);

        return (string) $this->press($id)['address'];
    }

    /** The Pay Now button: the POST, then the page. */
    public function press(int $id): array
    {
        $this->engine->startPayment($id);

        return $this->engine->pageView($id);
    }

    public function poll(int $id, int $wait = 61, string $action = ''): array
    {
        $this->advance($wait);

        return $this->engine->pollView($id, $action);
    }

    public function cron(int $wait = 61): void
    {
        $this->advance($wait);
        $this->engine->runBatch();
    }

    /** @return ?array the current payment request of an invoice */
    public function row(int $id, string $network = 'main'): ?array
    {
        return $this->engine->store()->findInvoiceRow($id, $network);
    }

    /** @return list<array> */
    public function outputs(int $id): array
    {
        return $this->engine->store()->listOutputs((int) $this->row($id)['id']);
    }

    public function pay(string $address, int $sats, bool $confirm = false): string
    {
        $txid = $this->chain->addTx([[$address, $sats]]);
        if ($confirm) {
            $this->confirm($txid);
        }

        return $txid;
    }

    public function confirm(string $txid, int $blocks = 1): void
    {
        $this->chain->txs[$txid]['height'] = $this->chain->tip + 1;
        $this->chain->txs[$txid]['time'] = $this->host->time;
        $this->blocks($blocks);
    }

    public function blocks(int $count): void
    {
        $this->chain->tip += $count;
        $this->host->forget('bsv_gateway.tip.main');
    }

    public function setRate(float $rate): void
    {
        $this->chain->rates['USD'] = $rate;
        $this->host->forget('bsv_gateway.rate.USD');
    }

    public function logged(string $contains): int
    {
        return count(array_filter(Whmcs::activityLog(), static fn (string $l): bool => str_contains($l, $contains)));
    }
}
