#!/usr/bin/env bash
set -euo pipefail

DEPLOY_DIR="$(cd "$(dirname "$0")" && pwd)"
RECOVERY_DIR="/home/tom/github/oqlos/oqlos-com/.subactor/recovery"
LOCK_FILE="${RECOVERY_DIR}/oqlos-auto-promote.lock"
STATUS_FILE="${RECOVERY_DIR}/auto-promote-status.json"
KORU_PY="/home/tom/.local/share/koru/runtime/eee7db8e-queue-contract-candidate/venv/bin/python"
NOW_UTC="$(date -u +%Y-%m-%dT%H:%M:%SZ)"

mkdir -p "${RECOVERY_DIR}"
exec 9>"${LOCK_FILE}"
if ! flock -n 9; then
  echo "Another koru-oqlos-auto-promote run is active; exiting cleanly."
  exit 0
fi

KORU_WAS_ACTIVE=false
if systemctl --user is-active --quiet koru-lane-oqlos-web.service 2>/dev/null; then
  KORU_WAS_ACTIVE=true
fi

restore_koru_lane() {
  if [ "${KORU_WAS_ACTIVE}" = "true" ]; then
    systemctl --user start koru-lane-oqlos-web.service >/dev/null 2>&1 || true
  fi
}
trap restore_koru_lane EXIT

RESULTS_JSON="$(python3 - "${KORU_PY}" "${DEPLOY_DIR}" <<'PYEOF'
import json
import re
import subprocess
import sys
import yaml
from pathlib import Path

koru_py = sys.argv[1]
sys.path.insert(0, sys.argv[2])
from koru_propose import propose

# Patches for these repositories go to the Validator as pull requests.
# They are never pushed to main or published from here.
through_pull_request = {"/home/tom/github/oqlos/oqlos-com"}
repos = [
    "/home/tom/github/oqlos/oqlos-com",
    "/home/tom/github/oqlos/user",
    "/home/tom/github/oqlos/pay-oqlos-com",
]

def run(cmd, cwd=None):
    return subprocess.run(cmd, cwd=cwd, capture_output=True, text=True)

def parse_worktrees(repo: str):
    res = run(["git", "-C", repo, "worktree", "list", "--porcelain"])
    if res.returncode != 0:
        return []
    wts, cur = [], {}
    for line in res.stdout.splitlines():
        if line.startswith("worktree "):
            if cur:
                wts.append(cur)
            cur = {"path": line[9:].strip()}
        elif line.startswith("HEAD "):
            cur["head"] = line[5:].strip()
        elif line.startswith("branch "):
            cur["branch"] = line[7:].strip().removeprefix("refs/heads/")
        elif line == "detached":
            cur["detached"] = True
    if cur:
        wts.append(cur)
    return wts

def verify_seccomp(repo: str):
    code = (
        "import subprocess\n"
        "from pathlib import Path\n"
        "from koru.queue.verification_sandbox import run_verification\n"
        f"res = run_verification('make test', Path({repo!r}), lambda c, r: subprocess.run(['/bin/bash', '-c', c], cwd=r, capture_output=True, text=True))\n"
        "print(res.stdout)\n"
        "if res.stderr: print(res.stderr)\n"
        "raise SystemExit(res.returncode)\n"
    )
    return run([koru_py, "-c", code], cwd=repo)

def verify_all(path: str):
    for name, res in (("make test", run(["make", "-C", path, "test"])), ("sandbox", verify_seccomp(path))):
        if res.returncode != 0:
            return f"{name}: {(res.stderr or res.stdout)[-300:]}"
    return ""

