# Katalog błędów (`oqlos/user`)

| Kod | Objaw | Przyczyna | Rozwiązanie |
| --- | --- | --- | --- |
| `ERR-USER-AUTH-401` | `401 Wymagane logowanie klienta przez PersonAuth` | Brak aktywnej sesji `oqlos_user_sid` | Przejść przez `/api.php?op=auth/login` na `personauth.com` |
| `ERR-USER-CSRF-403` | `403 Nieprawidłowy token CSRF` lub brak `X-Oqlos-User: 1` | Odświeżona sesja lub brak nagłówków CSRF w żądaniu POST | Odświeżyć stronę lub pobrać aktualny token z `/api.php?op=session` |
| `ERR-USER-PAY-503` | `503 Brak konfiguracji połączenia z portalem płatności` | Brak `merchant_secret` dla zewnętrznego `pay.oqlos.com` | Skorzystać z trybu B2B Proforma (`payment_mode=proforma`) lub skonfigurować `oqlos-user-private/user.config.php` |
| `ERR-USER-WEBHOOK-401` | `401/403` na `api.php?op=pay/webhook` | Błędny podpis HMAC lub przeterminowany znacznik `X-Oqlos-Pay-Timestamp` | Zweryfikować `merchant_secret` oraz synchronizację zegara NTP |
| `PLS-DNS-002` | Autorytatywne serwery `apollo`/`rita.ns.cloudflare.com` nie zwracają `217.160.250.222` | Strefa DNS w Plesku nie została zsynchronizowana przez moduł `cloudflaredns` | Poprawić rekord `user.oqlos.com` w strefie DNS Plesk (`oqlos.com`) i ponowić synchronizację `cloudflaredns` |
| `PLS-TLS-003` | Zamówienie Let's Encrypt / SSL It HTTP-01 odrzucone | Rekord A nie kieruje jeszcze na origin Plesk | Zweryfikować oba autorytatywne NS przed wystawieniem certyfikatu exact-SAN |
| `ERR-PLESK-OWNER-001` | `403 Forbidden` po `rsync` na Plesk | Niewłaściwy właściciel plików na vhoście | Publikować przez `make publish` (`oqlos.com_xnieydjbaw:psacln` / `:psaserv`) |
