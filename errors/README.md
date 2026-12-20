# Katalog błędów (`oqlos/oqlos-com`)

| Kod | Objaw | Przyczyna | Rozwiązanie |
| --- | --- | --- | --- |
| `ERR-PLESK-OWNER-001` | nginx zwraca `403 Forbidden` po `rsync` | Pliki przesłane bez zachowania użytkownika subskrypcji Plesk | `deploy/publish-plesk.sh` używa `--no-owner --no-group` i ustawia `oqlos.com_xnieydjbaw:psacln` / `:psaserv` |
| `PLS-DNS-002` | Autorytatywne serwery `apollo`/`rita.ns.cloudflare.com` nie zwracają `217.160.250.222` | Strefa DNS w Plesku nie została zsynchronizowana przez moduł `cloudflaredns` | Poprawić rekord w strefie DNS Plesk (`oqlos.com`) i ponowić synchronizację `cloudflaredns` (nie edytować Cloudflare ręcznie bez wyjątku `PLS-021`) |
| `PLS-TLS-003` | Zamówienie Let's Encrypt / SSL It HTTP-01 odrzucone | Rekord A na obu serwerach autorytatywnych nie kieruje jeszcze na origin Plesk | Najpierw zweryfikować `dig @apollo.ns.cloudflare.com` i `@rita.ns.cloudflare.com`, potem wystawić certyfikat exact-SAN (`plesk ext sslit` / `letsencrypt cli.php`) |
| `ERR-DSL-HASH-003` | `409 Corrupted profile SHA-256 integrity checksum` | Ręczna edycja `oqlos-dsl-private/versions.json` bez aktualizacji sumy `sha` | Przywrócić poprzednią spójną wersję przez `admin.oqlos.com` lub `OqlosPageDsl::rollback()` |
| `ERR-LEGAL-LINK-004` | `404` pod `/legal/*.html` | Niepełna synchronizacja katalogu `site/legal/` | Publikować wyłącznie przez `make publish` |
| `ERR-ADMIN-AUTH-401` | `401 Wymagane logowanie administratora przez PersonAuth` | Brak sesji OIDC lub konto poza listą `allowed_emails` | Zalogować się na `admin.oqlos.com` kontem z `OqlosAuth::config()['allowed_emails']` |
