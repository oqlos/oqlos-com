#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
COTUTORIAL_ROOT="/home/tom/github/cotutorial/cotutorial"
COTUTORIAL_PY="${COTUTORIAL_ROOT}/.venv/bin/python"
COTUTORIAL_BIN="/home/tom/.local/bin/cotutorial"
QUEUE_DB="${COTUTORIAL_QUEUE_DB:-${COTUTORIAL_ROOT}/.subactor/recovery/cotutorial/queues-live.sqlite3}"
WILLMAN_PY="/home/tom/github/heyasa/willman/.venv/bin/python"
WILLMAN_HUB="${WILLMAN_HUB_URL:-http://127.0.0.1:8780}"
RECOVERY_DIR="${ROOT_DIR}/.subactor/recovery"
STATUS_FILE="${RECOVERY_DIR}/autonomy-cycle-status.json"
BROWSER_STAMP_FILE="${RECOVERY_DIR}/last-browser-run-date"
TODAY_UTC="$(date -u +%Y-%m-%d)"
NOW_UTC="$(date -u +%Y-%m-%dT%H:%M:%SZ)"

mkdir -p "${RECOVERY_DIR}"

echo "=== 1. Queue housekeeping (recover stale running leases + prune old completed tasks) ==="
PYTHONPATH="${COTUTORIAL_ROOT}/src" "${COTUTORIAL_PY}" -m cotutorial.queue_cli \
  --db "${QUEUE_DB}" --json recover --queue live:oqlos >/dev/null || true
PYTHONPATH="${COTUTORIAL_ROOT}/src" "${COTUTORIAL_PY}" -m cotutorial.queue_cli \
  --db "${QUEUE_DB}" --json prune --older-than-seconds 604800 --max-keep 500 >/dev/null || true

echo "=== 2. Enqueue hourly OqlOS verification tasks (CLI + inbox) ==="
bash "${ROOT_DIR}/deploy/enqueue-autonomous-tasks.sh"

echo "=== 3. Trigger remote 10-sensor Cotutorial watch tick (https://api.cotutorial.com/v1/watch/tick) ==="
WATCH_TICK_JSON="$(curl -4 --max-time 25 -sf -X POST "https://api.cotutorial.com/v1/watch/tick" \
  -H "Content-Type: application/json" \
  -d '{
    "tls_targets": ["oqlos.com", "admin.oqlos.com", "user.oqlos.com", "pay.oqlos.com", "api.prototypowanie.pl"],
    "http_targets": [
      "https://oqlos.com/?op=healthz",
      "https://admin.oqlos.com/api.php?op=healthz",
      "https://user.oqlos.com/api.php?op=healthz",
      "https://pay.oqlos.com/api.php?op=healthz",
      "https://api.prototypowanie.pl/api.php?op=company/providers"
    ],
    "warn_days": 30
  }' 2>&1 || echo '{"overall_status":"error","error":"watch_tick_failed"}')"

HOUR_TAG="$(date -u +%Y%m%d%H)"
echo "${WATCH_TICK_JSON}" | python3 -c "
import json, sys
raw = sys.stdin.read()
idx = raw.find('{')
d = json.loads(raw[idx:]) if idx >= 0 else {}
tr = d.get('triggers_fired') or []
st = d.get('overall_status') or 'unknown'
raise SystemExit(1 if (len(tr) > 0 or st != 'healthy') else 0)
" || PYTHONPATH="${COTUTORIAL_ROOT}/src" "${COTUTORIAL_PY}" -m cotutorial.queue_cli \
  --db "${QUEUE_DB}" enqueue \
  --queue "live:oqlos" \
  --title "Remote Cotutorial watch tick alert (${HOUR_TAG})" \
  --kind "shell" \
  --priority 15 \
  --max-attempts 3 \
  --dedupe-key "oqlos-remote-watch-alert-${HOUR_TAG}" \
  --payload '{"command":"bash /home/tom/github/oqlos/oqlos-com/deploy/cotutorial-watch-oqlos.sh","timeout":60}' >/dev/null 2>&1 || true

echo "=== 4. Probe Cotutorial MCP endpoint (https://api.cotutorial.com/mcp tools/list) ==="
MCP_JSON="$(curl -4 --max-time 15 -sf -X POST "https://api.cotutorial.com/mcp" \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}' 2>&1 || echo '{"error":"mcp_probe_failed"}')"

