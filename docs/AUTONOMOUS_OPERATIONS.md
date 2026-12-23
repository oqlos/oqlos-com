# Autonomiczna realizacja i delegowanie zadań dla OqlOS (`cotutorial`, `willman`, `planfile`, `subactor`)

Wszystkie usługi OqlOS (`oqlos.com`, `admin.oqlos.com`, `user.oqlos.com`, `pay.oqlos.com`) oraz centralny router NIP/VAT-UE (`api.prototypowanie.pl`) mogą być monitorowane i zlecane autonomicznie bez ręcznej ingerencji przez cztery aktywne kanały:

---

## 1. Lokalna pętla wielokolejkowa `cotutorial-queue-loop.service` (zalecana do zadań bieżących)

Systemd daemon `cotutorial-queue-loop.service` działa ciągle z 3 workerami (`interval=1s`, `intake-interval=30s`), obsługując nieograniczoną liczbę kolejek w bazie SQLite WAL `/home/tom/github/cotutorial/cotutorial/.subactor/recovery/cotutorial/queues-live.sqlite3` oraz katalog live-inbox.

### Sposób A — bezpośrednie zlecenie przez CLI (`cotutorial.queue_cli`)
```bash
PYTHONPATH=/home/tom/github/cotutorial/cotutorial/src \
/home/tom/github/cotutorial/cotutorial/.venv/bin/python -m cotutorial.queue_cli \
  --db /home/tom/github/cotutorial/cotutorial/.subactor/recovery/cotutorial/queues-live.sqlite3 \
  enqueue \
  --queue live:oqlos \
  --title "Weryfikacja live OqlOS + Plesk" \
  --kind shell \
  --priority 20 \
  --dedupe-key oqlos-check-$(date -u +%Y%m%d%H) \
  --payload '{"command":"make -C /home/tom/github/oqlos/user test","timeout":60}'
```

### Sposób B — wrzucenie pliku JSON/JSONL do `inbox/` (zero CLI, podnoszone co 30 s)
Zapisz plik `.json` do `/home/tom/github/cotutorial/cotutorial/.subactor/recovery/cotutorial/inbox/`:
```json
{
  "queue": "live:oqlos",
  "title": "Opis zadania",
  "kind": "shell",
  "priority": 25,
  "dedupe_key": "unikalny-klucz",
  "payload": {
    "command": "curl -4 -sf https://api.prototypowanie.pl/api.php?op=company/providers",
    "timeout": 60
  }
}
```
Obsługiwane typy (`kind`): `shell`, `tutorial`, `planfile_ticket`, `probe`, `noop`.

### Podgląd kolejki i wyników
```bash
PYTHONPATH=/home/tom/github/cotutorial/cotutorial/src \
/home/tom/github/cotutorial/cotutorial/.venv/bin/python -m cotutorial.queue_cli \
  --db /home/tom/github/cotutorial/cotutorial/.subactor/recovery/cotutorial/queues-live.sqlite3 \
  --json list --queue live:oqlos
```
Gotowy pakiet zadań wdrożeniowych uruchamia skrypt [`deploy/enqueue-autonomous-tasks.sh`](../deploy/enqueue-autonomous-tasks.sh).

---

## 2. Zdalne endpointy Cotutorial (`https://api.cotutorial.com`) + CLI

Aktywna produkcyjna brama API (`cotutorial 0.9.0`, OpenAPI 3.1.0):
- **`POST https://api.cotutorial.com/v1/watch/tick`** — zdalna sonda TLS/HTTP (`SSRF-safe`, tylko publiczne IPv4 po wygaśnięciu lokalnego TTL DNS na serwerze Plesk).
- **`cotutorial runs --browser-url <URL>` / `POST /v1/runs`** — uruchamia scenariusz Chromium CDP na żywym portalu (np. `https://user.oqlos.com/`) i zapisuje wynik w `https://api.cotutorial.com/v1/runs`.
- **`POST https://api.cotutorial.com/a2a`** — brama **A2A JSON-RPC 2.0** (`method: "message/send"`, obsługa NL PL/EN oraz `data: {"operation": "...", "arguments": {...}}`, np. `decide.route`).
- **`POST https://api.cotutorial.com/mcp`** — Streamable HTTP MCP JSON-RPC 2.0 (`tools/list`, `tools/call`: `cotutorial.watch`, `cotutorial.record`, itd.).
- **Lokalny CLI watch:** `cotutorial watch --once ... --save-portal` działa bezpośrednio z hosta (widzi świeże rekordy DNS `apollo.ns.cloudflare.com`/`rita.ns.cloudflare.com` zanim wygaśnie TTL na Plesku).

