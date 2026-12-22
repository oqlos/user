<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\User;

use RuntimeException;

/**
 * NIP / VAT-UE company lookup using Polish MF Wykaz Podatników VAT and EU VIES REST API.
 */
final class NipLookup
{
    public const MF_WYKAZ_BASE = 'https://wykazpodatnikowvat.mf.gov.pl/api/search/nip/';
    public const VIES_BASE = 'https://ec.europa.eu/taxation_customs/vies/rest-api/ms/';

    public static function validatePlChecksum(string $digits): bool
    {
        if (preg_match('/^[0-9]{10}$/', $digits) !== 1) {
            return false;
        }
        $weights = [6, 5, 7, 2, 3, 4, 5, 6, 7];
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += ((int)$digits[$i]) * $weights[$i];
        }
        $mod = $sum % 11;
        return $mod !== 10 && $mod === (int)$digits[9];
    }

    /**
     * Pure validity check for a PL NIP: strips an optional "PL" prefix and separators
     * (spaces, dots, hyphens, slashes) before validating the checksum via validatePlChecksum().
     */
    public static function isValidPlNip(string $raw): bool
    {
        $clean = strtoupper((string)preg_replace('/[\s.\-\/]+/', '', trim($raw)));
        if (str_starts_with($clean, 'PL')) {
            $clean = substr($clean, 2);
        }
        return self::validatePlChecksum($clean);
    }

    /**
     * Pure EU VAT-ID format validator: accepts a strict EU-27 (plus EL alias for GR)
     * 2-letter prefix followed by 6..14 alphanumeric characters (delegating PL to
     * validatePlChecksum()) with no network calls.
     */
    public static function isValidEuVatFormat(string $vatId): bool
    {
        $clean = strtoupper((string)preg_replace('/[\s.\-\/]+/', '', trim($vatId)));
        if (preg_match('/^([A-Z]{2})([A-Z0-9]{6,14})$/', $clean, $m) !== 1) {
            return false;
        }
        static $euPrefixes = [
            'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR',
            'DE', 'GR', 'EL', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT',
            'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE',
        ];
        if (!in_array($m[1], $euPrefixes, true)) {
            return false;
        }
        if ($m[1] === 'PL') {
            return self::validatePlChecksum($m[2]);
        }
        return true;
    }

    /**
     * Pure masking of normalized tax/VAT identifiers: keeps an optional two-letter
     * country prefix and the last 2 characters while replacing the middle with '*'.
     * Returns '' for empty input and never throws.
     */
    public static function maskVatId(string $vatId): string
    {
        $clean = strtoupper((string)preg_replace('/[\s.\-\/]+/', '', trim($vatId)));
        if ($clean === '') {
            return '';
        }
        $prefix = '';
        if (preg_match('/^[A-Z]{2}/', $clean) === 1) {
            $prefix = substr($clean, 0, 2);
            $clean = substr($clean, 2);
        }
        if ($clean === '') {
            return $prefix;
        }
        $len = strlen($clean);
        if ($len <= 2) {
            return $prefix . str_repeat('*', $len);
        }
        return $prefix . str_repeat('*', $len - 2) . substr($clean, -2);
    }

    /**
     * Pure normalization of PL NIP and EU VAT-ID strings without throwing on invalid input.
     */
    public static function normalizeVat(string $raw, string $country = 'PL'): array
    {
        $clean = strtoupper((string)preg_replace('/[\s.\-\/]+/', '', trim($raw)));
        $cc = strtoupper(trim($country));
        if ($cc === '' || preg_match('/^[A-Z]{2}$/', $cc) !== 1) {
            $cc = 'PL';
        }
        if ($cc === 'EL') {
            $cc = 'GR';
        }
        if ($clean === '') {
            return [
                'country' => $cc,
                'vies_country' => $cc === 'GR' ? 'EL' : $cc,
                'number' => '',
                'vat_id' => '',
                'valid' => false,
            ];
        }

        if (preg_match('/^([A-Z]{2})([A-Z0-9]{6,14})$/', $clean, $m) === 1) {
            $isoCountry = $m[1] === 'EL' ? 'GR' : $m[1];
            $number = $m[2];
        } else {
            $isoCountry = $cc;
            $number = $clean;
        }

        $valid = $isoCountry === 'PL'
            ? self::validatePlChecksum($number)
            : preg_match('/^[A-Z0-9]{6,14}$/', $number) === 1;

        return [
            'country' => $isoCountry,
            'vies_country' => $isoCountry === 'GR' ? 'EL' : $isoCountry,
            'number' => $number,
            'vat_id' => $isoCountry . $number,
            'valid' => $valid,
        ];
    }

    public static function normalize(string $rawNip, string $country = 'PL'): array
    {
        $clean = strtoupper((string)preg_replace('/[\s.\-\/]+/', '', trim($rawNip)));
        $cc = strtoupper(trim($country));
        if ($cc === '' || preg_match('/^[A-Z]{2}$/', $cc) !== 1) {
            $cc = 'PL';
        }
        if ($clean === '') {
            throw new RuntimeException('Podaj numer NIP lub VAT-UE przed wyszukaniem.', 422);
        }

        if (preg_match('/^([A-Z]{2})([A-Z0-9]{6,14})$/', $clean, $m) === 1) {
            $prefix = $m[1];
            $number = $m[2];
            $isoCountry = $prefix === 'EL' ? 'GR' : $prefix;
        } else {
            $isoCountry = $cc;
            $number = $clean;
        }

        if ($isoCountry === 'PL') {
            if (!self::validatePlChecksum($number)) {
                throw new RuntimeException('Nieprawidłowy polski numer NIP (błędna suma kontrolna lub długość).', 422);
            }
            return [
                'country' => 'PL',
                'vies_country' => 'PL',
                'number' => $number,
                'vat_id' => 'PL' . $number,
            ];
        }

        if (preg_match('/^[A-Z0-9]{6,14}$/', $number) !== 1) {
            throw new RuntimeException('Nieprawidłowy format numeru VAT-UE.', 422);
        }
        return [
            'country' => $isoCountry,
            'vies_country' => $isoCountry === 'GR' ? 'EL' : $isoCountry,
            'number' => $number,
            'vat_id' => $isoCountry . $number,
        ];
    }

    public static function parseMfResponse(array $decoded, string $nip): ?array
    {
        $subject = $decoded['result']['subject'] ?? null;
        if (!is_array($subject) || empty($subject['name'])) {
            return null;
        }
        $address = trim((string)($subject['workingAddress'] ?? ''));
        if ($address === '') {
            $address = trim((string)($subject['residenceAddress'] ?? ''));
        }
        return [
            'found' => true,
            'valid' => true,
            'source' => 'mf-wykaz-vat',
            'country' => 'PL',
            'nip' => $nip,
            'vat_id' => 'PL' . $nip,
            'name' => trim((string)$subject['name']),
            'address' => $address,
            'vat_status' => trim((string)($subject['statusVat'] ?? '')),
            'regon' => trim((string)($subject['regon'] ?? '')),
            'krs' => trim((string)($subject['krs'] ?? '')),
        ];
    }

    private static function cleanViesField(mixed $value): string
    {
        $str = trim((string)$value);
        if ($str === '' || $str === '---') {
            return '';
        }
        $normalized = preg_replace('/\r?\n+/', ', ', $str);
        return trim((string)$normalized, " \t,");
    }

    public static function parseViesResponse(array $decoded, string $isoCountry, string $number): array
    {
        $isValid = !empty($decoded['isValid']);
        return [
            'found' => $isValid,
            'valid' => $isValid,
            'source' => 'eu-vies',
            'country' => $isoCountry,
            'nip' => $number,
            'vat_id' => $isoCountry . $number,
            'name' => self::cleanViesField($decoded['name'] ?? ''),
            'address' => self::cleanViesField($decoded['address'] ?? ''),
            'vat_status' => $isValid ? 'VAT-UE aktywny' : 'Nieaktywny w VIES',
        ];
    }

    public static function httpGet(string $url): array
    {
        if (!extension_loaded('curl')) {
            throw new RuntimeException('Brak rozszerzenia cURL w PHP.', 500);
        }
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Nie można zainicjalizować żądania HTTP dla API NIP.', 500);
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 9,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'User-Agent: oqlos-user-portal/1.0',
            ],
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = $body === false ? curl_error($ch) : '';
        curl_close($ch);
        return [
            'status' => $code,
            'body' => is_string($body) ? $body : '',
            'error' => $err,
        ];
    }

    public static function lookup(string $rawNip, string $country = 'PL', ?callable $fetcher = null): array
    {
        $norm = self::normalize($rawNip, $country);
        $fetch = $fetcher ?? [self::class, 'httpGet'];

        if ($norm['country'] === 'PL') {
            $mfUrl = self::MF_WYKAZ_BASE . rawurlencode($norm['number']) . '?date=' . gmdate('Y-m-d');
            $mfRes = $fetch($mfUrl);
            $mfStatus = (int)($mfRes['status'] ?? 0);
            $mfJson = json_decode((string)($mfRes['body'] ?? ''), true);

            if ($mfStatus === 200 && is_array($mfJson)) {
                $parsed = self::parseMfResponse($mfJson, $norm['number']);
                if ($parsed !== null) {
                    return $parsed;
                }
            } elseif ($mfStatus === 400 && is_array($mfJson) && !empty($mfJson['message'])) {
                throw new RuntimeException('MF Wykaz VAT: ' . (string)$mfJson['message'], 422);
            }

            // Fallback to EU VIES when MF returns null subject or transient failure/timeout
            $viesUrl = self::VIES_BASE . 'PL/vat/' . rawurlencode($norm['number']);
            $viesRes = $fetch($viesUrl);
            $viesStatus = (int)($viesRes['status'] ?? 0);
            $viesJson = json_decode((string)($viesRes['body'] ?? ''), true);
            if ($viesStatus === 200 && is_array($viesJson)) {
                $vies = self::parseViesResponse($viesJson, 'PL', $norm['number']);
                if (!empty($vies['valid'])) {
                    return $vies;
                }
                throw new RuntimeException('Nie znaleziono aktywnej firmy dla NIP ' . $norm['number'] . ' w bazie MF ani VIES.', 404);
            }

            if ($mfStatus === 200) {
                throw new RuntimeException('Podmiot o NIP ' . $norm['number'] . ' nie figuruje w Wykazie Podatników VAT MF ani w VIES.', 404);
            }
            $detail = trim((string)($mfRes['error'] ?? ''));
            throw new RuntimeException('Rejestr NIP MF / VIES jest chwilowo niedostępny' . ($detail !== '' ? ' (' . $detail . ')' : '') . '.', 502);
        }

        $viesUrl = self::VIES_BASE . rawurlencode($norm['vies_country']) . '/vat/' . rawurlencode($norm['number']);
        $viesRes = $fetch($viesUrl);
        $viesStatus = (int)($viesRes['status'] ?? 0);
        $viesJson = json_decode((string)($viesRes['body'] ?? ''), true);
        if ($viesStatus !== 200 || !is_array($viesJson)) {
            $detail = trim((string)($viesRes['error'] ?? ''));
            throw new RuntimeException('API EU VIES zwróciło błąd połączenia' . ($detail !== '' ? ' (' . $detail . ')' : '') . '.', 502);
        }
        $vies = self::parseViesResponse($viesJson, $norm['country'], $norm['number']);
        if (empty($vies['valid'])) {
            throw new RuntimeException('Numer VAT-UE ' . $norm['vat_id'] . ' nie jest aktywny w systemie VIES.', 404);
        }
        return $vies;
    }

    public static function postRouterJson(string $url, string $channelId, string $secret, string $rawBody, bool $allowLoopback = false): array
    {
        if (!extension_loaded('curl')) {
            return ['status' => 0, 'body' => '', 'error' => 'Brak cURL w PHP'];
        }
        $parts = parse_url($url);
        $host = strtolower((string)($parts['host'] ?? ''));
        $isLoopback = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if (!$isLoopback && (($parts['scheme'] ?? '') !== 'https')) {
            return ['status' => 0, 'body' => '', 'error' => 'Router wymaga HTTPS'];
        }
        $ts = (string)time();
        $sig = hash_hmac('sha256', $ts . '.' . $rawBody, $secret);
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'error' => 'curl_init failed'];
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $rawBody,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_PROTOCOLS => ($isLoopback && $allowLoopback) ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => !($isLoopback && $allowLoopback),
            CURLOPT_SSL_VERIFYHOST => ($isLoopback && $allowLoopback) ? 0 : 2,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json; charset=utf-8',
                'X-Channel-Id: ' . $channelId,
                'X-Router-Timestamp: ' . $ts,
                'X-Router-Signature: ' . $sig,
            ],
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = $body === false ? curl_error($ch) : '';
        curl_close($ch);
        return ['status' => $code, 'body' => is_string($body) ? $body : '', 'error' => $err];
    }

    public static function lookupViaRouter(
        array $cfg,
        string $rawNip,
        string $country = 'PL',
        bool $refresh = false,
        ?callable $routerPoster = null,
        ?callable $localFetcher = null
    ): array {
        $routerUrl = rtrim((string)($cfg['company_router_url'] ?? ''), '/');
        $channelId = trim((string)($cfg['company_router_channel_id'] ?? ''));
        $secret = trim((string)($cfg['company_router_secret'] ?? ''));

        if ($routerUrl !== '' && $channelId !== '' && $secret !== '') {
            $endpoint = $routerUrl . '/api.php?op=company/lookup';
            $payload = json_encode(['nip' => $rawNip, 'country' => $country, 'refresh' => $refresh], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
            $post = $routerPoster ?? static fn (string $u, string $cid, string $sec, string $raw): array => self::postRouterJson($u, $cid, $sec, $raw, !empty($cfg['allow_loopback']));
            $res = $post($endpoint, $channelId, $secret, $payload);
            $code = (int)($res['status'] ?? 0);
            $decoded = json_decode((string)($res['body'] ?? ''), true);
            if ($code === 200 && is_array($decoded) && !empty($decoded['ok']) && is_array($decoded['company'] ?? null)) {
                $company = $decoded['company'];
                $company['via'] = 'api.prototypowanie.pl';
                return $company;
            }
            if (in_array($code, [404, 422], true) && is_array($decoded) && !empty($decoded['error'])) {
                throw new RuntimeException((string)$decoded['error'], $code);
            }
        }

        $company = self::lookup($rawNip, $country, $localFetcher);
        $company['via'] = ($routerUrl !== '' && $secret !== '') ? 'local-fallback' : 'local-direct';
        return $company;
    }
}
