"""Paired-release exercise with two durable host journals and no production endpoints."""

import fcntl
import hashlib
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch
import subprocess
import sys


sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "deploy/paired-release"))
from host import migration_set, root_migration_review
from protocol import Host, ReleaseError, ROLES, recover_pair, release_pair


BASE = "b" * 40
TARGET = "a" * 40
IDENTITY = {"run": 11, "number": 7, "attempt": 1, "sha": TARGET}


class Fixture:
    def __init__(self, role, events):
        self.role = role
        self.events = events
        self.serving = BASE
        self.migrations_ready = True
        self.activation_failure = False
        self.rollback_failure = False
        self.healthy = True
        self.confirm_failure = False
        self.final_health_failure = False
        self.confirmed_sha = BASE

    def active(self):
        return self.serving

    def check_mode(self):
        pass

    def authorize(self, release):
        if release["run"] != IDENTITY["run"]:
            raise ReleaseError("Unverified Actions run")

    def stage(self, release, base):
        self.events.append((self.role, "stage"))

    def ready(self, release, base):
        self.events.append((self.role, "ready"))
        if not self.migrations_ready:
            raise ReleaseError("Missing migration receipt")

    def switch(self, sha):
        self.events.append((self.role, "switch", sha))
        self.serving = sha
        if sha == TARGET and self.activation_failure:
            raise ReleaseError("Restart failed after switch")
        if sha == BASE and self.rollback_failure:
            self.healthy = False

    def health(self, sha):
        if self.serving != sha or not self.healthy:
            raise ReleaseError("Unhealthy fixture")

    def confirm(self, sha):
        self.events.append((self.role, "confirm", sha))
        self.confirmed_sha = sha
        if sha == TARGET and self.confirm_failure:
            raise ReleaseError("Recovery pointer write failed after switch")

    def verify(self, sha):
        self.health(sha)
        if self.confirmed_sha != sha or (sha == TARGET and self.final_health_failure):
            raise ReleaseError("Unhealthy final verification")


class PairTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.directory = Path(self.temp.name)
        self.events = []
        self.adapters = {role: Fixture(role, self.events) for role in ROLES}

    def call(self, role, operation, release, payload=None):
        # New object on each call exercises the on-disk recovery contract.
        host = Host(self.adapters[role], self.directory / f"{role}.json")
        return host.call(operation, release, payload)

    def state(self, role, identity=IDENTITY):
        return self.call(role, "status", identity)["phase"]

    def test_only_success_after_both_ready_and_verified(self):
        result = release_pair(self.call, IDENTITY)
        self.assertEqual(result, {"status": "success", "commit": TARGET, "hosts": list(ROLES)})
        first_switch = self.events.index(("standby", "switch", TARGET))
        self.assertIn(("primary", "ready"), self.events[:first_switch])
        self.assertIn(("standby", "ready"), self.events[:first_switch])
        self.assertEqual([self.state(role) for role in ROLES], ["finished", "finished"])
        self.assertEqual([self.adapters[role].serving for role in ROLES], [TARGET, TARGET])

    def test_missing_migration_on_either_site_keeps_both_old(self):
        for role in ROLES:
            with self.subTest(role=role):
                identity = {**IDENTITY, "attempt": 1 + ROLES.index(role)}
                self.adapters[role].migrations_ready = False
                with self.assertRaisesRegex(ReleaseError, "Previous versions verified"):
                    release_pair(self.call, identity)
                self.assertNotIn("switch", [event[1] for event in self.events])
                self.assertEqual(self.state("primary", identity), "aborted")
                self.adapters[role].migrations_ready = True

    def test_primary_failure_after_standby_rolls_back_both(self):
        self.adapters["primary"].activation_failure = True
        with self.assertRaisesRegex(ReleaseError, "Previous versions verified"):
            release_pair(self.call, IDENTITY)
        self.assertEqual([self.adapters[role].serving for role in ROLES], [BASE, BASE])
        self.assertEqual([event for event in self.events if event[1] == "switch"], [
            ("standby", "switch", TARGET), ("primary", "switch", TARGET),
            ("standby", "switch", BASE), ("primary", "switch", BASE),
        ])

    def test_standby_failure_leaves_primary_on_base(self):
        self.adapters["standby"].activation_failure = True
        with self.assertRaisesRegex(ReleaseError, "Previous versions verified"):
            release_pair(self.call, IDENTITY)
        self.assertNotIn(("primary", "switch", TARGET), self.events)
        self.assertEqual(self.adapters["standby"].serving, BASE)

    def test_unhealthy_rollback_retains_global_reservation(self):
        self.adapters["primary"].activation_failure = True
        self.adapters["standby"].rollback_failure = True
        with self.assertRaisesRegex(ReleaseError, "Rollback needs inspection"):
            release_pair(self.call, IDENTITY)
        self.assertEqual(self.adapters["primary"].serving, BASE)
        self.assertNotIn(self.state("primary"), {"aborted", "finished"})
        newer = {**IDENTITY, "attempt": 2}
        with self.assertRaisesRegex(ReleaseError, "still reserved"):
            self.call("primary", "start", newer)

        self.adapters["standby"].rollback_failure = False
        self.adapters["standby"].healthy = True
        self.assertEqual(recover_pair(self.call, IDENTITY)["status"], "rolled-back")
        self.assertEqual(self.state("primary"), "aborted")

    def test_lost_commit_reply_uses_durable_decision(self):
        def disconnect(role, operation, release, payload=None):
            value = self.call(role, operation, release, payload)
            if operation == "commit":
                raise OSError("disconnected after write")
            return value
        self.assertEqual(release_pair(disconnect, IDENTITY)["status"], "success")
        self.assertNotIn(("primary", "switch", BASE), self.events)

    def test_lost_activation_reply_restores_both(self):
        def disconnect(role, operation, release, payload=None):
            value = self.call(role, operation, release, payload)
            if operation == "activate" and role == "primary":
                raise OSError("reply lost")
            return value
        with self.assertRaisesRegex(ReleaseError, "Previous versions verified"):
            release_pair(disconnect, IDENTITY)
        self.assertEqual([self.adapters[role].serving for role in ROLES], [BASE, BASE])

    def test_unreachable_commit_status_fails_closed_then_resumes(self):
        def disconnect(role, operation, release, payload=None):
            if operation == "decide-abort":
                raise OSError("primary unavailable")
            return self.call(role, operation, release, payload)
        with self.assertRaisesRegex(ReleaseError, "decision unavailable"):
            release_pair(disconnect, IDENTITY)
        self.assertEqual(self.state("primary"), "committed")
        self.assertEqual(self.state("standby"), "confirmed")
        self.assertEqual(recover_pair(self.call, IDENTITY)["status"], "success")

    def test_no_bypass_when_receipts_bind_to_wrong_sha_or_one_host(self):
        prepared = []
        for role in ROLES:
            self.call(role, "start", IDENTITY)
            prepared.append(self.call(role, "prepare", IDENTITY))
        with self.assertRaisesRegex(ReleaseError, "Both receipts"):
            self.call("standby", "activate", IDENTITY, prepared[:1])
        wrong = {**prepared[0], "release": {**IDENTITY, "sha": BASE}}
        with self.assertRaisesRegex(ReleaseError, "does not match"):
            self.call("standby", "activate", IDENTITY, [wrong, prepared[1]])
        self.assertNotIn("switch", [event[1] for event in self.events])

    def test_migrations_are_rechecked_before_switch(self):
        for role in ROLES:
            self.call(role, "start", IDENTITY)
        prepared = [self.call(role, "prepare", IDENTITY) for role in ROLES]
        self.adapters["standby"].migrations_ready = False
        with self.assertRaisesRegex(ReleaseError, "Missing migration receipt"):
            self.call("standby", "activate", IDENTITY, prepared)
        self.assertNotIn("switch", [event[1] for event in self.events])

    def test_primary_global_lock_and_stale_sequence(self):
        release_pair(self.call, IDENTITY)
        with self.assertRaisesRegex(ReleaseError, "Stale"):
            self.call("primary", "start", {**IDENTITY, "number": 6})
        newer = {**IDENTITY, "number": 8}
        self.call("primary", "start", newer)
        with self.assertRaisesRegex(ReleaseError, "still reserved"):
            self.call("primary", "start", {**IDENTITY, "number": 9})
        with (self.directory / "primary.lock").open("rb") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            with self.assertRaises(BlockingIOError):
                self.call("primary", "status", newer)

    def test_same_attempt_cannot_start_a_second_coordinator(self):
        self.call("primary", "start", IDENTITY)
        with self.assertRaisesRegex(ReleaseError, "Use recovery"):
            release_pair(self.call, IDENTITY)
        self.assertEqual(self.state("primary"), "reserved")
        self.assertEqual(self.state("standby"), "absent")

    def test_finalization_failure_preserves_commit_without_rollback(self):
        def disconnect(role, operation, release, payload=None):
            if role == "standby" and operation == "finish":
                raise OSError("could not connect")
            return self.call(role, operation, release, payload)
        with self.assertRaisesRegex(ReleaseError, "Commit recorded"):
            release_pair(disconnect, IDENTITY)
        self.assertEqual([self.adapters[role].serving for role in ROLES], [TARGET, TARGET])
        self.assertEqual(self.state("primary"), "committed")
        self.assertEqual(recover_pair(self.call, IDENTITY)["status"], "success")

    def test_abort_decision_fences_late_commit_before_any_restore(self):
        for role in ROLES:
            self.call(role, "start", IDENTITY)
        prepared = [self.call(role, "prepare", IDENTITY) for role in ROLES]
        for role in reversed(ROLES):
            self.call(role, "activate", IDENTITY, prepared)
        for role in reversed(ROLES):
            self.call(role, "confirm", IDENTITY)
        verified = [self.call(role, "verify", IDENTITY) for role in ROLES]
        with self.assertRaisesRegex(ReleaseError, "recorded the abort"):
            self.call("standby", "restore", IDENTITY)

        def racing_commit(role, operation, release, payload=None):
            value = self.call(role, operation, release, payload)
            if operation == "decide-abort":
                self.assertEqual(value["phase"], "abort-decided")
                with self.assertRaisesRegex(ReleaseError, "Commit belongs to confirmed primary"):
                    self.call("primary", "commit", release, verified)
            return value

        self.assertEqual(recover_pair(racing_commit, IDENTITY)["status"], "rolled-back")
        self.assertEqual([self.adapters[role].serving for role in ROLES], [BASE, BASE])

    def test_release_number_is_authorized_before_creating_reservation(self):
        with self.assertRaisesRegex(ReleaseError, "Unverified Actions run"):
            self.call("primary", "start", {**IDENTITY, "run": 4345, "number": 1234})
        self.assertFalse((self.directory / "primary.json").exists())
        self.assertEqual(release_pair(self.call, IDENTITY)["status"], "success")

    def test_committed_recovery_only_closes_journals(self):
        def disconnect(role, operation, release, payload=None):
            if role == "standby" and operation == "finish":
                raise OSError("standby restarting")
            return self.call(role, operation, release, payload)
        with self.assertRaisesRegex(ReleaseError, "Commit recorded"):
            release_pair(disconnect, IDENTITY)
        events = self.events.copy()
        self.adapters["standby"].healthy = False
        self.assertEqual(recover_pair(self.call, IDENTITY)["status"], "success")
        self.assertEqual(self.events, events)
        self.assertEqual(self.adapters["standby"].confirmed_sha, TARGET)

    def test_confirm_or_final_health_failure_restores_both_after_switch(self):
        for index, attribute in enumerate(("confirm_failure", "final_health_failure"), 1):
            with self.subTest(attribute=attribute):
                identity = {**IDENTITY, "attempt": index}
                setattr(self.adapters["standby"], attribute, True)
                self.events.clear()
                with self.assertRaisesRegex(ReleaseError, "Previous versions verified"):
                    release_pair(self.call, identity)
                for role in ROLES:
                    self.assertIn((role, "switch", TARGET), self.events)
                    self.assertEqual(self.adapters[role].serving, BASE)
                    self.assertEqual(self.adapters[role].confirmed_sha, BASE)
                    self.assertEqual(self.state(role, identity), "aborted")
                setattr(self.adapters["standby"], attribute, False)

    def test_differing_baseline_is_rejected(self):
        self.adapters["standby"].serving = self.adapters["standby"].confirmed_sha = "c" * 40
        with self.assertRaisesRegex(ReleaseError, "Previous versions verified"):
            release_pair(self.call, IDENTITY)
        self.assertNotIn("switch", [event[1] for event in self.events])

    def test_absent_standby_requires_real_baseline_health_before_releasing_primary(self):
        self.adapters["standby"].healthy = False
        with self.assertRaisesRegex(ReleaseError, "Rollback needs inspection on standby"):
            release_pair(self.call, IDENTITY)
        self.assertEqual(self.state("standby"), "absent")
        self.assertEqual(self.state("primary"), "restored")
        self.adapters["standby"].healthy = True
        self.assertEqual(recover_pair(self.call, IDENTITY)["status"], "rolled-back")
        self.assertEqual(self.state("primary"), "aborted")

    def test_recover_without_a_reservation_is_a_no_op(self):
        self.assertEqual(recover_pair(self.call, IDENTITY)["status"], "no-reservation")
        self.assertEqual(self.events, [])

    def test_no_op_release_only_checks(self):
        result = release_pair(self.call, {**IDENTITY, "sha": BASE})
        self.assertEqual(result["status"], "success")
        self.assertNotIn("switch", [event[1] for event in self.events])


