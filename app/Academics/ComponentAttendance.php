<?php

namespace App\Academics;

use App\Models\Platform\Municipality;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\School;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class ComponentAttendance
{
    public const SOURCE = 'lesson_confirmations+grade_entries.absences';

    public const VERSION = 1;

    public function __construct(private readonly LessonReconciliation $lessons, private readonly LessonAccess $access) {}

    /** Consulta nominal de um vínculo, nunca uma matrícula escolhida por aproximação. */
    public function forEnrollment(User $actor, Municipality $municipality, string $enrollmentId, string $componentId, string $periodId): array
    {
        [$entry, $period] = $this->context($actor, $municipality, $enrollmentId, $componentId, $periodId);

        return $this->segment($entry, $componentId, $period);
    }

    /** Percurso no ano e período indicados. Nenhuma leitura nominal de outra escola é implicitamente autorizada. */
    public function forPath(User $actor, Municipality $municipality, string $enrollmentId, string $componentId, string $periodId): array
    {
        [$entry, $period] = $this->context($actor, $municipality, $enrollmentId, $componentId, $periodId);
        $entries = StudentEnrollment::query()->where('student_id', $entry->student_id)
            ->where('school_year_id', $entry->school_year_id)
            ->with(['school', 'schoolClass', 'schoolYear'])->get();
        foreach ($entries as $item) {
            $this->authorize($actor, $municipality, $item);
        }
        $result = $this->result($entry, $componentId, $period);
        $result['segments'] = [];
        $chain = $this->ordered($entries);
        if ($chain === null) {
            return $this->pending($result, ['unproven_transfer_path']);
        }

        $segments = [];
        $reasons = [];
        $dates = [];
        $stages = [];
        foreach ($chain as $item) {
            $segment = $this->segment($item, $componentId, $period);
            if ($segment['state'] === 'outside_window') {
                continue;
            }
            $segments[] = $segment;
            $reasons = [...$reasons, ...$segment['pending_reasons']];
            $stages[] = $segment['stage_code'];
            foreach ($segment['given_by_date'] as $date => $given) {
                if ($given > 0 && isset($dates[$date])) {
                    $reasons[] = 'ambiguous_transfer_boundary';
                }
                if ($given > 0) {
                    $dates[$date] = $given;
                }
            }
        }
        $result['segments'] = $segments;
        if (count(array_unique($stages)) > 1) {
            $reasons[] = 'incompatible_segments';
        }
        if ($segments === []) {
            $reasons[] = 'empty_window';
        }
        if ($reasons !== []) {
            // Não some valores parciais nem denominadores com fronteira ambígua.
            return $this->pending($result, $reasons);
        }

        $result['window'] = [
            'from' => min(array_column(array_column($segments, 'window'), 'from')),
            'until' => max(array_column(array_column($segments, 'window'), 'until')),
        ];
        $result['stage_code'] = $stages[0];
        $result['given'] = array_sum(array_column($segments, 'given'));
        $result['absences'] = array_sum(array_column($segments, 'absences'));
        $result['given_by_date'] = $dates;

        return $this->complete($result);
    }

    /**
     * Projeção de documento, não uma autorização de ficha da escola de origem.
     * Revalida o documento nominal e devolve apenas totais por componente.
     * Nenhuma data, matrícula, revisão individual ou escola de origem sai daqui.
     */
    public function forDocument(User $actor, Municipality $municipality, School $school, StudentEnrollment $entry, Collection $periods, array $components, bool $transcript = false): ?array
    {
        abort_unless(app(TenantContext::class)->current()?->id === $municipality->id, 403);
        $school = School::query()->where('status', 'active')->findOrFail($school->id);
        $entry = StudentEnrollment::query()->with(['school', 'schoolClass', 'schoolYear'])->findOrFail($entry->id);
        $student = Student::query()->whereHas('enrollments', fn ($query) => $query->where('school_id', $school->id))->findOrFail($entry->student_id);
        $full = false;
        if ($transcript) {
            abort_unless(Gate::forUser($actor)->allows('manageStudents', [$school, $municipality]), 403);
            $full = app(GradeAccess::class)->isMunicipalManager($actor, $municipality)
                || app(SchoolTranscriptBuilder::class)->latestEnrollment($student)?->school_id === $school->id;
            abort_unless($full || $entry->school_id === $school->id, 403);
        } else {
            abort_unless($entry->school_id === $school->id && $this->access->canViewReport($actor, $municipality, $school, $entry), 403);
            $full = true;
        }
        $class = $entry->schoolClass;
        $stage = AssessmentStage::enrollmentCode($class === null ? null : AssessmentStage::classCode($class), $entry);
        if (! in_array(AssessmentStage::group($stage), ['late', 'eja'], true)) {
            return null;
        }

        $entries = StudentEnrollment::query()->where('student_id', $student->id)->where('school_year_id', $entry->school_year_id)
            ->with(['school', 'schoolClass', 'schoolYear'])->get();
        $chain = $this->ordered($entries);
        $valid = $chain !== null && $chain->last()->id === $entry->id
            && ($full || $chain->every(fn (StudentEnrollment $item): bool => $item->school_id === $school->id))
            && $chain->every(fn (StudentEnrollment $item): bool => $item->school !== null && ! $item->school->trashed()
                && $item->schoolYear !== null && ! $item->schoolYear->trashed()
                && $item->schoolClass !== null && ! $item->schoolClass->trashed()
                && $item->schoolClass->school_id === $item->school_id && $item->schoolClass->school_year_id === $item->school_year_id)
            && $periods->every(fn (AcademicPeriod $period): bool => $period->school_year_id === $entry->school_year_id);
        $sources = $valid && $periods->isNotEmpty()
            ? $this->lessons->sources($chain->pluck('schoolClass')->unique('id')->values(), $periods->first(), today()) : [];
        $grades = $valid ? GradeEntry::query()->whereIn('student_enrollment_id', $chain->pluck('id'))
            ->whereIn('academic_period_id', $periods->pluck('id'))->whereIn('curricular_component_id', array_keys($components))
            ->get(['student_enrollment_id', 'school_class_id', 'academic_period_id', 'curricular_component_id', 'absences', 'updated_at'])
            ->groupBy('student_enrollment_id') : collect();
        $changed = $valid ? $chain->mapWithKeys(fn (StudentEnrollment $item): array => [$item->id => $this->untrackedClassChange($item)]) : collect();
        $results = [];
        foreach ($components as $id => $name) {
            $given = $absences = 0;
            $pending = ! $valid;
            $included = false;
            foreach ($periods as $period) {
                if (! $valid) {
                    break;
                }
                $dates = [];
                foreach ($chain as $item) {
                    $segment = $this->segment($item, $id, $period, $sources[$item->school_class_id], $grades->get($item->id, collect()), $changed[$item->id]);
                    if ($segment['state'] === 'outside_window') {
                        continue;
                    }
                    $included = true;
                    if ($segment['state'] !== 'complete' || $segment['stage_code'] !== $stage) {
                        $pending = true;

                        continue;
                    }
                    foreach ($segment['given_by_date'] as $date => $count) {
                        if ($count > 0 && isset($dates[$date])) {
                            $pending = true;
                        }
                        $dates[$date] = $count;
                    }
                    $given += $segment['given'];
                    $absences += $segment['absences'];
                }
            }
            $complete = $included && ! $pending && $given > 0;
            $results[$id] = [
                'name' => $name, 'source' => self::SOURCE, 'version' => self::VERSION,
                'state' => $complete ? 'complete' : 'pending', 'given' => $complete ? $given : null,
                'absences' => $complete ? $absences : null, 'percentage' => $complete ? 100 * ($given - $absences) / $given : null,
            ];
        }

        return $results;
    }

    private function context(User $actor, Municipality $municipality, string $id, string $component, string $periodId): array
    {
        abort_unless(app(TenantContext::class)->current()?->id === $municipality->id, 403);
        $entry = StudentEnrollment::query()->whereHas('student', fn ($query) => $query->whereNull('deleted_at'))
            ->with(['school', 'schoolClass', 'schoolYear'])->findOrFail($id);
        $this->authorize($actor, $municipality, $entry);
        $period = AcademicPeriod::query()->where('school_year_id', $entry->school_year_id)->findOrFail($periodId);
        CurricularComponent::query()->findOrFail($component, ['id']);

        return [$entry, $period];
    }

    private function authorize(User $actor, Municipality $municipality, StudentEnrollment $entry): void
    {
        $school = $entry->school;
        $class = $entry->schoolClass;
        abort_unless($school !== null && ! $school->trashed() && $school->status === 'active'
            && $class !== null && ! $class->trashed() && $class->school_year_id === $entry->school_year_id
            && (Gate::forUser($actor)->allows('view', [$school, $municipality])
                || app(PedagogicalAccess::class)->directs($actor, $municipality, $school))
            && $this->access->canViewGrades($actor, $municipality, $school, $class), 403);
    }

    private function result(StudentEnrollment $entry, string $component, AcademicPeriod $period): array
    {
        return [
            'source' => self::SOURCE, 'version' => self::VERSION, 'complementary' => true,
            'enrollment_id' => $entry->id, 'component_id' => $component, 'period_id' => $period->id,
            'cutoff' => today()->toDateString(), 'window' => null, 'stage_code' => null,
            'state' => 'pending', 'pending_reasons' => [], 'given' => null, 'absences' => null,
            'present' => null, 'percentage' => null, 'given_by_date' => [],
            'confirmation_versions' => [], 'absences_updated_at' => null,
        ];
    }

    private function segment(StudentEnrollment $entry, string $component, AcademicPeriod $period, ?array $source = null, ?Collection $grades = null, ?bool $changed = null): array
    {
        $result = $this->result($entry, $component, $period);
        $year = $entry->schoolYear;
        $class = $entry->schoolClass;
        $stage = AssessmentStage::enrollmentCode($source === null ? AssessmentStage::classCode($class) : $source['census']?->inep_stage_code, $entry);
        $result['stage_code'] = $stage;
        if (! in_array(AssessmentStage::group($stage), ['late', 'eja'], true) || ($source === null ? app(LessonDiary::class)->polivalent($class) : app(LessonDiary::class)->polivalentFromCensus($class, $source['census']))) {
            return $this->pending($result, ['component_not_applicable']);
        }
        if ($year === null || $year->trashed() || $entry->started_at === null
            || ($entry->status !== 'active' && $entry->ended_at === null)
            || ($entry->status === 'active' && $entry->ended_at !== null)
            || ($entry->ended_at !== null && $entry->ended_at->lt($entry->started_at))) {
            return $this->pending($result, ['uncertain_enrollment_window']);
        }
        $from = max($year->start_date->toDateString(), $entry->started_at->toDateString(), $period->starts_on->toDateString());
        $until = min($year->end_date->toDateString(), $entry->ended_at?->toDateString() ?? $year->end_date->toDateString(),
            $period->ends_on->toDateString(), today()->toDateString());
        $result['window'] = ['from' => $from, 'until' => $until];
        if ($changed ?? $this->untrackedClassChange($entry)) {
            return $this->pending($result, ['untracked_class_change']);
        }
        if ($from > $until) {
            return [...$result, 'state' => 'outside_window', 'pending_reasons' => ['empty_window']];
        }

        $source ??= $this->lessons->sources(collect([$class]), $period, today())[$class->id];
        if (! isset($source['options'][$component])) {
            return $this->pending($result, ['component_not_applicable']);
        }
        $report = $this->lessons->reconcile($source, $period, $component, today());
        $rows = collect($report['rows'])->filter(fn (array $row): bool => $row['date'] >= $from && $row['date'] <= $until);
        $reasons = [];
        foreach ($rows as $row) {
            if ($row['planned'] === null) {
                $reasons[] = 'unknown_forecast';
            }
            if (($row['pending_confirmation'] ?? 0) > 0 || ($row['pending_today'] ?? 0) > 0 || $row['legacy_without_confirmation']) {
                $reasons[] = 'lessons_unconfirmed';
            }
            if ($row['pending_review'] > 0) {
                $reasons[] = 'lessons_awaiting_review';
            }
            if ($row['confirmation_version'] !== null) {
                $result['confirmation_versions'][$row['date']] = $row['confirmation_version'];
            }
            if ($row['given'] > 0) {
                $result['given_by_date'][$row['date']] = $row['given'];
            }
        }
        $result['given'] = (int) $rows->sum('given');
        $grade = $grades === null ? GradeEntry::query()->where('student_enrollment_id', $entry->id)->where('school_class_id', $class->id)
            ->where('academic_period_id', $period->id)->where('curricular_component_id', $component)
            ->first(['absences', 'updated_at'])
            : $grades->first(fn (GradeEntry $item): bool => $item->school_class_id === $class->id
                && $item->academic_period_id === $period->id && $item->curricular_component_id === $component);
        $result['absences'] = $grade?->absences;
        $result['absences_updated_at'] = $grade?->updated_at?->toIso8601String();
        if ($result['absences'] === null) {
            $reasons[] = 'absences_missing';
        } elseif ($result['absences'] < 0 || $result['absences'] > $result['given']) {
            $reasons[] = 'absences_out_of_range';
        }
        if ($result['given'] === 0) {
            $reasons[] = 'no_confirmed_lessons';
        }

        return $reasons === [] ? $this->complete($result) : $this->pending($result, $reasons);
    }

    /** #346: detectar mudança conhecida, sem tentar datar ou repartir faltas pelo log. */
    private function untrackedClassChange(StudentEnrollment $entry): bool
    {
        return GradeEntry::query()->where('student_enrollment_id', $entry->id)
            ->where('school_class_id', '<>', $entry->school_class_id)->exists()
            || DB::connection('tenant')->table('audit_logs')->where('auditable_type', StudentEnrollment::class)
                ->where('auditable_id', $entry->id)
                ->whereRaw("before->>'school_class_id' IS NOT NULL")
                ->whereRaw("jsonb_exists(CAST(after AS jsonb), 'school_class_id')")
                ->whereRaw("before->>'school_class_id' IS DISTINCT FROM after->>'school_class_id'")->exists();
    }

    /** Só admite cadeia integral, sem ciclos, lacunas ou inferência a partir de datas. */
    private function ordered(Collection $entries): ?Collection
    {
        $byId = $entries->keyBy('id');
        $links = DB::connection('tenant')->table('enrollment_transfer_links')
            ->where(fn ($query) => $query->whereIn('source_enrollment_id', $byId->keys())
                ->orWhereIn('destination_enrollment_id', $byId->keys()))->get();
        if ($links->count() !== $entries->count() - 1) {
            return null;
        }
        $roots = $entries->whereNotIn('id', $links->pluck('destination_enrollment_id'));
        if ($roots->count() !== 1) {
            return null;
        }
        $out = $links->keyBy('source_enrollment_id');
        $ordered = collect();
        $current = $roots->first();
        while ($current !== null) {
            if ($ordered->contains('id', $current->id)) {
                return null;
            }
            $ordered->push($current);
            $link = $out->get($current->id);
            if ($link === null) {
                break;
            }
            $next = $byId->get($link->destination_enrollment_id);
            if ($next === null || $current->status !== 'transferred' || $current->school_id === $next->school_id
                || $current->ended_at?->toDateString() !== $link->transfer_date
                || $next->started_at?->toDateString() !== $link->transfer_date) {
                return null;
            }
            $current = $next;
        }

        return $ordered->count() === $entries->count() && $ordered->last()->status !== 'transferred' ? $ordered : null;
    }

    /** Arredondamento apenas para exibição de dados já capturados. */
    public static function display(array $item): string
    {
        return ($item['state'] ?? null) === 'complete' && isset($item['percentage'])
            ? number_format((float) $item['percentage'], 1, ',', '.').'%' : 'Não informado';
    }

    private function pending(array $result, array $reasons): array
    {
        return [...$result, 'state' => 'pending', 'pending_reasons' => array_values(array_unique($reasons))];
    }

    private function complete(array $result): array
    {
        $present = $result['given'] - $result['absences'];

        return [...$result, 'state' => 'complete', 'present' => $present, 'percentage' => 100 * $present / $result['given']];
    }
}
