"""GitHub runner for the paired LK code release. Uses pinned restricted SSH keys."""

import argparse
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile

from protocol import ReleaseError, ROLES, recover_pair, release_pair, require, validate_release


class Ssh:
    def __init__(self, directory, role):
        self.role = role
        prefix = "LK_PAIR_" + role.upper() + "_"
        host = os.environ[prefix + "HOST"]
        port = os.environ.get(prefix + "PORT") or "22"
        user = os.environ[prefix + "USER"]
        require(re.fullmatch(r"[a-z0-9][a-z0-9.-]{0,252}", host) and re.fullmatch(r"[1-9][0-9]{0,4}", port)
                and int(port) <= 65535 and re.fullmatch(r"[a-z][a-z0-9-]{0,31}", user), "Invalid SSH target")
        key = directory / f"{role}.key"
        known_hosts = directory / f"{role}.known_hosts"
        for path, suffix in ((key, "KEY"), (known_hosts, "KNOWN_HOSTS")):
            fd = os.open(path, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
            with os.fdopen(fd, "w") as stream:
                stream.write(os.environ[prefix + suffix].strip() + "\n")
        self.target = [
            "ssh", "-T", "-p", port, "-i", str(key),
            "-o", "BatchMode=yes", "-o", "IdentitiesOnly=yes", "-o", "StrictHostKeyChecking=yes",
            "-o", f"UserKnownHostsFile={known_hosts}", "-o", "GlobalKnownHostsFile=/dev/null",
            "-o", "ConnectTimeout=12", "-o", "ServerAliveInterval=15", "-o", "ServerAliveCountMax=2",
            f"{user}@{host}", "paired-release",
        ]
        self.knock_ports = os.environ.get(prefix + "KNOCK", "").split()
        require(not self.knock_ports or (len(self.knock_ports) == 3 and
                all(re.fullmatch(r"[1-9][0-9]{0,4}", value) and int(value) <= 65535
                    for value in self.knock_ports)), "Invalid knock configuration")
        self.host = host

    def call(self, operation, release, payload=None):
        for port in self.knock_ports:
            subprocess.run(["curl", "-4", "--noproxy", "*", "--silent", "--output", "/dev/null",
                            "--connect-timeout", "0.6", "--max-time", "0.8", f"http://{self.host}:{port}/"],
                           check=False, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=2)
        content = (json.dumps({"operation": operation, "release": release, "payload": payload}) + "\n").encode()
        try:
            result = subprocess.run(self.target, input=content, capture_output=True, timeout=380)
            value = json.loads(result.stdout)
        except (ValueError, OSError, subprocess.SubprocessError) as error:
            raise ReleaseError(f"{self.role} {operation}: no verified SSH response") from error
        if result.returncode:
            reason = value.get("error", "") if isinstance(value, dict) else ""
            if not isinstance(reason, str) or not re.fullmatch(r"[a-zA-Z0-9 ,.'-]{1,120}", reason):
                reason = "host rejected the operation"
            raise ReleaseError(f"{self.role} {operation}: {reason}")
        require(isinstance(value, dict) and value.get("role") == self.role and value.get("release") == release,
                f"{self.role} {operation}: mismatched host response")
        print(f"{self.role} {operation}: {value.get('phase')}", flush=True)
        return value


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--recover", nargs=4, metavar=("RUN_ID", "RUN_NUMBER", "ATTEMPT", "SHA"))
    args = parser.parse_args()
    if args.recover:
        run, number, attempt, sha = args.recover
    else:
        run, number, attempt, sha = (os.environ[key] for key in
            ("GITHUB_RUN_ID", "GITHUB_RUN_NUMBER", "GITHUB_RUN_ATTEMPT", "GITHUB_SHA"))
    release = validate_release({"run": int(run), "number": int(number), "attempt": int(attempt), "sha": sha})
    with tempfile.TemporaryDirectory(prefix="lk-paired-release-") as directory:
        endpoints = {role: Ssh(Path(directory), role) for role in ROLES}

        def call(role, operation, identity, payload=None):
            return endpoints[role].call(operation, identity, payload)

        result = recover_pair(call, release) if args.recover else release_pair(call, release)
        print(json.dumps(result), flush=True)


if __name__ == "__main__":
    try:
        main()
    except ReleaseError as error:
        raise SystemExit(str(error)) from None
