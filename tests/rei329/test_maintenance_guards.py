from pathlib import Path
import gzip, hashlib, http.server, os, re, shutil, subprocess, tempfile, threading, unittest, urllib.error, urllib.request
ROOT = Path(__file__).resolve().parents[2]
SCRIPTS = tuple(p.name for p in sorted((ROOT / 'scripts').glob('migrate-*.php'))) + ('drop-enderecos-partes-instituicoes-tables.php', 'drop-medidas-protetivas-tables.php')
GUARD = "declare(strict_types=1);\n\nif (PHP_SAPI !== 'cli') {\n    http_response_code(403);\n    exit;\n}"
OTHER_SCRIPTS = (
    'fix-registry.php', 'gen-seed-sql.php', 'patch-apis-mirror.php',
    'patch-guias-legacy-cartorio.php', 'patch-guias-legacy.php',
    'patch-guias-legacy2.php', 'patch-guias-service.php', 'patch-guias2.php',
    'patch-helper-session.php', 'patch-lancamentos-repo.php', 'patch-service-final.php',
    'reconciliar-prioridades-processuais.php', 'send-gabinete-reus-presos-revisao-email.php',
)
OTHER_GUARD = re.compile(r"\A<\?php\s*(?:declare\(strict_types=1\);\s*)?if \(PHP_SAPI !== 'cli'\) \{\s*http_response_code\(404\);\s*exit;\s*\}")
class MaintenanceGuardTest(unittest.TestCase):
    def test_dashboard2_staged_migration_names_match_runtime_guard(self):
        expected = {
            '.github/scripts/deploy-staged-dashboard2-guias-history.sh':
                '20261128_dashboard2_guias_expedicao_historico.sql',
            '.github/scripts/deploy-staged-dashboard2-pessoas-authorship.sh':
                '20261128_dashboard2_pessoas_autoria.sql',
        }
        for relative, migration_name in expected.items():
            with self.subTest(script=relative):
                source = (ROOT / relative).read_text(encoding='utf-8')
                self.assertIn(f'${{remote}}:${{remote_stage}}/{migration_name}', source)
                self.assertIn(f'$remote_stage/{migration_name}', source)
                self.assertNotIn('${remote}:${remote_stage}/migration.sql', source)

    def test_private_restore_verifier_keeps_backup_on_server(self):
        helper = (ROOT / '.github/scripts/verify-private-vara-backup-restore.sh').read_text(encoding='utf-8')
        verifier = (ROOT / 'scripts/verify-vara-db-restore.sh').read_text(encoding='utf-8')
        self.assertIn('scripts/verify-vara-db-restore.sh', helper)
        self.assertIn('RESTORE_INVENTORY', helper)
        self.assertIn('RESTORE_DATABASE_VERSION', helper)
        self.assertNotRegex(helper, r'scp[^\n]*\.sql\.gz')
        self.assertIn('--skip-networking', verifier)
        self.assertIn('--event-scheduler=DISABLED', verifier)
        self.assertIn('--initialize-insecure', verifier)
        self.assertIn('SELECT VERSION()', verifier)
        self.assertIn('--apply-isolated', verifier)
        self.assertIn('VALIDATE_DJEN_MIGRATION', helper)
        self.assertIn('MIGRACAO DJEN ISOLADA OK', verifier)
        self.assertGreater(verifier.index('RESTORE ISOLADO OK'), verifier.index('|| fail LEITURA'))
        self.assertNotIn('mariadb', verifier.lower())
        self.assertIn('CREATE USER IF NOT EXISTS', verifier)
        self.assertIn('GRANT SELECT, EXECUTE ON', verifier)
        self.assertIn('load_avg < cpus', verifier)
        self.assertIn('runuser -u nobody', helper)
        self.assertIn('PATH="$PATH"', helper)
        self.assertIn('install -o nobody', helper)
        self.assertIn('"$HOME/.vara-db-backups/$id.sql.gz"', helper)

    def test_restore_only_workflow_skips_deploy_and_schema_changes(self):
        workflow = (ROOT / '.github/workflows/deploy-prod.yml').read_text(encoding='utf-8')
        self.assertIn('somente_validar_restore_vara:', workflow)
        self.assertIn('continuar_deploy_apos_restore:', workflow)
        self.assertIn('validar_migracao_djen_restaurada:', workflow)
        self.assertNotIn('backup_vinculo_djen_id:', workflow)
        preflight = workflow.split('- name: Validar pré-condições da migração DJEN', 1)[1].split('\n      - name:', 1)[0]
        self.assertIn('REF_NAME', preflight)
        self.assertIn('ONLY_BACKUP', preflight)
        self.assertIn('Validar restauração privada na versão exata em MySQL isolado (sem deploy)', workflow)
        self.assertIn('run: bash .github/scripts/verify-private-vara-backup-restore.sh', workflow)
        for step in (
            'Verificar armazenamento do limite de login',
            'Validar pré-condições da migração DJEN',
            'Migrar vínculo DJEN (PROD, opt-in)',
            'Garantir diretório destino (PROD)',
            'Migrar setor responsável de processos (PROD, antes do sync)',
            'Aplicar migration de cartas antes da publicação (PROD)',
            'Aplicar migration de idempotência de guias antes da publicação (PROD)',
            'Preparar schema do histórico de expedição de guias antes da publicação (PROD)',
            'Preparar autoria de novos cadastros de pessoas para o Dashboard 2 (PROD)',
            'Preparar histórico de consultas para o Dashboard 2 (PROD)',
            'Sync files to server (PROD)',
            'Post-deploy (PROD)',
        ):
            with self.subTest(step=step):
                block = workflow.split(f'- name: {step}', 1)[1].split('\n      - name:', 1)[0]
                self.assertIn('inputs.somente_validar_restore_vara', block)
                if step in ('Migrar vínculo DJEN (PROD, opt-in)', 'Validar pré-condições da migração DJEN'):
                    self.assertIn('inputs.continuar_deploy_apos_restore', block)
                    self.assertIn('inputs.validar_migracao_djen_restaurada', block)
                    if step == 'Migrar vínculo DJEN (PROD, opt-in)':
                        self.assertIn('${{ inputs.validar_restore_id }}', block)
                        self.assertIn('${{ inputs.validar_restore_sha256 }}', block)
                    self.assertIn('${{ inputs.validar_restore_database_version }}', block)
                else:
                    self.assertIn('!inputs.continuar_deploy_apos_restore', block)

    def test_other_mutating_scripts_guard_first(self):
        for name in OTHER_SCRIPTS:
            with self.subTest(name=name):
                source = (ROOT / 'scripts' / name).read_text(encoding='utf-8')
                self.assertRegex(source, OTHER_GUARD)

    def test_guard_first(self):
        for name in SCRIPTS:
            with self.subTest(name=name):
                source = (ROOT / 'scripts' / name).read_text(encoding='utf-8')
                self.assertIn(GUARD, source)
                prefix = source.split(GUARD, 1)[0]
                self.assertNotIn('require', prefix)
                self.assertNotIn('include', prefix)
                self.assertNotIn('$', prefix)
    def test_djen_migration_checks_existing_table_before_enum_ddl(self):
        source = (ROOT / 'scripts/migrate-processo-djen-vinculo.php').read_text(encoding='utf-8')
        self.assertLess(source.index('assertDjenLinkTableSchema($db, false)'), source.index('ALTER TABLE processos MODIFY COLUMN'))
        self.assertIn("if ($version !== $expectedVersion)", source)
        self.assertIn("$argv[1] ?? '') === '--apply-isolated'", source)
        self.assertIn("'auto_increment'", source)
        self.assertIn("'processo_djen_vinculos_processo_idx'", source)
        self.assertIn('assertDjenMigrationPrivileges($db)', source)
    def test_cgi_rejection_and_cli_stub(self):
        php, cgi = shutil.which('php'), shutil.which('php-cgi')
        self.assertTrue(php, 'php CLI is required')
        self.assertTrue(cgi, 'php-cgi is required')
        # Editais scripts are checked statically only; no replay.
        with tempfile.TemporaryDirectory(prefix='rei329-guard-') as tmp:
            root = Path(tmp)
            (root / 'scripts').mkdir()
            helper = root / 'app' / 'helpers'
            helper.mkdir(parents=True)
            marker = root / 'connection-invoked'
            (helper / 'Conection.php').write_text("<?php file_put_contents(dirname(__DIR__, 2) . '/connection-invoked', 'stub'); exit(71);\n", encoding='utf-8')
            for name in (n for n in SCRIPTS if not n.startswith('migrate-editais-')):
                with self.subTest(name=name):
                    script = root / 'scripts' / name
                    shutil.copyfile(ROOT / 'scripts' / name, script)
                    env = {k: v for k, v in os.environ.items() if k in ('SystemRoot','WINDIR','PATH','TEMP','TMP')}
                    env.update({'GATEWAY_INTERFACE':'CGI/1.1','REQUEST_METHOD':'GET','SCRIPT_FILENAME':str(script),'REDIRECT_STATUS':'1','SERVER_PROTOCOL':'HTTP/1.1'})
                    result = subprocess.run([cgi], env=env, capture_output=True, timeout=10)
                    self.assertIn(b'Status: 403', result.stdout)
                    self.assertFalse(marker.exists(), 'HTTP reached connection stub')
                    if name == 'migrate-cartas-expedidas-prioridade.php':
                        # The new migration must refuse to load the DB connector without explicit opt-in.
                        (root / '.env').touch()
                        refused = subprocess.run([php, str(script)], cwd=root, env=env, capture_output=True, timeout=10)
                        self.assertEqual(refused.returncode, 1, refused.stderr)
                        self.assertFalse(marker.exists(), 'CLI reached connection stub without --apply')
                        with tempfile.TemporaryDirectory(prefix='rei329-backup-home-') as backup_home:
                            backup_dir = Path(backup_home) / '.vara-db-backups'
                            backup_dir.mkdir(mode=0o700)
                            backup_dir.chmod(0o700)
                            backup_id = 'vara-20261127T000000Z-123456789abc'
                            artifact = backup_dir / f'{backup_id}.sql.gz'
                            artifact.write_bytes(gzip.compress(b'-- isolated test fixture\n'))
                            artifact.chmod(0o600)
                            digest = hashlib.sha256(artifact.read_bytes()).hexdigest()
                            guarded_env = {**env, 'HOME': backup_home}
                            apply = [php, str(script), '--apply']
                            refused = subprocess.run(apply, cwd=root, env=guarded_env, capture_output=True, timeout=10)
                            self.assertEqual(refused.returncode, 1, refused.stderr)
                            self.assertIn(b'BACKUP_RESTORE_CONFIRMATION', refused.stderr)
                            self.assertFalse(marker.exists(), 'CLI reached connection stub without recovery evidence')
                            result = subprocess.run(
                                [*apply, backup_id, digest, '--restore-confirmed'],
                                cwd=root, env=guarded_env, capture_output=True, timeout=10
                            )
                    elif name == 'migrate-processo-djen-vinculo.php':
                        (root / '.env').touch()
                        refused = subprocess.run([php, str(script)], cwd=root, env=env, capture_output=True, timeout=10)
                        self.assertEqual(refused.returncode, 1, refused.stderr)
                        self.assertFalse(marker.exists(), 'CLI reached connection stub without explicit restore evidence')
                        with tempfile.TemporaryDirectory(prefix='rei329-backup-home-') as backup_home:
                            backup_dir = Path(backup_home) / '.vara-db-backups'
                            backup_dir.mkdir(mode=0o700)
                            backup_dir.chmod(0o700)
                            backup_id = 'vara-20261127T000000Z-123456789abc'
                            artifact = backup_dir / f'{backup_id}.sql.gz'
                            artifact.write_bytes(gzip.compress(b'-- isolated test fixture\n'))
                            artifact.chmod(0o600)
                            digest = hashlib.sha256(artifact.read_bytes()).hexdigest()
                            guarded_env = {**env, 'HOME': backup_home}
                            result = subprocess.run(
                                [php, str(script), '--apply', backup_id, digest, '8.4.5', '--restore-confirmed'],
                                cwd=root, env=guarded_env, capture_output=True, timeout=10
                            )
                    elif name in ('migrate-dashboard2-guias-historico.php', 'migrate-dashboard2-pessoas-autoria.php', 'migrate-dashboard2-editais-fila.php', 'migrate-dashboard2-consultas.php'):
                        refused = subprocess.run([php, str(script)], cwd=root, env=env, capture_output=True, timeout=10)
                        self.assertEqual(refused.returncode, 2, refused.stderr)
                        self.assertFalse(marker.exists(), 'Dashboard 2 migration reached connector without explicit paths')
                        migration_name = {'migrate-dashboard2-guias-historico.php': '20261128_dashboard2_guias_expedicao_historico.sql', 'migrate-dashboard2-pessoas-autoria.php': '20261128_dashboard2_pessoas_autoria.sql', 'migrate-dashboard2-editais-fila.php': '20261129_dashboard2_editais_fila.sql', 'migrate-dashboard2-consultas.php': '20261129_dashboard2_consultas.sql'}[name]
                        migration = root / 'database' / 'migrations' / migration_name
                        migration.parent.mkdir(parents=True, exist_ok=True)
                        migration.write_text('CREATE TABLE fixture (id INT);', encoding='utf-8')
                        configured_env = {
                            **env,
                            'DASHBOARD2_PROJECT_ROOT': str(root),
                            'DASHBOARD2_MIGRATION_SQL': str(migration),
                        }
                        result = subprocess.run([php, str(script)], cwd=root, env=configured_env, capture_output=True, timeout=10)
                        self.assertNotEqual(result.returncode, 0, result.stderr)
                        self.assertEqual(marker.read_text(), 'stub')
                        marker.unlink()
                        continue
                    else:
                        result = subprocess.run([php, str(script)], env=env, capture_output=True, timeout=10)
                    # Windows PHP normalizes exit codes above 31 to 1. The marker
                    # proves the CLI reached the injected connector on every OS.
                    self.assertNotEqual(result.returncode, 0, result.stderr)
                    if name == 'migrate-cartas-expedidas-prioridade.php' and os.name == 'nt':
                        # Windows cannot represent the POSIX 0700/0600 artifact
                        # permissions required by this production migration. It
                        # must fail closed before the connector in this runner.
                        self.assertIn(b'BACKUP_PRIVATE_ARTIFACT', result.stderr)
                        self.assertFalse(marker.exists(), 'unsupported Windows permissions reached connector')
                    elif name == 'migrate-processo-djen-vinculo.php' and os.name == 'nt':
                        self.assertIn(b'BACKUP_PRIVATE_ARTIFACT', result.stderr)
                        self.assertFalse(marker.exists(), 'unsupported Windows permissions reached connector')
                    else:
                        self.assertEqual(marker.read_text(), 'stub')
                        marker.unlink()
    def test_loopback_http_through_cgi(self):
        cgi = shutil.which('php-cgi')
        self.assertTrue(cgi, 'php-cgi is required')
        # Never dispatch editais or the 13 other mutating scripts.
        with tempfile.TemporaryDirectory(prefix='rei329-http-') as tmp:
            root = Path(tmp)
            (root / 'scripts').mkdir()
            helper = root / 'app' / 'helpers'
            helper.mkdir(parents=True)
            marker = root / 'connection-invoked'
            (helper / 'Conection.php').write_text("<?php file_put_contents(dirname(__DIR__, 2) . '/connection-invoked', 'stub'); exit(71);\n", encoding='utf-8')
            names = [n for n in SCRIPTS if not n.startswith('migrate-editais-')]
            for name in names:
                shutil.copyfile(ROOT / 'scripts' / name, root / 'scripts' / name)
            class Handler(http.server.BaseHTTPRequestHandler):
                def do_GET(self):
                    name = self.path.removeprefix('/scripts/')
                    if self.path != '/scripts/' + name or name not in names:
                        self.send_error(404)
                        return
                    env = {k: v for k, v in os.environ.items() if k in ('SystemRoot','WINDIR','PATH','TEMP','TMP')}
                    env.update({'GATEWAY_INTERFACE':'CGI/1.1','REQUEST_METHOD':'GET','SCRIPT_FILENAME':str(root / 'scripts' / name),'REDIRECT_STATUS':'1','SERVER_PROTOCOL':'HTTP/1.1'})
                    try:
                        result = subprocess.run([cgi], env=env, capture_output=True, timeout=10)
                        headers, sep, body = result.stdout.replace(b'\r\n', b'\n').partition(b'\n\n')
                        match = re.search(rb'(?im)^Status: (\d{3})(?: |$)', headers)
                        if result.returncode != 0 or not sep or not match:
                            self.send_error(502)
                            return
                        self.send_response(int(match.group(1)))
                        self.send_header('Content-Type', 'text/plain')
                        self.end_headers()
                        self.wfile.write(body)
                    except (OSError, subprocess.TimeoutExpired):
                        self.send_error(502)
                def log_message(self, format, *args):
                    pass
            server = http.server.HTTPServer(('127.0.0.1', 0), Handler)
            thread = threading.Thread(target=server.serve_forever, daemon=True)
            thread.start()
            try:
                opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
                for name in names:
                    with self.subTest(name=name):
                        url = 'http://127.0.0.1:' + str(server.server_port) + '/scripts/' + name
                        with self.assertRaises(urllib.error.HTTPError) as response:
                            opener.open(url, timeout=15)
                        error = response.exception
                        try:
                            self.assertEqual(error.code, 403)
                            self.assertEqual(error.headers.get_content_type(), 'text/plain')
                            self.assertFalse(marker.exists(), 'HTTP reached connection stub')
                        finally:
                            error.close()
            finally:
                server.shutdown()
                server.server_close()
                thread.join(timeout=5)
                self.assertFalse(thread.is_alive(), 'HTTP server failed to stop')

if __name__ == '__main__': unittest.main()
