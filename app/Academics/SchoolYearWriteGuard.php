<?php

namespace App\Academics;

use App\Models\Tenant\SchoolYear;
use Illuminate\Validation\ValidationException;

/**
 * Revalida o ciclo da rede sob lock compartilhado, sempre depois do lock da
 * turma quando a operação também serializa uma turma.
 */
final class SchoolYearWriteGuard
{
    public function lock(string $yearId, bool $allowPlanned = false, string $field = 'school_year_id'): SchoolYear
    {
        $year = SchoolYear::query()->sharedLock()->findOrFail($yearId);
        $this->assertStatus($year, $allowPlanned, $field);

        return $year;
    }

    public function assertStatus(SchoolYear $year, bool $allowPlanned = false, string $field = 'school_year_id'): void
    {
        if ($year->status === 'completed') {
            throw ValidationException::withMessages([
                $field => 'Ano letivo concluído. Solicite a reabertura à gestão municipal antes de alterar registros acadêmicos.',
            ]);
        }

        if (! $allowPlanned && $year->status === 'planned') {
            throw ValidationException::withMessages([
                $field => 'Ano letivo planejado. Chamada, notas, conteúdo de aula e resultados só podem ser registrados quando o ano estiver em andamento.',
            ]);
        }
    }

    public function assertSubmittedYear(?string $submittedYearId, string $expectedYearId, string $field = 'school_year_id'): void
    {
        if ($submittedYearId !== null && ! hash_equals($expectedYearId, $submittedYearId)) {
            throw ValidationException::withMessages([
                $field => 'A página está desatualizada. Confira o ano letivo da turma e tente novamente.',
            ]);
        }
    }
}
