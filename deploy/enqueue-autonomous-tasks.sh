#!/usr/bin/env bash
set -euo pipefail

COTUTORIAL_ROOT="/home/tom/github/cotutorial/cotutorial"
QUEUE_DB="${COTUTORIAL_QUEUE_DB:-${COTUTORIAL_ROOT}/.subactor/recovery/cotutorial/queues-live.sqlite3}"
INBOX_DIR="${COTUTORIAL_INBOX_DIR:-${COTUTORIAL_ROOT}/.subactor/recovery/cotutorial/inbox}"
PY="${COTUTORIAL_ROOT}/.venv/bin/python"
DAY_TAG="$(date -u +%Y%m%d)"

mkdir -p "${INBOX_DIR}"

echo "=== 1. Enqueue direct tasks via cotutorial.queue_cli -> queue=live:oqlos ==="
CONF_PAYLOAD='{"command":"python3 /home/tom/github/wellmanifest/plesk/tools/check_projects.py --projects /home/tom/github/oqlos/oqlos-com/infra/deploy --origin-ip 217.160.250.222 && python3 /home/tom/github/wellmanifest/plesk/tools/check_projects.py --projects /home/tom/github/oqlos/user/infra/deploy --origin-ip 217.160.250.222 && python3 /home/tom/github/wellmanifest/plesk/tools/check_projects.py --projects /home/tom/github/oqlos/pay/infra/deploy --origin-ip 217.160.250.222","timeout":60}'
PYTHONPATH="${COTUTORIAL_ROOT}/src" "${PY}" -m cotutorial.queue_cli \
  --db "${QUEUE_DB}" enqueue \
  --queue "live:oqlos" \
  --title "Verify Plesk conformance, TLS SAN, CSP & HSTS across all OqlOS domains" \
  --kind "shell" \
  --priority 20 \
  --max-attempts 3 \
  --dedupe-key "oqlos-plesk-conformance-${DAY_TAG}" \
  --payload "${CONF_PAYLOAD}"

DNS_PAYLOAD='{"command":"ssh -o BatchMode=yes plesk '\''for h in oqlos.com admin.oqlos.com user.oqlos.com pay.oqlos.com; do ip=$(getent ahostsv4 $h | awk \"{print \\$1}\" | head -n1); echo \"$h -> $ip\"; test \"$ip\" = \"217.160.250.222\"; done'\''","timeout":30}'
PYTHONPATH="${COTUTORIAL_ROOT}/src" "${PY}" -m cotutorial.queue_cli \
  --db "${QUEUE_DB}" enqueue \
  --queue "live:oqlos" \
  --title "Verify Plesk S2S DNS cache resolves oqlos.com hosts to 217.160.250.222" \
  --kind "shell" \
  --priority 30 \
  --max-attempts 5 \
  --dedupe-key "oqlos-plesk-dns-s2s-${DAY_TAG}" \
  --payload "${DNS_PAYLOAD}"

echo "=== 2. Drop live JSON task into cotutorial-queue-loop inbox ==="
cat > "${INBOX_DIR}/oqlos-nip-router-verify.json" <<EOF
{
  "queue": "live:oqlos",
  "title": "Verify central NIP cache/router (api.prototypowanie.pl) and oqlos/user + router test suites",
  "kind": "shell",
  "priority": 25,
  "max_attempts": 3,
  "dedupe_key": "oqlos-nip-router-verify-${DAY_TAG}",
  "payload": {
    "command": "curl -4 --max-time 10 -sf https://api.prototypowanie.pl/api.php?op=company/providers && make -C /home/tom/github/oqlos/user test && make -C /home/tom/github/prototypowanie/api-prototypowanie-pl test",
    "timeout": 60
  }
}
EOF
echo "Dropped ${INBOX_DIR}/oqlos-nip-router-verify.json"
