<?php

namespace Tests\Support;

use App\Academics\EnrollmentAllocationHistory;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Fatos sintéticos de alocação para cenários de referência do Censo. */
final class CensusAllocationFixture
{
    public static function add(StudentEnrollment $matricula, ?SchoolClass $turma, ?int $etapa, ?int $tipo = 6,
        string $inicio = '2026-05-20', ?string $fim = null, ?int $individual = null): void
    {
        DB::connection('tenant')->table(EnrollmentAllocationHistory::TABLE)->insert([
            'id' => (string) Str::uuid(),
            'enrollment_id' => $matricula->id,
            'school_id' => $matricula->school_id,
            'school_year_id' => $matricula->school_year_id,
            'school_class_id' => $turma?->id,
            'inep_stage_code' => $individual,
            'class_inep_stage_code' => $etapa,
            'class_type' => $tipo,
            'valid_from' => $inicio,
            'valid_until' => $fim,
            'recorded_at' => $inicio.' 10:00:00',
            'recorded_by' => (string) Str::uuid(),
            'source' => 'ingresso',
            'reason' => 'Alocação fictícia para teste do Censo',
        ]);
    }
}
