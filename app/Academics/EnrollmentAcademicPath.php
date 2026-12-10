<?php

namespace App\Academics;

use App\Models\Tenant\StudentEnrollment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Consulta acadêmica, não é uma autorização de escrita nem uma lista histórica de chamada. */
final class EnrollmentAcademicPath
{
    /**
     * Restringe registros já ligados ao UUID às turmas comprovadas pela
     * auditoria desse vínculo, na mesma escola e ano. Sem acesso por homônimo.
     */
    public function scope(Builder $query, Collection $enrollmentIds): Builder
    {
        $table = $query->getModel()->getTable();

        return $this->provenance($query->whereIn($table.'.student_enrollment_id', $enrollmentIds));
    }

    /** Mesma prova de origem, reutilizável numa subconsulta correlacionada de agregação. */
    public function provenance(Builder $query): Builder
    {
        $table = $query->getModel()->getTable();

        return $query->whereExists(function ($entry) use ($table): void {
                $entry->selectRaw('1')->from('student_enrollments as academic_entry')
                    ->join('school_classes as academic_class', function ($join) use ($table): void {
                        $join->on('academic_class.id', '=', $table.'.school_class_id')
                            ->on('academic_class.school_id', '=', 'academic_entry.school_id')
                            ->on('academic_class.school_year_id', '=', 'academic_entry.school_year_id');
                    })
                    ->whereColumn('academic_entry.id', $table.'.student_enrollment_id')
                    ->whereNull('academic_entry.deleted_at')
                    ->where(function ($classes): void {
                        $classes->whereColumn('academic_entry.school_class_id', 'academic_class.id')
                            ->orWhereExists(function ($movement): void {
                                $movement->selectRaw('1')->from('audit_logs as movement')
                                    ->where('movement.auditable_type', StudentEnrollment::class)->where('movement.action', 'updated')
                                    ->whereRaw('movement.auditable_id = CAST(academic_entry.id AS text)')
                                    ->whereRaw("movement.before->>'school_class_id' = CAST(academic_class.id AS text)")
                                    ->whereRaw("jsonb_exists(CAST(movement.after AS jsonb), 'school_class_id')")
                                    ->whereRaw("movement.before->>'school_class_id' IS DISTINCT FROM movement.after->>'school_class_id'");
                            });
                    });
            });
    }
}
