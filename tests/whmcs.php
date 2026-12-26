<?php

declare(strict_types=1);

/**
 * A small stand-in for the parts of WHMCS that the gateway uses, written from the public WHMCS developer documentation.
 * It is not WHMCS: it shows how the gateway behaves when WHMCS does what its documentation says.
 *
 * The database is SQLite in memory. With BSV_TEST_VENDOR (a Composer vendor folder with illuminate/database) and
 * BSV_TEST_DB (a MySQL or MariaDB database, as host:port:name:user:password) the same tests run on Laravel's Capsule.
 */

namespace {
    if (!defined('WHMCS')) {
        define('WHMCS', true);
    }
}

namespace WHMCS\Database {
    $vendor = getenv('BSV_TEST_VENDOR');
    if (is_string($vendor) && $vendor !== '') {
        // Old Laravel versions print deprecation notices on new PHP versions.
        error_reporting(E_ALL & ~E_DEPRECATED);
        require_once $vendor . '/autoload.php';
        class Capsule extends \Illuminate\Database\Capsule\Manager
        {
        }
        [$h, $p, $n, $u, $w] = explode(':', (string) getenv('BSV_TEST_DB'));
        $c = new Capsule();
        $c->addConnection(['driver' => 'mysql', 'host' => $h, 'port' => $p, 'database' => $n, 'username' => $u, 'password' => $w,
            'charset' => 'utf8', 'collation' => 'utf8_unicode_ci', 'prefix' => '', 'strict' => false]);
        $c->setAsGlobal();
        $c->bootEloquent();
    } else {
        /** The few Capsule methods the gateway calls, on SQLite. */
        class Capsule
        {
            private static ?self $connection = null;
            private \PDO $pdo;
            /** @var array<string, bool> */
            public static array $locks = [];
            /** @var array<string, bool> names that another visitor holds */
            public static array $busy = [];

            public static function connection(): self
            {
                return self::$connection ??= new self();
            }

            private function __construct()
            {
                $this->pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_OBJ]);
                $this->pdo->sqliteCreateFunction('GET_LOCK', static function (string $name): int {
                    if (isset(self::$busy[$name])) {
                        return 0;
                    }
                    self::$locks[$name] = true;

                    return 1;
                }, 2);
                $this->pdo->sqliteCreateFunction('RELEASE_LOCK', static function (string $name): int {
                    unset(self::$locks[$name]);

                    return 1;
                }, 1);
            }

            private function run(string $sql, array $params): \PDOStatement
            {
                if (preg_match('/^\s*CREATE\b/i', $sql) === 1) {
                    $sql = (string) preg_replace('/\) ENGINE=[^;]*$/', ')', $sql);
                    $sql = str_replace('BIGINT UNSIGNED NOT NULL AUTO_INCREMENT', 'INTEGER PRIMARY KEY AUTOINCREMENT', $sql);
                    $sql = str_replace(['INT NOT NULL AUTO_INCREMENT', 'CHARACTER SET ascii COLLATE ascii_bin'], ['INTEGER PRIMARY KEY AUTOINCREMENT', ''], $sql);
                    $sql = (string) preg_replace('/,\s*PRIMARY KEY \(`id`\)/', '', $sql);
                    $sql = (string) preg_replace('/UNIQUE KEY `\w+`/', 'UNIQUE', $sql);
                    $sql = (string) preg_replace('/,\s*KEY `\w+` \([^)]*\)/', '', $sql);
                }
                $sql = (string) preg_replace('/^\s*INSERT IGNORE\b/i', 'INSERT OR IGNORE', $sql);
                $st = $this->pdo->prepare($sql);
                $st->execute($params);

                return $st;
            }

            public function select(string $sql, array $params = []): array
            {
                return $this->run($sql, $params)->fetchAll();
            }

            public function statement(string $sql, array $params = []): bool
            {
                $this->run($sql, $params);

                return true;
            }

            public function affectingStatement(string $sql, array $params = []): int
            {
                return $this->run($sql, $params)->rowCount();
            }

            public function getPdo(): \PDO
            {
                return $this->pdo;
            }

            public function getDatabaseName(): string
            {
                return 'test';
            }
        }
    }
}

namespace WHMCS\Config {
    class Setting
    {
        public static array $values = ['SystemURL' => 'https://billing.example/', 'CompanyName' => 'Example &amp; Co'];

