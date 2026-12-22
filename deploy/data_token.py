#!/usr/bin/env python3
"""Issue or revoke a token for one namespace of the data store in api.oqlos.com (/v1/data).

    python3 deploy/data_token.py issue faktury --label FakturApp --write --out FILE
    python3 deploy/data_token.py revoke faktury --label FakturApp

Without --write the token only reads. The token is made on this computer and written only to --out (mode 0600).
The server gets its SHA-256 digest. Issuing again for the same namespace and label replaces the previous token.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import secrets
import time
from pathlib import Path

from config_read_token import STORE, server

DATA_STORE = STORE.replace("read-tokens.json", "data-tokens.json")
NAMESPACE = re.compile(r"[a-z0-9][a-z0-9_-]{0,63}")  # the same names as OqlosDataStore.php


def main(argv: list[str] | None = None, send=server) -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("action", choices=("issue", "revoke"))
    parser.add_argument("namespace")
    parser.add_argument("--label", required=True)
    parser.add_argument("--write", action="store_true")
    parser.add_argument("--days", type=int, default=365)
    parser.add_argument("--out", type=Path)
    a = parser.parse_args(argv)
    if not NAMESPACE.fullmatch(a.namespace) or not 1 <= a.days <= 366:
        parser.error("wrong namespace or number of days (1-366)")
    row = {"namespace": a.namespace, "key": "*", "label": a.label}
    if a.action == "revoke":
        print(json.dumps(send({"store": DATA_STORE, "row": row})))
        return
    if a.out is None:
        parser.error("issue needs --out")
    token = "oqd_" + secrets.token_urlsafe(32)
    out = a.out.expanduser()
    with os.fdopen(os.open(out, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600), "w") as f:
        f.write(token + "\n")
    row |= {"sha256": hashlib.sha256(token.encode()).hexdigest(), "write": a.write, "expires_at": int(time.time()) + a.days * 86400}
    try:
        print(json.dumps(send({"store": DATA_STORE, "row": row})))
    except BaseException:
        out.unlink()
        raise
    print(f"Token saved in {out}")


if __name__ == "__main__":
    main()
