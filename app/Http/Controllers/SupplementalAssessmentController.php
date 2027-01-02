<?php

namespace App\Http\Controllers;

use App\Academics\AssessmentCalculation;
use App\Academics\AssessmentLaunchWindows;
use App\Academics\AssessmentStage;
use App\Academics\DiaryCalendar;
use App\Academics\LessonAccess;
use App\Academics\PedagogicalAccess;
use App\Academics\SchoolYearWriteGuard;
use App\Audit\AuditTrail;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AssessmentAttempt;
use App\Models\Tenant\AssessmentInstrument;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentEnrollment;
use App\Security\TwoFactorSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class SupplementalAssessmentController extends Controller
{
    private function scope(Request $request, string $schoolId, string $classId): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($schoolId);
        abort_unless(Gate::allows('view', [$school, $municipality])
            || app(PedagogicalAccess::class)->directs($request->user(), $municipality, $school), 403);
        $class = SchoolClass::query()->where('school_id', $school->id)->where('status', 'active')->with('schoolYear')->findOrFail($classId);
        abort_unless(app(LessonAccess::class)->canViewGrades($request->user(), $municipality, $school, $class), 403);

        return [$municipality, $school, $class];
    }

    private function enrollments(SchoolClass $class): Builder
    {
        return StudentEnrollment::query()->where('school_class_id', $class->id)
            ->where('school_id', $class->school_id)->where('school_year_id', $class->school_year_id)
            ->where('status', 'active')->whereHas('student', fn ($query) => $query->whereNull('deleted_at'));
    }

    public function index(Request $request, string $municipio, string $escola, string $turma, AssessmentCalculation $calculation): Response
    {
        [$municipality, $school, $class] = $this->scope($request, $escola, $turma);
        $selection = $request->validate([
            'periodo' => ['required', 'uuid'], 'componente' => ['required', 'uuid'], 'matricula' => ['required', 'uuid'],
        ]);
        $periods = AcademicPeriod::query()->where('school_year_id', $class->school_year_id)->orderBy('number')->get();
        $period = $periods->firstWhere('id', $selection['periodo']);
        abort_if($period === null, 404);
        $component = CurricularComponent::query()->where('active', true)->findOrFail($selection['componente']);
        $enrollment = $this->enrollments($class)->with('student:id,full_name')->findOrFail($selection['matricula']);
        $code = AssessmentStage::classCode($class);
        $policy = $calculation->forEnrollment($calculation->policies($class->school_year_id), $code, $enrollment);
        $window = app(AssessmentLaunchWindows::class)->resolve($period, $school->id, AssessmentStage::forEnrollment($code, $enrollment));
        $supplemental = $calculation->supplemental($class->id, collect([$enrollment->id]), $periods, true);
        $group = $policy['stage_group'] ?? null;
        $instruments = $supplemental['instruments']->where('stage_group', $group)->where('curricular_component_id', $component->id);
        $attempts = $supplemental['attempts']->get($enrollment->id, collect())->where('curricular_component_id', $component->id)->where('stage_group', $group);
        $grades = GradeEntry::query()->where('school_class_id', $class->id)->where('student_enrollment_id', $enrollment->id)
            ->where('curricular_component_id', $component->id)->whereIn('academic_period_id', $periods->pluck('id'))->get();
        $final = $periods->every(fn (AcademicPeriod $item): bool => $item->closed_at !== null);
        $result = $calculation->componentResult($grades, $periods, $policy, $instruments, $attempts, $final);
        $instruments = $instruments->where('academic_period_id', $period->id)->where('school_class_id', $class->id);
        $attempts = $attempts->where('academic_period_id', $period->id);
        $latest = $attempts->keyBy('target_key');
        $permissions = app(LessonAccess::class)->forClass($request->user(), $municipality, $school, $class);
        $yearClosed = ClassYearClosure::query()->whereKey($class->id)->whereNotNull('closed_at')->exists();
        $canWrite = app(DiaryCalendar::class)->allowsWrite([
            'dateAllowed' => today()->gte($period->starts_on), 'yearClosed' => $yearClosed, 'periodClosed' => $window['closed'],
            'schoolYearStatus' => $class->schoolYear?->status,
        ], $permissions);
        $lastPeriod = $periods->last()?->id === $period->id;
        $numeric = AssessmentCalculation::numeric($policy);

        return response()->view('academics.supplemental-assessment', compact('municipality', 'school', 'class', 'period', 'component',
            'enrollment', 'policy', 'instruments', 'attempts', 'latest', 'result', 'canWrite', 'lastPeriod', 'numeric', 'window'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $municipio, string $escola, string $turma, AssessmentCalculation $calculation): RedirectResponse
    {
        [$municipality, $school, $class] = $this->scope($request, $escola, $turma);
        abort_unless(app(LessonAccess::class)->forClass($request->user(), $municipality, $school, $class)['write'], 403);
        $data = $request->validate([
            'periodo' => ['required', 'uuid'], 'componente' => ['required', 'uuid'], 'matricula' => ['required', 'uuid'],
            'policy_id' => ['required', 'uuid'],
            'kind' => ['required', Rule::in(['instrument_definition', 'instrument', 'instrument_recovery', 'parallel', 'final'])],
            'instrument_id' => ['nullable', 'uuid'],
            'name' => ['required_if:kind,instrument_definition', 'nullable', 'string', 'max:120'],
            'weight' => ['required_if:kind,instrument_definition', 'nullable', 'numeric', 'decimal:0,2', 'between:0.01,1000'],
            'tipo' => ['nullable', Rule::in(array_keys(AssessmentInstrument::TYPES))],
            'ativo' => ['nullable', 'in:0,1'],
            'situacao' => ['nullable', Rule::in(array_keys(AssessmentAttempt::STUDENT_STATUSES))],
            'data' => ['required', 'date_format:Y-m-d'],
            'grade' => ['present_unless:kind,instrument_definition', 'nullable', 'string', 'max:6'],
            'revision' => ['required_unless:kind,instrument_definition', 'nullable', 'integer', 'min:0'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);
        DB::connection('tenant')->transaction(function () use ($request, $municipality, $school, $class, $calculation, $data): void {
            $class = SchoolClass::query()->where('school_id', $school->id)->where('status', 'active')->lockForUpdate()->findOrFail($class->id);
            $year = app(SchoolYearWriteGuard::class)->lock($class->school_year_id);
            $periods = AcademicPeriod::query()->where('school_year_id', $year->id)->orderBy('number')->lockForUpdate()->get();
            $period = $periods->firstWhere('id', $data['periodo']);
            abort_if($period === null, 404);
            $component = CurricularComponent::query()->where('active', true)->findOrFail($data['componente']);
            $kind = $data['kind'];
            $date = Carbon::createFromFormat('!Y-m-d', $data['data']);
            $permissions = app(LessonAccess::class)->forClass($request->user(), $municipality, $school, $class, $date);
            abort_unless($permissions['write'], 403);
            $calendar = app(DiaryCalendar::class);
            $state = $calendar->state($class, $date, true);
            $state['dateAllowed'] = $state['dateAllowed'] && $date->betweenIncluded($period->starts_on, $period->ends_on);
            $state['periodClosed'] = $period->closed_at !== null || $state['periodClosed'];
            $enrollment = $this->enrollments($class)->lockForUpdate()->findOrFail($data['matricula']);
            $code = AssessmentStage::classCode($class);
            $policy = $calculation->forEnrollment($calculation->policies($year->id), $code, $enrollment);
            $window = app(AssessmentLaunchWindows::class)->resolve($period, $school->id, AssessmentStage::forEnrollment($code, $enrollment));
            $state['periodClosed'] = $state['periodClosed'] || $window['closed'];
            $reason = $calendar->authorize($state, $permissions['director'], false,
                app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $request->user()),
                $data['motivo'] ?? null, 'periodo');
            $group = $policy['stage_group'] ?? null;
            if ($policy['id'] !== $data['policy_id'] || ! AssessmentCalculation::numeric($policy) || $group === null) {
                throw ValidationException::withMessages(['policy_id' => 'A política vigente mudou ou não admite este lançamento. Atualize a tela.']);
            }
            $enabled = match ($kind) {
                'instrument', 'instrument_definition' => $policy['instruments'],
                'instrument_recovery' => $policy['instruments'] && ($policy['partial_recovery'] ?? false),
                'parallel' => $policy['parallel_recovery'],
                'final' => $policy['final_recovery'] && $periods->last()?->id === $period->id,
            };
            if (! $enabled) {
                throw ValidationException::withMessages(['kind' => 'Esta modalidade não está habilitada na política ou no período selecionado.']);
            }
            $instrument = null;
            if (! empty($data['instrument_id'])) {
                $instrument = AssessmentInstrument::query()->where('school_class_id', $class->id)
                    ->where('academic_period_id', $period->id)->where('curricular_component_id', $component->id)
                    ->where('stage_group', $group)->lockForUpdate()->findOrFail($data['instrument_id']);
            }
            if ($kind === 'instrument_definition') {
                if (trim($data['name']) === '') {
                    throw ValidationException::withMessages(['name' => 'Informe o nome do instrumento.']);
                }
                if ($instrument !== null) {
                    // A data antiga também deve estar autorizada ao alterar a definição.
                    abort_unless(app(LessonAccess::class)->forClass($request->user(), $municipality, $school, $class, $instrument->assessment_date)['write'], 403);
                }
                $before = $instrument?->toArray();
                $instrument ??= new AssessmentInstrument([
                    'id' => Str::uuid()->toString(), 'school_class_id' => $class->id,
                    'academic_period_id' => $period->id, 'curricular_component_id' => $component->id,
                    'stage_group' => $group, 'recorded_by' => $request->user()->id,
                ]);
                $instrument->fill([
                    'assessment_policy_id' => $policy['id'], 'name' => trim($data['name']),
                    'instrument_type' => $data['tipo'] ?? $instrument->instrument_type ?? 'prova',
                    'active' => ($data['ativo'] ?? ($instrument->active === false ? '0' : '1')) === '1',
                    'assessment_date' => $date->toDateString(), 'weight' => $data['weight'], 'updated_by' => $request->user()->id,
                    'change_reason' => $reason,
                ])->save();
                app(AuditTrail::class)->record('tenant', 'academic.instrument.'.($before === null ? 'created' : 'updated'),
                    AssessmentInstrument::class, $instrument->id, $before, [...$instrument->toArray(), 'reason_changed' => $reason !== null]);

                return;
            }
            if (in_array($kind, ['instrument', 'instrument_recovery'], true) !== ($instrument !== null)) {
                throw ValidationException::withMessages(['instrument_id' => 'Selecione o instrumento da turma, etapa, período e componente.']);
            }
            if ($kind === 'instrument' && $date->toDateString() !== $instrument->assessment_date->toDateString()) {
                throw ValidationException::withMessages(['data' => 'Use a data cadastrada no instrumento.']);
            }
            if ($kind === 'instrument_recovery' && $date->lt($instrument->assessment_date)) {
                throw ValidationException::withMessages(['data' => 'A recuperação precisa ser no dia da avaliação ou depois.']);
            }
            if ($kind === 'instrument_recovery' && AssessmentAttempt::query()->where('student_enrollment_id', $enrollment->id)
                ->where('target_key', 'instrument:'.$instrument->id)->orderByDesc('revision')->value('student_status') === 'dispensado') {
                throw ValidationException::withMessages(['kind' => 'Aluno dispensado desta avaliação não tem recuperação.']);
            }
            $raw = ($data['grade'] ?? null) === '' ? null : ($data['grade'] ?? null);
            $status = $kind === 'instrument' ? ($data['situacao'] ?? 'normal') : null;
            if ($status !== null && $status !== 'normal') {
                if ($raw !== null) {
                    throw ValidationException::withMessages(['grade' => 'Quem não compareceu ou foi dispensado fica sem nota nesta avaliação.']);
                }
            }
            if (! $calculation->validGrade($raw, $policy)) {
                throw ValidationException::withMessages(['grade' => 'Nota incompatível com a escala e precisão da etapa.']);
            }
            $target = match (true) {
                $instrument === null => $kind,
                $kind === 'instrument_recovery' => 'recovery:'.$instrument->id,
                default => 'instrument:'.$instrument->id,
            };
            $previous = AssessmentAttempt::query()->where('student_enrollment_id', $enrollment->id)
                ->where('academic_period_id', $period->id)->where('curricular_component_id', $component->id)
                ->where('target_key', $target)->orderByDesc('revision')->first();
            if ((int) $data['revision'] !== ($previous?->revision ?? 0)) {
                throw ValidationException::withMessages(['revision' => 'O lançamento mudou. Atualize a tela antes de registrar nova tentativa.']);
            }
            if ($previous !== null && $previous->stage_group !== $group) {
                throw ValidationException::withMessages(['kind' => 'A etapa da matrícula mudou. Preserve o histórico e solicite revisão da gestão.']);
            }
            if ($raw === null && $previous === null && ($status ?? 'normal') === 'normal') {
                return;
            }
            $attempt = AssessmentAttempt::query()->create([
                'id' => Str::uuid()->toString(), 'school_class_id' => $class->id, 'student_enrollment_id' => $enrollment->id,
                'academic_period_id' => $period->id, 'curricular_component_id' => $component->id, 'assessment_policy_id' => $policy['id'],
                'assessment_instrument_id' => $instrument?->id, 'stage_group' => $group, 'kind' => $kind,
                'target_key' => $target, 'revision' => ($previous?->revision ?? 0) + 1, 'assessment_date' => $date->toDateString(),
                'grade' => $raw === null ? null : str_replace(',', '.', $raw), 'reason' => $reason,
                'recorded_by' => $request->user()->id, 'created_at' => now(),
                'student_status' => $status,
            ]);
            app(AuditTrail::class)->record('tenant', 'academic.assessment.attempt_recorded', AssessmentAttempt::class, $attempt->id,
                $previous?->toArray(), [...$attempt->toArray(), 'reason_changed' => $reason !== null]);
        });

        return redirect()->route('school.classes.supplemental.index', [
            'municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id,
            'periodo' => $data['periodo'], 'componente' => $data['componente'], 'matricula' => $data['matricula'],
        ])->with('status', 'Lançamento registrado. As notas originais foram preservadas.');
    }
}
