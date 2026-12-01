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
    <link rel="stylesheet" href="/assets/css/modules/cartorio/cartas-expedidas-piloto.css?v=<?php echo (int) (@filemtime(__DIR__ . '/../../../public/assets/css/modules/cartorio/cartas-expedidas-piloto.css') ?: time()); ?>">
    <link rel="stylesheet" href="/assets/css/modules/cartorio/oficios-v2.css?v=<?php echo (int) (@filemtime(__DIR__ . '/../../../public/assets/css/modules/cartorio/oficios-v2.css') ?: time()); ?>">
    <?php include __DIR__ . '/_toast_script.php'; ?>
</head>
<body class="ce-piloto ofc2-page ofc2-flows-page">
    <main class="ce-workspace ofc2-config-workspace">
      <section class="ce-queue ofc2-config-queue" aria-label="Configuração dos fluxos dos ofícios">
        <header class="ce-header">
            <div class="ce-header-copy">
                <p class="ce-eyebrow">Cartório / Configuração</p>
                <h1>Fluxos por tipo</h1>
                <p class="ce-support">CCM é o padrão. Selecione os tipos que seguem envio e juntada do termo.</p>
            </div>
            <div class="ce-tools">
                <a class="ce-button" href="/frame.php?page=oficioscartorio2">Voltar aos ofícios</a>
            </div>
        </header>

        <?php if ($erro !== ''): ?>
            <div class="ce-empty ofc2-config-error" role="alert"><strong>Configuração indisponível</strong><span><?php echo htmlspecialchars($erro, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></span></div>
        <?php else: ?>
            <div class="ce-toolbar ofc2-flows-guidance" role="note">
                <span><strong>CCM:</strong> fluxo padrão, concluído no cadastro.</span>
                <span><strong>Exceções:</strong> <?php echo count($excecoes); ?> de <?php echo count(OficiosCartorioTipos::lista()); ?> tipos usam envio e juntada.</span>
            </div>
            <?php if (!$podeAlterar): ?><div class="ofc2-notice" role="status">Você pode consultar a configuração. Apenas perfis admin, diretora ou magistrada podem alterar as exceções.</div><?php endif; ?>
            <form id="ofc2-flows-form" class="ofc2-flows-form" data-can-edit="<?php echo $podeAlterar ? '1' : '0'; ?>">
                <?php foreach (OficiosCartorioTipos::todos() as $grupo => $tipos): ?>
                    <details class="ce-group ofc2-type-group" open>
                        <summary><span class="ce-dot"></span><?php echo htmlspecialchars($grupo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?> <span class="ce-tag"><?php echo count($tipos); ?> tipos</span></summary>
                        <div class="ofc2-type-list">
                            <?php foreach ($tipos as $tipo): ?>
                                <label class="ce-entry ofc2-type-option">
                                    <span class="ofc2-type-name"><?php echo htmlspecialchars($tipo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></span>
                                    <span class="ofc2-type-select">
                                        <input type="checkbox" name="excecoes[]" value="<?php echo htmlspecialchars($tipo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"<?php echo isset($excecoes[$tipo]) ? ' checked' : ''; ?><?php echo $podeAlterar ? '' : ' disabled'; ?>>
                                        <span>Envio e juntada</span>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </details>
                <?php endforeach; ?>
                <footer class="ce-pagination ofc2-flows-footer">
                    <span>A configuração vale para novos cadastros; ofícios existentes mantêm o fluxo salvo.</span>
                    <div class="ce-row-actions">
                        <a class="ce-button" href="/frame.php?page=oficioscartorio2">Cancelar</a>
                        <?php if ($podeAlterar): ?><button class="ce-button primary" type="submit">Salvar exceções</button><?php endif; ?>
                    </div>
                </footer>
            </form>
        <?php endif; ?>
      </section>
    </main>
    <script src="/assets/js/modules/cartorio/oficios-v2-config.js?v=<?php echo (int) (@filemtime(__DIR__ . '/../../../public/assets/js/modules/cartorio/oficios-v2-config.js') ?: time()); ?>" defer></script>
</body>
</html>
