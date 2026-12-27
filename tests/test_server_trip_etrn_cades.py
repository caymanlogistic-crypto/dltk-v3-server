"""Exercise the browser signing contract in the server test suite."""

import subprocess
import unittest
from pathlib import Path


class TripEtrnSigning(unittest.TestCase):
    def test_bundled_cades_api(self):
        subprocess.run(
            ["node", "tests/trip_etrn_cades_check.cjs"],
            cwd=Path(__file__).resolve().parents[1],
            check=True,
            timeout=15,
        )
