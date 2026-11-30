<?php
declare(strict_types=1);

require_once __DIR__ . '/../../services/CartorioAlocacaoRegrasService.php';
require_once __DIR__ . '/../../helpers/UsuarioPerfisAutorizacao.php';

$connection = Conection::getInstance()->getConnection();
$service = new CartorioAlocacaoRegrasService($connection);
$actorId = trim((string) ($_SESSION['id_usuario'] ?? ''));
$actorProfiles = $actorId !== '' ? UsuarioPerfisAutorizacao::perfisDoUsuario($actorId) : [];
$canManageAllocationRules = CartorioAlocacaoRegrasService::userCanManage($actorProfiles);
$errors = [];
$flashMessage = ($_GET['saved'] ?? '') === '1' ? 'Regra atualizada. A alteração vale para novas tarefas e etapas.' : '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!$canManageAllocationRules) {
        http_response_code(403);
        $errors[] = 'Somente Chefia ou Admin pode alterar as regras de alocação.';
    } elseif (!is_string($_POST['csrf_token'] ?? null) || !Security::verifyCSRFToken($_POST['csrf_token'])) {
        http_response_code(403);
        $errors[] = 'Sessão inválida. Recarregue a página e tente novamente.';
    } else {
        $ruleCode = trim((string) ($_POST['rule_code'] ?? ''));
        $action = trim((string) ($_POST['action'] ?? ''));
        try {
            if ($action === 'save') {
                $service->save($ruleCode, trim((string) ($_POST['user_id'] ?? '')), $actorId);
            } elseif ($action === 'clear') {
                $service->clear($ruleCode, $actorId);
            } else {
                throw new InvalidArgumentException('Ação de regra inválida.');
            }
            header('Location: /frame.php?page=regrasalocacao&saved=1', true, 303);
            exit;
        } catch (InvalidArgumentException $error) {
            http_response_code(400);
            $errors[] = $error->getMessage();
        } catch (Throwable $error) {
            error_log('cartorio regras de alocação: falha ao salvar (' . get_class($error) . ')');
            http_response_code(500);
            $errors[] = 'Não foi possível salvar a regra agora.';
        }
    }
}

$alocacaoRules = $service->rules();
$alocacaoUsers = $service->eligibleUsers();
$csrfToken = Security::generateCSRFToken();

$allocationRulesEscape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$allocationRulesGroups = [];
foreach (($alocacaoRules ?? []) as $allocationRule) {
    $moduleCode = trim((string) ($allocationRule['module'] ?? ''));
    $groupKey = $moduleCode !== '' ? $moduleCode : 'outros';
    if (!isset($allocationRulesGroups[$groupKey])) {
        $allocationRulesGroups[$groupKey] = [
            'label' => trim((string) ($allocationRule['moduleLabel'] ?? '')) ?: 'Outras tarefas',
            'rules' => [],
        ];
    }
    $allocationRulesGroups[$groupKey]['rules'][] = $allocationRule;
}

$allocationRulesUsers = is_array($alocacaoUsers ?? null) ? $alocacaoUsers : [];
$allocationRulesCanManage = (bool) ($canManageAllocationRules ?? false);
$allocationRulesErrors = is_array($errors ?? null) ? $errors : [];
$allocationRulesFlash = trim((string) ($flashMessage ?? ''));
$allocationRulesCsrf = (string) ($csrfToken ?? '');
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Regras de alocação</title>
    <?php include __DIR__ . '/_internal_head_styles.php'; ?>
    <link rel="stylesheet" href="/assets/css/modules/cartorio/regras-alocacao.css?v=<?php echo (int) (@filemtime(__DIR__ . '/../../../public/assets/css/modules/cartorio/regras-alocacao.css') ?: time()); ?>">
