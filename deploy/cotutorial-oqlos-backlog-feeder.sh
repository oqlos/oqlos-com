#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
COTUTORIAL_ROOT="/home/tom/github/cotutorial/cotutorial"
COTUTORIAL_PY="${COTUTORIAL_ROOT}/.venv/bin/python"
QUEUE_DB="${COTUTORIAL_QUEUE_DB:-${COTUTORIAL_ROOT}/.subactor/recovery/cotutorial/queues-live.sqlite3}"
WAVES_FILE="${ROOT_DIR}/deploy/oqlos-backlog-waves.json"
RECOVERY_DIR="${ROOT_DIR}/.subactor/recovery"
STATUS_FILE="${RECOVERY_DIR}/backlog-feeder-status.json"
HOUR_TAG="$(date -u +%Y%m%d%H)"
NOW_UTC="$(date -u +%Y-%m-%dT%H:%M:%SZ)"

mkdir -p "${RECOVERY_DIR}"

echo "=== 1. Recover expired leases in Cotutorial queues ==="
PYTHONPATH="${COTUTORIAL_ROOT}/src" "${COTUTORIAL_PY}" -m cotutorial.queue_cli \
  --db "${QUEUE_DB}" --json recover >/dev/null || true

echo "=== 2. Seed Wave 2/3 Planfile backlog across oqlos-com, user, and pay-oqlos-com ==="
SEED_OUT="$(python3 - "${WAVES_FILE}" "${NOW_UTC}" <<'PYEOF'
import json
import os
import sys
import yaml
from pathlib import Path

waves_file, now_utc = sys.argv[1:3]
waves_doc = json.loads(Path(waves_file).read_text(encoding="utf-8"))
waves = waves_doc.get("waves") or []

by_repo = {}
for entry in waves:
    repo = str(entry.get("repo") or "").strip()
    if repo:
        by_repo.setdefault(repo, []).extend(entry.get("tickets") or [])

summary = {}
for repo, defs in by_repo.items():
    p = Path(repo) / ".planfile/sprints/current.yaml"
    if not p.exists():
        summary[repo] = {"status": "missing_planfile", "added": []}
        continue
    doc = yaml.safe_load(p.read_text(encoding="utf-8")) or {}
    sprint = doc.setdefault("sprint", {})
    sprint.setdefault("id", "sprint-001")
    sprint.setdefault("name", "Sprint 1")
    sprint.setdefault("status", "active")
    tickets = sprint.setdefault("tickets", {})
    if any(isinstance(t, dict) and str(t.get("status") or "").lower() == "in_progress" for t in tickets.values()):
        summary[repo] = {"open_count": 0, "added": [], "skipped": "ticket_in_progress"}
        continue
    open_count = sum(
        1 for t in tickets.values()
        if isinstance(t, dict)
        and str(t.get("status") or "").lower() not in ("done", "blocked", "cancelled")
        and str(((t.get("execution") or {}).get("queue")) or "default").lower() == "default"
        and bool(t.get("executor"))
    )
    added = []
    if open_count < 2:
        for td in defs:
            tid = str(td["id"])
            if tid in tickets:
                continue
            tickets[tid] = {
                "id": tid,
                "sprint": "current",
                "name": td["title"],
                "title": td["title"],
                "priority": td.get("priority", "normal"),
                "status": "open",
                "created_at": now_utc,
                "updated_at": now_utc,
                "description": td["description"],
                "acceptance_criteria": td.get("acceptance_criteria", []),
                "files": td.get("files", []),
                "executor": {"kind": "llm", "mode": "automatic"},
                "execution": {
                    "assigned_to": None,
                    "attempt": 0,
                    "finished_at": None,
                    "last_error": None,
                    "lease_expires_at": None,
                    "max_attempts": 4,
                    "queue": "default",
                    "started_at": None,
                    "state": "ready",
                },
                "inputs": {
                    "expect_files_changed": True,
                    "include_project_context": True,
                    "max_verify_retries": 1,
                    "patch_mode": True,
                    "promotion_mode": "branch",
                    "verify_command": td.get("verify_command", "make test"),
                },
            }
            added.append(tid)
            open_count += 1
            if open_count >= 2:
                break
    if added:
        tmp = p.with_name(f"current.yaml.tmp.{os.getpid()}")
        tmp.write_text(yaml.safe_dump(doc, sort_keys=False, allow_unicode=True), encoding="utf-8")
        os.replace(tmp, p)
    summary[repo] = {"open_count": open_count, "added": added}

print(json.dumps(summary, ensure_ascii=False))
PYEOF
)"

