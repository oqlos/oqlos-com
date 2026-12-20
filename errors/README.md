# Katalog błędów (`oqlos/oqlos-com`)

| Kod | Objaw | Przyczyna | Rozwiązanie |
| --- | --- | --- | --- |
| `ERR-PLESK-OWNER-001` | nginx zwraca `403 Forbidden` po `rsync` | Pliki przesłane bez zachowania użytkownika subskrypcji Plesk | `deploy/publish-plesk.sh` używa `--no-owner --no-group` i ustawia `oqlos.com_xnieydjbaw:psacln` / `:psaserv` |
| `ERR-DNS-PARKING-002` | `oqlos.com` nie zwraca witryny Plesk / błąd TLS | Rekord A nadal wskazuje na parking Namecheap (`162.255.119.109`) zamiast `217.160.250.222` | Ustawić rekordy A `oqlos.com` i `www.oqlos.com` na `217.160.250.222`, a następnie wystawić certyfikat Let's Encrypt w Plesku |
| `ERR-DSL-HASH-003` | `409 Corrupted profile SHA-256 integrity checksum` | Ręczna edycja `oqlos-dsl-private/versions.json` bez aktualizacji sumy `sha` | Przywrócić poprzednią spójną wersję przez `OqlosPageDsl::rollback()` |
| `ERR-LEGAL-LINK-004` | `404` pod `/legal/*.html` | Niepełna synchronizacja katalogu `site/legal/` | Publikować wyłącznie przez `make publish` |
