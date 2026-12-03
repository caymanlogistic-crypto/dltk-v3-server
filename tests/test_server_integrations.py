from pathlib import Path
import subprocess
import unittest


class IntegrationContract(unittest.TestCase):
    def test_clients_and_private_settings(self):
        test = Path(__file__).with_name('integrations_check.php')
        result = subprocess.run(['php', str(test)], capture_output=True, text=True, timeout=20)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('Integration checks passed.', result.stdout)

    def test_grid_reconciles_changed_check_results(self):
        test = Path(__file__).with_name('vitrine_integration_grid_check.cjs')
        result = subprocess.run(['node', str(test)], capture_output=True, text=True, timeout=20)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('Integration grid reconciles changed check results.', result.stdout)
