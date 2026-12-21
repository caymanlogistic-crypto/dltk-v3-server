"""Install the reviewed operator and arm the primary-only fence under the existing lock."""

import fcntl
import json
import os
from pathlib import Path
import re
import stat
import sys

BIN = Path("/usr/local/libexec/dltk-paired-release")
sys.path.insert(0, str(BIN))

from host import Adapter, root_owned, sha256, trusted_program
from protocol import HEX, TERMINAL, atomic_state, require


def no_old_pair_process(host_path):
    argument = os.fsencode(host_path)
    for pid in Path("/proc").iterdir():
        if not pid.name.isdecimal():
            continue
        try:
            command = (pid / "cmdline").read_bytes().split(b"\0")
        except (FileNotFoundError, ProcessLookupError, PermissionError):
            continue
        require(argument not in command, "Wait for the existing paired broker to leave primary")


def install(adapter, bundle, fingerprint):
    root_owned(bundle, 0o700, directory=True)
    manifest_path = bundle / "manifest.json"
    root_owned(manifest_path, 0o600)
    require(re.fullmatch(r"[a-f0-9]{64}", fingerprint) and sha256(manifest_path) == fingerprint,
            "Operator bundle fingerprint differs")
    plan = json.loads(manifest_path.read_bytes())
    require(set(plan) == {"base", "old_host", "host.py", "primary-only.py"}
            and HEX.fullmatch(plan["base"]), "Invalid primary operator install manifest")
    retained = {}
    for name in ("host.py", "primary-only.py"):
        path = bundle / name
        root_owned(path, 0o600)
        require(sha256(path) == plan[name], "Operator bundle content differs")
        retained[name] = path.read_bytes()
        compile(retained[name], name, "exec")
    enabled = adapter.private / "enabled"
    root_owned(enabled, 0o600)
    require(enabled.read_text().strip() == "primary", "The existing paired deployment must stay enabled")
    state = adapter.private / "state.json"
    if state.exists():
        root_owned(state, 0o600)
        require(json.loads(state.read_bytes())["phase"] in TERMINAL, "Paired release is still pending")

    deployed_host = BIN / "host.py"
    operator = BIN / "primary-only.py"
    installed = adapter.private / "installed.json"
    transaction = adapter.private / "primary-only-installing.json"
    root_owned(installed, 0o600)
    receipt = json.loads(installed.read_bytes())
    require(receipt["role"] == "primary", "Unexpected operator installation role")
    allowed_hosts = {plan["host.py"], plan["old_host"]}
    for data in (receipt["components"], receipt["legacy"]):
        for name, old_digest in data.items():
            path = Path(name)
            root_owned(path)
            expect = allowed_hosts if path == deployed_host else {old_digest}
            require(sha256(path) in expect, "Unexpected installed operator component")
    require(str(deployed_host) in receipt["components"] and str(BIN / "protocol.py") in receipt["components"],
            "Paired operator receipt does not cover the existing broker")
    if transaction.exists():
        root_owned(transaction, 0o600)
        require(json.loads(transaction.read_bytes()) == {"bundle": fingerprint}, "A different upgrade is pending")
    else:
        require(sha256(deployed_host) == plan["old_host"] or receipt["components"][str(deployed_host)] == plan["host.py"],
                "Installed host is not the expected version")
        atomic_state(transaction, {"bundle": fingerprint})
    adapter.verify(plan["base"])
    replace = trusted_program(BIN / "install-mode.py")["replace"]
    if os.path.lexists(operator):
        root_owned(operator, 0o644)
        require(sha256(operator) == plan["primary-only.py"], "A different primary operator exists")
    else:
        replace(operator, retained["primary-only.py"], 0o644)
    if sha256(deployed_host) != plan["host.py"]:
        replace(deployed_host, retained["host.py"], 0o644)
    # A previous Python process may already have read the former host file.
    # Hold the common lock through draining it and through arming the new fence.
    no_old_pair_process(deployed_host)
    directory = adapter.private / "primary-only"
    directory.mkdir(mode=0o700, exist_ok=True)
    root_owned(directory, 0o700, directory=True)
    flag = directory / "enabled.json"
    if flag.exists():
        root_owned(flag, 0o600)
        require(json.loads(flag.read_bytes())["role"] == "primary", "Wrong primary-only fence role")
    else:
        atomic_state(flag, {"role": "primary", "base": plan["base"], "bundle": fingerprint})
    receipt["components"].update({str(deployed_host): plan["host.py"], str(operator): plan["primary-only.py"]})
    atomic_state(installed, receipt)
    transaction.unlink()
    print(json.dumps({"role": "primary", "fence": True, "base": plan["base"], "bundle": fingerprint}))


def main():
    require(os.geteuid() == 0 and os.uname().nodename == "ip-ya-12" and len(sys.argv) == 3,
            "Expected the root operator on primary with a reviewed bundle")
    adapter = Adapter("primary")
    bundle = Path(sys.argv[1])
    require(bundle.is_absolute() and bundle.parent == adapter.private, "Use the private primary operator staging directory")
    fd = os.open(adapter.lock_file, os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, "rb") as stream:
        mode = os.fstat(fd)
        require(stat.S_ISREG(mode.st_mode) and mode.st_uid == 0 and not mode.st_mode & 0o022,
                "Unexpected deployment lock owner or mode")
        fcntl.flock(stream, fcntl.LOCK_EX | fcntl.LOCK_NB)
        install(adapter, bundle, sys.argv[2])


if __name__ == "__main__":
    main()
