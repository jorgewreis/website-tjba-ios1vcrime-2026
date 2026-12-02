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
        'titulares' => [],
        'tiposEtapa' => [],
        'regras' => [],
        'filas' => [],
        'regra' => null,
        'nomes' => [],
        'categoriaId' => '',
        'detalhe' => null,
        'expedicoes' => [],
        'total' => 0,
        'paginaAtual' => 1,
        'paginas' => 1,
        'filtros' => ['situacao' => '', 'processo' => '', 'categoria_id' => '', 'regra_id' => '', 'vencimento' => ''],
    ];
    $paginas = [
        'gestaoexpedicoesverbos',
        'gestaoexpedicoescategorias',
        'gestaoexpedicoestipos',
        'gestaoexpedicoesdestinos',
        'gestaoexpedicoesmeios',
        'gestaoexpedicoesregras',
        'gestaoexpedicoesregrasetapas',
        'gestaoexpedicoes',
        'gestaoexpedicoescreate',
        'gestaoexpedicoesdetalhe',
    ];
    if (!in_array($pagina, $paginas, true)) {
        return $contexto;
    }

    try {
        require_once dirname(__DIR__, 3) . '/helpers/Conection.php';
        require_once dirname(__DIR__, 3) . '/helpers/ApiErrorReporter.php';
        require_once dirname(__DIR__, 3) . '/services/GestaoExpedicoesCatalogosService.php';
        require_once dirname(__DIR__, 3) . '/services/GestaoExpedicoesRegrasService.php';
        require_once dirname(__DIR__, 3) . '/repositories/GestaoExpedicoesRepository.php';
        require_once dirname(__DIR__, 3) . '/services/GestaoExpedicoesService.php';
        $pdo = Conection::getInstance()->getConnection();
        $catalogos = new GestaoExpedicoesCatalogosService($pdo);
        $regras = new GestaoExpedicoesRegrasService($pdo);
        $contexto['verbos'] = $catalogos->listarVerbos();
        $contexto['tipos'] = $catalogos->listarTiposTarefa();
        $nomesCategoria = [];
        foreach ($catalogos->listarTiposExpedicao() as $categoriaItem) {
            if (is_array($categoriaItem) && isset($categoriaItem['id'], $categoriaItem['nome'])) {
                $nomesCategoria[(string) $categoriaItem['id']] = (string) $categoriaItem['nome'];
            }
        }
        foreach ($contexto['tipos'] as &$tipoItem) {
            if (!is_array($tipoItem)) {
                continue;
            }
            $vinculos = is_array($tipoItem['categoria_ids'] ?? null) ? $tipoItem['categoria_ids'] : [];
            $rotulos = [];
            foreach ($vinculos as $vinculoId) {
                $vinculoId = (string) $vinculoId;
                $rotulos[] = $nomesCategoria[$vinculoId] ?? $vinculoId;
            }
            sort($rotulos, SORT_NATURAL | SORT_FLAG_CASE);
            $tipoItem['categoria_rotulos'] = $rotulos;
        }
        unset($tipoItem);
        $contexto['categorias'] = $pagina === 'gestaoexpedicoescategorias'
            ? $catalogos->listarTiposExpedicao()
            : $catalogos->listarTiposExpedicaoAtivos();
        $ativos = $catalogos->listarCatalogosAtivos();
        $contexto['destinos'] = $pagina === 'gestaoexpedicoesdestinos'
            ? $catalogos->listarDestinos()
            : $ativos['destinos'];
        $contexto['meios'] = $pagina === 'gestaoexpedicoesmeios'
            ? $catalogos->listarMeios()
            : $ativos['meios'];
        $contexto['titulares'] = $regras->listarTitularesDisponiveis();
        $contexto['nomes'] = geAdminMapaNomes($contexto);

        if ($pagina === 'gestaoexpedicoesregras') {
            $categoriaId = trim((string) ($_GET['categoria_id'] ?? ''));
            if ($categoriaId !== '' && geAdminIdValido($categoriaId, 'ECA') && geAdminIdNaLista($categoriaId, $contexto['categorias'])) {
                $contexto['categoriaId'] = $categoriaId;
                $contexto['regras'] = $regras->listarRegrasPorCategoria($categoriaId, false);
            }
        }
        if ($pagina === 'gestaoexpedicoes') {
            $ator = trim((string) ($_SESSION['id_usuario'] ?? ''));
            $contexto['filtros'] = [
                'situacao' => array_key_exists('situacao', $_GET) ? trim((string) $_GET['situacao']) : 'abertas',
                'processo' => trim((string) ($_GET['processo'] ?? '')),
                'categoria_id' => trim((string) ($_GET['categoria_id'] ?? '')),
                'regra_id' => trim((string) ($_GET['regra_id'] ?? '')),
                'vencimento' => trim((string) ($_GET['vencimento'] ?? '')),
            ];
            $contexto['regras'] = $regras->listarRegrasAtivas();
            $paginaAtual = isset($_GET['page_number']) ? max(1, (int) $_GET['page_number']) : 1;
            $limite = 20;
            $repositorio = new GestaoExpedicoesRepository($pdo);
            $contexto['total'] = $repositorio->contarVisiveis($ator, $contexto['filtros']);
            $contexto['paginas'] = max(1, (int) ceil($contexto['total'] / $limite));
            $contexto['paginaAtual'] = min($paginaAtual, $contexto['paginas']);
            $contexto['expedicoes'] = $repositorio->listarVisiveis(
                $ator,
                $contexto['filtros'],
                $limite,
                ($contexto['paginaAtual'] - 1) * $limite
            );
            $nomesTitular = [];
            foreach ($contexto['titulares'] as $titular) {
                if (is_array($titular) && isset($titular['id'], $titular['nome'])) {
                    $nomesTitular[(string) $titular['id']] = (string) $titular['nome'];
                }
            }
            $filas = [];
            foreach ($repositorio->resumirFilasVisiveis($ator) as $fila) {
                $titularesRegra = [];
                foreach ($contexto['regras'] as $regraItem) {
                    if ((string) ($regraItem['id'] ?? '') !== (string) ($fila['regra_id'] ?? '')) {
                        continue;
                    }
                    foreach (is_array($regraItem['etapas'] ?? null) ? $regraItem['etapas'] : [] as $etapaFila) {
                        $titularId = trim((string) ($etapaFila['responsavel_id'] ?? ''));
                        if ($titularId === '') {
                            continue;
                        }
                        $titularesRegra[$titularId] = $nomesTitular[$titularId] ?? $titularId;
                    }
                }
                $fila['titulares'] = array_values($titularesRegra);
                $filas[] = $fila;
            }
            $contexto['filas'] = $filas;
        }
        if ($pagina === 'gestaoexpedicoesdetalhe') {
            $expedicaoId = trim((string) ($_GET['id'] ?? ''));
            if ($expedicaoId !== '' && geAdminIdValido($expedicaoId, 'GEX')) {
                $contexto['detalhe'] = (new GestaoExpedicoesService($pdo))->detalhar($expedicaoId);
            } else {
                $contexto['erro'] = 'Expedição não encontrada.';
            }
        }
        if ($pagina === 'gestaoexpedicoesregrasetapas') {
            $regraId = trim((string) ($_GET['regra_id'] ?? ''));
            if ($regraId !== '' && geAdminIdValido($regraId, 'EGR')) {
                $contexto['regra'] = $regras->consultarRegra($regraId);
                if ($contexto['regra'] === null) {
                    $contexto['erro'] = 'Regra não encontrada.';
                } elseif (is_array($contexto['regra'])) {
                    $categoriaRegra = trim((string) ($contexto['regra']['categoria_id'] ?? ''));
                    $contexto['tiposEtapa'] = $categoriaRegra === ''
                        ? geAdminSomenteAtivos($contexto['tipos'])
                        : $catalogos->listarTiposTarefaAtivosPorCategoria($categoriaRegra);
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
    foreach (['verbos', 'tipos', 'destinos', 'meios', 'titulares'] as $chave) {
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
