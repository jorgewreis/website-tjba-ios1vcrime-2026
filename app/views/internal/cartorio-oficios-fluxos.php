<?php
declare(strict_types=1);

header('Content-Type: text/html; charset=UTF-8');
require_once __DIR__ . '/../../helpers/Conection.php';
require_once __DIR__ . '/../../helpers/OficiosCartorioTipos.php';
require_once __DIR__ . '/../../repositories/OficiosCartorioFluxosRepository.php';
require_once __DIR__ . '/../../helpers/UsuarioPerfisAutorizacao.php';
$connection = Conection::getInstance()->getConnection();
$excecoes = [];
$erro = '';
try {
    $excecoes = (new OficiosCartorioFluxosRepository($connection))->excecoes();
} catch (Throwable $exception) {
    $erro = 'A configuração de fluxos ainda não está disponível. A migração do banco precisa ser aplicada.';
}
$perfis = UsuarioPerfisAutorizacao::perfisDoUsuario(trim((string) ($_SESSION['id_usuario'] ?? '')));
$podeAlterar = count(array_intersect($perfis, ['ADMIN', 'DIRETORA', 'MAGISTRATA'])) > 0;
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Exceções de fluxo dos Ofícios</title>
    <?php include __DIR__ . '/_internal_head_styles.php'; ?>
    <link rel="stylesheet" href="/assets/css/modules/cartorio/oficios-v2.css?v=<?php echo (int) (@filemtime(__DIR__ . '/../../../public/assets/css/modules/cartorio/oficios-v2.css') ?: time()); ?>">
    <?php include __DIR__ . '/_toast_script.php'; ?>
</head>
<body class="page-internal ofc2-page">
    <div class="spacing-top-page"></div>
    <header class="header-page"><div class="location"><span class="all">Interno - Cartório - Ofícios -</span><span class="specific">Exceções de fluxo</span></div></header>
    <main class="container-full card-page ofc2-shell ofc2-config">
        <div class="ofc2-heading"><div><span class="ofc2-eyebrow">Configuração do módulo</span><h1 class="title-page">Fluxos por tipo</h1><p>CCM é o padrão. Marque somente os tipos que exigem envio e juntada do termo. A configuração vale para novos cadastros; registros existentes mantêm o fluxo salvo.</p></div><a class="btn btn-secondary-outline" href="/frame.php?page=oficioscartorio2">Voltar aos ofícios</a></div>
        <?php if ($erro !== ''): ?><div class="ofc2-empty"><strong>Configuração indisponível</strong><span><?php echo htmlspecialchars($erro, ENT_QUOTES, 'UTF-8'); ?></span></div><?php else: ?>
        <?php if (!$podeAlterar): ?><div class="ofc2-notice">Apenas perfis admin, diretora ou magistrada podem alterar as exceções. Você pode consultar a configuração.</div><?php endif; ?>
        <form id="ofc2-flows-form" data-can-edit="<?php echo $podeAlterar ? '1' : '0'; ?>">
            <?php foreach (OficiosCartorioTipos::todos() as $grupo=>$tipos): ?><section class="ofc2-type-group"><h2><?php echo htmlspecialchars($grupo, ENT_QUOTES, 'UTF-8'); ?></h2><?php foreach ($tipos as $tipo): ?><label class="ofc2-type-option"><span><?php echo htmlspecialchars($tipo, ENT_QUOTES, 'UTF-8'); ?></span><span class="ofc2-type-select"><input type="checkbox" name="excecoes[]" value="<?php echo htmlspecialchars($tipo, ENT_QUOTES, 'UTF-8'); ?>"<?php echo isset($excecoes[$tipo]) ? ' checked' : ''; ?><?php echo $podeAlterar ? '' : ' disabled'; ?>><span>Envio e juntada</span></span></label><?php endforeach; ?></section><?php endforeach; ?>
            <div class="ofc2-form-actions"><button class="btn btn-secondary" type="button" onclick="location.href='/frame.php?page=oficioscartorio2'">Cancelar</button><?php if ($podeAlterar): ?><button class="btn btn-primary" type="submit">Salvar exceções</button><?php endif; ?></div>
        </form>
        <?php endif; ?>
    </main>
    <script src="/assets/js/modules/cartorio/oficios-v2-config.js?v=<?php echo (int) (@filemtime(__DIR__ . '/../../../public/assets/js/modules/cartorio/oficios-v2-config.js') ?: time()); ?>" defer></script>
</body>
</html>
