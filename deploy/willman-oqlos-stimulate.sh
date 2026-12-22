#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
WILLMAN_PY="/home/tom/github/heyasa/willman/.venv/bin/python"
WILLMAN_HUB="${WILLMAN_HUB_URL:-http://127.0.0.1:8780}"
KORU_PINNED="/home/tom/.local/share/koru/runtime/eee7db8e-queue-contract-candidate/venv/bin/koru"
RECOVERY_DIR="${ROOT_DIR}/.subactor/recovery"
OUT_FILE="${RECOVERY_DIR}/willman-stimulate-last.json"
NOW_UTC="$(date -u +%Y-%m-%dT%H:%M:%SZ)"

mkdir -p "${RECOVERY_DIR}"

OQLOS_OUT="$(PYTHONPATH=/home/tom/github/heyasa/willman "${WILLMAN_PY}" -m willman.cli \
  --hub "${WILLMAN_HUB}" stimulate \
  --base-dir /home/tom/github/oqlos \
  --max-tickets 1 2>&1 || true)"

HOST_LOAD_5M="$(python3 -c 'import os; print(round(os.getloadavg()[1], 2))' 2>/dev/null || echo 999.0)"
RR_STATE_FILE="${RECOVERY_DIR}/willman-stimulate-rr.txt"
SELECTED_REPO="$(python3 - "${RR_STATE_FILE}" <<'PY' 2>/dev/null || true
import os, subprocess, sys, yaml

rr_file = sys.argv[1]
last = ""
if os.path.isfile(rr_file):
    try:
        last = open(rr_file, encoding="utf-8").read().strip()
    except Exception:
        last = ""

candidates = [
    "/home/tom/github/oqlos/user",
    "/home/tom/github/oqlos/pay-oqlos-com",
]
if last == candidates[0]:
    candidates = [candidates[1], candidates[0]]

for repo in candidates:
    if not os.path.isdir(repo):
        continue
    st = subprocess.run(["git", "-C", repo, "status", "--untracked-files=no", "--porcelain"], capture_output=True, text=True)
    if st.returncode != 0 or st.stdout.strip():
        continue
    cur = os.path.join(repo, ".planfile", "sprints", "current.yaml")
    if not os.path.isfile(cur):
        continue
    try:
        data = yaml.safe_load(open(cur, encoding="utf-8")) or {}
    except Exception:
        continue
    tickets = (data.get("sprint") or {}).get("tickets") or {}
    has_runnable = any(
        isinstance(t, dict)
        and t.get("status") == "open"
        and ((t.get("execution") or {}).get("state") in ("ready", None))
        for t in tickets.values()
    )
    if has_runnable:
        with open(rr_file, "w", encoding="utf-8") as fh:
            fh.write(repo + "\n")
        print(repo)
        break
PY
)"

KORU_STEP_STATUS="skipped_no_clean_runnable_repo"
KORU_STEP_RC=0
KORU_STEP_OUT=""
UNDER_LOAD="$(python3 -c "import sys; print('true' if float(sys.argv[1]) < 55.0 else 'false')" "${HOST_LOAD_5M}" 2>/dev/null || echo false)"

if [ "${UNDER_LOAD}" != "true" ]; then
  KORU_STEP_STATUS="deferred_high_host_load_${HOST_LOAD_5M}"
elif [ -n "${SELECTED_REPO}" ] && [ -x "${KORU_PINNED}" ]; then
  set +e
  KORU_STEP_OUT="$(env \
    KORU_CLI_NO_REEXEC=1 \
    KORU_PLANFILE_SYNC=0 \
    KORU_QUEUE_VERIFY_COMMAND="make test" \
    SUBLLM_ENV_FILE="/home/tom/github/subactor/subllm/.env" \
    SUBLLM_CREDENTIAL_SOURCE="shared" \
    SUBLLM_HEALTH_STATE_FILE="/home/tom/.local/state/subllm/central-shared-credentials-194-health.json" \
    SUBLLM_POLICY_FILE="/home/tom/.local/share/subllm/operator-policy/cli-fallback-20261028.toml" \
    SUBLLM_PROVIDER_ORDER="zai" \
    SUBLLM_ATTEMPT_TIMEOUT_SECONDS=360 \
    SUBLLM_SLOW_RESPONSE_SECONDS=300 \
    PYTHONDONTWRITEBYTECODE=1 \
    PYTHONPATH="/home/tom/.local/share/subactor/subllm-approved-releases/5a084da241a34676b86317296a1ab5374c5cc137/src:/home/tom/.local/share/subactor/usage-writer-source-releases/09021ae58280eefd28c44d3a0658101a30e38f21/src" \
    "${KORU_PINNED}" --queue --project "${SELECTED_REPO}" --actor koru-oqlos-stim --max-iterations 2 2>&1)"
  KORU_STEP_RC=$?
  set -e
  KORU_STEP_STATUS="$( [ "${KORU_STEP_RC}" -eq 0 ] && echo "executed_ok" || echo "executed_rc_${KORU_STEP_RC}" )"
fi

python3 - "${OUT_FILE}" "${NOW_UTC}" "${OQLOS_OUT}" "${HOST_LOAD_5M}" "${SELECTED_REPO}" "${KORU_STEP_STATUS}" "${KORU_STEP_RC}" "${KORU_STEP_OUT}" <<'PYEOF'
import json
import os
import pathlib
import sys

out_file, now_utc, oqlos_raw, load_5m, sel_repo, koru_status, koru_rc, koru_out = sys.argv[1:9]

def parse_json_safe(raw):
    try:
        idx = raw.find("{")
        return json.loads(raw[idx:]) if idx >= 0 else {"raw": raw[:600]}
    except Exception:
        return {"raw": raw[:600]}

payload = {
    "ran_at_utc": now_utc,
    "host_load_5m": float(load_5m),
    "willman_stimulate": parse_json_safe(oqlos_raw),
    "koru_step": {
        "status": koru_status,
        "selected_repo": sel_repo or None,
        "returncode": int(koru_rc),
        "output_tail": koru_out[-800:] if koru_out else "",
    },
}
dst = pathlib.Path(out_file)
tmp = dst.with_suffix(".json.tmp")
tmp.write_text(json.dumps(payload, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")
os.replace(tmp, dst)
print(json.dumps(payload, indent=2, ensure_ascii=False))
PYEOF
