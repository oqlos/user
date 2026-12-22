<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/UserConfig.php';
require_once dirname(__DIR__) . '/app/lib/UserCatalog.php';
require_once dirname(__DIR__) . '/app/lib/UserAuth.php';
require_once dirname(__DIR__) . '/app/lib/UserStore.php';
require_once dirname(__DIR__) . '/app/lib/PayClient.php';
require_once dirname(__DIR__) . '/app/lib/NipLookup.php';
require_once dirname(__DIR__) . '/app/lib/UserRenderer.php';

use Oqlos\User\NipLookup;
use Oqlos\User\PayClient;
use Oqlos\User\UserAuth;
use Oqlos\User\UserCatalog;
use Oqlos\User\UserConfig;
use Oqlos\User\UserRenderer;
use Oqlos\User\UserStore;

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$tmpDir = (getenv('TMPDIR') ?: sys_get_temp_dir()) . '/oqlos-user-test-' . bin2hex(random_bytes(4));
$sessDir = $tmpDir . '/sess';
if (!mkdir($sessDir, 0700, true)) {
    fwrite(STDERR, "FAIL: cannot create temp dir\n");
    exit(1);
}

// NOTE: PHP CLI SAPI always returns [] from headers_list(). Assert HTTP headers (ETag/Cache-Control/X-Robots-Tag) ONLY in the $canBindLoopback branch; use $extraServer (TEST_EXTRA_SERVER) in the CLI fallback branch to test HTTP_IF_NONE_MATCH -> 304, HTTP_COOKIE sessions, and status/body.
$invokeLocalPhp = static function (string $script, array $query, array $env, string $sessionDir, array $extraServer = []): array {
    $runner = <<<'PHP'
parse_str(getenv('TEST_QUERY') ?: '', $_GET);
$_REQUEST = $_GET;
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/' . basename((string)getenv('TEST_SCRIPT')) . ((getenv('TEST_QUERY') ?: '') !== '' ? '?' . getenv('TEST_QUERY') : '');
$extraRaw = getenv('TEST_EXTRA_SERVER');
if (is_string($extraRaw) && $extraRaw !== '') {
    $extraDecoded = json_decode($extraRaw, true);
    if (is_array($extraDecoded)) {
        foreach ($extraDecoded as $k => $v) {
            if (is_string($k) && is_scalar($v)) {
                $_SERVER[$k] = (string)$v;
            }
        }
    }
}
if (!empty($_SERVER['HTTP_COOKIE'])) {
    foreach (explode(';', (string)$_SERVER['HTTP_COOKIE']) as $cookiePair) {
        $kv = explode('=', trim($cookiePair), 2);
        if (count($kv) === 2 && $kv[0] !== '') {
            $_COOKIE[trim($kv[0])] = urldecode(trim($kv[1]));
        }
    }
}
register_shutdown_function(static function (): void {
    fwrite(STDERR, "\n__HTTP_CODE__=" . (int)(http_response_code() ?: 200) . "\n");
});
require (string)getenv('TEST_SCRIPT');
PHP;
    $proc = proc_open(
        ['php', '-d', 'session.save_path=' . $sessionDir, '-r', $runner],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname($script),
        array_merge(getenv(), $env, [
            'TEST_SCRIPT' => $script,
            'TEST_QUERY' => http_build_query($query),
            'TEST_EXTRA_SERVER' => json_encode($extraServer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
        ])
    );
    assertTrue(is_resource($proc), "started php subprocess for {$script}");
    fclose($pipes[0]);
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);
    $status = 200;
    if (preg_match('/__HTTP_CODE__=(\d+)/', $stderr, $m)) {
        $status = (int)$m[1];
    }
    return ['exit' => $exitCode, 'status' => $status, 'body' => $stdout, 'stderr' => $stderr];
};

