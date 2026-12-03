<?php

namespace App\Http\Controllers;

use App\Academics\GradeAccess;
use App\Academics\LessonForecast;
use App\Academics\PedagogicalAccess;
use App\Academics\SchoolYearWriteGuard;
use App\Audit\AuditTrail;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\WeeklyLessonSchedule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WeeklyLessonScheduleController extends Controller
{
    public function index(Request $request, string $municipio, string $escola, string $turma, LessonForecast $forecast): Response
    {
        [$municipality, $school, $class, $canWrite] = $this->context($request, $escola, $turma);
        $year = $class->schoolYear;
        $matrix = $forecast->matrix($class);
        $versions = $forecast->versions($class);
        $latest = $versions->last();
        $annual = [];
        foreach ($matrix?->components ?? [] as $component) {
            $annual[$component['component_id']] = $forecast->forRange($class, $component['component_id'], $year->start_date, $year->end_date);
        }
        $canWrite = $canWrite && ! ClassYearClosure::query()->whereKey($class->id)->whereNotNull('closed_at')->exists();

        return response()->view('classes.weekly-lesson-schedule', [
            'municipality' => $municipality, 'school' => $school, 'class' => $class, 'year' => $year,
            'canWrite' => $canWrite, 'matrix' => $matrix, 'versions' => $versions, 'latest' => $latest,
            'annual' => $annual, 'weekdays' => LessonForecast::WEEKDAYS,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $municipio, string $escola, string $turma, LessonForecast $forecast): RedirectResponse
    {
        [$municipality, $school, $class, $canWrite] = $this->context($request, $escola, $turma);
        abort_unless($canWrite, 403);
        $input = $request->validate([
            'matrix_id' => ['required', 'uuid'],
            'expected_version' => ['required', 'integer', 'min:0'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'lesson_minutes' => ['required', 'integer', 'between:1,1440'],
            'counts' => ['required', 'array', 'max:200'],
            'counts.*' => ['required', 'array', 'size:7'],
            'counts.*.*' => ['required', 'integer', 'between:0,24'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        DB::connection('tenant')->transaction(function () use ($request, $class, $input, $forecast): void {
            $class = SchoolClass::query()->where('status', 'active')->lockForUpdate()->findOrFail($class->id);
            $year = app(SchoolYearWriteGuard::class)->lock($class->school_year_id, allowPlanned: true);
            $matrix = $forecast->matrix($class);
            $latest = $forecast->versions($class)->last();
            if ($matrix === null || $matrix->id !== $input['matrix_id'] || ($latest?->version ?? 0) !== (int) $input['expected_version']) {
                throw ValidationException::withMessages(['matrix_id' => 'A matriz ou a grade mudou. Reabra a configuração.']);
            }
            $start = $input['starts_on'];
            $end = $input['ends_on'];
            if ($start < $year->start_date->toDateString() || $end > $year->end_date->toDateString()
                || ($latest !== null && ($start < today()->toDateString() || $start <= $latest->starts_on->toDateString()))
                || ClassYearClosure::query()->whereKey($class->id)->whereNotNull('closed_at')->exists()
                || AcademicPeriod::query()->where('school_year_id', $year->id)->whereNotNull('closed_at')
                    ->whereDate('ends_on', '>=', $start)->whereDate('starts_on', '<=', $end)->exists()) {
                throw ValidationException::withMessages(['starts_on' => 'Informe vigência no ano aberto, fora de períodos fechados. Após a primeira versão, o início deve ser a partir de hoje e posterior ao início anterior.']);
            }
            $reason = trim((string) ($input['reason'] ?? ''));
            if (($latest !== null || $start < today()->toDateString()) && mb_strlen($reason) < 10) {
                throw ValidationException::withMessages(['reason' => 'Justifique a nova vigência com pelo menos 10 caracteres.']);
            }

            $ids = array_column($matrix->components, 'component_id');
            if (array_diff($ids, array_keys($input['counts'])) !== [] || array_diff(array_keys($input['counts']), $ids) !== []) {
                throw ValidationException::withMessages(['counts' => 'Informe apenas os componentes da matriz vigente.']);
            }
            $counts = [];
            foreach ($ids as $id) {
                if (array_keys($input['counts'][$id]) !== range(0, 6)) {
                    throw ValidationException::withMessages(['counts' => 'Informe os sete dias da semana em ordem.']);
                }
                $counts[$id] = array_map('intval', $input['counts'][$id]);
            }
            for ($day = 0; $day < 7; $day++) {
                if (array_sum(array_column($counts, $day)) * (int) $input['lesson_minutes'] > 1440) {
                    throw ValidationException::withMessages(['counts' => 'A duração diária não pode ultrapassar 24 horas.']);
                }
            }
            $schedule = WeeklyLessonSchedule::query()->create([
                'id' => Str::uuid()->toString(), 'school_class_id' => $class->id, 'curriculum_matrix_id' => $matrix->id,
                'version' => ($latest?->version ?? 0) + 1, 'starts_on' => $start, 'ends_on' => $end,
                'lesson_minutes' => (int) $input['lesson_minutes'], 'weekly_counts' => $counts,
                'created_by' => $request->user()->id, 'created_at' => now(), 'reason' => $reason === '' ? null : $reason,
            ]);
            $metadata = ['school_class_id', 'curriculum_matrix_id', 'version', 'starts_on', 'ends_on', 'lesson_minutes'];
            app(AuditTrail::class)->record('tenant', 'academic.weekly_lesson_schedule.created', WeeklyLessonSchedule::class, $schedule->id,
                $latest?->only($metadata), $schedule->only($metadata));
        });

        return redirect()->route('school.classes.weekly-schedule.index', [
            'municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id,
        ])->with('status', 'Vigência da grade semanal registrada.');
    }

    private function context(Request $request, string $schoolId, string $classId): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($schoolId);
        $manager = app(GradeAccess::class)->isMunicipalManager($request->user(), $municipality);
        $director = app(PedagogicalAccess::class)->directs($request->user(), $municipality, $school);
        abort_unless($manager || $director, 403);
        $class = SchoolClass::query()->where('school_id', $school->id)->where('status', 'active')->with('schoolYear')->findOrFail($classId);

        return [$municipality, $school, $class, $director && ! $manager];
    }
}
