<?php
declare(strict_types=1);

require_once __DIR__ . '/render.php';

/** @return array<string, mixed> */
function geAdminCarregar(string $pagina): array
{
    $contexto = [
        'erro' => null,
        'verbos' => [],
        'tipos' => [],
        'categorias' => [],
        'destinos' => [],
        'meios' => [],
        'alocacoes' => [],
        'regras' => [],
        'regra' => null,
        'nomes' => [],
        'categoriaId' => '',
    ];
    $paginas = [
        'gestaoexpedicoesverbos',
        'gestaoexpedicoestipos',
        'gestaoexpedicoesregras',
        'gestaoexpedicoesregrasetapas',
    ];
    if (!in_array($pagina, $paginas, true)) {
        return $contexto;
    }

    try {
        require_once dirname(__DIR__, 3) . '/helpers/Conection.php';
        require_once dirname(__DIR__, 3) . '/helpers/ApiErrorReporter.php';
        require_once dirname(__DIR__, 3) . '/services/GestaoExpedicoesCatalogosService.php';
        require_once dirname(__DIR__, 3) . '/services/GestaoExpedicoesRegrasService.php';
        $pdo = Conection::getInstance()->getConnection();
        $catalogos = new GestaoExpedicoesCatalogosService($pdo);
        $regras = new GestaoExpedicoesRegrasService($pdo);
        $contexto['verbos'] = $catalogos->listarVerbos();
        $contexto['tipos'] = $catalogos->listarTiposTarefa();
        $contexto['categorias'] = $catalogos->listarTiposExpedicaoAtivos();
        $ativos = $catalogos->listarCatalogosAtivos();
        $contexto['destinos'] = $ativos['destinos'];
        $contexto['meios'] = $ativos['meios'];
        $contexto['alocacoes'] = $regras->listarAlocacoesDisponiveis();
        $contexto['nomes'] = geAdminMapaNomes($contexto);

        if ($pagina === 'gestaoexpedicoesregras') {
            $categoriaId = trim((string) ($_GET['categoria_id'] ?? ''));
            if ($categoriaId !== '' && geAdminIdValido($categoriaId, 'ECA') && geAdminIdNaLista($categoriaId, $contexto['categorias'])) {
                $contexto['categoriaId'] = $categoriaId;
                $contexto['regras'] = $regras->listarRegrasPorCategoria($categoriaId, false);
            }
        }
        if ($pagina === 'gestaoexpedicoesregrasetapas') {
            $regraId = trim((string) ($_GET['regra_id'] ?? ''));
            if ($regraId !== '' && geAdminIdValido($regraId, 'EGR')) {
                $contexto['regra'] = $regras->consultarRegra($regraId);
                if ($contexto['regra'] === null) {
                    $contexto['erro'] = 'Regra não encontrada.';
                }
            }
        }
    } catch (Throwable $exception) {
        if (class_exists('ApiErrorReporter')) {
            ApiErrorReporter::logUnexpected($exception, 'app/views/internal/gestao-expedicoes');
        }
        $contexto['erro'] = 'Não foi possível carregar os dados administrativos.';
    }

    return $contexto;
}

/** @param array<string, mixed> $contexto @return array<string, string> */
function geAdminMapaNomes(array $contexto): array
{
    $mapa = [];
    foreach (['verbos', 'tipos', 'destinos', 'meios'] as $chave) {
        foreach ($contexto[$chave] as $item) {
            if (is_array($item) && isset($item['id'], $item['nome'])) {
                $mapa[(string) $item['id']] = (string) $item['nome'];
            }
        }
    }

    return $mapa;
}

function geAdminIdValido(string $id, string $prefixo): bool
{
    return preg_match('/^' . preg_quote($prefixo, '/') . '-[A-Z0-9]{26}$/', $id) === 1;
}

/** @param list<array<string, mixed>> $itens */
function geAdminIdNaLista(string $id, array $itens): bool
{
    foreach ($itens as $item) {
        if ((string) ($item['id'] ?? '') === $id) {
            return true;
        }
    }

    return false;
}

/** @param list<array<string, mixed>> $itens @return list<array<string, mixed>> */
function geAdminSomenteAtivos(array $itens): array
{
    return array_values(array_filter(
        $itens,
        static fn (array $item): bool => (int) ($item['ativo'] ?? 0) === 1
    ));
}
