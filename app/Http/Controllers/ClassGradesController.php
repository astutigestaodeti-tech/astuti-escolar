<?php

namespace App\Http\Controllers;

use App\Academics\AssessmentCalculation;
use App\Academics\AssessmentLaunchWindows;
use App\Academics\AssessmentStage;
use App\Academics\DiaryCalendar;
use App\Academics\GradeAccess;
use App\Academics\LessonAccess;
use App\Academics\PedagogicalAccess;
use App\Academics\SchoolYearWriteGuard;
use App\Audit\AuditTrail;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentEnrollment;
use App\Security\TwoFactorSession;
use App\Support\Plural;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ClassGradesController extends Controller
{
    public function index(Request $request, string $municipio, string $escola, string $turma, GradeAccess $access): Response
    {
        [$municipality, $school, $class] = $this->authorizedClass($request, $escola, $turma, $access);

        $selection = $request->validate([
            'periodo' => ['nullable', 'uuid'],
            'componente' => ['nullable', 'uuid'],
        ]);

        $periods = AcademicPeriod::query()
            ->where('school_year_id', $class->school_year_id)->orderBy('number')->get();
        $components = CurricularComponent::query()->where('active', true)
            ->orderBy('display_order')->orderBy('name')->get();

        $period = isset($selection['periodo'])
            ? $periods->firstWhere('id', $selection['periodo'])
            : $periods->first();
        $component = isset($selection['componente'])
            ? $components->firstWhere('id', $selection['componente'])
            : $components->first();

        if ((isset($selection['periodo']) && $period === null)
            || (isset($selection['componente']) && $component === null)) {
            abort(404);
        }

        $enrollments = StudentEnrollment::query()
            ->where('school_id', $school->id)
            ->where('school_year_id', $class->school_year_id)
            ->where('school_class_id', $class->id)
            ->where('status', 'active')
            ->whereHas('student', fn ($query) => $query->whereNull('deleted_at'))
            ->with('student:id,full_name')
            ->get()
            ->sortBy(fn (StudentEnrollment $enrollment): string => Str::lower(Str::ascii($enrollment->student?->full_name ?? '')).'|'.$enrollment->id)
            ->values();

        $grades = $period === null || $component === null || $enrollments->isEmpty()
            ? collect()
            : GradeEntry::query()
                ->where('school_class_id', $class->id)
                ->where('academic_period_id', $period->id)
                ->where('curricular_component_id', $component->id)
                ->whereIn('student_enrollment_id', $enrollments->pluck('id'))
                ->get()
                ->keyBy('student_enrollment_id');

        $calculation = app(AssessmentCalculation::class);
        $policies = $calculation->policies($class->school_year_id);
        $classCode = AssessmentStage::classCode($class);
        $assessmentPolicies = $enrollments->mapWithKeys(fn (StudentEnrollment $entry): array => [
            $entry->id => $calculation->forEnrollment($policies, $classCode, $entry),
        ]);

        $stages = $enrollments->mapWithKeys(fn (StudentEnrollment $entry): array => [$entry->id => AssessmentStage::forEnrollment($classCode, $entry)]);
        $windows = $period === null ? [] : app(AssessmentLaunchWindows::class)->resolveMany($period, $school->id, $stages->values()->all());
        $groups = $enrollments->groupBy(fn (StudentEnrollment $entry): string => ($windows[$stages[$entry->id] ?? '']['closed'] ?? false) ? 'closed' : 'open');

        $supplemental = $period === null || $component === null
            ? ['instruments' => collect(), 'attempts' => collect()]
            : $calculation->supplemental($class->id, $enrollments->pluck('id'), collect([$period]));
        $supplementalHistory = $enrollments->mapWithKeys(function (StudentEnrollment $entry) use ($assessmentPolicies, $supplemental, $component): array {
            $group = $assessmentPolicies[$entry->id]['stage_group'] ?? null;
            $attempts = $supplemental['attempts']->get($entry->id, collect());

            return [$entry->id => $attempts->where('curricular_component_id', $component?->id)->where('stage_group', $group)->isNotEmpty()
                || $supplemental['instruments']->where('curricular_component_id', $component?->id)->where('stage_group', $group)->isNotEmpty()];
        });

        $yearIsClosed = ClassYearClosure::query()->whereKey($class->id)->whereNotNull('closed_at')->exists();
        $permissions = app(LessonAccess::class)->forGrades($request->user(), $municipality, $school, $class);
        $isManagement = $permissions['director'];
        $canWrite = $period !== null && $component !== null && app(DiaryCalendar::class)->allowsWrite([
            'dateAllowed' => true, 'yearClosed' => $yearIsClosed, 'periodClosed' => false,
            'schoolYearStatus' => $class->schoolYear?->status,
        ], $permissions);

        $baseCanWrite = $canWrite;
        $canWrite = $baseCanWrite && ($groups->has('open') || $groups->isEmpty() || $permissions['director']);
        $readOnlyReason = null;
        if (! $canWrite) {
            $readOnlyReason = $yearIsClosed
                ? 'Ano letivo encerrado. Somente a gestão municipal pode reabrir a turma para correção de notas.'
                : (in_array($class->schoolYear?->status, ['planned', 'completed'], true)
                    ? ($class->schoolYear?->status === 'planned'
                        ? 'Ano letivo planejado. Os lançamentos de notas ficam disponíveis quando o ano estiver em andamento.'
                        : 'Ano letivo concluído. Solicite a reabertura à gestão municipal antes de alterar notas.')
                    : (($period?->closed_at !== null || ($groups->has('closed') && ! $groups->has('open')))
                    ? 'Período fechado: professores só consultam, assim como a secretaria escolar. A direção e a coordenação podem corrigir mediante motivo e segundo fator recente.'
                    : ($permissions['write']
                        ? 'Cadastre os períodos e componentes para iniciar os lançamentos.'
                        : 'Sua conta está em consulta. A direção e a coordenação podem lançar; a secretaria escolar, somente quando autorizada pela Prefeitura neste ano letivo.')));
        }

        return response()->view('academics.grades', [
            'municipality' => $municipality,
            'school' => $school,
            'class' => $class,
            'periods' => $periods,
            'components' => $components,
            'period' => $period,
            'component' => $component,
            'enrollments' => $enrollments,
            'grades' => $grades,
            'assessmentPolicies' => $assessmentPolicies,
            'supplementalHistory' => $supplementalHistory,
            'isManagement' => $isManagement,
            'canWrite' => $canWrite,
            'baseCanWrite' => $baseCanWrite,
            'canCorrect' => $permissions['director'],
            'groups' => $groups,
            'windows' => $windows,
            'stages' => $stages,
            'readOnlyReason' => $readOnlyReason,
            'isMunicipalManager' => $access->isMunicipalManager($request->user(), $municipality),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(
        Request $request,
        string $municipio,
        string $escola,
        string $turma,
        GradeAccess $access,
    ): RedirectResponse {
        return $this->writeGrades($request, $escola, $turma, $access, false);
    }

    public function correct(
        Request $request,
        string $municipio,
        string $escola,
        string $turma,
        GradeAccess $access,
    ): RedirectResponse {
        return $this->writeGrades($request, $escola, $turma, $access, true);
    }

    private function writeGrades(
        Request $request,
        string $escola,
        string $turma,
        GradeAccess $access,
        bool $override,
    ): RedirectResponse {
        [$municipality, $school, $class] = $this->authorizedClass($request, $escola, $turma, $access);
        $diaryAccess = app(LessonAccess::class);
        $permissions = $diaryAccess->forGrades($request->user(), $municipality, $school, $class);
        abort_unless($permissions['write'] && (! $override || $permissions['director']), 403);

        $data = $request->validate([
            'school_year_id' => ['sometimes', 'required', 'uuid'],
            'periodo' => ['required', 'uuid'],
            'componente' => ['required', 'uuid'],
            'grades' => ['required', 'array', 'max:2000'],
            'grades.*' => ['required', 'array:grade,absences'],
            'grades.*.grade' => ['nullable', 'string', 'max:6'],
            'grades.*.absences' => ['nullable', 'integer', 'between:0,32767'],
            'reason' => $override ? ['required', 'string', 'min:10', 'max:500'] : ['nullable', 'string', 'max:500'],
        ]);

        $changed = DB::connection('tenant')->transaction(function () use ($request, $municipality, $class, $school, $data, $override, $diaryAccess): int {
            $lockedClass = SchoolClass::query()->where('school_id', $school->id)->where('status', 'active')->lockForUpdate()->findOrFail($class->id);
            app(SchoolYearWriteGuard::class)->assertSubmittedYear($data['school_year_id'] ?? null, $lockedClass->school_year_id);
            $class = $lockedClass;
            // Serializa a autorização com a alteração da opção, mesmo quando ainda não existe registro.
            app(SchoolYearWriteGuard::class)->lock($lockedClass->school_year_id, field: 'periodo');
            $permissions = $diaryAccess->forGrades($request->user(), $municipality, $school, $class);
            abort_unless($permissions['write'] && (! $override || $permissions['director']), 403);
            $period = AcademicPeriod::query()
                ->where('school_year_id', $class->school_year_id)
                ->lockForUpdate()->findOrFail($data['periodo']);
            if (ClassYearClosure::query()->whereKey($class->id)->whereNotNull('closed_at')->exists()) {
                throw ValidationException::withMessages(['periodo' => 'Ano letivo encerrado. Solicite reabertura à gestão municipal.']);
            }
            $component = CurricularComponent::query()->where('active', true)->findOrFail($data['componente']);

            $ids = array_keys($data['grades']);
            $enrollments = StudentEnrollment::query()
                ->whereIn('id', $ids)
                ->where('school_id', $school->id)
                ->where('school_year_id', $class->school_year_id)
                ->where('school_class_id', $class->id)
                ->where('status', 'active')
                ->whereHas('student', fn ($query) => $query->whereNull('deleted_at'))
                ->lockForUpdate()->get(['id', 'inep_stage_code'])
                ->keyBy('id');
            if ($enrollments->count() !== count($ids)) {
                throw ValidationException::withMessages([
                    'grades' => 'A lista mudou ou contém matrícula de outra turma. Atualize a página.',
                ]);
            }

            $existing = GradeEntry::query()
                ->where('academic_period_id', $period->id)
                ->where('curricular_component_id', $component->id)
                ->whereIn('student_enrollment_id', $ids)
                ->lockForUpdate()->get()->keyBy('student_enrollment_id');

            $calculation = app(AssessmentCalculation::class);
            $policies = $calculation->policies($class->school_year_id);
            $classCode = AssessmentStage::classCode($class);
            $windows = app(AssessmentLaunchWindows::class)->resolveMany($period, $school->id,
                $enrollments->map(fn (StudentEnrollment $entry): ?string => AssessmentStage::forEnrollment($classCode, $entry))->all());
            $changed = 0;
            foreach ($data['grades'] as $enrollmentId => $value) {
                $policy = $calculation->forEnrollment($policies, $classCode, $enrollments->get($enrollmentId));
                $stage = AssessmentStage::forEnrollment($classCode, $enrollments->get($enrollmentId));
                $closed = $windows[$stage ?? '']['closed'];
                if ($windows[$stage ?? '']['not_started'] ?? false) {
                    throw ValidationException::withMessages(['periodo' => $windows[$stage ?? '']['label']]);
                }
                if ($override !== $closed) {
                    throw ValidationException::withMessages(['periodo' => $override
                        ? 'Este período ainda está aberto. Use o lançamento normal.'
                        : 'O período foi fechado. A correção exige permissão de gestão, motivo e segundo fator recente.']);
                }
                if ($closed && $period->closed_at === null) {
                    if (mb_strlen(trim($data['reason'] ?? '')) < 10) {
                        throw ValidationException::withMessages(['reason' => 'Informe o motivo, de 10 a 500 caracteres.']);
                    }
                    abort_unless(app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $request->user()), 403);
                }
                $rawGrade = $value['grade'] ?? null;
                if (! $calculation->validGrade($rawGrade, $policy)) {
                    throw ValidationException::withMessages([
                        'grades.'.$enrollmentId.'.grade' => 'Nota incompatível com a forma, escala ou precisão da política da etapa.',
                    ]);
                }
                $grade = array_key_exists('grade', $value)
                    ? ($rawGrade === null || $rawGrade === '' ? null : GradeEntry::normalizedGrade((float) str_replace(',', '.', $rawGrade)))
                    : $existing->get($enrollmentId)?->grade;
                $absences = isset($value['absences']) && $value['absences'] !== ''
                    ? (int) $value['absences'] : null;
                $entry = $existing->get($enrollmentId);
                if ($entry !== null && $entry->school_class_id !== $class->id) {
                    if ($rawGrade === null && $absences === null) {
                        continue;
                    }
                    throw ValidationException::withMessages(['grades.'.$enrollmentId.'.grade' => 'Já existe lançamento consolidado deste vínculo no período e componente em outra turma. Preserve a origem e solicite revisão da direção.']);
                }
                $isNew = $entry === null;
                $old = $entry === null ? ['grade' => null, 'absences' => null] : [
                    'grade' => $entry->grade, 'absences' => $entry->absences,
                ];

                if ($old['grade'] === $grade && $old['absences'] === $absences) {
                    continue;
                }
                if ($entry === null && $grade === null && $absences === null) {
                    continue;
                }

                $fields = [
                    'grade' => $grade, 'absences' => $absences,
                    'updated_by' => $request->user()->id,
                ];
                if ($entry === null) {
                    $entry = GradeEntry::query()->create([
                        'id' => (string) Str::uuid(),
                        'student_enrollment_id' => $enrollmentId,
                        'school_class_id' => $class->id,
                        'academic_period_id' => $period->id,
                        'curricular_component_id' => $component->id,
                        'recorded_by' => $request->user()->id,
                        ...$fields,
                    ]);
                } else {
                    $entry->fill($fields)->save();
                }

                app(AuditTrail::class)->record(
                    'tenant', $isNew ? 'academic.grade.created' : 'academic.grade.updated',
                    GradeEntry::class, $entry->id,
                    ['grade' => $old['grade'], 'absences' => $old['absences']],
                    [
                        'grade' => $grade, 'absences' => $absences,
                        'student_enrollment_id' => $enrollmentId,
                        'academic_period_id' => $period->id,
                        'curricular_component_id' => $component->id,
                        'change_reason' => $override ? trim($data['reason']) : null,
                    ],
                    role: $permissions['secretary'] ? 'school_secretary' : null,
                );
                $changed++;
            }

            return $changed;
        });

        return redirect()->route('school.classes.grades.index', [
            'municipio' => $municipality->slug,
            'escola' => $school->id,
            'turma' => $class->id,
            'periodo' => $data['periodo'],
            'componente' => $data['componente'],
        ])->with('status', $changed === 0
            ? 'Nenhuma nota ou falta foi alterada.'
            : Plural::de($changed, 'nota salva', 'notas salvas').'.');
    }

    private function authorizedClass(Request $request, string $schoolId, string $classId, GradeAccess $access): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($schoolId);
        abort_unless(Gate::allows('view', [$school, $municipality])
            || app(PedagogicalAccess::class)->directs($request->user(), $municipality, $school), 403);

        $class = SchoolClass::query()->where('school_id', $school->id)
            ->where('status', 'active')
            ->with('schoolYear')
            ->findOrFail($classId);
        abort_unless($access->supportsAssessment($class), 404);
        abort_unless(app(LessonAccess::class)->canViewGrades($request->user(), $municipality, $school, $class), 403);

        return [$municipality, $school, $class];
    }
}
