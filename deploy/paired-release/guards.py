"""Render LK-only fences for the installed Debian legacy deployment programs.

Run on the operator's reviewed snapshots. This tool neither installs nor enables anything.
"""

import argparse
from pathlib import Path
import sys


FLAG = "/srv/dltk-rehearsal/20261221T080323Z-fe6d0ae6/published/lk/paired/enabled"


def render(name, source):
    edits = {
        "sync": (
            "def sync(project, requested_run=None):\n",
            '    if project.directory.name == "lk" and os.path.lexists(' + repr(FLAG) + "):\n"
            '        print("lk: legacy sync is disabled in paired mode", flush=True)\n'
            "        return False\n",
        ),
        "publish": (
            "def release_project(project):\n",
            '    if project == "lk" and os.path.lexists(' + repr(FLAG) + "):\n"
            '        print("lk: legacy publish is disabled in paired mode", flush=True)\n'
            "        return\n",
        ),
        "from-actions": (
            "        fcntl.flock(lock, fcntl.LOCK_EX)\n",
            '        if project == "lk" and os.path.lexists(' + repr(FLAG) + "):\n"
            '            raise RuntimeError("Legacy LK release is disabled in paired mode")\n',
        ),
    }
    prefix, guard = edits[name]
    if source.count(prefix) != 1 or guard in source or "import os\n" not in source:
        raise ValueError(f"{name}: legacy source changed or already guarded")
    rendered = source.replace(prefix, prefix + guard)
    if name == "publish":
        boot = ("    if args.recover:\n"
                "        for project in PROJECTS:\n"
                "            recover(project)\n"
                "        return 0\n")
        if rendered.count(boot) != 1:
            raise ValueError("publish: boot recovery source changed")
        locked_boot = ("    if args.recover:\n"
                       "        import fcntl\n"
                       '        with Path("/run/lock/dltk-native-sync.lock").open("a") as lock:\n'
                       "            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)\n"
                       "            for project in PROJECTS:\n"
                       "                recover(project)\n"
                       "        return 0\n")
        rendered = rendered.replace(boot, locked_boot)
    return rendered


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("program", choices=["sync", "publish", "from-actions"])
    parser.add_argument("source", type=Path)
    args = parser.parse_args()
    candidate = render(args.program, args.source.read_text())
    compile(candidate, str(args.source), "exec")
    sys.stdout.write(candidate)


if __name__ == "__main__":
    main()
