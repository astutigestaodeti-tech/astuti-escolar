<?php

namespace App\Academics;

use App\Models\Tenant\CurriculumMatrix;

final class CurriculumMatrices
{
    public const STAGES = [
        14 => '1º ano', 15 => '2º ano', 16 => '3º ano', 17 => '4º ano', 18 => '5º ano',
        19 => '6º ano', 20 => '7º ano', 21 => '8º ano', 41 => '9º ano',
        69 => 'EJA anos iniciais', 70 => 'EJA anos finais', 72 => 'EJA multietapas', 73 => 'EJA FIC integrado',
    ];

    public function current(string $yearId, int $code): ?CurriculumMatrix
    {
        return CurriculumMatrix::query()->where('school_year_id', $yearId)
            ->where('inep_stage_code', $code)->orderByDesc('version')->first();
    }

    public function capture(CurriculumMatrix $matrix): array
    {
        return [
            'id' => $matrix->id,
            'version' => $matrix->version,
            'inep_stage_code' => $matrix->inep_stage_code,
            'components' => $matrix->components,
            'total_hours' => round(array_sum(array_column($matrix->components, 'hours')), 2),
        ];
    }
}
