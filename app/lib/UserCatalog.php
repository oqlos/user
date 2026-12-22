<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\User;

/**
 * Live DSLLM product catalog sync (from oqlos.com versions.json / ?op=config) and integer minor-unit VAT calculator.
 */
final class UserCatalog
{
    private const EU_COUNTRIES = [
        'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR',
        'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL',
        'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE',
    ];

    public const SUPPORT_ADDON_MINOR = 180000; // 1 800 PLN netto

    public static function defaultPackages(): array
    {
        return [
            [
                'id' => 'oqlos-lab-start',
                'name' => 'OqlOS Lab Start',
                'summary' => 'Środowisko uruchomieniowe OqlOS, scenariusze OQL oraz API dla pojedynczego stanowiska.',
                'price' => '3 900 PLN',
                'unit' => '/ wdrożenie netto',
                'featured' => false,
                'enabled' => true,
                'features' => [
                    'Runtime Python + FastAPI (oqlos-server, oqlctl)',
                    'Kanoniczny magazyn scenariuszy oql-scenario',
                    '12 mies. aktualizacji i wsparcia e-mail',
                ],
            ],
            [
                'id' => 'oqlos-hardware-rig',
                'name' => 'OqlOS Hardware Rig',
                'summary' => 'Skonfigurowane stanowisko testowe Raspberry Pi + sterowniki HAL (Modbus, ADC, napędy).',
                'price' => '7 900 PLN',
                'unit' => '/ komplet netto',
                'featured' => true,
                'enabled' => true,
                'features' => [
                    'Zestaw Raspberry Pi + adaptery ADC/Modbus/RTC',
                    'Gotowe sterowniki (DFR1184, MCP2221, Tic T249, DRI0050)',
                    '2 h zdalnego uruchomienia i testów odbiorczych',
                ],
            ],
            [
                'id' => 'oqlos-dsllm-studio',
                'name' => 'DSLLM Studio & Plesk',
                'summary' => 'Kompletny silnik NL → DSL, SVGDoc Studio i bezpieczny serwer PHP/Sorust na Plesk.',
                'price' => '12 900 PLN',
                'unit' => '/ licencja netto',
                'featured' => false,
                'enabled' => true,
                'features' => [
                    'Walidowany generator NL → DSL + wersjonowanie SHA-256',
                    'Podpisywane pakiety SVGDoc + instalator plesk-installer',
                    'Integracja z PersonAuth OIDC i routerem OQLLM',
                ],
            ],
            [
                'id' => 'oqlos-enterprise-gxp',
                'name' => 'Enterprise / ISO 17025 & GxP',
                'summary' => 'Wielostanowiskowe laboratoria, pluginy doql (GxP, ISO 17025, Fleet) i indywidualne SLA.',
                'price' => 'Indywidualnie',
                'unit' => '/ per laboratorium',
                'featured' => false,
                'enabled' => true,
                'features' => [
                    'Audytowalne ślady WORM i weryfikacja 4-eyes',
                    'Dedykowane integracje sprzętu i scenariusze testql',
                    'Umowa B2B, DPA oraz indywidualne SLA',
                ],
            ],
        ];
    }

    public static function parsePlnMinor(string $priceLabel): ?int
    {
        $clean = preg_replace('/[^\d]/', '', $priceLabel);
        if (!is_string($clean) || $clean === '') {
            return null;
        }
        $pln = (int)$clean;
        return $pln > 0 ? $pln * 100 : null;
    }

    /**
     * Pure formatter: renders a minor-unit (grosz) amount as a space-grouped PLN
     * label, e.g. 1586700 -> "15 867,00 PLN". Negative amounts keep a leading
     * minus sign, zero renders as "0,00 PLN"; integer math only (no float rounding).
     */
    public static function formatPlnMinor(int $minor): string
    {
        $zloty = abs(intdiv($minor, 100));
        $grosz = abs($minor % 100);
        $grouped = preg_replace('/(?<=\d)(?=(?:\d{3})+$)/', ' ', (string)$zloty) ?? (string)$zloty;
        return ($minor < 0 ? '-' : '') . $grouped . ',' . sprintf('%02d', $grosz) . ' PLN';
    }

