"""Verify containment in disposable copies without opening a DB or reading .env."""
from pathlib import Path
import os
import shutil
import subprocess
import tempfile
import unittest

HERE = Path(__file__).resolve().parent
PHP_FILES = (
    'auth-fixtures.test.php', 'config-environment-selection.test.php', 'fixture-setup.test.php',
    'http-auth-flow.test.php', 'http-ready.test.php', 'logout-concurrent-revocation.test.php',
    'rei158-http-concurrency.test.php', 'rei158-http-lock-wait.test.php',
    'rei171-login-reset-race.test.php', 'rei73-instituicoes-fixture.test.php',
    'rei155-password-change.test.php', 'rei155-ordered.test.php',
    'rei155-nontransactional.test.php', 'rei155-metadata-lock.test.php',
    'rei155-ordered.worker.php', 'rei155-concurrency.worker.php',
    'rei155-legacy-denied.test.php',
    'http-reset-token.fixture.php', 'login-rate-limit.fixture.php',
    'login-rate-limit-storage.fixture.php', 'login-rate-limit.test.php', 'login-rate-limit-concurrency.test.php',
    'password-reset-states.test.php', 'reset-concurrency.worker.php',
    'reset-token-concurrency.test.php', 'sandbox-connectivity.test.php',
    'rei69-http-direct.test.php', 'smtp-capture.test.php', 'trusted-post-origin.test.php',
)
# Autocontidos: usam um MySQL descartável próprio (banco rl_test*) e não carregam o
# sandbox atestado, então não entram na matriz de recusa. Classificação explícita.
SELF_CONTAINED_PHP_FILES = ('login-rate-limiter-scopes.test.php',)
PS_FILES = (
    'http-auth-flow.test.ps1', 'run-isolated-mysql-php.ps1',
)
MESSAGE = 'comprovado'


