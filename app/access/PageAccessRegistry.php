<?php
declare(strict_types=1);

require_once __DIR__ . '/AccessAreas.php';

/**
 * Uma entrada por chave de página (parâmetro frame.php?page=).
 *
 * kind:
 * - area_a: modo A — qualquer *-{area} (ESTAGIARIO ou SERVIDOR)
 * - areas_a: modo A em qualquer uma das áreas listadas
 * - exact: modo B — pelo menos um dos perfis listados (interseção exata)
 * - all_internal: usuário interno com pelo menos um composto OU elevado
 * - gestao: só ADMIN / CHEFIA
 * - consultas_partes | consultas_processos: regras globais de consulta
 * - externo_only: apenas fluxo externo (dashboard externo)
 * - deny: negar (página desconhecida na política)
 */
final class PageAccessRegistry
{
    /**
     * Páginas com modo B (perfil exato). Demais rotas de Cartório/Gabinete/Audiências usam modo A via area_a.
     * Ajuste esta lista conforme a matriz em docs/access/.
     *
     * @var array<string, list<string>>
     */
    private const EXACT_PAGE_PROFILES = [
        // Exemplo: 'produtividade' => ['SERVIDOR-CARTORIO'],
        'gestaoexpedicoes' => ['SERVIDOR-CARTORIO', 'ESTAGIARIO-CARTORIO', 'SERVIDOR-GABINETE', 'ESTAGIARIO-GABINETE'],
        'gestaoexpedicoesdetail' => ['SERVIDOR-CARTORIO', 'ESTAGIARIO-CARTORIO', 'SERVIDOR-GABINETE', 'ESTAGIARIO-GABINETE'],
    ];

    public static function ruleForPage(string $page): array
    {
        if (isset(self::EXACT_PAGE_PROFILES[$page])) {
            return ['kind' => 'exact', 'profiles' => self::EXACT_PAGE_PROFILES[$page]];
        }

        static $areaCartorio = ['kind' => 'area_a', 'area' => AccessAreas::CARTORIO];
        static $areaGabinete = ['kind' => 'area_a', 'area' => AccessAreas::GABINETE];
        static $areaAudiencias = ['kind' => 'area_a', 'area' => AccessAreas::AUDIENCIAS];
        /** Monitoramento eletrônico: qualquer usuário interno com perfil composto (cartório, gabinete ou audiências). */
        static $allInternal = ['kind' => 'all_internal'];

        $map = [
            'dashboard' => ['kind' => 'all_internal'],
            'dashboardexterno' => ['kind' => 'externo_only'],
            'cejusc' => $areaCartorio,
            'medidasprotetivas' => $areaCartorio,
            'cejusccreate' => $areaCartorio,
            'medidasprotetivascreate' => $areaCartorio,
            'cejuscedit' => $areaCartorio,
            'medidasprotetivasedit' => $areaCartorio,
            'editais' => $areaCartorio,
            'editaisedit' => $areaCartorio,
            'editaiscreate' => $areaCartorio,
            'guias' => $areaCartorio,
            'guiasedit' => $areaCartorio,
            'guiascreate' => $areaCartorio,
            'guiasrules' => $areaCartorio,
            'oficioscartorio' => $areaCartorio,
            'oficioscartorioedit' => $areaCartorio,
            'oficiosrules' => $areaCartorio,
            'cartasexpedidas' => $areaCartorio,
            'cartasexpedidasnova' => $areaCartorio,
            'cartasexpedidasrules' => $areaCartorio,
            'regrasalocacao' => $areaCartorio,
            'cartasexpedidasedit' => $areaCartorio,
            'cartasexpedidascreate' => $areaCartorio,
            'cartasrecebidas' => $areaCartorio,
            'cartasrecebidasedit' => $areaCartorio,
            'cartasrecebidascreate' => $areaCartorio,

            'oficiosgabinete' => $areaGabinete,
            'oficiosgabineteedit' => $areaGabinete,
            'monitoramentogabinete' => $allInternal,
            'monitoramentogabinetecreate' => $allInternal,
            'monitoramentogabineteedit' => $allInternal,
            'salapauta' => $areaAudiencias,
            'salaata' => $areaAudiencias,
            'salapainel' => $areaAudiencias,
            'salapaineldia' => $areaAudiencias,
            'estudapauta' => ['kind' => 'estudantes_readonly'],
            'estudapainel' => ['kind' => 'estudantes_readonly'],
            'salapautacreate' => $areaAudiencias,
            'salapautaedit' => $areaAudiencias,
            'salapautaparteedit' => $areaAudiencias,
            'reuspresos' => $areaGabinete,
            'reuspresossubstituto' => $areaGabinete,
            'reuspresoscreate' => $areaGabinete,
            'reuspresosedit' => $areaGabinete,

            'feriadoslist' => ['kind' => 'all_internal'],
            'alterardados' => ['kind' => 'all_internal'],

            'usuarios' => ['kind' => 'gestao'],
            'usuarioslist' => ['kind' => 'gestao'],
            'usuarioscreate' => ['kind' => 'gestao'],
            'usuariosedit' => ['kind' => 'gestao'],
            'skills' => ['kind' => 'all_internal'],
            // Módulo do Fokus (Expedições): qualquer usuário interno; a autorização fina é do próprio módulo.
            'fokusexpedicoes' => ['kind' => 'all_internal'],
            'skillspdfmarkdown' => ['kind' => 'all_internal'],
            'skillspdfintelligence' => ['kind' => 'all_internal'],
            'skillspdfsplit' => ['kind' => 'all_internal'],
            'feriadoscreate' => ['kind' => 'gestao'],
            'feriadosedit' => ['kind' => 'gestao'],

            'consultapartes' => ['kind' => 'consultas_partes'],
            'instituicoespublicas' => ['kind' => 'consultas_partes'],
            'partesinstituicoeslist' => ['kind' => 'consultas_partes'],
            'consultaprocessos' => ['kind' => 'consultas_processos'],
            'consultaprocessosedit' => ['kind' => 'consultas_processos'],
            'consultapjepublicoteste' => ['kind' => 'consultas_processos'],

            'consultapartescreate' => $areaCartorio,
            'consultapartesedit' => $areaCartorio,
            'instituicoespublicascreate' => ['kind' => 'all_internal'],
            'instituicoespublicasedit' => ['kind' => 'all_internal'],
            'processospartescreate' => $areaCartorio,
            'processosparteslist' => $areaCartorio,
            'processospartesedit' => $areaCartorio,
            'partesinstituicoescreate' => $areaCartorio,
            'partesinstituicoesedit' => $areaCartorio,

            '401' => ['kind' => 'all_internal'],
            '403' => ['kind' => 'all_internal'],
            '404' => ['kind' => 'all_internal'],
            '500' => ['kind' => 'all_internal'],
            '503' => ['kind' => 'all_internal'],
        ];

        $gestaoPagesFile = __DIR__ . '/GestaoExpedicoesPages.php';
        if (is_file($gestaoPagesFile)) {
            require_once $gestaoPagesFile;
            $operacaoExpedicoes = [
                'kind' => 'areas_a',
                'areas' => [AccessAreas::CARTORIO, AccessAreas::GABINETE],
            ];
            foreach (GestaoExpedicoesPages::operationalKeys() as $gestaoPage) {
                $map[$gestaoPage] = $operacaoExpedicoes;
            }
            foreach (GestaoExpedicoesPages::administrativeKeys() as $gestaoPage) {
                $map[$gestaoPage] = ['kind' => 'gestao'];
            }
        }

        return $map[$page] ?? ['kind' => 'deny'];
    }
}
