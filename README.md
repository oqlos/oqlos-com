# oqlos/oqlos-com

Oficjalna strona WWW (**[oqlos.com](https://oqlos.com)**), katalog oferty B2B OqlOS/DSLLM oraz panel administratora NL → DSL (**[admin.oqlos.com](https://admin.oqlos.com)** chroniony przez **PersonAuth**).

## Architektura (`NL -> DSL -> HTML` + SSOT B2B)

- [app/lib/OqlosPageDsl.php](app/lib/OqlosPageDsl.php) — walidowany silnik profilu strony i oferty `dsllm.oqlos-page/2`, deterministyczny parser poleceń NL → DSL, wersjonowanie atomowe z sumami SHA-256, optymistycznym blokowaniem (`409`) i rollbackiem.
- [app/lib/OqlosRenderer.php](app/lib/OqlosRenderer.php) — deterministyczny renderer HTML5 z escapowaniem XSS (`htmlspecialchars`), kartami oferty B2B oraz obsługą motywów (`dark`, `light`, `compact`).
- [app/lib/OqlosAuth.php](app/lib/OqlosAuth.php) — logowanie administratora do `admin.oqlos.com` przez `personauth.com` (OIDC + PKCE S256, klient `admin-oqlos-com`).
- [app/public/index.php](app/public/index.php) — kontroler frontowy `oqlos.com` (`/` renderuje HTML, `/?op=config` zwraca aktywny DSL JSON, `/?op=openapi` zwraca OpenAPI 3.1.0, `/?op=healthz` status zdrowia).
- [app/admin/](app/admin/) — panel Studio NL → DSL na `admin.oqlos.com` z podglądem na żywo w `<iframe>` i historią wersji.
- [app/api/index.php](app/api/index.php) — `api.oqlos.com`: konfiguracje, dane i logi urządzeń. Urządzenie z uprawnieniem `configs.read` czyta tylko przestrzenie, które administrator przypisze mu w panelu (**Urządzenia i uprawnienia** → **Konfiguracje**). Token odczytu logów nie daje dostępu do rejestru urządzeń.
- [ssot/](ssot/) — kanoniczna deklaracja `project.ssot.json`, `product-catalog.json`, `saas-offer.json` i `legal-policy.json`.
- [site/legal/](site/legal/) — strony prawne (`privacy.html`, `terms.html`, `sla.html`, `dpa.html`).
- [deploy/publish-plesk.sh](deploy/publish-plesk.sh) — wdrożenie `rsync` + `ssh` na vhost Plesk `oqlos.com` i `admin.oqlos.com`.
  Przed zmianą skrypt kopiuje obecny kod do `oqlos-dsl-private/code-backups/` (bez konfiguracji, logów i tokenów). Gdy publikacja się nie uda, przywraca go i wypisuje `PUBLISH-ROLLBACK-OK` albo `PUBLISH-ROLLBACK-FAILED` ze ścieżką kopii. Zostaje pięć ostatnich kopii.

> **Panel klienta (`user.oqlos.com`):** Realizacja zamówień B2B, wyliczanie VAT, proforma i wydawanie podpisanych uprawnień `oqlos.entitlement/v1` znajduje się w repozytorium [`oqlos/user`](https://github.com/oqlos/user).

## Uruchomienie lokalne i testy

```bash
make validate   # walidacja ssot/*.json oraz składni PHP
make test       # testy DSL v2, sum SHA-256, ochrony XSS, admin API i endpointów HTTP
make serve      # lokalny serwer podglądu http://127.0.0.1:8090
make publish    # publikacja na Plesk vhost oqlos.com + admin.oqlos.com
```

## Dokumentacja i standardy

- [Spis dokumentacji (`docs/README.md`)](docs/README.md)
- [Katalog błędów (`errors/README.md`)](errors/README.md)
- [SSOT projektu (`ssot/project.ssot.json`)](ssot/project.ssot.json)
- [Wytyczne dla agentów (`AGENTS.md`)](AGENTS.md)
