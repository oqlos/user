<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\User;

use PDO;
use RuntimeException;

/**
 * SQLite persistence, B2B proforma issuer, and signed oqlos.entitlement/v1 license receipt issuer.
 */
final class UserStore
{
    private PDO $pdo;

    public function __construct(string $dbPath)
    {
        $dir = dirname($dbPath);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Nie można utworzyć katalogu bazy zamówień.', 500);
        }
        $this->pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->migrate();
    }

    private function migrate(): void
    {
        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS orders (
    id TEXT PRIMARY KEY,
    customer_sub TEXT NOT NULL,
    customer_email TEXT NOT NULL,
    plan_id TEXT NOT NULL,
    plan_name TEXT NOT NULL,
    add_support INTEGER NOT NULL DEFAULT 0,
    tenant_slug TEXT NOT NULL,
    buyer_name TEXT NOT NULL,
    buyer_nip TEXT NOT NULL DEFAULT '',
    buyer_address TEXT NOT NULL DEFAULT '',
    buyer_country TEXT NOT NULL DEFAULT 'PL',
    net_minor INTEGER NOT NULL,
    vat_bps INTEGER NOT NULL,
    vat_minor INTEGER NOT NULL,
    gross_minor INTEGER NOT NULL,
    currency TEXT NOT NULL DEFAULT 'PLN',
    status TEXT NOT NULL,
    is_live INTEGER NOT NULL DEFAULT 0,
    pay_session_id TEXT NOT NULL DEFAULT '',
    pay_checkout_url TEXT NOT NULL DEFAULT '',
    pay_provider TEXT NOT NULL DEFAULT '',
    payment_reference TEXT NOT NULL DEFAULT '',
    pay_receipt_sha256 TEXT NOT NULL DEFAULT '',
    entitlement_json TEXT NOT NULL DEFAULT '',
    entitlement_sha256 TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    paid_at TEXT NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS order_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    order_id TEXT NOT NULL,
    event_type TEXT NOT NULL,
    detail_json TEXT NOT NULL DEFAULT '{}',
    created_at TEXT NOT NULL
);
SQL);
    }

    public function createOrder(array $actor, array $pkg, array $input): array
    {
        $buyerName = trim((string)($input['buyer_name'] ?? ''));
        $buyerNip = trim((string)($input['buyer_nip'] ?? ''));
        $buyerAddress = trim((string)($input['buyer_address'] ?? ''));
        $buyerCountry = strtoupper(trim((string)($input['buyer_country'] ?? 'PL')));
        $tenantSlug = strtolower(trim((string)($input['tenant_slug'] ?? '')));
        $addSupport = !empty($input['add_support']) && !empty($pkg['supports_addon_support']);

        if ($buyerName === '' || mb_strlen($buyerName, 'UTF-8') > 160) {
            throw new RuntimeException('Podaj nazwę firmy lub imię i nazwisko nabywcy.', 422);
        }
        if ($buyerCountry === '' || preg_match('/^[A-Z]{2}$/', $buyerCountry) !== 1) {
            throw new RuntimeException('Nieprawidłowy kod kraju (ISO-3166 alpha-2).', 422);
        }
        if ($tenantSlug === '' || preg_match('/^[a-z0-9][a-z0-9.-]{1,62}[a-z0-9]$/', $tenantSlug) !== 1) {
            throw new RuntimeException('Podaj poprawną nazwę stanowiska / tenanta (np. lab01.oqlos.local).', 422);
        }

        $quoteOnly = !empty($pkg['quote_only']);
        $netMinor = $quoteOnly ? 0 : (int)$pkg['net_minor'] + ($addSupport ? (int)$pkg['support_addon_minor'] : 0);
        $vat = $quoteOnly
            ? ['vat_bps' => 2300, 'vat_minor' => 0, 'gross_minor' => 0]
            : UserCatalog::computeVat($netMinor, $buyerCountry, $buyerNip);
        $status = $quoteOnly ? 'quote_requested' : 'created';
        $id = 'ord_' . bin2hex(random_bytes(10));
        $now = gmdate('c');

        $stmt = $this->pdo->prepare(<<<SQL
INSERT INTO orders (
    id, customer_sub, customer_email, plan_id, plan_name, add_support, tenant_slug,
    buyer_name, buyer_nip, buyer_address, buyer_country,
    net_minor, vat_bps, vat_minor, gross_minor, currency, status, created_at, updated_at
) VALUES (
    :id, :sub, :email, :pid, :pname, :supp, :tenant,
    :bname, :bnip, :baddr, :bcc,
    :net, :vbps, :vat, :gross, 'PLN', :status, :now, :now
)
SQL);
        $stmt->execute([
            ':id' => $id,
            ':sub' => (string)$actor['sub'],
            ':email' => (string)$actor['email'],
            ':pid' => (string)$pkg['id'],
            ':pname' => (string)$pkg['name'] . ($addSupport ? ' + Wsparcie 12m' : ''),
            ':supp' => $addSupport ? 1 : 0,
            ':tenant' => $tenantSlug,
            ':bname' => $buyerName,
            ':bnip' => $buyerNip,
            ':baddr' => $buyerAddress,
            ':bcc' => $buyerCountry,
            ':net' => $netMinor,
            ':vbps' => $vat['vat_bps'],
            ':vat' => $vat['vat_minor'],
            ':gross' => $vat['gross_minor'],
            ':status' => $status,
            ':now' => $now,
        ]);
        $this->logEvent($id, 'order.' . $status, ['plan_id' => $pkg['id'], 'tenant_slug' => $tenantSlug]);

        return $this->getOrder($id) ?? throw new RuntimeException('Nie udało się odczytać zamówienia.', 500);
    }

    /**
     * Pure syntax check for order identifiers: "ord_" followed by 16-32 lowercase hex characters. No DB access.
     */
    public static function isValidOrderId(string $orderId): bool
    {
        return preg_match('/^ord_[a-f0-9]{16,32}$/D', $orderId) === 1;
    }

    public function getOrder(string $orderId): ?array
    {
        if (!self::isValidOrderId($orderId)) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM orders WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $orderId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * Read-only existence check for a valid-format order ID.
     */
    public function hasOrder(string $orderId): bool
    {
        return $this->getOrder($orderId) !== null;
    }

    /**
     * Case-sensitive exact lookup of an order by its B2B payment reference (e.g. OQL-YYYYMM-XXXXXXXX).
     */
    public function findByReference(string $ref): ?array
    {
        if ($ref === '') {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM orders WHERE payment_reference = :ref LIMIT 1');
        $stmt->execute([':ref' => $ref]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public function listByCustomer(string $sub): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM orders WHERE customer_sub = :sub ORDER BY created_at DESC');
        $stmt->execute([':sub' => $sub]);
        return $stmt->fetchAll() ?: [];
    }

    /**
     * Read-only lookup returning the newest persisted order for a customer subject, or null if absent.
     */
    public function findLatestByCustomer(string $customerSub): ?array
    {
        $sub = trim($customerSub);
        if ($sub === '') {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM orders WHERE customer_sub = :sub ORDER BY created_at DESC, rowid DESC LIMIT 1');
        $stmt->execute([':sub' => $sub]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * Read-only listing of newest persisted orders across all customers (bounded 1..200).
     */
    public function listRecentOrders(int $limit = 50): array
    {
        $bound = max(1, min(200, $limit));
        $stmt = $this->pdo->prepare('SELECT * FROM orders ORDER BY created_at DESC, rowid DESC LIMIT :lim');
        $stmt->bindValue(':lim', $bound, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    public function summarizeByCustomer(string $sub): array
    {
        $orders = $this->listByCustomer($sub);
        $byStatus = [];
        $net = 0;
        $vat = 0;
        $gross = 0;
        $paidGross = 0;
        foreach ($orders as $ord) {
            $st = (string)($ord['status'] ?? 'unknown');
            $byStatus[$st] = ($byStatus[$st] ?? 0) + 1;
            $n = (int)($ord['net_minor'] ?? 0);
            $v = (int)($ord['vat_minor'] ?? 0);
            $g = (int)($ord['gross_minor'] ?? 0);
            $net += $n;
            $vat += $v;
            $gross += $g;
            if ($st === 'paid') {
                $paidGross += $g;
            }
        }
        return [
            'total_orders' => count($orders),
            'by_status' => $byStatus,
            'currency' => 'PLN',
            'totals' => [
                'net_minor' => $net,
                'vat_minor' => $vat,
                'gross_minor' => $gross,
            ],
            'paid_gross_minor' => $paidGross,
        ];
    }

    /**
     * Aggregate order counts grouped by status across all customers (empty array when no orders exist).
     */
    public function countOrdersByStatus(): array
    {
        $stmt = $this->pdo->query('SELECT status, COUNT(*) AS cnt FROM orders GROUP BY status ORDER BY status');
        $rows = $stmt->fetchAll() ?: [];
        $counts = [];
        foreach ($rows as $row) {
            $counts[(string)$row['status']] = (int)$row['cnt'];
        }
        return $counts;
    }

    /**
     * Read-only count of persisted orders for a single customer subject.
     */
    public function countCustomerOrders(string $customerSub): int
    {
        if ($customerSub === '') {
            return 0;
        }
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM orders WHERE customer_sub = :sub');
        $stmt->execute([':sub' => $customerSub]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Read-only existence predicate delegating to countCustomerOrders($customerSub) > 0.
     */
    public function hasCustomerOrders(string $customerSub): bool
    {
        return $this->countCustomerOrders($customerSub) > 0;
    }

    /**
     * Read-only total row count across all customer orders without mutating SQLite rows.
     */
    public function countAllOrders(): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM orders');
        return $stmt !== false ? (int)$stmt->fetchColumn() : 0;
    }

    /**
     * Read-only count of orders with status='paid' without mutating SQLite rows.
     */
    public function countPaidOrders(): int
    {
        return $this->countStatus('paid');
    }

    /**
     * Read-only exact count of orders matching a given status (0 for blank or unknown statuses).
     */
    public function countStatus(string $status): int
    {
        if (trim($status) === '') {
            return 0;
        }
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM orders WHERE status = :status');
        $stmt->execute([':status' => $status]);
        return (int)$stmt->fetchColumn();
    }

    public function issueProforma(string $orderId, string $customerSub): array
    {
        $order = $this->getOrder($orderId);
        if ($order === null || (string)$order['customer_sub'] !== $customerSub) {
            throw new RuntimeException('Nie znaleziono zamówienia.', 404);
        }
        if ((string)$order['status'] === 'paid') {
            return $order;
        }
        if ((string)$order['status'] === 'quote_requested') {
            throw new RuntimeException('Pakiet indywidualny wymaga wcześniejszej wyceny.', 409);
        }
        $ref = (string)($order['payment_reference'] ?: ('OQL-' . gmdate('Ym') . '-' . strtoupper(substr($orderId, 4, 8))));
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(<<<SQL
UPDATE orders
SET status = 'awaiting_transfer',
    pay_provider = 'b2b_proforma',
    payment_reference = :ref,
    updated_at = :now
WHERE id = :id
SQL);
        $stmt->execute([':ref' => $ref, ':now' => $now, ':id' => $orderId]);
        $this->logEvent($orderId, 'payment.awaiting_transfer', ['reference' => $ref, 'mode' => 'b2b_proforma']);
        return $this->getOrder($orderId) ?? $order;
    }

    public function attachCheckout(string $orderId, string $paySessionId, string $checkoutUrl): array
    {
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(<<<SQL
UPDATE orders
SET status = CASE WHEN status = 'created' THEN 'checkout_open' ELSE status END,
    pay_session_id = :psid,
    pay_checkout_url = :url,
    updated_at = :now
WHERE id = :id
SQL);
        $stmt->execute([':psid' => $paySessionId, ':url' => $checkoutUrl, ':now' => $now, ':id' => $orderId]);
        $this->logEvent($orderId, 'checkout.attached', ['pay_session_id' => $paySessionId]);
        return $this->getOrder($orderId) ?? throw new RuntimeException('Zamówienie nie istnieje.', 404);
    }

    public function applyPaymentSession(array $paySession, string $entitlementSecret): array
    {
        $orderId = (string)($paySession['external_order_id'] ?? '');
        $order = $this->getOrder($orderId);
        if ($order === null) {
            throw new RuntimeException('Nie znaleziono zamówienia dla sesji płatności.', 404);
        }
        if ((int)($paySession['gross_minor'] ?? -1) !== (int)$order['gross_minor']
            || (string)($paySession['currency'] ?? '') !== (string)$order['currency']) {
            throw new RuntimeException('Niezgodność kwoty lub waluty płatności.', 409);
        }

        $payStatus = (string)($paySession['status'] ?? '');
        $provider = (string)($paySession['provider'] ?? '');
        $isLive = !empty($paySession['is_live']) ? 1 : 0;
        $ref = (string)($paySession['payment_reference'] ?? '');
        $receiptSha = (string)($paySession['receipt_sha256'] ?? '');
        $now = gmdate('c');

        if ($payStatus === 'awaiting_transfer') {
            $stmt = $this->pdo->prepare(<<<SQL
UPDATE orders
SET status = CASE WHEN status = 'paid' THEN 'paid' ELSE 'awaiting_transfer' END,
    pay_provider = :prov,
    payment_reference = :ref,
    updated_at = :now
WHERE id = :id
SQL);
            $stmt->execute([':prov' => $provider, ':ref' => $ref, ':now' => $now, ':id' => $orderId]);
            $this->logEvent($orderId, 'payment.awaiting_transfer', ['reference' => $ref]);
            return $this->getOrder($orderId) ?? $order;
        }

        if ($payStatus === 'paid') {
            $paidAt = (string)(($paySession['paid_at'] ?? '') ?: $now);
            $entitlement = [
                'schema' => 'oqlos.entitlement/v1',
                'order_id' => $orderId,
                'customer_sub' => $order['customer_sub'],
                'customer_email' => $order['customer_email'],
                'plan_id' => $order['plan_id'],
                'plan_name' => $order['plan_name'],
                'tenant_slug' => $order['tenant_slug'],
                'buyer_name' => $order['buyer_name'],
                'buyer_nip' => $order['buyer_nip'],
                'gross_minor' => (int)$order['gross_minor'],
                'currency' => $order['currency'],
                'is_live' => $isLive === 1,
                'pay_session_id' => (string)($paySession['id'] ?? $order['pay_session_id']),
                'pay_provider' => $provider,
                'payment_reference' => $ref,
                'pay_receipt_sha256' => $receiptSha,
                'issued_at' => $paidAt,
            ];
            $canonical = (string)json_encode($entitlement, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $entitlement['hmac_sha256'] = $entitlementSecret !== ''
                ? hash_hmac('sha256', $canonical, $entitlementSecret)
                : hash('sha256', $canonical);
            $entitlementJson = (string)json_encode($entitlement, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $entitlementSha = hash('sha256', $entitlementJson);

            $stmt = $this->pdo->prepare(<<<SQL
UPDATE orders
SET status = 'paid',
    is_live = :live,
    pay_provider = :prov,
    payment_reference = :ref,
    pay_receipt_sha256 = :rsha,
    entitlement_json = :ejson,
    entitlement_sha256 = :esha,
    paid_at = :paid_at,
    updated_at = :now
WHERE id = :id
SQL);
            $stmt->execute([
                ':live' => $isLive,
                ':prov' => $provider,
                ':ref' => $ref,
                ':rsha' => $receiptSha,
                ':ejson' => $entitlementJson,
                ':esha' => $entitlementSha,
                ':paid_at' => $paidAt,
                ':now' => $now,
                ':id' => $orderId,
            ]);
            $this->logEvent($orderId, 'payment.paid', ['provider' => $provider, 'is_live' => $isLive, 'entitlement_sha256' => $entitlementSha]);
            return $this->getOrder($orderId) ?? $order;
        }

        return $order;
    }

    /**
     * Return chronological order audit events with decoded detail JSON.
     */
    public function listEvents(string $orderId): array
    {
        $id = trim($orderId);
        if ($id === '') {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT id, order_id, event_type, detail_json, created_at FROM order_events WHERE order_id = :oid ORDER BY id ASC'
        );
        $stmt->execute([':oid' => $id]);
        $rows = $stmt->fetchAll() ?: [];
        $out = [];
        foreach ($rows as $row) {
            $decoded = json_decode((string)($row['detail_json'] ?? '{}'), true);
            $out[] = [
                'id' => (int)$row['id'],
                'order_id' => (string)$row['order_id'],
                'event_type' => (string)$row['event_type'],
                'detail' => is_array($decoded) ? $decoded : [],
                'created_at' => (string)$row['created_at'],
            ];
        }
        return $out;
    }

    private function logEvent(string $orderId, string $eventType, array $detail): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO order_events (order_id, event_type, detail_json, created_at) VALUES (:oid, :ev, :det, :now)');
        $stmt->execute([
            ':oid' => $orderId,
            ':ev' => $eventType,
            ':det' => json_encode($detail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            ':now' => gmdate('c'),
        ]);
    }
}
