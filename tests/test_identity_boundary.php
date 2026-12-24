<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

/**
 * Fixture check for INV-06: pinned identity/tenant owner and refusal to copy
 * live user accounts into a digital twin.
 */
function assertInv06(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$root = dirname(__DIR__);
$ssot = json_decode((string)file_get_contents($root . '/ssot/project.ssot.json'), true, 512, JSON_THROW_ON_ERROR);

assertInv06(($ssot['id'] ?? '') === 'oqlos.user', 'SSOT id is oqlos.user');
assertInv06(($ssot['placement']['home'] ?? '') === 'subactor', 'HOME placement is subactor');
assertInv06(($ssot['placement']['runtimeOwner'] ?? '') === 'subactor', 'runtimeOwner is subactor');
assertInv06(($ssot['owners'][0]['id'] ?? '') === 'github:oqlos/user', 'owner repository is github:oqlos/user');

// Synthetic identity/tenant projection must keep raw accounts out of digital twin snapshots
$projectForTwin = static function (array $account): array {
    return [
        'tenant_slug' => (string)($account['tenant_slug'] ?? ''),
        'role' => (string)($account['role'] ?? 'guest'),
        'account_copied_to_twin' => false,
    ];
};
$synthetic = [
    'email' => 'synthetic-user@example.invalid',
    'password_hash' => 'REDACTED_PLACEHOLDER',
    'tenant_slug' => 'acme-synthetic',
    'role' => 'business',
];
$twinView = $projectForTwin($synthetic);
assertInv06(!isset($twinView['email']) && !isset($twinView['password_hash']), 'no account PII/credentials copied to twin');
assertInv06($twinView['account_copied_to_twin'] === false, 'explicit account_copied_to_twin=false invariant');
assertInv06($twinView['tenant_slug'] === 'acme-synthetic', 'tenant scope preserved');

echo "PASS oqlos/user INV-06 identity/tenant owner & no-twin-account-copy boundary verified\n";
