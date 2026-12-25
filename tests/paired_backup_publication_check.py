#!/usr/bin/env python3
"""Root-only Linux contract test in a disposable directory. No SQL or runtime credentials."""
import json
import os
from pathlib import Path
import tempfile
from datetime import datetime, timezone, timedelta
import sys
import hashlib

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "tools"))
from publish_paired_backups import publish


def fixture(store, hour, valid=True):
    stamp = hour.strftime("%Y%m%dT%H%M%SZ") + "-abcdef12"
    folder = store / stamp
    folder.mkdir(mode=0o700)
    content = b"fixture only"
    (folder / "lk.sql.gz").write_bytes(content)
    meta = dict(snapshot=stamp, schemas={"app": {}, "cache": {}},
                sha256=hashlib.sha256(content).hexdigest())
    (folder / "manifest.json").write_text(json.dumps(dict(**meta, size=len(content))))
    (folder / "verified.json").write_text(json.dumps(dict(**meta, isolated_restore=valid)))
    return folder


if __name__ == "__main__":
    if os.getuid() != 0:
        raise SystemExit("Run in a disposable Linux environment as root")
    with tempfile.TemporaryDirectory() as work:
        source = Path(work) / "source"
        target = Path(work) / "published"
        source.mkdir(mode=0o700)
        now = datetime.now(timezone.utc).replace(microsecond=0)
        current = fixture(source, now)
        expired = fixture(source, now - timedelta(hours=24))
        fixture(source, now - timedelta(hours=1), False)
        (source / ".pending").mkdir(mode=0o700)
        fixture(source / ".pending", now - timedelta(hours=2))
        malformed = fixture(source, now - timedelta(hours=3))
        (malformed / "verified.json").write_text("{")
        for _ in range(2):
            publish(source, target, 65534, now)
            assert list(target.iterdir()) == [target / current.name]
            for f in current.iterdir():
                link = target / current.name / f.name
                assert link.samefile(f) and link.stat().st_mode & 0o777 == 0o640
        assert source.stat().st_mode & 0o777 == 0o700
        assert target.stat().st_mode & 0o777 == 0o750
        unsafe = fixture(source, now - timedelta(hours=4))
        (unsafe / "lk.sql.gz").unlink()
        (unsafe / "lk.sql.gz").symlink_to(current / "lk.sql.gz")
        publish(source, target, 65534, now)
        assert not (target / unsafe.name).exists()
        corrupt = fixture(source, now - timedelta(hours=5))
        (corrupt / "lk.sql.gz").write_bytes(b"fixture fake")
        try:
            publish(source, target, 65534, now)
        except ValueError as exc:
            assert "checksum" in str(exc)
        else:
            raise AssertionError("Corrupt archive published")
        assert not (target / corrupt.name).exists()
        publish(source, target, 65534, now + timedelta(hours=24))
        assert not list(target.iterdir()) and expired.is_dir()
        assert (current / "lk.sql.gz").read_bytes() == b"fixture only"
    print("Paired backup publication OK")
