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

echo "=== 6. Keep alive 24h Willman+Subactor governed campaign for oqlos/* ==="
CAMPAIGN_FILE="${RECOVERY_DIR}/willman-oqlos-campaign.id"
CAMPAIGN_STATUS_JSON="{}"
CAMPAIGN_ACTION="none"
if [ -x "${WILLMAN_PY}" ]; then
  CUR_CAMP_ID="$(cat "${CAMPAIGN_FILE}" 2>/dev/null | tr -d '[:space:]' || true)"
  NEED_RENEW="false"
  if [ -z "${CUR_CAMP_ID}" ]; then
    NEED_RENEW="true"
  else
    set +e
    CAMPAIGN_STATUS_JSON="$(PYTHONPATH=/home/tom/github/heyasa/willman "${WILLMAN_PY}" -m willman.cli \
      --hub "${WILLMAN_HUB}" projects "/projects status ${CUR_CAMP_ID}" 2>&1)"
    set -e
    NEED_RENEW="$(printf '%s' "${CAMPAIGN_STATUS_JSON}" | python3 -c "
import json, sys, time
raw = sys.stdin.read()
try:
    d = json.loads(raw[raw.find('{'):]) if '{' in raw else {}
    c = d.get('campaign') if isinstance(d.get('campaign'), dict) else d
    st = str(c.get('state') or '').lower()
    age = time.time() - float(c.get('created') or 0)
    print('false' if (st in ('running', 'paused') or (st == 'attention' and age < 86400)) else 'true')
except Exception:
    print('true')
" 2>/dev/null || echo true)"
  fi
  if [ "${NEED_RENEW}" = "true" ]; then
    FREE_SLOTS="$(python3 -B - <<'PY' 2>/dev/null || echo 0
import json, urllib.request
req = urllib.request.Request(
    "http://127.0.0.1:8780/v1/projects/chat",
    data=json.dumps({"instruction": "/projects doctor"}).encode(),
    headers={"Content-Type": "application/json"},
)
with urllib.request.urlopen(req, timeout=15) as r:
    d = json.loads(r.read().decode())
