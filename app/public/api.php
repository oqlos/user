<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('OQLOS_USER_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/oqlos-user-app/lib')
    ? dirname(__DIR__) . '/oqlos-user-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/UserConfig.php';
require_once $libDir . '/UserCatalog.php';
require_once $libDir . '/UserAuth.php';
require_once $libDir . '/UserStore.php';
require_once $libDir . '/PayClient.php';
require_once $libDir . '/NipLookup.php';
require_once $libDir . '/UserRenderer.php';

use Oqlos\User\NipLookup;
use Oqlos\User\PayClient;
use Oqlos\User\UserAuth;
use Oqlos\User\UserCatalog;
use Oqlos\User\UserConfig;
use Oqlos\User\UserRenderer;
use Oqlos\User\UserStore;

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$sendJson = static function (int $status, array $payload): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};

$sendCacheableJson = static function (array $payload): never {
    $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $body = is_string($body) ? $body : '{}';
    $etag = '"' . hash('sha256', $body) . '"';
    header('ETag: ' . $etag);
    header('Cache-Control: public, max-age=60, must-revalidate', true);

    $ifNoneMatch = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    if ($ifNoneMatch !== '') {
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $tag = trim($candidate);
            if ($tag === '*' || $tag === $etag || $tag === 'W/' . $etag) {
                http_response_code(304);
                exit;
            }
        }
    }

    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    echo $body;
    exit;
};

