<?php

namespace App\Http\Controllers;

use App\Academics\GradeAccess;
use App\Academics\Literacy;
use App\Academics\RenewalStage;
use App\Academics\SchoolYearWriteGuard;
use App\Academics\YearEndResults;
use App\Audit\AuditTrail;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentFinalResult;
use App\Support\Plural;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ClassYearEndController extends Controller
{
    private const OPTIONS = ['aprovado', 'retido', 'cursando'];

    public function index(
        Request $request, string $municipio, string $escola, string $turma,
        GradeAccess $access, YearEndResults $results,
    ): Response {
        [$municipality, $school, $class] = $this->classFor($request, $escola, $turma, $access);
        abort_unless($access->isManagement($request->user(), $municipality, $school), 403);

        $data = $results->forClass($class);

        return response()->view('academics.year-end', [
            'municipality' => $municipality, 'school' => $school, 'class' => $class,
            'data' => $data, 'canConfirm' => $this->canConfirm($request, $municipality->id, $school->id),
            'canReopen' => $access->isMunicipalManager($request->user(), $municipality),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function minutes(
        Request $request, string $municipio, string $escola, string $turma,
        GradeAccess $access, YearEndResults $results,
    ): Response {
        [$municipality, $school, $class] = $this->classFor($request, $escola, $turma, $access);
        $canManage = $access->isManagement($request->user(), $municipality, $school);
        $canTeacherRead = $access->isAssignedTeacher($request->user(), $municipality, $school, $class);
        abort_unless($canManage || $canTeacherRead, 403);

        $data = $results->forClass($class);

        return response()->view('academics.final-minutes', compact('municipality', 'school', 'class', 'data'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function confirm(
        Request $request, string $municipio, string $escola, string $turma,
        GradeAccess $access, YearEndResults $results,
    ): RedirectResponse {
        [$municipality, $school, $class] = $this->classFor($request, $escola, $turma, $access);
        abort_unless($this->canConfirm($request, $municipality->id, $school->id), 403);

        $data = $request->validate([
            'school_year_id' => ['sometimes', 'required', 'uuid'],
            'all' => ['nullable', 'boolean'],
            'enrollment' => ['required_unless:all,1', 'nullable', 'uuid'],
            'result' => ['required_unless:all,1', 'nullable', Rule::in(RenewalStage::isInfant($class) ? ['aprovado', 'cursando'] : (Literacy::grade($class) === null ? self::OPTIONS : [...self::OPTIONS, 'acompanhado']))],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $all = (string) ($data['all'] ?? '') === '1';
        $reason = trim((string) ($data['reason'] ?? ''));

        $changed = DB::connection('tenant')->transaction(function () use ($request, $class, $results, $all, $data, $reason): int {
            $lockedClass = SchoolClass::query()->lockForUpdate()->findOrFail($class->id);
            app(SchoolYearWriteGuard::class)->assertSubmittedYear($data['school_year_id'] ?? null, $lockedClass->school_year_id);
            $class = $lockedClass;
            app(SchoolYearWriteGuard::class)->lock($class->school_year_id, field: 'result');
            $closure = ClassYearClosure::query()->lockForUpdate()->findOrFail($class->id);
            if ($closure->closed_at !== null) {
                throw ValidationException::withMessages(['result' => 'O ano letivo da turma está fechado. Somente a gestão municipal pode reabrir.']);
            }

            // A sugestão é refeita dentro da transação. Nunca confiar no valor
            // enviado pelo navegador como se fosse decisão já aprovada.
            $calculated = $results->forClass($class);
            // Auditoria de 02/01/2027 (AU-045): sem todos os períodos fechados não
            // há informação acadêmica suficiente para confirmar resultado final.
            // Auditoria de 02/01/2027 (AU-045): antes de o ano letivo começar não há
            // informação acadêmica para confirmar resultado final.
            $firstStart = AcademicPeriod::query()->where('school_year_id', $class->school_year_id)->min('starts_on');
            if (! $calculated['allPeriodsClosed'] && ($firstStart === null || today()->lt(Carbon::parse($firstStart)))) {
                throw ValidationException::withMessages(['result' => $firstStart === null
                    ? 'Cadastre os períodos avaliativos do ano antes de confirmar resultados finais.'
                    : 'Os resultados finais só podem ser confirmados depois do início das aulas, em '.Carbon::parse($firstStart)->format('d/m/Y').'.']);
            }
            $entries = $calculated['records']->filter(fn (array $row): bool => $row['enrollment']->status === 'active');
            if (! $all) {
                $entries = $entries->filter(fn (array $row): bool => $row['enrollment']->id === $data['enrollment']);
                if ($entries->isEmpty()) {
                    throw ValidationException::withMessages(['enrollment' => 'Matrícula não ativa ou não pertencente a esta turma.']);
                }
            }

            $changed = 0;
            foreach ($entries as $row) {
                $existing = StudentFinalResult::query()
                    ->where('student_enrollment_id', $row['enrollment']->id)
                    ->lockForUpdate()->first();
                if ($all && $existing !== null) {
                    // "Todas" confirma somente pendentes; jamais substitui uma
                    // decisão individual da direção ou da secretaria.
                    continue;
                }

                if ($existing !== null && $existing->school_class_id !== $class->id) {
                    throw ValidationException::withMessages(['result' => 'Existe decisão confirmada em turma anterior. Preserve a decisão e encaminhe para revisão da gestão.']);
                }

                $suggestion = $row['suggestion'];
                $decision = $all ? $suggestion : $data['result'];
                if ($row['infant'] && ! in_array($decision, ['aprovado', 'cursando'], true)) {
                    throw ValidationException::withMessages(['result' => 'Na educação infantil não há retenção nem avaliação com finalidade de promoção.']);
                }
                // Reenviar a decisão já confirmada não a reclassifica após uma mudança de política.
                if ($existing !== null && ! $row['needsReview'] && $existing->result === $decision && $existing->suggested_result !== $suggestion) {
                    continue;
                }
                if ($decision === 'acompanhado' && ! $calculated['noRetention'] && $existing?->result !== 'acompanhado') {
                    throw ValidationException::withMessages(['result' => 'A aprovação com acompanhamento está disponível para o ciclo sem retenção.']);
                }
                $override = $decision !== $suggestion ? $reason : null;
                if ($override !== null && mb_strlen($override) < 10) {
                    throw ValidationException::withMessages([
                        'reason' => 'Quando o resultado difere da sugestão, justifique em pelo menos 10 caracteres.',
                    ]);
                }

                $before = $existing?->only(['id', 'student_enrollment_id', 'suggested_result', 'result', 'override_reason', 'confirmed_by', 'confirmed_at', 'assessment_policy_id', 'assessment_input_hash', 'assessment_needs_review']);
                $values = [
                    'suggested_result' => $suggestion, 'result' => $decision,
                    'override_reason' => $override,
                    'confirmed_by' => $request->user()->id, 'confirmed_at' => now(),
                    'assessment_policy_id' => $row['policy_id'],
                    'assessment_input_hash' => $row['input_hash'],
                    'assessment_needs_review' => false,
                ];

                if ($existing === null) {
                    $record = StudentFinalResult::query()->create([
                        'id' => (string) Str::uuid(), 'school_class_id' => $class->id,
                        'student_enrollment_id' => $row['enrollment']->id,
                        ...$values,
                    ]);
                } else {
                    if ($existing->suggested_result === $suggestion && $existing->result === $decision
                        && $existing->override_reason === $override && ! $row['needsReview']) {
                        continue;
                    }
                    $existing->forceFill($values)->save();
                    $record = $existing;
                }
                app(AuditTrail::class)->record('tenant',
                    $before === null ? 'academic.final_result.confirmed' : 'academic.final_result.corrected',
                    StudentFinalResult::class, $record->id,
                    $before, $record->only(['id', 'student_enrollment_id', 'suggested_result', 'result', 'override_reason', 'confirmed_by', 'confirmed_at', 'assessment_policy_id', 'assessment_input_hash', 'assessment_needs_review']));
                $changed++;
            }

            return $changed;
        });

        return redirect()->route('school.classes.year-end.index', $this->routeParams($municipality->slug, $school->id, $class->id))
            ->with('status', $changed === 0 ? 'Nenhum resultado pendente ou alterado.' : Plural::de($changed, 'resultado confirmado', 'resultados confirmados').' pela gestão da escola.');
    }

    public function close(
        Request $request, string $municipio, string $escola, string $turma,
        GradeAccess $access, YearEndResults $results,
    ): RedirectResponse {
        [$municipality, $school, $class] = $this->classFor($request, $escola, $turma, $access);
        abort_unless($this->canConfirm($request, $municipality->id, $school->id), 403);
        $payload = $request->validate([
            'school_year_id' => ['sometimes', 'required', 'uuid'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        DB::connection('tenant')->transaction(function () use ($request, $class, $results, $payload): void {
            $lockedClass = SchoolClass::query()->lockForUpdate()->findOrFail($class->id);
            app(SchoolYearWriteGuard::class)->assertSubmittedYear($payload['school_year_id'] ?? null, $lockedClass->school_year_id);
            $class = $lockedClass;
            app(SchoolYearWriteGuard::class)->lock($class->school_year_id, field: 'reason');
            $closure = ClassYearClosure::query()->lockForUpdate()->findOrFail($class->id);
            if ($closure->closed_at !== null) {
                throw ValidationException::withMessages(['reason' => 'Esta turma já está fechada.']);
            }
            $data = $results->forClass($class);
            if (! $data['allPeriodsClosed']) {
                throw ValidationException::withMessages(['reason' => 'Feche todos os quatro bimestres ou três trimestres antes de encerrar a turma.']);
            }
            if ($data['records']->contains(fn (array $row): bool => $row['enrollment']->status === 'active' && $row['needsReview'])) {
                throw ValidationException::withMessages(['reason' => 'Revise individualmente os resultados após alterações de notas, recuperação ou política de avaliação.']);
            }
            $activeIds = $data['records']->filter(fn (array $row): bool => $row['enrollment']->status === 'active')
                ->pluck('enrollment.id');
            if ($activeIds->isEmpty()) {
                throw ValidationException::withMessages(['reason' => 'Não há matrículas ativas para confirmar nesta turma.']);
            }
            $confirmed = StudentFinalResult::query()->where('school_class_id', $class->id)
                ->whereIn('student_enrollment_id', $activeIds)->count();
            if ($confirmed !== $activeIds->count()) {
                throw ValidationException::withMessages(['reason' => 'Confirme manualmente o resultado de cada matrícula ativa antes de fechar a turma.']);
            }

            $closure->forceFill([
                'closed_at' => now(), 'closed_by' => $request->user()->id,
                'close_reason' => trim($payload['reason']),
            ])->save();
            app(AuditTrail::class)->record('tenant', 'academic.year.closed', ClassYearClosure::class, $class->id,
                ['closed_at' => null], $closure->only(['school_class_id', 'closed_at', 'closed_by', 'close_reason']));
        });

        return redirect()->route('school.classes.year-end.index', $this->routeParams($municipality->slug, $school->id, $class->id))
            ->with('status', 'Ano letivo da turma fechado. Notas e resultados protegidos contra alterações.');
    }

    public function reopen(
        Request $request, string $municipio, string $escola, string $turma,
        GradeAccess $access,
    ): RedirectResponse {
        [$municipality, $school, $class] = $this->classFor($request, $escola, $turma, $access);
        abort_unless($access->isMunicipalManager($request->user(), $municipality), 403);
        $data = $request->validate([
            'school_year_id' => ['sometimes', 'required', 'uuid'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        DB::connection('tenant')->transaction(function () use ($request, $class, $data): void {
            $lockedClass = SchoolClass::query()->lockForUpdate()->findOrFail($class->id);
            app(SchoolYearWriteGuard::class)->assertSubmittedYear($data['school_year_id'] ?? null, $lockedClass->school_year_id);
            $closure = ClassYearClosure::query()->lockForUpdate()->findOrFail($class->id);
            if ($closure->closed_at === null) {
                throw ValidationException::withMessages(['reason' => 'Este ano letivo ainda não está fechado.']);
            }
            $before = $closure->only(['school_class_id', 'closed_at', 'closed_by', 'close_reason']);
            $closure->forceFill([
                'closed_at' => null, 'closed_by' => null, 'close_reason' => null,
                'reopened_at' => now(), 'reopened_by' => $request->user()->id,
                'reopen_reason' => trim($data['reason']),
            ])->save();
            app(AuditTrail::class)->record('tenant', 'academic.year.reopened', ClassYearClosure::class, $class->id,
                $before, $closure->only(['school_class_id', 'closed_at', 'reopened_at', 'reopened_by', 'reopen_reason']));
        });

        return redirect()->route('school.classes.year-end.index', $this->routeParams($municipality->slug, $school->id, $class->id))
            ->with('status', 'Turma reaberta pela gestão municipal, com motivo e auditoria.');
    }

    private function classFor(Request $request, string $schoolId, string $classId, GradeAccess $access): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($schoolId);
        Gate::authorize('view', [$school, $municipality]);
        $class = SchoolClass::query()->where('school_id', $school->id)->where('status', 'active')
            ->with('schoolYear')->findOrFail($classId);
        abort_unless($access->supportsAssessment($class) || RenewalStage::isInfant($class) || (RenewalStage::isMulti($class) && RenewalStage::supported($class)), 404);

        return [$municipality, $school, $class];
    }

    private function canConfirm(Request $request, string $municipalityId, string $schoolId): bool
    {
        if ($request->user()?->status !== 'active') {
            return false;
        }

        // Gestão municipal não confirma resultados de crianças. Somente os
        // vínculos escolares locais podem tomar a decisão pedagógica.
        return DB::connection('platform')->table('memberships as m')
            ->join('school_scopes as scope', 'scope.membership_id', '=', 'm.id')
            ->where('m.user_id', $request->user()->id)
            ->where('m.municipality_id', $municipalityId)
            ->where('m.status', 'active')
            ->whereIn('m.role', ['school_secretary', 'school_director'])
            ->where('scope.school_id', $schoolId)->exists();
    }

    private function routeParams(string $municipality, string $school, string $class): array
    {
        return ['municipio' => $municipality, 'escola' => $school, 'turma' => $class];
    }
}
