"""Operator-only installation and mode switch for the reviewed paired LK broker."""

import argparse
import fcntl
import json
import os
from pathlib import Path
import subprocess
import tempfile

import sys

if __name__ == "__main__" and sys.flags.isolated:
    sys.path.insert(0, str(Path(__file__).resolve().parent))

from guards import render
from host import Adapter, LIB, PRIMARY, STANDBY, root_owned, sha256
from protocol import HEX, TERMINAL, atomic_state, fsync_directory, require


BIN = LIB / "dltk-paired-release"
COMPONENTS = ("host.py", "protocol.py", "database-scope.php", "guards.py", "install-mode.py")
LEGACY = ("sync", "publish", "from-actions")


def replace(path, content, mode):
    fd, pending = tempfile.mkstemp(prefix=".lk-paired-", dir=path.parent)
    try:
        with os.fdopen(fd, "wb") as stream:
            stream.write(content)
            os.fchmod(stream.fileno(), mode)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(pending, path)
        fsync_directory(path.parent)
    finally:
        Path(pending).unlink(missing_ok=True)


def paths(role):
    if role == "primary":
        require(os.uname().nodename == "ip-ya-12", "Expected the primary LK host")
        return PRIMARY / "shared/private/paired", PRIMARY / "shared/private/release-receiver.lock"
    require(os.uname().nodename == "1c-webapp", "Expected the standby LK host")
    return STANDBY / "published/lk/paired", Path("/run/lock/dltk-native-sync.lock")


def legacy_receiver(source):
    anchor = "        header=parse_header(stream.readline(1025))"
    if source.count(anchor) != 1 or "Legacy LK release is disabled in paired mode" in source:
        raise ValueError("Unexpected primary receiver source")
    return source.replace(anchor, "        if os.path.lexists(private/'paired/enabled'):\n"
                          "            raise ReleaseError('Legacy LK release is disabled in paired mode')\n" + anchor)


def legacy_replacements(role):
    if role == "primary":
        return {PRIMARY / "bin/release_receiver.py": legacy_receiver}
    return {LIB / f"dltk-native-{name}.py":
            (lambda text, program=name: render(program, text)) for name in LEGACY}


def install(role, private, stage, manifest_sha):
    root_owned(stage, 0o700, directory=True)
    manifest_path = stage / "manifest.json"
    root_owned(manifest_path, 0o600)
    require(sha256(manifest_path) == manifest_sha, "Operator bundle fingerprint differs")
    plan = json.loads(manifest_path.read_bytes())
    require(plan.get("role") == role, "Wrong bundle role")
    require(not os.path.lexists(private / "enabled"), "Paired mode must be off during operator installation")
    journal = private / "installing.json"
    receipt = private / "installed.json"
    if receipt.exists():
        root_owned(receipt, 0o600)
        installed = json.loads(receipt.read_bytes())
        require(installed["role"] == role and installed["bundle"] == manifest_sha,
                "This installer expects a previously unconfigured paired deployment")
        for path, digest in {**installed["legacy"], **installed["components"]}.items():
            root_owned(Path(path))
            require(sha256(Path(path)) == digest, "An installed component differs")
        journal.unlink(missing_ok=True)
        fsync_directory(private)
        return
    legacy = legacy_replacements(role)
    require(set(plan["legacy"]) == {str(path) for path in legacy}, "Wrong legacy program set")
    payloads = set(COMPONENTS)
    if role == "primary":
        payloads.add("dltk-native-sync.py")
    else:
        payloads.add("dltk-lk-release-validator.py")
    require(set(plan["payload"]) == payloads, "Unexpected operator bundle files")
    content = {}
    for name in payloads:
        file = stage / name
        root_owned(file, 0o600)
        require(sha256(file) == plan["payload"][name], "Operator bundle payload differs")
        content[name] = file.read_bytes()
        if name.endswith(".py"):
            compile(content[name], name, "exec")
    extras = payloads - set(COMPONENTS)
    destinations = {name: (LIB if name in extras else BIN) / name for name in payloads}
    if journal.exists():
        root_owned(journal, 0o600)
        transaction = json.loads(journal.read_bytes())
        require(transaction["role"] == role and transaction["bundle"] == manifest_sha,
                "A different operator bundle holds the installation")
        require(Path(transaction["backup"]).name == transaction["backup"], "Unexpected backup path")
        backups = private / transaction["backup"]
        root_owned(backups, 0o700, directory=True)
    else:
        require(not os.path.lexists(BIN) and all(not os.path.lexists(path) for path in destinations.values()),
                "Operator destination already exists")
        backups = Path(tempfile.mkdtemp(prefix="legacy-before-", dir=private))
        modes = {}
        for path, transform in legacy.items():
            root_owned(path)
            require(sha256(path) == plan["legacy"][str(path)], "Installed legacy program changed")
            replace(backups / path.name, path.read_bytes(), 0o600)
            compile(transform(path.read_text()), str(path), "exec")
            modes[str(path)] = path.stat().st_mode & 0o777
        transaction = {"role": role, "bundle": manifest_sha, "backup": backups.name, "modes": modes}
        atomic_state(journal, transaction)

    new_legacy = {}
    for path, transform in legacy.items():
        backup = backups / path.name
        root_owned(backup, 0o600)
        require(sha256(backup) == plan["legacy"][str(path)], "Backup differs")
        new_legacy[path] = transform(backup.read_text()).encode()
        root_owned(path)
        require(path.read_bytes() in {backup.read_bytes(), new_legacy[path]}, "Legacy changed since recovery point")

    # An interrupted stage remains disabled. Resume with the same bundle after reboot.
    BIN.mkdir(mode=0o755, exist_ok=True)
    root_owned(BIN, directory=True)
    for name in sorted(payloads):
        destination = destinations[name]
        if os.path.lexists(destination):
            root_owned(destination)
            require(sha256(destination) == plan["payload"][name], "Staged component differs")
        else:
            replace(destination, content[name], 0o644)
    for path, candidate in new_legacy.items():
        if path.read_bytes() != candidate:
            replace(path, candidate, transaction["modes"][str(path)])
    installed = {"role": role, "bundle": manifest_sha, "backup": backups.name,
                 "legacy": {str(path): sha256(path) for path in legacy},
                 "components": {str(destinations[name]): plan["payload"][name] for name in payloads}}
    atomic_state(receipt, installed)
    journal.unlink()
    fsync_directory(private)


