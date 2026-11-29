<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/services/PdfIntelligenceOXRGateway.php';

$cases = [
    'http://127.0.0.1:8000' => true,
    'http://10.20.30.40:8000' => false,
    'https://10.20.30.40:8000' => true,
    'https://172.16.2.9:8443/v1' => true,
    'http://192.168.1.20' => true,
    'https://8.8.8.8' => false,
    'https://example.com' => false,
    'http://169.254.169.254' => false,
    'http://0.0.0.0:8000' => false,
    'http://192.168.1.20' => false,
    'http://127.0.0.1:8000/path' => false,
    'http://user:pass@127.0.0.1:8000' => false,
    'http://127.0.0.1:8000?v=1' => false,
    'file:///etc/passwd' => false,
];
foreach ($cases as $url => $expected) {
    if (PdfIntelligenceOXRGateway::isPrivateBaseUrl($url) !== $expected) {
        throw new RuntimeException('Falha na validação de URL privada OXR: ' . $url);
    }
}

putenv('PDF_INTELLIGENCE_OXR_ENABLED=0');
putenv('OXR_PRIVATE_BASE_URL=http://127.0.0.1:8000');
if (PdfIntelligenceOXRGateway::configuration() !== null) {
    throw new RuntimeException('A integração OXR deve permanecer fechada quando a flag está desligada.');
}
putenv('PDF_INTELLIGENCE_OXR_ENABLED=1');
putenv('OXR_PRIVATE_BASE_URL=https://example.com');
if (PdfIntelligenceOXRGateway::configuration() !== null) {
    throw new RuntimeException('A integração OXR deve falhar fechada para endpoint público.');
}
putenv('OXR_PRIVATE_BASE_URL=http://127.0.0.1:8000');
if (PdfIntelligenceOXRGateway::configuration() === null) {
    throw new RuntimeException('Configuração privada local válida deveria ser aceita para readiness.');
}

echo "PASS PDF Intelligence OXR gateway configuration and SSRF policy\n";