print(int((d.get("diagnostics") or {}).get("reservations", {}).get("available") or 0))
PY
)"
    if [ "${FREE_SLOTS:-0}" -ge 2 ]; then
      REQ_WORKERS=2
    elif [ "${FREE_SLOTS:-0}" -eq 1 ]; then
      REQ_WORKERS=1
    else
      REQ_WORKERS=0
    fi
    if [ "${REQ_WORKERS}" -eq 0 ]; then
      CAMPAIGN_ACTION="deferred_low_slots_0"
    else
      set +e
      NEW_CAMP_JSON="$(PYTHONPATH=/home/tom/github/heyasa/willman "${WILLMAN_PY}" -m willman.cli \
        --hub "${WILLMAN_HUB}" projects "/projects start /home/tom/github/oqlos/* --workers ${REQ_WORKERS} --max-tickets 100 --minutes 1440 --publication merge" 2>&1)"
      set -e
      NEW_CAMP_ID="$(printf '%s' "${NEW_CAMP_JSON}" | python3 -c "
import json, sys
raw = sys.stdin.read()
try:
    d = json.loads(raw[raw.find('{'):]) if '{' in raw else {}
    c = d.get('campaign') if isinstance(d.get('campaign'), dict) else d
    print(c.get('id') or c.get('campaign_id') or '')
except Exception:
    print('')
" 2>/dev/null || true)"
      if [ -n "${NEW_CAMP_ID}" ]; then
        printf '%s\n' "${NEW_CAMP_ID}" > "${CAMPAIGN_FILE}"
        CAMPAIGN_STATUS_JSON="${NEW_CAMP_JSON}"
        CAMPAIGN_ACTION="renewed_w${REQ_WORKERS}"
      else
        CAMPAIGN_ACTION="renew_failed"
        CAMPAIGN_STATUS_JSON="${NEW_CAMP_JSON}"
      fi
    fi
  else
    CAMPAIGN_ACTION="kept_active"
  fi
fi

echo "=== 7. Snapshot 4-engine readiness (Cotutorial, Subactor, Willman, Koru) ==="
KORU_INSPECT_JSON="{}"
if [ -x "${WILLMAN_PY}" ]; then
  KORU_INSPECT_JSON="$(PYTHONPATH=/home/tom/github/heyasa/willman "${WILLMAN_PY}" -m willman.cli \
    --hub "${WILLMAN_HUB}" submit \
    --uri "willman://operation/koru.inspect_tasks/v1" \
    --input '{"base_dir":"/home/tom/github/oqlos","max_projects":30}' 2>&1 || echo '{}')"
fi
SUBACTOR_HEALTH_JSON="$(subactor health 2>/dev/null || echo '{"ok":false}')"
UNITS_STATE_JSON="$(python3 -c "
import json, subprocess
units = [
    'cotutorial-queue-loop.service',
    'cotutorial-oqlos-watch.timer',
    'cotutorial-oqlos-autonomy.timer',
    'willman-hub.service',
    'willman-oqlos-stimulate.timer',
    'willman-observation-autonomy.timer',
    'koru-lane-oqlos-web.service',
    'subactor-coding-agent.timer',
    'validator-local-reconcile-sweep.timer',
    'validator-local-reconcile-hosted.timer',
    'heyasa.service',
]
out = {}
for u in units:
    res = subprocess.run(['systemctl', '--user', 'is-active', u], capture_output=True, text=True)
    out[u] = res.stdout.strip() or res.stderr.strip() or f'rc={res.returncode}'
print(json.dumps(out))
" 2>/dev/null || echo '{}')"

echo "=== 8. Daily guarded browser run on https://user.oqlos.com/ ==="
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

echo "=== 9. Read live:oqlos queue summary & persist status receipt ==="
QUEUE_STATUS_JSON="$(PYTHONPATH="${COTUTORIAL_ROOT}/src" "${COTUTORIAL_PY}" -m cotutorial.queue_cli \
  --db "${QUEUE_DB}" --json status 2>&1 || echo '{}')"

python3 - "${STATUS_FILE}" "${NOW_UTC}" "${WATCH_TICK_JSON}" "${MCP_JSON}" "${WILLMAN_TASK_ID}" "${WILLMAN_USER_TASK_ID}" "${WILLMAN_SUBMIT_OUT}" "${CAMPAIGN_ACTION}" "${CAMPAIGN_STATUS_JSON}" "${KORU_INSPECT_JSON}" "${UNITS_STATE_JSON}" "${SUBACTOR_HEALTH_JSON}" "${BROWSER_STATUS}" "${BROWSER_OUT}" "${QUEUE_STATUS_JSON}" <<'PYEOF'
import json
import os
import pathlib
import sys

(status_file, now_utc, watch_raw, mcp_raw, willman_id, willman_user_id, willman_out,
 camp_action, camp_raw, koru_raw, units_raw, subactor_raw, browser_status, browser_out, queue_raw) = sys.argv[1:16]

def parse_json_safe(raw):
    try:
        idx = raw.find("{")
        return json.loads(raw[idx:]) if idx >= 0 else {"raw": raw[:300]}
    except Exception:
        return {"raw": raw[:300]}

watch = parse_json_safe(watch_raw)
mcp = parse_json_safe(mcp_raw)
camp_all = parse_json_safe(camp_raw)
camp_obj = camp_all.get("campaign") if isinstance(camp_all.get("campaign"), dict) else camp_all
koru_all = parse_json_safe(koru_raw)
koru_out = ((koru_all.get("result") or {}).get("output") or koru_all) if isinstance(koru_all, dict) else {}
units_state = parse_json_safe(units_raw)
subactor_obj = parse_json_safe(subactor_raw)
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
    "willman_campaign": {
        "action": camp_action,
        "campaign_id": camp_obj.get("id") or camp_obj.get("campaign_id"),
        "state": camp_obj.get("state"),
        "workers": camp_obj.get("workers"),
        "projects_count": len(camp_obj.get("projects") or []),
    },
    "koru_backlog": {
        "projects_scanned": koru_out.get("projects_scanned"),
        "runnable_count": koru_out.get("runnable_count"),
        "blocked_count": koru_out.get("blocked_count"),
        "blocker_counts": koru_out.get("blocker_counts"),
    },
    "engines_systemd": units_state,
    "subactor": subactor_obj,
    "browser_run": {
        "status": browser_status,
        "output": browser_out[:400] if browser_out else "",
    },
    "queue_live_oqlos": live_oqlos_queue,
}

dst = pathlib.Path(status_file)
tmp = dst.with_suffix(".json.tmp")
tmp.write_text(json.dumps(payload, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")
os.replace(tmp, dst)
print(json.dumps(payload, indent=2, ensure_ascii=False))
PYEOF