    /**
     * Pure list of canonical uppercase currency codes accepted by isValidCurrency();
     * a fresh array is returned on every call so callers cannot mutate shared state.
     *
     * @return array<int, string>
     */
    public static function supportedCurrencies(): array
    {
        return ['PLN', 'EUR', 'USD'];
    }

    /**
     * Pure supported currency predicate: accepts PLN, EUR, USD case-insensitively after trim.
     */
    public static function isValidCurrency(string $currency): bool
    {
        return in_array(strtoupper(trim($currency)), self::supportedCurrencies(), true);
    }

    public static function packages(array $cfg): array
    {
        $rawPackages = null;
        $versionsFile = (string)($cfg['dsl_versions_file'] ?? '');
        if ($versionsFile !== '' && is_file($versionsFile)) {
            $data = json_decode((string)@file_get_contents($versionsFile), true);
            $versions = $data['versions'] ?? null;
            if (is_array($versions) && $versions !== []) {
                $last = $versions[count($versions) - 1];
                if (is_array($last['profile']['packages'] ?? null)) {
                    $rawPackages = $last['profile']['packages'];
                }
            }
        }
        if ($rawPackages === null && !empty($cfg['oqlos_config_url']) && extension_loaded('curl')) {
            $url = (string)$cfg['oqlos_config_url'];
            $parts = parse_url($url);
            $host = strtolower((string)($parts['host'] ?? ''));
            $isLoop = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
            if ($isLoop || ($parts['scheme'] ?? '') === 'https') {
                $ch = curl_init($url);
                if ($ch !== false) {
                    curl_setopt_array($ch, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_CONNECTTIMEOUT => 2,
                        CURLOPT_TIMEOUT => 4,
                        CURLOPT_PROTOCOLS => $isLoop ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
                        CURLOPT_SSL_VERIFYHOST => $isLoop ? 0 : 2,
                        CURLOPT_SSL_VERIFYPEER => !$isLoop,
                    ]);
                    $body = curl_exec($ch);
                    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    curl_close($ch);
                    $decoded = (is_string($body) && $code === 200) ? json_decode($body, true) : null;
                    if (is_array($decoded['packages'] ?? null)) {
                        $rawPackages = $decoded['packages'];
                    }
                }
            }
        }
        if (!is_array($rawPackages) || $rawPackages === []) {
            $rawPackages = self::defaultPackages();
        }

