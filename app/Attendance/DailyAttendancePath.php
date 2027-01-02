<?php

namespace App\Attendance;

use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Evidência diária numérica, sem nomes, observações ou documentos de origem. */
final class DailyAttendancePath
{
    public const STATUSES = ['active', 'transferred', 'left_network', 'abandoned', 'completed', 'deceased', 'corrected_death'];

    /** Projeção nominal somente no destino autorizado; origem não sai desta classe. */
    public function forConference(User $actor, Municipality $municipality, School $school, SchoolClass $class, SchoolYear $year, Collection $ids): array
    {
        abort_unless(app(TenantContext::class)->current()?->id === $municipality->id
            && $class->school_id === $school->id && $class->school_year_id === $year->id
            && app(AttendanceConferenceAccess::class)->nominal($actor, $municipality, $school, $class), 403);
        $targets = StudentEnrollment::query()->whereIn('id', $ids)->where('school_id', $school->id)
            ->where('school_class_id', $class->id)->where('school_year_id', $year->id)
            ->whereIn('status', self::STATUSES)->whereHas('student', fn ($query) => $query->whereNull('students.deleted_at'))->get(['id', 'student_id']);
        $source = $this->evidence($year, $targets->pluck('student_id'), $year->start_date, $year->end_date);
        $results = [];
        foreach ($targets as $target) {
            $entries = $source['entries']->get($target->student_id, collect());
            $chain = $this->ordered($entries, $source['links']);
            $pending = $chain === null || $chain->last()?->id !== $target->id;
            $present = $marks = $originPresent = $originMarks = 0;
            $dates = [];
            if (! $pending) {
                $root = $chain->first();
                // Uma entrada posterior ao início do ano sem origem comprovada
                // não autoriza presumir frequência anterior (inclusive origem externa).
                $pending = $root->started_at === null || $root->started_at->gt($year->start_date)
                    || $source['external']->contains($target->student_id);
                foreach ($chain as $entry) {
                    if (! $this->validWindow($entry) || $source['changed']->contains($entry->id)) {
                        $pending = true;

                        break;
                    }
                    foreach ($source['marks']->get($target->student_id, collect()) as $mark) {
                        if (! $this->belongs($entry, $mark)) {
                            continue;
                        }
                        if (isset($dates[$mark->day])) {
                            $pending = true;
                        }
                        $dates[$mark->day] = true;
                        $marks++;
                        $present += (int) ($mark->status === 'present');
                        if ($entry->id !== $target->id) {
                            $originMarks++;
                            $originPresent += (int) ($mark->status === 'present');
                        }
                    }
                }
                // Marca em outra turma sem vínculo comprovado não pode ser redistribuída por aproximação.
                foreach ($source['marks']->get($target->student_id, collect()) as $mark) {
                    if (! $chain->contains('school_class_id', $mark->school_class_id)) {
                        $pending = true;
                    }
                }
            }
            $complete = ! $pending && $marks > 0;
            $results[$target->id] = [
                'state' => $complete ? 'complete' : 'pending',
                'present' => $complete ? $present : null, 'marks' => $complete ? $marks : null,
                'origin_present' => $complete ? $originPresent : null, 'origin_marks' => $complete ? $originMarks : null,
                'percentage' => $complete ? 100 * $present / $marks : null,
            ];
        }

        return $results;
    }

    /**
     * Trajetória provada para a apuração dos alertas. Os vínculos de origem
     * são internos ao serviço; apenas os totais numéricos podem sair dele.
     */
    public function alertChains(Collection $targets, array $source, SchoolYear $year): array
    {
        $chains = [];
        foreach ($targets as $target) {
            $chain = $this->ordered($source['entries']->get($target->student_id, collect()), $source['links']);
            if ($chain === null || $chain->last()?->id !== $target->id
                || $chain->first()->started_at === null || $chain->first()->started_at->gt($year->start_date)
                || $source['external']->contains($target->student_id)
                || $chain->contains(fn (StudentEnrollment $entry): bool => ! $this->validWindow($entry) || $source['changed']->contains($entry->id))) {
                continue;
            }
            $chains[$target->id] = $chain;
        }

        return $chains;
    }

