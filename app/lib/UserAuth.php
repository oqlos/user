<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\User;

use RuntimeException;

/**
 * PersonAuth OIDC + PKCE S256 customer session adapter for user.oqlos.com.
 * Accepts any PersonAuth user with verified e-mail (membership-before-payment).
 */
final class UserAuth
{
    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_name('oqlos_user_sid');
        session_set_cookie_params([
            'lifetime' => 3600,
            'path' => '/',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(24));
        }
    }

    public static function csrfToken(): string
    {
        self::startSession();
        return (string)$_SESSION['csrf'];
    }

    public static function actor(): ?array
    {
        self::startSession();
        $user = $_SESSION['user'] ?? null;
        if (!is_array($user) || empty($user['sub']) || empty($user['email'])) {
            return null;
        }
        if (self::isSessionExpired($user, time())) {
            unset($_SESSION['user']);
            return null;
        }
        return $user;
    }

    /**
     * Pure expiry check for the cached PersonAuth session payload.
     * Mirrors the historical actor() comparison exactly: expired when
     * (int)($user['exp'] ?? 0) is strictly less than $now, so a missing or
     * non-numeric 'exp' counts as expired and the boundary second remains
     * valid. Never starts or touches the session, making it safe to call
     * before headers are sent or in CLI/test contexts.
     */
    public static function isSessionExpired(array $user, int $now): bool
    {
        return ((int)($user['exp'] ?? 0)) < $now;
    }

    public static function requireUser(): array
    {
        $actor = self::actor();
        if ($actor === null) {
            throw new RuntimeException('Wymagane logowanie klienta przez PersonAuth.', 401);
        }
        return $actor;
    }

    public static function requireCsrf(): void
    {
        self::startSession();
        if (($_SERVER['HTTP_X_OQLOS_USER'] ?? '') !== '1') {
            throw new RuntimeException('Brak wymaganego nagłówka X-Oqlos-User: 1.', 403);
        }
        $sent = (string)($_SERVER['HTTP_X_CSRF'] ?? '');
        $expected = (string)($_SESSION['csrf'] ?? '');
        if (!self::isValidCsrfFormat($sent) || !self::isValidCsrfFormat($expected) || !hash_equals($expected, $sent)) {
            throw new RuntimeException('Nieprawidłowy token CSRF.', 403);
        }
    }

    /**
     * Pure format validator for CSRF tokens: accepts only 32-128 hexadecimal
     * characters ([0-9a-fA-F]) with no surrounding whitespace. Never starts
     * or touches the session, making it safe to call before headers are sent
     * or in CLI/test contexts.
     */
    public static function isValidCsrfFormat(string $token): bool
    {
        return preg_match('/^[0-9a-fA-F]{32,128}$/D', $token) === 1;
    }

    /**
     * Pure format validator for OAuth state tokens: accepts exactly 43
     * unpadded base64url characters ([A-Za-z0-9_-]), matching the
     * b64url(random_bytes(32)) tokens minted by beginLogin(). Never starts
     * or touches the session, making it safe to call before headers are sent
     * or in CLI/test contexts.
     */
    public static function isValidStateToken(string $state): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43}$/D', $state) === 1;
    }

    /**
     * Strict allow-list sanitizer for subscription plan identifiers.
     * Returns the trimmed id, or '' when input contains characters outside
     * the lowercase slug alphabet (blocks traversal and markup injection).
     */
    public static function sanitizePlanId(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '' || strlen($raw) > 48) {
            return '';
        }
        return preg_match('/^[a-z0-9-]{1,48}$/', $raw) === 1 ? $raw : '';
    }

    /**
     * Strict allow-list sanitizer for internal order identifiers.
     * Returns the trimmed id, or '' when input contains characters outside
     * the safe [A-Za-z0-9_-] alphabet (blocks traversal and markup injection).
     */
    public static function sanitizeOrderId(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '' || strlen($raw) > 64) {
            return '';
        }
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/', $raw) === 1 ? $raw : '';
    }

    /**
     * Privacy-safe email masker for audit logs and telemetry.
     * Keeps the first local-part character followed by a fixed '***' (never
     * leaking local-part length) and lowercased domain; returns '' for empty
     * or invalid addresses.
     */
    public static function maskEmail(string $email): string
    {
        $clean = trim($email);
        if ($clean === '' || strpbrk($clean, "\r\n\t ") !== false || filter_var($clean, FILTER_VALIDATE_EMAIL) === false) {
            return '';
        }
        $at = strrpos($clean, '@');
        if ($at === false || $at < 1) {
            return '';
        }
        $local = strtolower(substr($clean, 0, $at));
        $domain = strtolower(substr($clean, $at + 1));
        if ($local === '' || $domain === '') {
            return '';
        }
        $first = function_exists('mb_substr') ? mb_substr($local, 0, 1, 'UTF-8') : substr($local, 0, 1);
        return $first . '***@' . $domain;
    }

    private static function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    /**
     * Pure RFC 7636 S256 code challenge for a PKCE verifier:
     * base64url(sha256($verifier)) without padding. Deterministic, side-effect
     * free, and the verifier string is never mutated. This helper is the single
     * source of the code_challenge parameter sent by beginLogin(); keep the
     * hash/base64url expression out of call sites.
     */
    public static function buildPkceChallenge(string $verifier): string
    {
        return self::b64url(hash('sha256', $verifier, true));
    }

    /**
     * Pure RFC 7636 PKCE code verifier syntax validator: accepts 43..128
     * unreserved characters [A-Za-z0-9._~-] without touching session state.
     */
    public static function isValidPkceVerifier(string $verifier): bool
    {
        return preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $verifier) === 1;
    }

    private static function fetchJson(string $url, string $issuer, ?array $form = null, ?string $bearer = null): array
    {
        if (!str_starts_with($url, $issuer . '/') || !extension_loaded('curl')) {
            throw new RuntimeException('Błąd konfiguracji klienta PersonAuth.', 503);
        }
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Nie można zainicjalizować cURL.', 503);
        }
        $body = '';
        $headers = ['Accept: application/json'];
        if ($bearer !== null) {
            $headers[] = 'Authorization: Bearer ' . $bearer;
        }
        curl_setopt_array($ch, [
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 131072) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($form !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($ok === false || !in_array($code, [200, 204], true)) {
            throw new RuntimeException('Dostawca PersonAuth zwrócił błąd HTTP ' . $code . '.', 502);
        }
        if ($url === $issuer . '/oauth/revoke') {
            return [];
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Nieprawidłowa odpowiedź JSON z PersonAuth.', 502);
        }
        return $decoded;
    }

    public static function beginLogin(array $cfg, string $returnPlan = ''): never
    {
        self::startSession();
        $issuer = (string)$cfg['personauth_issuer'];
        $meta = self::fetchJson($issuer . '/.well-known/openid-configuration', $issuer);
        if (($meta['issuer'] ?? '') !== $issuer) {
            throw new RuntimeException('Niezgodny issuer PersonAuth.', 502);
        }
        $state = self::b64url(random_bytes(32));
        $verifier = self::b64url(random_bytes(48));
        $cleanPlan = self::sanitizePlanId($returnPlan);
        $_SESSION['oauth_flow'] = [
            'state' => $state,
            'verifier' => $verifier,
            'plan' => $cleanPlan,
            'exp' => time() + 300,
        ];
        $authUrl = $issuer . '/oauth/authorize?' . http_build_query([
            'client_id' => $cfg['personauth_client_id'],
            'redirect_uri' => $cfg['personauth_redirect_uri'],
            'response_type' => 'code',
            'scope' => 'openid email',
            'state' => $state,
            'code_challenge' => self::buildPkceChallenge($verifier),
            'code_challenge_method' => 'S256',
        ]);
        header('Cache-Control: no-store');
        header('Location: ' . $authUrl, true, 302);
        exit;
    }

    public static function handleCallback(array $cfg, array $query): string
    {
        self::startSession();
        $issuer = (string)$cfg['personauth_issuer'];
        $clientId = (string)$cfg['personauth_client_id'];
        $flow = $_SESSION['oauth_flow'] ?? null;
        unset($_SESSION['oauth_flow']);
        if (!is_array($flow) || ((int)($flow['exp'] ?? 0)) < time()) {
            throw new RuntimeException('Sesja logowania wygasła. Spróbuj ponownie.', 403);
        }
        $state = (string)($query['state'] ?? '');
        if (!self::isValidStateToken($state) || !hash_equals((string)$flow['state'], $state)) {
            throw new RuntimeException('Nieprawidłowy parametr state.', 403);
        }
        if (!empty($query['error'])) {
            throw new RuntimeException('Logowanie przerwane: ' . (string)$query['error'], 403);
        }
        $code = (string)($query['code'] ?? '');
        $iss = (string)($query['iss'] ?? $issuer);
        if ($code === '' || strlen($code) > 2048 || $iss !== $issuer) {
            throw new RuntimeException('Nieprawidłowy kod autoryzacji.', 403);
        }

        $tokenResp = self::fetchJson($issuer . '/oauth/token', $issuer, [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'code' => $code,
            'redirect_uri' => $cfg['personauth_redirect_uri'],
            'code_verifier' => (string)$flow['verifier'],
        ]);
        $accessToken = (string)($tokenResp['access_token'] ?? '');
        if ($accessToken === '') {
            throw new RuntimeException('Brak tokenu dostępu z PersonAuth.', 502);
        }
        try {
            $info = self::fetchJson($issuer . '/oauth/userinfo', $issuer, null, $accessToken);
            $email = strtolower(trim((string)($info['email'] ?? '')));
            if (($info['iss'] ?? '') !== $issuer
                || ($info['client_id'] ?? '') !== $clientId
                || ($info['email_verified'] ?? false) !== true
                || $email === ''
                || empty($info['sub'])) {
                throw new RuntimeException('Konto PersonAuth nie posiada zweryfikowanego adresu e-mail.', 403);
            }
            session_regenerate_id(true);
            $_SESSION['user'] = [
                'sub' => (string)$info['sub'],
                'email' => $email,
                'exp' => time() + 3600,
            ];
            $_SESSION['csrf'] = bin2hex(random_bytes(24));
        } finally {
            try {
                self::fetchJson($issuer . '/oauth/revoke', $issuer, [
                    'client_id' => $clientId,
                    'token' => $accessToken,
                ]);
            } catch (\Throwable) {
                // Best-effort revocation.
            }
        }
        return (string)($flow['plan'] ?? '');
    }

    public static function logout(): void
    {
        self::startSession();
        unset($_SESSION['user'], $_SESSION['oauth_flow']);
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
}
