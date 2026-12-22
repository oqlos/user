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

    public static function usesCentralRouter(array $cfg): bool
    {
        return trim((string)($cfg['company_router_url'] ?? '')) !== ''
            && trim((string)($cfg['company_router_channel_id'] ?? '')) !== ''
            && trim((string)($cfg['company_router_secret'] ?? '')) !== '';
    }

    /**
     * Build a clean checkout handoff URL with URL-encoded non-empty query parameters.
     *
     * @param array<string, mixed> $params
     */
    public static function buildCheckoutUrl(string $baseUrl, array $params): string
    {
        $base = rtrim(trim($baseUrl), '/');
        $pairs = [];
        foreach ($params as $key => $val) {
            if (!is_string($key) || trim($key) === '' || (!is_scalar($val) && $val !== null)) {
                continue;
            }
            $strVal = trim((string)($val ?? ''));
            if ($strVal === '') {
                continue;
            }
            $pairs[] = rawurlencode(trim($key)) . '=' . rawurlencode($strVal);
        }
        return $pairs === [] ? ($base . '/') : ($base . '/?' . implode('&', $pairs));
    }

    /**
     * Strict, pure validation of payment intent/session identifiers.
     *
     * Accepts exactly `rpay_<body>` (central router intents) or `pay_<body>`
     * (direct pay.oqlos.com sessions) where `<body>` consists of 8-64
     * lowercase alphanumeric characters. No trimming or normalization is
     * applied and no state is read or mutated.
     */
    public static function isValidIntentId(string $intentId): bool
    {
        return preg_match('/^(?:rpay|pay)_[a-z0-9]{8,64}$/D', $intentId) === 1;
    }

    /**
     * Pure validation of central router intent identifiers.
     *
     * Accepts exactly `rpay_<body>` (central router intents) and rejects direct
     * `pay_<body>` pay.oqlos.com sessions, delegating the strict format check
     * to isValidIntentId(). No trimming or normalization is applied and no
     * state is read or mutated.
     */
    public static function isRouterIntentId(string $intentId): bool
    {
        return str_starts_with($intentId, 'rpay_') && self::isValidIntentId($intentId);
    }

    /**
     * Pure validation of direct pay.oqlos.com session identifiers (`pay_...`).
     */
    public static function isDirectSessionId(string $sessionId): bool
    {
        return str_starts_with($sessionId, 'pay_') && self::isValidIntentId($sessionId);
    }

    /**
     * Pure validation of an unsigned decimal unix timestamp string against an
     * injected reference time, without reading the system clock.
     *
     * Accepts only ASCII digits (no sign, whitespace, or separators) and
     * returns true when the value is within +/- $toleranceSec of $now.
     */
    public static function isValidWebhookTimestamp(string $ts, int $now, int $toleranceSec = 300): bool
    {
        if (preg_match('/^[0-9]+$/D', $ts) !== 1) {
            return false;
        }
        return abs($now - (int)$ts) <= $toleranceSec;
    }

    public static function normalizeIntentToSession(array $intent): array
    {
        $rawStatus = strtolower(trim((string)($intent['status'] ?? '')));
        $mappedStatus = $rawStatus === 'active' ? 'paid' : $rawStatus;
        return [
            'id' => (string)($intent['id'] ?? ''),
            'external_order_id' => (string)($intent['external_order_id'] ?? ''),
            'gross_minor' => (int)($intent['gross_minor'] ?? 0),
            'currency' => (string)($intent['currency'] ?? 'PLN'),
            'status' => $mappedStatus,
            'provider' => (string)($intent['selected_provider'] ?? ($intent['provider'] ?? '')),
            'is_live' => !empty($intent['is_live']),
            'payment_reference' => (string)($intent['provider_reference'] ?? ($intent['payment_reference'] ?? '')),
            'receipt_sha256' => (string)($intent['receipt_sha256'] ?? ''),
            'paid_at' => (string)($intent['updated_at'] ?? ($intent['paid_at'] ?? '')),
        ];
    }

    private static function requestJson(
        ?callable $httpTransport,
        string $method,
        string $url,
        array $headers,
        ?string $rawBody,
        int $timeout,
        string $unreachableMsg,
        string $errorPrefix
    ): array {
        if ($httpTransport !== null) {
            $respArr = $httpTransport($url, $method, $headers, $rawBody ?? '');
            $code = (int)($respArr['status'] ?? 0);
            $resp = (string)($respArr['body'] ?? '');
            $err = (string)($respArr['error'] ?? '');
        } else {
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
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_PROTOCOLS => $isLoopback ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYHOST => $isLoopback ? 0 : 2,
                CURLOPT_SSL_VERIFYPEER => !$isLoopback,
                CURLOPT_HTTPHEADER => $headers,
            ];
            if ($method === 'POST') {
                $opts[CURLOPT_POST] = true;
                $opts[CURLOPT_POSTFIELDS] = $rawBody ?? '';
            }
            curl_setopt_array($ch, $opts);
            $respRaw = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = $respRaw === false ? curl_error($ch) : '';
            $resp = is_string($respRaw) ? $respRaw : '';
            curl_close($ch);
        }

        $decoded = $resp !== '' ? json_decode($resp, true) : null;
        if (!is_array($decoded) || $code < 200 || $code >= 300 || empty($decoded['ok'])) {
            if ($errorPrefix === '') {
                throw new RuntimeException($unreachableMsg, 502);
            }
            $detail = is_array($decoded) && !empty($decoded['error']) ? (string)$decoded['error'] : ($err !== '' ? $err : 'HTTP ' . $code);
            throw new RuntimeException($errorPrefix . $detail, 502);
        }
        return $decoded;
    }

    public static function createSession(array $cfg, array $payload, ?callable $httpTransport = null): array
    {
        if (self::usesCentralRouter($cfg)) {
            $routerUrl = rtrim((string)$cfg['company_router_url'], '/');
            $channelId = trim((string)$cfg['company_router_channel_id']);
            $routerSecret = (string)$cfg['company_router_secret'];
            $routerBody = [
                'external_order_id' => (string)($payload['external_order_id'] ?? ''),
                'mode' => 'payment',
                'billing_interval' => 'one_time',
                'plan_id' => (string)($payload['plan_id'] ?? ''),
                'plan_name' => (string)($payload['plan_name'] ?? ''),
                'currency' => (string)($payload['currency'] ?? 'PLN'),
                'amount_minor' => (int)($payload['amount_minor'] ?? 0),
                'vat_minor' => (int)($payload['vat_minor'] ?? 0),
                'gross_minor' => (int)($payload['gross_minor'] ?? 0),
                'buyer_email' => (string)($payload['buyer_email'] ?? ''),
                'buyer_country' => (string)($payload['buyer_country'] ?? 'PL'),
                'buyer_vat_id' => (string)($payload['buyer_nip'] ?? ''),
                'buyer_name' => (string)($payload['buyer_name'] ?? ''),
                'buyer_address' => (string)($payload['buyer_address'] ?? ''),
                'callback_url' => (string)($payload['webhook_url'] ?? ''),
            ];
            $raw = json_encode($routerBody, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (!is_string($raw)) {
                throw new RuntimeException('Błąd serializacji żądania routera płatności.', 500);
            }
            $ts = (string)time();
            $sig = self::signPayload($ts, $raw, $routerSecret);
            $decoded = self::requestJson(
                $httpTransport,
                'POST',
                $routerUrl . '/api.php?op=intents/create',
                [
                    'Content-Type: application/json; charset=utf-8',
                    'X-Channel-Id: ' . $channelId,
                    'X-Router-Timestamp: ' . $ts,
                    'X-Router-Signature: ' . $sig,
                ],
                $raw,
                12,
                'Centralny router płatności zwrócił błąd.',
                'Centralny router płatności zwrócił błąd: '
            );
            $intent = (array)($decoded['intent'] ?? []);
            if (empty($intent['id'])) {
                throw new RuntimeException('Centralny router płatności nie zwrócił identyfikatora intencji.', 502);
            }
            $payBase = rtrim((string)($cfg['pay_base_url'] ?? 'https://pay.oqlos.com'), '/');
            return [
                'ok' => true,
                'via' => 'api.prototypowanie.pl',
                'session' => self::normalizeIntentToSession($intent),
                'route' => (array)($decoded['route'] ?? []),
                'checkout_url' => self::buildCheckoutUrl($payBase, [
                    'intent' => (string)$intent['id'],
                    'order' => (string)($payload['external_order_id'] ?? ''),
                    'plan' => (string)($payload['plan_id'] ?? ''),
                ]),
            ];
        }

        $secret = (string)($cfg['merchant_secret'] ?? '');
        $merchantId = (string)($cfg['merchant_id'] ?? '');
        $payBase = rtrim((string)($cfg['pay_base_url'] ?? ''), '/');
        if ($secret === '' || $merchantId === '' || $payBase === '') {
            throw new RuntimeException('Brak konfiguracji połączenia z portalem płatności (pay.oqlos.com). Użyj trybu B2B Proforma.', 503);
        }
        $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($raw)) {
            throw new RuntimeException('Błąd serializacji żądania płatności.', 500);
        }
        $ts = (string)time();
        $sig = self::signPayload($ts, $raw, $secret);
        return self::requestJson(
            $httpTransport,
            'POST',
            $payBase . '/api.php?op=sessions/create',
            [
                'Content-Type: application/json; charset=utf-8',
                'X-Merchant-Id: ' . $merchantId,
                'X-Pay-Timestamp: ' . $ts,
                'X-Pay-Signature: ' . $sig,
            ],
            $raw,
            12,
            'Portal płatności zwrócił błąd.',
            'Portal płatności zwrócił błąd: '
        );
    }

    public static function fetchStatus(array $cfg, string $paySessionId, ?callable $httpTransport = null): array
    {
        if (str_starts_with($paySessionId, 'rpay_') || self::usesCentralRouter($cfg)) {
            $routerUrl = rtrim((string)($cfg['company_router_url'] ?? ''), '/');
            $channelId = trim((string)($cfg['company_router_channel_id'] ?? ''));
            $routerSecret = (string)($cfg['company_router_secret'] ?? '');
            if ($routerUrl === '' || $channelId === '' || $routerSecret === '') {
                throw new RuntimeException('Brak konfiguracji centralnego routera płatności.', 503);
            }
            $ts = (string)time();
            $sig = self::signPayload($ts, 'GET:' . $paySessionId, $routerSecret);
            $decoded = self::requestJson(
                $httpTransport,
                'GET',
                $routerUrl . '/api.php?op=intents/status&id=' . rawurlencode($paySessionId),
                [
                    'X-Channel-Id: ' . $channelId,
                    'X-Router-Timestamp: ' . $ts,
                    'X-Router-Signature: ' . $sig,
                ],
                null,
                10,
                'Nie udało się pobrać statusu intencji z centralnego routera płatności.',
                ''
            );
            return self::normalizeIntentToSession((array)($decoded['intent'] ?? []));
        }

        $secret = (string)($cfg['merchant_secret'] ?? '');
        $merchantId = (string)($cfg['merchant_id'] ?? '');
        $payBase = rtrim((string)($cfg['pay_base_url'] ?? ''), '/');
        if ($secret === '' || $merchantId === '' || $payBase === '') {
            throw new RuntimeException('Brak konfiguracji połączenia z portalem płatności.', 503);
        }
        $ts = (string)time();
        $sig = self::signPayload($ts, 'GET:' . $paySessionId, $secret);
        $decoded = self::requestJson(
            $httpTransport,
            'GET',
            $payBase . '/api.php?op=sessions/status&id=' . rawurlencode($paySessionId),
            [
                'X-Merchant-Id: ' . $merchantId,
                'X-Pay-Timestamp: ' . $ts,
                'X-Pay-Signature: ' . $sig,
            ],
            null,
            10,
            'Nie udało się pobrać statusu z portalu płatności.',
            ''
        );
        return (array)($decoded['session'] ?? []);
    }

    public static function verifyWebhook(array $server, string $rawBody, string $secret, string $routerSecret = ''): array
    {
        $legacyTs = trim((string)($server['HTTP_X_OQLOS_PAY_TIMESTAMP'] ?? ''));
        $legacySig = strtolower(trim((string)($server['HTTP_X_OQLOS_PAY_SIGNATURE'] ?? '')));
        $routerTs = trim((string)($server['HTTP_X_ROUTER_TIMESTAMP'] ?? ''));
        $routerSig = strtolower(trim((string)($server['HTTP_X_ROUTER_SIGNATURE'] ?? '')));

        if ($legacyTs === '' && $legacySig === '' && ($routerTs !== '' || $routerSig !== '')) {
            $ts = $routerTs;
            $sig = $routerSig;
            $verifyKey = $routerSecret !== '' ? $routerSecret : $secret;
        } else {
            $ts = $legacyTs;
            $sig = $legacySig;
            $verifyKey = $secret;
        }

        if ($verifyKey === '' || !self::isValidWebhookTimestamp($ts, time())) {
            throw new RuntimeException('Nieprawidłowy znacznik czasu webhooka.', 401);
        }
        $expected = self::signPayload($ts, $rawBody, $verifyKey);
        if ($sig === '' || !hash_equals($expected, $sig)) {
            throw new RuntimeException('Nieprawidłowy podpis HMAC webhooka płatności.', 403);
        }
        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Nieprawidłowy payload webhooka.', 400);
        }
        if (!is_array($decoded['session'] ?? null) && is_array($decoded['intent'] ?? null)) {
            $decoded['session'] = self::normalizeIntentToSession((array)$decoded['intent']);
        }
        if (!is_array($decoded['session'] ?? null)) {
            throw new RuntimeException('Nieprawidłowy payload webhooka.', 400);
        }
        return $decoded;
    }
}
