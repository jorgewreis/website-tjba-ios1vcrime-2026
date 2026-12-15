<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../app/helpers/bootstrap.php';

$iframeSrc = '/views/public/cadastro-form.php';
$pageTitle  = 'Cadastro de estudantes - Primeira Vara Crime de Ilhéus';

// Mesmo visual da entrada (15/12/2026): cartão de vidro sobre a foto, com troca de cartões a partir do login.
$layoutVisual = 'vidro';
$cartaoInicial = 'cadastro';

include __DIR__ . '/_layout_login.php';