---

## 3. Ciągłe zegary kontrolne: `cotutorial-oqlos-watch.timer` (15 min) + `cotutorial-oqlos-autonomy.timer` (60 min)

### Watch 15-minutowy (`cotutorial-oqlos-watch.timer`)
- Skrypt: [`deploy/cotutorial-watch-oqlos.sh`](../deploy/cotutorial-watch-oqlos.sh)
- Jednostki systemd user: `cotutorial-oqlos-watch.timer` / `cotutorial-oqlos-watch.service`
- Logi UriBus: `.subactor/recovery/cotutorial-oqlos-watch.jsonl` (gitignored).
- Przy wykryciu alertu (`triggers_fired > 0`) skrypt automatycznie wrzuca zdeduplikowane zadanie naprawczo-diagnostyczne do kolejki `live:oqlos` (`oqlos-watch-alert-<YYYYMMDDHH>`), obejmujące `oqlos-com`, `user`, `api.prototypowanie.pl` oraz weryfikację `pay.oqlos.com` (`healthz -> 200` + brama `GET / -> 401` z nagłówkami `Content-Security-Policy` i `Strict-Transport-Security`).

### Godzinowy cykl autonomiczny (`cotutorial-oqlos-autonomy.timer`)
- Skrypt: [`deploy/cotutorial-autonomy-cycle.sh`](../deploy/cotutorial-autonomy-cycle.sh)
- Jednostki systemd user: `cotutorial-oqlos-autonomy.timer` / `cotutorial-oqlos-autonomy.service`
- Co godzinę wykonuje pełny cykl wielokanałowy:
  1. Higiena kolejki `live:oqlos` (`cotutorial.queue_cli recover` + `prune --older-than-seconds 604800 --max-keep 500`).
  2. Zlecenie godzinowego pakietu przez `CLI` i `inbox/` ([`deploy/enqueue-autonomous-tasks.sh`](../deploy/enqueue-autonomous-tasks.sh)).
  3. Zdalny impuls `POST https://api.cotutorial.com/v1/watch/tick` dla pełnego zestawu 10 sensorów (`tls_targets`: 5 hostów TLS + `http_targets`: 5 endpointów HTTPS `oqlos.com`, `admin.oqlos.com`, `user.oqlos.com`, `pay.oqlos.com`, `api.prototypowanie.pl`); przy alercie automatyczne zlecenie zadania naprawczego `oqlos-remote-watch-alert-<YYYYMMDDHH>` do kolejki `live:oqlos`.
  4. Sonda MCP `POST https://api.cotutorial.com/mcp` (`tools/list`).
  5. Zlecenie `willman://operation/fleet_diagnose/v1` równolegle dla repozytoriów `/home/tom/github/oqlos/oqlos-com` i `/home/tom/github/oqlos/user` na lokalnym hubie `http://127.0.0.1:8780` (`--enqueue-only`, nieblokujące gdy hub jest niedostępny).
  6. Raz dziennie (w UTC) test przeglądarkowy `cotutorial runs --browser-url https://user.oqlos.com/`.
  7. Zapis zbiorczego pokwitowania w `.subactor/recovery/autonomy-cycle-status.json`.

### Zunifikowany przepływ checkoutu (`user.oqlos.com -> api.prototypowanie.pl -> pay.oqlos.com`)
- Zamówienie online utworzone w `user.oqlos.com` (`PayClient::createSession()`) podpisuje żądanie `POST https://api.prototypowanie.pl/api.php?op=intents/create` kanałem HMAC `user-oqlos-com` i przekierowuje klienta na `https://pay.oqlos.com/?intent=rpay_...&order=ord_...&plan=...`, gdzie kanał prezentuje przekazaną intencję i dobiera plan.

---

## 4. `willman` Hub (`127.0.0.1:8780`) oraz flota `heyasa` / `subactor-coding-agent`

- **Ad-hoc przez Willman coordinator:**
  ```bash
  /home/tom/github/heyasa/willman/.venv/bin/python -m willman.cli \
    --hub http://127.0.0.1:8780 submit "Zweryfikuj user.oqlos.com i pay.oqlos.com" --enqueue-only
  ```
