"""Exercise the actual completion function with fake fence commands, never a production host."""
import os
import re
import subprocess
import tempfile
from pathlib import Path
import unittest


class CompletionOrder(unittest.TestCase):
    def test_order_and_failure_retention(self):
        source = Path(__file__).with_name('deploy-reviewed-release.sh').read_text()
        function = re.search(r'^complete_after_ddl\(\) \{\n.*?^\}', source, re.M | re.S).group()
        self.assertNotRegex(function, r'release-backup|production-upgrade|artisan|rsync|composer|systemctl')
        for failure, expected in [('', ['--prepare-completion', '--verify-readiness', '--release']),
                                  ('--prepare-completion', ['--prepare-completion']),
                                  ('--verify-readiness', ['--prepare-completion', '--verify-readiness']),
                                  ('--release', ['--prepare-completion', '--verify-readiness', '--release'])]:
            with self.subTest(failure=failure), tempfile.TemporaryDirectory() as tmp:
                # Functions model only the host tools, not the orchestration under test.
                harness = '''set -euo pipefail
tools=/nonexistent/reviewed-tools
php() { echo "$2" >> "$TRACE"; [[ "$2" != "$FAIL" ]]; }
sha256sum() { printf '%064d  permit.json\\n' 0; }
''' + function + '\ncomplete_after_ddl "$TARGET"\n'
                trace = Path(tmp) / 'trace'
                result = subprocess.run(['bash', '-c', harness], env={**os.environ, 'TRACE': trace.as_posix(), 'TARGET': Path(tmp).as_posix(), 'FAIL': failure}, capture_output=True)
                self.assertEqual(result.returncode == 0, not failure, result.stderr.decode())
                self.assertEqual(trace.read_text().splitlines(), expected)

    def test_completion_exits_before_normal_deployment(self):
        source = Path(__file__).with_name('deploy-reviewed-release.sh').read_text()
        branch = source[source.index('if [[ -n "$completion_backup" ]]; then'):]
        branch = branch[:branch.index('\nfi')]
        self.assertIn('complete_after_ddl "$completion_backup"', branch)
        self.assertIn('exit 0', branch)
        self.assertNotRegex(branch, r'production-upgrade|release-backup|composer|artisan|systemctl')
        self.assertLess(source.index('flock -n 9'), source.index('if [[ -n "$completion_backup" ]]; then'))
        self.assertLess(source.index('php "$tools/check-approval.php"'), source.index('if [[ -n "$completion_backup" ]]; then'))


if __name__ == '__main__':
    unittest.main()
