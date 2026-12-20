# oqlos/user (`https://user.oqlos.com/`)

Panel klienta OqlOS (`user.oqlos.com`): bezhasłowe logowanie **PersonAuth** OIDC + PKCE S256 (`user-oqlos-com`), synchronizacja oferty na żywo z `oqlos.com`, kalkulator VAT B2B, zamówienia z proformą B2B lub opcjonalnym przekierowaniem do `pay.oqlos.com` oraz wydawanie podpisanych poświadczeń wdrożeniowych `oqlos.entitlement/v1`.

## Funkcje

- **Membership-before-payment** (`wellmanifest/saas-lifecycle`): dowolny zweryfikowany użytkownik PersonAuth może złożyć zamówienie lub wygenerować proformę B2B.
- **Live catalog sync:** pobiera pakiety i ceny bezpośrednio z `versions.json` (lub `https://oqlos.com/?op=config`).
- **Kalkulator VAT B2B:** PL 23%, VAT-UE 0% Reverse Charge, eksport poza UE 0%.
- **Tryb B2B Proforma + mostek `pay.oqlos.com`:** automatyczne numery proform `OQL-YYYYMM-*`, obsługa webhooków HMAC-SHA256 i generowanie podpisanego `oqlos.entitlement/v1`.

## Testy i wdrożenie

```bash
make validate   # walidacja ssot/project.ssot.json oraz składni PHP
make test       # testy jednostkowe i HTTP (VAT, proforma, HMAC webhook, entitlement)
make publish    # deploy rsync + PHP 8.3 lint + weryfikacja PersonAuth i HTTPS
```

## Dokumentacja i standardy

- [Spis dokumentacji (`docs/README.md`)](docs/README.md)
- [Katalog błędów (`errors/README.md`)](errors/README.md)
- [SSOT projektu (`ssot/project.ssot.json`)](ssot/project.ssot.json)
- [Wytyczne dla agentów (`AGENTS.md`)](AGENTS.md)