- **Zapis do autonomicznej floty ticketów (`heyasa.service` / `subactor-coding-agent.timer`):**
  Lista `HEYASA_AUTONOMY_GITHUB_REPOS` w `/home/tom/.config/subactor/heyasa-autonomy-fleet.env` obejmuje teraz pełny stos OqlOS i Prototypowanie (`oqlos/oqlos`, `oqlos/connect-scenario`, `oqlos/oqlos-com`, `oqlos/user`, `oqlos/pay-oqlos-com`, `oqlos/dsllm`, `oqlos/oql-scenario`, `oqlos/backend-shared-py`, `oqlos/ts-utils`, `prototypowanie/api-prototypowanie-pl`).

---

## 5. Długofalowa pętla 4-silnikowa (`Cotutorial` + `Subactor` + `Willman` + `Koru`)

Dla wielogodzinnej realizacji zaległych i przyszłych zadań bez udziału człowieka działają cztery zsynchronizowane warstwy (z zachowaniem limitów hostguard i odizolowanego scalania przez niezależnego Validatora):

1. **Cotutorial (`cotutorial-queue-loop.service`, `cotutorial-oqlos-watch.timer` 15 min, `cotutorial-oqlos-autonomy.timer` 60 min):**
   - Weryfikacja 10 sensorów HTTP/TLS (`api.cotutorial.com/v1/watch/tick`), kolejka `live:oqlos`, sonda MCP (`api.cotutorial.com/mcp`), dzienny test przeglądarkowy CDP na `user.oqlos.com` oraz **auto-odnawianie 24-godzinnej kampanii Willman+Subactor** (`willman-oqlos-campaign.id`) z kontrolą wolnych slotów budżetu hosta (`available >= 2 -> workers 2`, `available == 1 -> workers 1`).
2. **Subactor + Heyasa (`heyasa.service`, `subactor-coding-agent.timer`, `subactor-repository-admission.service`):**
   - Stała kampania `/projects start /home/tom/github/oqlos/* --workers 2 --max-tickets 100 --minutes 1440 --publication merge` realizująca zaległe zgłoszenia GitHub/Planfile (w tym oznaczone etykietą `subactor:autonomy`, m.in. `oqlos/ts-utils#1`, `oqlos/oqlos`, `oqlos/connect-scenario`, `oqlos/oql-scenario`, `oqlos/backend-shared-py`) oraz nowe tickety z lokalnych kolejek.
3. **Koru (`koru-lane-oqlos-web.service`):**
   - Dedykowana, odizolowana gniazdem (`KORU_AUTOPILOT_SOCKET=/run/user/1000/koru-autopilot-oqlos-web.sock`, `--agent-lane none`) i dławiona zasobowo (`CPUQuota=35%`, `Nice=15`, `IOWeight=10`) linia wykonawcza na przypiętym runtime Koru + SubLLM (`SUBLLM_POLICY_FILE=/home/tom/.config/subactor/coding-agent-subllm-oqllm-zai-20261218.toml`, `SUBLLM_PROVIDER_ORDER=oqllm,zai` przez lokalne proxy `oqllm-proxy :11437` z zapasowym `zai`), przetwarzająca lokalne tickety `.planfile/` z `max_attempts: 4` i `retain_terminal_days: 7` oraz weryfikacją `make test`.
4. **Willman (`willman-hub.service` + `willman-oqlos-stimulate.timer` co 45 min):**
   - Skrypt [`deploy/willman-oqlos-stimulate.sh`](../deploy/willman-oqlos-stimulate.sh) wykonuje `willman stimulate` na `/home/tom/github/oqlos` oraz (przy `5-min load < 40`) jedną ograniczoną iterację przypiętego `koru --queue --max-iterations 1` z polityką `coding-agent-subllm-oqllm-zai-20261218.toml` (`oqllm,zai`) na pierwszym czystym repozytorium (`user`, `pay-oqlos-com`), zapisując pokwitowanie atomowo w `.subactor/recovery/willman-stimulate-last.json`.

### Droga poprawek Koru do strony
- `oqlos-com`: [`deploy/koru-oqlos-auto-promote.sh`](../deploy/koru-oqlos-auto-promote.sh) otwiera PR dla Validatora, po jednym naraz. Nie wysyła niczego do `main` i nie publikuje strony. Po scaleniu usuwa scalony worktree, a publikację uruchamia operator (`make publish`).
- `user` i `pay-oqlos-com`: ten sam skrypt nadal wysyła poprawki prosto do `main` i publikuje je.
- Wynik ostatniego przebiegu: `.subactor/recovery/auto-promote-status.json`.
