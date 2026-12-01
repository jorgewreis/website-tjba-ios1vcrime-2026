<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$manifest = json_decode((string) file_get_contents($root . '/composer.json'), true);
$lock = json_decode((string) file_get_contents($root . '/composer.lock'), true);
$constraint = $manifest['require']['phpmailer/phpmailer'] ?? '';
if (!is_string($constraint) || !str_starts_with($constraint, '^6.')) {
    fwrite(STDERR, "A restrição do PHPMailer saiu da linha 6 sem a avaliação isolada de SMTP.\n");
    exit(1);
}

$locked = null;
foreach ($lock['packages'] ?? [] as $package) {
    if (($package['name'] ?? '') === 'phpmailer/phpmailer') {
        $locked = (string) ($package['version'] ?? '');
        break;
    }
}
if ($locked !== 'v6.12.0') {
    fwrite(STDERR, "O lock do PHPMailer mudou de v6.12.0 para {$locked}.\n");
    exit(1);
}

$mailer = (string) file_get_contents($root . '/app/services/SmtpTransactionalMailer.php');
foreach (['->isSMTP()', '->setFrom(', '->addAddress(', '->send()'] as $call) {
    if (!str_contains($mailer, $call)) {
        fwrite(STDERR, "O mailer transacional não usa mais a API conferida: {$call}\n");
        exit(1);
    }
}

$decision = (string) file_get_contents($root . '/docs/90-releases/phpmailer-6-avaliacao.md');
if (!str_contains($decision, 'Permanecer na linha 6') || !str_contains($decision, 'v6.12.0')) {
    fwrite(STDERR, "A decisão de permanecer no PHPMailer 6 não está registrada.\n");
    exit(1);
}

echo "PASS PHPMailer permanece em v6.12.0\n";