        public static function getValue(string $key): mixed
        {
            return self::$values[$key] ?? null;
        }
    }
}

namespace WHMCS\Exception {
    class Fatal extends \Exception
    {
    }
}

namespace WHMCS\Exception\Module {
    class InvalidConfiguration extends \Exception
    {
    }
}

namespace WHMCS\User {
    class Admin
    {
        public static ?array $permissions = null;

        public static function getAuthenticatedUser(): ?self
        {
            return self::$permissions === null ? null : new self();
        }

        public function isAllowedToAuthenticate(): bool
        {
            return true;
        }

        public function hasPermission(string $name): bool
        {
            return in_array($name, self::$permissions ?? [], true);
        }
    }
}

namespace {
    use WHMCS\Database\Capsule;

    class App
    {
        public static array $loaded = [];

        public static function load_function(string $name): void
        {
            self::$loaded[] = $name;
        }
    }

    /** What the tests change in the stand-in. */
    class Whmcs
    {
        /** @var array<string, list<array{int, callable}>> */
        public static array $hooks = [];
        /** Faults of addInvoicePayment(): 'before' or 'after' (it throws), 'silent' (it does nothing). */
        public static string $payFault = '';
        /** Called by addInvoicePayment() before it does anything. */
        public static ?Closure $onPay = null;

        /** Runs when the payment is stored and the invoice is not marked paid yet. */
        public static ?Closure $midPay = null;

        /** Runs before a line is written to the Activity Log or the Gateway Log. */
        public static ?Closure $onLog = null;
        /** localAPI() answers an error. */
        public static bool $apiFails = false;

        private const TABLES = [
            'tblcurrencies' => '`id` INT NOT NULL AUTO_INCREMENT, `code` VARCHAR(10) NOT NULL, `format` INT NOT NULL DEFAULT 1, `rate` DECIMAL(10,5) NOT NULL DEFAULT 1',
            'tblclients' => '`id` INT NOT NULL AUTO_INCREMENT, `currency` INT NOT NULL, `credit` DECIMAL(16,2) NOT NULL DEFAULT 0',
            'tblinvoices' => '`id` INT NOT NULL AUTO_INCREMENT, `userid` INT NOT NULL, `total` DECIMAL(16,2) NOT NULL, `status` VARCHAR(20) NOT NULL, `paymentmethod` VARCHAR(50) NOT NULL',
            'tblaccounts' => '`id` INT NOT NULL AUTO_INCREMENT, `userid` INT NOT NULL, `gateway` VARCHAR(50) NOT NULL, `amountin` DECIMAL(16,2) NOT NULL, `fees` DECIMAL(16,2) NOT NULL, `transid` VARCHAR(191) NOT NULL, `invoiceid` INT NOT NULL',
            'tblpaymentgateways' => '`id` INT NOT NULL AUTO_INCREMENT, `gateway` VARCHAR(50) NOT NULL, `setting` VARCHAR(50) NOT NULL, `value` TEXT NOT NULL',
            'tblgatewaylog' => '`id` INT NOT NULL AUTO_INCREMENT, `gateway` VARCHAR(50) NOT NULL, `data` TEXT NOT NULL, `result` VARCHAR(50) NOT NULL',
            'tblactivitylog' => '`id` INT NOT NULL AUTO_INCREMENT, `description` TEXT NOT NULL, `userid` INT NOT NULL',
        ];

        public static function createTables(): void
        {
            foreach (self::TABLES as $table => $columns) {
                Capsule::connection()->statement('CREATE TABLE IF NOT EXISTS `' . $table . '` (' . $columns . ', PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8');
            }
        }

        /** An empty WHMCS: USD (rate 1), EUR (rate 0.9), JPY without decimals (rate 150), one client for each, the gateway active. */
        public static function reset(array $settings = []): void
        {
            $db = Capsule::connection();
            foreach (array_keys(self::TABLES) as $table) {
                $db->statement('DROP TABLE IF EXISTS `' . $table . '`');
            }
            foreach (['bitcoinsv_invoice', 'bitcoinsv_output', 'bitcoinsv_cache'] as $table) {
                $db->statement('DROP TABLE IF EXISTS `mod_' . $table . '`');
            }
            self::createTables();
            foreach ([1 => ['USD', 1, 1], 2 => ['EUR', 1, 0.9], 3 => ['JPY', 4, 150]] as $id => [$code, $format, $rate]) {
                $db->statement('INSERT INTO `tblcurrencies` (`id`, `code`, `format`, `rate`) VALUES (:i, :c, :f, :r)', ['i' => $id, 'c' => $code, 'f' => $format, 'r' => $rate]);
                $db->statement('INSERT INTO `tblclients` (`id`, `currency`) VALUES (:i, :c)', ['i' => $id, 'c' => $id]);
            }
            self::activate($settings);
            self::$payFault = '';
            self::$onPay = null;
            self::$midPay = null;
            self::$onLog = null;
            self::$apiFails = false;
            $_SESSION = [];
        }

