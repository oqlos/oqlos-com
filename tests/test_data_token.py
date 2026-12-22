"""deploy/data_token.py: the token file it writes is accepted by OqlosDataStore.php with the right limits."""
import json
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "deploy"))
import config_read_token  # noqa: E402
import data_token  # noqa: E402

with tempfile.TemporaryDirectory() as tmp:
    store = Path(tmp) / "data-tokens.json"

    def local(change):  # the program that normally runs on the server, against a local folder
        assert change["store"].endswith("/oqlos-dsl-private/data-tokens.json")
        assert "oqd_" not in json.dumps(change), "the token itself is never sent"
        done = subprocess.run([sys.executable, "-", json.dumps(change | {"store": str(store)})], input=config_read_token.UPDATE,
                              capture_output=True, text=True, check=True)
        return json.loads(done.stdout)

    def grant(name):
        code = ("require $argv[1]; echo json_encode(Oqlos\\Site\\OqlosDataStore::grant($argv[2], 'Bearer ' . trim(file_get_contents($argv[3])), time()));")
        return json.loads(subprocess.run(["php", "-r", code, str(ROOT / "app/lib/OqlosDataStore.php"), tmp, f"{tmp}/{name}"],
                                         capture_output=True, text=True, check=True).stdout)

    data_token.main(["issue", "faktury", "--label", "app", "--write", "--out", f"{tmp}/a"], local)
    data_token.main(["issue", "faktury", "--label", "viewer", "--out", f"{tmp}/b"], local)
    assert (Path(tmp) / "a").stat().st_mode & 0o777 == 0o600
    assert grant("a") == {"namespace": "faktury", "write": True, "label": "app"}
    assert grant("b") == {"namespace": "faktury", "write": False, "label": "viewer"}
    data_token.main(["issue", "faktury", "--label", "app", "--write", "--out", f"{tmp}/c"], local)
    assert grant("a") is None and grant("c") and grant("b"), "a new token replaces only the one with the same label"
    data_token.main(["revoke", "faktury", "--label", "app"], local)
    assert grant("c") is None and grant("b")
print("data token ok")
