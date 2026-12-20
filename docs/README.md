# Dokumentacja `oqlos/user`

- [README](../README.md) — architektura panelu klienta `user.oqlos.com`.
- [Manifest Plesk (`infra/deploy/oqlos-user.plesk-project.yaml`)](../infra/deploy/oqlos-user.plesk-project.yaml) — deklaracja `wellmanifest.plesk/project/v1` (`wellmanifest/plesk`).
- [Katalog błędów](../errors/README.md) — obsługa błędów PersonAuth, CSRF, płatności, DNS i TLS (`PLS-DNS-002`, `PLS-TLS-003`).
- [SSOT projektu](../ssot/project.ssot.json) — manifest `wellmanifest.project-ssot/v1`.

## Stan hostingu, DNS (Cloudflare przez Plesk) i TLS (2026-12-20)

- **DNS (`wellmanifest/plesk` Invariant 9 / R3):** strefa DNS w Plesku (`oqlos.com`) utrzymuje rekord `A user.oqlos.com -> 217.160.250.222`, automatycznie synchronizowany przez moduł `cloudflaredns` do `apollo.ns.cloudflare.com` i `rita.ns.cloudflare.com`.
- **Plesk vhost i TLS (`wellmanifest/plesk` R4):** subdomena `user.oqlos.com` (`plesk-php83-fpm`, użytkownik `oqlos.com_xnieydjbaw`) z certyfikatem Let's Encrypt (`DNS:user.oqlos.com`, ważny do `2027-03-20`).
- **Weryfikacja na żywo:** `https://user.oqlos.com/` (`HTTP/2 200`), `/api.php?op=healthz`, `/api.php?op=catalog`, `/api.php?op=orders` (`401` bez sesji) oraz `/api.php?op=auth/login` &rarr; `personauth.com` (`HTTP 200`).
