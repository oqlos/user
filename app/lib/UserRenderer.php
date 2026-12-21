<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\User;

/**
 * HTML5 customer portal renderer for user.oqlos.com (B2B orders, VAT preview, Proforma, Entitlements).
 */
final class UserRenderer
{
    /**
     * Pure HTML escaping helper: htmlspecialchars() with ENT_QUOTES | ENT_SUBSTITUTE and UTF-8; safe for element and attribute contexts.
     */
    public static function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function h(string $v): string
    {
        return self::escapeHtml($v);
    }

    public static function render(array $cfg, array $packages, ?array $actor, string $csrf, string $selectedPlan = '', string $orderId = ''): string
    {
        $selectedJson = json_encode($selectedPlan, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $packagesJson = json_encode($packages, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $csrfJson = json_encode($csrf, JSON_UNESCAPED_SLASHES);
        $orderJson = json_encode($orderId, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $email = $actor !== null ? self::h((string)$actor['email']) : '';
        $loginPlan = $selectedPlan !== '' ? ('?op=auth/login&plan=' . rawurlencode($selectedPlan)) : '?op=auth/login';

        $pkgOptions = '';
        foreach ($packages as $pkg) {
            $sel = ($pkg['id'] === $selectedPlan) ? ' selected' : '';
            $pkgOptions .= '<option value="' . self::h((string)$pkg['id']) . '"' . $sel . '>'
                . self::h((string)$pkg['name'] . ' — ' . (string)$pkg['price_label'])
                . '</option>';
        }

        return '<!doctype html>' . "\n"
            . '<html lang="pl">' . "\n"
            . '<head>' . "\n"
            . '<meta charset="utf-8">' . "\n"
            . '<meta name="viewport" content="width=device-width,initial-scale=1">' . "\n"
            . '<title>OqlOS Panel klienta — user.oqlos.com</title>' . "\n"
            . '<style>'
            . ':root{--bg:#090d16;--card:#111827;--surface:#1e293b;--border:rgba(148,163,184,0.22);--text:#f8fafc;--muted:#94a3b8;--accent:#38bdf8;--ok:#34d399;--err:#f87171;}'
            . '*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;line-height:1.55}'
            . 'a{color:var(--accent);text-decoration:none}a:hover{text-decoration:underline}'
            . 'header{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;padding:14px 22px;background:var(--card);border-bottom:1px solid var(--border)}'
            . '.wrap{max-width:1060px;margin:0 auto;padding:26px 18px}'
            . '.grid{display:grid;grid-template-columns:1.1fr .9fr;gap:18px}'
            . '.card{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:18px}'
            . '.pill{display:inline-block;padding:4px 10px;border-radius:999px;background:var(--surface);border:1px solid var(--border);font-size:.82rem;color:var(--accent)}'
            . '.btn{display:inline-block;padding:9px 15px;border-radius:8px;border:1px solid var(--border);background:var(--surface);color:var(--text);font-weight:600;cursor:pointer;font-size:.9rem}'
            . '.btn-primary{background:var(--accent);color:#06121e;border-color:transparent}'
            . '.btn-ok{background:#059669;color:#fff;border-color:transparent}'
            . 'label{display:block;font-size:.78rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--accent);margin:10px 0 4px}'
            . 'input,select{width:100%;padding:9px 11px;border-radius:8px;border:1px solid var(--border);background:var(--bg);color:var(--text);font-size:.92rem}'
            . '.row{display:grid;grid-template-columns:1fr 1fr;gap:10px}'
            . '.summary{margin:14px 0;padding:12px;border-radius:8px;background:var(--surface);border:1px solid var(--border);font-size:.92rem}'
            . '.status{margin-top:12px;padding:9px 11px;border-radius:8px;border:1px solid var(--border);background:var(--bg);font-size:.86rem}'
            . '.status.ok{border-color:var(--ok);color:var(--ok)}.status.warn{border-color:#fbbf24;color:#fbbf24}.status.err{border-color:var(--err);color:var(--err)}'
            . '.order-item{border:1px solid var(--border);border-radius:10px;padding:12px;margin-bottom:10px;background:var(--bg)}'
            . '@media (max-width:860px){.grid,.row{grid-template-columns:1fr}}'
            . '</style>' . "\n"
            . '</head>' . "\n"
            . '<body>' . "\n"
            . '<header>'
            . '<div><strong>OqlOS Panel klienta</strong> <span class="pill">user.oqlos.com</span></div>'
            . '<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">'
            . '<a class="btn" href="https://oqlos.com/">&larr; Oferta oqlos.com</a>'
            . ($actor !== null
                ? '<span class="pill">' . $email . '</span><button id="logoutBtn" class="btn" type="button">Wyloguj</button>'
                : '<a class="btn btn-primary" href="/api.php' . self::h($loginPlan) . '">Zaloguj przez PersonAuth</a>')
            . '</div></header>' . "\n"
            . '<main class="wrap">' . "\n"
            . ($actor === null
                ? '<section class="card" style="max-width:580px;margin:40px auto;text-align:center">'
                    . '<h1>Zaloguj się, aby złożyć zamówienie B2B lub pobrać licencję</h1>'
                    . '<p style="color:var(--muted);margin:12px 0 22px">Panel obsługuje bezhasłowe logowanie przez <strong>PersonAuth</strong> (OIDC + PKCE S256), kalkulator VAT (PL 23% / VAT-UE 0%), proformy B2B oraz podpisane poświadczenia wdrożeniowe <code>oqlos.entitlement/v1</code>.</p>'
                    . '<a class="btn btn-primary" href="/api.php' . self::h($loginPlan) . '">Zaloguj się przez PersonAuth</a>'
                    . '</section>'
                : '<div class="grid">'
                    . '<section class="card">'
                    . '<h2>Nowe zamówienie / wycena B2B</h2>'
                    . '<label for="planSelect">Pakiet OqlOS / DSLLM</label>'
                    . '<select id="planSelect">' . $pkgOptions . '</select>'
                    . '<div id="supportWrap" style="margin-top:8px"><label style="display:flex;gap:8px;align-items:center;text-transform:none;color:var(--text);font-weight:500"><input id="supportCheck" type="checkbox" style="width:auto"> Dodatkowe wsparcie roczne (+1 800 PLN netto)</label></div>'
                    . '<label for="tenantSlug">Docelowa nazwa stanowiska / tenanta</label>'
                    . '<input id="tenantSlug" placeholder="np. lab01.firma.pl">'
                    . '<div class="row">'
                    . '<div><label for="buyerCountry">Kraj (ISO-2)</label><input id="buyerCountry" value="PL" maxlength="2"></div>'
                    . '<div><label for="buyerNip">NIP / VAT-UE</label>'
                    . '<div style="display:flex;gap:8px;align-items:center">'
                    . '<input id="buyerNip" placeholder="np. 5260250274 lub DE123456789">'
                    . '<button id="lookupNipBtn" class="btn" type="button" style="white-space:nowrap">Pobierz z API (MF / VIES)</button>'
                    . '</div></div>'
                    . '</div>'
                    . '<div id="nipStatus" class="status" style="margin-top:8px">Wpisz NIP (PL) lub VAT-UE i kliknij „Pobierz z API”, aby automatycznie uzupełnić dane firmy.</div>'
                    . '<label style="display:flex;gap:8px;align-items:center;text-transform:none;color:var(--muted);font-weight:500;margin-top:6px"><input id="nipRefreshCheck" type="checkbox" style="width:auto"> Wymuś świeży odczyt (pomiń cache)</label>'
                    . '<label for="buyerName">Nazwa firmy / nabywcy</label>'
                    . '<input id="buyerName" placeholder="np. Laboratorium Pomiarowe Sp. z o.o.">'
                    . '<label for="buyerAddress">Adres do faktury / dostawy</label>'
                    . '<input id="buyerAddress" placeholder="ul. Przykładowa 1, 00-001 Warszawa">'
                    . '<div id="vatSummary" class="summary"></div>'
                    . '<div style="display:flex;gap:10px;flex-wrap:wrap">'
                    . '<button id="createProformaBtn" class="btn btn-primary" type="button">Zamów (Proforma B2B)</button>'
                    . '<button id="createPayBtn" class="btn btn-ok" type="button">Zamów + bramka płatności</button>'
                    . '</div>'
                    . '<div id="formStatus" class="status">Gotowy do utworzenia zamówienia.</div>'
                    . '</section>'
                    . '<section class="card">'
                    . '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;gap:8px;flex-wrap:wrap">'
                    . '<h2 style="margin:0">Twoje zamówienia i licencje</h2>'
                    . '<div style="display:flex;gap:8px;align-items:center">'
                    . '<a class="btn" href="/api.php?op=orders/export.csv">Eksport CSV</a>'
                    . '<button id="reloadOrdersBtn" class="btn" type="button">Odśwież</button>'
                    . '</div>'
                    . '</div>'
                    . '<div id="ordersBox">Ładowanie...</div>'
                    . '</section>'
                    . '</div>')
            . '</main>' . "\n"
            . ($actor !== null ? '<script>
const PACKAGES = ' . $packagesJson . ';
const CSRF = ' . $csrfJson . ';
const INITIAL_PLAN = ' . $selectedJson . ';
const HIGHLIGHT_ORDER = ' . $orderJson . ';
const planSelect = document.getElementById("planSelect");
const supportCheck = document.getElementById("supportCheck");
const supportWrap = document.getElementById("supportWrap");
const vatSummary = document.getElementById("vatSummary");
const formStatus = document.getElementById("formStatus");
const ordersBox = document.getElementById("ordersBox");

function fmtPln(minor) {
  return (minor / 100).toLocaleString("pl-PL", { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + " PLN";
}
function selectedPkg() {
  return PACKAGES.find(p => p.id === planSelect.value) || PACKAGES[0];
}
function updatePreview() {
  const pkg = selectedPkg();
  if (!pkg) return;
  supportWrap.style.display = pkg.supports_addon_support ? "block" : "none";
  if (!pkg.supports_addon_support) supportCheck.checked = false;
  if (pkg.quote_only) {
    vatSummary.innerHTML = "<strong>Wycena indywidualna</strong> &middot; Po wysłaniu zgłoszenia skontaktujemy się w celu przygotowania umowy B2B/SLA.";
    return;
  }
  const net = pkg.net_minor + (supportCheck.checked ? pkg.support_addon_minor : 0);
  const cc = (document.getElementById("buyerCountry").value || "PL").trim().toUpperCase();
  const nip = (document.getElementById("buyerNip").value || "").replace(/[\s-]+/g, "").toUpperCase();
  const eu = ["AT","BE","BG","HR","CY","CZ","DK","EE","FI","FR","DE","GR","HU","IE","IT","LV","LT","LU","MT","NL","PL","PT","RO","SK","SI","ES","SE"];
  let bps = 2300, rule = "PL VAT 23%";
  if (cc !== "PL" && eu.includes(cc) && /^[A-Z]{2}[A-Z0-9]{6,14}$/.test(nip)) { bps = 0; rule = "EU Reverse Charge 0% (VAT-UE)"; }
  else if (cc !== "PL" && !eu.includes(cc)) { bps = 0; rule = "Eksport usług poza UE (0%)"; }
  const vat = Math.round(net * bps / 10000);
  vatSummary.innerHTML = "Netto: <strong>" + fmtPln(net) + "</strong> &middot; VAT (" + rule + "): <strong>" + fmtPln(vat) + "</strong> &middot; Brutto: <strong>" + fmtPln(net + vat) + "</strong>";
}
async function api(op, method = "GET", body = null) {
  const headers = { "X-Oqlos-User": "1", "X-CSRF": CSRF };
  if (body !== null) headers["Content-Type"] = "application/json";
  const res = await fetch("/api.php?op=" + encodeURIComponent(op), { method, headers, body: body !== null ? JSON.stringify(body) : null });
  const data = await res.json();
  if (!res.ok) throw new Error(data.error || ("HTTP " + res.status));
  return data;
}
async function loadOrders() {
  const res = await api("orders");
  const items = res.items || [];
  if (!items.length) { ordersBox.innerHTML = "<p style=\"color:var(--muted)\">Brak zamówień dla tego konta.</p>"; return; }
  ordersBox.innerHTML = "";
  for (const o of items) {
    const div = document.createElement("div");
    div.className = "order-item";
    if (HIGHLIGHT_ORDER && o.id === HIGHLIGHT_ORDER) div.style.borderColor = "var(--accent)";
    const title = document.createElement("div");
    title.innerHTML = "<strong>" + o.plan_name + "</strong> <span class=\"pill\">" + o.status + "</span>";
    const meta = document.createElement("div");
    meta.style.cssText = "font-size:.84rem;color:var(--muted);margin-top:6px";
    meta.textContent = "ID: " + o.id + " · Tenant: " + o.tenant_slug + (o.gross_minor > 0 ? " · Brutto: " + fmtPln(o.gross_minor) : " · Wycena") + (o.payment_reference ? " · Ref: " + o.payment_reference : "");
    div.appendChild(title);
    div.appendChild(meta);
    if (o.status === "paid" && o.entitlement_json) {
      const a = document.createElement("a");
      a.className = "btn btn-ok";
      a.style.marginTop = "8px";
      a.href = "/api.php?op=orders/entitlement&id=" + encodeURIComponent(o.id);
      a.textContent = "Pobierz oqlos.entitlement/v1 (JSON)";
      div.appendChild(a);
    } else if (o.pay_checkout_url) {
      const a = document.createElement("a");
      a.className = "btn btn-primary";
      a.style.marginTop = "8px";
      a.href = o.pay_checkout_url;
      a.textContent = "Przejdź do płatności";
      div.appendChild(a);
    }
    if (o.payment_reference && o.status !== "quote_requested") {
      const pf = document.createElement("a");
      pf.className = "btn";
      pf.style.marginTop = "8px";
      pf.style.marginLeft = "8px";
      pf.target = "_blank";
      pf.rel = "noopener";
      pf.href = "/api.php?op=orders/proforma/view&id=" + encodeURIComponent(o.id);
      pf.textContent = "Proforma (HTML / PDF)";
      div.appendChild(pf);
    }
    ordersBox.appendChild(div);
  }
}
async function submitOrder(mode) {
  try {
    const res = await api("orders/create", "POST", {
      plan_id: planSelect.value,
      add_support: supportCheck.checked,
      tenant_slug: document.getElementById("tenantSlug").value,
      buyer_name: document.getElementById("buyerName").value,
      buyer_country: document.getElementById("buyerCountry").value,
      buyer_nip: document.getElementById("buyerNip").value,
      buyer_address: document.getElementById("buyerAddress").value,
      payment_mode: mode
    });
    if (res.checkout_url) { window.location.href = res.checkout_url; return; }
    formStatus.textContent = "Zapisano zamówienie " + res.order.id + " (" + res.order.status + (res.order.payment_reference ? ", ref: " + res.order.payment_reference : "") + ").";
    formStatus.className = "status ok";
    await loadOrders();
  } catch (e) {
    formStatus.textContent = e.message;
    formStatus.className = "status err";
  }
}
const nipStatus = document.getElementById("nipStatus");
const lookupNipBtn = document.getElementById("lookupNipBtn");
const buyerNipInput = document.getElementById("buyerNip");
const buyerCountryInput = document.getElementById("buyerCountry");
const buyerNameInput = document.getElementById("buyerName");
const buyerAddressInput = document.getElementById("buyerAddress");

async function lookupNip() {
  const nipVal = (buyerNipInput.value || "").trim();
  const ccVal = (buyerCountryInput.value || "PL").trim().toUpperCase() || "PL";
  if (!nipVal) {
    nipStatus.textContent = "Podaj numer NIP lub VAT-UE przed zapytaniem do API.";
    nipStatus.className = "status err";
    return;
  }
  lookupNipBtn.disabled = true;
  nipStatus.textContent = "Pobieram dane firmy z rejestru MF / VIES...";
  nipStatus.className = "status";
  const refreshVal = !!(document.getElementById("nipRefreshCheck") && document.getElementById("nipRefreshCheck").checked);
  try {
    const res = await api("nip/lookup", "POST", { nip: nipVal, country: ccVal, refresh: refreshVal });
    const c = res.company || {};
    if (c.country) buyerCountryInput.value = c.country;
    if (c.nip) buyerNipInput.value = c.country && c.country !== "PL" ? (c.vat_id || c.nip) : c.nip;
    if (c.name) buyerNameInput.value = c.name;
    if (c.address) buyerAddressInput.value = c.address;
    updatePreview();
    const parts = [c.name || c.vat_id || c.nip];
    if (c.vat_status) parts.push("VAT: " + c.vat_status);
    if (c.source) parts.push("źródło: " + c.source + (c.via ? " via " + c.via : ""));
    const isStale = !!(c.cache && c.cache.stale);
    if (c.cache && c.cache.hit) parts.push(isStale ? "cache: STALE" : "cache: HIT");
    else if (c.cache) parts.push("cache: MISS");
    nipStatus.textContent = "Zweryfikowano (" + parts.join(" · ") + ").";
    nipStatus.className = isStale ? "status warn" : "status ok";
  } catch (e) {
    nipStatus.textContent = e.message;
    nipStatus.className = "status err";
  } finally {
    lookupNipBtn.disabled = false;
  }
}

if (INITIAL_PLAN && PACKAGES.some(p => p.id === INITIAL_PLAN)) planSelect.value = INITIAL_PLAN;
["change", "input"].forEach(ev => {
  planSelect.addEventListener(ev, updatePreview);
  supportCheck.addEventListener(ev, updatePreview);
  buyerCountryInput.addEventListener(ev, updatePreview);
  buyerNipInput.addEventListener(ev, updatePreview);
});
lookupNipBtn.addEventListener("click", lookupNip);
buyerNipInput.addEventListener("keydown", (ev) => {
  if (ev.key === "Enter") {
    ev.preventDefault();
    lookupNip();
  }
});
buyerNipInput.addEventListener("blur", () => {
  const clean = (buyerNipInput.value || "").replace(/[\s.\-\/]+/g, "");
  if (clean.length >= 10 && !(buyerNameInput.value || "").trim()) {
    lookupNip();
  }
});
document.getElementById("createProformaBtn").addEventListener("click", () => submitOrder("proforma"));
document.getElementById("createPayBtn").addEventListener("click", () => submitOrder("checkout"));
document.getElementById("reloadOrdersBtn").addEventListener("click", () => loadOrders());
document.getElementById("logoutBtn").addEventListener("click", async () => { await api("auth/logout", "POST", {}); location.reload(); });
updatePreview();
loadOrders();
</script>' : '') . "\n"
            . '</body>' . "\n"
            . '</html>' . "\n";
    }

    public static function escapeCsvCell(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $value = "'" . $value;
        }
        if (strpbrk($value, ",\"\r\n") !== false) {
            return '"' . str_replace('"', '""', $value) . '"';
        }
        return $value;
    }

    public static function renderOrdersCsv(array $orders): string
    {
        $cols = [
            'id', 'created_at', 'status', 'plan_id', 'plan_name', 'tenant_slug',
            'buyer_name', 'buyer_country', 'buyer_nip', 'currency',
            'net_minor', 'vat_bps', 'vat_minor', 'gross_minor', 'payment_reference',
        ];
        $lines = [implode(',', $cols)];
        foreach ($orders as $ord) {
            $row = [];
            foreach ($cols as $c) {
                $row[] = self::escapeCsvCell((string)($ord[$c] ?? ''));
            }
            $lines[] = implode(',', $row);
        }
        return implode("\r\n", $lines) . "\r\n";
    }

    public static function renderProforma(array $order): string
    {
        $fmt = static fn (int $minor): string => number_format($minor / 100, 2, ',', ' ') . ' PLN';
        $ref = self::h((string)($order['payment_reference'] ?: ('OQL-' . gmdate('Ym') . '-' . strtoupper(substr((string)($order['id'] ?? ''), 4, 8)))));
        $orderId = self::h((string)($order['id'] ?? ''));
        $planName = self::h((string)($order['plan_name'] ?? ''));
        $tenantSlug = self::h((string)($order['tenant_slug'] ?? ''));
        $buyerName = self::h((string)($order['buyer_name'] ?? ''));
        $buyerNip = self::h((string)($order['buyer_nip'] ?? '-'));
        $buyerAddress = self::h((string)($order['buyer_address'] ?? '-'));
        $buyerCountry = self::h((string)($order['buyer_country'] ?? 'PL'));
        $buyerEmail = self::h((string)($order['customer_email'] ?? ''));
        $status = self::h((string)($order['status'] ?? ''));
        $issuedDate = self::h(substr((string)($order['created_at'] ?? gmdate('c')), 0, 10));
        $netStr = self::h($fmt((int)($order['net_minor'] ?? 0)));
        $vatRate = (int)round(((int)($order['vat_bps'] ?? 0)) / 100);
        $vatStr = self::h($fmt((int)($order['vat_minor'] ?? 0)));
        $grossStr = self::h($fmt((int)($order['gross_minor'] ?? 0)));

        return <<<HTML
<!doctype html>
<html lang="pl">
<head>
  <meta charset="utf-8">
  <meta name="robots" content="noindex, nofollow">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Proforma {$ref} — OqlOS (prototypowanie.pl)</title>
  <style>
    body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f8fafc;color:#0f172a;margin:0;padding:28px 18px}
    .sheet{max-width:820px;margin:0 auto;background:#fff;border:1px solid #cbd5e1;border-radius:10px;padding:28px}
    .top{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;border-bottom:2px solid #0f172a;padding-bottom:16px;margin-bottom:20px}
    .parties{display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-bottom:22px}
    .box{border:1px solid #e2e8f0;border-radius:8px;padding:14px}
    h1{margin:0 0 6px;font-size:1.35rem} h2{margin:0 0 8px;font-size:.92rem;text-transform:uppercase;letter-spacing:.05em;color:#475569}
    table{width:100%;border-collapse:collapse;margin-top:8px}
    th,td{border:1px solid #cbd5e1;padding:10px 12px;text-align:left;font-size:.93rem}
    th{background:#f1f5f9}
    .num{text-align:right;white-space:nowrap}
    .actions{margin-top:20px;display:flex;justify-content:space-between;align-items:center;gap:12px}
    .btn{padding:10px 16px;border-radius:8px;border:1px solid #0f172a;background:#0f172a;color:#fff;font-weight:600;cursor:pointer;text-decoration:none}
    @media print{body{background:#fff;padding:0}.sheet{border:none}.actions{display:none}}
  </style>
</head>
<body>
  <div class="sheet">
    <div class="top">
      <div>
        <h1>Dokument Proforma B2B: {$ref}</h1>
        <div>Zamówienie: <strong>{$orderId}</strong> &bull; Status: <strong>{$status}</strong></div>
      </div>
      <div style="text-align:right">
        <div>Data wystawienia: <strong>{$issuedDate}</strong></div>
        <div>Kanał: <strong>user.oqlos.com</strong></div>
      </div>
    </div>
    <div class="parties">
      <div class="box">
        <h2>Sprzedawca / Operator rozliczeń</h2>
        <div><strong>prototypowanie.pl</strong></div>
        <div>Operator rozliczeniowy platformy OqlOS</div>
        <div>Rozliczenia B2B &amp; API: https://api.prototypowanie.pl</div>
      </div>
      <div class="box">
        <h2>Nabywca</h2>
        <div><strong>{$buyerName}</strong></div>
        <div>NIP / VAT ID: {$buyerNip} ({$buyerCountry})</div>
        <div>Adres: {$buyerAddress}</div>
        <div>E-mail: {$buyerEmail}</div>
      </div>
    </div>
    <table>
      <thead>
        <tr>
          <th>Pozycja / Pakiet</th>
          <th>Stanowisko (tenant)</th>
          <th class="num">Netto</th>
          <th class="num">VAT</th>
          <th class="num">Kwota VAT</th>
          <th class="num">Brutto</th>
        </tr>
      </thead>
      <tbody>
        <tr>
          <td>{$planName}</td>
          <td>{$tenantSlug}</td>
          <td class="num">{$netStr}</td>
          <td class="num">{$vatRate}%</td>
          <td class="num">{$vatStr}</td>
          <td class="num"><strong>{$grossStr}</strong></td>
        </tr>
      </tbody>
    </table>
    <p style="margin-top:16px;font-size:.9rem;color:#334155">Tytuł płatności / referencja B2B: <strong>{$ref}</strong>. Po zaksięgowaniu płatności poświadczenie <code>oqlos.entitlement/v1</code> będzie dostępne do pobrania w portalu klienta.</p>
    <div class="actions">
      <a href="/?order={$orderId}" style="color:#0284c7;text-decoration:none">&larr; Powrót do user.oqlos.com</a>
      <button class="btn" type="button" onclick="window.print()">Drukuj / Zapisz PDF</button>
    </div>
  </div>
</body>
</html>
HTML;
    }
}