echo "=== 3. Enqueue hourly Cotutorial live:oqlos verification checks ==="
WEB_PAYLOAD="$(python3 -c 'import json; print(json.dumps({"command":"curl -4 --max-time 10 -sf https://oqlos.com/llms.txt | grep -q user.oqlos.com && curl -4 --max-time 10 -sf https://oqlos.com/.well-known/security.txt | grep -q security@oqlos.com && curl -4 --max-time 10 -sf https://oqlos.com/?op=packages | grep -q oqlos-hardware-rig && curl -4 --max-time 10 -sf https://oqlos.com/?op=languages | grep -q oqlos-languages-v1 && curl -4 --max-time 10 -sf https://api.oqlos.com/healthz | grep -q api.oqlos.com && curl -4 --max-time 10 -sf https://oqlos.com/?op=openapi | grep -q x-oqlos-services && curl -4 --max-time 10 -sf https://user.oqlos.com/api.php?op=openapi | grep -q orders/export.csv && curl -4 --max-time 10 -sf https://pay.oqlos.com/api.php?op=openapi | grep -q personauth-oidc-required && curl -4 --max-time 10 -sf https://oqlos.com/?op=summary | grep -q oqlos.com && curl -4 --max-time 10 -sf https://oqlos.com/?op=sitemap | grep -q \"<urlset\" && curl -4 --max-time 10 -sf https://user.oqlos.com/api.php?op=security | grep -q security@oqlos.com && make -C /home/tom/github/oqlos/oqlos-com test && make -C /home/tom/github/oqlos/user test && make -C /home/tom/github/oqlos/pay-oqlos-com test","timeout":180}))')"
PYTHONPATH="${COTUTORIAL_ROOT}/src" "${COTUTORIAL_PY}" -m cotutorial.queue_cli \
  --db "${QUEUE_DB}" --json enqueue \
  --queue "live:oqlos" \
  --title "Verify oqlos-com, user, and pay-oqlos-com tests + /llms.txt + ?op=packages + OpenAPI services" \
  --kind "shell" \
  --priority 25 \
  --max-attempts 3 \
  --dedupe-key "oqlos-web-wave-verify-${HOUR_TAG}" \
  --payload "${WEB_PAYLOAD}" >/dev/null

echo "=== 4. Persist backlog-feeder-status.json ==="
python3 - "${STATUS_FILE}" "${NOW_UTC}" "${SEED_OUT}" <<'PYEOF'
import json
import os
import subprocess
import sys

status_file, now_utc, seed_raw = sys.argv[1:4]
promoted = {}
for repo in [
    "/home/tom/github/oqlos/oqlos-com",
    "/home/tom/github/oqlos/user",
    "/home/tom/github/oqlos/pay-oqlos-com",
]:
    res = subprocess.run(["git", "-C", repo, "worktree", "list", "--porcelain"], capture_output=True, text=True)
    wts = []
    if res.returncode == 0:
        cur_wt = {}
        for line in res.stdout.splitlines():
            if line.startswith("worktree "):
                if cur_wt:
                    wts.append(cur_wt)
                cur_wt = {"path": line[9:].strip()}
            elif line.startswith("HEAD "):
                cur_wt["head"] = line[5:].strip()[:12]
            elif line.startswith("branch "):
                cur_wt["branch"] = line[7:].strip().removeprefix("refs/heads/")
        if cur_wt:
            wts.append(cur_wt)
    promoted[repo] = [w for w in wts if "/.worktrees/" in w.get("path", "")]

payload = {
    "ran_at_utc": now_utc,
    "seed_wave": json.loads(seed_raw),
    "promoted_worktrees": promoted,
    "live_oqlos_enqueued": True,
}
tmp = f"{status_file}.tmp.{os.getpid()}"
with open(tmp, "w", encoding="utf-8") as fh:
    json.dump(payload, fh, indent=2, ensure_ascii=False)
    fh.write("\n")
os.replace(tmp, status_file)
print(json.dumps(payload, indent=2, ensure_ascii=False))
PYEOF

echo "=== 5. Wake koru-lane-oqlos-web.service when new oqlos-com tickets were seeded and idle ==="
SHOULD_WAKE="$(python3 - "${SEED_OUT}" "${ROOT_DIR}/.planfile/sprints/current.yaml" <<'PYEOF' 2>/dev/null || echo false
import json
import sys
import yaml

seed = json.loads(sys.argv[1])
added = (seed.get("/home/tom/github/oqlos/oqlos-com") or {}).get("added") or []
if not added:
    print("false")
    raise SystemExit(0)
doc = yaml.safe_load(open(sys.argv[2], encoding="utf-8")) or {}
tickets = (doc.get("sprint") or {}).get("tickets") or {}
in_prog = any(isinstance(t, dict) and str(t.get("status") or "").lower() == "in_progress" for t in tickets.values())
print("false" if in_prog else "true")
PYEOF
)"
if [ "${SHOULD_WAKE}" = "true" ]; then
  systemctl --user restart koru-lane-oqlos-web.service || true
fi
