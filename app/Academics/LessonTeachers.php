<?php

namespace App\Academics;

use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\SchoolClass;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Professores que atuaram na turma num intervalo, numa única consulta.
 * Serve ao diário de classe e ao relatório de conteúdos por professor.
 */
final class LessonTeachers
{
    /** @return Collection<int, ClassTeacherAssignment> */
    public function forClass(SchoolClass $class, string $from, string $until): Collection
    {
        return ClassTeacherAssignment::query()
            ->where('school_class_id', $class->id)
            ->whereDate('starts_on', '<=', $until)
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $from))
            ->with(['staffMember:id,full_name', 'component:id,name'])
            ->orderByDesc('is_main')->orderBy('starts_on')->get();
    }

    /** Quem deu a aula: o professor do componente na data ou, sem componente, o titular. */
    public function assignmentFor(Collection $assignments, ?string $componentId, Carbon $date): ?ClassTeacherAssignment
    {
        $active = $assignments->filter(fn (ClassTeacherAssignment $item): bool => $item->starts_on->lte($date)
            && ($item->ends_on === null || $item->ends_on->gte($date)));

        if ($componentId !== null) {
            $match = $active->firstWhere('curricular_component_id', $componentId);
            if ($match !== null) {
                return $match;
            }
        }

        return $active->first(fn (ClassTeacherAssignment $item): bool => $item->is_main) ?? ($componentId === null ? $active->first() : null);
    }

    /** Lista para o cabeçalho do diário: nome, função e período de atuação. */
    public function summary(Collection $assignments): Collection
    {
        return $assignments->map(fn (ClassTeacherAssignment $item): array => [
            'name' => $item->staffMember?->full_name ?? 'Servidor removido',
            'role' => $item->component?->name ?? ($item->subject ?: ($item->is_main ? 'Professor(a) titular' : 'Professor(a)')),
            'main' => $item->is_main,
            'from' => $item->starts_on,
            'until' => $item->ends_on,
        ])->values();
    }
}