        public static function activate(array $settings): void
        {
            Capsule::connection()->statement("DELETE FROM `tblpaymentgateways` WHERE `gateway` = 'bitcoinsv'");
            foreach ($settings + ['name' => 'Bitcoin SV (BSV)', 'type' => 'Invoices', 'visible' => 'on'] as $name => $value) {
                self::setting($name, (string) $value);
            }
        }

        public static function setting(string $name, string $value): void
        {
            $db = Capsule::connection();
            $db->statement("DELETE FROM `tblpaymentgateways` WHERE `gateway` = 'bitcoinsv' AND `setting` = :s", ['s' => $name]);
            $db->statement("INSERT INTO `tblpaymentgateways` (`gateway`, `setting`, `value`) VALUES ('bitcoinsv', :s, :v)", ['s' => $name, 'v' => $value]);
        }

        public static function deactivate(): void
        {
            Capsule::connection()->statement("DELETE FROM `tblpaymentgateways` WHERE `gateway` = 'bitcoinsv'");
        }

        public static function invoice(int $id, float $total = 10.0, int $client = 1, string $method = 'bitcoinsv'): void
        {
            Capsule::connection()->statement(
                "INSERT INTO `tblinvoices` (`id`, `userid`, `total`, `status`, `paymentmethod`) VALUES (:i, :u, :t, 'Unpaid', :m)",
                ['i' => $id, 'u' => $client, 't' => $total, 'm' => $method]
            );
        }

        public static function setInvoice(int $id, string $column, mixed $value): void
        {
            Capsule::connection()->statement('UPDATE `tblinvoices` SET `' . $column . '` = :v WHERE `id` = :i', ['v' => $value, 'i' => $id]);
        }

        public static function status(int $id): ?string
        {
            return self::rows('SELECT `status` FROM `tblinvoices` WHERE `id` = :i', ['i' => $id])[0]['status'] ?? null;
        }

        public static function balance(int $id): float
        {
            $invoice = self::rows('SELECT `total` FROM `tblinvoices` WHERE `id` = :i', ['i' => $id])[0];
            $paid = self::rows('SELECT SUM(`amountin`) AS `s` FROM `tblaccounts` WHERE `invoiceid` = :i', ['i' => $id])[0]['s'];

            return round((float) $invoice['total'] - (float) $paid, 2);
        }

        /** @return list<array{transid: string, amountin: float}> the payments of an invoice */
        public static function payments(int $id): array
        {
            return array_map(
                static fn (array $r): array => ['transid' => (string) $r['transid'], 'amountin' => (float) $r['amountin']],
                self::rows('SELECT `transid`, `amountin` FROM `tblaccounts` WHERE `invoiceid` = :i ORDER BY `id`', ['i' => $id])
            );
        }

        public static function credit(int $client = 1): float
        {
            return (float) self::rows('SELECT `credit` FROM `tblclients` WHERE `id` = :i', ['i' => $client])[0]['credit'];
        }

        /** @return list<string> the results in the Gateway Log */
        public static function gatewayLog(): array
        {
            return array_column(self::rows('SELECT `result` FROM `tblgatewaylog` ORDER BY `id`'), 'result');
        }

        /** @return list<string> */
        public static function activityLog(): array
        {
            return array_column(self::rows('SELECT `description` FROM `tblactivitylog` ORDER BY `id`'), 'description');
        }

        /** @return list<array<string, mixed>> */
        public static function rows(string $sql, array $params = []): array
        {
            return array_map(static fn ($r): array => (array) $r, Capsule::connection()->select($sql, $params));
        }

        /** @return list<mixed> the answers of the hooks */
        public static function runHook(string $name, array $vars = []): array
        {
            $out = [];
            foreach (self::$hooks[$name] ?? [] as [, $fn]) {
                $out[] = $fn($vars);
            }

            return $out;
        }
    }

