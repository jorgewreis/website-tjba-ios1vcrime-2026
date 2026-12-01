<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/app/access/PageAccessRegistry.php';

$frame = file_get_contents($root . '/public/frame.php');
$view = file_get_contents($root . '/app/views/internal/skills-pdf-intelligence.php');
$originalView = file_get_contents($root . '/app/views/internal/skills-pdf-markdown.php');
$oxrAdapter = file_get_contents($root . '/public/assets/js/modules/skills/pdf-intelligence-oxr.js');
$processor = file_get_contents($root . '/public/assets/js/modules/skills/pdf-intelligence.js');
$originalProcessor = file_get_contents($root . '/public/assets/js/modules/skills/pdf-markdown.js');
$integrationSmoke = file_get_contents($root . '/tests/skills/pdf-intelligence-integration-smoke.html');
$authenticatedBrowserSmoke = file_get_contents($root . '/tests/auth/rei73-browser-cdp.cjs');
$authRunner = file_get_contents($root . '/tests/auth/run-isolated-auth-e2e.ps1');
$dependencyLicenses = $root . '/public/assets/pdf-intelligence/LICENSES.md';
$route = PageAccessRegistry::ruleForPage('skillspdfintelligence');
$originalRoute = PageAccessRegistry::ruleForPage('skillspdfmarkdown');
$oxrHealthApi = $root . '/public/api/internal/pdf-intelligence/oxr/health.php';
$oxrParseApi = $root . '/public/api/internal/pdf-intelligence/oxr/parse.php';
$oxrGateway = file_get_contents($root . '/app/services/PdfIntelligenceOXRGateway.php');

// Exercise the real views in separate PHP processes: the disabled view exits early.
function renderFlaggedView(string $path, ?string $flag, ?string $oxrFlag = null): string
{
    $code = 'class Security { static function requireAuthentication(): void {} } '
        . 'function envValue(string $key, mixed $default = null): mixed { $v = getenv($key); return $v === false || trim($v) === "" ? $default : trim($v); } '
        . 'putenv(' . var_export($flag === null ? 'PDF_INTELLIGENCE_ENABLED' : 'PDF_INTELLIGENCE_ENABLED=' . $flag, true) . '); '
        . 'putenv(' . var_export($oxrFlag === null ? 'PDF_INTELLIGENCE_OXR_ENABLED' : 'PDF_INTELLIGENCE_OXR_ENABLED=' . $oxrFlag, true) . '); '
        . 'http_response_code(200); register_shutdown_function(static function() { echo "|HTTP:" . http_response_code(); }); '
        . 'require ' . var_export($path, true) . ';';
    $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Subprocesso PHP indisponível.');
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($process) !== 0) throw new RuntimeException('Falha no fixture: ' . $err);
    return $out;
}
$oxrView = renderFlaggedView($root . '/app/views/internal/skills-pdf-intelligence.php', '1', '1');
$localView = renderFlaggedView($root . '/app/views/internal/skills-pdf-intelligence.php', '1', '0');
if (!str_contains($oxrView, 'o arquivo é enviado ao gateway da aplicação') || !str_contains($oxrView, 'disponibilidade do gateway será verificada') || str_contains($oxrView, 'gateway privado habilitado')) {
    throw new RuntimeException('O modo OXR deve informar o envio e não presumir disponibilidade do gateway.');
}
if (str_contains($localView, 'o arquivo é enviado ao gateway da aplicação') || !str_contains($localView, 'integração privada desabilitada') || !str_contains($localView, 'o PDF é lido no navegador')) {
    throw new RuntimeException('A privacidade das modalidades locais e a flag OXR desligada devem ser informadas.');
}
foreach ([null, '0', 'true', '1'] as $flag) {
    $enabled = $flag === null || $flag === '1';
    $menu = renderFlaggedView($root . '/app/views/internal/skills.php', $flag);
    $page = renderFlaggedView($root . '/app/views/internal/skills-pdf-intelligence.php', $flag);
    if (str_contains($menu, 'id="skills-intelligence-title"') !== $enabled || !str_contains($menu, 'id="skills-markdown-title"')) {
        throw new RuntimeException('O menu deve habilitar a versão experimental por padrão, respeitar a flag e manter a ferramenta original.');
    }
    if ($enabled ? !str_contains($page, 'id="pdfi-input"') || !str_ends_with($page, '|HTTP:200') : $page !== '|HTTP:404') {
        throw new RuntimeException('A view deve ficar disponível por padrão e respeitar uma desativação explícita.');
    }
}

