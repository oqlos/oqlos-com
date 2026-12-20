# Dokumentacja `oqlos/oqlos-com`

- [SSOT projektu (`ssot/project.ssot.json`)](../ssot/project.ssot.json) — deklaracja `wellmanifest/project-ssot`.
- [Manifest Plesk (`infra/deploy/oqlos-com.plesk-project.yaml`)](../infra/deploy/oqlos-com.plesk-project.yaml) — deklaracja `wellmanifest.plesk/project/v1` (`wellmanifest/plesk`).
- [Katalog produktów (`ssot/product-catalog.json`)](../ssot/product-catalog.json) — pakiety B2B `wellmanifest/product-lifecycle`.
- [Oferta SaaS / B2B (`ssot/saas-offer.json`)](../ssot/saas-offer.json) — kontrakt `wellmanifest/saas-lifecycle` (`membership-before-payment` z `https://user.oqlos.com`).
- [Polityka prawna (`ssot/legal-policy.json`)](../ssot/legal-policy.json) — metadane `wellmanifest/legal-lifecycle` (PL/EU/EEA).
- [Skrypt publikacji na Plesk (`deploy/publish-plesk.sh`)](../deploy/publish-plesk.sh) — wdrożenie na `/var/www/vhosts/oqlos.com`.
- [Operacje autonomiczne (`docs/AUTONOMOUS_OPERATIONS.md`)](AUTONOMOUS_OPERATIONS.md) — ciągłe zlecanie zadań przez `cotutorial-queue-loop`, `cotutorial watch`, `api.cotutorial.com` (`/a2a`, `/v1/runs`, `/mcp`) i `willman`.
- [Katalog błędów (`errors/README.md`)](../errors/README.md) — diagnostyka wdrożeń, uprawnień, DNS i TLS (`PLS-DNS-002`, `PLS-TLS-003`).

## Stan hostingu, DNS (Cloudflare przez Plesk) i TLS (2026-12-20)

- **DNS (`wellmanifest/plesk` Invariant 9 / R3):** strefą nadrzędną zarządza **strefa DNS w Plesku** (`oqlos.com`), a rozszerzenie **`cloudflaredns`** automatycznie synchronizuje rekordy do Cloudflare (`apollo.ns.cloudflare.com`, `rita.ns.cloudflare.com`). Rekordy `A` dla `oqlos.com` i `admin.oqlos.com` oraz `CNAME www.oqlos.com -> oqlos.com` wskazują na `217.160.250.222`.
- **Plesk vhost i TLS (`wellmanifest/plesk` R4):** `oqlos.com` (Domain ID `550`, użytkownik `oqlos.com_xnieydjbaw`, PHP `plesk-php83-fpm`) z certyfikatem Let's Encrypt (`DNS:oqlos.com`, `DNS:www.oqlos.com`, ważny do `2027-03-20`) oraz subdomena `admin.oqlos.com` z certyfikatem Let's Encrypt (`DNS:admin.oqlos.com`, ważny do `2027-03-20`, wystawiony przez `plesk bin extension --exec letsencrypt cli.php` / `sslit`).
- **Weryfikacja na żywo (`wellmanifest/plesk` R7):** `https://oqlos.com/` (`HTTP/2 200`, `dsllm.oqlos-page/2`), `/?op=healthz`, `/?op=config`, `/?op=openapi`, `/legal/*.html`, `/robots.txt`, `/sitemap.xml` oraz `https://admin.oqlos.com/` (`HTTP/2 200`, `/api.php?op=healthz`, PersonAuth OIDC `HTTP 200`).
- **Starsze repozytorium `oqlos/www`:** archiwalne prywatne repozytorium `WebOrg`; docelową witryną jest `oqlos/oqlos-com`.