    function add_hook(string $name, int $priority, callable $fn): void
    {
        Whmcs::$hooks[$name][] = [$priority, $fn];
    }

    function getGatewayVariables(string $module): array
    {
        $rows = Whmcs::rows('SELECT `setting` FROM `tblpaymentgateways` WHERE `gateway` = :g', ['g' => $module]);
        if ($rows === []) {
            throw new \WHMCS\Exception\Fatal('Gateway Module "' . $module . '" Not Activated');
        }
        $out = ['paymentmethod' => $module];
        foreach (Whmcs::rows('SELECT `setting`, `value` FROM `tblpaymentgateways` WHERE `gateway` = :g', ['g' => $module]) as $row) {
            $out[(string) $row['setting']] = (string) $row['value'];
        }

        return $out;
    }

    function localAPI(string $command, array $data = []): array
    {
        if (Whmcs::$apiFails || $command !== 'GetInvoice') {
            return ['result' => 'error', 'message' => 'Test failure'];
        }
        $row = Whmcs::rows('SELECT * FROM `tblinvoices` WHERE `id` = :i', ['i' => $data['invoiceid']])[0] ?? null;
        if ($row === null) {
            return ['result' => 'error', 'message' => 'Invoice ID Not Found'];
        }

        return [
            'result' => 'success', 'invoiceid' => $row['id'], 'userid' => $row['userid'], 'status' => $row['status'],
            'total' => number_format((float) $row['total'], 2, '.', ''), 'balance' => number_format(Whmcs::balance((int) $row['id']), 2, '.', ''),
            'paymentmethod' => $row['paymentmethod'],
        ];
    }

    /** As documented: records the payment, marks the invoice paid when nothing is left, and keeps the rest as credit. An amount of 0 pays the balance. */
    function addInvoicePayment(int $invoiceId, string $transId, float $amount, float $fees, string $gateway): bool
    {
        if (Whmcs::$onPay !== null) {
            (Whmcs::$onPay)($invoiceId);
        }
        $fault = Whmcs::$payFault;
        if ($fault === 'before') {
            throw new RuntimeException('Test failure before the record');
        }
        if ($fault === 'silent') {
            return false;
        }
        $invoice = Whmcs::rows('SELECT * FROM `tblinvoices` WHERE `id` = :i', ['i' => $invoiceId])[0];
        $before = Whmcs::balance($invoiceId);
        $amount = $amount == 0 ? $before : $amount;
        $db = Capsule::connection();
        $db->statement(
            'INSERT INTO `tblaccounts` (`userid`, `gateway`, `amountin`, `fees`, `transid`, `invoiceid`) VALUES (:u, :g, :a, :f, :t, :i)',
            ['u' => $invoice['userid'], 'g' => $gateway, 'a' => $amount, 'f' => $fees, 't' => $transId, 'i' => $invoiceId]
        );
        if (Whmcs::$midPay !== null) {
            (Whmcs::$midPay)($invoiceId);
        }
        $over = $invoice['status'] === 'Paid' ? $amount : max(0.0, round($amount - $before, 2));
        if ($over > 0) {
            $db->statement('UPDATE `tblclients` SET `credit` = `credit` + :o WHERE `id` = :u', ['o' => $over, 'u' => $invoice['userid']]);
        }
        if ($invoice['status'] !== 'Paid' && $amount >= $before) {
            Whmcs::setInvoice($invoiceId, 'status', 'Paid');
        }
        if ($fault === 'after') {
            throw new RuntimeException('A provisioning module failed');
        }

        return true;
    }

    function logTransaction(string $gateway, mixed $data, string $result): void
    {
        if (Whmcs::$onLog !== null) {
            (Whmcs::$onLog)();
        }
        Capsule::connection()->statement(
            'INSERT INTO `tblgatewaylog` (`gateway`, `data`, `result`) VALUES (:g, :d, :r)',
            ['g' => $gateway, 'd' => is_array($data) ? print_r($data, true) : (string) $data, 'r' => $result]
        );
    }

    function logActivity(string $text, int $clientId = 0): void
    {
        if (Whmcs::$onLog !== null) {
            (Whmcs::$onLog)();
        }
        Capsule::connection()->statement('INSERT INTO `tblactivitylog` (`description`, `userid`) VALUES (:d, :u)', ['d' => $text, 'u' => $clientId]);
    }
}
