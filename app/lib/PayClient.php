<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\User;

use RuntimeException;

/**
 * Signed HMAC client for pay.oqlos.com and incoming payment webhook verifier.
 */
final class PayClient
{
    public static function signPayload(string $timestamp, string $rawBody, string $secret): string
    {
        return hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
    }

    public static function createSession(array $cfg, array $payload): array
    {
        $secret = (string)($cfg['merchant_secret'] ?? '');
        $merchantId = (string)($cfg['merchant_id'] ?? '');
        $payBase = rtrim((string)($cfg['pay_base_url'] ?? ''), '/');
        if ($secret === '' || $merchantId === '' || $payBase === '') {
            throw new RuntimeException('Brak konfiguracji połączenia z portalem płatności (pay.oqlos.com). Użyj trybu B2B Proforma.', 503);
        }
        $url = $payBase . '/api.php?op=sessions/create';
        $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($raw)) {
            throw new RuntimeException('Błąd serializacji żądania płatności.', 500);
        }
        $ts = (string)time();
        $sig = self::signPayload($ts, $raw, $secret);

        $parts = parse_url($url);
        $host = strtolower((string)($parts['host'] ?? ''));
        $isLoopback = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if (!$isLoopback && (($parts['scheme'] ?? '') !== 'https')) {
            throw new RuntimeException('Portal płatności wymaga HTTPS.', 503);
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Nie można zainicjalizować klienta HTTP.', 503);
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $raw,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_PROTOCOLS => $isLoopback ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYHOST => $isLoopback ? 0 : 2,
            CURLOPT_SSL_VERIFYPEER => !$isLoopback,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json; charset=utf-8',
                'X-Merchant-Id: ' . $merchantId,
                'X-Pay-Timestamp: ' . $ts,
                'X-Pay-Signature: ' . $sig,
            ],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = $resp === false ? curl_error($ch) : '';
        curl_close($ch);

        $decoded = is_string($resp) ? json_decode($resp, true) : null;
        if (!is_array($decoded) || $code < 200 || $code >= 300 || empty($decoded['ok'])) {
            $detail = is_array($decoded) && !empty($decoded['error']) ? (string)$decoded['error'] : ($err !== '' ? $err : 'HTTP ' . $code);
            throw new RuntimeException('Portal płatności zwrócił błąd: ' . $detail, 502);
        }
        return $decoded;
    }

    public static function fetchStatus(array $cfg, string $paySessionId): array
    {
        $secret = (string)($cfg['merchant_secret'] ?? '');
        $merchantId = (string)($cfg['merchant_id'] ?? '');
        $payBase = rtrim((string)($cfg['pay_base_url'] ?? ''), '/');
        if ($secret === '' || $merchantId === '' || $payBase === '') {
            throw new RuntimeException('Brak konfiguracji połączenia z portalem płatności.', 503);
        }
        $url = $payBase . '/api.php?op=sessions/status&id=' . rawurlencode($paySessionId);
        $ts = (string)time();
        $sig = self::signPayload($ts, 'GET:' . $paySessionId, $secret);

        $parts = parse_url($url);
        $host = strtolower((string)($parts['host'] ?? ''));
        $isLoopback = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Nie można zainicjalizować klienta HTTP.', 503);
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_PROTOCOLS => $isLoopback ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYHOST => $isLoopback ? 0 : 2,
            CURLOPT_SSL_VERIFYPEER => !$isLoopback,
            CURLOPT_HTTPHEADER => [
                'X-Merchant-Id: ' . $merchantId,
                'X-Pay-Timestamp: ' . $ts,
                'X-Pay-Signature: ' . $sig,
            ],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $decoded = is_string($resp) ? json_decode($resp, true) : null;
        if (!is_array($decoded) || $code < 200 || $code >= 300 || empty($decoded['ok'])) {
            throw new RuntimeException('Nie udało się pobrać statusu z portalu płatności.', 502);
        }
        return (array)($decoded['session'] ?? []);
    }

    public static function verifyWebhook(array $server, string $rawBody, string $secret): array
    {
        $ts = trim((string)($server['HTTP_X_OQLOS_PAY_TIMESTAMP'] ?? ''));
        $sig = strtolower(trim((string)($server['HTTP_X_OQLOS_PAY_SIGNATURE'] ?? '')));
        if ($secret === '' || $ts === '' || !ctype_digit($ts) || abs(time() - (int)$ts) > 300) {
            throw new RuntimeException('Nieprawidłowy znacznik czasu webhooka.', 401);
        }
        $expected = self::signPayload($ts, $rawBody, $secret);
        if ($sig === '' || !hash_equals($expected, $sig)) {
            throw new RuntimeException('Nieprawidłowy podpis HMAC webhooka płatności.', 403);
        }
        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded) || !is_array($decoded['session'] ?? null)) {
            throw new RuntimeException('Nieprawidłowy payload webhooka.', 400);
        }
        return $decoded;
    }
}
