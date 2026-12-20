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
  list --queue live:oqlos --json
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

## 3. Ciągły zegar kontrolny `cotutorial-oqlos-watch.timer` (co 15 min)

- Skrypt: [`deploy/cotutorial-watch-oqlos.sh`](../deploy/cotutorial-watch-oqlos.sh)
- Jednostki systemd user: `cotutorial-oqlos-watch.timer` / `cotutorial-oqlos-watch.service`
- Logi UriBus: `.subactor/recovery/cotutorial-oqlos-watch.jsonl` (gitignored).
- Przy wykryciu alertu (`triggers_fired > 0`) skrypt automatycznie wrzuca zdeduplikowane zadanie naprawczo-diagnostyczne do kolejki `live:oqlos` (`oqlos-watch-alert-<YYYYMMDDHH>`).

---

## 4. `willman` Hub (`127.0.0.1:8780`) oraz flota `heyasa` / `subactor-coding-agent`

- **Ad-hoc przez Willman coordinator:**
  ```bash
  /home/tom/github/heyasa/willman/.venv/bin/python -m willman.cli \
    --hub http://127.0.0.1:8780 submit "Zweryfikuj user.oqlos.com i pay.oqlos.com" --enqueue-only
  ```
- **Zapis do autonomicznej floty ticketów (`heyasa.service` / `subactor-coding-agent.timer`):**
  Obecnie lista `HEYASA_AUTONOMY_GITHUB_REPOS` w `/home/tom/.config/subactor/heyasa-autonomy-fleet.env` obejmuje `oqlos/oqlos` i `oqlos/connect-scenario`. Aby włączyć autonomiczne tickety GitHub/Planfile również dla portali webowych, należy (za zgodą operatora) dopisać:
  `oqlos/oqlos-com,oqlos/user,oqlos/pay,oqlos/dsllm,prototypowanie/api-prototypowanie-pl`.
