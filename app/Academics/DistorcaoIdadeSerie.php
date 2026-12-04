<?php

namespace App\Academics;

use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\StudentEnrollment;
use Carbon\CarbonInterface;

final class DistorcaoIdadeSerie
{
    // Educacenso 2026: apenas séries do EF de nove anos e EM regular seriado.
    private const IDADES = [14 => 6, 15 => 7, 16 => 8, 17 => 9, 18 => 10, 19 => 11, 20 => 12, 21 => 13, 41 => 14,
        25 => 15, 26 => 16, 27 => 17, 28 => 18];

    public const MOTIVOS = [
        'etapa_ausente' => 'Etapa sem código válido',
        'etapa_individual_ausente' => 'Série individual a confirmar',
        'infantil' => 'Educação Infantil',
        'eja' => 'EJA',
        'etapa_nao_elegivel' => 'Outra etapa não elegível',
        'tipo_nao_elegivel' => 'Atividade complementar ou AEE',
        'nascimento_ausente' => 'Nascimento ausente',
        'nascimento_posterior' => 'Nascimento posterior à referência',
        'referencia_ausente' => 'Referência etária ausente',
    ];

    public function etapa(SchoolClass $class, ?SchoolClassCensus $census, ?int $individual = null): array
    {
        // Mesmo contrato estruturado de AssessmentStage: série da turma regular,
        // individual em multi/correção de fluxo/multietapa ou quando não há código da turma.
        // O objeto da turma é mantido na assinatura existente; seus textos não são consultados.
        $classCode = $census?->inep_stage_code;
        $multi = in_array($classCode, [22, 23, 56], true);
        $code = $multi || $classCode === null ? $individual : $classCode;
        $reason = match (true) {
            in_array($census?->class_type, [4, 5], true) => 'tipo_nao_elegivel',
            $multi && ($code === null || in_array($code, [22, 23, 56], true)) => 'etapa_individual_ausente',
            $code === null => 'etapa_ausente',
            in_array($code, [1, 2, 3], true) => 'infantil',
            in_array($code, [67, 69, 70, 71, 72, 73, 74], true) => 'eja',
            isset(self::IDADES[$code]) => null,
            in_array($code, [22, 23, 56, 29, 35, 36, 37, 38, 39, 40, 64, 68, 75], true) => 'etapa_nao_elegivel',
            default => 'etapa_ausente',
        };

        return ['idade' => $reason === null ? self::IDADES[$code] : null, 'etapa' => $code, 'motivo' => $reason,
            'sugerida' => in_array($reason, ['etapa_ausente', 'etapa_individual_ausente'], true)];
    }

    public function calcular(?CarbonInterface $nascimento, ?CarbonInterface $dataReferencia, ?int $esperada): ?array
    {
        if ($nascimento === null || $dataReferencia === null || $esperada === null || $nascimento->gt($dataReferencia)) {
            return null;
        }
        $idade = (int) $nascimento->diffInYears($dataReferencia);

        return ['idade' => $idade, 'esperada' => $esperada, 'distorcao' => $idade > $esperada];
    }

    public function classificar(?CarbonInterface $nascimento, ?CarbonInterface $dataReferencia, array $etapa): array
    {
        $reason = $etapa['motivo'] ?? match (true) {
            $nascimento === null => 'nascimento_ausente',
            $dataReferencia === null => 'referencia_ausente',
            $nascimento->gt($dataReferencia) => 'nascimento_posterior',
            default => null,
        };
        $age = $reason === null ? $this->calcular($nascimento, $dataReferencia, $etapa['idade']) : null;

        return ['eligible' => (int) ($age !== null), 'distorted' => (int) ($age['distorcao'] ?? false),
            'unclassified' => (int) ($age === null), 'motivo' => $reason, 'age' => $age];
    }

    public function avaliar(StudentEnrollment $e, ?CarbonInterface $dataReferencia, array $etapa): array
    {
        return $this->classificar($e->student?->birth_date, $dataReferencia, $etapa);
    }
}
