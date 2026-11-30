<?php

namespace App\Http\Controllers;

use App\Academics\AssessmentCalculation;
use App\Academics\AssessmentStage;
use App\Academics\DiaryCalendar;
use App\Academics\GradeAccess;
use App\Academics\LessonAccess;
use App\Academics\PedagogicalAccess;
use App\Academics\TranscriptAttendanceWindow;
use App\Audit\AuditTrail;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentEnrollment;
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
            ->with(['student:id,full_name', 'schoolYear'])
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
            'dateAllowed' => true, 'yearClosed' => $yearIsClosed, 'periodClosed' => $period->closed_at !== null,
        ], $permissions);

        $readOnlyReason = null;
        if (! $canWrite) {
            $readOnlyReason = $yearIsClosed
                ? 'Ano letivo encerrado. Somente a gestão municipal pode reabrir a turma para correção de notas.'
                : ($period?->closed_at !== null
                    ? 'Período fechado: professores só consultam, assim como a secretaria escolar. A direção e a coordenação podem corrigir mediante motivo e segundo fator recente.'
                    : ($permissions['write']
                        ? 'Cadastre os períodos e componentes para iniciar os lançamentos.'
                        : 'Sua conta está em consulta. A direção e a coordenação podem lançar; a secretaria escolar, somente quando autorizada pela Prefeitura neste ano letivo.'));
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
            'classCode' => $classCode,
            'supplementalHistory' => $supplementalHistory,
            'isManagement' => $isManagement,
            'canWrite' => $canWrite,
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
            'periodo' => ['required', 'uuid'],
            'componente' => ['required', 'uuid'],
            'grades' => ['required', 'array', 'max:2000'],
            'grades.*' => ['required', 'array:grade,absences,attendance_lessons,attendance_from,attendance_to'],
            'grades.*.grade' => ['nullable', 'string', 'max:6'],
            'grades.*.absences' => ['nullable', 'integer', 'between:0,32767'],
            'grades.*.attendance_lessons' => ['nullable', 'integer', 'between:0,32767'],
            'grades.*.attendance_from' => ['nullable', 'date_format:Y-m-d'],
            'grades.*.attendance_to' => ['nullable', 'date_format:Y-m-d'],
            'reason' => $override ? ['required', 'string', 'min:10', 'max:500'] : ['nullable', 'string', 'max:500'],
        ]);

        $changed = DB::connection('tenant')->transaction(function () use ($request, $municipality, $class, $school, $data, $override, $diaryAccess): int {
            SchoolClass::query()->where('school_id', $school->id)->where('status', 'active')->lockForUpdate()->findOrFail($class->id);
            // Serializa a autorização com a alteração da opção, mesmo quando ainda não existe registro.
            SchoolYear::query()->sharedLock()->findOrFail($class->school_year_id);
            $permissions = $diaryAccess->forGrades($request->user(), $municipality, $school, $class);
            abort_unless($permissions['write'] && (! $override || $permissions['director']), 403);
            $period = AcademicPeriod::query()
                ->where('school_year_id', $class->school_year_id)
                ->lockForUpdate()->findOrFail($data['periodo']);
            if (ClassYearClosure::query()->whereKey($class->id)->whereNotNull('closed_at')->exists()) {
                throw ValidationException::withMessages(['periodo' => 'Ano letivo encerrado. Solicite reabertura à gestão municipal.']);
            }
            $component = CurricularComponent::query()->where('active', true)->findOrFail($data['componente']);

            if ($override !== ($period->closed_at !== null)) {
                throw ValidationException::withMessages([
                    'periodo' => $override
                        ? 'Este período ainda está aberto. Use o lançamento normal.'
                        : 'O período foi fechado. A correção exige permissão de gestão, motivo e segundo fator recente.',
                ]);
            }

            $ids = array_keys($data['grades']);
            $enrollments = StudentEnrollment::query()
                ->whereIn('id', $ids)
                ->where('school_id', $school->id)
                ->where('school_year_id', $class->school_year_id)
                ->where('school_class_id', $class->id)
                ->where('status', 'active')
                ->whereHas('student', fn ($query) => $query->whereNull('deleted_at'))
                ->with('schoolYear')->lockForUpdate()->get()
                ->keyBy('id');
            if ($enrollments->count() !== count($ids)) {
                throw ValidationException::withMessages([
                    'grades' => 'A lista mudou ou contém matrícula de outra turma. Atualize a página.',
                ]);
            }

            $existing = GradeEntry::query()
                ->where('school_class_id', $class->id)
                ->where('academic_period_id', $period->id)
                ->where('curricular_component_id', $component->id)
                ->whereIn('student_enrollment_id', $ids)
                ->lockForUpdate()->get()->keyBy('student_enrollment_id');

            $calculation = app(AssessmentCalculation::class);
            $policies = $calculation->policies($class->school_year_id);
            $classCode = AssessmentStage::classCode($class);
            $changed = 0;
            foreach ($data['grades'] as $enrollmentId => $value) {
                $policy = $calculation->forEnrollment($policies, $classCode, $enrollments->get($enrollmentId));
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
                $isNew = $entry === null;
                $lessons = $entry?->attendance_lessons;
                $from = $entry?->attendance_from?->toDateString();
                $to = $entry?->attendance_to?->toDateString();
                if (array_key_exists('attendance_lessons', $value)) {
                    $lessons = isset($value['attendance_lessons']) && $value['attendance_lessons'] !== ''
                        ? (int) $value['attendance_lessons'] : null;
                    $from = $to = null;
                    if ($lessons !== null) {
                        $enrollment = $enrollments->get($enrollmentId);
                        $code = AssessmentStage::enrollmentCode($classCode, $enrollment);
                        $window = TranscriptAttendanceWindow::forPeriod($enrollment, $period);
                        if (! TranscriptAttendanceWindow::byComponent($code) || $window === null || $absences === null || $absences > $lessons) {
                            throw ValidationException::withMessages(['grades.'.$enrollmentId.'.attendance_lessons' => 'Informe aulas contabilizadas e faltas válidas no intervalo do vínculo, somente para frequência por componente.']);
                        }
                        [$from, $to] = $window;
                        if (($value['attendance_from'] ?? null) !== $from || ($value['attendance_to'] ?? null) !== $to) {
                            throw ValidationException::withMessages(['grades.'.$enrollmentId.'.attendance_lessons' => 'O intervalo da matrícula mudou. Atualize a página e confira a contagem.']);
                        }
                    }
                }
                if ($lessons !== null && ($absences === null || $absences > $lessons)) {
                    throw ValidationException::withMessages(['grades.'.$enrollmentId.'.absences' => 'Faltas não podem exceder aulas contabilizadas; não deixe faltas em branco quando informar aulas.']);
                }
                $old = $entry === null ? ['grade' => null, 'absences' => null] : [
                    'grade' => $entry->grade, 'absences' => $entry->absences,
                ];

                if ($old['grade'] === $grade && $old['absences'] === $absences
                    && $entry?->attendance_lessons === $lessons
                    && $entry?->attendance_from?->toDateString() === $from
                    && $entry?->attendance_to?->toDateString() === $to) {
                    continue;
                }
                if ($entry === null && $grade === null && $absences === null && $lessons === null) {
                    continue;
                }

                $frequencyChanged = $entry?->attendance_lessons !== $lessons
                    || $entry?->attendance_from?->toDateString() !== $from || $entry?->attendance_to?->toDateString() !== $to;
                $fields = [
                    'grade' => $grade, 'absences' => $absences,
                    'attendance_lessons' => $lessons, 'attendance_from' => $from, 'attendance_to' => $to,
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
                        'component_frequency_changed' => $frequencyChanged,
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
            : $changed.' registro(s) atualizado(s) com auditoria.');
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
