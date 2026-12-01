<?php

declare(strict_types=1);

$workflow = (string) file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/deploy-prod.yml');
$start = strpos($workflow, 'rsync -azc');
$end = $start === false ? false : strpos($workflow, './ "${DEPLOY_USER}@${DEPLOY_HOST}:${PROD_PATH}/"', $start);
$rsync = ($start === false || $end === false) ? '' : substr($workflow, $start, $end - $start);
if ($rsync === '' || str_contains($rsync, '--delete')) {
    fwrite(STDERR, "O rsync de produção não pode usar --delete enquanto storage e arquivos gerados no servidor não estiverem numa lista de inclusão.\n");
    exit(1);
}

foreach ([
    '--exclude "tests-mni/"',
    '--exclude "tools/"',
    '--exclude "bin/"',
    '--exclude "compose.auth-test.yml"',
    '--exclude "data/index.faiss"',
    '--exclude "data/docs.jsonl"',
    '--exclude "api/mni3/*.jar"',
    '--exclude "_hook_*.txt"',
    '--exclude ".env"',
    '--exclude "storage/"',
    'php scripts/schema-migrate.php --apply-deployed',
    'scripts/debug-glob.php',
    'scripts/patch-guias-legacy.php',
    'tools/patch-internal-head-styles.php',
    'rm -rf -- public/assets/pdf-intelligence/pdfjs/3.11.174',
] as $needle) {
    if (!str_contains($workflow, $needle)) {
        fwrite(STDERR, "Proteção ausente no deploy de produção: {$needle}\n");
        exit(1);
    }
}

echo "PASS deploy de produção deixa de enviar artefatos de desenvolvimento\n";
