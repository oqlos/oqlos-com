# Katalog błędów (`oqlos/oqlos-com`)

| Kod | Objaw | Przyczyna | Rozwiązanie |
| --- | --- | --- | --- |
| `ERR-PLESK-OWNER-001` | nginx zwraca `403 Forbidden` po `rsync` | Pliki przesłane bez zachowania użytkownika subskrypcji Plesk | `deploy/publish-plesk.sh` używa `--no-owner --no-group` i ustawia `oqlos.com_xnieydjbaw:psacln` / `:psaserv` |
| `ERR-DNS-PARKING-002` | `oqlos.com` lub `admin.oqlos.com` nie wskazuje na `217.160.250.222` | Brak lub nieaktualny rekord A w Cloudflare DNS | Ustawić rekord A na `217.160.250.222` w Cloudflare i wystawić certyfikat Let's Encrypt w Plesku |
| `ERR-DSL-HASH-003` | `409 Corrupted profile SHA-256 integrity checksum` | Ręczna edycja `oqlos-dsl-private/versions.json` bez aktualizacji sumy `sha` | Przywrócić poprzednią spójną wersję przez `admin.oqlos.com` lub `OqlosPageDsl::rollback()` |
| `ERR-LEGAL-LINK-004` | `404` pod `/legal/*.html` | Niepełna synchronizacja katalogu `site/legal/` | Publikować wyłącznie przez `make publish` |
| `ERR-ADMIN-AUTH-401` | `401 Wymagane logowanie administratora przez PersonAuth` | Brak sesji OIDC lub konto poza listą `allowed_emails` | Zalogować się na `admin.oqlos.com` kontem z `OqlosAuth::config()['allowed_emails']` |