        $out = [];
        foreach ($rawPackages as $pkg) {
            if (empty($pkg['enabled'])) {
                continue;
            }
            $id = (string)($pkg['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $priceStr = (string)($pkg['price'] ?? '');
            $netMinor = self::parsePlnMinor($priceStr);
            $out[] = [
                'id' => $id,
                'name' => (string)($pkg['name'] ?? $id),
                'summary' => (string)($pkg['summary'] ?? ''),
                'price_label' => $priceStr,
                'unit' => (string)($pkg['unit'] ?? ''),
                'featured' => !empty($pkg['featured']),
                'net_minor' => $netMinor ?? 0,
                'quote_only' => $netMinor === null,
                'currency' => 'PLN',
                'supports_addon_support' => in_array($id, ['oqlos-lab-start', 'oqlos-hardware-rig'], true),
                'support_addon_minor' => in_array($id, ['oqlos-lab-start', 'oqlos-hardware-rig'], true) ? self::SUPPORT_ADDON_MINOR : 0,
                'features' => is_array($pkg['features'] ?? null) ? array_values($pkg['features']) : [],
            ];
        }
        return $out;
    }

    public static function findPackage(array $cfg, string $planId): ?array
    {
        foreach (self::packages($cfg) as $pkg) {
            if ($pkg['id'] === $planId) {
                return $pkg;
            }
        }
        return null;
    }

    /**
     * Pure existence check: true when the given id matches a package in the
     * resolved catalog. Delegates to findPackage(); never mutates $cfg.
     */
    public static function isKnownPackage(array $cfg, string $id): bool
    {
        return self::findPackage($cfg, $id) !== null;
    }

    /**
     * Pure catalog view: returns only packages whose enabled flag is not explicitly false.
     *
     * @param array<string, mixed> $cfg
     * @return array<int, array<string, mixed>>
     */
    public static function findEnabledPackages(array $cfg): array
    {
        $enabled = [];
        foreach (self::packages($cfg) as $pkg) {
            if (is_array($pkg) && ($pkg['enabled'] ?? true) !== false) {
                $enabled[] = $pkg;
            }
        }
        return $enabled;
    }

    /**
     * Pure count of enabled packages delegating to count(self::findEnabledPackages($cfg)).
     *
     * @param array<string, mixed> $cfg
     */
    public static function countEnabledPackages(array $cfg): int
    {
        return count(self::findEnabledPackages($cfg));
    }

    /**
     * Pure count of every resolved catalog package delegating to count(self::packages($cfg));
     * never mutates $cfg.
     *
     * @param array<string, mixed> $cfg
     */
    public static function countAllPackages(array $cfg): int
    {
        return count(self::packages($cfg));
    }

    /**
     * Pure boolean predicate: true when the catalog exposes at least one enabled
     * package. Delegates to self::countEnabledPackages($cfg) > 0; never mutates $cfg.
     *
     * @param array<string, mixed> $cfg
     */
    public static function hasEnabledPackages(array $cfg): bool
    {
        return self::countEnabledPackages($cfg) > 0;
    }

    /**
     * Pure ordered list of enabled package identifiers matching findEnabledPackages().
     *
     * @param array<string, mixed> $cfg
     * @return array<int, string>
     */
    public static function enabledPackageIds(array $cfg): array
    {
        $ids = [];
        foreach (self::findEnabledPackages($cfg) as $pkg) {
            if (is_array($pkg) && isset($pkg['id']) && is_string($pkg['id']) && $pkg['id'] !== '') {
                $ids[] = $pkg['id'];
            }
        }
        return $ids;
    }

    /**
     * B2B catalog validation summary: total/priced/quote-only package counts
     * plus min/max net prices in minor units (null when nothing is priced).
     *
     * @param array<int, array<string, mixed>> $packages Normalized output of packages()
     * @return array{total: int, priced: int, quote_only: int, min_net_minor: int|null, max_net_minor: int|null}
     */
    public static function summarizePackages(array $packages): array
    {
        $priced = 0;
        $quoteOnly = 0;
        $minMinor = null;
        $maxMinor = null;
        foreach ($packages as $pkg) {
            if (!is_array($pkg)) {
                $quoteOnly++;
                continue;
            }
            $netMinor = (int)($pkg['net_minor'] ?? 0);
            if (!empty($pkg['quote_only']) || $netMinor <= 0) {
                $quoteOnly++;
                continue;
            }
            $priced++;
            $minMinor = $minMinor === null ? $netMinor : min($minMinor, $netMinor);
            $maxMinor = $maxMinor === null ? $netMinor : max($maxMinor, $netMinor);
        }
        return [
            'total' => count($packages),
            'priced' => $priced,
            'quote_only' => $quoteOnly,
            'min_net_minor' => $minMinor,
            'max_net_minor' => $maxMinor,
        ];
    }

    public static function computeVat(int $netMinor, string $country, string $nipOrVat): array
    {
        $cc = strtoupper(trim($country));
        $cleanVat = strtoupper((string)preg_replace('/[\s-]+/', '', trim($nipOrVat)));
        if ($cc === 'PL' || $cc === '') {
            $vatBps = 2300;
            $rule = 'PL VAT 23%';
        } elseif (in_array($cc, self::EU_COUNTRIES, true) && preg_match('/^[A-Z]{2}[A-Z0-9]{6,14}$/', $cleanVat) === 1) {
            $vatBps = 0;
            $rule = 'EU Reverse Charge 0% (VAT-UE)';
        } elseif (in_array($cc, self::EU_COUNTRIES, true)) {
            $vatBps = 2300;
            $rule = 'EU bez aktywnego VAT-UE (23%)';
        } else {
            $vatBps = 0;
            $rule = 'Eksport usług poza UE (0%)';
        }
        $vatMinor = (int)round($netMinor * ($vatBps / 10000));
        return [
            'vat_bps' => $vatBps,
            'vat_minor' => $vatMinor,
            'gross_minor' => $netMinor + $vatMinor,
            'vat_rule' => $rule,
        ];
    }
}
