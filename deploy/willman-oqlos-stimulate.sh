#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
WILLMAN_PY="/home/tom/github/heyasa/willman/.venv/bin/python"
WILLMAN_HUB="${WILLMAN_HUB_URL:-http://127.0.0.1:8780}"
RECOVERY_DIR="${ROOT_DIR}/.subactor/recovery"
OUT_FILE="${RECOVERY_DIR}/willman-stimulate-last.json"
NOW_UTC="$(date -u +%Y-%m-%dT%H:%M:%SZ)"

mkdir -p "${RECOVERY_DIR}"

OQLOS_OUT="$(PYTHONPATH=/home/tom/github/heyasa/willman "${WILLMAN_PY}" -m willman.cli \
  --hub "${WILLMAN_HUB}" stimulate \
  --base-dir /home/tom/github/oqlos \
  --max-tickets 2 2>&1 || true)"

PROTO_OUT="$(PYTHONPATH=/home/tom/github/heyasa/willman "${WILLMAN_PY}" -m willman.cli \
  --hub "${WILLMAN_HUB}" stimulate \
  --base-dir /home/tom/github/prototypowanie \
  --max-tickets 1 2>&1 || true)"

python3 - "${OUT_FILE}" "${NOW_UTC}" "${OQLOS_OUT}" "${PROTO_OUT}" <<'PYEOF'
import json
import sys

out_file, now_utc, oqlos_raw, proto_raw = sys.argv[1:5]

def parse_json_safe(raw):
    try:
        idx = raw.find("{")
        return json.loads(raw[idx:]) if idx >= 0 else {"raw": raw[:600]}
    except Exception:
        return {"raw": raw[:600]}

payload = {
    "ran_at_utc": now_utc,
    "oqlos": parse_json_safe(oqlos_raw),
    "prototypowanie": parse_json_safe(proto_raw),
}
with open(out_file, "w", encoding="utf-8") as fh:
    json.dump(payload, fh, indent=2, ensure_ascii=False)
print(json.dumps(payload, indent=2, ensure_ascii=False))
PYEOF