    /** Fontes internas em lote. Não usar como DTO de resposta ou serializar em views. */
    public function evidence(SchoolYear $year, Collection $students, Carbon $from, Carbon $until): array
    {
        $entries = StudentEnrollment::query()->where('school_year_id', $year->id)->whereIn('student_id', $students)
            ->whereIn('status', self::STATUSES)->with(['schoolClass:id,school_id,school_year_id,deleted_at', 'school:id,deleted_at'])
            ->get(['id', 'student_id', 'school_id', 'school_class_id', 'school_year_id', 'inep_stage_code', 'status', 'started_at', 'ended_at']);
        $ids = $entries->pluck('id');
        $db = DB::connection('tenant');
        $links = $db->table('enrollment_transfer_links')->where(fn ($q) => $q->whereIn('source_enrollment_id', $ids)
            ->orWhereIn('destination_enrollment_id', $ids))->get();
        $changed = $db->table('audit_logs')->where('auditable_type', StudentEnrollment::class)->whereIn('auditable_id', $ids)
            ->whereRaw("before->>'school_class_id' IS NOT NULL")
            ->whereRaw("jsonb_exists(CAST(after AS jsonb), 'school_class_id')")
            ->whereRaw("before->>'school_class_id' IS DISTINCT FROM after->>'school_class_id'")->distinct()->pluck('auditable_id');
        $external = $db->table('external_assessments as ext')->join('student_enrollments as e', 'e.id', '=', 'ext.student_enrollment_id')
            ->whereIn('e.id', $ids)->distinct()->pluck('e.student_id');
        $external = $external->merge($db->table('student_prior_school_years')->whereIn('student_id', $students)
            ->where('school_year', $year->year)->whereNull('deleted_at')->distinct()->pluck('student_id'))->unique();
        $marks = $db->table('attendance_marks as m')->join('attendance_sessions as s', 's.id', '=', 'm.attendance_session_id')
            ->join('school_classes as c', 'c.id', '=', 's.school_class_id')
            ->where('c.school_year_id', $year->id)->whereNull('c.deleted_at')->whereIn('m.student_id', $students)
            ->whereBetween('s.attendance_date', [max($from->toDateString(), $year->start_date->toDateString()), min($until->toDateString(), $year->end_date->toDateString(), today()->toDateString())])
            ->orderBy('s.attendance_date')->orderBy('m.id')
            ->get(['m.id', 'm.student_id', 'm.status', 'm.updated_at', 's.school_class_id', 'c.school_id',
                's.attendance_date as day', 's.version', 's.last_corrected_at'])->groupBy('student_id');

        return ['entries' => $entries->groupBy('student_id'), 'links' => $links, 'changed' => $changed,
            'external' => $external, 'marks' => $marks];
    }

    /**
     * A turma atual ou uma turma anterior comprovada pela auditoria do
     * MESMO vínculo. Aliases internos fixos, nunca parâmetros do navegador.
     */
    private function academicClass(Builder $query, string $entry, string $class): void
    {
        $query->where(function (Builder $scope) use ($entry, $class): void {
            $scope->whereColumn($entry.'.school_class_id', $class)
                ->orWhereExists(function (Builder $audit) use ($entry, $class): void {
                    $audit->selectRaw('1')->from('audit_logs as movement')
                        ->where('movement.auditable_type', StudentEnrollment::class)
                        ->where('movement.action', 'updated')
                        ->whereRaw('movement.auditable_id = CAST('.$entry.'.id AS text)')
                        ->whereRaw("movement.before->>'school_class_id' = CAST(".$class.' AS text)')
                        ->whereRaw("jsonb_exists(CAST(movement.after AS jsonb), 'school_class_id')")
                        ->whereRaw("movement.before->>'school_class_id' IS DISTINCT FROM movement.after->>'school_class_id'");
                });
        });
    }

    /**
     * Titularidade de uma marca para boletim e resultado anual, sem
     * redistribuir dados de outro vínculo nem de outra escola/ano.
     * A mesma regra é usada para sinalizar revisão de correção.
     */
    private function academicOwnership(Builder $query): void
    {
        $this->academicClass($query, 'e', 's.school_class_id');
        $query->whereNull('e.deleted_at')->whereIn('e.status', self::STATUSES)
            ->where(fn ($window) => $window->whereNull('e.started_at')->orWhereColumn('e.started_at', '<=', 's.attendance_date'))
            ->where(fn ($window) => $window->whereNull('e.ended_at')->orWhereColumn('e.ended_at', '>=', 's.attendance_date'))
            ->whereNotExists(function (Builder $other): void {
                $other->selectRaw('1')->from('student_enrollments as other')
                    ->whereColumn('other.student_id', 'e.student_id')
                    ->whereColumn('other.school_year_id', 'e.school_year_id')->whereColumn('other.school_id', 'e.school_id')
                    ->whereColumn('other.id', '<>', 'e.id')->whereNull('other.deleted_at')->whereIn('other.status', self::STATUSES)
                    ->where(fn ($window) => $window->whereNull('other.started_at')->orWhereColumn('other.started_at', '<=', 's.attendance_date'))
                    ->where(fn ($window) => $window->whereNull('other.ended_at')->orWhereColumn('other.ended_at', '>=', 's.attendance_date'));
                $this->academicClass($other, 'other', 's.school_class_id');
            });
    }

