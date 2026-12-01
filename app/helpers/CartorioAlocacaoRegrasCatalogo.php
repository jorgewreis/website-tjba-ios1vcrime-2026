<?php
declare(strict_types=1);

/** Catálogo fechado das regras de alocação que têm consumidor no Cartório. */
final class CartorioAlocacaoRegrasCatalogo
{
    /** @return list<array{code:string,module:string,moduleLabel:string,taskType:string,taskLabel:string,description:string}> */
    public static function all(): array
    {
        return [
            self::rule('ALLOCATE-CARTAS-EXPEDIDAS-CADASTRO', 'cartas_expedidas', 'Cartas Expedidas', 'cadastro_expedicao', 'Cadastro/Expedição', 'Aplicada ao iniciar o cadastro/expedição da carta.'),
            self::rule('ALLOCATE-CARTAS-EXPEDIDAS-ENVIO', 'cartas_expedidas', 'Cartas Expedidas', 'envio', 'Envio', 'Aplicada ao iniciar a etapa de envio.'),
            self::rule('ALLOCATE-CARTAS-EXPEDIDAS-DEVOLUCAO', 'cartas_expedidas', 'Cartas Expedidas', 'devolucao', 'Juntada/devolução', 'Aplicada quando a carta avança do envio para a etapa de juntada/devolução.'),
            self::rule('ALLOCATE-CARTASRECEBIDAS', 'cartas_recebidas', 'Cartas Recebidas', 'cumprimento', 'Cumprimento', 'Responsável pelo cumprimento de novas cartas recebidas.'),
            self::rule('ALLOCATE-CARTASRECEBIDAS-DEVOLUCAO', 'cartas_recebidas', 'Cartas Recebidas', 'devolucao', 'Devolução', 'Responsável aplicado ao iniciar a etapa de devolução.'),
            self::rule('ALLOCATE-CARTASRECEBIDAS-BAIXA', 'cartas_recebidas', 'Cartas Recebidas', 'baixa', 'Baixa', 'Responsável próprio aplicado ao iniciar a etapa de baixa.'),
            self::rule('ALLOCATE-CARTORIOOFICIOS', 'oficios', 'Ofícios', 'envio', 'Envio', 'Regra legada de responsável pelo envio de ofícios.'),
            self::rule('ALLOCATE-CARTORIOOFICIOS-JUNTADA', 'oficios', 'Ofícios', 'juntada', 'Juntada', 'Responsável aplicado ao iniciar a juntada.'),
            self::rule('ALLOCATE-EDITAIS', 'editais', 'Editais', 'publicacao', 'Certificação da publicação', 'Regra legada aplicada à primeira etapa operacional de publicação.'),
            self::rule('ALLOCATE-EDITAIS-CERTIFICACAO-DECURSO', 'editais', 'Editais', 'decurso', 'Certificação do decurso', 'Responsável aplicado ao iniciar a etapa de decurso.'),
            self::rule('ALLOCATE-GUIAS', 'guias', 'Guias', 'cadastro', 'Cadastro e expedição', 'Regra legada aplicada no cadastro da guia.'),
            self::rule('ALLOCATE-GUIAS-CALCULO', 'guias', 'Guias', 'calculo', 'Cálculo da pena e multa', 'Responsável aplicado ao iniciar o cálculo.'),
            self::rule('ALLOCATE-GUIAS-EXPEDICAO', 'guias', 'Guias', 'expedicao', 'Expedição da guia', 'Responsável aplicado ao iniciar a expedição.'),
            self::rule('ALLOCATE-GUIAS-ASSINATURA', 'guias', 'Guias', 'assinatura', 'Aguardando assinatura', 'Responsável aplicado ao iniciar a etapa de assinatura.'),
            self::rule('ALLOCATE-GUIAS-JUNTADA-AUTOMATICA', 'guias', 'Guias', 'juntada_automatica', 'Juntada automática', 'Responsável aplicado ao iniciar a juntada automática.'),
            self::rule('ALLOCATE-GUIAS-GERAR-PDF', 'guias', 'Guias', 'pdf', 'Gerar PDF', 'Responsável aplicado ao iniciar a geração do PDF.'),
            self::rule('ALLOCATE-GUIAS-ENVIO', 'guias', 'Guias', 'envio', 'Envio da guia', 'Responsável aplicado ao iniciar o envio.'),
            self::rule('ALLOCATE-GUIAS-JUNTADA-TERMO', 'guias', 'Guias', 'juntada_termo', 'Juntada do termo de envio', 'Responsável aplicado ao iniciar a juntada do termo.'),
            self::rule('ALLOCATE-MEDIDAS-PROTETIVAS', 'medidas_protetivas', 'Medidas Protetivas', 'cadastro', 'Cadastro e encaminhamento', 'Responsável aplicado apenas a novos registros da página CEJUSC renomeada.'),
        ];
    }

    /** @return array{code:string,module:string,moduleLabel:string,taskType:string,taskLabel:string,description:string}|null */
    public static function find(string $code): ?array
    {
        foreach (self::all() as $rule) {
            if (hash_equals($rule['code'], trim($code))) {
                return $rule;
            }
        }
        return null;
    }

    private static function rule(string $code, string $module, string $moduleLabel, string $taskType, string $taskLabel, string $description): array
    {
        return compact('code', 'module', 'moduleLabel', 'taskType', 'taskLabel', 'description');
    }
}
