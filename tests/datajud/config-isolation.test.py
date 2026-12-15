"""O bootstrap DataJud usa somente dados sintéticos e não altera o ambiente do processo."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile

root = Path(__file__).resolve().parents[2]
php = shutil.which('php')
if not php:
    raise SystemExit('PHP indisponível')

runner = r'''<?php
$case = json_decode(getenv('FIXTURE_CASE'), true, 512, JSON_THROW_ON_ERROR);
foreach ($case['process'] as $key => $value) putenv($key . '=' . $value);
foreach ($case['env'] as $key => $value) $_ENV[$key] = $value;
$beforeProcess = [];
foreach ($case['inspect'] as $key) $beforeProcess[$key] = getenv($key);
$beforeEnv = $_ENV;
$keys = 'caller-keys';
$fileValues = 'caller-values';
$getConfig = 'caller-helper';
$envPath = 'caller-path';
$config = require __DIR__ . '/public/api/datajud/config.php';
if ($keys !== 'caller-keys' || $fileValues !== 'caller-values'
    || $getConfig !== 'caller-helper' || $envPath !== 'caller-path') {
    throw new RuntimeException('Variáveis locais do chamador alteradas');
}
foreach ($case['expected'] as $key => $value) {
    if (($config[$key] ?? null) !== $value) throw new RuntimeException('Valor de configuração inesperado: ' . $key);
}
foreach ($beforeProcess as $key => $value) {
    if (getenv($key) !== $value) throw new RuntimeException('Ambiente do processo alterado: ' . $key);
}
if ($_ENV !== $beforeEnv) throw new RuntimeException('Ambiente PHP alterado');
'''

keys = ['DATAJUD_API_KEY', 'DATAJUD_BASE_URL', 'DATAJUD_DEFAULT_ALIAS', 'UNRELATED_SYNTHETIC', 'FILE_ONLY_SYNTHETIC']
file_data = '\n'.join([
    '# valores fictícios',
    'DATAJUD_API_KEY="file-key"',
    'DATAJUD_BASE_URL=https://file.example.test',
    'DATAJUD_DEFAULT_ALIAS=tjba',
    'UNRELATED_SYNTHETIC=from-file',
    'FILE_ONLY_SYNTHETIC=from-file',
])
cases = [
    {'name': 'fallback sintético', 'process': {'UNRELATED_SYNTHETIC': 'from-process'}, 'env': {},
     'expected': {'api_key': 'file-key', 'base_url': 'https://file.example.test', 'default_alias': 'tjba'}},
    {'name': 'ambiente explícito', 'process': {'DATAJUD_API_KEY': 'process-key',
        'DATAJUD_BASE_URL': 'https://process.example.test', 'UNRELATED_SYNTHETIC': 'from-process'},
     'env': {'DATAJUD_DEFAULT_ALIAS': 'tjsp', 'UNRELATED_SYNTHETIC': 'from-env'},
     'expected': {'api_key': 'process-key', 'base_url': 'https://process.example.test', 'default_alias': 'tjsp'}},
    {'name': 'prioridade do ambiente PHP', 'process': {'DATAJUD_API_KEY': 'process-key'},
     'env': {'DATAJUD_API_KEY': 'php-key'},
     'expected': {'api_key': 'php-key', 'base_url': 'https://file.example.test', 'default_alias': 'tjba'}},
    {'name': 'valor vazio usa arquivo', 'process': {'DATAJUD_API_KEY': ''}, 'env': {'DATAJUD_API_KEY': ''},
     'expected': {'api_key': 'file-key', 'base_url': 'https://file.example.test', 'default_alias': 'tjba'}},
    {'name': 'sem arquivo e sem ambiente', 'process': {}, 'env': {}, 'no_file': True,
     'expected': {'api_key': '', 'base_url': 'https://api-publica.datajud.cnj.jus.br', 'default_alias': 'tjba'}},
]

with tempfile.TemporaryDirectory(prefix='datajud-config-synthetic-') as temp:
    fixture = Path(temp)
    target = fixture / 'public' / 'api' / 'datajud' / 'config.php'
    target.parent.mkdir(parents=True)
    shutil.copyfile(root / 'public/api/datajud/config.php', target)
    (fixture / 'runner.php').write_text(runner, encoding='utf-8')
    for case in cases:
        env_file = fixture / '.env'
        if case.get('no_file'):
            env_file.unlink(missing_ok=True)
        else:
            env_file.write_text(file_data, encoding='utf-8')
        case['inspect'] = keys
        # Somente variáveis de execução do sistema, nunca o ambiente da aplicação.
        env = {k: os.environ[k] for k in ('PATH', 'SYSTEMROOT', 'WINDIR', 'TEMP', 'TMP') if k in os.environ}
        env['FIXTURE_CASE'] = json.dumps(case)
        result = subprocess.run([php, str(fixture / 'runner.php')], env=env, capture_output=True, text=True)
        if result.returncode:
            raise RuntimeError(f"Falha no cenário {case['name']}: {result.stderr}")

print('PASS: configuração DataJud isolada, com prioridade do ambiente e fallback local.')
