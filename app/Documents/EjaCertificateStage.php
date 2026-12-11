<?php

namespace App\Documents;

use App\Academics\AssessmentStage;
use App\Models\Tenant\StudentEnrollment;

/** Classificação censitária para o diagnóstico de certificação, não uma autorização de emissão. */
final class EjaCertificateStage
{
    /** @return array{modality: ?string, segment: ?string, impediment: string} */
    public static function forEnrollment(StudentEnrollment $enrollment): array
    {
        $class = $enrollment->schoolClass;

        return self::classify($class === null ? null : AssessmentStage::classCode($class), $enrollment->inep_stage_code);
    }

    /** @return array{modality: ?string, segment: ?string, impediment: string} */
    public static function classify(?int $classCode, ?int $enrollmentCode): array
    {
        // Fonte: resources/educacenso/2026/tabelas.json. Não interpretar nome, etapa textual ou idade.
        [$modality, $segment, $impediment] = match ($classCode) {
            67, 74 => ['eja_integrada', 'terceiro', 'ensino_medio'],
            69 => ['eja', 'primeiro', 'anos_iniciais'],
            70 => ['eja', 'segundo', 'conclusao_integral_nao_comprovada'],
            71 => ['eja', 'terceiro', 'ensino_medio'],
            72 => ['eja', 'multietapas', 'etapa_individual_incompativel'],
            73 => ['eja_integrada', 'fundamental_indeterminado', 'eja_integrada_fora_do_escopo'],
            null => [null, null, 'codigo_turma_ausente'],
            default => [null, null, 'codigo_turma_fora_da_eja'],
        };

        if ($classCode === 72) {
            [$segment, $impediment] = match ($enrollmentCode) {
                69 => ['primeiro', 'anos_iniciais'],
                70 => ['segundo', 'multietapas_fora_do_escopo_atual'],
                72 => ['multietapas', 'etapa_individual_ambigua'],
                null => ['multietapas', 'etapa_individual_ausente'],
                default => ['multietapas', 'etapa_individual_incompativel'],
            };
        } elseif ($modality !== null && $enrollmentCode !== null && $enrollmentCode !== $classCode) {
            $impediment = 'etapa_individual_incompativel';
        }

        return ['modality' => $modality, 'segment' => $segment, 'impediment' => $impediment];
    }
}
