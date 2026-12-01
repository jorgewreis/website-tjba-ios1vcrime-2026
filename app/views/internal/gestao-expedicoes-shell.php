<?php
declare(strict_types=1);

header('Content-Type: text/html; charset=UTF-8');
Security::requireAuthentication();

$pagina = isset($page) && is_string($page) ? $page : trim((string) ($_GET['page'] ?? ''));
$titulos = [
    'gestaoexpedicoes' => 'Expedições',
    'gestaoexpedicoescreate' => 'Nova expedição',
    'gestaoexpedicoesdetalhe' => 'Detalhe da expedição',
    'gestaoexpedicoesverbos' => 'Verbos',
    'gestaoexpedicoestipos' => 'Tipos de tarefa',
    'gestaoexpedicoesdestinos' => 'Destinos',
    'gestaoexpedicoesmeios' => 'Meios',
    'gestaoexpedicoesregras' => 'Regras de tarefas',
    'gestaoexpedicoesregrasetapas' => 'Etapas da regra',
];
$titulo = $titulos[$pagina] ?? 'Gestão de Expedições';
$administrativa = isset(GestaoExpedicoesPages::ADMINISTRATIVE[$pagina]);
$perfisPagina = (isset($userPerfils) && is_array($userPerfils)) ? $userPerfils : [];
$podeOperar = AccessEvaluator::canAccessPage('gestaoexpedicoes', $perfisPagina);
$podeAdministrar = AccessEvaluator::canAccessPage('gestaoexpedicoesverbos', $perfisPagina);
$atalhos = [];
if ($podeOperar) {
    $atalhos['gestaoexpedicoes'] = 'Expedições';
    $atalhos['gestaoexpedicoescreate'] = 'Nova expedição';
}
if ($podeAdministrar) {
    $atalhos['gestaoexpedicoesverbos'] = 'Verbos';
    $atalhos['gestaoexpedicoestipos'] = 'Tipos de tarefa';
    $atalhos['gestaoexpedicoesdestinos'] = 'Destinos';
    $atalhos['gestaoexpedicoesmeios'] = 'Meios';
    $atalhos['gestaoexpedicoesregras'] = 'Regras de tarefas';
    $atalhos['gestaoexpedicoesregrasetapas'] = 'Etapas da regra';
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title><?php echo htmlspecialchars($titulo, ENT_QUOTES, 'UTF-8'); ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include __DIR__ . '/_internal_head_styles.php'; ?>
    <?php include __DIR__ . '/_toast_script.php'; ?>
</head>
<body class="page-internal">
<div class="spacing-top-page"></div>
<div class="header-page">
    <div class="location">
        <span class="all">Interno - Gestão de Expedições -</span>
        <span class="specific"><?php echo htmlspecialchars($titulo, ENT_QUOTES, 'UTF-8'); ?></span>
    </div>
    <h1 class="title-page"><?php echo htmlspecialchars($titulo, ENT_QUOTES, 'UTF-8'); ?></h1>
</div>
<main class="container-full card-page">
    <p><?php echo $administrativa
        ? 'Manutenção dos catálogos e das regras de tarefas da Vara.'
        : 'Acompanhamento das expedições e das tarefas de Cartório e Gabinete.'; ?></p>
    <?php if ($atalhos !== []): ?>
    <nav class="display-flex row row-full flex-wrap gap-y-md" aria-label="Páginas da Gestão de Expedições">
        <?php foreach ($atalhos as $destino => $rotulo): ?>
        <button type="button" class="btn <?php echo $destino === $pagina ? 'btn-primary' : 'btn-secondary-outline'; ?> height-md" data-nav-href="/frame.php?page=<?php echo htmlspecialchars($destino, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($rotulo, ENT_QUOTES, 'UTF-8'); ?></button>
        <?php endforeach; ?>
    </nav>
    <?php endif; ?>
</main>
</body>
</html>
