#!/usr/bin/env bash
set -euo pipefail

COTUTORIAL_ROOT="/home/tom/github/cotutorial/cotutorial"
QUEUE_DB="${COTUTORIAL_QUEUE_DB:-${COTUTORIAL_ROOT}/.subactor/recovery/cotutorial/queues-live.sqlite3}"
INBOX_DIR="${COTUTORIAL_INBOX_DIR:-${COTUTORIAL_ROOT}/.subactor/recovery/cotutorial/inbox}"
PY="${COTUTORIAL_ROOT}/.venv/bin/python"
HOUR_TAG="$(date -u +%Y%m%d%H)"

mkdir -p "${INBOX_DIR}"

echo "=== 1. Enqueue direct tasks via cotutorial.queue_cli -> queue=live:oqlos ==="
CONF_CMD='python3 /home/tom/github/wellmanifest/plesk/tools/check_projects.py --projects /home/tom/github/oqlos/oqlos-com/infra/deploy --origin-ip 217.160.250.222 && python3 /home/tom/github/wellmanifest/plesk/tools/check_projects.py --projects /home/tom/github/oqlos/user/infra/deploy --origin-ip 217.160.250.222 && curl -4 --max-time 8 -sf https://pay.oqlos.com/api.php?op=healthz | grep -q "\"ok\":true" && hdr=$(curl -4 --max-time 8 -sI https://pay.oqlos.com/) && echo "$hdr" | grep -qi "^HTTP/.* 200" && echo "$hdr" | grep -qi "^content-security-policy:" && echo "$hdr" | grep -qi "^strict-transport-security:" && test "$(curl -4 --max-time 8 -so /dev/null -w %{http_code} https://pay.oqlos.com/api.php?op=my-sessions)" = "401" && curl -4 --max-time 8 -sf https://api.prototypowanie.pl/api.php?op=company/providers | grep -q "mf_wykaz"'
CONF_PAYLOAD="$(python3 -c 'import json,sys; print(json.dumps({"command":sys.argv[1],"timeout":60}))' "${CONF_CMD}")"
PYTHONPATH="${COTUTORIAL_ROOT}/src" "${PY}" -m cotutorial.queue_cli \
  --db "${QUEUE_DB}" enqueue \
  --queue "live:oqlos" \
  --title "Verify Plesk conformance, TLS SAN, CSP & HSTS across all OqlOS domains" \
  --kind "shell" \
  --priority 20 \
  --max-attempts 3 \
  --dedupe-key "oqlos-plesk-conformance-${HOUR_TAG}" \
  --payload "${CONF_PAYLOAD}"

DNS_PAYLOAD='{"command":"ssh -o BatchMode=yes plesk '\''for h in oqlos.com admin.oqlos.com user.oqlos.com pay.oqlos.com api.prototypowanie.pl; do ip=$(getent ahostsv4 $h | awk \"{print \\$1}\" | head -n1); echo \"$h -> $ip\"; test \"$ip\" = \"217.160.250.222\"; done'\''","timeout":30}'
PYTHONPATH="${COTUTORIAL_ROOT}/src" "${PY}" -m cotutorial.queue_cli \
  --db "${QUEUE_DB}" enqueue \
  --queue "live:oqlos" \
  --title "Verify Plesk S2S DNS cache resolves oqlos.com hosts to 217.160.250.222" \
  --kind "shell" \
  --priority 30 \
  --max-attempts 5 \
  --dedupe-key "oqlos-plesk-dns-s2s-${HOUR_TAG}" \
  --payload "${DNS_PAYLOAD}"

echo "=== 2. Drop live JSON task into cotutorial-queue-loop inbox ==="
cat > "${INBOX_DIR}/oqlos-nip-router-verify.json" <<EOF
{
  "queue": "live:oqlos",
  "title": "Verify central NIP cache/router (api.prototypowanie.pl) and oqlos/user + router test suites",
  "kind": "shell",
  "priority": 25,
  "max_attempts": 3,
  "dedupe_key": "oqlos-nip-router-verify-${HOUR_TAG}",
  "payload": {
    "command": "curl -4 --max-time 10 -sf https://api.prototypowanie.pl/api.php?op=company/providers && make -C /home/tom/github/oqlos/user test && make -C /home/tom/github/prototypowanie/api-prototypowanie-pl test && make -C /home/tom/github/oqlos/pay-oqlos-com test",
    "timeout": 90
  }
}
EOF
echo "Dropped ${INBOX_DIR}/oqlos-nip-router-verify.json"