try {
    $op = (string)($_GET['op'] ?? '');
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $cfg = UserConfig::load();

    if ($op === 'healthz' && $method === 'GET') {
        $packagesCount = null;
        try {
            $packagesCount = count(UserCatalog::findEnabledPackages($cfg));
        } catch (\Throwable) {
            // Health endpoint stays available even when catalog sync fails.
        }
        $sendJson(200, [
            'ok' => true,
            'service' => 'oqlos-user',
            'schema' => 'oqlos.user/v1',
            'packages_count' => $packagesCount,
            'router_enabled' => (bool)PayClient::usesCentralRouter($cfg),
        ]);
    }

    if ($op === 'openapi' && $method === 'GET') {
        $basePath = rtrim((string)($cfg['base_url'] ?? ''), '/');
        $ops = [
            'healthz' => ['GET', 'public', 'Status usługi, wersja schematu oqlos.user/v1, liczba pakietów katalogu oraz flaga centralnego routera płatności.'],
            'openapi' => ['GET', 'public', 'Niniejszy dokument opisu API.'],
            'security' => ['GET', 'public', 'Polityka zgłaszania luk bezpieczeństwa (security.txt, RFC 9116).'],
            'catalog' => ['GET', 'public', 'Katalog pakietów OqlOS zsynchronizowany z versions.json.'],
            'session' => ['GET', 'public', 'Stan sesji PersonAuth oraz token CSRF; dla gości authenticated=false.'],
            'nip/lookup' => ['GET', 'session', 'Wyszukiwanie danych firmy (NIP / VAT-UE) przez centralny router z cache.'],
            'orders' => ['GET', 'session', 'Lista zamówień klienta; parametr sync=1 odświeża statusy płatności.'],
            'orders/create' => ['POST', 'session+csrf', 'Tworzy zamówienie: tryb wyceny, proforma B2B lub sesja płatnicza pay.oqlos.com.'],
            'orders/summary' => ['GET', 'session', 'Podsumowanie agregowane zamówień klienta.'],
            'orders/events' => ['GET', 'session', 'Chronologiczny dziennik audytu zdarzeń zamówienia klienta (id w parametrze zapytania).'],
            'orders/proforma' => ['POST', 'session+csrf', 'Wystawia proformę B2B dla istniejącego zamówienia (order_id w ciele JSON).'],
            'orders/proforma/view' => ['GET', 'session', 'Podgląd HTML proformy zamówienia (id w parametrze zapytania).'],
            'orders/entitlement' => ['GET', 'session', 'Pobieranie podpisanego pliku poświadczenia licencji oqlos.entitlement/v1 (id w parametrze zapytania).'],
            'orders/export.csv' => ['GET', 'session', 'Eksport CSV zamówień klienta.'],
        ];
        $paths = [];
        foreach ($ops as $name => [$verb, $auth, $summary]) {
            $responses = ['200' => ['description' => 'OK.']];
            if ($auth !== 'public') {
                $responses['401'] = ['description' => 'Brak lub wygasła sesja PersonAuth.'];
            }
            if (str_contains($auth, 'csrf')) {
                $responses['403'] = ['description' => 'Brakujący lub nieprawidłowy token CSRF.'];
            }
            $params = [
                ['name' => 'op', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string', 'enum' => [$name]]],
            ];
            if ($name === 'orders') {
                $params[] = ['name' => 'sync', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string']];
            }
            if (in_array($name, ['orders/proforma/view', 'orders/entitlement', 'orders/events'], true)) {
                $params[] = ['name' => 'id', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string']];
            }
            if ($name === 'nip/lookup') {
                $params[] = ['name' => 'nip', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string']];
                $params[] = ['name' => 'country', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string']];
                $params[] = ['name' => 'refresh', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string']];
            }
            $paths['/api.php?op=' . $name] = [
                strtolower($verb) => [
                    'summary' => $summary,
                    'x-auth' => $auth,
                    'security' => $auth === 'public' ? [] : [['personauth_session' => []]],
                    'parameters' => $params,
                    'responses' => $responses,
                ],
            ];
        }
        $sendCacheableJson([
            'ok' => true,
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'oqlos/user API',
                'version' => 'oqlos.user/v1',
                'description' => 'Panel klienta OqlOS (user.oqlos.com). Operacje publiczne: healthz, openapi, security, catalog, session. '
                    . 'Pozostałe operacje zwracają 401 bez sesji PersonAuth, a metody POST dodatkowo wymagają tokenu CSRF (403).',
            ],
            'servers' => [['url' => $basePath . '/api.php']],
            'components' => [
                'securitySchemes' => [
                    'personauth_session' => [
                        'type' => 'apiKey',
                        'in' => 'cookie',
                        'name' => (string)(getenv('OQLOS_USER_SESSION_NAME') ?: 'oqlos_user_sid'),
                        'description' => 'Sesja PHP ustanawiana po bezhasłowym logowaniu PersonAuth (OIDC + PKCE S256).',
                    ],
                ],
            ],
            'paths' => $paths,
        ]);
    }

    if ($op === 'security' && $method === 'GET') {
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: public, max-age=3600, must-revalidate', true);
        $securityLines = [
            'Contact: mailto:security@oqlos.com',
            'Preferred-Languages: PL, EN',
        ];
        $canonicalBase = rtrim((string)($cfg['base_url'] ?? ''), '/');
        if ($canonicalBase !== '') {
            $securityLines[] = 'Canonical: ' . $canonicalBase . '/api.php?op=security';
        }
        $securityLines[] = 'Expires: ' . gmdate('Y-m-d\TH:i:s\Z', time() + 7 * 86400);
        echo implode("\n", $securityLines) . "\n";
        exit;
    }

    if ($op === 'catalog' && $method === 'GET') {
        $sendCacheableJson(['ok' => true, 'packages' => UserCatalog::findEnabledPackages($cfg)]);
    }

    if ($op === 'auth/login' && $method === 'GET') {
        $plan = trim((string)($_GET['plan'] ?? ''));
        UserAuth::beginLogin($cfg, $plan);
    }

    if ($op === 'auth/callback' && $method === 'GET') {
        $plan = UserAuth::handleCallback($cfg, $_GET);
        header('Location: ' . ($plan !== '' ? '/?plan=' . rawurlencode($plan) : '/'), true, 302);
        exit;
    }

    if ($op === 'session' && $method === 'GET') {
        $actor = UserAuth::actor();
        $sendJson(200, [
            'ok' => true,
            'authenticated' => $actor !== null,
            'email' => $actor['email'] ?? null,
            'csrf' => UserAuth::csrfToken(),
        ]);
    }

    if ($op === 'auth/logout' && $method === 'POST') {
        UserAuth::requireCsrf();
        UserAuth::logout();
        $sendJson(200, ['ok' => true]);
    }

    if ($op === 'pay/webhook') {
        if ($method !== 'POST') {
            $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda POST.']);
        }
        $raw = (string)file_get_contents('php://input', false, null, 0, 131072);
        $decoded = PayClient::verifyWebhook($_SERVER, $raw, (string)$cfg['merchant_secret'], (string)$cfg['company_router_secret']);
        $store = new UserStore((string)$cfg['db_path']);
        $updated = $store->applyPaymentSession((array)$decoded['session'], (string)$cfg['entitlement_secret']);
        $sendJson(200, ['ok' => true, 'order_id' => $updated['id'], 'status' => $updated['status']]);
    }

    $actor = UserAuth::requireUser();

    if ($op === 'nip/lookup') {
        if ($method === 'GET') {
            $nip = (string)($_GET['nip'] ?? '');
            $country = (string)($_GET['country'] ?? 'PL');
            $refresh = !empty($_GET['refresh']);
        } elseif ($method === 'POST') {
            UserAuth::requireCsrf();
            $raw = (string)file_get_contents('php://input', false, null, 0, 16384);
            $body = json_decode($raw, true);
            $nip = is_array($body) ? (string)($body['nip'] ?? '') : '';
            $country = is_array($body) ? (string)($body['country'] ?? 'PL') : 'PL';
            $refresh = is_array($body) && !empty($body['refresh']);
        } else {
            $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda GET lub POST.']);
        }
        $countryUpper = strtoupper(trim($country));
        if (($countryUpper === '' || $countryUpper === 'PL') && !NipLookup::isValidPlNip($nip)) {
            $sendJson(422, ['ok' => false, 'error' => 'Nieprawidłowy numer NIP (błędna suma kontrolna lub format).']);
        }
        $company = NipLookup::lookupViaRouter($cfg, $nip, $country, $refresh);
        $sendJson(200, ['ok' => true, 'company' => $company]);
    }

    $store = new UserStore((string)$cfg['db_path']);

    if ($op === 'orders' && $method === 'GET') {
        $orders = $store->listByCustomer((string)$actor['sub']);
        if (!empty($_GET['sync'])) {
            foreach ($orders as $idx => $ord) {
                if (!empty($ord['pay_session_id']) && $ord['status'] !== 'paid') {
                    try {
                        $ps = PayClient::fetchStatus($cfg, (string)$ord['pay_session_id']);
                        $orders[$idx] = $store->applyPaymentSession($ps, (string)$cfg['entitlement_secret']);
                    } catch (\Throwable) {
                        // Keep stored state if pay server temporarily unreachable.
                    }
                }
            }
        }
        $sendJson(200, ['ok' => true, 'items' => $orders]);
    }

    if ($op === 'orders/entitlement' && $method === 'GET') {
        $id = trim((string)($_GET['id'] ?? ''));
        $ord = $store->getOrder($id);
        if ($ord === null || (string)$ord['customer_sub'] !== (string)$actor['sub']) {
            $sendJson(404, ['ok' => false, 'error' => 'Nie znaleziono zamówienia.']);
        }
        if ((string)$ord['status'] !== 'paid' || empty($ord['entitlement_json'])) {
            $sendJson(409, ['ok' => false, 'error' => 'Poświadczenie będzie dostępne po opłaceniu zamówienia.']);
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="oqlos-entitlement-' . $ord['id'] . '.json"');
        header('X-Robots-Tag: noindex, nofollow');
        header('Cache-Control: no-store', true);
        echo $ord['entitlement_json'];
        exit;
    }

    if ($op === 'orders/proforma/view' && $method === 'GET') {
        $id = trim((string)($_GET['id'] ?? ''));
        $ord = $store->getOrder($id);
        if ($ord === null || (string)$ord['customer_sub'] !== (string)$actor['sub']) {
            $sendJson(404, ['ok' => false, 'error' => 'Nie znaleziono zamówienia.']);
        }
        if ((string)$ord['status'] === 'quote_requested') {
            $sendJson(409, ['ok' => false, 'error' => 'Zamówienie w trybie wyceny nie posiada dokumentu Proforma.']);
        }
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');
        header('Cache-Control: no-store', true);
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'");
        echo UserRenderer::renderProforma($ord);
        exit;
    }

    if ($op === 'orders/export.csv' && $method === 'GET') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="oqlos-orders.csv"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo UserRenderer::renderOrdersCsv($store->listByCustomer((string)$actor['sub']));
        exit;
    }

    if ($op === 'orders/summary' && $method === 'GET') {
        $sendJson(200, ['ok' => true, 'summary' => $store->summarizeByCustomer((string)$actor['sub'])]);
    }

    if ($op === 'orders/events' && $method === 'GET') {
        $id = trim((string)($_GET['id'] ?? ''));
        $ord = $store->getOrder($id);
        if ($ord === null || (string)$ord['customer_sub'] !== (string)$actor['sub']) {
            $sendJson(404, ['ok' => false, 'error' => 'Nie znaleziono zamówienia.']);
        }
        $sendJson(200, [
            'ok' => true,
            'order_id' => (string)$ord['id'],
            'events' => $store->listEvents((string)$ord['id']),
        ]);
    }

    if ($op === 'orders/proforma' && $method === 'POST') {
        UserAuth::requireCsrf();
        $raw = (string)file_get_contents('php://input', false, null, 0, 65536);
        $body = json_decode($raw, true);
        $orderId = is_array($body) ? trim((string)($body['order_id'] ?? '')) : '';
        $updated = $store->issueProforma($orderId, (string)$actor['sub']);
        $sendJson(200, ['ok' => true, 'order' => $updated]);
    }

    if ($op === 'orders/create' && $method === 'POST') {
        UserAuth::requireCsrf();
        $raw = (string)file_get_contents('php://input', false, null, 0, 65536);
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            $sendJson(400, ['ok' => false, 'error' => 'Wymagane poprawne ciało JSON.']);
        }
        $planId = trim((string)($body['plan_id'] ?? ''));
        $pkg = UserCatalog::findPackage($cfg, $planId);
        if ($pkg === null) {
            $sendJson(422, ['ok' => false, 'error' => 'Wybrany pakiet nie istnieje.']);
        }
        $order = $store->createOrder($actor, $pkg, $body);
        if ($order['status'] === 'quote_requested') {
            $sendJson(200, ['ok' => true, 'order' => $order, 'checkout_url' => null]);
        }

        $mode = (string)($body['payment_mode'] ?? 'proforma');
        if ($mode === 'proforma' || (!PayClient::usesCentralRouter($cfg) && (string)$cfg['merchant_secret'] === '')) {
            $updated = $store->issueProforma((string)$order['id'], (string)$actor['sub']);
            $sendJson(200, ['ok' => true, 'order' => $updated, 'checkout_url' => null]);
        }

        $payResp = PayClient::createSession($cfg, [
            'external_order_id' => $order['id'],
            'plan_id' => $order['plan_id'],
            'plan_name' => $order['plan_name'],
            'tenant_slug' => $order['tenant_slug'],
            'currency' => $order['currency'],
            'amount_minor' => (int)$order['net_minor'],
            'vat_minor' => (int)$order['vat_minor'],
            'gross_minor' => (int)$order['gross_minor'],
            'buyer_email' => $order['customer_email'],
            'buyer_name' => $order['buyer_name'],
            'buyer_nip' => $order['buyer_nip'],
            'buyer_address' => $order['buyer_address'],
            'buyer_country' => $order['buyer_country'],
            'return_url' => rtrim((string)$cfg['base_url'], '/') . '/?order=' . rawurlencode((string)$order['id']),
            'cancel_url' => rtrim((string)$cfg['base_url'], '/') . '/?plan=' . rawurlencode((string)$order['plan_id']),
            'webhook_url' => rtrim((string)$cfg['base_url'], '/') . '/api.php?op=pay/webhook',
        ]);
        $updated = $store->attachCheckout(
            (string)$order['id'],
            (string)$payResp['session']['id'],
            (string)$payResp['checkout_url']
        );
        $sendJson(200, [
            'ok' => true,
            'order' => $updated,
            'checkout_url' => (string)$payResp['checkout_url'],
        ]);
    }

    $sendJson(404, ['ok' => false, 'error' => 'Nieznana operacja API.']);
} catch (\Throwable $e) {
    $code = $e->getCode();
    $status = (is_int($code) && $code >= 400 && $code < 600) ? $code : 500;
    $sendJson($status, ['ok' => false, 'error' => $e->getMessage()]);
}
