"""One-host LK release rehearsal, with a real symlink, read-only DB and HTTP/WS checks."""

import base64
from contextlib import closing
import hashlib
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import importlib.util
import json
import os
from pathlib import Path
import sqlite3
import stat
import sys
import tempfile
from threading import Thread
from types import SimpleNamespace
import unittest
from unittest.mock import patch


DEPLOY = Path(__file__).resolve().parents[1] / "deploy"
sys.path.insert(0, str(DEPLOY / "paired-release"))
import host
from protocol import Host, ReleaseError, recover_pair, release_pair


def load(name, path):
    spec = importlib.util.spec_from_file_location(name, path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


primary = load("primary_only", DEPLOY / "paired-release/primary-only.py")
receiver = load("qa_receiver", DEPLOY / "release_receiver.py")
BASE, TARGET = "a" * 40, "b" * 40
APPROVAL = {"base": BASE, "branch": "codex/ezz-approved", "release": {
    "run": 100, "number": 50, "attempt": 2, "sha": TARGET,
}, "artifact": {"id": 800, "digest": "c" * 64}, "archive_sha256": "d" * 64}
IDENTITY = APPROVAL["release"]


class Rehearsal(host.Adapter):
    def __init__(self, path):
        self.root = path
        self.private = path / "private"
        self.private.mkdir()
        self.pointer = path / "current"
        self.releases = path / "releases"
        for sha in (BASE, TARGET):
            (self.releases / sha).mkdir(parents=True)
        self.pointer.symlink_to(self.releases / BASE)
        receiver.ROOT = path
        self.primary = True
        self.role = "primary"
        self.switches = []
        self.preflight_error = False
        self.final_error = False
        self.interrupt = False
        self.db = path / "scope.sqlite"
        with sqlite3.connect(self.db) as db:
            db.execute("CREATE TABLE scope (identity TEXT)")
            db.execute("INSERT INTO scope VALUES ('primary-qa')")

    def bind_http(self, port):
        receiver.PUBLIC_URL = f"http://127.0.0.1:{port}"
        self.receiver = {"health": receiver.health, "PUBLIC_URL": receiver.PUBLIC_URL}

    def authorize(self, release):
        if release != IDENTITY:
            raise ReleaseError("Unverified rehearsal run")

    def stage(self, release, base):
        if self.preflight_error:
            raise ReleaseError("Missing rehearsal migration receipt")

    def ready(self, release, base):
        self.verify(base)

    def switch(self, sha):
        receiver.activate(self.releases / sha)
        self.switches.append(sha)
        if sha == TARGET and self.interrupt:
            raise KeyboardInterrupt

    def database_scope(self):
        with closing(sqlite3.connect(self.db.as_uri() + "?mode=ro", uri=True)) as db:
            self.db_scope = db.execute("SELECT identity FROM scope").fetchone()[0]
        if self.db_scope != "primary-qa" or (self.final_error and self.active() == TARGET):
            raise ReleaseError("Rehearsal final database verification failed")


class PrimaryReleaseTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        root = Path(temp.name)
        if os.geteuid() != 0:
            def rehearsal_owned(path, mode=None, directory=False):
                self.assertTrue(path.resolve().is_relative_to(root))
                info = path.lstat()
                expected_kind = stat.S_ISDIR if directory else stat.S_ISREG
                self.assertTrue(expected_kind(info.st_mode))
                self.assertEqual(info.st_uid, os.geteuid())
                self.assertFalse(info.st_mode & 0o022)
                if mode is not None:
                    self.assertEqual(stat.S_IMODE(info.st_mode), mode)

            for module in (host, primary):
                owner = patch.object(module, "root_owned", rehearsal_owned)
                owner.start()
                self.addCleanup(owner.stop)
        fixture = self.fixture = Rehearsal(root)

        class Handler(BaseHTTPRequestHandler):
            def do_GET(self):
                path = self.path.partition("?")[0]
                if path == "/ws":
                    nonce = self.headers["Sec-WebSocket-Key"]
                    digest = hashlib.sha1((nonce + "258EAFA5-E914-47DA-95CA-C5AB0DC85B11").encode()).digest()
                    self.send_response(101)
                    self.send_header("Sec-WebSocket-Accept", base64.b64encode(digest).decode())
                    self.end_headers()
                    return
                responses = {"/api/health": '{"marker":"dltk-v3-server-v1","database":"ready"}',
                             "/assets/deployment-version.json": json.dumps({"commit": fixture.active()}),
                             "/login": "test login", "/assets/workspace-paths.js": "test JS"}
                self.send_response(200)
                self.send_header("Content-Type", "text/plain")
                self.end_headers()
                self.wfile.write(responses[path].encode())

            def log_message(self, _format, *args):
                pass

        http = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        thread = Thread(target=http.serve_forever, daemon=True)
        thread.start()
        self.addCleanup(http.server_close)
        self.addCleanup(thread.join, timeout=2)
        self.addCleanup(http.shutdown)
        fixture.bind_http(http.server_port)
        self.controller = primary.PrimaryRelease(fixture, fixture.private)
        self.db_digest = host.sha256(fixture.db)

    def tearDown(self):
        self.assertEqual(self.db_digest, host.sha256(self.fixture.db))

    def test_exact_release_and_recovery_of_lost_success_response(self):
        result = self.controller.deploy(APPROVAL)
        self.assertEqual(result["phase"], "finished")
        self.assertEqual(self.fixture.active(), TARGET)
        self.assertEqual(self.controller.recover(IDENTITY), result)
        self.assertEqual(self.fixture.switches, [TARGET])
        with self.assertRaisesRegex(ReleaseError, "cannot be replayed"):
            self.controller.deploy(APPROVAL)

    def test_failed_preflight_keeps_pointer_and_checks_baseline(self):
        self.fixture.preflight_error = True
        with self.assertRaisesRegex(ReleaseError, "migration receipt.*Previous release verified"):
            self.controller.deploy(APPROVAL)
        self.assertEqual(self.controller.recover(IDENTITY)["phase"], "aborted")
        self.assertEqual(self.fixture.switches, [])
        self.assertEqual(self.fixture.active(), BASE)

    def test_failed_final_verification_restores_serving_sha(self):
        self.fixture.final_error = True
        with self.assertRaisesRegex(ReleaseError, "final database verification.*Previous release verified"):
            self.controller.deploy(APPROVAL)
        self.assertEqual(self.fixture.switches, [TARGET, BASE])
        self.assertEqual(self.fixture.active(), BASE)
        self.assertEqual(self.controller.recover(IDENTITY)["phase"], "aborted")

    def test_interruption_after_pointer_switch_requires_exact_recovery(self):
        self.fixture.interrupt = True
        with self.assertRaises(KeyboardInterrupt):
            self.controller.deploy(APPROVAL)
        self.assertEqual(self.fixture.active(), TARGET)
        with self.assertRaisesRegex(ReleaseError, "exact primary-only attempt"):
            self.controller.recover({**IDENTITY, "attempt": 3})
        with self.assertRaisesRegex(ReleaseError, "Previous primary-only attempt"):
            self.controller.deploy(APPROVAL)
        self.assertEqual(self.controller.recover(IDENTITY)["phase"], "aborted")
        self.assertEqual(self.fixture.switches, [TARGET, BASE])

    def test_terminal_write_failure_before_replace_restores(self):
        save = self.controller.save

        def fail_before(state, phase):
            if phase == "finished":
                raise OSError("rehearsal journal write fault")
            return save(state, phase)

        with patch.object(self.controller, "save", side_effect=fail_before):
            with self.assertRaisesRegex(ReleaseError, "Previous release verified"):
                self.controller.deploy(APPROVAL)
        self.assertEqual(self.controller.recover(IDENTITY)["phase"], "aborted")
        self.assertEqual(self.fixture.switches, [TARGET, BASE])

    def test_terminal_write_failure_after_replace_confirms_same_release(self):
        save = self.controller.save

        def fail_after(state, phase):
            save(state, phase)
            if phase == "finished":
                raise OSError("rehearsal lost journal write response")

        with patch.object(self.controller, "save", side_effect=fail_after):
            result = self.controller.deploy(APPROVAL)
        self.assertEqual(result["phase"], "finished")
        self.assertEqual(self.controller.recover(IDENTITY), result)
        self.assertEqual(self.fixture.switches, [TARGET])

    @unittest.skipUnless(getattr(os, "geteuid", lambda: None)() == 0, "root operator rehearsal")
    def test_pair_start_and_recovery_stop_at_primary_fence(self):
        flag = self.fixture.private / "enabled"
        flag.write_text("primary\n")
        flag.chmod(0o600)
        (self.fixture.private / "primary-only").mkdir()
        calls = []

        def call(role, action, release, body=None):
            calls.append(role)
            self.assertEqual(role, "primary")
            return Host(self.fixture, self.fixture.private / "pair.json").call(action, release, body)

        with self.assertRaisesRegex(ReleaseError, "Primary-only mode"):
            release_pair(call, IDENTITY)
        with self.assertRaisesRegex(ReleaseError, "Primary decision unavailable"):
            recover_pair(call, IDENTITY)
        self.assertEqual(calls, ["primary", "primary"])

    def test_shared_lock_rejects_another_operator(self):
        path = self.fixture.private / "lock"
        with primary.operator_lock(path):
            with self.assertRaises(BlockingIOError):
                with primary.operator_lock(path):
                    self.fail("Two operators hold the same lock")


class ApprovalTest(unittest.TestCase):
    def test_approval_names_an_exact_explicit_branch_and_ci_artifact(self):
        self.assertEqual(primary.approval_scope(APPROVAL), APPROVAL)
        for changes in ({"branch": "main"}, {"branch": "codex/foo..HEAD"}, {"base": TARGET},
                        {"archive_sha256": "bad"}):
            with self.subTest(changes=changes), self.assertRaises(ReleaseError):
                primary.approval_scope({**APPROVAL, **changes})

    def test_only_exact_checked_attempt_can_authorize(self):
        adapter = primary.PrimaryAdapter.__new__(primary.PrimaryAdapter)
        adapter.approval = APPROVAL
        adapter.project = SimpleNamespace(repository="test/lk", workflow="check.yml")
        run = {"id": 100, "run_number": 50, "run_attempt": 2, "head_sha": TARGET,
               "head_repository": {"full_name": "test/lk"}, "head_branch": "codex/ezz-approved",
               "path": ".github/workflows/check.yml", "event": "workflow_dispatch",
               "status": "completed", "conclusion": "success"}
        artifact = {"name": f"dltk-v3-release-{TARGET}", "id": 800, "digest": "sha256:" + "c" * 64,
                    "workflow_run": {"head_sha": TARGET}, "expired": False}
        adapter.sync = {"github": lambda _, route: {"artifacts": [artifact]} if route.endswith("/artifacts") else run,
                        "build_result": lambda _, result, attempt: attempt == 2}
        adapter.check_main = lambda release: self.assertEqual(release, IDENTITY)
        adapter.authorize(IDENTITY)
        adapter.sync["build_result"] = lambda _, result, attempt: attempt == 1
        with self.assertRaisesRegex(ReleaseError, "exact Actions check"):
            adapter.authorize(IDENTITY)
        adapter.sync["build_result"] = lambda *args: True
        artifact["id"] = 801
        with self.assertRaisesRegex(ReleaseError, "artifact .* differs"):
            adapter.authorize(IDENTITY)


@unittest.skipUnless(getattr(os, "geteuid", lambda: None)() == 0, "root operator rehearsal")
class InstallerTest(unittest.TestCase):
    def test_installer_keeps_pair_marker_and_arms_fence_on_exact_primary_base(self):
        installer = load("primary_installer", DEPLOY / "paired-release/install-primary-only.py")
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            installed, private, bundle = (root / part for part in ("operator", "private", "bundle"))
            for path in (installed, private, bundle):
                path.mkdir(mode=0o700)
            old_host = installed / "host.py"
            old_host.write_text("# previous host\n")
            protocol = installed / "protocol.py"
            protocol.write_text("# existing protocol\n")
            (installed / "install-mode.py").write_bytes((DEPLOY / "paired-release/install-mode.py").read_bytes())
            paired = private / "enabled"
            paired.write_text("primary\n")
            paired.chmod(0o600)
            from protocol import atomic_state
            atomic_state(private / "installed.json", {"role": "primary", "components": {
                str(old_host): host.sha256(old_host), str(protocol): host.sha256(protocol),
            }, "legacy": {}})
            plan = {"old_host": host.sha256(old_host), "base": BASE}
            for name in ("host.py", "primary-only.py"):
                payload = bundle / name
                payload.write_bytes((DEPLOY / "paired-release" / name).read_bytes())
                payload.chmod(0o600)
                plan[name] = host.sha256(payload)
            manifest = bundle / "manifest.json"
            atomic_state(manifest, plan)
            adapter = SimpleNamespace(private=private, verify=lambda sha: self.assertEqual(sha, BASE))
            previous_replace = installer.trusted_program(installed / "install-mode.py")["replace"]

            def fail_before_host(path, contents, mode):
                if path == old_host:
                    raise OSError("interrupted before host replacement")
                return previous_replace(path, contents, mode)

            with patch.object(installer, "BIN", installed), patch.object(installer, "trusted_program",
                                                                         return_value={"replace": fail_before_host}):
                with self.assertRaisesRegex(OSError, "before host replacement"):
                    installer.install(adapter, bundle, host.sha256(manifest))
                self.assertTrue((private / "primary-only-installing.json").exists())
                self.assertEqual(host.sha256(old_host), plan["old_host"])
                # The old broker still rejects this value and the legacy receiver sees the marker.
                self.assertEqual(paired.read_text().strip(), "primary-only:" + host.sha256(manifest))
            with patch.object(installer, "BIN", installed):
                installer.install(adapter, bundle, host.sha256(manifest))
                installer.install(adapter, bundle, host.sha256(manifest))
            self.assertEqual(paired.read_text().strip(), "primary-only:" + host.sha256(manifest))
            self.assertTrue((private / "primary-only/enabled.json").is_file())
            self.assertFalse((private / "primary-only-installing.json").exists())
            self.assertEqual(host.sha256(old_host), plan["host.py"])


if __name__ == "__main__":
    unittest.main()
