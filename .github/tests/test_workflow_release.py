"""Narrow wiring checks, not a replacement for a YAML parser or live CI."""
from pathlib import Path
import re
import unittest

WORKFLOWS = Path(__file__).resolve().parents[1] / 'workflows'
SOURCE = (WORKFLOWS / 'ci.yml').read_text()
BRANCH_SOURCE = (WORKFLOWS / 'branch-readiness.yml').read_text()


def job(name, source=SOURCE):
    match = re.search(r'^  ' + re.escape(name) + r':\n([\s\S]*?)(?=^  [a-z_]+:|\Z)', source, re.M)
    if not match:
        raise AssertionError('Missing job: ' + name)
    return match.group(1)


class WorkflowReleaseTests(unittest.TestCase):
    def test_release_is_manual_and_environment_gated_before_attestation(self):
        gate = "github.ref == 'refs/heads/main' && github.event_name == 'workflow_dispatch' && inputs.release == true"
        for name in ['release', 'production_update']:
            with self.subTest(job=name):
                self.assertIn('    if: ' + gate + '\n', job(name))
        source = job('release')
        self.assertIn('    environment: release\n', source)
        self.assertLess(source.index('environment: release'), source.index('actions/attest@'))
        self.assertRegex(SOURCE, r"workflow_dispatch:\n    inputs:\n      release:\n[\s\S]*?default: false")

    def test_offline_checks_precede_dependency_installation(self):
        source = job('dependency_locks')
        self.assertLess(source.index('python3 -B scripts/preflight.py'), source.index('composer validate'))
        self.assertIn("python3 -B -m unittest discover -s .github/tests -p 'test_*.py' -v", source)

    def test_integration_and_package_depend_on_preflight(self):
        self.assertIn('    needs: [dependency_locks]\n', job('wordpress'))
        self.assertIn('    needs: [security_baseline, dependency_locks]\n', job('package'))

    def test_security_gates_fail_closed_before_existing_steps(self):
        for name, guard in [
            ('dependency_locks', "needs.security_baseline.result != 'success'"),
            ('package', "needs.security_baseline.result != 'success' || needs.dependency_locks.result != 'success'"),
        ]:
            with self.subTest(job=name):
                source = job(name)
                self.assertIn('    if: always()\n', source)
                self.assertRegex(source, r'    steps:\n      - name: Require [^\n]+\n        if: ' + re.escape(guard) + r'\n        run: exit 1\n')
                self.assertNotIn('continue-on-error:', source)
        self.assertIn('    needs: security_baseline\n', job('dependency_locks'))
        for source in [SOURCE, BRANCH_SOURCE]:
            scanner = job('security_baseline', source)
            self.assertIn('uses: cemfirat/repository-governance/.github/workflows/security-baseline.yml@f913336d932f4376a8fa11ab618f55833e5f5b88', scanner)
            self.assertIn('      profile: composer-npm\n', scanner)

    def test_branch_security_guard_preserves_pr_readiness(self):
        self.assertIn("    if: github.event_name == 'push'\n", job('security_baseline', BRANCH_SOURCE))
        readiness = job('readiness', BRANCH_SOURCE)
        self.assertIn('    needs: security_baseline\n    if: always()\n', readiness)
        expected = (
            "          (github.event_name == 'push' && needs.security_baseline.result != 'success') ||\n"
            "          (github.event_name == 'pull_request' && needs.security_baseline.result != 'skipped') ||\n"
            "          (github.event_name != 'push' && github.event_name != 'pull_request')\n"
            "        run: exit 1\n"
        )
        self.assertIn(expected, readiness)
        self.assertLess(readiness.index('Require branch scan or intentional PR skip'), readiness.index('Check out plugin'))

    def test_all_direct_external_actions_are_immutable(self):
        for path in sorted(WORKFLOWS.glob('*.yml')):
            for ref in re.findall(r'^\s*(?:-\s*)?uses:\s+([^#\s]+)', path.read_text(), re.M):
                with self.subTest(path=path.name, ref=ref):
                    self.assertRegex(ref, r'^[^@\s]+@[0-9a-f]{40}$')

    def test_package_is_compared_with_a_second_build(self):
        source = job('package')
        self.assertIn('python3 scripts/package.py "$RUNNER_TEMP/wpcb-repeat.zip"', source)
        self.assertIn('cmp dist/wordpress-calendar-booking.zip "$RUNNER_TEMP/wpcb-repeat.zip"', source)

    def test_public_verification_occurs_after_version_resolution(self):
        source = job('production_update')
        self.assertLess(source.index('name: Resolve updater versions'), source.index('verify_public_release.py download'))
        self.assertLess(source.index('verify_public_release.py download'), source.index('name: Build synthetic'))
        self.assertIn('download "$TARGET_VERSION" "$RUNNER_TEMP/wpcb-public-release"', source)

    def test_installed_bytes_are_checked_against_public_not_dist(self):
        source = job('production_update')
        command = 'python3 scripts/verify_public_release.py installed "$TARGET_VERSION" "$RUNNER_TEMP/wpcb-public-release/wordpress-calendar-booking.zip" "$WP_ROOT/wp-content/plugins/wordpress-calendar-booking"'
        self.assertIn(command, source)
        self.assertLess(source.index('wp plugin update wordpress-calendar-booking'), source.index(command))
        self.assertLess(source.index(command), source.index('echo "PASS: synthetic'))

    def test_published_releases_keep_the_no_overwrite_guard(self):
        source = job('release')
        self.assertIn('Release $RELEASE_TAG already published; keeping it immutable.', source)
        self.assertLess(source.index('exit 0'), source.index('gh release upload'))


if __name__ == '__main__':
    unittest.main()
