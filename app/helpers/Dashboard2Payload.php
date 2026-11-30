<?php
declare(strict_types=1);

/** Dashboard 2 only: narrows legacy summary fields to metrics with a verified contract. */
final class Dashboard2Payload
{
    /** @param array<string, mixed> $summary @return array<string, mixed> */
    public static function fromResumo(array $summary, int $periodDays = 30): array
    {
        if (!in_array($periodDays, [7, 30, 90], true)) {
            throw new InvalidArgumentException('Período inválido.');
        }
        if (isset($summary['agenda']) && is_array($summary['agenda'])) {
            $summary['agenda']['audiencias_7d'] = null;
        }
        if (isset($summary['usuario']['dashboard2']) && is_array($summary['usuario']['dashboard2'])) {
            $summary['usuario']['dashboard2']['comparativo_unidade'] = self::comparativoUnidade(
                $summary['usuario']['dashboard2']['comparativo_unidade'] ?? null
            );
        }
        $summary['pendencias_cartorio'] = self::pendenciasCartorio($summary);
        $summary['periodo_dias'] = $periodDays;
        return $summary;
    }

    /** Preserve only the strict service contract and never infer zero from legacy queues. */
    private static function pendenciasCartorio(array $summary): array
    {
        $names = ['cartas_prazos_vencidos','cartas_expedidas_envio','oficios_envio','oficios_juntada','guias_expedicao','guias_envio','editais_publicacao'];
        $values = array_fill_keys($names, null);
        $unavailable = ['disponivel'=>false, 'escopo'=>'cartorio', 'itens'=>$values];
        $sector = $summary['setor'] ?? null;
        $source = $summary['pendencias_cartorio'] ?? null;
        if (!is_array($sector) || ($sector['conectado'] ?? null) !== true
            || !is_array($sector['areas'] ?? null) || !in_array('CARTORIO', $sector['areas'], true)
            || (($sector['selecionado'] ?? null) !== null && ($sector['selecionado'] ?? null) !== 'CARTORIO')
            || !is_array($source) || ($source['escopo'] ?? null) !== 'cartorio'
            || ($source['escopo_prazos'] ?? null) !== 'cartas_expedidas_e_recebidas'
            || !is_array($source['itens'] ?? null)) return $unavailable;

        $declaredAvailable = $source['disponivel'] ?? null;
        if (!is_bool($declaredAvailable)) return $unavailable;
        $allValid = true;
        foreach ($names as $name) {
            $value = $source['itens'][$name] ?? null;
            if (is_int($value) && $value >= 0) $values[$name] = $value;
            else $allValid = false;
        }
        if ($declaredAvailable !== $allValid) return $unavailable;
        $radar = $summary['geral']['radar_prazos_cartas'] ?? null;
        if (is_array($radar) && ($radar['escopo'] ?? null) === 'cartas_expedidas_e_recebidas'
            && self::nonnegativeInt($radar['vencidos'] ?? null) && $values['cartas_prazos_vencidos'] !== null
            && $radar['vencidos'] !== $values['cartas_prazos_vencidos']) $values['cartas_prazos_vencidos'] = null;
        $output = ['disponivel'=>false, 'escopo'=>'cartorio', 'escopo_prazos'=>'cartas_expedidas_e_recebidas', 'itens'=>$values];
        $coverage = $source['cobertura_guias'] ?? null;
        if ($coverage === null) {
            $values['guias_expedicao'] = null; $values['guias_envio'] = null;
            $output['itens'] = $values;
        } else {
            $valid = is_array($coverage) && is_bool($coverage['completa'] ?? null)
                && self::nonnegativeInt($coverage['desconhecidas'] ?? null)
                && self::nonnegativeInt($coverage['expedicao_minimo'] ?? null)
                && self::nonnegativeInt($coverage['envio_minimo'] ?? null);
            if ($valid && $coverage['completa']) {
                $valid = $coverage['desconhecidas'] === 0
                    && $values['guias_expedicao'] === $coverage['expedicao_minimo']
                    && $values['guias_envio'] === $coverage['envio_minimo'];
            } elseif ($valid) {
                $valid = $coverage['desconhecidas'] > 0 && $values['guias_expedicao'] === null && $values['guias_envio'] === null;
            }
            if ($valid) {
                $output['cobertura_guias'] = [
                    'completa'=>$coverage['completa'], 'desconhecidas'=>$coverage['desconhecidas'],
                    'expedicao_minimo'=>$coverage['expedicao_minimo'], 'envio_minimo'=>$coverage['envio_minimo'],
                ];
            } else {
                $values['guias_expedicao'] = null; $values['guias_envio'] = null;
                $output['itens'] = $values;
            }
        }
        $details = $source['detalhes'] ?? null;
        if (is_array($details)) {
            $clean = [];
            foreach ([
                'cartas_prazos_vencidos'=>['regra_envio','alocacao_manual'],
                'cartas_expedidas_envio'=>['regra_envio','alocacao_manual'],
                'oficios_envio'=>['regra_alocacao'],
                'oficios_juntada'=>['regra_alocacao'],
                'guias_expedicao'=>['regra_alocacao'],
                'guias_envio'=>['regra_alocacao'],
                'editais_publicacao'=>['alocacao_edital'],
            ] as $key => $allowedLinks) {
                $people = $details[$key]['responsaveis'] ?? null;
                if (is_array($people) && array_is_list($people)) {
                    $responsible = [];
                    foreach ($people as $person) {
                        if (!is_array($person)) continue;
                        $link = $person['vinculo'] ?? null;
                        if (!is_string($person['nome'] ?? null) || trim($person['nome']) === ''
                            || !is_bool($person['proprio'] ?? null) || !in_array($link, $allowedLinks, true)) continue;
                        $responsible[] = ['nome'=>$person['nome'], 'proprio'=>$person['proprio'], 'vinculo'=>$link];
                    }
                    if ($responsible !== []) $clean[$key] = ['responsaveis'=>$responsible];
                }
            }
            foreach ($names as $key) {
                $age = $details[$key] ?? null;
                $ageCoverage = is_array($age) ? ($age['tempo_fila_cobertura'] ?? null) : null;
                if (!in_array($ageCoverage, ['completa','parcial','indisponivel'], true)) continue;
                $days = $age['tempo_fila_dias'] ?? null;
                if ($ageCoverage !== 'completa') $days = null;
                elseif ($values[$key] === 0) $days = null;
                elseif (!self::nonnegativeInt($days) || !self::nonnegativeInt($values[$key])) {
                    $days = null; $ageCoverage = 'indisponivel';
                }
                $clean[$key] = array_merge($clean[$key] ?? [], ['tempo_fila_dias'=>$days, 'tempo_fila_cobertura'=>$ageCoverage]);
                $maximumDelay = $age['atraso_maximo_dias'] ?? null;
                if ($key === 'cartas_prazos_vencidos' && $values[$key] > 0
                    && self::nonnegativeInt($maximumDelay) && $maximumDelay > 0) {
                    $clean[$key]['atraso_maximo_dias'] = $maximumDelay;
                }
            }
            $output['detalhes'] = $clean;
        }
        $output['disponivel'] = ($source['disponivel'] ?? null) === true && !in_array(null, $values, true);
        return $output;
    }

    private static function nonnegativeInt(mixed $value): bool
    {
        return is_int($value) && $value >= 0;
    }

    /** Only expose the activity key, availability and percentage; never cohort identities or totals. */
    private static function comparativoUnidade(mixed $source): array
    {
        $keys = [
            'cartas_expedidas', 'oficios_expedidos', 'editais_cadastrados',
            'medidas_cejusc_cadastradas', 'guias_expedidas', 'pessoas_cadastradas',
            'audiencias_cadastradas', 'consultas_realizadas',
        ];
        $result = array_fill_keys($keys, ['disponivel' => false]);
        if (!is_array($source)) return $result;
        foreach ($keys as $key) {
            $entry = $source[$key] ?? null;
            if (!is_array($entry) || ($entry['disponivel'] ?? null) !== true
                || !is_int($entry['percentual'] ?? null)) continue;
            $result[$key] = ['disponivel' => true, 'percentual' => $entry['percentual']];
        }
        return $result;
    }
}
