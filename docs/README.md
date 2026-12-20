# Dokumentacja `oqlos/oqlos-com`

- [SSOT projektu (`ssot/project.ssot.json`)](../ssot/project.ssot.json) — deklaracja `wellmanifest/project-ssot`.
- [Skrypt publikacji na Plesk (`deploy/publish-plesk.sh`)](../deploy/publish-plesk.sh) — wdrożenie na `/var/www/vhosts/oqlos.com`.
- [Katalog błędów (`errors/README.md`)](../errors/README.md) — diagnostyka wdrożeń, uprawnień i DNS.

## Stan hostingu i DNS (2026-12-20)

- **Plesk vhost:** `oqlos.com` (Domain ID `550`, IP `217.160.250.222`, użytkownik `oqlos.com_xnieydjbaw`) zawiera obecnie domyślną stronę zaślepkę Pleska oraz brak aktywnego certyfikatu TLS.
- **Publiczny DNS:** `oqlos.com` wskazuje na parking Namecheap (`162.255.119.109`), a `www.oqlos.com` to CNAME na `parkingpage.namecheap.com`. Przed uruchomieniem `make publish` rekordy DNS należy skierować na `217.160.250.222` i wystawić certyfikat Let's Encrypt na Plesku.
- **Starsze repozytorium `oqlos/www`:** prywatne repozytorium z generatorem `WebOrg` i `CNAME: www.oqlos.com` (GitHub Pages nieaktywne — 404).
