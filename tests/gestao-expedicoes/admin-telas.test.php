<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/views/internal/gestao-expedicoes/render.php';
function geAdminFail(string $message): void { throw new RuntimeException($message); }
function geAdminCapturar(callable $render): string {
    ob_start(); $render(); $html = ob_get_clean();
    if (!is_string($html)) { geAdminFail('sem html'); }
    return $html;
}
function geAdminExige(string $html, string $trecho, string $mensagem): void {
    if (!str_contains($html, $trecho)) { geAdminFail($mensagem); }
}
function geAdminRecusa(string $html, string $trecho, string $mensagem): void {
    if (str_contains($html, $trecho)) { geAdminFail($mensagem); }
}
$lista = geAdminCapturar(static function (): void {
    geAdminCatalogoLista([
        'titulo' => 'Verbos', 'descricao' => 'Catálogo.', 'vazio' => 'Nenhum verbo cadastrado.',
        'itens' => [
            ['id' => 'EGV-00000000000000000000000001', 'nome' => 'Expedir', 'ordem' => 1, 'ativo' => 1],
            ['id' => 'EGV-00000000000000000000000002', 'nome' => 'Arquivar', 'ordem' => 2, 'ativo' => 0],
        ],
        'entidade' => 'verbo',
    ]);
});

$form = geAdminCapturar(static function (): void {
    geAdminCatalogoForm([
        'legenda' => 'Nome do verbo', 'placeholder' => 'Digite o nome do verbo', 'max' => 80,
        'criar' => '/api/gestao-expedicoes/admin/verbos-criar.php',
        'atualizar' => '/api/gestao-expedicoes/admin/verbos-atualizar.php',
        'desativar' => '/api/gestao-expedicoes/admin/verbos-desativar.php',
    ]);
});

$formTipo = geAdminCapturar(static function (): void {
    geAdminCatalogoForm([
        'legenda' => 'Nome do tipo de tarefa', 'placeholder' => 'Digite o nome do tipo de tarefa', 'max' => 160,
        'criar' => '/api/gestao-expedicoes/admin/tipos-criar.php',
        'atualizar' => '/api/gestao-expedicoes/admin/tipos-atualizar.php',
        'desativar' => '/api/gestao-expedicoes/admin/tipos-desativar.php',
    ]);
});

$regraForm = geAdminCapturar(static function (): void {
    geAdminRegrasForm([['id' => 'ECA-00000000000000000000000001', 'nome' => 'Carta sintética']], 'ECA-00000000000000000000000001');
});

$regras = geAdminCapturar(static function (): void {
    geAdminRegrasLista([
        'categorias' => [['id' => 'ECA-00000000000000000000000001', 'nome' => 'Carta sintética']],
        'categoriaId' => 'ECA-00000000000000000000000001',
        'regras' => [[
            'id' => 'EGR-00000000000000000000000001', 'nome' => 'Fluxo sintético', 'estrutura' => 'plana',
            'titulo_tarefa_principal' => null, 'ativo' => 1, 'etapas' => [],
        ]],
    ]);
});

geAdminExige($lista, 'Expedir', 'REI-458 deve listar o verbo sintético');
geAdminExige($lista, 'Inativo', 'REI-458 deve mostrar o verbo inativo');
geAdminRecusa($lista, 'data-ge-desativar="EGV-00000000000000000000000002"', 'REI-458 não redesativa item inativo');
geAdminExige($form, 'verbos-criar.php', 'REI-459 deve usar a API de verbos');
geAdminExige($formTipo, 'tipos-criar.php', 'REI-461 deve usar a API de tipos');
geAdminExige($regraForm, 'value="hierarquica"', 'REI-465 deve oferecer hierarquia');
geAdminExige($regras, 'Fluxo sintético', 'REI-464 deve listar a regra do tipo');
echo "PASS etapa 6\n";