echo "=== 5. Submit Willman fleet_diagnose tasks for oqlos-com and user (non-fatal if hub unavailable) ==="
WILLMAN_SUBMIT_OUT=""
WILLMAN_TASK_ID=""
WILLMAN_USER_OUT=""
WILLMAN_USER_TASK_ID=""
if [ -x "${WILLMAN_PY}" ]; then
  set +e
  WILLMAN_SUBMIT_OUT="$(PYTHONPATH=/home/tom/github/heyasa/willman "${WILLMAN_PY}" -m willman.cli \
    --hub "${WILLMAN_HUB}" submit \
    --uri "willman://operation/fleet_diagnose/v1" \
    --input '{"project":"/home/tom/github/oqlos/oqlos-com","auto_repair":false}' \
    --enqueue-only 2>&1)"
  WILLMAN_RC=$?
  WILLMAN_USER_OUT="$(PYTHONPATH=/home/tom/github/heyasa/willman "${WILLMAN_PY}" -m willman.cli \
    --hub "${WILLMAN_HUB}" submit \
    --uri "willman://operation/fleet_diagnose/v1" \
    --input '{"project":"/home/tom/github/oqlos/user","auto_repair":false}' \
    --enqueue-only 2>&1)"
  WILLMAN_USER_RC=$?
  set -e
  if [ "${WILLMAN_RC}" -eq 0 ]; then
    WILLMAN_TASK_ID="$(printf '%s' "${WILLMAN_SUBMIT_OUT}" | grep -oE '[a-f0-9]{16,32}|task-[a-zA-Z0-9_-]+' | head -n1 || true)"
  fi
  if [ "${WILLMAN_USER_RC}" -eq 0 ]; then
    WILLMAN_USER_TASK_ID="$(printf '%s' "${WILLMAN_USER_OUT}" | grep -oE '[a-f0-9]{16,32}|task-[a-zA-Z0-9_-]+' | head -n1 || true)"
  fi
fi

echo "=== 6. Daily guarded browser run on https://user.oqlos.com/ ==="
BROWSER_STATUS="skipped_already_ran_today"
BROWSER_OUT=""
LAST_BROWSER_DATE="$(cat "${BROWSER_STAMP_FILE}" 2>/dev/null || true)"
if [ "${LAST_BROWSER_DATE}" != "${TODAY_UTC}" ] && [ -x "${COTUTORIAL_BIN}" ]; then
  set +e
  BROWSER_OUT="$("${COTUTORIAL_BIN}" runs --browser-url "https://user.oqlos.com/" --title "OqlOS user portal autonomous browser check" --json 2>&1)"
  BROWSER_RC=$?
  set -e
  if [ "${BROWSER_RC}" -eq 0 ]; then
    printf '%s\n' "${TODAY_UTC}" > "${BROWSER_STAMP_FILE}"
    BROWSER_STATUS="passed"
  else
    BROWSER_STATUS="failed_rc_${BROWSER_RC}"
  fi
fi

echo "=== 7. Read live:oqlos queue summary & persist status receipt ==="
QUEUE_STATUS_JSON="$(PYTHONPATH="${COTUTORIAL_ROOT}/src" "${COTUTORIAL_PY}" -m cotutorial.queue_cli \
  --db "${QUEUE_DB}" --json status 2>&1 || echo '{}')"

python3 - "${STATUS_FILE}" "${NOW_UTC}" "${WATCH_TICK_JSON}" "${MCP_JSON}" "${WILLMAN_TASK_ID}" "${WILLMAN_USER_TASK_ID}" "${WILLMAN_SUBMIT_OUT}" "${BROWSER_STATUS}" "${BROWSER_OUT}" "${QUEUE_STATUS_JSON}" <<'PYEOF'
import json
import sys

status_file, now_utc, watch_raw, mcp_raw, willman_id, willman_user_id, willman_out, browser_status, browser_out, queue_raw = sys.argv[1:11]

def parse_json_safe(raw):
    try:
        idx = raw.find("{")
        return json.loads(raw[idx:]) if idx >= 0 else {"raw": raw[:300]}
    except Exception:
        return {"raw": raw[:300]}

watch = parse_json_safe(watch_raw)
mcp = parse_json_safe(mcp_raw)
queue_all = parse_json_safe(queue_raw)
live_oqlos_queue = next(
    (q for q in (queue_all.get("queues") or []) if isinstance(q, dict) and q.get("queue_name") == "live:oqlos"),
    queue_all,
)
mcp_tools = [t.get("name") for t in ((mcp.get("result") or {}).get("tools") or []) if isinstance(t, dict)]
sensors = [s for s in (watch.get("sensors") or []) if isinstance(s, dict)]
sensors_ok = sum(1 for s in sensors if s.get("status") == "ok")
sensors_failed = [s.get("target") for s in sensors if s.get("status") != "ok"]

payload = {
    "ran_at_utc": now_utc,
    "watch_tick": {
        "overall": watch.get("overall_status") or watch.get("overall"),
        "sensors_count": len(sensors),
        "sensors_ok": sensors_ok,
        "sensors_failed": sensors_failed,
        "triggers_count": len(watch.get("triggers_fired") or []),
    },
    "mcp": {
        "ok": bool(mcp_tools),
        "tools_count": len(mcp_tools),
        "tools": mcp_tools,
    },
    "willman": {
        "oqlos_com_task_id": willman_id or None,
        "user_task_id": willman_user_id or None,
        "output": willman_out[:400],
    },
    "browser_run": {
        "status": browser_status,
        "output": browser_out[:400] if browser_out else "",
    },
    "queue_live_oqlos": live_oqlos_queue,
}

with open(status_file, "w", encoding="utf-8") as fh:
    json.dump(payload, fh, indent=2, ensure_ascii=False)
print(json.dumps(payload, indent=2, ensure_ascii=False))
PYEOF