</head>
<body class="page-internal allocation-rules-page">
    <div class="spacing-top-page"></div>

    <header class="header-page allocation-rules-header">
        <div class="location" aria-label="Localização">
            <span class="all">Interno - Ferramentas -</span>
            <span class="specific">Regras de alocação</span>
        </div>
        <h1 class="title-page">Regras de alocação</h1>
    </header>

    <main class="allocation-rules-shell" id="conteudo-principal">
        <section class="allocation-rules-intro" aria-labelledby="allocation-rules-intro-title">
            <div class="allocation-rules-intro-mark" aria-hidden="true"><span>RA</span></div>
            <div>
                <h2 id="allocation-rules-intro-title">Responsáveis por tipo de tarefa</h2>
                <p>Defina quem recebe automaticamente cada tarefa. Alterações valem para novas tarefas e etapas; responsáveis já definidos são mantidos.</p>
            </div>
        </section>

        <?php if ($allocationRulesFlash !== ''): ?>
            <div class="allocation-rules-message allocation-rules-message--success" role="status" aria-live="polite">
                <span class="allocation-rules-message-icon" aria-hidden="true">✓</span>
                <p><?php echo $allocationRulesEscape($allocationRulesFlash); ?></p>
            </div>
        <?php endif; ?>

        <?php if ($allocationRulesErrors !== []): ?>
            <div class="allocation-rules-message allocation-rules-message--error" role="alert" aria-labelledby="allocation-rules-error-title">
                <span class="allocation-rules-message-icon" aria-hidden="true">!</span>
                <div>
                    <h2 id="allocation-rules-error-title">Não foi possível salvar a regra</h2>
                    <ul>
                        <?php foreach ($allocationRulesErrors as $allocationRuleError): ?>
                            <li><?php echo $allocationRulesEscape($allocationRuleError); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        <?php endif; ?>

        <?php if (!$allocationRulesCanManage): ?>
            <p class="allocation-rules-readonly" role="note">Você pode consultar as regras. Somente Chefia ou Admin pode alterá-las.</p>
        <?php endif; ?>

        <?php if ($allocationRulesGroups === []): ?>
            <section class="allocation-rules-empty" aria-labelledby="allocation-rules-empty-title">
                <h2 id="allocation-rules-empty-title">Nenhum tipo de tarefa disponível</h2>
                <p>Os tipos de tarefa configurados para esta unidade aparecerão aqui.</p>
            </section>
        <?php else: ?>
            <div class="allocation-rules-groups" aria-label="Regras agrupadas por módulo">
                <?php $allocationGroupIndex = 0; ?>
                <?php foreach ($allocationRulesGroups as $allocationModuleCode => $allocationGroup): ?>
                    <?php
                        $allocationGroupIndex++;
                        $allocationModuleId = 'allocation-module-' . preg_replace('/[^a-zA-Z0-9_-]/', '-', (string) $allocationModuleCode);
                        $allocationGroupRuleCount = count($allocationGroup['rules']);
                    ?>
                    <details class="allocation-rules-module" <?php echo $allocationGroupIndex === 1 ? 'open' : ''; ?>>
                        <summary class="allocation-rules-module-summary" aria-controls="<?php echo $allocationRulesEscape($allocationModuleId); ?>">
                            <span class="allocation-rules-module-toggle" aria-hidden="true"></span>
                            <span class="allocation-rules-module-name"><?php echo $allocationRulesEscape($allocationGroup['label']); ?></span>
                            <span class="allocation-rules-module-count"><?php echo $allocationGroupRuleCount; ?> <?php echo $allocationGroupRuleCount === 1 ? 'tipo' : 'tipos'; ?></span>
                        </summary>

                        <div class="allocation-rules-module-content" id="<?php echo $allocationRulesEscape($allocationModuleId); ?>">
                            <?php foreach ($allocationGroup['rules'] as $allocationRule): ?>
                                <?php
                                    $allocationRuleCode = trim((string) ($allocationRule['code'] ?? ''));
                                    $allocationRuleTaskLabel = trim((string) ($allocationRule['taskLabel'] ?? '')) ?: 'Tarefa sem descrição';
                                    $allocationRuleDescription = trim((string) ($allocationRule['description'] ?? ''));
                                    $allocationRuleAssignedId = trim((string) ($allocationRule['assignedUserId'] ?? ''));
                                    $allocationRuleAssignedName = trim((string) ($allocationRule['assignedUserName'] ?? ''));
                                    $allocationRuleHasAssignment = $allocationRuleAssignedId !== '';
                                    $allocationRuleUserIsListed = false;
                                    foreach ($allocationRulesUsers as $allocationRulesUser) {
                                        if ((string) ($allocationRulesUser['id'] ?? '') === $allocationRuleAssignedId) {
                                            $allocationRuleUserIsListed = true;
                                            break;
                                        }
                                    }
                                    $allocationRuleSelectId = 'allocation-user-' . substr(hash('sha256', $allocationRuleCode), 0, 12);
                                    $allocationRuleHeadingId = 'allocation-task-' . substr(hash('sha256', $allocationRuleCode), 0, 12);
                                ?>
                                <article class="allocation-rules-item" aria-labelledby="<?php echo $allocationRulesEscape($allocationRuleHeadingId); ?>">
                                    <div class="allocation-rules-item-copy">
                                        <div class="allocation-rules-item-title-line">
                                            <h3 id="<?php echo $allocationRulesEscape($allocationRuleHeadingId); ?>"><?php echo $allocationRulesEscape($allocationRuleTaskLabel); ?></h3>
                                            <span class="allocation-rules-state <?php echo $allocationRuleHasAssignment ? 'is-active' : 'is-unassigned'; ?>">
                                                <?php echo $allocationRuleHasAssignment ? 'Regra ativa' : 'Sem responsável'; ?>
                                            </span>
                                        </div>
                                        <?php if ($allocationRuleDescription !== ''): ?>
                                            <p class="allocation-rules-item-description"><?php echo $allocationRulesEscape($allocationRuleDescription); ?></p>
                                        <?php endif; ?>
                                        <p class="allocation-rules-current">
                                            <span class="allocation-rules-current-label">Responsável atual</span>
                                            <span><?php echo $allocationRuleHasAssignment ? $allocationRulesEscape($allocationRuleAssignedName !== '' ? $allocationRuleAssignedName : 'Servidor não identificado') : 'Nenhum servidor definido'; ?></span>
                                        </p>
                                        <?php if ($allocationRuleHasAssignment && !$allocationRuleUserIsListed): ?>
                                            <p class="allocation-rules-warning">Este servidor não está na lista atual de elegíveis. Selecione um servidor ativo para atualizar a regra.</p>
                                        <?php endif; ?>
                                    </div>

                                    <form class="allocation-rules-form" method="post" aria-label="Alterar regra: <?php echo $allocationRulesEscape($allocationRuleTaskLabel); ?>">
                                        <input type="hidden" name="csrf_token" value="<?php echo $allocationRulesEscape($allocationRulesCsrf); ?>">
                                        <input type="hidden" name="rule_code" value="<?php echo $allocationRulesEscape($allocationRuleCode); ?>">
                                        <label for="<?php echo $allocationRulesEscape($allocationRuleSelectId); ?>">Servidor responsável</label>
                                        <select id="<?php echo $allocationRulesEscape($allocationRuleSelectId); ?>" name="user_id" <?php echo $allocationRulesCanManage && $allocationRulesUsers !== [] ? 'required' : 'disabled'; ?>>
                                            <option value="" <?php echo !$allocationRuleHasAssignment ? 'selected' : ''; ?> disabled>Selecione um servidor</option>
                                            <?php if ($allocationRuleHasAssignment && !$allocationRuleUserIsListed): ?>
                                                <option value="<?php echo $allocationRulesEscape($allocationRuleAssignedId); ?>" selected><?php echo $allocationRulesEscape(($allocationRuleAssignedName !== '' ? $allocationRuleAssignedName : 'Servidor atual') . ' (fora da lista de elegíveis)'); ?></option>
                                            <?php endif; ?>
                                            <?php foreach ($allocationRulesUsers as $allocationRulesUser): ?>
                                                <?php $allocationUserId = (string) ($allocationRulesUser['id'] ?? ''); ?>
                                                <?php if ($allocationUserId === '') { continue; } ?>
                                                <option value="<?php echo $allocationRulesEscape($allocationUserId); ?>" <?php echo $allocationUserId === $allocationRuleAssignedId ? 'selected' : ''; ?>><?php echo $allocationRulesEscape($allocationRulesUser['name'] ?? 'Servidor'); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <?php if ($allocationRulesCanManage && $allocationRulesUsers === []): ?>
                                            <p class="allocation-rules-form-help">Não há servidores ativos e elegíveis para esta regra.</p>
                                        <?php endif; ?>
                                        <div class="allocation-rules-actions">
                                            <button class="allocation-rules-button allocation-rules-button--save" type="submit" name="action" value="save" <?php echo $allocationRulesCanManage && $allocationRulesUsers !== [] ? '' : 'disabled'; ?>>Salvar regra</button>
                                            <button class="allocation-rules-button allocation-rules-button--clear" type="submit" name="action" value="clear" formnovalidate <?php echo $allocationRulesCanManage && $allocationRuleHasAssignment ? '' : 'disabled'; ?>>Desativar regra</button>
                                        </div>
                                    </form>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    </details>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </main>

    <footer class="footer-page allocation-rules-footer">
        <div class="location">
            <span class="all">Aplicativo web desenvolvido integralmente por </span>
            <span class="specific">Jorge Reis Develop</span>
            <span class="all">- Copyright 2018 a 2026 - Todos os direitos reservados.</span>
        </div>
    </footer>
</body>
</html>
