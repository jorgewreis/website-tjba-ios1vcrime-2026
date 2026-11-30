[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'
$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$mysqlImage = 'mysql@sha256:a81d043930e51745522bd5c430961cf8286f0a23f0a9a2a6e0108f7ea71b0902'
$phpImage = 'fokus-law-linux-qa@sha256:459cc8bd25b38009a8cf9a0ef5399d131f4f2001a1376d89389f673a92de430b'
$endpoint = 'npipe:////./pipe/dockerDesktopLinuxEngine'
$context = (& docker context show 2>$null | Select-Object -Last 1).Trim()
if ($LASTEXITCODE -ne 0 -or $context -ne 'desktop-linux') { throw 'Somente Docker local desktop-linux é permitido.' }
$contextInfo = @((& docker context inspect $context 2>$null | ConvertFrom-Json))[0]
if ($LASTEXITCODE -ne 0 -or $contextInfo.Endpoints.docker.Host -ne $endpoint) { throw 'Endpoint Docker não é o pipe local esperado.' }
if (Test-Path -LiteralPath (Join-Path $repoRoot '.env')) { throw 'Runner recusado: checkout contém .env.' }

foreach ($image in @($mysqlImage, $phpImage)) {
    $info = @((& docker --host $endpoint image inspect $image 2>$null | ConvertFrom-Json))[0]
    if ($LASTEXITCODE -ne 0 -or !$info.Id -or @($info.RepoDigests) -notcontains $image) {
        throw "Imagem local imutável ausente ou divergente: $image"
    }
}

$runId = [Guid]::NewGuid().ToString('N').ToLowerInvariant()
$label = 'com.fokus.task-movements-isolated-test'
$volume = "task-movements-socket-$runId"
$mysqlName = "task-movements-mysql-$runId"
$phpName = "task-movements-php-$runId"
$shellName = "task-movements-shell-$runId"
$ids = @{}
function Invoke-Docker([string[]]$ArgsList) {
    $output = & docker --host $endpoint @ArgsList 2>&1
    if ($LASTEXITCODE -ne 0) { throw "Docker $($ArgsList[0]) falhou: $($output -join ' ')" }
    return $output
}
function Remove-Owned([string]$id) {
    if (!$id -or $id -notmatch '^[a-f0-9]{64}$') { return }
    try {
        $container = @((Invoke-Docker @('inspect', $id)) | ConvertFrom-Json)[0]
        if ($container.Config.Labels.$label -ne $runId) { throw 'Container não pertence ao teste.' }
        if ($container.State.Running) { Invoke-Docker @('stop', $id) | Out-Null }
        Invoke-Docker @('rm', $id) | Out-Null
        if (@((Invoke-Docker @('ps', '-aq', '--no-trunc', '--filter', "id=$id")) | Where-Object { $_ }).Count) { throw 'Container permaneceu após limpeza.' }
    } catch { Write-Warning "Não foi possível confirmar remoção do container pertencente ao teste ($id)." }
}

try {
    Invoke-Docker @('volume', 'create', '--label', "$label=$runId", $volume) | Out-Null
    $volumeInfo = @((Invoke-Docker @('volume', 'inspect', $volume)) | ConvertFrom-Json)[0]
    if ($volumeInfo.Labels.$label -ne $runId) { throw 'Volume não pertence a esta execução.' }

    $ids.mysql = ([string](Invoke-Docker @(
        'create', '--name', $mysqlName, '--label', "$label=$runId", '--network', 'none',
        '--cpus', '1', '--memory', '1g', '--tmpfs', '/var/lib/mysql:rw,size=512m',
        '--security-opt', 'no-new-privileges=true', '--mount', "type=volume,source=$volume,target=/var/run/mysqld",
        '--env', 'MYSQL_ALLOW_EMPTY_PASSWORD=1', '--env', 'MYSQL_DATABASE=task_movements_test', $mysqlImage
    ) | Select-Object -Last 1)).Trim()
    $mysql = @((Invoke-Docker @('inspect', $ids.mysql)) | ConvertFrom-Json)[0]
    $portBindings = if ($mysql.HostConfig.PortBindings) { @($mysql.HostConfig.PortBindings.PSObject.Properties).Count } else { 0 }
    if ($mysql.Config.Labels.$label -ne $runId -or $mysql.HostConfig.NetworkMode -ne 'none' -or $portBindings -ne 0 -or $mysql.HostConfig.Privileged) { throw 'Topologia MySQL fora do perfil isolado.' }
    Invoke-Docker @('start', $ids.mysql) | Out-Null

    $ready = $false
    for ($i = 0; $i -lt 90; $i++) {
        try {
            $probe = Invoke-Docker @('exec', $ids.mysql, 'mysql', '--protocol=socket', '--socket=/var/run/mysqld/mysqld.sock', '-uroot', 'task_movements_test', '-N', '-e', 'SELECT VERSION()')
            if (($probe | Select-Object -Last 1) -match '^8\.4\.') { $ready = $true; break }
        } catch { }
        Start-Sleep -Seconds 1
    }
    if (!$ready) { throw 'MySQL 8.4 descartável não ficou pronto.' }

    $test = Join-Path $repoRoot 'tests/dashboard/task-movements-mysql.test.php'
    $repository = Join-Path $repoRoot 'app/repositories/TaskMovementEventRepository.php'
    $guideClassifier = Join-Path $repoRoot 'app/services/Dashboard2GuiasPendencias.php'
    $operationalService = Join-Path $repoRoot 'app/services/Dashboard2OperationalMetricsService.php'
    $letterFlowHelper = Join-Path $repoRoot 'app/helpers/CartasExpedidasEstadoFluxo.php'
    $migration = Join-Path $repoRoot 'database/migrations/20261129_create_tarefa_movimentacoes.sql'
    $ids.php = ([string](Invoke-Docker @(
        'create', '--name', $phpName, '--label', "$label=$runId", '--network', 'none',
        '--security-opt', 'no-new-privileges=true', '--mount', "type=volume,source=$volume,target=/var/run/mysqld",
        '--mount', "type=bind,source=$test,target=/tmp/task-movements-mysql.test.php,readonly",
        '--mount', "type=bind,source=$repository,target=/tmp/TaskMovementEventRepository.php,readonly",
        '--mount', "type=bind,source=$guideClassifier,target=/tmp/Dashboard2GuiasPendencias.php,readonly",
        '--mount', "type=bind,source=$operationalService,target=/tmp/Dashboard2OperationalMetricsService.php,readonly",
        '--mount', "type=bind,source=$letterFlowHelper,target=/tmp/CartasExpedidasEstadoFluxo.php,readonly",
        '--mount', "type=bind,source=$migration,target=/tmp/20261129_create_tarefa_movimentacoes.sql,readonly",
        '--env', 'TASK_MOVEMENTS_TEST_DSN=mysql:unix_socket=/var/run/mysqld/mysqld.sock;dbname=task_movements_test;charset=utf8mb4',
        '--env', 'TASK_MOVEMENTS_TEST_USER=root', '--env', 'TASK_MOVEMENTS_TEST_PASSWORD=',
        '--env', 'TASK_MOVEMENTS_MIGRATION_PATH=/tmp/20261129_create_tarefa_movimentacoes.sql',
        '--env', 'TASK_MOVEMENTS_REPOSITORY_PATH=/tmp/TaskMovementEventRepository.php',
        '--env', 'DASHBOARD2_GUIDE_CLASSIFIER_PATH=/tmp/Dashboard2GuiasPendencias.php',
        '--env', 'DASHBOARD2_OPERATIONAL_SERVICE_PATH=/tmp/Dashboard2OperationalMetricsService.php',
        '--env', 'CARTAS_EXPEDIDAS_ESTADO_FLUXO_PATH=/tmp/CartasExpedidasEstadoFluxo.php',
        '--entrypoint', 'php', $phpImage, '/tmp/task-movements-mysql.test.php'
    ) | Select-Object -Last 1)).Trim()
    $php = @((Invoke-Docker @('inspect', $ids.php)) | ConvertFrom-Json)[0]
    if ($php.Config.Labels.$label -ne $runId -or $php.HostConfig.NetworkMode -ne 'none' -or $php.HostConfig.Privileged) { throw 'Topologia PHP fora do perfil isolado.' }
    $output = Invoke-Docker @('start', '-a', $ids.php)
    $output | ForEach-Object { Write-Output $_ }

    $installer = Join-Path $repoRoot 'scripts/install-cron-task-movements.sh'
    $ids.shell = ([string](Invoke-Docker @(
        'create', '--name', $shellName, '--label', "$label=$runId", '--network', 'none',
        '--security-opt', 'no-new-privileges=true',
        '--mount', "type=bind,source=$installer,target=/tmp/install-cron-task-movements.sh,readonly",
        '--entrypoint', '/bin/bash', $phpImage, '-n', '/tmp/install-cron-task-movements.sh'
    ) | Select-Object -Last 1)).Trim()
    $shell = @((Invoke-Docker @('inspect', $ids.shell)) | ConvertFrom-Json)[0]
    if ($shell.Config.Labels.$label -ne $runId -or $shell.HostConfig.NetworkMode -ne 'none' -or $shell.HostConfig.Privileged) { throw 'Topologia do shell check fora do perfil isolado.' }
    Invoke-Docker @('start', '-a', $ids.shell) | Out-Null
    Write-Output 'PASS task-movements-cron-installer: sintaxe bash.'
} finally {
    Remove-Owned $ids.shell
    Remove-Owned $ids.php
    Remove-Owned $ids.mysql
    if ($volume) {
        try {
            $info = @((Invoke-Docker @('volume', 'inspect', $volume)) | ConvertFrom-Json)[0]
            if ($info.Labels.$label -eq $runId) {
                Invoke-Docker @('volume', 'rm', $volume) | Out-Null
                if (@((Invoke-Docker @('volume', 'ls', '-q', '--filter', "name=^$volume$")) | Where-Object { $_ }).Count) { throw 'Volume permaneceu após limpeza.' }
            }
        } catch { Write-Warning 'Volume temporário não foi removido após validar a propriedade.' }
    }
}
