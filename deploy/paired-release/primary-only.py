"""Root operator for an explicitly approved primary-only LK release."""

import argparse
from contextlib import contextmanager
from datetime import datetime, timezone
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
import tempfile

if __name__ == "__main__" and sys.flags.isolated:
    sys.path.insert(0, str(Path(__file__).resolve().parent))

from host import Adapter, GITHUB, git, root_owned, sha256
from protocol import HEX, ReleaseError, TERMINAL, atomic_state, require, sequence, validate_release


SHA256 = re.compile(r"[a-f0-9]{64}")
BRANCH = re.compile(r"codex/[a-z0-9]+(?:[/-][a-z0-9]+)*")
BRANCH_REF = "refs/remotes/origin/primary-only-candidate"
ARCHIVE_OPTIONS = ("-c", "core.autocrlf=false", "-c", "core.eol=lf")


def now():
    return datetime.now(timezone.utc).isoformat()


def approval_scope(approval):
    require(isinstance(approval, dict) and set(approval) == {
        "branch", "base", "release", "artifact", "archive_sha256",
    }, "Invalid primary-only approval")
    release = validate_release(approval["release"])
    require(isinstance(approval["branch"], str) and len(approval["branch"]) <= 150
            and BRANCH.fullmatch(approval["branch"]), "Expected an explicit checked release branch")
    require(isinstance(approval["base"], str) and HEX.fullmatch(approval["base"])
            and approval["base"] != release["sha"], "Invalid or unchanged baseline")
    artifact = approval["artifact"]
    require(isinstance(artifact, dict) and set(artifact) == {"id", "digest"}
            and type(artifact["id"]) is int and artifact["id"] > 0
            and isinstance(artifact["digest"], str) and SHA256.fullmatch(artifact["digest"])
            and isinstance(approval["archive_sha256"], str)
            and SHA256.fullmatch(approval["archive_sha256"]), "Invalid checked artifact identity")
    return approval


class PrimaryAdapter(Adapter):
    def __init__(self, approval):
        super().__init__("primary")
        self.approval = approval

    def check_main(self, release):
        # The paired adapter still requires main. Only this root-only operator uses a checked branch.
        ref = "refs/heads/" + self.approval["branch"]
        require(git(self.repo, "ls-remote", GITHUB, ref).decode().split() == [release["sha"], ref],
                "Approved branch no longer serves the checked SHA")

    def authorize(self, release):
        require(release == self.approval["release"], "Requested Actions identity differs from approval")
        api = self.sync["github"]
        run = api(self.project, f"runs/{release['run']}/attempts/{release['attempt']}")
        repo = (run.get("head_repository") or {}).get("full_name", "")
        require(repo.casefold() == self.project.repository.casefold()
                and run.get("head_branch") == self.approval["branch"]
                and run.get("event") == "workflow_dispatch"
                and run.get("path") == f".github/workflows/{self.project.workflow}"
                and run.get("status") == "completed" and run.get("conclusion") == "success"
                and (run.get("id"), run.get("run_number"), run.get("run_attempt"), run.get("head_sha"))
                == (release["run"], release["number"], release["attempt"], release["sha"])
                and self.sync["build_result"](self.project, run, release["attempt"]) is True,
                "The explicit release branch did not pass the exact Actions check")
        artifacts = api(self.project, f"runs/{release['run']}/artifacts")
        ready = [item for item in artifacts["artifacts"] if item.get("name") == f"dltk-v3-release-{release['sha']}"]
        artifact = self.approval["artifact"]
        require(len(ready) == 1 and ready[0].get("expired") is False
                and ready[0].get("id") == artifact["id"]
                and ready[0].get("digest") == "sha256:" + artifact["digest"]
                and (ready[0].get("workflow_run") or {}).get("head_sha") == release["sha"],
                "Checked Actions artifact is unavailable or differs from approval")
        self.check_main(release)

    def stage(self, release, base):
        target = release["sha"]
        self.check_main(release)
        branch = self.approval["branch"]
        subprocess.run(["git", "-C", self.repo, "fetch", "--no-tags", "--no-recurse-submodules", GITHUB,
                        f"+refs/heads/{branch}:{BRANCH_REF}"], timeout=90, check=True, stdout=subprocess.DEVNULL)
        require(git(self.repo, "rev-parse", BRANCH_REF).decode().strip() == target, "Fetched SHA differs")
        require(git(self.repo, "diff", "--name-only", base, target, "--", ".github/workflows") == b"",
                "Primary-only releases require the existing trusted workflow")
        with tempfile.TemporaryFile(dir=self.private) as archive:
            subprocess.run(["git", "-C", self.repo, *ARCHIVE_OPTIONS, "archive", "--format=tar", target],
                           stdout=archive, timeout=30, check=True)
            require(archive.tell() <= self.receiver["MAX_TAR_STREAM"], "Release archive exceeds limit")
            archive.seek(0)
            require(hashlib.file_digest(archive, "sha256").hexdigest() == self.approval["archive_sha256"],
                    "Checked Actions artifact does not contain the exact Git archive")
        self.stage_checkout(target, base, ARCHIVE_OPTIONS)