report = {}
for repo in repos:
    p = Path(repo)
    if (p / "project/new-ticket.sh").exists():
        report[repo] = {"status": "skipped_governed_repo"}
        continue
    if run(["git", "-C", repo, "status", "--untracked-files=no", "--porcelain"]).stdout.strip():
        report[repo] = {"status": "skipped_dirty_primary"}
        continue
    plan_file = p / ".planfile/sprints/current.yaml"
    if not plan_file.exists():
        report[repo] = {"status": "skipped_missing_planfile"}
        continue
    plan_doc = yaml.safe_load(plan_file.read_text(encoding="utf-8")) or {}
    tickets = (plan_doc.get("sprint") or {}).get("tickets") or {}
    if any(isinstance(t, dict) and t.get("status") == "in_progress" for t in tickets.values()):
        report[repo] = {"status": "skipped_ticket_in_progress"}
        continue

    fetched = run(["git", "-C", repo, "fetch", "origin", "main"])
    if repo in through_pull_request:
        if run(["git", "-C", repo, "branch", "--show-current"]).stdout.strip() != "main":
            report[repo] = {"status": "skipped_primary_not_on_main"}
            continue
        moved = run(["git", "-C", repo, "merge", "--ff-only", "origin/main"])
        if fetched.returncode != 0 or moved.returncode != 0:
            report[repo] = {"status": "main_not_updated", "error": (fetched.stderr + moved.stderr)[-400:]}
            continue
    behind_res = run(["git", "-C", repo, "rev-list", "--count", "main..origin/main"])
    if behind_res.returncode == 0 and int(behind_res.stdout.strip() or "0") > 0:
        rb = run(["git", "-C", repo, "rebase", "origin/main"])
        if rb.returncode != 0:
            run(["git", "-C", repo, "rebase", "--abort"])
            report[repo] = {
                "status": "aborted_rebase_conflict_with_origin",
                "stderr": (rb.stderr or rb.stdout)[-400:],
            }
            continue

    eligible = []
    for wt in parse_worktrees(repo):
        wt_path = wt.get("path", "")
        branch = wt.get("branch", "")
        if "/.worktrees/" not in wt_path or wt.get("detached") or not branch.startswith("ticket/"):
            continue
        m = re.match(r"^ticket/(\d+)-run-", branch)
        if not m:
            continue
        tid = f"PLF-{int(m.group(1)):03d}"
        t_obj = tickets.get(tid) or {}
        ex = t_obj.get("execution") or {}
        if t_obj.get("status") != "done" or ex.get("assigned_to") is not None or ex.get("lease_expires_at") is not None:
            continue
        if run(["git", "-C", wt_path, "status", "--porcelain"]).stdout.strip():
            continue
        cnt = run(["git", "-C", repo, "rev-list", "--count", f"main..{branch}"])
        if cnt.returncode != 0 or int(cnt.stdout.strip() or "0") < 1:
            continue
        eligible.append({"ticket_id": tid, "branch": branch, "path": wt_path})

    if not eligible:
        report[repo] = {"status": "idle_no_eligible_worktrees", "promoted": []}
        continue

    eligible.sort(key=lambda item: item["ticket_id"])
    if repo in through_pull_request:
        report[repo] = propose(repo, eligible, verify_all)
        continue
    stopped_koru = False
    if repo.endswith("/oqlos-com") and run(["systemctl", "--user", "is-active", "--quiet", "koru-lane-oqlos-web.service"]).returncode == 0:
        run(["systemctl", "--user", "stop", "koru-lane-oqlos-web.service"])
        stopped_koru = True

    pre_sha = run(["git", "-C", repo, "rev-parse", "HEAD"]).stdout.strip()
    promoted = []
    conflicts = []

    for item in eligible:
        ticket_pre_sha = run(["git", "-C", repo, "rev-parse", "HEAD"]).stdout.strip()
        revs = run(["git", "-C", repo, "rev-list", "--reverse", f"main..{item['branch']}"]).stdout.splitlines()
        ticket_failed = False
        for rev in revs:
            cp = run(["git", "-C", repo, "cherry-pick", rev])
            if cp.returncode != 0:
                combined = f"{cp.stderr}\n{cp.stdout}".lower()
                if "cherry-pick is now empty" in combined or "nothing to commit" in combined:
                    skip = run(["git", "-C", repo, "cherry-pick", "--skip"])
                    if skip.returncode == 0:
                        continue
                run(["git", "-C", repo, "cherry-pick", "--abort"])
                conflicts.append({"ticket_id": item["ticket_id"], "commit": rev, "stderr": cp.stderr[:300]})
                ticket_failed = True
                break
        if ticket_failed:
            run(["git", "-C", repo, "reset", "--hard", ticket_pre_sha])
            continue
        promoted.append(item)

    if not promoted:
        if stopped_koru:
            run(["systemctl", "--user", "start", "koru-lane-oqlos-web.service"])
        report[repo] = {"status": "aborted_conflict_preserved_worktrees", "conflicts": conflicts}
        continue

    test_res = run(["make", "-C", repo, "test"])
    seccomp_res = verify_seccomp(repo)
    if test_res.returncode != 0 or seccomp_res.returncode != 0:
        run(["git", "-C", repo, "reset", "--hard", pre_sha])
        if stopped_koru:
            run(["systemctl", "--user", "start", "koru-lane-oqlos-web.service"])
        report[repo] = {
            "status": "aborted_verification_failed",
            "make_test_rc": test_res.returncode,
            "seccomp_rc": seccomp_res.returncode,
            "conflicts": conflicts,
            "test_tail": (test_res.stderr or test_res.stdout)[-400:],
        }
        continue

    head_after = run(["git", "-C", repo, "rev-parse", "HEAD"]).stdout.strip()
    if head_after != pre_sha:
        pub_res = run(["make", "-C", repo, "publish"])
        if pub_res.returncode != 0:
            if stopped_koru:
                run(["systemctl", "--user", "start", "koru-lane-oqlos-web.service"])
            report[repo] = {
                "status": "promoted_tested_publish_failed",
                "error": (pub_res.stderr or pub_res.stdout)[-500:],
                "promoted_tickets": [x["ticket_id"] for x in promoted],
                "conflicts": conflicts,
            }
            continue

        push_res = run(["git", "-C", repo, "push", "origin", "main"])
        if push_res.returncode != 0:
            if stopped_koru:
                run(["systemctl", "--user", "start", "koru-lane-oqlos-web.service"])
            report[repo] = {
                "status": "published_push_failed",
                "error": (push_res.stderr or push_res.stdout)[-400:],
                "promoted_tickets": [x["ticket_id"] for x in promoted],
                "conflicts": conflicts,
            }
            continue

    retired = []
    for item in promoted:
        if not run(["git", "-C", item["path"], "status", "--porcelain"]).stdout.strip():
            rm_res = run(["git", "-C", repo, "worktree", "remove", item["path"]])
            if rm_res.returncode == 0:
                run(["git", "-C", repo, "branch", "-D", item["branch"]])
                retired.append(item["ticket_id"])

    wellman_res = run(["wellman", "check"], cwd=repo)

    if stopped_koru:
        run(["systemctl", "--user", "start", "koru-lane-oqlos-web.service"])

    entry = {
        "status": "promoted_published_pushed" if head_after != pre_sha else "retired_already_applied_worktrees",
        "head": run(["git", "-C", repo, "rev-parse", "--short", "HEAD"]).stdout.strip(),
        "promoted_tickets": [x["ticket_id"] for x in promoted],
        "retired_worktrees": retired,
        "wellman_rc": wellman_res.returncode,
    }
    if conflicts:
        entry["conflicts"] = conflicts
    if wellman_res.returncode != 0:
        entry["wellman_tail"] = wellman_res.stdout[-400:]
    report[repo] = entry

print(json.dumps(report, ensure_ascii=False))
PYEOF
)"

python3 - "${STATUS_FILE}" "${NOW_UTC}" "${RESULTS_JSON}" <<'PYEOF'
import json
import os
import sys

status_file, now_utc, raw = sys.argv[1:4]
payload = {
    "ran_at_utc": now_utc,
    "repos": json.loads(raw),
}
tmp = f"{status_file}.tmp.{os.getpid()}"
with open(tmp, "w", encoding="utf-8") as fh:
    json.dump(payload, fh, indent=2, ensure_ascii=False)
    fh.write("\n")
os.replace(tmp, status_file)
print(json.dumps(payload, indent=2, ensure_ascii=False))
PYEOF