class MigrationDiffTest(unittest.TestCase):
    def test_exact_git_diff_hashes_deleted_and_modified_sql(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            def git(*args):
                return subprocess.check_output(["git", "-C", root, *args], stderr=subprocess.DEVNULL).strip()
            git("init", "--quiet")
            git("config", "user.email", "fixture@example.test")
            git("config", "user.name", "Fixture")
            (root / "deploy").mkdir()
            (root / "deploy/obsolete.sql").write_bytes(b"SELECT 0;\n")
            git("add", ".")
            git("commit", "-qm", "base")
            base = git("rev-parse", "HEAD").decode()
            (root / "deploy/obsolete.sql").unlink()
            (root / "deploy/next.sql").write_bytes(b"SELECT 1;\n")
            (root / "deploy/app.py").write_text("pass\n")
            git("add", "-A")
            git("commit", "-qm", "candidate")
            commit = git("rev-parse", "HEAD").decode()

            self.assertEqual(migration_set(root, base, commit), {
                "deploy/next.sql": hashlib.sha256(b"SELECT 1;\n").hexdigest(),
                "deploy/obsolete.sql": "removed",
            })

    def test_migration_review_is_bound_to_runtime_and_checked_backup(self):
        with tempfile.TemporaryDirectory() as temp:
            private = Path(temp)
            directory = private / "migration-reviews" / TARGET
            directory.mkdir(parents=True)
            migrations = {"deploy/next.sql": "4" * 64}
            runtime = "f" * 64
            for name in ("backup", "readback"):
                payload = directory / (name + ".payload")
                payload.write_bytes(name.encode())
                manifest = directory / (name + ".sha256")
                manifest.write_text(hashlib.sha256(payload.read_bytes()).hexdigest() + "  " + payload.name + "\n")
            receipt = {
                "role": "standby", "base": BASE, "target": TARGET, "runtime_sha256": runtime,
                "migration_sha256": migrations, "prior_code_compatible": True,
                "backup_manifest": hashlib.sha256((directory / "backup.sha256").read_bytes()).hexdigest(),
                "readback_manifest": hashlib.sha256((directory / "readback.sha256").read_bytes()).hexdigest(),
            }
            (directory / "review.json").write_text(json.dumps(receipt))
            # Ownership is tested on installation. This fixture tests the exact
            # readback and manifest checks under the ordinary CI account.
            with patch("host.root_owned"):
                root_migration_review(private, "standby", BASE, TARGET, runtime, migrations)
                with self.assertRaises(ReleaseError):
                    root_migration_review(private, "primary", BASE, TARGET, runtime, migrations)
                with self.assertRaises(ReleaseError):
                    root_migration_review(private, "standby", BASE, TARGET, "e" * 64, migrations)
                (directory / "backup.payload").unlink()
                with self.assertRaises(subprocess.CalledProcessError):
                    root_migration_review(private, "standby", BASE, TARGET, runtime, migrations)