@contextmanager
def operator_lock(path):
    fd = os.open(path, os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, "rb") as stream:
        mode = os.fstat(fd)
        require(stat.S_ISREG(mode.st_mode) and mode.st_uid == os.geteuid() and not mode.st_mode & 0o022,
                "Unexpected release lock owner or mode")
        fcntl.flock(stream, fcntl.LOCK_EX | fcntl.LOCK_NB)
        yield


def private_json(path):
    root_owned(path, 0o600)
    return json.loads(path.read_bytes())


class PrimaryRelease:
    def __init__(self, adapter, directory):
        self.adapter = adapter
        self.directory = directory
        self.journal = directory / "state.json"

    def save(self, state, phase):
        state["phase"] = phase
        state["updated"] = now()
        atomic_state(self.journal, state)

    def close(self, state):
        release = state["release"]
        receipt = self.directory / f"run-{release['run']}-{release['attempt']}.json"
        if receipt.exists():
            require(private_json(receipt) == state, "Existing primary-only audit receipt differs")
        else:
            atomic_state(receipt, state)
        return {"role": "primary", **state}

    def restore(self, state):
        base = state["base"]
        target = state["release"]["sha"]
        active = self.adapter.active()
        require(active in {base, target}, "Unexpected active SHA during primary-only rollback")
        if active != base or state["phase"] in {"activating", "restoring"}:
            self.save(state, "restoring")
            self.adapter.switch(base)
            self.adapter.confirm(base)
        self.adapter.verify(base)
        self.save(state, "aborted")
        return self.close(state)

    def recover(self, release):
        state = private_json(self.journal)
        require(state["release"] == release, "Recover only the exact primary-only attempt")
        if state["phase"] == "finished":
            self.adapter.verify(release["sha"])
            return self.close(state)
        if state["phase"] == "aborted":
            self.adapter.verify(state["base"])
            return self.close(state)
        return self.restore(state)

    def deploy(self, approval):
        release, base = approval["release"], approval["base"]
        if self.journal.exists():
            last = private_json(self.journal)
            require(last["phase"] in TERMINAL and sequence(last["release"]) < sequence(release),
                    "Previous primary-only attempt must finish, and cannot be replayed")
            self.close(last)
        require(self.adapter.active() == base, "Primary baseline changed")
        self.adapter.verify(base)
        self.adapter.authorize(release)
        state = {"release": release, "base": base, "branch": approval["branch"],
                 "artifact": approval["artifact"], "archive_sha256": approval["archive_sha256"], "started": now()}
        self.save(state, "prepared-to-stage")
        try:
            self.adapter.stage(release, base)
            self.adapter.ready(release, base)
            self.save(state, "activating")
            self.adapter.switch(release["sha"])
            self.adapter.confirm(release["sha"])
            self.adapter.verify(release["sha"])
            self.save(state, "finished")
        except Exception as error:
            recorded = private_json(self.journal)
            require(recorded["release"] == release, "Primary-only journal changed during activation")
            if recorded["phase"] == "finished":
                return self.recover(release)
            self.restore(recorded)
            detail = f": {error}" if isinstance(error, ReleaseError) else ""
            raise ReleaseError(f"Primary activation failed{detail}. Previous release verified") from error
        return self.close(state)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="operation", required=True)
    commands.add_parser("deploy").add_argument("approval_sha256")
    recover = commands.add_parser("recover")
    recover.add_argument("run", type=int)
    recover.add_argument("number", type=int)
    recover.add_argument("attempt", type=int)
    recover.add_argument("sha")
    args = parser.parse_args()
    require(os.geteuid() == 0 and os.uname().nodename == "ip-ya-12", "Expected the root operator on primary")
    os.environ.update(GIT_TERMINAL_PROMPT="0", GIT_CONFIG_NOSYSTEM="1", GIT_CONFIG_GLOBAL="/dev/null")
    adapter = Adapter("primary")
    with operator_lock(adapter.lock_file):
        paired = adapter.private / "enabled"
        root_owned(paired, 0o600)
        mode = paired.read_text().strip()
        pair_state = adapter.private / "state.json"
        if pair_state.exists():
            require(private_json(pair_state)["phase"] in TERMINAL, "Paired release still pending")
        directory = adapter.private / "primary-only"
        root_owned(directory, 0o700, directory=True)
        fence = private_json(directory / "enabled.json")
        require(fence["role"] == "primary" and SHA256.fullmatch(fence["bundle"])
                and mode == "primary-only:" + fence["bundle"], "Primary-only mode is not armed")
        require(not os.path.lexists(adapter.private / "primary-only-installing.json"), "Operator installation is pending")
        if args.operation == "deploy":
            path = directory / "approval.json"
            approval = approval_scope(private_json(path))
            require(SHA256.fullmatch(args.approval_sha256) and sha256(path) == args.approval_sha256,
                    "Root approval fingerprint differs")
            output = PrimaryRelease(PrimaryAdapter(approval), directory).deploy(approval)
        else:
            identity = validate_release({field: getattr(args, field) for field in ("run", "number", "attempt", "sha")})
            output = PrimaryRelease(adapter, directory).recover(identity)
    print(json.dumps(output), flush=True)


if __name__ == "__main__":
    try:
        main()
    except Exception as error:
        print(json.dumps({"error": str(error) if isinstance(error, ReleaseError) else "Primary operator failed"}), flush=True)
        raise SystemExit(1) from None