def set_mode(role, private, expected, enabled):
    require(HEX.fullmatch(expected), "Invalid baseline SHA")
    receipt = private / "installed.json"
    root_owned(receipt, 0o600)
    installed = json.loads(receipt.read_bytes())
    require(installed["role"] == role, "Unexpected operator role")
    for path, digest in {**installed["legacy"], **installed["components"]}.items():
        root_owned(Path(path))
        require(sha256(Path(path)) == digest, "An operator component changed")
    journal = private / "state.json"
    if journal.exists():
        require(json.loads(journal.read_bytes())["phase"] in TERMINAL, "A paired deployment is pending")
    adapter = Adapter(role)
    require(adapter.active() == expected, "Served baseline changed")
    if role == "standby":
        require((adapter.site / "verified").read_text().strip() == expected
                and (adapter.root / "current").resolve(strict=True) == adapter.releases / expected,
                "Standby baseline pointers differ")
        if enabled:
            pin = private / "standby-runtime.sha256"
            if pin.exists():
                root_owned(pin, 0o600)
                require(pin.read_text().strip() == sha256(adapter.runtime), "Existing standby runtime pin differs")
            else:
                replace(pin, (sha256(adapter.runtime) + "\n").encode(), 0o600)
            version = adapter.releases / expected / "app/local-admin/public/assets/deployment-version.json"
            if not os.path.lexists(version):
                replace(version, (json.dumps({"commit": expected}) + "\n").encode(), 0o644)
            root_owned(version)
    adapter.verify(expected)
    flag = private / "enabled"
    initial = private / "legacy-baseline"
    if enabled:
        require(not os.path.lexists(flag), "Paired mode already enabled")
        if initial.exists():
            root_owned(initial, 0o600)
            require(initial.read_text().strip() == expected, "Original legacy baseline differs")
        else:
            replace(initial, (expected + "\n").encode(), 0o600)
        replace(flag, (role + "\n").encode(), 0o600)
    else:
        root_owned(initial, 0o600)
        require(initial.read_text().strip() == expected, "Legacy mode requires the original baseline")
        root_owned(flag, 0o600)
        require(flag.read_text().strip() == role, "Wrong paired mode marker")
        flag.unlink()
        fsync_directory(private)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("role", choices=["primary", "standby"])
    action = parser.add_subparsers(dest="action", required=True)
    stage = action.add_parser("install")
    stage.add_argument("bundle", type=Path)
    stage.add_argument("sha256")
    for command in ("enable", "disable"):
        action.add_parser(command).add_argument("baseline")
    args = parser.parse_args()
    require(os.geteuid() == 0, "Operator must be root")
    private, lock = paths(args.role)
    root_owned(private.parent, directory=True)
    private.mkdir(mode=0o700, exist_ok=True)
    root_owned(private, 0o700, directory=True)
    fd = os.open(lock, os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, "rb") as stream:
        require(os.fstat(fd).st_uid == 0, "Unexpected deployment lock owner")
        fcntl.flock(stream, fcntl.LOCK_EX | fcntl.LOCK_NB)
        if args.action == "install":
            install(args.role, private, args.bundle, args.sha256)
        else:
            set_mode(args.role, private, args.baseline, args.action == "enable")
    print(f"{args.role}: {args.action} checked")


if __name__ == "__main__":
    main()
