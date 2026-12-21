"""Durable, two-host LK release protocol. The host adapters switch code only."""

import fcntl
import json
import os
from pathlib import Path
import re
import stat
import tempfile


ROLES = ("primary", "standby")
TERMINAL = {"aborted", "finished"}
AFTER_COMMIT = {"committed", "finished"}
HEX = re.compile(r"[a-f0-9]{40}")


class ReleaseError(RuntimeError):
    pass


def require(condition, message):
    if not condition:
        raise ReleaseError(message)


def validate_release(release):
    require(isinstance(release, dict) and set(release) == {"run", "number", "attempt", "sha"},
            "Invalid release identity")
    require(isinstance(release["sha"], str) and HEX.fullmatch(release["sha"]),
            "Invalid release SHA")
    require(all(type(release[key]) is int and 0 < release[key] < 2**63
                for key in ("run", "number", "attempt")), "Invalid Actions identity")
    return release


def sequence(release):
    return release["number"], release["attempt"]


def fsync_directory(path):
    fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def atomic_state(path, state):
    fd, pending = tempfile.mkstemp(prefix=".state-", dir=path.parent)
    try:
        with os.fdopen(fd, "w") as stream:
            json.dump(state, stream, sort_keys=True)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(pending, path)
        fsync_directory(path.parent)
    finally:
        Path(pending).unlink(missing_ok=True)


def proof(role, state, phase):
    return {"role": role, "release": state["release"], "base": state["base"], "phase": phase}


def check_pair(receipts, release, phase):
    require(isinstance(receipts, list) and len(receipts) == len(ROLES), "Both receipts are required")
    require(all(isinstance(receipt, dict) and set(receipt) == {"role", "release", "base", "phase"}
                and receipt["release"] == release and receipt["phase"] == phase
                and isinstance(receipt["base"], str) and HEX.fullmatch(receipt["base"])
                for receipt in receipts), "Receipt does not match the run, SHA or phase")
    require([receipt["role"] for receipt in receipts] == list(ROLES), "Both distinct roles are required")
    require(receipts[0]["base"] == receipts[1]["base"], "Hosts serve different baseline releases")
    return receipts[0]["base"]


