"""Koru patches for oqlos-com become pull requests; main is never pushed and nothing is published."""
import json
import os
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.dont_write_bytecode = True
sys.path.insert(0, str(ROOT / "deploy"))
from koru_propose import propose  # noqa: E402

GH = """#!/usr/bin/env python3
import json, os, sys
state = os.environ["GH_STATE"]; prs = json.load(open(state)); a = sys.argv[1:]
if prs.get("down"): sys.exit("no network")
arg = lambda name: a[a.index(name) + 1]
if a[:2] == ["pr", "list"]:
    print(json.dumps([prs[arg("--head")]] if arg("--head") in prs else []))
elif a[:2] == ["pr", "create"]:
    assert arg("--base") == "main"
    prs[arg("--head")] = {"number": 1, "state": "OPEN", "url": "https://pr.test/" + arg("--head"), "headRefOid": "",
                          "title": arg("--title"), "body": arg("--body")}
    json.dump(prs, open(state, "w")); print("https://pr.test/" + arg("--head"))
else:
    sys.exit("unexpected gh call: " + " ".join(a))
"""


def git(path, *args):
    return subprocess.run(["git", "-C", str(path), *args], check=True, capture_output=True, text=True).stdout.strip()


with tempfile.TemporaryDirectory() as tmp:
    tmp = Path(tmp)
    (tmp / "bin").mkdir()
    (tmp / "bin/gh").write_text(GH)
    (tmp / "bin/gh").chmod(0o755)
    state = tmp / "prs.json"
    state.write_text("{}")
    for key in [k for k in os.environ if k.startswith("GIT_")]:
        del os.environ[key]
    os.environ |= {"PATH": f"{tmp}/bin:{os.environ['PATH']}", "GH_STATE": str(state), "GIT_CONFIG_GLOBAL": "/dev/null",
                   "GIT_AUTHOR_NAME": "t", "GIT_AUTHOR_EMAIL": "t@t.test", "GIT_COMMITTER_NAME": "t", "GIT_COMMITTER_EMAIL": "t@t.test"}
    repo, origin = tmp / "repo", tmp / "origin.git"
    subprocess.run(["git", "init", "-q", "--bare", "-b", "main", str(origin)], check=True)
    subprocess.run(["git", "init", "-q", "-b", "main", str(repo)], check=True)
    git(repo, "remote", "add", "origin", str(origin))

    def commit(path, name, text):
        (Path(path) / name).write_text(text)
        git(path, "add", name)
        git(path, "commit", "-qm", f"change {name}")

    commit(repo, "shared", "one\n")
    git(repo, "push", "-q", "origin", "main")

    def patch(number, name, text):
        branch, path = f"ticket/{number}-run-abc", tmp / f"wt{number}"
        git(repo, "worktree", "add", "-q", "-b", branch, str(path), "main")
        commit(path, name, text)
        return {"ticket_id": f"PLF-{number}", "branch": branch, "path": str(path)}

    conflicting, broken = patch("001", "shared", "koru\n"), patch("002", "broken", "x")
    good, later = patch("003", "good", "x"), patch("004", "later", "x")
    commit(repo, "shared", "two\n")
    git(repo, "push", "-q", "origin", "main")
    main = git(origin, "rev-parse", "main")
    everything = [conflicting, broken, good, later]
    verify = lambda path: "a test fails" if (Path(path) / "broken").exists() else ""  # noqa: E731
    prs = lambda: json.loads(state.read_text())  # noqa: E731

    # GitHub does not answer: nothing is sent.
    state.write_text('{"down": true}')
    assert propose(str(repo), everything, verify)["status"] == "github_unavailable"
    assert git(origin, "branch", "--format=%(refname:short)") == "main"
    state.write_text("{}")

    # Conflicting and failing patches stay on this computer; the first good one becomes a pull request.
    out = propose(str(repo), everything, verify)
    assert out["status"] == "pull_request_opened", out
    assert [(k["ticket_id"], k["reason"]) for k in out["kept"]] == [("PLF-001", "conflict_with_main"), ("PLF-002", "tests_failed")]
    assert list(prs()) == [good["branch"]]
    assert "ticket-003" in prs()[good["branch"]]["title"] and "Ticket: ticket-003\n" in prs()[good["branch"]]["body"]
    assert set(git(origin, "branch", "--format=%(refname:short)").split()) == {"main", good["branch"]}
    assert git(conflicting["path"], "status", "--porcelain") == ""
    git(repo, "merge-base", "--is-ancestor", "origin/main", good["branch"])

    # While it waits, no second one is opened.
    assert propose(str(repo), everything, verify)["status"] == "waiting_for_validator"
    assert len(prs()) == 1

    def close(item, result, head):
        now = prs()
        now[item["branch"]] |= {"state": result, "headRefOid": head}
        state.write_text(json.dumps(now))

    # Merged with other commits than the local ones: the local work is kept.
    close(good, "MERGED", "0" * 40)
    out = propose(str(repo), [good], verify)
    assert out["kept"][0]["reason"] == "merged_with_other_commits" and Path(good["path"]).exists()

    # Merged exactly: its worktree goes away and the next patch gets its turn.
    close(good, "MERGED", git(repo, "rev-parse", good["branch"]))
    out = propose(str(repo), everything, verify)
    assert out["retired"] == ["PLF-003"] and not Path(good["path"]).exists()
    assert out["opened"].endswith(later["branch"])

    # Rejected: kept and not offered again.
    close(later, "CLOSED", "")
    out = propose(str(repo), [later], verify)
    assert out["kept"][0]["reason"] == "pull_request_closed" and Path(later["path"]).exists()

    assert git(origin, "rev-parse", "main") == main, "main was pushed"

# The timer's script sends oqlos-com this way before it reaches the code that pushes main and publishes.
script = (ROOT / "deploy/koru-oqlos-auto-promote.sh").read_text()
assert 'through_pull_request = {"/home/tom/github/oqlos/oqlos-com"}' in script
turn = script.index("report[repo] = propose(repo, eligible, verify_all)\n        continue\n")
assert turn < script.index('"cherry-pick"') < script.index('"publish"') < script.index('"push", "origin", "main"')
print("koru proposals: ok")
