# oqlos/oqlos-com

Oficjalna strona WWW (**[oqlos.com](https://oqlos.com)**) oraz portal ekosystemu **OqlOS / OQL / DSLLM**.

## Architektura (`NL -> DSL -> HTML`)

- [app/lib/OqlosPageDsl.php](app/lib/OqlosPageDsl.php) — walidowany silnik profilu strony `dsllm.oqlos-page/1`, deterministyczny parser poleceń NL → DSL, wersjonowanie atomowe z sumami SHA-256, optymistycznym blokowaniem (`409`) i rollbackiem.
- [app/lib/OqlosRenderer.php](app/lib/OqlosRenderer.php) — deterministyczny renderer HTML5 z escapowaniem XSS (`htmlspecialchars`) i obsługą motywów (`dark`, `light`, `compact`).
- [app/public/index.php](app/public/index.php) — kontroler frontowy (`/` renderuje HTML, `/?op=config` zwraca aktywny DSL JSON, `/?op=openapi` zwraca OpenAPI 3.1.0, `/?op=healthz` status zdrowia).
- [site/legal/](site/legal/) — strony prawne (`privacy.html`, `terms.html`, `sla.html`, `dpa.html`).
- [deploy/publish-plesk.sh](deploy/publish-plesk.sh) — wdrożenie `rsync` + `ssh` na vhost Plesk `oqlos.com`.

> **Relacja do starszego repozytorium `oqlos/www`:** Prywatne repozytorium `oqlos/www` zawiera ogólny generator listy repozytoriów (`WebOrg`) z `CNAME: www.oqlos.com` i nieobsłużonym GitHub Pages. `oqlos/oqlos-com` jest dedykowaną, publiczną witryną produktową dla docelowej domeny `oqlos.com` na Plesk.

## Uruchomienie lokalne i testy

```bash
make validate   # walidacja ssot/project.ssot.json oraz składni PHP
make test       # testy DSL, sum SHA-256, ochrony XSS oraz endpointów HTTP
make serve      # lokalny serwer podglądu http://127.0.0.1:8090
make publish    # publikacja na Plesk vhost oqlos.com (po ustawieniu DNS i TLS)
```

## Dokumentacja i standardy

- [Spis dokumentacji (`docs/README.md`)](docs/README.md)
- [Katalog błędów (`errors/README.md`)](errors/README.md)
- [SSOT projektu (`ssot/project.ssot.json`)](ssot/project.ssot.json)
- [Wytyczne dla agentów (`AGENTS.md`)](AGENTS.md)