if (!is_array($route) || ($route['kind'] ?? null) !== 'all_internal') {
    throw new RuntimeException('A rota experimental deve exigir acesso interno.');
}
if ($route !== $originalRoute) {
    throw new RuntimeException('A rota experimental deve preservar a política da ferramenta atual.');
}
if (!is_string($frame) || !str_contains($frame, "'skillspdfintelligence' => \$PAGES . '/skills-pdf-intelligence.php'")) {
    throw new RuntimeException('A rota experimental precisa resolver para sua view própria.');
}
if (!is_string($view) || !str_contains($view, 'Security::requireAuthentication();')) {
    throw new RuntimeException('A view experimental deve exigir autenticação.');
}
if (!is_string($view) || !str_contains($view, "getenv('PDF_INTELLIGENCE_OXR_ENABLED') === '1'")) {
    throw new RuntimeException('OXR só pode ser ativado por uma feature flag de ambiente explícita.');
}
if (!is_file($oxrHealthApi) || !is_file($oxrParseApi)
    || !str_contains((string) file_get_contents($oxrHealthApi), "requireAccess(['skillspdfintelligence'], false)")
    || !str_contains((string) file_get_contents($oxrParseApi), "requireAccess(['skillspdfintelligence'], true)")
    || !str_contains((string) file_get_contents($oxrParseApi), 'Security::verifyCSRFToken')
    || !str_contains((string) $oxrGateway, 'CURLOPT_FOLLOWLOCATION => false')
    || !str_contains((string) $oxrGateway, "CURLOPT_PROXY => ''")
    || !str_contains((string) $oxrGateway, "CURLOPT_NOPROXY => '*'")
    || !str_contains((string) $oxrGateway, 'isPrivateBaseUrl')) {
    throw new RuntimeException('O gateway OXR deve existir, exigir acesso interno/CSRF e bloquear destinos públicos e redirects.');
}
if (!is_string($oxrAdapter) || !str_contains($oxrAdapter, "var GATEWAY = '/api/internal/pdf-intelligence/oxr'")) {
    throw new RuntimeException('OXR só pode apontar para o gateway privado da aplicação.');
}
if (!is_string($view) || str_contains($view, 'cdnjs.cloudflare.com') || !str_contains($view, 'type="module" src="/assets/pdf-intelligence/pdfjs/6.5.438/pdfjs-bootstrap.js?v=6.5.438.1"') || !str_contains($view, '/assets/pdf-intelligence/jszip/3.10.1/jszip.min.js')) {
    throw new RuntimeException('A ferramenta experimental deve carregar PDF.js com MIME compatível e JSZip localmente, sem CDN público.');
}
if (!is_string($processor) || !str_contains($processor, "'/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.worker.min.js?v=6.5.438.1'") || !str_contains($processor, "'/assets/pdf-intelligence/pdfjs/6.5.438/cmaps/'") || !str_contains($processor, "'/assets/pdf-intelligence/pdfjs/6.5.438/standard_fonts/'")) {
    throw new RuntimeException('Worker, CMaps e fontes do PDF.js experimental devem permanecer locais e versionados com a API.');
}
if (is_file($root . '/.htaccess') || is_file($root . '/public/.htaccess')) {
    throw new RuntimeException('O MIME do PDF.js não pode depender de .htaccess: o deploy recarrega nginx e o document root é public/.');
}
if (!is_string($processor) || !str_contains($processor, 'isEvalSupported: false') || str_contains($processor, 'enableScripting: false')) {
    throw new RuntimeException('O PDF.js experimental deve desabilitar avaliação dinâmica sem depender de opção de scripting não suportada.');
}
if (!is_file($dependencyLicenses)) {
    throw new RuntimeException('Os assets locais de terceiros devem incluir inventário de licenças.');
}
if (!is_file($root . '/public/assets/pdf-intelligence/pdfjs/6.5.438/pdfjs-bootstrap.js') || !is_file($root . '/public/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.min.js') || !is_file($root . '/public/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.worker.min.js') || !is_file($root . '/public/assets/pdf-intelligence/pdfjs/6.5.438/wasm/LICENSE_PDFJS_QUICKJS')) {
    throw new RuntimeException('Os módulos PDF.js com MIME JavaScript compatível e os avisos do WASM devem estar instalados localmente.');
}
$pdfjsBuildModule = $root . '/public/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.min.mjs';
$pdfjsBuildAlias = $root . '/public/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.min.js';
$pdfjsWorkerModule = $root . '/public/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.worker.min.mjs';
$pdfjsWorkerAlias = $root . '/public/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.worker.min.js';
$pdfjsBootstrap = file_get_contents($root . '/public/assets/pdf-intelligence/pdfjs/6.5.438/pdfjs-bootstrap.js');
if (hash_file('sha256', $pdfjsBuildModule) !== hash_file('sha256', $pdfjsBuildAlias)
    || hash_file('sha256', $pdfjsWorkerModule) !== hash_file('sha256', $pdfjsWorkerAlias)
    || !is_string($pdfjsBootstrap)
    || !str_contains($pdfjsBootstrap, "from './build/pdf.min.js?v=6.5.438.1'")) {
    throw new RuntimeException('Os aliases .js devem preservar os módulos PDF.js e apontar para o build com MIME JavaScript padrão.');
}
foreach ([
    '/public/assets/pdf-intelligence/jszip/3.10.1/jszip.min.js',
    '/public/assets/ocr/tesseract/7.0.0/tesseract.min.js',
    '/public/assets/ocr/tesseract/7.0.0/worker.min.js',
    '/public/assets/ocr/tesseract/7.0.0/core/tesseract-core-lstm.wasm',
    '/public/assets/ocr/tesseract/7.0.0/core/tesseract-core-lstm.wasm.js',
    '/public/assets/ocr/tesseract/7.0.0/lang/tessdata-best-e12c65a915945e4c28e237a9b52bc4a8f39a0cec/por.traineddata.gz',
] as $asset) {
    if (!is_file($root . $asset)) throw new RuntimeException('Asset local necessário ao PDF/OCR ausente: ' . $asset);
}
if (!is_string($integrationSmoke) || !str_contains($integrationSmoke, '/assets/pdf-intelligence/pdfjs/6.5.438/pdfjs-bootstrap.js') || !str_contains($integrationSmoke, '/assets/js/modules/skills/pdf-intelligence.js') || !str_contains($integrationSmoke, '/assets/ocr/tesseract/7.0.0/tesseract.min.js')) {
    throw new RuntimeException('O smoke integrado deve exercitar o bootstrap ESM e os módulos reais da interface experimental.');
}
if (!is_string($authenticatedBrowserSmoke) || !str_contains($authenticatedBrowserSmoke, 'frame.php?page=skillspdfintelligence') || !str_contains($authenticatedBrowserSmoke, 'pdfFixtures.createTextPdf') || !str_contains($authenticatedBrowserSmoke, 'pdfi-markdown') || !str_contains($authenticatedBrowserSmoke, "const assetPathname = asset => new URL(asset, 'http://auth-sandbox.test').pathname") || !str_contains($authenticatedBrowserSmoke, 'pdfAssets.get(assetPathname(asset))') || !str_contains($authenticatedBrowserSmoke, 'pdfAssetMimeTypes.get(assetPathname(asset))') || !str_contains($authenticatedBrowserSmoke, 'Network.clearBrowserCookies') || !str_contains($authenticatedBrowserSmoke, 'pdfRouteStatus === 401')) {
    throw new RuntimeException('O E2E autenticado deve processar fixture PDF pela rota real e recusar acesso sem sessão.');
}
if (!is_string($authRunner) || !str_contains($authRunner, "tests/skills/pdf-intelligence-fixtures.js") || !str_contains($authRunner, "tests/auth/rei73-browser-cdp.cjs")) {
    throw new RuntimeException('O runner isolado de autenticação deve disponibilizar a fixture ao navegador.');
}
foreach (['pdfi-input', 'pdfi-dropzone', 'pdfi-cancel', 'pdfi-zip', 'pdfi-overall', 'pdfi-progress', 'pdfi-progress-label', 'pdfi-announcement', 'pdfi-count', 'pdfi-list', 'pdfi-results', 'pdfi-result-file', 'pdfi-download-md', 'pdfi-download-json', 'pdfi-report', 'pdfi-page-report', 'pdfi-warnings', 'pdfi-original', 'pdfi-original-canvas', 'pdfi-preview-page', 'pdfi-preview-page-count', 'pdfi-preview-status', 'pdfi-preview-prev', 'pdfi-preview-next', 'pdfi-markdown'] as $elementId) {
    if (!str_contains($view, 'id="' . $elementId . '"') || !str_contains($integrationSmoke, 'id="' . $elementId . '"')) {
        throw new RuntimeException('O contrato de elementos do smoke integrado divergiu da view: ' . $elementId);
    }
}
if (str_contains($view, '<iframe id="pdfi-original"') || str_contains($integrationSmoke, '<iframe id="pdfi-original"')) {
    throw new RuntimeException('A prévia original deve ser rasterizada em canvas local, sem viewer PDF nativo no iframe.');
}
if (is_dir($root . '/public/assets/pdf-intelligence/pdfjs/3.11.174')) {
    throw new RuntimeException('A cópia antiga do PDF.js 3.11.174 deve sair do repositório.');
}
if (!is_string($originalView) || str_contains($originalView, 'cdnjs.cloudflare.com') || str_contains($originalView, '3.11.174') || !str_contains($originalView, '/assets/pdf-intelligence/pdfjs/6.5.438/pdfjs-bootstrap.js?v=6.5.438.1') || !str_contains($originalView, '/assets/pdf-intelligence/jszip/3.10.1/jszip.min.js')) {
    throw new RuntimeException('A ferramenta PDF para Markdown atual deve usar o PDF.js 6.5.438 local, sem CDN público.');
}
if (!is_string($originalProcessor) || str_contains($originalProcessor, '3.11.174') || !str_contains($originalProcessor, "'/assets/pdf-intelligence/pdfjs/6.5.438/build/pdf.worker.min.js?v=6.5.438.1'") || !str_contains($originalProcessor, 'isEvalSupported: false')) {
    throw new RuntimeException('A ferramenta atual deve carregar o worker PDF.js local.');
}
if (!is_string($originalProcessor) || !str_contains($originalProcessor, 'isEvalSupported: false') || str_contains($originalProcessor, 'enableScripting: false')) {
    throw new RuntimeException('O PDF.js original deve desabilitar avaliação dinâmica sem depender de opção de scripting não suportada.');
}

echo "PASS PDF Intelligence access policy\n";
