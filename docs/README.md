# Dokumentacja `oqlos/oqlos-com`

- [SSOT projektu (`ssot/project.ssot.json`)](../ssot/project.ssot.json) — deklaracja `wellmanifest/project-ssot`.
- [Katalog produktów (`ssot/product-catalog.json`)](../ssot/product-catalog.json) — pakiety B2B `wellmanifest/product-lifecycle`.
- [Oferta SaaS / B2B (`ssot/saas-offer.json`)](../ssot/saas-offer.json) — kontrakt `wellmanifest/saas-lifecycle` (`membership-before-payment` z `https://user.oqlos.com`).
- [Polityka prawna (`ssot/legal-policy.json`)](../ssot/legal-policy.json) — metadane `wellmanifest/legal-lifecycle` (PL/EU/EEA).
- [Skrypt publikacji na Plesk (`deploy/publish-plesk.sh`)](../deploy/publish-plesk.sh) — wdrożenie na `/var/www/vhosts/oqlos.com`.
- [Katalog błędów (`errors/README.md`)](../errors/README.md) — diagnostyka wdrożeń, uprawnień i DNS.

## Stan hostingu i DNS (2026-12-20)

- **Plesk vhost:** `oqlos.com` (Domain ID `550`, IP `217.160.250.222`, użytkownik `oqlos.com_xnieydjbaw`), aktywny certyfikat **Let's Encrypt** (`DNS:oqlos.com`, `DNS:www.oqlos.com`, ważny do `2027-03-20`), PHP 8.3.38 + nginx, oraz subdomena `admin.oqlos.com`.
- **Publiczny DNS (Cloudflare):** autorytatywne serwery `apollo.ns.cloudflare.com` / `rita.ns.cloudflare.com`; rekord `A oqlos.com -> 217.160.250.222`, `CNAME www.oqlos.com -> oqlos.com` (przekierowanie `HTTP/2 301 -> https://oqlos.com/`), `MX -> 10 mail.oqlos.com.`.
- **Weryfikacja na żywo:** `/` (`HTTP/2 200`), `/?op=healthz`, `/?op=config`, `/?op=openapi`, `/legal/{privacy,terms,sla,dpa}.html`, `/robots.txt`, `/sitemap.xml`.
- **Starsze repozytorium `oqlos/www`:** prywatne repozytorium `WebOrg` z nieaktywnym GitHub Pages (404); docelową witryną jest `oqlos/oqlos-com`.
