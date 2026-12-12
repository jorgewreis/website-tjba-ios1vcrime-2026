<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Detalhes do processo</title>
    <?php require __DIR__ . '/processo-ficha-assets.php'; ?>
</head>
<body class="ficha-processo">
<main class="ficha-shell">
    <header class="ficha-header">
        <div><p class="ficha-contexto">Consultas / Processos</p><h1>Detalhes do processo</h1>
        <p class="ficha-numero"><?= $eFicha($processo['numero_processo'] ?? '') ?></p></div>
        <nav aria-label="Ações da ficha" class="ficha-acoes">
            <a class="ficha-button" data-fechar-ficha href="<?= $eFicha($linkListaFicha) ?>">Voltar</a>
            <?php if ($podeEditarFicha): ?><a class="ficha-button ficha-primary" href="<?= $eFicha($linkEdicaoFicha) ?>">Editar dados</a><?php endif; ?>
        </nav>
    </header>
    <div class="ficha-grid">
        <div class="ficha-editor">
            <section class="ficha-secao" aria-labelledby="ficha-dados-titulo">
                <h2 id="ficha-dados-titulo">Dados do processo</h2>
                <dl class="ficha-campos">
                    <dt>Segmento</dt><dd><?= $eFicha($origemFicha['segmento'] ?? 'Não informado') ?></dd>
                    <dt>Tribunal</dt><dd><?= $eFicha($origemFicha['tribunal'] ?? 'Não informado') ?></dd>
                    <dt>Grau</dt><dd data-ficha-grau>Não consultado nesta visualização</dd>
                    <dt>Comarca de origem (CNJ)</dt><dd><?php
                        $origemRotulo = $origemFicha['comarca'] !== null
                            ? $origemFicha['unidade'] . ' - ' . $origemFicha['comarca']
                            : ($origemFicha['unidade'] ?? 'Não identificada');
                        echo $eFicha($origemRotulo);
                    ?><?php if (($origemFicha['origem_referencia']['carater'] ?? '') === 'historico' && $origemFicha['comarca'] !== null): ?>
                        <br><small class="ficha-secundario">Referência histórica: <?= $eFicha($origemFicha['origem_referencia']['fonte']) ?>, versão de <?= $eFicha($origemFicha['origem_referencia']['data_referencia']) ?>. Não indica a vara atual.</small><?php endif; ?></dd>
                    <dt>Vara</dt><dd data-ficha-vara><?= $eFicha($orgaoDataJud['nome'] ?? $varaLocal ?? 'Não informada') ?></dd>
                    <?php if ($orgaoDataJud['municipio_ibge'] !== null): ?>
                        <dt>Último município informado (código IBGE)</dt><dd><?= $eFicha($orgaoDataJud['municipio_ibge']) ?></dd>
                    <?php endif; ?>
                    <dt>Classe</dt><dd data-ficha-classe><?= $eFicha($classeNomeAtual ?: 'Não informada') ?></dd>
                    <dt>Assuntos</dt><dd data-ficha-assuntos><?php
                        $rotulosAssuntos = array_values(array_unique(array_filter(array_column($assuntosFicha, 'assunto_descricao'))));
                        echo $eFicha($rotulosAssuntos ? implode('; ', $rotulosAssuntos) : 'Não informados');
                    ?></dd>
                    <dt>Sigilo no cadastro</dt><dd data-ficha-sigilo><?= $eFicha($rotuloSigiloFicha) ?></dd>
                    <?php require __DIR__ . '/processo-ficha-alertas-sigilo.php'; ?>
                    <dt>Setor ativo</dt><dd><?= $eFicha($setorNomeExibido) ?></dd>
                    <dt>Prioridades</dt><dd><?php
                        $rotulosPrioridades = array_filter(array_column($prioridadesFichaEstado['prioridades'] ?? [], 'label'));
                        echo $eFicha($rotulosPrioridades ? implode('; ', $rotulosPrioridades) : 'Nenhuma registrada');
                    ?></dd>
                </dl>
            </section>
            <?php if (!$sigilosoFicha): ?>
            <section class="ficha-secao ficha-registros" data-ficha-registros hidden aria-labelledby="ficha-registros-titulo">
                <h2 id="ficha-registros-titulo">Registros encontrados</h2>
                <p class="ficha-secundario">Compare o grau e o órgão antes de visualizar os movimentos.</p>
                <p class="ficha-registros-aviso">Foram encontrados registros para o mesmo número. A seleção serve apenas para visualização; nenhuma atualização será feita automaticamente.</p>
                <fieldset class="ficha-registros-lista" data-ficha-registros-lista><legend>Selecione um registro</legend></fieldset>
                <button type="button" class="ficha-button" data-ficha-visualizar disabled>Visualizar movimentações</button>
            </section>
            <?php endif; ?>
            <section class="ficha-secao">
                <h3>Partes cadastradas</h3>
                <?php if ($partesAgrupadasFicha === []): ?><p class="ficha-secundario">Nenhuma parte vinculada.</p><?php else: ?>
                    <?php foreach ($partesAgrupadasFicha as $polo => $grupoFicha): ?>
                        <h4 class="ficha-polo" id="ficha-polo-<?= $eFicha($polo) ?>"><?= $eFicha($grupoFicha['rotulo']) ?></h4>
                        <ul class="ficha-partes" aria-labelledby="ficha-polo-<?= $eFicha($polo) ?>">
                            <?php foreach ($grupoFicha['partes'] as $itemParteFicha):
                                $parte = $itemParteFicha['registro'];
                                $nomeParte = $eFicha(trim((string) ($parte['nome_completo'] ?? '')) ?: 'Nome não informado');
                            ?>
                                <li><?php if ($itemParteFicha['destaque']): ?><strong><?= $nomeParte ?></strong><?php else: ?><span class="ficha-parte-nome"><?= $nomeParte ?></span><?php endif; ?>
                                    <span class="ficha-parte-papel"><?= $eFicha($itemParteFicha['papel']) ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>
        </div>
        <?php require __DIR__ . '/processo-ficha-contexto.php'; ?>
    </div>
</main>
</body>
</html>
