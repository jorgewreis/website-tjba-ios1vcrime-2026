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
