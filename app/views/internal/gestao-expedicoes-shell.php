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
</main>
</body>
</html>