try {
    // 0-requiredkeys. Pure UserConfig::hasRequiredKeys verifies brand, domain, and issuer keys exist as non-empty trimmed strings and never mutates $cfg
    $requiredKeysValidCfg = ['brand' => 'OqlOS', 'domain' => 'user.oqlos.com', 'issuer' => 'https://personauth.com'];
    assertTrue(UserConfig::hasRequiredKeys($requiredKeysValidCfg) === true, 'hasRequiredKeys accepts a config whose brand, domain, and issuer are non-empty strings');
    assertTrue(UserConfig::hasRequiredKeys(['brand' => '  OqlOS  ', 'domain' => "\tuser.oqlos.com\n", 'issuer' => ' https://personauth.com ']) === true, 'hasRequiredKeys accepts values that remain non-empty after trimming');
    assertTrue(UserConfig::hasRequiredKeys($requiredKeysValidCfg + ['merchant_id' => 'user-oqlos-com']) === true, 'hasRequiredKeys ignores keys beyond brand, domain, and issuer');
    assertTrue(UserConfig::hasRequiredKeys([]) === false, 'hasRequiredKeys rejects an empty config');
    foreach (['brand', 'domain', 'issuer'] as $requiredMissingKey) {
        $requiredMissingCfg = $requiredKeysValidCfg;
        unset($requiredMissingCfg[$requiredMissingKey]);
        assertTrue(UserConfig::hasRequiredKeys($requiredMissingCfg) === false, 'hasRequiredKeys rejects a config missing the ' . $requiredMissingKey . ' key');
    }
    foreach (['brand' => '', 'domain' => '   ', 'issuer' => "\t\n"] as $requiredBlankKey => $requiredBlankValue) {
        $requiredBlankCfg = $requiredKeysValidCfg;
        $requiredBlankCfg[$requiredBlankKey] = $requiredBlankValue;
        assertTrue(UserConfig::hasRequiredKeys($requiredBlankCfg) === false, 'hasRequiredKeys rejects the blank ' . $requiredBlankKey . ' value ' . json_encode($requiredBlankValue));
    }
    foreach (['brand' => 0, 'domain' => null, 'issuer' => ['personauth']] as $requiredBadKey => $requiredBadValue) {
        $requiredBadCfg = $requiredKeysValidCfg;
        $requiredBadCfg[$requiredBadKey] = $requiredBadValue;
        assertTrue(UserConfig::hasRequiredKeys($requiredBadCfg) === false, 'hasRequiredKeys rejects a non-string ' . $requiredBadKey . ' value');
    }
    $requiredKeysSnapshot = $requiredKeysValidCfg;
    $requiredKeysFirst = UserConfig::hasRequiredKeys($requiredKeysValidCfg);
    $requiredKeysSecond = UserConfig::hasRequiredKeys($requiredKeysValidCfg);
    assertTrue($requiredKeysFirst === true && $requiredKeysSecond === true && $requiredKeysValidCfg === $requiredKeysSnapshot, 'hasRequiredKeys is pure: repeated calls are deterministic and the input array is never mutated');

    // 0-paid. Read-only UserStore::countPaidOrders returns the int count of status='paid' orders without mutating SQLite rows
    $countPaidDbPath = $tmpDir . '/count-paid.sqlite';
    $countPaidStore = new UserStore($countPaidDbPath);
    assertTrue($countPaidStore->countPaidOrders() === 0, 'countPaidOrders returns 0 for a freshly migrated database without orders');
    assertTrue(is_int($countPaidStore->countPaidOrders()), 'countPaidOrders returns a native int even for an empty table');
    $countPaidActor = ['sub' => 'auth0|count-paid-test', 'email' => 'count-paid@example.com'];
    $countPaidPkg = ['id' => 'pkg_count_paid', 'name' => 'Pakiet Testowy', 'net_minor' => 12300];
    $countPaidOrderA = $countPaidStore->createOrder($countPaidActor, $countPaidPkg, [
        'buyer_name' => 'Test Buyer A',
        'buyer_country' => 'PL',
        'tenant_slug' => 'lab-a.oqlos.local',
    ]);
    $countPaidOrderB = $countPaidStore->createOrder($countPaidActor, $countPaidPkg, [
        'buyer_name' => 'Test Buyer B',
        'buyer_country' => 'PL',
        'tenant_slug' => 'lab-b.oqlos.local',
    ]);
    assertTrue($countPaidOrderA['status'] === 'created' && $countPaidOrderB['status'] === 'created', 'countPaidOrders fixture orders start in the created status');
    assertTrue($countPaidStore->countPaidOrders() === 0, 'countPaidOrders ignores orders whose status is not paid');
    $countPaidPdo = new PDO('sqlite:' . $countPaidDbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $countPaidPdo->prepare("UPDATE orders SET status = 'paid' WHERE id = :id")->execute([':id' => $countPaidOrderA['id']]);
    assertTrue($countPaidStore->countPaidOrders() === 1, 'countPaidOrders counts exactly the orders with status = paid');
    $countPaidSnapshotBefore = $countPaidPdo->query('SELECT * FROM orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $countPaidFirst = $countPaidStore->countPaidOrders();
    $countPaidSecond = $countPaidStore->countPaidOrders();
    $countPaidSnapshotAfter = $countPaidPdo->query('SELECT * FROM orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    assertTrue($countPaidFirst === 1 && $countPaidSecond === 1, 'countPaidOrders is deterministic across repeated calls');
    assertTrue($countPaidSnapshotBefore === $countPaidSnapshotAfter, 'countPaidOrders does not mutate SQLite rows');
    $countPaidPdo->prepare("UPDATE orders SET status = 'paid' WHERE id = :id")->execute([':id' => $countPaidOrderB['id']]);
    assertTrue($countPaidStore->countPaidOrders() === 2, 'countPaidOrders increases when another order becomes paid');
    $countPaidPdo->prepare("UPDATE orders SET status = 'awaiting_transfer' WHERE id = :id")->execute([':id' => $countPaidOrderB['id']]);
    assertTrue($countPaidStore->countPaidOrders() === 1, 'countPaidOrders stops counting orders that leave the paid status');
    $countPaidPdo = null;
    $countPaidStore = null;
    // 0-status. Read-only UserStore::countStatus returns the exact count of orders matching a status (0 for blank/unknown) and countPaidOrders delegates to countStatus('paid')
    $countStatusDbPath = $tmpDir . '/count-status.sqlite';
    $countStatusStore = new UserStore($countStatusDbPath);
    assertTrue($countStatusStore->countStatus('created') === 0, 'countStatus returns 0 for a freshly migrated database without orders');
    assertTrue(is_int($countStatusStore->countStatus('created')), 'countStatus returns a native int even for an empty table');
    $countStatusActor = ['sub' => 'auth0|count-status-test', 'email' => 'count-status@example.com'];
    $countStatusPkg = ['id' => 'pkg_count_status', 'name' => 'Pakiet Testowy', 'net_minor' => 9900];
    $countStatusOrderA = $countStatusStore->createOrder($countStatusActor, $countStatusPkg, [
        'buyer_name' => 'Status Buyer A',
        'buyer_country' => 'PL',
        'tenant_slug' => 'lab-a.oqlos.local',
    ]);
    $countStatusOrderB = $countStatusStore->createOrder($countStatusActor, $countStatusPkg, [
        'buyer_name' => 'Status Buyer B',
        'buyer_country' => 'PL',
        'tenant_slug' => 'lab-b.oqlos.local',
    ]);
    $countStatusOrderC = $countStatusStore->createOrder($countStatusActor, $countStatusPkg, [
        'buyer_name' => 'Status Buyer C',
        'buyer_country' => 'PL',
        'tenant_slug' => 'lab-c.oqlos.local',
    ]);
    assertTrue($countStatusStore->countStatus('created') === 3, 'countStatus counts exactly the orders matching the created status');
    assertTrue($countStatusStore->countStatus('paid') === 0 && $countStatusStore->countPaidOrders() === 0, 'countStatus and countPaidOrders agree before any order is paid');
    $countStatusPdo = new PDO('sqlite:' . $countStatusDbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $countStatusPdo->prepare("UPDATE orders SET status = 'paid' WHERE id = :id")->execute([':id' => $countStatusOrderA['id']]);
    $countStatusPdo->prepare("UPDATE orders SET status = 'awaiting_transfer' WHERE id = :id")->execute([':id' => $countStatusOrderB['id']]);
    assertTrue($countStatusStore->countStatus('created') === 1, 'countStatus stops counting orders that leave the queried status');
    assertTrue($countStatusStore->countStatus('paid') === 1 && $countStatusStore->countPaidOrders() === 1, 'countPaidOrders delegates to countStatus with the paid status');
    assertTrue($countStatusStore->countStatus('awaiting_transfer') === 1, 'countStatus matches the awaiting_transfer status exactly');
    assertTrue($countStatusStore->countStatus('') === 0, 'countStatus returns 0 for the empty string');
    assertTrue($countStatusStore->countStatus('   ') === 0, 'countStatus returns 0 for whitespace-only input');
    assertTrue($countStatusStore->countStatus('PAID') === 0, 'countStatus matches statuses case-sensitively');
    assertTrue($countStatusStore->countStatus('nonexistent_status') === 0, 'countStatus returns 0 for unknown statuses');
    $countStatusSnapshotBefore = $countStatusPdo->query('SELECT * FROM orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $countStatusFirst = $countStatusStore->countStatus('paid');
    $countStatusSecond = $countStatusStore->countStatus('paid');
    $countStatusSnapshotAfter = $countStatusPdo->query('SELECT * FROM orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    assertTrue($countStatusFirst === 1 && $countStatusSecond === 1, 'countStatus is deterministic across repeated calls');
    assertTrue($countStatusSnapshotBefore === $countStatusSnapshotAfter, 'countStatus does not mutate SQLite rows');
    $countStatusPdo = null;
    $countStatusStore = null;
    // 0-currencies. Pure UserCatalog::supportedCurrencies returns the canonical uppercase currency codes accepted by isValidCurrency without side effects
    $supportedCurrencies = UserCatalog::supportedCurrencies();
    assertTrue(is_array($supportedCurrencies), 'supportedCurrencies returns an array');
    assertTrue($supportedCurrencies === ['PLN', 'EUR', 'USD'], 'supportedCurrencies returns the canonical PLN, EUR, USD codes in order');
    foreach ($supportedCurrencies as $supportedCurrency) {
        assertTrue(is_string($supportedCurrency) && $supportedCurrency !== '', 'supportedCurrencies yields non-empty string codes');
        assertTrue($supportedCurrency === strtoupper($supportedCurrency), 'supportedCurrencies yields only canonical uppercase codes');
        assertTrue(UserCatalog::isValidCurrency($supportedCurrency) === true, 'isValidCurrency accepts every code returned by supportedCurrencies');
    }
    assertTrue(array_unique($supportedCurrencies) === $supportedCurrencies, 'supportedCurrencies returns no duplicate codes');
    assertTrue(UserCatalog::isValidCurrency('pln') === true && UserCatalog::isValidCurrency(' Eur ') === true && UserCatalog::isValidCurrency('usd') === true, 'isValidCurrency still accepts the supported codes case-insensitively after trim');
    assertTrue(UserCatalog::isValidCurrency('GBP') === false && UserCatalog::isValidCurrency('') === false, 'isValidCurrency still rejects codes outside supportedCurrencies');
    $supportedCurrenciesSnapshot = $supportedCurrencies;
    $supportedCurrencies[] = 'XXX';
    assertTrue(UserCatalog::supportedCurrencies() === $supportedCurrenciesSnapshot, 'supportedCurrencies is pure: mutating a returned copy never affects subsequent results');
    // 0-countall. Pure UserCatalog::countAllPackages returns count(self::packages($cfg)) without side effects
    $countAllDefaultCfg = [];
    $countAllDefaultExpected = count(UserCatalog::packages($countAllDefaultCfg));
    assertTrue($countAllDefaultExpected > 0, 'packages() resolves a non-empty catalog from the built-in defaults for an empty config');
    assertTrue(UserCatalog::countAllPackages($countAllDefaultCfg) === $countAllDefaultExpected, 'countAllPackages equals count(packages($cfg)) for the default catalog');
    assertTrue(is_int(UserCatalog::countAllPackages($countAllDefaultCfg)), 'countAllPackages returns a native int');
    $countAllVersionsPath = $tmpDir . '/count-all-versions.json';
    assertTrue(file_put_contents($countAllVersionsPath, json_encode([
        'versions' => [
            [
                'profile' => [
                    'packages' => [
                        ['id' => 'pkg_count_all_a', 'name' => 'Pakiet A', 'price' => '1 200 PLN', 'enabled' => true],
                        ['id' => 'pkg_count_all_b', 'name' => 'Pakiet B', 'price' => 'Indywidualnie', 'enabled' => true],
                        ['id' => 'pkg_count_all_c', 'name' => 'Pakiet C', 'price' => '900 PLN', 'enabled' => false],
                        ['name' => 'Pakiet bez id', 'price' => '500 PLN', 'enabled' => true],
                    ],
                ],
            ],
        ],
    ])) !== false, 'countAllPackages fixture versions.json is written to the temp dir');
    $countAllFileCfg = ['dsl_versions_file' => $countAllVersionsPath];
    assertTrue(UserCatalog::countAllPackages($countAllFileCfg) === 2, 'countAllPackages reflects packages() filtering: disabled and id-less entries are dropped');
    assertTrue(UserCatalog::countAllPackages($countAllFileCfg) === count(UserCatalog::packages($countAllFileCfg)), 'countAllPackages always equals count(packages($cfg)) for a file-backed catalog');
    assertTrue(UserCatalog::countAllPackages($countAllFileCfg) >= UserCatalog::countEnabledPackages($countAllFileCfg), 'countAllPackages never drops below countEnabledPackages because it counts the whole resolved catalog');
    $countAllSnapshot = $countAllFileCfg;
    $countAllFirst = UserCatalog::countAllPackages($countAllFileCfg);
    $countAllSecond = UserCatalog::countAllPackages($countAllFileCfg);
    assertTrue($countAllFirst === 2 && $countAllSecond === 2 && $countAllFileCfg === $countAllSnapshot, 'countAllPackages is pure: repeated calls are deterministic and $cfg is never mutated');
    unlink($countAllVersionsPath);
    assertTrue(UserCatalog::countAllPackages(['dsl_versions_file' => $tmpDir . '/count-all-missing.json']) === $countAllDefaultExpected, 'countAllPackages falls back to the default catalog when the versions file does not exist');
    // 0-ordid. Pure UserStore::isValidOrderId validates strict ord_ + 16-32 lowercase hex syntax without DB access
    assertTrue(UserStore::isValidOrderId('ord_' . str_repeat('a1', 8)) === true, 'isValidOrderId accepts the minimal 16-character hex body');
    assertTrue(UserStore::isValidOrderId('ord_' . str_repeat('0f', 10)) === true, 'isValidOrderId accepts the typical 20-character body produced by bin2hex(random_bytes(10))');
    assertTrue(UserStore::isValidOrderId('ord_' . str_repeat('a1', 16)) === true, 'isValidOrderId accepts the maximal 32-character hex body');
    assertTrue(UserStore::isValidOrderId('ord_0123456789abcdef') === true, 'isValidOrderId accepts digits and lowercase hex letters');
    assertTrue(UserStore::isValidOrderId('ord_' . str_repeat('a1', 7) . 'b') === false, 'isValidOrderId rejects a 15-character body below the minimum length');
    assertTrue(UserStore::isValidOrderId('ord_' . str_repeat('a1', 16) . 'c') === false, 'isValidOrderId rejects a 33-character body above the maximum length');
    assertTrue(UserStore::isValidOrderId('ord_') === false, 'isValidOrderId rejects a bare prefix without a body');
    assertTrue(UserStore::isValidOrderId('') === false, 'isValidOrderId rejects the empty string');
    assertTrue(UserStore::isValidOrderId('ord_ABCDEF1234567890') === false, 'isValidOrderId rejects uppercase hex characters');
    assertTrue(UserStore::isValidOrderId('ORD_0123456789abcdef') === false, 'isValidOrderId rejects an uppercase prefix');
    assertTrue(UserStore::isValidOrderId('ord_abc-def1234567890') === false, 'isValidOrderId rejects punctuation inside the body');
    assertTrue(UserStore::isValidOrderId(' ord_0123456789abcdef') === false, 'isValidOrderId rejects leading whitespace without trimming');
    assertTrue(UserStore::isValidOrderId('ord_0123456789abcdef ') === false, 'isValidOrderId rejects trailing whitespace without trimming');
    assertTrue(UserStore::isValidOrderId('ord_0123456789abcdef' . "\n") === false, 'isValidOrderId rejects a trailing newline via the strict end anchor');
    assertTrue(UserStore::isValidOrderId('xord_0123456789abcdef') === false, 'isValidOrderId rejects unknown prefixes');
    assertTrue(UserStore::isValidOrderId('ord0123456789abcdef0') === false, 'isValidOrderId rejects the prefix without the underscore separator');
    $orderIdProbe = 'ord_9f8e7d6c5b4a3921';
    assertTrue(
        UserStore::isValidOrderId($orderIdProbe) === true
            && UserStore::isValidOrderId($orderIdProbe) === true
            && $orderIdProbe === 'ord_9f8e7d6c5b4a3921',
        'isValidOrderId is pure: repeated calls are deterministic and the input value is never mutated, with no database access'
    );
    foreach (['PLN', 'eur', ' usd ', 'EUR', 'USD'] as $okCurr) {
        assertTrue(UserCatalog::isValidCurrency($okCurr) === true, 'UserCatalog::isValidCurrency accepts ' . json_encode($okCurr));
    }
    // 0-hasenabled. Pure UserCatalog::hasEnabledPackages reports countEnabledPackages($cfg) > 0 and never mutates $cfg
    assertTrue(UserCatalog::hasEnabledPackages([]) === true, 'hasEnabledPackages is true for the default catalog whose packages are all enabled');
    $hasEnabledDefaultCfg = [];
    assertTrue(
        UserCatalog::hasEnabledPackages($hasEnabledDefaultCfg) === (UserCatalog::countEnabledPackages($hasEnabledDefaultCfg) > 0),
        'hasEnabledPackages mirrors countEnabledPackages > 0 for the default catalog'
    );
    $hasEnabledAllOffPath = $tmpDir . '/versions-all-disabled.json';
    file_put_contents($hasEnabledAllOffPath, json_encode([
        'versions' => [
            [
                'profile' => [
                    'packages' => [
                        ['id' => 'pkg-off-a', 'name' => 'Off A', 'price' => '1 000 PLN', 'enabled' => false],
                        ['id' => 'pkg-off-b', 'name' => 'Off B', 'price' => 'Indywidualnie', 'enabled' => false],
                    ],
                ],
            ],
        ],
    ]));
    $hasEnabledCfgOff = ['dsl_versions_file' => $hasEnabledAllOffPath];
    assertTrue(UserCatalog::countEnabledPackages($hasEnabledCfgOff) === 0, 'countEnabledPackages drops a catalog whose packages are all disabled');
    assertTrue(UserCatalog::hasEnabledPackages($hasEnabledCfgOff) === false, 'hasEnabledPackages is false when no catalog package is enabled');
    $hasEnabledMixedPath = $tmpDir . '/versions-mixed.json';
    file_put_contents($hasEnabledMixedPath, json_encode([
        'versions' => [
            [
                'profile' => [
                    'packages' => [
                        ['id' => 'pkg-off-c', 'name' => 'Off C', 'price' => '1 000 PLN', 'enabled' => false],
                        ['id' => 'pkg-on-a', 'name' => 'On A', 'price' => '2 000 PLN', 'enabled' => true],
                    ],
                ],
            ],
        ],
    ]));
    $hasEnabledCfgMixed = ['dsl_versions_file' => $hasEnabledMixedPath];
    assertTrue(UserCatalog::hasEnabledPackages($hasEnabledCfgMixed) === true, 'hasEnabledPackages is true when at least one catalog package is enabled');
    $hasEnabledCfgBefore = $hasEnabledCfgMixed;
    $hasEnabledFirst = UserCatalog::hasEnabledPackages($hasEnabledCfgMixed);
    $hasEnabledSecond = UserCatalog::hasEnabledPackages($hasEnabledCfgMixed);
    assertTrue($hasEnabledFirst === true && $hasEnabledSecond === true, 'hasEnabledPackages is deterministic across repeated calls');
    assertTrue($hasEnabledCfgMixed === $hasEnabledCfgBefore, 'hasEnabledPackages does not mutate the config array');
    foreach (['', '   ', 'GBP', 'CHF', 'PL', 'PLN1'] as $badCurr) {
        assertTrue(UserCatalog::isValidCurrency($badCurr) === false, 'UserCatalog::isValidCurrency rejects ' . json_encode($badCurr));
    }
    assertTrue(
        PayClient::isDirectSessionId('pay_12345678') === true
        && PayClient::isDirectSessionId('pay_9f8e7d6c5b4a') === true
        && PayClient::isDirectSessionId('rpay_12345678') === false
        && PayClient::isDirectSessionId('') === false
        && PayClient::isDirectSessionId('pay_short') === false
        && PayClient::isDirectSessionId('PAY_12345678') === false
        && PayClient::isDirectSessionId(' pay_12345678') === false,
        'PayClient::isDirectSessionId accepts pay_ sessions and rejects rpay_ or invalid ids'
    );
    // 0-auth. Pure UserAuth::isSessionExpired mirrors the actor() expiry rule (int)($user['exp'] ?? 0) < $now without touching the session
    assertTrue(UserAuth::isSessionExpired(['exp' => 99], 100) === true, 'isSessionExpired reports expiry when exp is strictly before now');
    assertTrue(UserAuth::isSessionExpired(['exp' => 100], 100) === false, 'isSessionExpired keeps the session valid at the exact exp boundary second');
    assertTrue(UserAuth::isSessionExpired(['exp' => 101], 100) === false, 'isSessionExpired keeps the session valid while exp is after now');
    assertTrue(UserAuth::isSessionExpired([], 100) === true, 'isSessionExpired treats a missing exp key as expired like actor() did');
    assertTrue(UserAuth::isSessionExpired(['sub' => 'auth0|no-exp', 'email' => 'no-exp@example.com'], 100) === true, 'isSessionExpired flags actor-shaped payloads without exp as expired');
    assertTrue(UserAuth::isSessionExpired(['exp' => '0'], 100) === true, 'isSessionExpired casts string exp values exactly like the original comparison');
    assertTrue(UserAuth::isSessionExpired(['exp' => '150'], 100) === false, 'isSessionExpired accepts numeric string exp values in the future');
    assertTrue(UserAuth::isSessionExpired(['exp' => 150.9], 100) === false, 'isSessionExpired casts float exp values to int before comparing');
    assertTrue(UserAuth::isSessionExpired(['exp' => null], 100) === true, 'isSessionExpired treats a null exp as expired via the ?? 0 fallback');
    assertTrue(UserAuth::isSessionExpired(['exp' => -1], 0) === true, 'isSessionExpired handles negative timestamps consistently');
    $expiryProbe = ['sub' => 'auth0|expiry-probe', 'email' => 'expiry@example.com', 'exp' => 123456];
    assertTrue(
        UserAuth::isSessionExpired($expiryProbe, 123455) === false
            && UserAuth::isSessionExpired($expiryProbe, 123456) === false
            && UserAuth::isSessionExpired($expiryProbe, 123457) === true
            && $expiryProbe === ['sub' => 'auth0|expiry-probe', 'email' => 'expiry@example.com', 'exp' => 123456],
        'isSessionExpired is pure: deterministic across the boundary and the input array is never mutated'
    );
    $prePkceSess = session_status();
    foreach ([str_repeat('a', 43), str_repeat('a', 128), str_repeat('a.b~_-', 7) . 'x', 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk', rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=')] as $okVerifier) {
        assertTrue(UserAuth::isValidPkceVerifier($okVerifier) === true, 'UserAuth::isValidPkceVerifier accepts ' . json_encode($okVerifier));
    }
    foreach (['', str_repeat('a', 42), str_repeat('a', 129), str_repeat('a', 42) . '=', str_repeat('a', 42) . '+', str_repeat('a', 42) . '/', str_repeat('a', 42) . ' ', str_repeat('a', 42) . "\n"] as $badVerifier) {
        assertTrue(UserAuth::isValidPkceVerifier($badVerifier) === false, 'UserAuth::isValidPkceVerifier rejects ' . json_encode($badVerifier));
    }
    assertTrue(session_status() === $prePkceSess, 'UserAuth::isValidPkceVerifier never mutates session status');
    // 0. Pure NipLookup::maskVatId masks middle characters keeping country prefix and last 2 chars
    assertTrue(NipLookup::maskVatId('') === '', 'maskVatId returns empty string for empty input');
    assertTrue(NipLookup::maskVatId('   ..--  ') === '', 'maskVatId returns empty string for whitespace/separator-only input');
    assertTrue(NipLookup::maskVatId('5260001242') === '********42', 'maskVatId masks a bare NIP keeping only the last 2 digits');
    assertTrue(NipLookup::maskVatId('PL5260001242') === 'PL********42', 'maskVatId preserves the country prefix and last 2 characters');
    assertTrue(NipLookup::maskVatId('pl 526-000-12-42') === 'PL********42', 'maskVatId normalizes case and separators before masking');
    assertTrue(NipLookup::maskVatId('DE123456789') === 'DE*******89', 'maskVatId masks non-PL VAT-IDs keeping prefix and last 2 characters');
    assertTrue(NipLookup::maskVatId('AB-12.34/56') === 'AB****56', 'maskVatId strips mixed separators before masking');
    assertTrue(NipLookup::maskVatId('123') === '*23', 'maskVatId masks all but the last 2 characters of short numbers');
    assertTrue(NipLookup::maskVatId('PL12') === 'PL**', 'maskVatId fully masks number parts too short to expose a tail');
    assertTrue(NipLookup::maskVatId('PL') === 'PL', 'maskVatId returns the bare prefix when no number part remains');
    assertTrue(NipLookup::maskVatId('5260001242') === NipLookup::maskVatId(' 5260001242 '), 'maskVatId is deterministic for whitespace-padded equivalents');
    // 0b. Pure PayClient::isValidIntentId matches strict rpay_/pay_ identifier format
    assertTrue(PayClient::isValidIntentId('rpay_0123456789abcdef') === true, 'isValidIntentId accepts rpay_ identifiers with lowercase alphanumeric bodies');
    assertTrue(PayClient::isValidIntentId('pay_0123456789abcdef') === true, 'isValidIntentId accepts pay_ identifiers with lowercase alphanumeric bodies');
    assertTrue(PayClient::isValidIntentId('pay_a1b2c3d4') === true, 'isValidIntentId accepts the minimal 8-character body');
    assertTrue(PayClient::isValidIntentId('rpay_' . str_repeat('a1', 32)) === true, 'isValidIntentId accepts the maximal 64-character body');
    assertTrue(PayClient::isValidIntentId('rpay_' . str_repeat('a1', 33)) === false, 'isValidIntentId rejects bodies longer than 64 characters');
    assertTrue(PayClient::isValidIntentId('pay_1234567') === false, 'isValidIntentId rejects bodies shorter than 8 characters');
    assertTrue(PayClient::isValidIntentId('rpay_') === false, 'isValidIntentId rejects a bare prefix without a body');
    assertTrue(PayClient::isValidIntentId('') === false, 'isValidIntentId rejects the empty string');
    assertTrue(PayClient::isValidIntentId('RPAY_0123456789abcdef') === false, 'isValidIntentId rejects an uppercase prefix');
    assertTrue(PayClient::isValidIntentId('rpay_ABCDEF12345678') === false, 'isValidIntentId rejects uppercase body characters');
    assertTrue(PayClient::isValidIntentId('rpay_abc-def12345') === false, 'isValidIntentId rejects punctuation inside the body');
    assertTrue(PayClient::isValidIntentId(' rpay_0123456789abcdef') === false, 'isValidIntentId rejects leading whitespace without trimming');
    assertTrue(PayClient::isValidIntentId('rpay_0123456789abcdef ') === false, 'isValidIntentId rejects trailing whitespace without trimming');
    assertTrue(PayClient::isValidIntentId('rpay_0123456789abcdef' . "\n") === false, 'isValidIntentId rejects a trailing newline via the strict end anchor');
    assertTrue(PayClient::isValidIntentId('pay_01234567 89abcdef') === false, 'isValidIntentId rejects embedded whitespace');
    assertTrue(PayClient::isValidIntentId('xpay_0123456789abcdef') === false, 'isValidIntentId rejects unknown prefixes');
    assertTrue(PayClient::isValidIntentId('rpay') === false, 'isValidIntentId rejects the prefix without the underscore separator');
    $intentIdProbe = 'pay_9f8e7d6c5b4a';
    assertTrue(
        PayClient::isValidIntentId($intentIdProbe) === true
        && PayClient::isValidIntentId($intentIdProbe) === true
        && $intentIdProbe === 'pay_9f8e7d6c5b4a',
        'isValidIntentId is pure: repeated calls are deterministic and the input value is never mutated'
    );
    // 0b-1. Pure PayClient::isRouterIntentId accepts only strict central router rpay_ identifiers via isValidIntentId
    assertTrue(PayClient::isRouterIntentId('rpay_0123456789abcdef') === true, 'isRouterIntentId accepts rpay_ identifiers with lowercase alphanumeric bodies');
    assertTrue(PayClient::isRouterIntentId('rpay_a1b2c3d4') === true, 'isRouterIntentId accepts the minimal 8-character body');
    assertTrue(PayClient::isRouterIntentId('rpay_' . str_repeat('a1', 32)) === true, 'isRouterIntentId accepts the maximal 64-character body');
    assertTrue(PayClient::isRouterIntentId('rpay_' . str_repeat('a1', 33)) === false, 'isRouterIntentId rejects bodies longer than 64 characters');
    assertTrue(PayClient::isRouterIntentId('rpay_1234567') === false, 'isRouterIntentId rejects bodies shorter than 8 characters');
    assertTrue(PayClient::isRouterIntentId('rpay_') === false, 'isRouterIntentId rejects a bare prefix without a body');
    assertTrue(PayClient::isRouterIntentId('pay_0123456789abcdef') === false, 'isRouterIntentId rejects direct pay.oqlos.com session identifiers despite their valid format');
    assertTrue(PayClient::isRouterIntentId('') === false, 'isRouterIntentId rejects the empty string');
    assertTrue(PayClient::isRouterIntentId('RPAY_0123456789abcdef') === false, 'isRouterIntentId rejects an uppercase prefix');
    assertTrue(PayClient::isRouterIntentId('rpay_ABCDEF12345678') === false, 'isRouterIntentId rejects uppercase body characters');
    assertTrue(PayClient::isRouterIntentId('rpay_abc-def12345') === false, 'isRouterIntentId rejects punctuation inside the body');
    assertTrue(PayClient::isRouterIntentId(' rpay_0123456789abcdef') === false, 'isRouterIntentId rejects leading whitespace without trimming');
    assertTrue(PayClient::isRouterIntentId('rpay_0123456789abcdef ') === false, 'isRouterIntentId rejects trailing whitespace without trimming');
    assertTrue(PayClient::isRouterIntentId('rpay_0123456789abcdef' . "\n") === false, 'isRouterIntentId rejects a trailing newline via the strict end anchor');
    assertTrue(PayClient::isRouterIntentId('xpay_0123456789abcdef') === false, 'isRouterIntentId rejects unknown prefixes');
    assertTrue(PayClient::isRouterIntentId('rpay') === false, 'isRouterIntentId rejects the prefix without the underscore separator');
    $routerIntentProbe = 'rpay_9f8e7d6c5b4a';
    assertTrue(
        PayClient::isRouterIntentId($routerIntentProbe) === true
            && PayClient::isRouterIntentId($routerIntentProbe) === true
            && $routerIntentProbe === 'rpay_9f8e7d6c5b4a',
        'isRouterIntentId is pure: repeated calls are deterministic and the input value is never mutated'
    );
    // 0b-1b. Pure UserAuth::isValidStateToken validates exactly 43 unpadded base64url characters (the b64url(random_bytes(32)) state format)
    assertTrue(UserAuth::isValidStateToken('') === false, 'isValidStateToken rejects the empty string');
    assertTrue(UserAuth::isValidStateToken(str_repeat('a', 43)) === true, 'isValidStateToken accepts exactly 43 lowercase base64url characters');
    assertTrue(UserAuth::isValidStateToken(str_repeat('A', 43)) === true, 'isValidStateToken accepts exactly 43 uppercase base64url characters');
    assertTrue(UserAuth::isValidStateToken('0123456789-abcdefghijklmnopqrstuvwxyz_ABCDE') === true, 'isValidStateToken accepts digits, hyphen, and underscore across exactly 43 characters');
    assertTrue(UserAuth::isValidStateToken(UserAuth::buildPkceChallenge('state-format-probe')) === true, 'isValidStateToken accepts real b64url(sha256) output, matching the 43-character unpadded generator format');
    assertTrue(UserAuth::isValidStateToken('aaaa') === false, 'isValidStateToken rejects short non-empty strings');
    assertTrue(UserAuth::isValidStateToken(str_repeat('a', 42)) === false, 'isValidStateToken rejects 42-character strings');
    assertTrue(UserAuth::isValidStateToken(str_repeat('a', 44)) === false, 'isValidStateToken rejects 44-character strings');
    assertTrue(UserAuth::isValidStateToken(str_repeat('a', 43) . '=') === false, 'isValidStateToken rejects base64 padding characters');
    assertTrue(UserAuth::isValidStateToken('+' . str_repeat('a', 42)) === false, 'isValidStateToken rejects the standard base64 + character');
    assertTrue(UserAuth::isValidStateToken('/' . str_repeat('a', 42)) === false, 'isValidStateToken rejects the standard base64 / character');
    assertTrue(UserAuth::isValidStateToken(' ' . str_repeat('a', 43)) === false, 'isValidStateToken rejects leading whitespace');
    assertTrue(UserAuth::isValidStateToken(str_repeat('a', 43) . ' ') === false, 'isValidStateToken rejects trailing whitespace');
    assertTrue(UserAuth::isValidStateToken(str_repeat('a', 43) . "\n") === false, 'isValidStateToken rejects a trailing newline via the strict end anchor');
    $stateFormatProbe = str_repeat('a', 43);
    assertTrue(
        UserAuth::isValidStateToken($stateFormatProbe) === true
            && UserAuth::isValidStateToken($stateFormatProbe) === true
            && $stateFormatProbe === str_repeat('a', 43),
        'isValidStateToken is pure: repeated calls are deterministic and the input value is never mutated'
    );
    // 0b-1b-1. UserAuth::handleCallback fast-fails malformed state via isValidStateToken before hash_equals() and before any PersonAuth network I/O
    $stateCallbackRunner = $tmpDir . '/state-callback.php';
    $stateCallbackRunnerCode = <<<'PHP'
<?php
require getenv('TEST_USERAUTH_LIB');
\Oqlos\User\UserAuth::startSession();
$_SESSION['oauth_flow'] = [
    'state' => (string)($_GET['flow'] ?? str_repeat('a', 43)),
    'verifier' => str_repeat('b', 43),
    'plan' => '',
    'exp' => time() + 300,
];
try {
    \Oqlos\User\UserAuth::handleCallback([
        'personauth_issuer' => 'https://personauth.example.invalid',
        'personauth_client_id' => 'user-oqlos-com',
        'personauth_redirect_uri' => 'https://user.oqlos.com/auth-callback',
    ], ['code' => 'abc', 'state' => (string)($_GET['state'] ?? '')]);
    echo 'NO_EXCEPTION';
} catch (RuntimeException $e) {
    echo 'EXC_CODE=' . $e->getCode() . ' EXC_MSG=' . $e->getMessage();
}
PHP;
    assertTrue(file_put_contents($stateCallbackRunner, $stateCallbackRunnerCode) !== false, 'wrote the handleCallback state-guard runner script');
    $stateGuardEnv = ['TEST_USERAUTH_LIB' => dirname(__DIR__) . '/app/lib/UserAuth.php'];
    $stateMalformedRes = $invokeLocalPhp($stateCallbackRunner, ['state' => 'short'], $stateGuardEnv, $sessDir);
    assertTrue(str_contains($stateMalformedRes['body'], 'EXC_CODE=403') && str_contains($stateMalformedRes['body'], 'Nieprawidłowy parametr state.'), 'handleCallback rejects a malformed state with 403 before any PersonAuth network call');
    $stateEmptyRes = $invokeLocalPhp($stateCallbackRunner, [], $stateGuardEnv, $sessDir);
    assertTrue(str_contains($stateEmptyRes['body'], 'EXC_CODE=403') && str_contains($stateEmptyRes['body'], 'Nieprawidłowy parametr state.'), 'handleCallback still rejects an empty state with 403');
    $stateMismatchRes = $invokeLocalPhp($stateCallbackRunner, ['state' => str_repeat('c', 43)], $stateGuardEnv, $sessDir);
    assertTrue(str_contains($stateMismatchRes['body'], 'EXC_CODE=403') && str_contains($stateMismatchRes['body'], 'Nieprawidłowy parametr state.'), 'handleCallback still rejects a well-formed but mismatched state via hash_equals with 403');
    $stateOrderingRes = $invokeLocalPhp($stateCallbackRunner, ['state' => 'short', 'flow' => ''], $stateGuardEnv, $sessDir);
    assertTrue($stateOrderingRes['exit'] === 0 && str_contains($stateOrderingRes['body'], 'EXC_CODE=403'), 'isValidStateToken guard runs before hash_equals, so a malformed state cannot trigger a ValueError on a malformed stored flow state');
    // 0b-2. Pure PayClient::isValidWebhookTimestamp validates unsigned decimal unix timestamps within +/- toleranceSec of an injected $now
    assertTrue(PayClient::isValidWebhookTimestamp('1700000000', 1700000000) === true, 'isValidWebhookTimestamp accepts a timestamp exactly equal to $now');
    assertTrue(PayClient::isValidWebhookTimestamp('1700000300', 1700000000) === true, 'isValidWebhookTimestamp accepts a timestamp at the +300s default tolerance boundary');
    assertTrue(PayClient::isValidWebhookTimestamp('1699999700', 1700000000) === true, 'isValidWebhookTimestamp accepts a timestamp at the -300s default tolerance boundary');
    assertTrue(PayClient::isValidWebhookTimestamp('1700000301', 1700000000) === false, 'isValidWebhookTimestamp rejects a timestamp one second past the +300s default tolerance');
    assertTrue(PayClient::isValidWebhookTimestamp('1699999699', 1700000000) === false, 'isValidWebhookTimestamp rejects a timestamp one second past the -300s default tolerance');
    assertTrue(PayClient::isValidWebhookTimestamp('1700000030', 1700000000, 30) === true, 'isValidWebhookTimestamp accepts a 30s skew at an explicit 30s tolerance boundary');
    assertTrue(PayClient::isValidWebhookTimestamp('1700000060', 1700000000, 30) === false, 'isValidWebhookTimestamp rejects a 60s skew under an explicit 30s tolerance');
    assertTrue(PayClient::isValidWebhookTimestamp('1700000000', 1700000000, 0) === true, 'isValidWebhookTimestamp accepts an exact match with a zero tolerance');
    assertTrue(PayClient::isValidWebhookTimestamp('1700000001', 1700000000, 0) === false, 'isValidWebhookTimestamp rejects a 1s skew with a zero tolerance');
    assertTrue(PayClient::isValidWebhookTimestamp('0', 0) === true, 'isValidWebhookTimestamp accepts the unix epoch zero against $now = 0');
    assertTrue(PayClient::isValidWebhookTimestamp('', 1700000000) === false, 'isValidWebhookTimestamp rejects the empty string');
    assertTrue(PayClient::isValidWebhookTimestamp(' 1700000000', 1700000000) === false, 'isValidWebhookTimestamp rejects leading whitespace without trimming');
    assertTrue(PayClient::isValidWebhookTimestamp('1700000000 ', 1700000000) === false, 'isValidWebhookTimestamp rejects trailing whitespace without trimming');
    assertTrue(PayClient::isValidWebhookTimestamp('1700000000' . "\n", 1700000000) === false, 'isValidWebhookTimestamp rejects a trailing newline via the strict end anchor');
    assertTrue(PayClient::isValidWebhookTimestamp('-300', 0) === false, 'isValidWebhookTimestamp rejects a signed negative decimal timestamp');
    assertTrue(PayClient::isValidWebhookTimestamp('+300', 300) === false, 'isValidWebhookTimestamp rejects an explicit plus sign');
    assertTrue(PayClient::isValidWebhookTimestamp('1700000000.0', 1700000000) === false, 'isValidWebhookTimestamp rejects a decimal point');
    assertTrue(PayClient::isValidWebhookTimestamp('1.7e9', 1700000000) === false, 'isValidWebhookTimestamp rejects scientific notation');
    assertTrue(PayClient::isValidWebhookTimestamp('0x65', 0) === false, 'isValidWebhookTimestamp rejects hexadecimal notation');
    $tsProbe = '1700000000';
    assertTrue(
        PayClient::isValidWebhookTimestamp($tsProbe, 1700000000) === true
            && PayClient::isValidWebhookTimestamp($tsProbe, 1700000000) === true
            && $tsProbe === '1700000000',
        'isValidWebhookTimestamp is pure: repeated calls are deterministic and the input value is never mutated'
    );
    // 0c. Pure UserRenderer::escapeHtml escapes HTML special characters (ENT_QUOTES | ENT_SUBSTITUTE, UTF-8)
    assertTrue(UserRenderer::escapeHtml('') === '', 'escapeHtml returns an empty string for empty input');
    assertTrue(UserRenderer::escapeHtml('plain text 123') === 'plain text 123', 'escapeHtml leaves characters without special meaning untouched');
    assertTrue(UserRenderer::escapeHtml('<div>') === '&lt;div&gt;', 'escapeHtml escapes angle brackets');
    assertTrue(UserRenderer::escapeHtml('a&b') === 'a&amp;b', 'escapeHtml escapes ampersands');
    assertTrue(UserRenderer::escapeHtml('say "hi"') === 'say &quot;hi&quot;', 'escapeHtml escapes double quotes');
    assertTrue(UserRenderer::escapeHtml("it's") === 'it&#039;s', 'escapeHtml escapes single quotes via ENT_QUOTES');
    assertTrue(UserRenderer::escapeHtml('<a href="x?t=1&v=2">ok</a>') === '&lt;a href=&quot;x?t=1&amp;v=2&quot;&gt;ok&lt;/a&gt;', 'escapeHtml escapes a full element including attribute context');
    assertTrue(UserRenderer::escapeHtml("caf\xC3\xA9") === "caf\xC3\xA9", 'escapeHtml preserves valid multibyte UTF-8 sequences');
    assertTrue(UserRenderer::escapeHtml("bad\xB1utf") === "bad\u{FFFD}utf", 'escapeHtml substitutes invalid UTF-8 bytes with U+FFFD instead of returning an empty string (ENT_SUBSTITUTE)');
    $escapeProbe = '<img src=x onerror="alert(1)">';
    assertTrue(
        UserRenderer::escapeHtml($escapeProbe) === UserRenderer::escapeHtml($escapeProbe)
        && $escapeProbe === '<img src=x onerror="alert(1)">',
        'escapeHtml is pure: repeated calls are deterministic and the input value is never mutated'
    );
    // 0d. Pure UserAuth::buildPkceChallenge implements RFC 7636 S256 base64url(sha256($verifier)) without padding
    assertTrue(
        UserAuth::buildPkceChallenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk') === 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
        'buildPkceChallenge matches the RFC 7636 Appendix B S256 test vector'
    );
    assertTrue(
        UserAuth::buildPkceChallenge('') === '47DEQpj8HBSa-_TImW-5JCeuQeRkm5NMpJWZG3hSuFU',
        'buildPkceChallenge of the empty verifier equals base64url(sha256("")) with padding stripped'
    );
    $pkceChallenge = UserAuth::buildPkceChallenge('any-verifier-value');
    assertTrue(
        preg_match('/^[A-Za-z0-9_-]{43}$/', $pkceChallenge) === 1,
        'buildPkceChallenge always emits a 43-char base64url string without =, + or / characters'
    );
    $verifierProbe = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk-probe';
    assertTrue(
        UserAuth::buildPkceChallenge($verifierProbe) === UserAuth::buildPkceChallenge($verifierProbe)
            && $verifierProbe === 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk-probe',
        'buildPkceChallenge is pure: repeated calls are deterministic and the input value is never mutated'
    );
    // 0d-followup. beginLogin delegates code_challenge to buildPkceChallenge, which is equivalent to the inline S256 expression it replaced
    foreach (['dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk', str_repeat('v', 128), 'a'] as $inlinePkceVerifier) {
        $inlinePkceChallenge = rtrim(strtr(base64_encode(hash('sha256', $inlinePkceVerifier, true)), '+/', '-_'), '=');
        assertTrue(
            UserAuth::buildPkceChallenge($inlinePkceVerifier) === $inlinePkceChallenge,
            'buildPkceChallenge equals the inline base64url(sha256()) expression it replaced in beginLogin'
        );
    }
    $userAuthSource = (string)file_get_contents(dirname(__DIR__) . '/app/lib/UserAuth.php');
    assertTrue(
        str_contains($userAuthSource, "'code_challenge' => self::buildPkceChallenge(\$verifier),"),
        'beginLogin computes the authorize-request code_challenge via self::buildPkceChallenge($verifier)'
    );
    assertTrue(
        !str_contains($userAuthSource, "'code_challenge' => self::b64url(hash('sha256', \$verifier, true))"),
        'beginLogin no longer contains an inline base64url(sha256()) code_challenge expression'
    );
    assertTrue(
        str_contains($userAuthSource, '!self::isValidCsrfFormat($sent)'),
        'UserAuth::requireCsrf fast-fails malformed CSRF tokens via self::isValidCsrfFormat($sent)'
    );
    // 0e. Pure UserAuth::isValidCsrfFormat accepts only 32-128 hexadecimal characters without starting a session
    $csrfSessionStatus = session_status();
    assertTrue($csrfSessionStatus === PHP_SESSION_NONE, 'no PHP session is active before exercising the pure isValidCsrfFormat validator');
    assertTrue(UserAuth::isValidCsrfFormat(str_repeat('0', 32)) === true, 'isValidCsrfFormat accepts the minimal 32-character hexadecimal token');
    assertTrue(UserAuth::isValidCsrfFormat(str_repeat('f', 128)) === true, 'isValidCsrfFormat accepts the maximal 128-character hexadecimal token');
    assertTrue(UserAuth::isValidCsrfFormat(bin2hex(random_bytes(24))) === true, 'isValidCsrfFormat accepts a canonical 48-character bin2hex(random_bytes(24)) CSRF token');
    assertTrue(UserAuth::isValidCsrfFormat('0123456789abcdef0123456789ABCDEF') === true, 'isValidCsrfFormat accepts mixed-case hexadecimal digits');
    assertTrue(UserAuth::isValidCsrfFormat('') === false, 'isValidCsrfFormat rejects the empty string');
    assertTrue(UserAuth::isValidCsrfFormat(str_repeat('0', 31)) === false, 'isValidCsrfFormat rejects 31-character tokens below the minimum length');
    assertTrue(UserAuth::isValidCsrfFormat(str_repeat('0', 129)) === false, 'isValidCsrfFormat rejects 129-character tokens above the maximum length');
    assertTrue(UserAuth::isValidCsrfFormat('0123456789abcdef0123456789abcdeg') === false, 'isValidCsrfFormat rejects non-hexadecimal characters such as g');
    assertTrue(UserAuth::isValidCsrfFormat('0123456789abcdef0123456789abcde-') === false, 'isValidCsrfFormat rejects base64url punctuation inside the token');
    assertTrue(UserAuth::isValidCsrfFormat(' 0123456789abcdef0123456789abcdef') === false, 'isValidCsrfFormat rejects leading whitespace without trimming');
    assertTrue(UserAuth::isValidCsrfFormat('0123456789abcdef0123456789abcdef ') === false, 'isValidCsrfFormat rejects trailing whitespace without trimming');
    assertTrue(UserAuth::isValidCsrfFormat('0123456789abcdef0123456789abcdef' . "\n") === false, 'isValidCsrfFormat rejects a trailing newline via the strict D end anchor');
    $csrfFormatProbe = 'deadbeef' . str_repeat('0', 24);
    assertTrue(
        UserAuth::isValidCsrfFormat($csrfFormatProbe) === true
            && UserAuth::isValidCsrfFormat($csrfFormatProbe) === true
            && $csrfFormatProbe === 'deadbeef' . str_repeat('0', 24),
        'isValidCsrfFormat is pure: repeated calls are deterministic and the input value is never mutated'
    );
    assertTrue(session_status() === PHP_SESSION_NONE, 'isValidCsrfFormat never calls session_start(): the session remains inactive (PHP_SESSION_NONE)');
    // 1. Config & catalog sync fallback + live versions.json sync
    $versionsFile = $tmpDir . '/versions.json';
    $customProfile = [
        'schema' => 'dsllm.oqlos-page/2',
        'revision' => 2,
        'packages' => [
            ['id' => 'oqlos-lab-start', 'name' => 'OqlOS Lab Start', 'summary' => 'Test', 'price' => '3 900 PLN', 'unit' => '/ netto', 'featured' => false, 'enabled' => true],
            ['id' => 'oqlos-hardware-rig', 'name' => 'OqlOS Hardware Rig', 'summary' => 'Test', 'price' => '7 900 PLN', 'unit' => '/ netto', 'featured' => true, 'enabled' => true],
            ['id' => 'oqlos-dsllm-studio', 'name' => 'DSLLM Studio & Plesk', 'summary' => 'Test', 'price' => '12 900 PLN', 'unit' => '/ netto', 'featured' => false, 'enabled' => true],
            ['id' => 'oqlos-enterprise-gxp', 'name' => 'Enterprise / ISO 17025 & GxP', 'summary' => 'Test', 'price' => 'Indywidualnie', 'unit' => '/ lab', 'featured' => false, 'enabled' => true],
        ],
    ];
    file_put_contents($versionsFile, json_encode(['versions' => [['revision' => 2, 'profile' => $customProfile]]]));
    $cfgFile = $tmpDir . '/user.config.php';
    file_put_contents($cfgFile, "<?php return " . var_export([
        'db_path' => $tmpDir . '/orders.sqlite',
        'dsl_versions_file' => $versionsFile,
        'merchant_secret' => 'test-merchant-secret',
        'entitlement_secret' => 'test-entitlement-secret',
    ], true) . ";\n");
    putenv('OQLOS_USER_CONFIG=' . $cfgFile);
    $cfg = UserConfig::load();
    $pkgs = UserCatalog::packages($cfg);
    assertTrue(count($pkgs) === 4, 'four packages loaded from versions.json');
    $rig = UserCatalog::findPackage($cfg, 'oqlos-hardware-rig');
    assertTrue($rig !== null && $rig['net_minor'] === 790000 && $rig['supports_addon_support'] === true, 'hardware rig parsed to 790000 groszy');

    $summary = UserCatalog::summarizePackages($pkgs);
    assertTrue(
        $summary['total'] === 4
        && $summary['priced'] === 3
        && $summary['quote_only'] === 1
        && $summary['min_net_minor'] === 390000
        && $summary['max_net_minor'] === 1290000,
        'summarizePackages returns B2B catalog totals with priced/quote_only split and min/max net_minor'
    );
    assertTrue(
        UserCatalog::summarizePackages([$pkgs[3]]) === ['total' => 1, 'priced' => 0, 'quote_only' => 1, 'min_net_minor' => null, 'max_net_minor' => null],
        'summarizePackages counts quote-only packages and excludes them from min/max net_minor'
    );
    assertTrue(
        UserCatalog::summarizePackages([]) === ['total' => 0, 'priced' => 0, 'quote_only' => 0, 'min_net_minor' => null, 'max_net_minor' => null],
        'summarizePackages on empty catalog returns zero counts and null min/max net_minor'
    );
    // 1a. findEnabledPackages returns only packages with enabled !== false
    $enabledPkgs = UserCatalog::findEnabledPackages($cfg);
    assertTrue(
        count($enabledPkgs) === 4
        && array_column($enabledPkgs, 'id') === array_column($pkgs, 'id'),
        'findEnabledPackages returns all four enabled packages in catalog order'
    );
    $disabledVersionsFile = $tmpDir . '/versions-disabled.json';
    file_put_contents($disabledVersionsFile, json_encode(['versions' => [[
        'revision' => 3,
        'profile' => [
            'schema' => 'dsllm.oqlos-page/2',
            'packages' => [
                ['id' => 'oqlos-lab-start', 'name' => 'OqlOS Lab Start', 'summary' => 'Test', 'price' => '3 900 PLN', 'unit' => '/ netto', 'featured' => false, 'enabled' => true],
                ['id' => 'oqlos-legacy-disabled', 'name' => 'OqlOS Legacy Disabled', 'summary' => 'Test', 'price' => '1 000 PLN', 'unit' => '/ netto', 'featured' => false, 'enabled' => false],
            ],
        ],
    ]]]));
    $cfgDisabled = $cfg;
    $cfgDisabled['dsl_versions_file'] = $disabledVersionsFile;
    $enabledFiltered = UserCatalog::findEnabledPackages($cfgDisabled);
    assertTrue(
        count($enabledFiltered) === 1
        && $enabledFiltered[0]['id'] === 'oqlos-lab-start'
        && !in_array('oqlos-legacy-disabled', array_column($enabledFiltered, 'id'), true),
        'findEnabledPackages drops packages marked enabled === false'
    );
    assertTrue(
        UserCatalog::enabledPackageIds($cfg) === ['oqlos-lab-start', 'oqlos-hardware-rig', 'oqlos-dsllm-studio', 'oqlos-enterprise-gxp'],
        'enabledPackageIds returns exact ordered enabled package IDs'
    );
    assertTrue(
        UserCatalog::enabledPackageIds($cfgDisabled) === ['oqlos-lab-start'],
        'enabledPackageIds excludes disabled packages'
    );
    $cfgSnap = $cfg;
    assertTrue(
        UserCatalog::countEnabledPackages($cfg) === count(UserCatalog::findEnabledPackages($cfg))
        && UserCatalog::countEnabledPackages($cfg) === 4
        && UserCatalog::countEnabledPackages($cfgDisabled) === 1
        && $cfg === $cfgSnap,
        'countEnabledPackages matches enabled package count cleanly without mutating config'
    );
    $cfgSnap = $cfgDisabled;
    UserCatalog::enabledPackageIds($cfgDisabled);
    assertTrue($cfgDisabled === $cfgSnap, 'enabledPackageIds never mutates config');
    // 1a-bis. isKnownPackage: pure existence check delegating to findPackage()
    assertTrue(UserCatalog::isKnownPackage($cfg, 'oqlos-hardware-rig') === true, 'isKnownPackage returns true for a package id present in the catalog');
    assertTrue(UserCatalog::isKnownPackage($cfg, 'oqlos-unknown-plan') === false, 'isKnownPackage returns false for an id missing from the catalog');
    assertTrue(UserCatalog::isKnownPackage($cfg, '') === false, 'isKnownPackage returns false for an empty id');
    assertTrue(
        UserCatalog::isKnownPackage($cfgDisabled, 'oqlos-legacy-disabled') === false
        && UserCatalog::isKnownPackage($cfgDisabled, 'oqlos-lab-start') === true,
        'isKnownPackage treats disabled package ids as unknown'
    );
    $cfgSnapshot = $cfg;
    foreach (['oqlos-lab-start', 'oqlos-hardware-rig', 'oqlos-dsllm-studio', 'oqlos-enterprise-gxp'] as $knownId) {
        assertTrue(UserCatalog::isKnownPackage($cfg, $knownId) === true, "isKnownPackage recognizes {$knownId}");
    }
    assertTrue($cfg === $cfgSnapshot, 'isKnownPackage does not mutate the passed config array');
    // 1b. Public OpenAPI endpoint (GET op=openapi) documents API without weakening 401 gates
    $apiScript = dirname(__DIR__) . '/app/public/api.php';
    $cfgDisabledFile = $tmpDir . '/user-disabled.config.php';
    file_put_contents($cfgDisabledFile, "<?php\nreturn " . var_export($cfgDisabled, true) . ";\n");
    $catDisabledResp = $invokeLocalPhp($apiScript, ['op' => 'catalog'], ['OQLOS_USER_CONFIG' => $cfgDisabledFile], $sessDir);
    $catDisabledJson = json_decode((string)$catDisabledResp['body'], true);
    assertTrue(
        $catDisabledResp['status'] === 200
        && is_array($catDisabledJson)
        && count($catDisabledJson['packages'] ?? []) === 1
        && ($catDisabledJson['packages'][0]['id'] ?? '') === 'oqlos-lab-start',
        'op=catalog uses findEnabledPackages() to exclude disabled packages'
    );
    $hzDisabledResp = $invokeLocalPhp($apiScript, ['op' => 'healthz'], ['OQLOS_USER_CONFIG' => $cfgDisabledFile], $sessDir);
    $hzDisabledJson = json_decode((string)$hzDisabledResp['body'], true);
    assertTrue(
        $hzDisabledResp['status'] === 200
        && is_array($hzDisabledJson)
        && ($hzDisabledJson['packages_count'] ?? null) === 1
        && str_contains((string)file_get_contents(dirname(__DIR__) . '/app/public/api.php'), '$packagesCount = UserCatalog::countEnabledPackages($cfg);'),
        'op=healthz packages_count counts only enabled packages via UserCatalog::countEnabledPackages($cfg)'
    );
    $openapiResp = $invokeLocalPhp($apiScript, ['op' => 'openapi'], ['OQLOS_USER_CONFIG' => $cfgFile], $sessDir);
    assertTrue($openapiResp['status'] === 200, 'openapi endpoint is public and returns 200');
    $openapiDoc = json_decode((string)$openapiResp['body'], true);
    assertTrue(
        is_array($openapiDoc)
        && ($openapiDoc['ok'] ?? false) === true
        && ($openapiDoc['openapi'] ?? '') === '3.1.0'
        && ($openapiDoc['components']['securitySchemes']['personauth_session']['name'] ?? '') === 'oqlos_user_sid',
        'openapi returns OpenAPI 3.1.0 JSON document with oqlos_user_sid cookie scheme'
    );
    $oaEtagInit = '"' . hash('sha256', (string)$openapiResp['body']) . '"';
    $oa304Init = $invokeLocalPhp($apiScript, ['op' => 'openapi'], ['OQLOS_USER_CONFIG' => $cfgFile], $sessDir, ['HTTP_IF_NONE_MATCH' => $oaEtagInit]);
    assertTrue($oa304Init['status'] === 304 && $oa304Init['body'] === '', 'openapi honors HTTP_IF_NONE_MATCH 304');
    $oa200MismatchInit = $invokeLocalPhp($apiScript, ['op' => 'openapi'], ['OQLOS_USER_CONFIG' => $cfgFile], $sessDir, ['HTTP_IF_NONE_MATCH' => '"mismatch"']);
    assertTrue($oa200MismatchInit['status'] === 200, 'openapi returns 200 on mismatched If-None-Match');
    foreach ([
        'healthz' => ['get', 'public'],
        'openapi' => ['get', 'public'],
        'security' => ['get', 'public'],
        'catalog' => ['get', 'public'],
        'session' => ['get', 'public'],
        'nip/lookup' => ['get', 'session'],
        'orders' => ['get', 'session'],
        'orders/create' => ['post', 'session+csrf'],
        'orders/summary' => ['get', 'session'],
        'orders/events' => ['get', 'session'],
        'orders/proforma' => ['post', 'session+csrf'],
        'orders/proforma/view' => ['get', 'session'],
        'orders/entitlement' => ['get', 'session'],
        'orders/export.csv' => ['get', 'session'],
    ] as $docOp => [$docVerb, $docAuth]) {
        $docEntry = $openapiDoc['paths']['/api.php?op=' . $docOp][$docVerb] ?? null;
        assertTrue(is_array($docEntry) && ($docEntry['x-auth'] ?? '') === $docAuth, "openapi documents {$docOp} as {$docVerb} requiring {$docAuth}");
    }
    $healthResp = $invokeLocalPhp($apiScript, ['op' => 'healthz'], ['OQLOS_USER_CONFIG' => $cfgFile], $sessDir);
    assertTrue($healthResp['status'] === 200 && str_contains((string)$healthResp['body'], '"service":"oqlos-user"'), 'healthz remains public');
    $healthJson = json_decode((string)$healthResp['body'], true);
    assertTrue(
        is_array($healthJson)
        && ($healthJson['ok'] ?? false) === true
        && ($healthJson['schema'] ?? '') === 'oqlos.user/v1',
        'healthz keeps ok=true and schema oqlos.user/v1 alongside the new fields'
    );
    assertTrue(
        is_array($healthJson)
        && ($healthJson['packages_count'] ?? null) === count($pkgs)
        && ($healthJson['packages_count'] ?? null) === 4,
        'healthz reports packages_count matching the versions.json catalog (4 packages)'
    );
    assertTrue(
        is_array($healthJson)
        && is_bool($healthJson['router_enabled'] ?? null)
        && $healthJson['router_enabled'] === (bool)PayClient::usesCentralRouter($cfg),
        'healthz reports router_enabled as a boolean consistent with PayClient::usesCentralRouter'
    );
    assertTrue(
        !str_contains((string)$healthResp['body'], 'test-merchant-secret')
        && !str_contains((string)$healthResp['body'], 'test-entitlement-secret')
        && !str_contains((string)$healthResp['body'], 'secret'),
        'healthz response does not leak configured secrets or secret key names'
    );
    $securityResp = $invokeLocalPhp($apiScript, ['op' => 'security'], ['OQLOS_USER_CONFIG' => $cfgFile], $sessDir);
    assertTrue($securityResp['status'] === 200, 'op=security is public and returns 200');
    assertTrue(
        str_starts_with((string)$securityResp['body'], 'Contact: mailto:security@oqlos.com')
        && preg_match('/^Expires: \d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/m', (string)$securityResp['body']) === 1,
        'op=security serves RFC 9116 security.txt with Contact and Expires fields'
    );
    foreach (['orders', 'orders/summary'] as $gatedOp) {
        $anonResp = $invokeLocalPhp($apiScript, ['op' => $gatedOp], ['OQLOS_USER_CONFIG' => $cfgFile], $sessDir);
        assertTrue($anonResp['status'] === 401, "op={$gatedOp} without session is still gated with 401");
    }

    // 1b2. UserAuth pure e-mail masker (first local-part char + fixed '***', no length leak)
    assertTrue(UserAuth::maskEmail('jan.kowalski@example.com') === 'j***@example.com', 'maskEmail keeps only the first local-part character');
    assertTrue(UserAuth::maskEmail('a@b.pl') === 'a***@b.pl', 'maskEmail handles the shortest valid address');
    assertTrue(
        UserAuth::maskEmail('jane@example.com') === 'j***@example.com'
        && UserAuth::maskEmail('john.smith@example.com') === 'j***@example.com',
        'maskEmail uses a fixed *** so local-part length never leaks'
    );
    assertTrue(UserAuth::maskEmail('JANE.DOE@EXAMPLE.COM') === 'j***@example.com', 'maskEmail lowercases the kept character and the domain');
    assertTrue(UserAuth::maskEmail('  jan@example.com  ') === 'j***@example.com', 'maskEmail trims surrounding whitespace before masking');
    $sessionStatusBeforeMask = session_status();
    assertTrue(UserAuth::maskEmail('jan@example.com') === 'j***@example.com', 'maskEmail masks without starting a session');
    assertTrue(session_status() === $sessionStatusBeforeMask, 'maskEmail is pure and leaves session status untouched');
    foreach ([
        '',
        '   ',
        'not-an-email',
        '@example.com',
        'jan@',
        'jan@@example.com',
        'jan example.com',
        "jan@example.com\r\nBcc: evil@oqlos.com",
        '<script>alert(1)</script>@evil.pl',
    ] as $badEmail) {
        assertTrue(UserAuth::maskEmail($badEmail) === '', 'maskEmail returns empty string for empty/invalid e-mail ' . var_export($badEmail, true));
    }

    // 1c. UserAuth strict identifier sanitizers (valid ids pass, traversal/XSS rejected)
    assertTrue(UserAuth::sanitizePlanId('oqlos-lab-start') === 'oqlos-lab-start', 'sanitizePlanId accepts a valid lowercase slug');
    assertTrue(UserAuth::sanitizePlanId('  plan-2024  ') === 'plan-2024', 'sanitizePlanId trims surrounding whitespace before validating');
    assertTrue(UserAuth::sanitizePlanId(str_repeat('a', 48)) === str_repeat('a', 48), 'sanitizePlanId accepts the maximum 48-character slug');
    foreach ([
        '',
        '../etc/passwd',
        '..%2F..%2Fetc%2Fpasswd',
        'plans/../../admin',
        '<script>alert(1)</script>',
        '"><img src=x onerror=alert(1)>',
        "plan'; DROP TABLE plans; --",
        'Plan With Spaces',
        'UPPER-CASE-PLAN',
        str_repeat('a', 49),
    ] as $badPlan) {
        assertTrue(UserAuth::sanitizePlanId($badPlan) === '', 'sanitizePlanId rejects unsafe plan id: ' . $badPlan);
    }
    assertTrue(UserAuth::sanitizeOrderId('ord_5f1c9a7b3d2e4f6a') === 'ord_5f1c9a7b3d2e4f6a', 'sanitizeOrderId accepts an underscore order id');
    assertTrue(UserAuth::sanitizeOrderId('OQL-202401-AB12') === 'OQL-202401-AB12', 'sanitizeOrderId accepts uppercase letters and hyphens');
    assertTrue(UserAuth::sanitizeOrderId(str_repeat('a', 64)) === str_repeat('a', 64), 'sanitizeOrderId accepts the maximum 64-character id');
    foreach ([
        '',
        '../orders/123',
        'orders/123',
        'ord"><img src=x onerror=alert(1)>',
        '<script>alert(1)</script>',
        "ord'; DROP TABLE orders; --",
        "ord\tinjected",
        str_repeat('a', 65),
    ] as $badOrderId) {
        assertTrue(UserAuth::sanitizeOrderId($badOrderId) === '', 'sanitizeOrderId rejects unsafe order id: ' . $badOrderId);
    }

    // 1d. UserAuth::maskEmail privacy-safe audit helper
    assertTrue(UserAuth::maskEmail('alpha@example.com') === 'a***@example.com', 'maskEmail masks standard address');
    assertTrue(UserAuth::maskEmail('  Alice.LongName@Example.COM  ') === 'a***@example.com', 'maskEmail trims and lowercases domain and local prefix');
    assertTrue(UserAuth::maskEmail('x@oqlos.com') === 'x***@oqlos.com', 'maskEmail handles single-char local part');
    assertTrue(
        strlen(UserAuth::maskEmail('ab@oqlos.com')) === strlen(UserAuth::maskEmail('abcdefghijklmnop@oqlos.com')),
        'maskEmail uses fixed-length *** mask without leaking local-part length'
    );
    foreach ([
        '',
        '   ',
        'no-at-sign',
        '@oqlos.com',
        'user@',
        'a@b@c.pl',
        'bad user@oqlos.com',
        "a@oqlos.com\nbcc:x",
    ] as $badEmail) {
        assertTrue(UserAuth::maskEmail($badEmail) === '', 'maskEmail returns empty string for invalid email');
    }

    // 2. B2B VAT calculations
    $vatPl = UserCatalog::computeVat(790000, 'PL', 'PL1234567890');
    assertTrue($vatPl['vat_bps'] === 2300 && $vatPl['vat_minor'] === 181700 && $vatPl['gross_minor'] === 971700, 'PL 23% VAT exact');
    $vatEu = UserCatalog::computeVat(790000, 'DE', 'DE123456789');
    assertTrue($vatEu['vat_bps'] === 0 && $vatEu['gross_minor'] === 790000, 'DE VAT-UE 0% Reverse Charge');
    $vatUs = UserCatalog::computeVat(790000, 'US', '');
    assertTrue($vatUs['vat_bps'] === 0 && $vatUs['gross_minor'] === 790000, 'Non-EU export 0%');

    // 2b. formatPlnMinor renders minor grosz integers as space-grouped PLN labels
    assertTrue(UserCatalog::formatPlnMinor(1586700) === '15 867,00 PLN', 'formatPlnMinor space-groups zloty and keeps two grosz decimals');
    assertTrue(UserCatalog::formatPlnMinor(0) === '0,00 PLN', 'formatPlnMinor renders zero as 0,00 PLN');
    assertTrue(UserCatalog::formatPlnMinor(390000) === '3 900,00 PLN' && UserCatalog::formatPlnMinor(790000) === '7 900,00 PLN', 'formatPlnMinor renders catalog net prices');
    assertTrue(UserCatalog::formatPlnMinor($vatPl['gross_minor']) === '9 717,00 PLN', 'formatPlnMinor renders the computed PL gross_minor with grouped zloty');
    assertTrue(UserCatalog::formatPlnMinor(5) === '0,05 PLN' && UserCatalog::formatPlnMinor(99) === '0,99 PLN' && UserCatalog::formatPlnMinor(100) === '1,00 PLN', 'formatPlnMinor pads sub-zloty amounts with a leading zero');
    assertTrue(UserCatalog::formatPlnMinor(12345) === '123,45 PLN', 'formatPlnMinor keeps zloty below one thousand ungrouped');
    assertTrue(UserCatalog::formatPlnMinor(1000000) === '10 000,00 PLN', 'formatPlnMinor groups at every thousands boundary');
    assertTrue(UserCatalog::formatPlnMinor(-1586700) === '-15 867,00 PLN', 'formatPlnMinor prefixes negative amounts with a minus sign');
    assertTrue(UserCatalog::formatPlnMinor(-12345) === '-123,45 PLN' && UserCatalog::formatPlnMinor(-5) === '-0,05 PLN', 'formatPlnMinor formats negative grosze without sign bleed into decimals');
    assertTrue(UserCatalog::formatPlnMinor(PHP_INT_MIN) === '-92 233 720 368 547 758,08 PLN', 'formatPlnMinor survives PHP_INT_MIN without float overflow');
    assertTrue(UserCatalog::formatPlnMinor(790000) === UserCatalog::formatPlnMinor(790000), 'formatPlnMinor is pure and deterministic');

    // 2c. Pure NipLookup::isValidPlNip validator (strips optional PL prefix and separators)
    assertTrue(NipLookup::isValidPlNip('5260001246') === true, 'isValidPlNip accepts a checksum-valid 10-digit PL NIP');
    assertTrue(NipLookup::isValidPlNip('PL526-000-12-46') === true, 'isValidPlNip strips the optional PL prefix and hyphen separators');
    assertTrue(NipLookup::isValidPlNip('  pl 526 000 12.46 ') === true, 'isValidPlNip trims whitespace, lowercases the prefix, strips spaces and dots');
    assertTrue(NipLookup::isValidPlNip('5260001247') === false, 'isValidPlNip rejects a wrong check digit');
    assertTrue(NipLookup::isValidPlNip('1234567890') === false, 'isValidPlNip rejects a mod-11 checksum equal to 10');
    assertTrue(NipLookup::isValidPlNip('PL526000124') === false, 'isValidPlNip rejects only 9 digits after prefix strip');
    assertTrue(NipLookup::isValidPlNip('PL') === false, 'isValidPlNip rejects a bare PL prefix without digits');
    assertTrue(NipLookup::isValidPlNip('') === false, 'isValidPlNip rejects an empty string');

    // 2d. Pure NipLookup::isValidEuVatFormat validator
    assertTrue(NipLookup::isValidEuVatFormat('PL5260001246') === true, 'isValidEuVatFormat accepts valid PL VAT ID');
    assertTrue(NipLookup::isValidEuVatFormat('PL 526-000-12-46') === true, 'isValidEuVatFormat strips separators');
    assertTrue(NipLookup::isValidEuVatFormat('DE129274202') === true, 'isValidEuVatFormat accepts DE VAT ID');
    assertTrue(NipLookup::isValidEuVatFormat('FR12345678901') === true, 'isValidEuVatFormat accepts FR VAT ID');
    assertTrue(NipLookup::isValidEuVatFormat('EL094014201') === true, 'isValidEuVatFormat accepts EL alias for GR');
    foreach (['', '5260001246', 'PL1234567890', 'US123456789', 'DE123', 'DE123456789012345', 'DE1234_567'] as $badEuVat) {
        assertTrue(NipLookup::isValidEuVatFormat($badEuVat) === false, 'isValidEuVatFormat rejects invalid VAT: ' . $badEuVat);
    }

    // 3. Order creation, customer isolation, Proforma, HMAC webhook -> signed entitlement
    $store = new UserStore((string)$cfg['db_path']);
    $actorA = ['sub' => 'usr_alpha', 'email' => 'alpha@example.com'];
    $actorB = ['sub' => 'usr_beta', 'email' => 'beta@example.com'];

    $order = $store->createOrder($actorA, $rig, [
        'buyer_name' => 'Lab Alpha Sp. z o.o.',
        'buyer_nip' => 'PL1234567890',
        'buyer_country' => 'PL',
        'buyer_address' => 'ul. Testowa 1',
        'tenant_slug' => 'lab01.alpha.pl',
        'add_support' => true,
    ]);
    assertTrue($order['net_minor'] === 970000 && $order['status'] === 'created', 'order created with support addon (9700 PLN net)');

    // 3b. countOrdersByStatus aggregates order counts by status across all customers
    assertTrue($store->countOrdersByStatus() === ['created' => 1], 'countOrdersByStatus returns created => 1 for the first order');
    assertTrue($store->countCustomerOrders($actorA['sub']) === 1, 'countCustomerOrders returns 1 for actorA after first order');
    assertTrue($store->countCustomerOrders($actorB['sub']) === 0, 'countCustomerOrders returns 0 for actorB with no orders');
    assertTrue($store->countCustomerOrders('') === 0 && $store->countCustomerOrders('usr_missing') === 0, 'countCustomerOrders returns 0 for empty or unknown sub');
    $countsStore = new UserStore($tmpDir . '/orders-counts.sqlite');
    assertTrue($countsStore->countOrdersByStatus() === [], 'countOrdersByStatus returns empty array on empty orders table');
    assertTrue($countsStore->countAllOrders() === 0, 'countAllOrders returns 0 on empty orders table');
    assertTrue($countsStore->countCustomerOrders($actorA['sub']) === 0, 'countCustomerOrders returns 0 on empty orders table');
    $countsOrderA = $countsStore->createOrder($actorA, $rig, [
        'buyer_name' => 'Counters Sp. z o.o.',
        'buyer_nip' => 'PL1234567890',
        'buyer_country' => 'PL',
        'buyer_address' => 'ul. Licznikowa 2',
        'tenant_slug' => 'lab02.alpha.pl',
        'add_support' => false,
    ]);
    $countsStore->issueProforma((string)$countsOrderA['id'], $actorA['sub']);
    $countsStore->createOrder($actorB, $rig, [
        'buyer_name' => 'Counters Beta Sp. z o.o.',
        'buyer_nip' => 'PL1234567890',
        'buyer_country' => 'PL',
        'buyer_address' => 'ul. Licznikowa 3',
        'tenant_slug' => 'lab02.beta.pl',
        'add_support' => false,
    ]);
    $countsByStatus = $countsStore->countOrdersByStatus();
    ksort($countsByStatus);
    assertTrue(
        $countsByStatus === ['awaiting_transfer' => 1, 'created' => 1],
        'countOrdersByStatus groups order counts by status across all customers'
    );
    assertTrue(
        $countsStore->countAllOrders() === 2
        && $countsStore->countCustomerOrders($actorA['sub']) === 1
        && $countsStore->countCustomerOrders($actorB['sub']) === 1
        && $countsStore->countCustomerOrders('usr_unknown') === 0,
        'countCustomerOrders and countAllOrders count orders accurately'
    );
    $emptyHasStore = new UserStore($tmpDir . '/empty-has.sqlite');
    assertTrue(
        $countsStore->hasCustomerOrders($actorA['sub']) === true
        && $countsStore->hasCustomerOrders($actorB['sub']) === true
        && $countsStore->hasCustomerOrders('usr_unknown') === false
        && $countsStore->hasCustomerOrders('') === false
        && $emptyHasStore->hasCustomerOrders($actorA['sub']) === false
        && $emptyHasStore->countAllOrders() === 0,
        'hasCustomerOrders detects customer orders without mutating SQLite rows'
    );
    assertTrue(
        $countsStore->findLatestByCustomer('') === null
        && $countsStore->findLatestByCustomer('   ') === null
        && $countsStore->findLatestByCustomer('usr_unknown') === null,
        'findLatestByCustomer returns null for empty, blank, or unknown customer_sub'
    );
    $secondOrderA = $countsStore->createOrder($actorA, $rig, [
        'buyer_name' => 'Counters Gamma Sp. z o.o.',
        'buyer_nip' => 'PL1234567890',
        'buyer_country' => 'PL',
        'buyer_address' => 'ul. Licznikowa 4',
        'tenant_slug' => 'lab03.alpha.pl',
        'add_support' => false,
    ]);
    $latestOrderA = $countsStore->findLatestByCustomer($actorA['sub']);
    assertTrue(
        is_array($latestOrderA) && ($latestOrderA['id'] ?? '') === $secondOrderA['id']
        && $countsStore->countAllOrders() === 3,
        'findLatestByCustomer returns newest order for customer_sub without mutating rows'
    );
    $recent1 = $countsStore->listRecentOrders(1);
    $recent0 = $countsStore->listRecentOrders(0);
    $recent50 = $countsStore->listRecentOrders(50);
    assertTrue(
        count($recent1) === 1 && ($recent1[0]['id'] ?? '') === $secondOrderA['id']
        && count($recent0) === 1 && ($recent0[0]['id'] ?? '') === $secondOrderA['id']
        && count($recent50) === 3 && ($recent50[0]['id'] ?? '') === $secondOrderA['id']
        && $countsStore->countAllOrders() === 3,
        'listRecentOrders returns newest orders bounded cleanly without mutating rows'
    );

    $isolated = false;
    try {
        $store->issueProforma($order['id'], $actorB['sub']);
    } catch (\RuntimeException $e) {
        $isolated = ($e->getCode() === 404);
    }
    assertTrue($isolated, 'cross-customer proforma access rejected with 404');

    $proforma = $store->issueProforma($order['id'], $actorA['sub']);
    assertTrue($proforma['status'] === 'awaiting_transfer' && str_starts_with($proforma['payment_reference'], 'OQL-'), 'B2B proforma issued');
    // 3a. UserStore::findByReference — case-sensitive exact payment_reference lookup
    $byRef = $store->findByReference((string)$proforma['payment_reference']);
    assertTrue(
        $byRef !== null
        && $byRef['id'] === $order['id']
        && $byRef['customer_sub'] === $actorA['sub']
        && $byRef['status'] === 'awaiting_transfer',
        'findByReference returns the order row for an exact payment_reference match'
    );
    assertTrue(
        $store->findByReference(strtolower((string)$proforma['payment_reference'])) === null,
        'findByReference is case-sensitive: lowercased reference does not match'
    );
    assertTrue(
        $store->findByReference(substr((string)$proforma['payment_reference'], 0, -1)) === null,
        'findByReference requires a full exact reference (no prefix match)'
    );
    assertTrue(
        $store->findByReference('') === null && $store->findByReference('OQL-000000-NOPE') === null,
        'findByReference returns null for empty or unknown references'
    );
    // 3b. UserStore::hasOrder & PayClient::buildCheckoutUrl
    assertTrue($store->hasOrder((string)$order['id']) === true, 'hasOrder returns true for existing valid order id');
    assertTrue($store->hasOrder('ord_0000000000000000') === false, 'hasOrder returns false for missing valid-format order id');
    assertTrue($store->hasOrder('') === false && $store->hasOrder('../bad') === false, 'hasOrder returns false for empty and malformed ids');
    assertTrue(
        PayClient::buildCheckoutUrl('https://pay.oqlos.com/', [
            'intent' => 'rpay 01',
            'order' => 'ord_123',
            'empty' => '',
            'blank' => '   ',
            'nil' => null,
        ]) === 'https://pay.oqlos.com/?intent=rpay%2001&order=ord_123',
        'buildCheckoutUrl trims base slash, encodes values and drops empty/null params'
    );
    assertTrue(
        PayClient::buildCheckoutUrl('https://pay.oqlos.com/', []) === 'https://pay.oqlos.com/',
        'buildCheckoutUrl returns trailing slash URL when all params are omitted'
    );
    $xssOrder = array_merge($proforma, [
        'buyer_name' => '<script>alert(1)</script> Sp. z o.o.',
        'buyer_address' => 'ul. Testowa 1"><img src=x onerror=alert(2)>',
    ]);
    $proformaHtml = UserRenderer::renderProforma($xssOrder);
    assertTrue(
        str_contains($proformaHtml, 'prototypowanie.pl')
        && str_contains($proformaHtml, (string)$proforma['payment_reference'])
        && str_contains($proformaHtml, '11 931,00 PLN')
        && str_contains($proformaHtml, '&lt;script&gt;alert(1)&lt;/script&gt;')
        && !str_contains($proformaHtml, '<script>alert(1)</script>')
        && str_contains($proformaHtml, 'ul. Testowa 1&quot;&gt;&lt;img src=x onerror=alert(2)&gt;')
        && !str_contains($proformaHtml, '<img src=x onerror=alert(2)>')
        && !str_contains($proformaHtml, 'Testowa 1"><img'),
        'renderProforma emits seller, reference, gross PLN amount and HTML-entity escapes malicious buyer_name/buyer_address'
    );
    assertTrue(
        str_contains($proformaHtml, '<meta name="robots" content="noindex, nofollow">'),
        'renderProforma head emits noindex, nofollow robots meta'
    );

    // Signed webhook test
    $webhookBody = (string)json_encode([
        'event' => 'payment.paid',
        'session' => [
            'id' => 'pay_test_123',
            'external_order_id' => $order['id'],
            'status' => 'paid',
            'provider' => 'stripe_sandbox',
            'is_live' => false,
            'gross_minor' => $proforma['gross_minor'],
            'currency' => 'PLN',
            'payment_reference' => 'ch_test_001',
            'receipt_sha256' => hash('sha256', 'receipt-1'),
        ],
    ]);
    $ts = (string)time();
    $sig = PayClient::signPayload($ts, $webhookBody, 'test-merchant-secret');
    $verified = PayClient::verifyWebhook([
        'HTTP_X_OQLOS_PAY_TIMESTAMP' => $ts,
        'HTTP_X_OQLOS_PAY_SIGNATURE' => $sig,
    ], $webhookBody, 'test-merchant-secret');
    $paid = $store->applyPaymentSession((array)$verified['session'], 'test-entitlement-secret');
    assertTrue($paid['status'] === 'paid' && !empty($paid['entitlement_json']), 'webhook transitions order to paid with entitlement');
    assertTrue(
        str_contains((string)file_get_contents(dirname(__DIR__) . '/app/lib/PayClient.php'), '!self::isValidWebhookTimestamp($ts, time())'),
        'PayClient::verifyWebhook delegates replay guard to self::isValidWebhookTimestamp($ts, time())'
    );
    foreach ([(string)(time() - 600), 'not-a-ts'] as $badWebhookTs) {
        $badWebhookThrown = false;
        try {
            PayClient::verifyWebhook([
                'HTTP_X_OQLOS_PAY_TIMESTAMP' => $badWebhookTs,
                'HTTP_X_OQLOS_PAY_SIGNATURE' => PayClient::signPayload($badWebhookTs, $webhookBody, 'test-merchant-secret'),
            ], $webhookBody, 'test-merchant-secret');
        } catch (\RuntimeException $e) {
            $badWebhookThrown = ($e->getCode() === 401 && $e->getMessage() === 'Nieprawidłowy znacznik czasu webhooka.');
        }
        assertTrue($badWebhookThrown, 'verifyWebhook rejects bad webhook timestamp with 401: ' . $badWebhookTs);
    }
    $ent = json_decode((string)$paid['entitlement_json'], true);
    assertTrue(is_array($ent) && ($ent['schema'] ?? '') === 'oqlos.entitlement/v1' && !empty($ent['hmac_sha256']), 'oqlos.entitlement/v1 schema & HMAC valid');

    $events = $store->listEvents((string)$order['id']);
    assertTrue(
        count($events) === 3
        && array_column($events, 'event_type') === ['order.created', 'payment.awaiting_transfer', 'payment.paid']
        && $events[0]['id'] < $events[1]['id'] && $events[1]['id'] < $events[2]['id']
        && ($events[0]['detail']['plan_id'] ?? '') === 'oqlos-hardware-rig'
        && ($events[1]['detail']['mode'] ?? '') === 'b2b_proforma'
        && ($events[2]['detail']['provider'] ?? '') === 'stripe_sandbox',
        'UserStore::listEvents returns chronological created/proforma/paid audit trail with decoded detail JSON'
    );
    assertTrue($store->listEvents('ord_0000000000000000') === [] && $store->listEvents('') === [], 'UserStore::listEvents returns empty array for unknown or blank order id');

    // 3b. Central router payment flow (api.prototypowanie.pl -> pay.oqlos.com handoff, status sync & router webhook)
    $routerPayCfg = array_merge($cfg, [
        'pay_base_url' => 'https://pay.oqlos.com',
        'company_router_url' => 'https://api.prototypowanie.pl',
        'company_router_channel_id' => 'user-oqlos-com',
        'company_router_secret' => 'router-sec-abc',
        'merchant_secret' => '',
    ]);
    assertTrue(PayClient::usesCentralRouter($routerPayCfg), 'usesCentralRouter returns true when router creds configured');
    $ordRouter = $store->createOrder($actorA, $rig, [
        'buyer_name' => 'Lab Router Sp. z o.o.',
        'buyer_nip' => '5260250274',
        'buyer_country' => 'PL',
        'tenant_slug' => 'router01.oqlos.local',
    ]);
    assertTrue(
        $store->countCustomerOrders($actorA['sub']) === 2
        && $store->countCustomerOrders($actorA['sub']) === count($store->listByCustomer($actorA['sub']))
        && $store->countCustomerOrders($actorB['sub']) === 0,
        'countCustomerOrders matches listByCustomer count after second order'
    );
    $routedCreate = PayClient::createSession($routerPayCfg, [
        'external_order_id' => $ordRouter['id'],
        'plan_id' => $ordRouter['plan_id'],
        'plan_name' => $ordRouter['plan_name'],
        'currency' => $ordRouter['currency'],
        'amount_minor' => (int)$ordRouter['net_minor'],
        'vat_minor' => (int)$ordRouter['vat_minor'],
        'gross_minor' => (int)$ordRouter['gross_minor'],
        'buyer_email' => $ordRouter['customer_email'],
        'buyer_name' => $ordRouter['buyer_name'],
        'buyer_nip' => $ordRouter['buyer_nip'],
        'buyer_address' => $ordRouter['buyer_address'],
        'buyer_country' => $ordRouter['buyer_country'],
        'webhook_url' => 'https://user.oqlos.com/api.php?op=pay/webhook',
    ], function (string $url, string $method, array $headers, string $body) use ($ordRouter): array {
        $hdrStr = implode("\n", $headers);
        assertTrue($method === 'POST' && str_ends_with($url, '/api.php?op=intents/create'), 'createSession calls intents/create');
        assertTrue(str_contains($hdrStr, 'X-Channel-Id: user-oqlos-com') && str_contains($hdrStr, 'X-Router-Signature: '), 'router HMAC headers attached');
        $parsedBody = json_decode($body, true);
        assertTrue(($parsedBody['external_order_id'] ?? '') === $ordRouter['id'], 'external_order_id forwarded');
        return [
            'status' => 200,
            'body' => json_encode([
                'ok' => true,
                'intent' => [
                    'id' => 'rpay_11223344556677889900aabb',
                    'external_order_id' => $ordRouter['id'],
                    'gross_minor' => (int)$ordRouter['gross_minor'],
                    'currency' => 'PLN',
                    'status' => 'open',
                    'selected_provider' => 'przelewy24',
                    'is_live' => false,
                ],
                'route' => ['billing_entity' => ['id' => 'prototypowanie-pl'], 'selected_provider' => 'przelewy24'],
            ]),
            'error' => '',
        ];
    });
    assertTrue(($routedCreate['session']['id'] ?? '') === 'rpay_11223344556677889900aabb', 'normalized router session id returned');
    assertTrue(str_starts_with((string)$routedCreate['checkout_url'], 'https://pay.oqlos.com/?intent=rpay_11223344556677889900aabb&order='), 'checkout_url targets pay.oqlos.com with intent handoff');

    $syncedRouterSession = PayClient::fetchStatus($routerPayCfg, 'rpay_11223344556677889900aabb', function (string $url, string $method, array $headers) use ($ordRouter): array {
        assertTrue($method === 'GET' && str_contains($url, 'op=intents/status&id=rpay_11223344556677889900aabb'), 'fetchStatus queries intents/status');
        return [
            'status' => 200,
            'body' => json_encode([
                'ok' => true,
                'intent' => [
                    'id' => 'rpay_11223344556677889900aabb',
                    'external_order_id' => $ordRouter['id'],
                    'gross_minor' => (int)$ordRouter['gross_minor'],
                    'currency' => 'PLN',
                    'status' => 'active',
                    'selected_provider' => 'stripe',
                    'is_live' => true,
                    'provider_reference' => 'pi_live_9988',
                    'receipt_sha256' => hash('sha256', 'rpay-live-1'),
                    'updated_at' => '2026-12-21T08:00:00Z',
                ],
            ]),
            'error' => '',
        ];
    });
    $settledFromStatus = $store->applyPaymentSession($syncedRouterSession, 'test-entitlement-secret');
    assertTrue($settledFromStatus['status'] === 'paid' && !empty($settledFromStatus['entitlement_json']), 'active intent mapped to paid & issues entitlement');

    $routerWebhookBody = (string)json_encode([
        'event' => 'intent.settled',
        'intent' => [
            'id' => 'rpay_11223344556677889900aabb',
            'external_order_id' => $ordRouter['id'],
            'gross_minor' => (int)$ordRouter['gross_minor'],
            'currency' => 'PLN',
            'status' => 'paid',
            'selected_provider' => 'przelewy24',
            'is_live' => false,
            'provider_reference' => 'P24-777',
            'receipt_sha256' => hash('sha256', 'p24-777'),
        ],
    ]);
    $rTs = (string)time();
    $rSig = PayClient::signPayload($rTs, $routerWebhookBody, 'router-sec-abc');
    $verifiedRouterWh = PayClient::verifyWebhook([
        'HTTP_X_ROUTER_TIMESTAMP' => $rTs,
        'HTTP_X_ROUTER_SIGNATURE' => $rSig,
    ], $routerWebhookBody, '', 'router-sec-abc');
    assertTrue(($verifiedRouterWh['session']['id'] ?? '') === 'rpay_11223344556677889900aabb' && ($verifiedRouterWh['session']['status'] ?? '') === 'paid', 'router X-Router-Signature webhook verified and normalized');

    // 4. NIP lookup unit tests (checksum, MF Wykaz VAT, PL fallback to VIES, EU VIES '---' trim) + HTML renderer smoke test
    assertTrue(NipLookup::validatePlChecksum('5260250274'), 'valid PL NIP checksum accepted');
    assertTrue(!NipLookup::validatePlChecksum('1234567890'), 'invalid PL NIP checksum rejected');
    assertTrue(!NipLookup::validatePlChecksum('5250001009'), 'mod-10 invalid PL NIP rejected');

    $normPl = NipLookup::normalizeVat('PL 526-025-02-74', 'PL');
    assertTrue(
        $normPl['country'] === 'PL' && $normPl['number'] === '5260250274'
        && $normPl['vat_id'] === 'PL5260250274' && $normPl['valid'] === true,
        'normalizeVat cleans spaced/dashed PL NIP'
    );
    $normPlDots = NipLookup::normalizeVat('526.025.02.74', 'PL');
    assertTrue($normPlDots['country'] === 'PL' && $normPlDots['number'] === '5260250274' && $normPlDots['valid'] === true, 'normalizeVat strips dots on PL NIP');
    $normPlBad = NipLookup::normalizeVat('123-456-78-90', 'PL');
    assertTrue($normPlBad['valid'] === false, 'normalizeVat marks invalid PL checksum as valid=false');
    $normDe = NipLookup::normalizeVat('de 129-274-202', 'PL');
    assertTrue(
        $normDe['country'] === 'DE' && $normDe['vies_country'] === 'DE'
        && $normDe['number'] === '129274202' && $normDe['vat_id'] === 'DE129274202' && $normDe['valid'] === true,
        'normalizeVat detects DE prefix over default PL country'
    );
    $normEl = NipLookup::normalizeVat('EL 094014201', 'GR');
    assertTrue(
        $normEl['country'] === 'GR' && $normEl['vies_country'] === 'EL'
        && $normEl['vat_id'] === 'GR094014201' && $normEl['valid'] === true,
        'normalizeVat maps EL VAT prefix to GR ISO country and EL VIES code'
    );
    $normEmpty = NipLookup::normalizeVat('', 'PL');
    assertTrue($normEmpty['valid'] === false && $normEmpty['vat_id'] === '', 'normalizeVat handles empty input cleanly');

    $mfCalled = '';
    $mfCompany = NipLookup::lookup('PL 526-025-02-74', 'PL', function (string $url) use (&$mfCalled): array {
        $mfCalled = $url;
        return [
            'status' => 200,
            'body' => json_encode([
                'result' => [
                    'subject' => [
                        'name' => 'MINISTERSTWO FINANSÓW',
                        'nip' => '5260250274',
                        'statusVat' => 'Czynny',
                        'regon' => '000002217',
                        'krs' => '',
                        'residenceAddress' => 'ŚWIĘTOKRZYSKA 12, 00-916 WARSZAWA',
                    ],
                ],
            ]),
            'error' => '',
        ];
    });
    assertTrue(str_starts_with($mfCalled, 'https://wykazpodatnikowvat.mf.gov.pl/api/search/nip/5260250274?date='), 'MF lookup calls wykazpodatnikowvat.mf.gov.pl');
    assertTrue($mfCompany['source'] === 'mf-wykaz-vat' && $mfCompany['name'] === 'MINISTERSTWO FINANSÓW', 'MF company parsed');

    $fallbackUrls = [];
    $plFallback = NipLookup::lookup('5260250274', 'PL', function (string $url) use (&$fallbackUrls): array {
        $fallbackUrls[] = $url;
        if (str_contains($url, 'wykazpodatnikowvat.mf.gov.pl')) {
            return ['status' => 503, 'body' => '', 'error' => 'upstream 503'];
        }
        return [
            'status' => 200,
            'body' => json_encode(['isValid' => true, 'name' => 'MINISTERSTWO FINANSÓW', 'address' => "ŚWIĘTOKRZYSKA 12\n00-916 WARSZAWA"]),
            'error' => '',
        ];
    });
    assertTrue(count($fallbackUrls) === 2 && $plFallback['source'] === 'eu-vies', 'PL falls back to EU VIES when MF fails');

    $deCompany = NipLookup::lookup('DE129274202', 'DE', function (string $url): array {
        assertTrue(str_ends_with($url, '/ms/DE/vat/129274202'), 'DE lookup hits EU VIES');
        return [
            'status' => 200,
            'body' => json_encode(['isValid' => true, 'name' => '---', 'address' => '---']),
            'error' => '',
        ];
    });
    assertTrue($deCompany['valid'] === true && $deCompany['name'] === '' && $deCompany['address'] === '', 'VIES placeholder --- stripped');

    // 4b. Central router thin client + fallback on 502
    $rCfg = array_merge($cfg, [
        'company_router_url' => 'https://api.prototypowanie.pl',
        'company_router_channel_id' => 'user-oqlos-com',
        'company_router_secret' => 'sec_router_123',
    ]);
    $routed = NipLookup::lookupViaRouter($rCfg, '5260250274', 'PL', false, function (string $url, string $cid, string $sec, string $raw): array {
        assertTrue(str_contains($url, '/api.php?op=company/lookup') && $cid === 'user-oqlos-com' && $sec === 'sec_router_123', 'router URL & HMAC creds passed');
        return [
            'status' => 200,
            'body' => json_encode([
                'ok' => true,
                'company' => ['name' => 'MINISTERSTWO FINANSÓW', 'source' => 'mf-wykaz-vat', 'cache' => ['hit' => true, 'stale' => false]],
            ]),
            'error' => '',
        ];
    });
    assertTrue($routed['via'] === 'api.prototypowanie.pl' && $routed['cache']['hit'] === true, 'lookupViaRouter returns cached central response');

    $fallbackRouted = NipLookup::lookupViaRouter(
        $rCfg,
        '5260250274',
        'PL',
        false,
        fn (): array => ['status' => 502, 'body' => '', 'error' => 'router outage'],
        fn (): array => [
            'status' => 200,
            'body' => json_encode(['result' => ['subject' => ['name' => 'LOCAL FALLBACK CO', 'nip' => '5260250274', 'statusVat' => 'Czynny', 'residenceAddress' => 'WAW']]]),
            'error' => '',
        ]
    );
    assertTrue($fallbackRouted['via'] === 'local-fallback' && $fallbackRouted['name'] === 'LOCAL FALLBACK CO', 'lookupViaRouter falls back locally on router 502');

    $html = UserRenderer::render($cfg, $pkgs, null, 'csrf123', 'oqlos-hardware-rig');
    assertTrue(str_contains($html, 'user.oqlos.com') && str_contains($html, 'Zaloguj przez PersonAuth'), 'unauthenticated HTML renders login CTA');
    $authHtml = UserRenderer::render($cfg, $pkgs, ['sub' => 'pa_1', 'email' => 'u@example.com'], 'csrf123', 'oqlos-hardware-rig');
    assertTrue(
        str_contains($authHtml, 'id="lookupNipBtn"')
        && str_contains($authHtml, 'id="nipStatus"')
        && str_contains($authHtml, 'id="nipRefreshCheck"')
        && str_contains($authHtml, 'status warn')
        && str_contains($authHtml, 'cache: HIT')
        && str_contains($authHtml, '/api.php?op=orders/export.csv'),
        'authenticated form renders NIP lookup, cache stale UI, and CSV export'
    );

    $summary = $store->summarizeByCustomer((string)$actorA['sub']);
    $expectedGross = (int)$order['gross_minor'] + (int)$ordRouter['gross_minor'];
    assertTrue(
        ($summary['total_orders'] ?? 0) === 2
        && ($summary['by_status']['paid'] ?? 0) === 2
        && ($summary['totals']['gross_minor'] ?? 0) === $expectedGross
        && ($summary['paid_gross_minor'] ?? 0) === $expectedGross
        && ($store->summarizeByCustomer((string)$actorB['sub'])['total_orders'] ?? -1) === 0,
        'UserStore::summarizeByCustomer aggregates counts and B2B minor totals'
    );

    assertTrue(UserRenderer::escapeCsvCell('=SUM(A1)') === "'=SUM(A1)", 'CSV formula = escaped');
    assertTrue(UserRenderer::escapeCsvCell('+cmd') === "'+cmd", 'CSV formula + escaped');
    assertTrue(UserRenderer::escapeCsvCell('-1') === "'-1", 'CSV formula - escaped');
    assertTrue(UserRenderer::escapeCsvCell('@foo') === "'@foo", 'CSV formula @ escaped');
    assertTrue(UserRenderer::escapeCsvCell('Sp. z o.o., "Test"') === '"Sp. z o.o., ""Test"""', 'CSV quotes & comma RFC-4180 escaped');
    $csvText = UserRenderer::renderOrdersCsv([[
        'id' => 'ord_csv_1',
        'created_at' => '2026-12-21T12:00:00Z',
        'status' => 'awaiting_transfer',
        'plan_id' => 'oqlos-hardware-rig',
        'plan_name' => 'OqlOS Hardware Rig',
        'tenant_slug' => 'lab01.firma.pl',
        'buyer_name' => '=EVIL, Co.',
        'buyer_country' => 'PL',
        'buyer_nip' => '5260250274',
        'currency' => 'PLN',
        'net_minor' => 1290000,
        'vat_bps' => 2300,
        'vat_minor' => 296700,
        'gross_minor' => 1586700,
        'payment_reference' => 'OQL-202612-CSV1',
    ]]);
    assertTrue(
        str_starts_with($csvText, "id,created_at,status,")
        && str_contains($csvText, "\"'=EVIL, Co.\"")
        && str_ends_with($csvText, "\r\n"),
        'renderOrdersCsv emits RFC-4180 CRLF CSV with formula-injection neutralization'
    );

    // 5. HTTP smoke tests (or seccomp CLI fallback when loopback sockets are blocked)
    $pubDir = dirname(__DIR__) . '/app/public';
    $libDir = dirname(__DIR__) . '/app/lib';
    $authSid = bin2hex(random_bytes(16));
    $seedProc = proc_open(
        ['php', '-d', 'session.save_path=' . $sessDir, '-r', 'session_name("oqlos_user_sid"); session_id(getenv("SEED_SID")); session_start(); $_SESSION["user"] = ["sub" => getenv("SEED_SUB"), "email" => getenv("SEED_EMAIL"), "exp" => time() + 3600]; session_write_close();'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $seedPipes,
        $tmpDir,
        array_merge(getenv(), ['SEED_SID' => $authSid, 'SEED_SUB' => (string)$actorA['sub'], 'SEED_EMAIL' => (string)$actorA['email']])
    );
    assertTrue(is_resource($seedProc), 'seeded session subprocess started');
    fclose($seedPipes[0]);
    fclose($seedPipes[1]);
    fclose($seedPipes[2]);
    assertTrue(proc_close($seedProc) === 0, 'seeded PersonAuth session written to sessDir');

    $probeErr = 0;
    $probeErrStr = '';
    $probeSock = @stream_socket_server('tcp://127.0.0.1:0', $probeErr, $probeErrStr);
    $canBindLoopback = is_resource($probeSock);
    if ($canBindLoopback) {
        fclose($probeSock);
    }

    if ($canBindLoopback) {
        $reserveFreePort = static function (): int {
            $errNo = 0;
            $errStr = '';
            $sock = @stream_socket_server('tcp://127.0.0.1:0', $errNo, $errStr);
            assertTrue(is_resource($sock), "allocated ephemeral loopback port ({$errStr})");
            $name = @stream_socket_get_name($sock, false);
            fclose($sock);
            $colon = is_string($name) ? strrpos($name, ':') : false;
            $allocated = $colon !== false ? (int)substr($name, $colon + 1) : 0;
            assertTrue($allocated > 0, 'parsed allocated ephemeral loopback port');
            return $allocated;
        };
        $port = $reserveFreePort();
        $mockRouterPort = $reserveFreePort();
        while ($mockRouterPort === $port) {
            $mockRouterPort = $reserveFreePort();
        }
        $spawnedPids = [];
        register_shutdown_function(static function () use (&$spawnedPids): void {
            foreach ($spawnedPids as $spid) {
                if ($spid > 0) {
                    @shell_exec("kill {$spid} 2>/dev/null || true");
                }
            }
        });
        $mockRouterScript = $tmpDir . '/mock-router.php';
        $mockRouterSecret = 'loop_router_sec_991';
        file_put_contents($mockRouterScript, <<<'PHP'
<?php
declare(strict_types=1);
$secret = getenv('MOCK_ROUTER_SECRET') ?: '';
$op = (string)($_GET['op'] ?? '');
$cid = trim((string)($_SERVER['HTTP_X_CHANNEL_ID'] ?? ''));
$ts = trim((string)($_SERVER['HTTP_X_ROUTER_TIMESTAMP'] ?? ''));
$sig = strtolower(trim((string)($_SERVER['HTTP_X_ROUTER_SIGNATURE'] ?? '')));
$raw = (string)file_get_contents('php://input');
$payloadToSign = ($op === 'intents/status') ? ('GET:' . (string)($_GET['id'] ?? '')) : $raw;
$expected = hash_hmac('sha256', $ts . '.' . $payloadToSign, $secret);
header('Content-Type: application/json; charset=utf-8');
if ($cid !== 'user-oqlos-com' || $sig === '' || !hash_equals($expected, $sig)) {
    if ($op === 'healthz') {
        echo json_encode(['ok' => true, 'service' => 'mock-router']);
        exit;
    }
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'invalid hmac signature']);
    exit;
}
if ($op === 'intents/create') {
    $body = json_decode($raw, true) ?: [];
    echo json_encode([
        'ok' => true,
        'route' => ['region' => 'PL', 'selected_provider' => 'stripe'],
        'intent' => [
            'id' => 'rpay_loopback_01',
            'external_order_id' => $body['external_order_id'] ?? '',
            'gross_minor' => (int)($body['gross_minor'] ?? 0),
            'currency' => $body['currency'] ?? 'PLN',
            'status' => 'created',
            'selected_provider' => 'stripe',
            'is_live' => false,
        ],
    ]);
    exit;
}
if ($op === 'intents/status') {
    echo json_encode([
        'ok' => true,
        'intent' => [
            'id' => (string)($_GET['id'] ?? ''),
            'external_order_id' => 'ord_loopback_1',
            'gross_minor' => 1586700,
            'currency' => 'PLN',
            'status' => 'active',
            'selected_provider' => 'stripe',
            'provider_reference' => 'ch_loop_123',
            'receipt_sha256' => hash('sha256', 'loop-receipt'),
        ],
    ]);
    exit;
}
http_response_code(404);
echo json_encode(['ok' => false, 'error' => 'unknown op']);
PHP
        );
        $cmd = sprintf(
            'OQLOS_USER_CONFIG=%s OQLOS_USER_LIB_DIR=%s php -d session.save_path=%s -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!',
            escapeshellarg($cfgFile),
            escapeshellarg($libDir),
            escapeshellarg($sessDir),
            $port,
            escapeshellarg($pubDir)
        );
        $routerCmd = sprintf(
            'MOCK_ROUTER_SECRET=%s php -S 127.0.0.1:%d %s >/dev/null 2>&1 & echo $!',
            escapeshellarg($mockRouterSecret),
            $mockRouterPort,
            escapeshellarg($mockRouterScript)
        );
        $pid = (int)trim((string)shell_exec($cmd));
        if ($pid > 0) {
            $spawnedPids[] = $pid;
        }
        $routerPid = (int)trim((string)shell_exec($routerCmd));
        if ($routerPid > 0) {
            $spawnedPids[] = $routerPid;
        }
        assertTrue($pid > 0 && $routerPid > 0, 'built-in PHP and mock router servers started');
        try {
            $ready = false;
            for ($i = 0; $i < 30; $i++) {
                usleep(100000);
                $h = @file_get_contents("http://127.0.0.1:{$port}/api.php?op=healthz");
                $rh = @file_get_contents("http://127.0.0.1:{$mockRouterPort}/api.php?op=healthz");
                if (is_string($h) && str_contains($h, '"oqlos-user"') && is_string($rh) && str_contains($rh, '"mock-router"')) {
                    $ready = true;
                    break;
                }
            }
            assertTrue($ready, 'healthz and mock router responded ok:true');

            $loopCfg = array_merge($cfg, [
                'company_router_url' => "http://127.0.0.1:{$mockRouterPort}",
                'company_router_channel_id' => 'user-oqlos-com',
                'company_router_secret' => $mockRouterSecret,
                'pay_base_url' => 'https://pay.oqlos.com',
            ]);
            $loopCreated = PayClient::createSession($loopCfg, [
                'external_order_id' => 'ord_loopback_1',
                'plan_id' => 'oqlos-hardware-rig',
                'plan_name' => 'OqlOS Hardware Rig',
                'currency' => 'PLN',
                'amount_minor' => 1290000,
                'vat_minor' => 296700,
                'gross_minor' => 1586700,
                'buyer_email' => 'u@example.com',
                'buyer_country' => 'PL',
                'webhook_url' => 'https://user.oqlos.com/api.php?op=pay/webhook',
            ]);
            assertTrue(
                ($loopCreated['via'] ?? '') === 'api.prototypowanie.pl'
                && ($loopCreated['session']['id'] ?? '') === 'rpay_loopback_01'
                && str_contains((string)($loopCreated['checkout_url'] ?? ''), 'intent=rpay_loopback_01'),
                'PayClient::createSession verified end-to-end against loopback HMAC mock router'
            );
            $loopFetched = PayClient::fetchStatus($loopCfg, 'rpay_loopback_01');
            assertTrue(
                ($loopFetched['status'] ?? '') === 'paid' && ($loopFetched['payment_reference'] ?? '') === 'ch_loop_123',
                'PayClient::fetchStatus verified end-to-end against loopback HMAC mock router'
            );

            $ctx = stream_context_create(['http' => ['ignore_errors' => true]]);
            $oaLoopRaw = (string)@file_get_contents("http://127.0.0.1:{$port}/api.php?op=openapi", false, $ctx);
            $oaLoop = json_decode($oaLoopRaw, true);
            $oaLoopEtag = '';
            $oaLoopCc = '';
            foreach ($http_response_header ?? [] as $hdr) {
                if (stripos($hdr, 'ETag:') === 0) {
                    $oaLoopEtag = trim(substr($hdr, 5));
                } elseif (stripos($hdr, 'Cache-Control:') === 0) {
                    $oaLoopCc = strtolower($hdr);
                }
            }
            assertTrue(
                is_array($oaLoop)
                && ($oaLoop['openapi'] ?? '') === '3.1.0'
                && ($oaLoop['components']['securitySchemes']['personauth_session']['name'] ?? '') === 'oqlos_user_sid'
                && $oaLoopEtag === '"' . hash('sha256', $oaLoopRaw) . '"'
                && str_contains($oaLoopCc, 'public') && str_contains($oaLoopCc, 'max-age=60'),
                'openapi endpoint returns OpenAPI 3.1.0 with oqlos_user_sid scheme and deterministic SHA-256 ETag'
            );
            $ctxOa304 = stream_context_create(['http' => ['ignore_errors' => true, 'header' => "If-None-Match: {$oaLoopEtag}\r\n"]]);
            $oaLoop304Body = (string)@file_get_contents("http://127.0.0.1:{$port}/api.php?op=openapi", false, $ctxOa304);
            assertTrue(str_contains($http_response_header[0] ?? '', '304') && $oaLoop304Body === '', 'openapi returns 304 Not Modified on matching If-None-Match');

            $catRaw = (string)@file_get_contents("http://127.0.0.1:{$port}/api.php?op=catalog", false, $ctx);
            $cat = json_decode($catRaw, true);
            $catEtag = '';
            $catCc = '';
            foreach ($http_response_header ?? [] as $hdr) {
                if (stripos($hdr, 'ETag:') === 0) {
                    $catEtag = trim(substr($hdr, 5));
                } elseif (stripos($hdr, 'Cache-Control:') === 0) {
                    $catCc = strtolower($hdr);
                }
            }
            assertTrue(
                is_array($cat)
                && count($cat['packages'] ?? []) === 4
                && $catEtag === '"' . hash('sha256', $catRaw) . '"'
                && str_contains($catCc, 'public') && str_contains($catCc, 'max-age=60'),
                'catalog endpoint returns 4 packages with deterministic SHA-256 ETag and public Cache-Control'
            );
            $ctxCat304 = stream_context_create(['http' => ['ignore_errors' => true, 'header' => "If-None-Match: {$catEtag}\r\n"]]);
            $cat304Body = (string)@file_get_contents("http://127.0.0.1:{$port}/api.php?op=catalog", false, $ctxCat304);
            assertTrue(str_contains($http_response_header[0] ?? '', '304') && $cat304Body === '', 'catalog returns 304 Not Modified on matching If-None-Match');

            $sess = json_decode((string)@file_get_contents("http://127.0.0.1:{$port}/api.php?op=session"), true);
            assertTrue(is_array($sess) && $sess['authenticated'] === false && !empty($sess['csrf']), 'session reports unauthenticated + csrf');

            @file_get_contents("http://127.0.0.1:{$port}/api.php?op=orders", false, $ctx);
            assertTrue(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated orders returns 401');

            @file_get_contents("http://127.0.0.1:{$port}/api.php?op=nip/lookup&nip=5260250274", false, $ctx);
            assertTrue(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated nip/lookup returns 401');

            @file_get_contents("http://127.0.0.1:{$port}/api.php?op=orders/proforma/view&id=ord_123", false, $ctx);
            assertTrue(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated orders/proforma/view returns 401');

            $ctxAuth = stream_context_create(['http' => ['ignore_errors' => true, 'header' => "Cookie: oqlos_user_sid={$authSid}\r\n"]]);
            $badNipRaw = (string)@file_get_contents("http://127.0.0.1:{$port}/api.php?op=nip/lookup&nip=1234567890&country=PL", false, $ctxAuth);
            $badNipJson = json_decode($badNipRaw, true);
            assertTrue(
                str_contains($http_response_header[0] ?? '', '422')
                && is_array($badNipJson) && ($badNipJson['ok'] ?? true) === false,
                'authenticated nip/lookup fast-fails invalid PL NIP with HTTP 422 before router call'
            );
            $ctxBadCsrf = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'ignore_errors' => true,
                    'header' => "Cookie: oqlos_user_sid={$authSid}\r\nX-Oqlos-User: 1\r\nX-CSRF: bad-csrf\r\nContent-Type: application/json\r\n",
                    'content' => '{}',
                ],
            ]);
            $badCsrfBody = (string)@file_get_contents("http://127.0.0.1:{$port}/api.php?op=orders/create", false, $ctxBadCsrf);
            assertTrue(
                str_contains($http_response_header[0] ?? '', '403')
                && str_contains($badCsrfBody, 'Nieprawidłowy token CSRF.'),
                'authenticated POST /api.php?op=orders/create rejects malformed CSRF with 403'
            );
            $profViewBody = (string)@file_get_contents("http://127.0.0.1:{$port}/api.php?op=orders/proforma/view&id=" . rawurlencode((string)$order['id']), false, $ctxAuth);
            $profHdrs = strtolower(implode("\n", $http_response_header ?? []));
            assertTrue(
                str_contains($http_response_header[0] ?? '', '200')
                && str_contains($profHdrs, 'x-robots-tag: noindex, nofollow')
                && str_contains($profHdrs, 'cache-control: no-store')
                && str_contains($profHdrs, 'x-frame-options: deny')
                && str_contains($profHdrs, 'x-content-type-options: nosniff')
                && str_contains($profHdrs, 'referrer-policy: no-referrer')
                && str_contains($profHdrs, 'content-security-policy:')
                && str_contains($profViewBody, '<meta name="robots" content="noindex, nofollow">'),
                'authenticated orders/proforma/view emits X-Robots-Tag, Cache-Control: no-store, CSP, and noindex HTML'
            );

            @file_get_contents("http://127.0.0.1:{$port}/api.php?op=orders/export.csv", false, $ctx);
            assertTrue(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated orders/export.csv returns 401');

            @file_get_contents("http://127.0.0.1:{$port}/api.php?op=orders/summary", false, $ctx);
            assertTrue(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated orders/summary returns 401');

            @file_get_contents("http://127.0.0.1:{$port}/api.php?op=orders/events&id=ord_123", false, $ctx);
            assertTrue(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated orders/events returns 401');

            $evRaw = (string)@file_get_contents("http://127.0.0.1:{$port}/api.php?op=orders/events&id=" . rawurlencode((string)$order['id']), false, $ctxAuth);
            $evHdrs = strtolower(implode("\n", $http_response_header ?? []));
            $evJson = json_decode($evRaw, true);
            assertTrue(
                str_contains($http_response_header[0] ?? '', '200')
                && str_contains($evHdrs, 'cache-control: no-store')
                && ($evJson['ok'] ?? false) === true
                && array_column($evJson['events'] ?? [], 'event_type') === ['order.created', 'payment.awaiting_transfer', 'payment.paid'],
                'authenticated orders/events returns chronological order events with Cache-Control: no-store'
            );

            @file_get_contents("http://127.0.0.1:{$port}/api.php?op=orders/events&id=ord_0000000000000000", false, $ctxAuth);
            assertTrue(str_contains($http_response_header[0] ?? '', '404'), 'unknown order id on orders/events returns 404');

            $entBody = (string)@file_get_contents("http://127.0.0.1:{$port}/api.php?op=orders/entitlement&id=" . rawurlencode((string)$order['id']), false, $ctxAuth);
            $entHdrs = strtolower(implode("\n", $http_response_header ?? []));
            assertTrue(
                str_contains($http_response_header[0] ?? '', '200')
                && str_contains($entHdrs, 'x-robots-tag: noindex, nofollow')
                && str_contains($entHdrs, 'cache-control: no-store')
                && str_contains($entBody, 'oqlos.entitlement/v1'),
                'authenticated orders/entitlement sets X-Robots-Tag noindex and Cache-Control: no-store'
            );

            @file_get_contents("http://127.0.0.1:{$port}/", false, $ctx);
            $userHdrs = strtolower(implode("\n", $http_response_header ?? []));
            assertTrue(str_contains($userHdrs, 'content-security-policy:'), 'user index emits CSP header');
            assertTrue(str_contains($userHdrs, 'x-frame-options: deny'), 'user index emits X-Frame-Options: DENY');
        } finally {
            if ($pid > 0) {
                shell_exec("kill {$pid} 2>/dev/null || true");
            }
            if ($routerPid > 0) {
                shell_exec("kill {$routerPid} 2>/dev/null || true");
            }
        }
    } else {
        $uEnv = [
            'OQLOS_USER_CONFIG' => $cfgFile,
            'OQLOS_USER_LIB_DIR' => $libDir,
        ];
        $hzRes = $invokeLocalPhp($pubDir . '/api.php', ['op' => 'healthz'], $uEnv, $sessDir);
        assertTrue($hzRes['status'] === 200 && str_contains($hzRes['body'], '"oqlos-user"'), 'healthz responded ok:true without loopback');

        $catRes = $invokeLocalPhp($pubDir . '/api.php', ['op' => 'catalog'], $uEnv, $sessDir);
        $cat = json_decode($catRes['body'], true);
        assertTrue($catRes['status'] === 200 && is_array($cat) && count($cat['packages'] ?? []) === 4, 'catalog endpoint returns 4 packages without loopback');
        $catEtag = '"' . hash('sha256', $catRes['body']) . '"';
        $cat304 = $invokeLocalPhp($pubDir . '/api.php', ['op' => 'catalog'], $uEnv, $sessDir, ['HTTP_IF_NONE_MATCH' => $catEtag]);
        assertTrue($cat304['status'] === 304 && $cat304['body'] === '', 'catalog honors HTTP_IF_NONE_MATCH 304 without loopback');
        $catMismatch = $invokeLocalPhp($pubDir . '/api.php', ['op' => 'catalog'], $uEnv, $sessDir, ['HTTP_IF_NONE_MATCH' => '"mismatch"']);
        assertTrue($catMismatch['status'] === 200, 'catalog returns 200 on mismatched If-None-Match without loopback');

        $sess = json_decode($invokeLocalPhp($pubDir . '/api.php', ['op' => 'session'], $uEnv, $sessDir)['body'], true);
        assertTrue(is_array($sess) && $sess['authenticated'] === false && !empty($sess['csrf']), 'session reports unauthenticated + csrf without loopback');

        assertTrue($invokeLocalPhp($pubDir . '/api.php', ['op' => 'orders'], $uEnv, $sessDir)['status'] === 401, 'unauthenticated orders returns 401 without loopback');
        assertTrue($invokeLocalPhp($pubDir . '/api.php', ['op' => 'nip/lookup', 'nip' => '5260250274'], $uEnv, $sessDir)['status'] === 401, 'unauthenticated nip/lookup returns 401 without loopback');
        $badNipCli = $invokeLocalPhp(
            $pubDir . '/api.php',
            ['op' => 'nip/lookup', 'nip' => '1234567890', 'country' => 'PL'],
            $uEnv,
            $sessDir,
            ['HTTP_COOKIE' => 'oqlos_user_sid=' . $authSid]
        );
        $badNipCliJson = json_decode($badNipCli['body'], true);
        assertTrue(
            $badNipCli['status'] === 422 && is_array($badNipCliJson) && ($badNipCliJson['ok'] ?? true) === false,
            'authenticated nip/lookup fast-fails invalid PL NIP with HTTP 422 without loopback'
        );
        $badCsrfCli = $invokeLocalPhp(
            $pubDir . '/api.php',
            ['op' => 'orders/create'],
            $uEnv,
            $sessDir,
            [
                'REQUEST_METHOD' => 'POST',
                'HTTP_COOKIE' => 'oqlos_user_sid=' . $authSid,
                'HTTP_X_OQLOS_USER' => '1',
                'HTTP_X_CSRF' => 'bad-csrf',
            ]
        );
        assertTrue(
            $badCsrfCli['status'] === 403 && str_contains($badCsrfCli['body'], 'Nieprawidłowy token CSRF.'),
            'authenticated CLI POST /api.php?op=orders/create rejects malformed CSRF with 403'
        );
        assertTrue($invokeLocalPhp($pubDir . '/api.php', ['op' => 'orders/proforma/view', 'id' => 'ord_123'], $uEnv, $sessDir)['status'] === 401, 'unauthenticated orders/proforma/view returns 401 without loopback');

        $authProfRes = $invokeLocalPhp(
            $pubDir . '/api.php',
            ['op' => 'orders/proforma/view', 'id' => (string)$order['id']],
            $uEnv,
            $sessDir,
            ['HTTP_COOKIE' => 'oqlos_user_sid=' . $authSid]
        );
        assertTrue(
            $authProfRes['status'] === 200
            && str_contains($authProfRes['body'], '<meta name="robots" content="noindex, nofollow">'),
            'authenticated orders/proforma/view renders noindex HTML without loopback'
        );

        assertTrue($invokeLocalPhp($pubDir . '/api.php', ['op' => 'orders/export.csv'], $uEnv, $sessDir)['status'] === 401, 'unauthenticated orders/export.csv returns 401 without loopback');
        assertTrue($invokeLocalPhp($pubDir . '/api.php', ['op' => 'orders/summary'], $uEnv, $sessDir)['status'] === 401, 'unauthenticated orders/summary returns 401 without loopback');
        assertTrue($invokeLocalPhp($pubDir . '/api.php', ['op' => 'orders/events', 'id' => 'ord_123'], $uEnv, $sessDir)['status'] === 401, 'unauthenticated orders/events returns 401 without loopback');

        $evCliRes = $invokeLocalPhp(
            $pubDir . '/api.php',
            ['op' => 'orders/events', 'id' => (string)$order['id']],
            $uEnv,
            $sessDir,
            ['HTTP_COOKIE' => 'oqlos_user_sid=' . $authSid]
        );
        $evCliJson = json_decode($evCliRes['body'], true);
        assertTrue(
            $evCliRes['status'] === 200
            && ($evCliJson['ok'] ?? false) === true
            && array_column($evCliJson['events'] ?? [], 'event_type') === ['order.created', 'payment.awaiting_transfer', 'payment.paid'],
            'authenticated orders/events returns chronological order events without loopback'
        );
        assertTrue(
            $invokeLocalPhp(
                $pubDir . '/api.php',
                ['op' => 'orders/events', 'id' => 'ord_0000000000000000'],
                $uEnv,
                $sessDir,
                ['HTTP_COOKIE' => 'oqlos_user_sid=' . $authSid]
            )['status'] === 404,
            'unknown order id on orders/events returns 404 without loopback'
        );
        $entCliRes = $invokeLocalPhp(
            $pubDir . '/api.php',
            ['op' => 'orders/entitlement', 'id' => (string)$order['id']],
            $uEnv,
            $sessDir,
            ['HTTP_COOKIE' => 'oqlos_user_sid=' . $authSid]
        );
        assertTrue(
            $entCliRes['status'] === 200 && str_contains($entCliRes['body'], 'oqlos.entitlement/v1'),
            'authenticated orders/entitlement returns entitlement JSON without loopback'
        );

        $idxRes = $invokeLocalPhp($pubDir . '/index.php', [], $uEnv, $sessDir);
        assertTrue($idxRes['status'] === 200 && str_contains($idxRes['body'], 'user.oqlos.com'), 'user index renders portal without loopback');
    }

    echo "PASS oqlos-user catalog sync, B2B VAT, proforma, HMAC webhook, entitlement, and HTTP API\n";
} finally {
    foreach (glob($sessDir . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($sessDir);
    foreach (glob($tmpDir . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmpDir);
}