class SandboxRefusalTest(unittest.TestCase):
    def test_signed_target_supports_private_cgroup_v2_and_rejects_mismatch(self):
        php = shutil.which('php')
        self.assertIsNotNone(php, 'PHP is required')
        code = r'''require $argv[1];
$app = str_repeat('a', 64);
$client = str_repeat('b', 64);
$other = str_repeat('c', 64);
$noncePath = tempnam(sys_get_temp_dir(), 'rei93-cgroup-');
$nonce = $app . "\n" . str_repeat('d', 64);
file_put_contents($noncePath, $nonce);
$nonceHash = hash('sha256', $nonce);
$cases = [
    sandbox_attestation_target_matches_cgroup("0::/\n", $app, [$app, $client], $nonceHash, $noncePath),
    !sandbox_attestation_target_matches_cgroup("0::/\n", $other, [$app, $client], $nonceHash, $noncePath),
    sandbox_attestation_target_matches_cgroup("0::/\n2:cpu:/docker/$app\n", $app, [$app, $client], $nonceHash, $noncePath),
    !sandbox_attestation_target_matches_cgroup("0::/\n2:cpu:/docker/$other\n", $app, [$app, $client], $nonceHash, $noncePath),
    sandbox_attestation_target_matches_cgroup("0::/docker/$app\n", $app, [$app, $client], $nonceHash, $noncePath),
    !sandbox_attestation_target_matches_cgroup("0::/\n", 'invalid', [$app, $client], $nonceHash, $noncePath),
    !sandbox_attestation_target_matches_cgroup("0::/\n", $app, [$app, $client], str_repeat('e', 64), $noncePath),
    !sandbox_attestation_target_matches_cgroup("0::/\n", $app, [$app, $client], $nonceHash, $noncePath . '.missing'),
    !sandbox_attestation_target_matches_cgroup('', $app, [$app, $client], $nonceHash, $noncePath),
    !sandbox_attestation_target_matches_cgroup("0::/scope\n", $app, [$app, $client], $nonceHash, $noncePath),
    sandbox_attestation_mount_namespace_matches('mnt:[4026533000]', 'mnt:[4026533000]'),
    !sandbox_attestation_mount_namespace_matches('mnt:[4026533000]', 'mnt:[4026533001]'),
    !sandbox_attestation_mount_namespace_matches('invalid', 'mnt:[4026533000]'),
];
unlink($noncePath);
if (in_array(false, $cases, true)) { exit(1); }
'''
        result = subprocess.run([php, '-r', code, str(HERE / 'sandbox-cgroup-policy.inc.php')],
                                text=True, capture_output=True, timeout=10)
        self.assertEqual(result.returncode, 0, result.stderr or result.stdout)

    def test_generic_cleanup_refuses_before_docker(self):
        with tempfile.TemporaryDirectory(prefix='auth-cleanup-refusal-') as temp:
            root = Path(temp)
            script = root / 'cleanup.ps1'
            shutil.copyfile(HERE / 'cleanup.ps1', script)
            fakebin = root / 'bin'
            fakebin.mkdir()
            marker = root / 'docker-called'
            if os.name == 'nt':
                (fakebin / 'docker.cmd').write_text(f'@echo called > "{marker}"\r\n', encoding='utf-8')
            else:
                fake = fakebin / 'docker'
                fake.write_text(f'#!/bin/sh\necho called > "{marker}"\n', encoding='utf-8')
                fake.chmod(0o700)
            env = os.environ.copy()
            env['PATH'] = str(fakebin) + os.pathsep + env.get('PATH', '')
            powershell = shutil.which('pwsh') or shutil.which('powershell')
            self.assertIsNotNone(powershell, 'PowerShell is required')
            result = subprocess.run([powershell, '-NoProfile', '-NonInteractive', '-File', str(script)],
                                    env=env, text=True, capture_output=True, timeout=15)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn('suspensa', result.stderr + result.stdout)
            self.assertFalse(marker.exists(), 'docker must not be invoked')

    def test_all_php_entrypoints_are_in_refusal_matrix(self):
        discovered = {p.name for p in HERE.glob('*.php')} - {'sandbox-guard.php', 'sandbox-attestation-public.php', 'sandbox-cgroup-policy.inc.php', *SELF_CONTAINED_PHP_FILES}
        self.assertSetEqual(set(PHP_FILES), discovered,
                            'Classifique explicitamente novos entrypoints PHP na matriz de recusa.')

    def test_direct_entrypoints_refuse_before_config_or_docker(self):
        with tempfile.TemporaryDirectory(prefix='auth-guard-refusal-') as temp:
            root = Path(temp)
            auth = root / 'tests' / 'auth'
            auth.mkdir(parents=True)
            config = root / 'config'
            config.mkdir()
            # The sentinel must never be loaded, even when env markers are set.
            (config / 'config.php').write_text("<?php throw new Exception('CONFIG_ACCESSED');", encoding='utf-8')
            for name in (*PHP_FILES, *PS_FILES, 'sandbox-guard.php', 'sandbox-attestation-public.php', 'sandbox-cgroup-policy.inc.php'):
                shutil.copyfile(HERE / name, auth / name)
            fakebin = root / 'bin'
            fakebin.mkdir()
            marker = root / 'docker-called'
            # Name lookup remains local to the disposable test copy.
            if os.name == 'nt':
                (fakebin / 'docker.cmd').write_text(f'@echo called > "{marker}"\r\n', encoding='utf-8')
            else:
                fake = fakebin / 'docker'
                fake.write_text(f'#!/bin/sh\necho called > "{marker}"\n', encoding='utf-8')
                fake.chmod(0o700)
            env = os.environ.copy()
            env.pop('APP_ENV', None)
            env.pop('AUTH_TEST_ISOLATION', None)
            env.pop('AUTH_TEST_ENV_FILE', None)
            env['PATH'] = str(fakebin) + os.pathsep + env.get('PATH', '')
            marked_env = env.copy()
            marked_env.update({'APP_ENV': 'testing', 'AUTH_TEST_ISOLATION': 'isolated-auth-test'})
            powershell = shutil.which('pwsh') or shutil.which('powershell')
            self.assertIsNotNone(powershell, 'PowerShell is required')
            for variant, process_env in [('default', env), ('markers', marked_env)]:
                for name in PHP_FILES:
                    with self.subTest(entrypoint=name, environment=variant):
                        result = subprocess.run(['php', str(auth / name), 'a', 'b', 'c'], env=process_env,
                                                text=True, capture_output=True, timeout=15)
                        self.assertNotEqual(result.returncode, 0)
                        self.assertIn(MESSAGE, result.stderr + result.stdout)
                        self.assertNotIn('CONFIG_ACCESSED', result.stderr + result.stdout)
                for name in PS_FILES:
                    with self.subTest(entrypoint=name, environment=variant):
                        args = [powershell, '-NoProfile', '-NonInteractive', '-File', str(auth / name)]
                        if name == 'run-isolated-mysql-php.ps1':
                            args += ['-TestScript', 'example.php', '-Files', 'example.php']
                        result = subprocess.run(args, env=process_env, text=True, capture_output=True, timeout=15)
                        self.assertNotEqual(result.returncode, 0)
                        self.assertIn(MESSAGE, result.stderr + result.stdout)
                        self.assertFalse(marker.exists(), 'docker must not be invoked')
                        self.assertFalse((auth / '.env.test.runtime').exists())


if __name__ == '__main__':
    unittest.main()
