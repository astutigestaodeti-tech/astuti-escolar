<?php

namespace App\Alfabetizacao;

use Illuminate\Database\Query\Builder;

/** Seleção em PostgreSQL; os identificadores das cadeias não saem do produtor interno. */
final class SelecaoObservacoesAlfabetizacao
{
    /** A origem deve estar restrita ao escopo antes de selecionar a cabeça. */
    public static function ultimasRevisoes(Builder $origem, string $limiteExclusivo): Builder
    {
        $db = $origem->getConnection();
        $ordenadas = $db->query()->fromSub($origem, 'v')->select('v.*')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY v.observation_id ORDER BY v.revision DESC) AS ordem_revisao')
            ->where('v.recorded_at', '<', $limiteExclusivo);

        return $db->query()->fromSub($ordenadas, 'revisoes')->where('ordem_revisao', 1);
    }

    /** Candidatas já classificadas: motivo nulo significa admissível. Empates não são resolvidos pelo código. */
    public static function maisRecentes(Builder $candidatas): Builder
    {
        $db = $candidatas->getConnection();
        $ordenadas = $db->query()->fromSub($candidatas, 'c')->select('c.*')
            ->selectRaw('DENSE_RANK() OVER (PARTITION BY c.enrollment_id, c.term ORDER BY CASE WHEN c.motivo IS NULL THEN 0 ELSE 1 END, c.observed_on DESC) AS ordem_observacao');

        return $db->query()->fromSub($ordenadas, 'observacoes')->where('ordem_observacao', 1);
    }
}