class Host:
    def __init__(self, adapter, state_file, lock_file=None):
        self.adapter = adapter
        self.role = adapter.role
        self.state_file = Path(state_file)
        self.lock_file = lock_file or self.state_file.with_suffix(".lock")

    def call(self, operation, release, payload=None):
        validate_release(release)
        require(isinstance(operation, str) and operation in {"start", "prepare", "activate", "confirm",
                "verify", "commit", "finish", "decide-abort", "restore", "finish-abort", "status"},
                "Unknown phase")
        fd = os.open(self.lock_file, os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
        with os.fdopen(fd, "rb") as stream:
            mode = os.fstat(fd)
            require(stat.S_ISREG(mode.st_mode) and mode.st_uid == os.geteuid()
                    and not mode.st_mode & 0o022, "Invalid release lock")
            fcntl.flock(stream, fcntl.LOCK_EX | fcntl.LOCK_NB)
            self.adapter.check_mode()
            return self._call(operation, release, payload)

    def _call(self, operation, release, payload):
        current = json.loads(self.state_file.read_bytes()) if self.state_file.exists() else None
        state = current if current and current["release"] == release else None
        if operation == "status":
            if state is None:
                return {"role": self.role, "release": release, "phase": "absent"}
            return proof(self.role, state, state["phase"])

        if operation == "start":
            if state is None:
                if current is not None:
                    require(current["phase"] in TERMINAL, "Previous paired release still reserved")
                    require(sequence(release) > sequence(current["release"]), "Stale Actions attempt")
                self.adapter.authorize(release)
                base = self.adapter.active()
                self.adapter.health(base)
                state = {"release": release, "base": base}
                return self._save(state, "reserved")
            raise ReleaseError("Use recovery for this Actions attempt")

        if state is None and operation in {"decide-abort", "restore", "finish-abort"}:
            require(current is None or current["phase"] in TERMINAL, "Different release holds this host")
            if operation != "decide-abort":
                require(self.role == "standby" and isinstance(payload, dict) and payload.get("role") == "primary"
                        and payload.get("release") == release and payload.get("phase") == "abort-decided"
                        and isinstance(payload.get("base"), str) and HEX.fullmatch(payload["base"]),
                        "Standby requires the primary rollback baseline")
                self.adapter.verify(payload["base"])
            return {"role": self.role, "release": release, "phase": "absent"}
        require(state is not None, "No reservation for this release")
        phase = state["phase"]
        target = release["sha"]
        base = state["base"]

        if operation == "prepare":
            require(phase in {"reserved", "prepared"}, "Invalid phase for preparation")
            require(self.adapter.active() == base, "Active release changed during preparation")
            self.adapter.stage(release, base)
            self.adapter.ready(release, base)
            return self._save(state, "prepared")
        if operation == "activate":
            require(phase == "prepared", "Host has not been prepared")
            require(check_pair(payload, release, "prepared") == base, "Preparation baseline changed")
            require(self.adapter.active() == base, "Active release changed after preparation")
            self.adapter.ready(release, base)
            self._save(state, "activating")
            if target != base:
                self.adapter.switch(target)
            self.adapter.health(target)
            return self._save(state, "activated")
        if operation == "confirm":
            require(phase == "activated", "Host not activated")
            self._save(state, "confirming")
            self.adapter.confirm(target)
            return self._save(state, "confirmed")
        if operation == "verify":
            require(phase == "confirmed", "Host pointers not confirmed")
            self.adapter.verify(target)
            return proof(self.role, state, "verified")
        if operation == "commit":
            require(self.role == "primary" and phase == "confirmed", "Commit belongs to confirmed primary")
            require(check_pair(payload, release, "verified") == base, "Verified baseline changed")
            self.adapter.verify(target)
            return self._save(state, "committed")
        if operation == "finish":
            if self.role == "primary":
                require(phase in AFTER_COMMIT and payload == proof("standby", state, "finished"),
                        "Standby must finish first")
            else:
                require(phase in {"confirmed", "finished"} and payload == proof("primary", state, "committed"),
                        "Primary has not recorded the commit decision")
            return self._save(state, "finished")
        if operation == "decide-abort":
            require(self.role == "primary", "Only primary can decide")
            if phase in AFTER_COMMIT:
                return proof(self.role, state, phase)
            if phase not in {"abort-decided", "restoring", "restored", "aborted"}:
                state["interrupted_switch"] = phase in {"activating", "activated", "confirming", "confirmed"}
                self._save(state, "abort-decided")
            return proof(self.role, state, "abort-decided")
        if operation == "restore":
            require(isinstance(payload, dict) and payload.get("role") == "primary"
                    and payload.get("release") == release and payload.get("phase") == "abort-decided",
                    "Primary has not recorded the abort decision")
            require(phase not in AFTER_COMMIT and (self.role != "primary" or phase in {
                "abort-decided", "restoring", "restored", "aborted",
            }), "Rollback cannot supersede a commit decision")
            if phase == "aborted":
                self.adapter.verify(base)
                return proof(self.role, state, "aborted")
            active = self.adapter.active()
            require(active in {base, target}, "Unexpected active release during rollback")
            needs_restart = phase in {"activating", "activated", "confirming", "confirmed", "restoring"} or (
                phase == "abort-decided" and state["interrupted_switch"]
            )
            if needs_restart or active != base:
                self._save(state, "restoring")
                self.adapter.switch(base)
                self.adapter.confirm(base)
            self.adapter.verify(base)
            return self._save(state, "restored")
        if operation == "finish-abort":
            require(phase in {"restored", "aborted"}, "Rollback has not been verified")
            if self.role == "primary":
                require(isinstance(payload, dict) and payload.get("role") == "standby"
                        and payload.get("release") == release and payload.get("phase") in {"aborted", "absent"},
                        "Standby must close rollback first")
            return self._save(state, "aborted")
        raise ReleaseError("Unsupported phase")

    def _save(self, state, phase):
        state["phase"] = phase
        atomic_state(self.state_file, state)
        return proof(self.role, state, phase)


def release_pair(call, release):
    """Call the primary first for the global reservation, then prepare both."""
    call("primary", "start", release)
    try:
        call("standby", "start", release)
        prepared = [call(role, "prepare", release) for role in ROLES]
        check_pair(prepared, release, "prepared")
        # Give standby a chance to fail before disrupting the public site.
        for role in reversed(ROLES):
            call(role, "activate", release, prepared)
        for role in reversed(ROLES):
            call(role, "confirm", release)
        verified = [call(role, "verify", release) for role in ROLES]
        check_pair(verified, release, "verified")
        call("primary", "commit", release, verified)
    except Exception as error:
        reason = f": {error}" if isinstance(error, ReleaseError) else ""
        return recover_pair(call, release, f"Activation or preparation failed{reason}", error)
    return recover_pair(call, release)


def recover_pair(call, release, failure=None, cause=None):
    """Resume the exact attempt. An uncertain commit decision is never guessed."""
    try:
        decision = call("primary", "decide-abort", release)
    except Exception as error:
        raise ReleaseError("Primary decision unavailable. Keep both reservations and recover this run") from error
    if decision["phase"] in AFTER_COMMIT:
        try:
            committed = {**decision, "phase": "committed"}
            standby = call("standby", "finish", release, committed)
            call("primary", "finish", release, standby)
        except Exception as error:
            raise ReleaseError("Commit recorded. Retry closing the same run") from error
        return {"status": "success", "commit": release["sha"], "hosts": list(ROLES)}

    if decision["phase"] == "absent":
        require(failure is None, "No matching primary reservation")
        return {"status": "no-reservation", "commit": release["sha"]}
    require(decision["phase"] == "abort-decided", "Unexpected primary decision")
    errors = []
    for role in reversed(ROLES):
        try:
            call(role, "restore", release, decision)
        except Exception:
            errors.append(role)
    if errors:
        raise ReleaseError(f"Rollback needs inspection on {', '.join(errors)}. Reservation retained") from cause
    try:
        standby = call("standby", "finish-abort", release, decision)
        call("primary", "finish-abort", release, standby)
    except Exception as error:
        raise ReleaseError("Rollback health passed but cleanup needs recovery of this run") from error
    if failure:
        raise ReleaseError(f"{failure}. Previous versions verified") from cause
    return {"status": "rolled-back", "commit": release["sha"], "hosts": list(ROLES)}
