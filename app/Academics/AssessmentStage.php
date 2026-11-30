<?php

namespace App\Academics;

use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\StudentEnrollment;

final class AssessmentStage
{
    public const GROUPS = [
        'infant' => 'Educação infantil',
        'early' => 'Anos iniciais',
        'late' => 'Anos finais',
        'eja' => 'EJA',
    ];

    public static function group(?int $code): ?string
    {
        // Códigos da tabela oficial versionada resources/educacenso/2026/tabelas.json.
        return match ($code) {
            1, 2, 3 => 'infant',
            14, 15, 16, 17, 18 => 'early',
            19, 20, 21, 41 => 'late',
            67, 69, 70, 71, 72, 73, 74 => 'eja',
            default => null,
        };
    }

    public static function classCode(SchoolClass $class): ?int
    {
        return SchoolClassCensus::query()->find($class->id)?->inep_stage_code;
    }

    public static function enrollmentCode(?int $classCode, StudentEnrollment $enrollment): ?int
    {
        // Multi e correção de fluxo exigem a etapa individual. Turmas
        // regulares usam o código da turma; quando ausente, o da matrícula.
        return in_array($classCode, [22, 23, 56], true) || $classCode === null
            ? $enrollment->inep_stage_code : $classCode;
    }

    public static function forEnrollment(?int $classCode, StudentEnrollment $enrollment): ?string
    {
        return self::group(self::enrollmentCode($classCode, $enrollment));
    }
}
