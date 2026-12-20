#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
QUEUE_DB="${COTUTORIAL_QUEUE_DB:-/home/tom/github/cotutorial/cotutorial/.subactor/recovery/cotutorial/queues-live.sqlite3}"
COTUTORIAL_ROOT="/home/tom/github/cotutorial/cotutorial"
LOG_DIR="${ROOT_DIR}/.subactor/recovery"
URIBUS_LOG="${LOG_DIR}/cotutorial-oqlos-watch.jsonl"
mkdir -p "${LOG_DIR}"

set +e
WATCH_JSON="$(/home/tom/.local/bin/cotutorial watch --once \
  --check-tls oqlos.com \
  --check-tls admin.oqlos.com \
  --check-tls user.oqlos.com \
  --check-tls pay.oqlos.com \
  --check-tls api.prototypowanie.pl \
  --check-http "https://oqlos.com/?op=healthz" \
  --check-http "https://admin.oqlos.com/api.php?op=healthz" \
  --check-http "https://user.oqlos.com/api.php?op=healthz" \
  --check-http "https://pay.oqlos.com/api.php?op=healthz" \
  --check-http "https://api.prototypowanie.pl/api.php?op=company/providers" \
  --warn-days 30 \
  --save-portal \
  --uribus-log "${URIBUS_LOG}" \
  --json 2>&1)"
WATCH_RC=$?
set -e

printf '%s\n' "${WATCH_JSON}"

TRIGGERS_COUNT="$(printf '%s' "${WATCH_JSON}" | python3 -c "
import sys, json
raw = sys.stdin.read().strip()
start = raw.find('{')
if start < 0:
    print(-1)
    raise SystemExit(0)
try:
    d = json.loads(raw[start:])
    print(len(d.get('triggers_fired') or []))
except Exception:
    print(-1)
")"

if [ "${TRIGGERS_COUNT}" -gt 0 ]; then
  HOUR_BUCKET="$(date -u +%Y%m%d%H)"
  PAYLOAD_JSON="$(cat <<'EOF'
{"command":"python3 /home/tom/github/wellmanifest/plesk/tools/check_projects.py --projects /home/tom/github/oqlos/oqlos-com/infra/deploy --origin-ip 217.160.250.222 && python3 /home/tom/github/wellmanifest/plesk/tools/check_projects.py --projects /home/tom/github/oqlos/user/infra/deploy --origin-ip 217.160.250.222 && python3 /home/tom/github/wellmanifest/plesk/tools/check_projects.py --projects /home/tom/github/oqlos/pay/infra/deploy --origin-ip 217.160.250.222","timeout":60}
EOF
)"
  PYTHONPATH="${COTUTORIAL_ROOT}/src" "${COTUTORIAL_ROOT}/.venv/bin/python" -m cotutorial.queue_cli \
    --db "${QUEUE_DB}" enqueue \
    --queue "live:oqlos" \
    --title "OqlOS watch trigger remediation (${HOUR_BUCKET})" \
    --kind "shell" \
    --priority 15 \
    --max-attempts 3 \
    --dedupe-key "oqlos-watch-alert-${HOUR_BUCKET}" \
    --payload "${PAYLOAD_JSON}"
fi

if [ "${TRIGGERS_COUNT}" -lt 0 ]; then
  exit "${WATCH_RC:-1}"
fi
