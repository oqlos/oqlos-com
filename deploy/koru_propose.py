"""Offer finished Koru patches as pull requests. Never merges, publishes or pushes main."""
import json
import re
import subprocess


def run(cmd, cwd=None):
    return subprocess.run(cmd, cwd=cwd, capture_output=True, text=True)


def pull_request(repo, branch):
    """The newest pull request of this branch, None without one; raises when GitHub does not answer."""
    res = run(["gh", "pr", "list", "--head", branch, "--state", "all", "--limit", "1",
               "--json", "number,state,url,headRefOid"], cwd=repo)
    if res.returncode != 0:
        raise RuntimeError((res.stderr or res.stdout)[-400:])
    found = json.loads(res.stdout)
    return found[0] if found else None


def body(ticket, item, files):
    listed = "\n".join(f"- `{name}`" for name in files)
    return (f"Ticket: {ticket}\n\nPatch written by Koru for {item['ticket_id']}. `make test` passes on this branch "
            f"together with the current main, also in Koru's verification sandbox.\n\nChanged files:\n{listed}\n\n"
            "Opened by `deploy/koru-oqlos-auto-promote.sh`. Merging does not publish the site.\n")


def propose(repo, eligible, verify):
    """One open pull request at a time, so that a merge does not make the others outdated.

    verify(path) returns "" when all tests pass there, otherwise the reason.
    """
    report = {"status": "idle_nothing_to_propose", "waiting": [], "retired": [], "kept": []}

    def keep(item, reason, detail=""):
        report["kept"].append({"ticket_id": item["ticket_id"], "reason": reason, "detail": detail[-400:]})

    fresh = []
    for item in eligible:
        try:
            pr = pull_request(repo, item["branch"])
        except (RuntimeError, ValueError, OSError) as exc:
            return report | {"status": "github_unavailable", "error": str(exc)[-400:]}
        head = run(["git", "-C", repo, "rev-parse", item["branch"]]).stdout.strip()
        if pr is None:
            fresh.append(item)
        elif pr["state"] == "OPEN":
            report["waiting"].append(pr["url"])
        elif pr["state"] == "MERGED" and pr["headRefOid"] == head:
            # The merged pull request holds this exact commit; git refuses a worktree with other changes.
            if run(["git", "-C", repo, "worktree", "remove", item["path"]]).returncode == 0:
                run(["git", "-C", repo, "branch", "-D", item["branch"]])
                report["retired"].append(item["ticket_id"])
            else:
                keep(item, "worktree_not_removed")
        else:
            keep(item, "merged_with_other_commits" if pr["state"] == "MERGED" else "pull_request_closed", pr["url"])
    if report["waiting"]:
        return report | {"status": "waiting_for_validator"}

    for item in fresh:
        path = item["path"]
        merge = run(["git", "-C", path, "merge", "--no-edit", "origin/main"])
        if merge.returncode != 0:
            run(["git", "-C", path, "merge", "--abort"])
            keep(item, "conflict_with_main", merge.stdout + merge.stderr)
            continue
        files = run(["git", "-C", path, "diff", "--name-only", "origin/main", "HEAD"]).stdout.splitlines()
        if not files:
            keep(item, "already_in_main")
            continue
        problem = verify(path)
        if not problem and run(["git", "-C", path, "status", "--porcelain"]).stdout.strip():
            problem = "the tests changed files"
        if problem:
            keep(item, "tests_failed", problem)
            continue
        branch = item["branch"]
        push = run(["git", "-C", path, "push", "origin", f"refs/heads/{branch}:refs/heads/{branch}"])
        if push.returncode != 0:
            return report | {"status": "push_failed", "error": push.stderr[-400:]}
        ticket = "ticket-" + re.match(r"ticket/(\d+)-", branch).group(1)
        made = run(["gh", "pr", "create", "--base", "main", "--head", branch,
                    "--title", f"koru: verified patch for {item['ticket_id']} ({ticket})",
                    "--body", body(ticket, item, files)], cwd=path)
        if made.returncode != 0:
            return report | {"status": "pull_request_failed", "error": made.stderr[-400:]}
        return report | {"status": "pull_request_opened", "opened": made.stdout.strip()}
    if report["kept"]:
        report["status"] = "nothing_ready_worktrees_kept"
    return report