    private function academicMarksQuery(): Builder
    {
        $query = DB::connection('tenant')->table('student_enrollments as e')
            ->join('school_classes as c', function ($join): void {
                $join->on('c.school_year_id', '=', 'e.school_year_id')->on('c.school_id', '=', 'e.school_id');
            })
            ->join('attendance_sessions as s', 's.school_class_id', '=', 'c.id')
            ->join('attendance_marks as m', fn ($join) => $join->on('m.attendance_session_id', '=', 's.id')->on('m.student_id', '=', 'e.student_id'))
            ->whereNull('c.deleted_at');
        $this->academicOwnership($query);

        return $query;
    }

    /**
     * A fronteira só é ambígua quando há duas marcas em lados de um elo
     * comprovado, no mesmo dia. Não escolher uma das escolas nem excluir
     * uma marca única. Preservar a evidência bruta para auditoria e correção.
     * A consulta externa usa os aliases e/s/m da projeção acadêmica.
     */
    private function ambiguousBoundary(Builder $query): void
    {
        $query->selectRaw('1')->from('enrollment_transfer_links as edge')
            ->join('student_enrollments as origin', 'origin.id', '=', 'edge.source_enrollment_id')
            ->join('student_enrollments as destination', 'destination.id', '=', 'edge.destination_enrollment_id')
            ->join('student_enrollments as counterpart', function ($join): void {
                $join->on('counterpart.id', '=', DB::raw('CASE WHEN edge.source_enrollment_id = e.id THEN edge.destination_enrollment_id ELSE edge.source_enrollment_id END'));
            })
            ->join('school_classes as other_class', function ($join): void {
                $join->on('other_class.school_id', '=', 'counterpart.school_id')
                    ->on('other_class.school_year_id', '=', 'counterpart.school_year_id');
            })
            ->join('attendance_sessions as other_session', 'other_session.school_class_id', '=', 'other_class.id')
            ->join('attendance_marks as other_mark', fn ($join) => $join->on('other_mark.attendance_session_id', '=', 'other_session.id')
                ->on('other_mark.student_id', '=', 'counterpart.student_id'))
            ->where(fn ($edge) => $edge->whereColumn('edge.source_enrollment_id', 'e.id')->orWhereColumn('edge.destination_enrollment_id', 'e.id'))
            ->whereColumn('edge.transfer_date', 's.attendance_date')->whereColumn('other_session.attendance_date', 's.attendance_date')
            ->whereColumn('origin.student_id', 'destination.student_id')->whereColumn('origin.school_year_id', 'destination.school_year_id')
            ->whereColumn('origin.school_id', '<>', 'destination.school_id')->where('origin.status', 'transferred')
            ->whereColumn('origin.ended_at', 'edge.transfer_date')->whereColumn('destination.started_at', 'edge.transfer_date')
            ->whereNull('origin.deleted_at')->whereNull('destination.deleted_at')->whereNull('other_class.deleted_at')
            ->whereIn('counterpart.status', self::STATUSES)
            ->where(fn ($window) => $window->whereNull('counterpart.started_at')->orWhereColumn('counterpart.started_at', '<=', 's.attendance_date'))
            ->where(fn ($window) => $window->whereNull('counterpart.ended_at')->orWhereColumn('counterpart.ended_at', '>=', 's.attendance_date'));
        $this->academicClass($query, 'counterpart', 'other_class.id');
    }

    /** Apenas chaves internas da pendência, em lote, também para a escola isolada. */
    public function conflictedTransferMarks(SchoolYear $year, Collection $enrollmentIds, Carbon $from, Carbon $until): array
    {
        return $this->academicMarksQuery()->where('e.school_year_id', $year->id)->whereIn('e.id', $enrollmentIds)
            ->whereBetween('s.attendance_date', [$from->toDateString(), $until->toDateString()])
            ->whereExists(fn (Builder $query) => $this->ambiguousBoundary($query))
            ->distinct()->get(['e.id as enrollment_id', 's.attendance_date as day'])
            ->mapWithKeys(fn ($row): array => [$row->enrollment_id.'|'.$row->day => true])->all();
    }

