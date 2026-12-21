"""Root-owned forced command for the paired LK release candidate."""

import base64
import hashlib
import http.client
import json
import os
import pwd
from pathlib import Path
import runpy
import stat
import subprocess
import sys
import tempfile
import time
from urllib.parse import urlsplit

if __name__ == "__main__" and sys.flags.isolated:
    sys.path.insert(0, str(Path(__file__).resolve().parent))

from protocol import HEX, Host, ReleaseError, fsync_directory, require


LIB = Path("/usr/local/libexec")
STANDBY = Path("/srv/dltk-rehearsal/20261221T080323Z-fe6d0ae6")
PRIMARY = Path("/srv/dltk-v3-test")
GITHUB = "https://github.com/caymanlogistic-crypto/dltk-v3-server.git"
HEAD = "refs/remotes/origin/main"
MIGRATIONS = ("config", "deploy", ":(glob)**/migrations/**", ":(glob)tools/migrate*.php")


def root_owned(path, mode=None, directory=False):
    info = path.lstat()
    correct_kind = stat.S_ISDIR(info.st_mode) if directory else stat.S_ISREG(info.st_mode)
    require(correct_kind and info.st_uid == 0 and not info.st_mode & 0o022
            and (mode is None or stat.S_IMODE(info.st_mode) == mode), "Unexpected file ownership or mode")


