#!/usr/bin/env python3
"""Issue or revoke a token that reads one configuration in api.oqlos.com.

    python3 deploy/config_read_token.py issue faktury default --label FakturApp --out ~/.config/faktury/secrets/oqlos.token
    python3 deploy/config_read_token.py revoke faktury default --label FakturApp

The token is made on this computer and written only to --out (mode 0600). The server gets its SHA-256 digest.
Issuing again for the same configuration and label replaces the previous token.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import secrets
import subprocess
import sys
import time
from pathlib import Path

HOST = os.environ.get("PLESK_HOST", "plesk")
STORE = "/var/www/vhosts/oqlos.com/oqlos-dsl-private/read-tokens.json"
SLUG = re.compile(r"[a-z0-9][a-z0-9._-]{0,63}")

# Runs on the server: replace one row under a lock and keep the folder's owner and private mode.
UPDATE = r'''
import fcntl, json, os, sys
change = json.loads(sys.argv[1]); path = change["store"]; folder = os.path.dirname(path)
with open(os.path.join(folder, ".read-tokens.lock"), "w") as lock:
    fcntl.flock(lock, fcntl.LOCK_EX)
    try:
        with open(path) as f: rows = json.load(f)["tokens"]
    except FileNotFoundError:
        rows = []
    same = lambda r: all(r.get(k) == change["row"][k] for k in ("namespace", "key", "label"))
    removed = sum(1 for r in rows if same(r)); rows = [r for r in rows if not same(r)]
    if change["row"].get("sha256"): rows.append(change["row"])
    part = path + ".part"
    fd = os.open(part, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w") as f: json.dump({"tokens": rows}, f, indent=1)
    owner = os.stat(folder)
    if os.geteuid() == 0: os.chown(part, owner.st_uid, owner.st_gid)
    os.replace(part, path)
print(json.dumps({"removed": removed, "tokens": len(rows)}))
'''


def server(change: dict, run=subprocess.run) -> dict:
    # The program goes through stdin; the argument holds no secret, only a digest.
    quoted = "'" + json.dumps(change).replace("'", "'\\''") + "'"
    done = run(["ssh", "-o", "BatchMode=yes", HOST, f"python3 - {quoted}"], input=UPDATE, capture_output=True, text=True, timeout=60)
    if done.returncode != 0:
        sys.exit(f"Server refused the change: {done.stderr.strip()[-300:]}")
    return json.loads(done.stdout)


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("action", choices=("issue", "revoke"))
    parser.add_argument("namespace")
    parser.add_argument("key")
    parser.add_argument("--label", required=True)
    parser.add_argument("--days", type=int, default=365)
    parser.add_argument("--out", type=Path)
    a = parser.parse_args()
    if not SLUG.fullmatch(a.namespace) or not SLUG.fullmatch(a.key) or not 1 <= a.days <= 366:
        parser.error("wrong namespace, key or number of days (1-366)")
    row = {"namespace": a.namespace, "key": a.key, "label": a.label}
    if a.action == "revoke":
        print(json.dumps(server({"store": STORE, "row": row})))
        return
    if a.out is None:
        parser.error("issue needs --out")
    token = "oqr_" + secrets.token_urlsafe(32)
    out = a.out.expanduser()
    with os.fdopen(os.open(out, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600), "w") as f:
        f.write(token + "\n")
    row |= {"sha256": hashlib.sha256(token.encode()).hexdigest(), "expires_at": int(time.time()) + a.days * 86400}
    try:
        print(json.dumps(server({"store": STORE, "row": row})))
    except BaseException:
        out.unlink()
        raise
    print(f"Token saved in {out}")


if __name__ == "__main__":
    main()