    /**
     * Projeção do boletim e resultado, inclusive troca de turma no mesmo
     * vínculo. Histórico escolar conserva sua consulta própria por turma.
     * Em duas chamadas no mesmo dia, a turma atual prevalece; nas demais,
     * a ordem estável por UUID evita duplicação sem presumir presença.
     */
    public function localMarks(SchoolYear $year, Collection $entries, Carbon $until): Collection
    {
        $entries = $entries->where('school_year_id', $year->id)->keyBy('id');
        if ($entries->isEmpty()) {
            return collect();
        }
        $marks = $this->academicMarksQuery()
            ->whereIn('e.id', $entries->keys())->where('e.school_year_id', $year->id)
            ->whereBetween('s.attendance_date', [$year->start_date->toDateString(), min($until->toDateString(), $year->end_date->toDateString(), today()->toDateString())])
            ->whereNotExists(fn (Builder $query) => $this->ambiguousBoundary($query))
            ->orderBy('s.attendance_date')->orderByRaw('CASE WHEN s.school_class_id = e.school_class_id THEN 0 ELSE 1 END')->orderBy('m.id')
            ->get(['e.id as enrollment_id', 'e.student_id', 'c.school_id', 's.school_class_id', 's.attendance_date as day', 'm.status']);

        return $marks->groupBy('enrollment_id')->map(fn (Collection $rows): Collection => $rows->unique('day')->values());
    }

    /** Última chamada do próprio vínculo, inclusive turma anterior comprovada. */
    public function lastAcademicMarkDate(StudentEnrollment $entry): ?string
    {
        return $this->academicMarksQuery()->where('e.id', $entry->id)
            ->where('e.school_year_id', $entry->school_year_id)
            ->whereBetween('s.attendance_date', [$entry->schoolYear->start_date->toDateString(), $entry->schoolYear->end_date->toDateString()])
            ->max('s.attendance_date');
    }

    public function localTotals(SchoolYear $year, Collection $entries, Carbon $until): Collection
    {
        return $this->localMarks($year, $entries, $until)->map(fn (Collection $marks): object => (object) [
            'total' => $marks->count(), 'present' => $marks->where('status', 'present')->count(),
            'justified' => $marks->where('status', 'justified')->count(),
        ]);
    }

    /** IDs internos afetados por uma marca realmente gravada, nunca nomes. */
    public function academicOwners(SchoolClass $class, Carbon $date, array $students): Collection
    {
        return $this->academicMarksQuery()->where('c.id', $class->id)
            ->where('e.school_id', $class->school_id)->where('e.school_year_id', $class->school_year_id)
            ->where('s.attendance_date', $date->toDateString())->whereIn('m.student_id', $students)
            ->distinct()->pluck('e.id');
    }

    public function validWindow(StudentEnrollment $entry): bool
    {
        return $entry->schoolClass !== null && ! $entry->schoolClass->trashed() && $entry->school !== null && ! $entry->school->trashed()
            && $entry->schoolClass->school_id === $entry->school_id && $entry->schoolClass->school_year_id === $entry->school_year_id
            && $entry->started_at !== null && ($entry->status === 'active' ? $entry->ended_at === null : $entry->ended_at !== null)
            && ($entry->ended_at === null || $entry->ended_at->gte($entry->started_at));
    }

    public function belongs(StudentEnrollment $entry, object $mark): bool
    {
        return $entry->school_class_id === $mark->school_class_id && $entry->school_id === $mark->school_id
            && ($entry->started_at === null || $entry->started_at->toDateString() <= $mark->day)
            && ($entry->ended_at === null || $entry->ended_at->toDateString() >= $mark->day);
    }

    private function ordered(Collection $entries, Collection $links): ?Collection
    {
        if ($entries->isEmpty()) {
            return null;
        }
        $byId = $entries->keyBy('id');
        $links = $links->filter(fn ($link): bool => $byId->has($link->source_enrollment_id) || $byId->has($link->destination_enrollment_id));
        $roots = $entries->whereNotIn('id', $links->pluck('destination_enrollment_id'));
        if ($links->count() !== $entries->count() - 1 || $roots->count() !== 1) {
            return null;
        }
        $out = $links->keyBy('source_enrollment_id');
        $chain = collect();
        $current = $roots->first();
        while ($current !== null) {
            if ($chain->contains('id', $current->id)) {
                return null;
            }
            $chain->push($current);
            $link = $out->get($current->id);
            if ($link === null) {
                break;
            }
            $next = $byId->get($link->destination_enrollment_id);
            if ($next === null || $current->status !== 'transferred' || $current->school_id === $next->school_id
                || $current->ended_at?->toDateString() !== $link->transfer_date || $next->started_at?->toDateString() !== $link->transfer_date) {
                return null;
            }
            $current = $next;
        }

        return $chain->count() === $entries->count() && $chain->last()->status !== 'transferred' ? $chain : null;
    }
}