def sha256(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def trusted_program(path):
    root_owned(path)
    return runpy.run_path(str(path))


def git(repo, *args):
    return subprocess.check_output(["git", "-C", repo, *args], timeout=30, stderr=subprocess.DEVNULL)


def migration_set(repo, base, target):
    if base == target:
        return {}
    raw = git(repo, "diff", "--name-status", "--no-renames", "-z", base, target, "--", *MIGRATIONS)
    parts = raw.decode("utf-8").split("\x00")[:-1]
    require(len(parts) % 2 == 0, "Invalid migration diff")
    migrations = {}
    for status, name in zip(parts[::2], parts[1::2]):
        if not (name.endswith(".sql") or "/migrations/" in name or name.startswith("tools/migrate")):
            continue
        migrations[name] = "removed" if status == "D" else hashlib.sha256(
            git(repo, "cat-file", "blob", f"{target}:{name}")
        ).hexdigest()
    return migrations


def root_migration_review(private, role, base, target, runtime_digest, migrations):
    review_dir = private / "migration-reviews" / target
    root_owned(review_dir.parent, 0o700, directory=True)
    root_owned(review_dir, 0o700, directory=True)
    receipt = review_dir / "review.json"
    root_owned(receipt, 0o600)
    manifests = ["backup.sha256", "readback.sha256"]
    for manifest in manifests:
        root_owned(review_dir / manifest, 0o600)
    expected = {
        "role": role, "base": base, "target": target, "runtime_sha256": runtime_digest,
        "migration_sha256": migrations, "prior_code_compatible": True,
        "backup_manifest": sha256(review_dir / manifests[0]),
        "readback_manifest": sha256(review_dir / manifests[1]),
    }
    require(json.loads(receipt.read_bytes()) == expected, "Exact host migration review does not match")
    for manifest in manifests:
        subprocess.run(["/usr/bin/sha256sum", "--strict", "--status", "-c", manifest],
                       cwd=review_dir, check=True, timeout=30)


def websocket_health(site):
    url = urlsplit(site)
    connection_type = http.client.HTTPSConnection if url.scheme == "https" else http.client.HTTPConnection
    connection = connection_type(url.hostname, url.port, timeout=5)
    nonce = base64.b64encode(os.urandom(16)).decode()
    expected = base64.b64encode(
        hashlib.sha1((nonce + "258EAFA5-E914-47DA-95CA-C5AB0DC85B11").encode()).digest()
    ).decode()
    try:
        connection.request("GET", url.path.rstrip("/") + "/ws", headers={
            "Connection": "Upgrade", "Upgrade": "websocket", "Sec-WebSocket-Key": nonce,
            "Sec-WebSocket-Version": "13", "Origin": f"{url.scheme}://{url.netloc}",
        })
        with connection.getresponse() as response:
            require(response.status == 101 and response.getheader("Sec-WebSocket-Accept") == expected,
                    "Primary WebSocket check failed")
    finally:
        connection.close()


class Adapter:
    def __init__(self, role):
        self.role = role
        self.primary = role == "primary"
        self.root = PRIMARY if self.primary else Path("/srv/lk")
        root_owned(self.root, directory=True)
        if self.primary:
            marker = self.root / ".dltk-test-project"
            root_owned(marker)
            require(marker.read_text().strip() == "dltk-v3-test-shared-v1", "Unexpected primary project marker")
        self.repo = self.root / "source.git"
        self.releases = self.root / "releases"
        root_owned(self.releases, directory=True)
        self.site = self.root if self.primary else STANDBY / "published/lk"
        self.pointer = self.site / ("current" if self.primary else "active")
        self.runtime = PRIMARY / "shared/runtime.ini" if self.primary else STANDBY / "lk/runtime.ini"
        self.private = (PRIMARY / "shared/private" if self.primary else self.site) / "paired"
        root_owned(self.private, 0o700, directory=True)
        self.lock_file = PRIMARY / "shared/private/release-receiver.lock" if self.primary else Path(
            "/run/lock/dltk-native-sync.lock"
        )
        self.receiver = trusted_program(PRIMARY / "bin/release_receiver.py" if self.primary else LIB / "dltk-lk-release-validator.py")
        self.sync = trusted_program(LIB / "dltk-native-sync.py")
        self.publisher = None if self.primary else trusted_program(LIB / "dltk-native-publish.py")
        self.project = next(config for config in self.sync["PROJECTS"] if config.workflow == "check.yml")

    def check_mode(self):
        flag = self.private / "enabled"
        root_owned(flag, 0o600)
        mode = flag.read_text().strip()
        if self.primary:
            require(not mode.startswith("primary-only:") and not any(os.path.lexists(self.private / name) for name in
                            ("primary-only", "primary-only-installing.json")),
                    "Primary-only mode is active. Paired deployment is suspended")
        require(mode == self.role, "Paired deployment mode is disabled")
        if not self.primary:
            ready = subprocess.run(["systemctl", "is-active", "--quiet", "dltk-native-ready.service"],
                                   check=False, timeout=5)
            require(ready.returncode == 0, "Standby boot recovery has not completed")
    def active(self):
        require(self.pointer.is_symlink(), "Active release pointer absent")
        target = self.pointer.resolve(strict=True)
        require(target.parent == self.releases and HEX.fullmatch(target.name), "Invalid active release pointer")
        root_owned(target, directory=True)
        return target.name

    def health(self, expected):
        require(self.active() == expected, "Active SHA does not match")
        if self.primary:
            self.receiver["health"](expected)
            for attempt in range(6):
                try:
                    websocket_health(self.receiver["PUBLIC_URL"])
                    break
                except (OSError, http.client.HTTPException, ReleaseError):
                    if attempt == 5:
                        raise
                    time.sleep(1)
        else:
            self.rehearsal_only()
            self.publisher["wait_healthy"]("lk")
            status, _, version = self.publisher["request"](
                "lk", "/assets/deployment-version.json", {"Cache-Control": "no-cache"}
            )
            require(status == 200 and json.loads(version) == {"commit": expected}, "Standby HTTP SHA mismatch")
        require(self.active() == expected, "Active SHA changed during health check")

    def rehearsal_only(self):
        pin = self.private / "standby-runtime.sha256"
        root_owned(pin, 0o600)
        require(pin.read_text().strip() == sha256(self.runtime), "Standby runtime profile changed")
        require(not os.path.lexists("/etc/dltk-cutover/lk-jobs.enabled"), "Standby cutover is enabled")
        for unit in ("dltk-v3-diadoc.timer", "dltk-v3-kontur-logistics.timer",
                     "dltk-v3-transport-document-status.timer"):
            timer = self.unit_state(unit)
            service = self.unit_state(unit.removesuffix(".timer") + ".service")
            require(timer.get("ActiveState") == "inactive" and
                    (timer.get("LoadState") == "not-found" or timer.get("UnitFileState") in {"disabled", "masked"}),
                    "Standby integration timer is not disabled")
            require(service.get("ActiveState") == "inactive", "Standby integration service is not idle")

    @staticmethod
    def unit_state(unit):
        result = subprocess.run(["systemctl", "show", unit, "-p", "LoadState", "-p", "ActiveState",
                                 "-p", "UnitFileState"], check=False, capture_output=True, timeout=10)
        return dict(line.split("=", 1) for line in result.stdout.decode().splitlines() if "=" in line)

    def check_main(self, release):
        require(git(self.repo, "ls-remote", GITHUB, "refs/heads/main").decode().split() ==
                [release["sha"], "refs/heads/main"], "GitHub main changed")

    def authorize(self, release):
        checked = self.sync["checked_run"](self.project, release["run"], release["attempt"], release["sha"])
        require(checked.get("run_number") == release["number"], "Actions run number does not match")
        self.check_main(release)

    def stage(self, release, base):
        target = release["sha"]
        self.check_main(release)
        subprocess.run(["git", "-C", self.repo, "fetch", "--no-tags", "--no-recurse-submodules", GITHUB,
                        f"+refs/heads/main:{HEAD}"], check=True, stdout=subprocess.DEVNULL, timeout=90)
        require(git(self.repo, "rev-parse", HEAD).decode().strip() == target, "Fetched SHA does not match")
        self.stage_checkout(target, base)

    def stage_checkout(self, target, base, archive_options=()):
        subprocess.run(["git", "-C", self.repo, "merge-base", "--is-ancestor", base, target],
                       check=True, timeout=15)
        if base == target:
            return
        final = self.releases / target
        if os.path.lexists(final):
            self.exact_stage(target)
            return
        with tempfile.TemporaryDirectory(prefix=".pair-stage-", dir=self.releases) as directory:
            container = Path(directory)
            candidate = container / "code"
            candidate.mkdir(mode=0o755)
            # Stage untrusted Git files without running application or deployment code.
            with tempfile.TemporaryFile(dir=self.private) as archive:
                subprocess.run(["git", "-C", self.repo, *archive_options, "archive", "--format=tar", target],
                               stdout=archive, check=True, timeout=30)
                require(archive.tell() <= self.receiver["MAX_TAR_STREAM"], "Release archive exceeds limit")
                archive.seek(0)
                with self.receiver["tarfile"].open(fileobj=archive, mode="r:") as source:
                    entries = self.receiver["validate_archive"](source)
                    self.receiver["extract_archive"](source, entries, candidate)
            self.receiver["verify_release"](candidate, self.releases / base)
            self.receiver["atomic_bytes"](candidate / "DEPLOYED_COMMIT", (target + "\n").encode(), 0o644)
            version = candidate / "app/local-admin/public/assets/deployment-version.json"
            self.receiver["atomic_json"](version, {"commit": target})
            version.chmod(0o644)
            self.receiver["atomic_json"](candidate / ".paired-stage.json", {"sha": target})
            directories = [candidate]
            for item in candidate.rglob("*"):
                if item.is_dir():
                    directories.append(item)
                else:
                    with item.open("rb") as stream:
                        os.fsync(stream.fileno())
            for directory in sorted(directories, key=lambda path: len(path.parts), reverse=True):
                fsync_directory(directory)
            candidate.rename(final)
            fsync_directory(self.releases)

    def exact_stage(self, sha):
        stage = self.releases / sha
        root_owned(stage, directory=True)
        marker = stage / ".paired-stage.json"
        root_owned(marker, 0o600)
        require(json.loads(marker.read_bytes()) == {"sha": sha}, "Existing release is not a paired stage")

    def ready(self, release, base):
        self.check_main(release)
        if not self.primary:
            self.rehearsal_only()
        target = release["sha"]
        if base != target:
            self.exact_stage(target)
        self.database_scope()
        migrations = migration_set(self.repo, base, target)
        if migrations:
            try:
                root_migration_review(self.private, self.role, base, target, sha256(self.runtime), migrations)
            except (OSError, ValueError, subprocess.SubprocessError, ReleaseError) as error:
                raise ReleaseError("Migration review absent or invalid on this host") from error
        self.health(base)

    def database_scope(self):
        probe = Path(__file__).with_name("database-scope.php")
        root_owned(probe)
        user = "dltk-v3-test"
        require(pwd.getpwnam(user).pw_uid != 0, "Workspace probe requires an unprivileged user")
        data = subprocess.check_output(
            ["/usr/sbin/runuser", "-u", user, "--", "/usr/bin/php8.4", "-d", "display_errors=0",
             "-d", "log_errors=0", "-d", "allow_url_fopen=0", str(probe), str(self.runtime)],
            env={"PATH": "/usr/bin:/bin", "LANG": "C"}, cwd="/", stderr=subprocess.DEVNULL, timeout=15,
        )
        database, hostname, active = json.loads(data)
        if self.primary:
            require(database == "dltk_v3_test", "Primary database scope changed")
        else:
            require(database.startswith("lk_stage_") and hostname == "1c-webapp" and active == 0,
                    "Standby must use its paused rehearsal database")


    def switch(self, sha):
        target = self.releases / sha
        root_owned(target, directory=True)
        if self.primary:
            self.receiver["activate"](target)
            fsync_directory(self.root)
            self.receiver["refresh"]()
        else:
            self.rehearsal_only()
            self.publisher["link"](self.pointer, target)
            fsync_directory(self.site)
            self.publisher["restart"]("lk")
            self.health(sha)

    def verify(self, sha):
        self.health(sha)
        self.database_scope()
        if not self.primary:
            require((self.site / "verified").read_text().strip() == sha
                    and (self.root / "current").resolve(strict=True) == self.releases / sha,
                    "Standby recovery pointers do not match")

    def confirm(self, sha):
        self.health(sha)
        if not self.primary:
            self.publisher["write"](self.site / "verified", sha)
            with (self.site / "verified").open("rb") as stream:
                os.fsync(stream.fileno())
            fsync_directory(self.site)
            self.publisher["link"](self.root / "current", self.releases / sha)
            fsync_directory(self.root)


def main():
    require(os.geteuid() == 0 and len(sys.argv) == 2 and sys.argv[1] in {"primary", "standby"},
            "Root-owned role entrypoint required")
    os.environ.update(GIT_TERMINAL_PROMPT="0", GIT_CONFIG_NOSYSTEM="1", GIT_CONFIG_GLOBAL="/dev/null")
    line = sys.stdin.buffer.readline(16385)
    require(len(line) <= 16384 and line.endswith(b"\n") and not sys.stdin.buffer.read(1),
            "Expected one bounded JSON request")
    data = json.loads(line)
    require(isinstance(data, dict) and set(data) == {"operation", "release", "payload"}, "Invalid request")
    host = Adapter(sys.argv[1])
    result = Host(host, host.private / "state.json", host.lock_file).call(
        data["operation"], data["release"], data["payload"]
    )
    print(json.dumps(result), flush=True)


if __name__ == "__main__":
    try:
        main()
    except Exception as error:
        # Fixed protocol errors can be shared. Keep paths, exceptions and diagnostics local.
        message = str(error) if isinstance(error, ReleaseError) else "Host check or operation failed"
        print(json.dumps({"error": message}), flush=True)
        raise SystemExit(1) from None
