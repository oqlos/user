<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\User;

/**
 * Runtime configuration loader for the OqlOS Customer Portal (user.oqlos.com).
 */
final class UserConfig
{
    public const DEFAULT_CONFIG_FILE = '/var/www/vhosts/oqlos.com/oqlos-user-private/user.config.php';
    public const DEFAULT_DB_FILE = '/var/www/vhosts/oqlos.com/oqlos-user-private/orders.sqlite';

    /**
     * Pure check that the required brand, domain, and issuer keys exist in
     * $cfg as non-empty trimmed strings. No I/O, no mutation, no side effects.
     */
    public static function hasRequiredKeys(array $cfg): bool
    {
        foreach (['brand', 'domain', 'issuer'] as $key) {
            if (!array_key_exists($key, $cfg)) {
                return false;
            }
            $value = $cfg[$key];
            if (!is_string($value) || trim($value) === '') {
                return false;
            }
        }

        return true;
    }

    public static function load(): array
    {
        $envCfg = getenv('OQLOS_USER_CONFIG');
        $file = (is_string($envCfg) && $envCfg !== '') ? $envCfg : self::DEFAULT_CONFIG_FILE;
        $loaded = is_file($file) ? (require $file) : [];
        if (!is_array($loaded)) {
            $loaded = [];
        }
        $envDb = getenv('OQLOS_USER_DB');
        $dbPath = (is_string($envDb) && $envDb !== '')
            ? $envDb
            : (string)($loaded['db_path'] ?? self::DEFAULT_DB_FILE);

        $envPay = getenv('OQLOS_PAY_URL');
        $payBaseUrl = (is_string($envPay) && $envPay !== '')
            ? $envPay
            : (string)($loaded['pay_base_url'] ?? 'https://pay.oqlos.com');

        return [
            'base_url' => rtrim((string)($loaded['base_url'] ?? 'https://user.oqlos.com'), '/'),
            'personauth_issuer' => rtrim((string)($loaded['personauth_issuer'] ?? 'https://personauth.com'), '/'),
            'personauth_client_id' => (string)($loaded['personauth_client_id'] ?? 'user-oqlos-com'),
            'personauth_redirect_uri' => (string)($loaded['personauth_redirect_uri'] ?? 'https://user.oqlos.com/auth-callback.php'),
            'pay_base_url' => rtrim($payBaseUrl, '/'),
            'merchant_id' => (string)($loaded['merchant_id'] ?? 'user-oqlos-com'),
            'merchant_secret' => (string)($loaded['merchant_secret'] ?? ''),
            'entitlement_secret' => (string)($loaded['entitlement_secret'] ?? ''),
            'company_router_url' => rtrim((string)(getenv('OQLOS_COMPANY_ROUTER_URL') ?: ($loaded['company_router_url'] ?? 'https://api.prototypowanie.pl')), '/'),
            'company_router_channel_id' => (string)($loaded['company_router_channel_id'] ?? 'user-oqlos-com'),
            'company_router_secret' => (string)($loaded['company_router_secret'] ?? ''),
            'db_path' => $dbPath,
            'dsl_versions_file' => (string)($loaded['dsl_versions_file'] ?? '/var/www/vhosts/oqlos.com/oqlos-dsl-private/versions.json'),
            'oqlos_config_url' => (string)($loaded['oqlos_config_url'] ?? 'https://oqlos.com/?op=config'),
            'allow_loopback' => (bool)($loaded['allow_loopback'] ?? (getenv('OQLOS_USER_ALLOW_LOOPBACK') === '1')),
        ];
    }
}
