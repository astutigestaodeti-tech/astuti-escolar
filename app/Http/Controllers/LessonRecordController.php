<?php

namespace App\Http\Controllers;

use App\Academics\GradeAccess;
use App\Academics\LessonAccess;
use App\Academics\LessonConfirmations;
use App\Academics\LessonDiary;
use App\Academics\LessonTeachers;
use App\Academics\SchoolYearWriteGuard;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\LessonConfirmation;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Security\TwoFactorSession;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LessonRecordController extends Controller
{
    public function store(Request $request, string $municipio, string $escola, string $turma, LessonAccess $access, LessonDiary $diary): RedirectResponse
    {
        [$municipality, $school, $class, $permissions] = $this->context($request, $escola, $turma, $access);
        abort_unless($permissions['write'], 403);

        $validator = Validator::make($request->all(), [
            'school_year_id' => ['sometimes', 'required', 'uuid'],
            'data' => ['required', 'date_format:Y-m-d'],
            'componente' => ['nullable', 'uuid'],
            'conteudo' => ['nullable', 'string', 'max:1000'],
            'atividade' => ['nullable', 'string', 'max:500'],
            'bncc' => ['nullable', 'string', 'max:300'],
            'versao' => ['required', 'integer', 'min:0', 'max:2147483646'],
            'motivo' => ['nullable', 'string', 'max:500'],
            'operation_id' => ['prohibited'],
            'aulas_dadas' => ['nullable', 'integer', 'between:0,24'],
            'aulas_nao_dadas' => ['nullable', 'integer', 'between:0,24'],
            'motivo_nao_dadas' => ['nullable', Rule::in(array_keys(LessonConfirmation::REASONS))],
            'reposicao_data' => ['nullable', 'date_format:Y-m-d'],
            'docente_atribuicao' => ['nullable', 'uuid'],
            'confirmation_version' => ['nullable', 'integer', 'min:0', 'max:2147483646'],
            'confirmation_operation_id' => ['nullable', 'uuid'],
            'conferir_aulas' => ['nullable', 'boolean'],
        ]);
        // Não guardar textos livres do diário na sessão ao retornar erros.
        if ($validator->fails()) {
            return redirect()->route('school.classes.attendance.index', [
                'municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id,
            ])->withErrors($validator, 'lesson');
        }
        $data = $validator->validated();
        $date = Carbon::parse($data['data'])->startOfDay();
        $component = $data['componente'] ?? null;
        $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id,
            'data' => $date->lte(today()) ? $date->toDateString() : today()->toDateString(),
            'componente_aula' => $component ?? 'polivalente'];
        $return = fn () => redirect()->route('school.classes.attendance.index', $params);
        if (! $diary->dateAllowed($class, $date)) {
            return $return()->withErrors(['data' => 'Escolha uma data dentro do ano letivo, até hoje.'], 'lesson');
        }
        abort_unless($access->forClass($request->user(), $municipality, $school, $class, $date)['write'], 403);
        $codes = preg_split('/[\s,;]+/u', trim($data['bncc'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        if ($codes === false || count($codes) > 10 || collect($codes)->contains(fn ($code) => preg_match(LessonDiary::BNCC_FORMAT, $code) !== 1)) {
            return $return()->withErrors(['bncc' => 'Informe até 10 códigos BNCC no formato oficial, separados por espaço, vírgula ou ponto e vírgula.'], 'lesson');
        }
        $data['bncc_codes'] = array_values(array_unique($codes));

        try {
            DB::connection('tenant')->transaction(function () use ($request, $municipality, $school, $class, $access, $diary, $date, $component, $data): void {
                $lockedClass = SchoolClass::query()->where('school_id', $school->id)->where('status', 'active')->lockForUpdate()->findOrFail($class->id);
                app(SchoolYearWriteGuard::class)->assertSubmittedYear($data['school_year_id'] ?? null, $lockedClass->school_year_id);
                $class = $lockedClass;
                $permissions = $access->forClass($request->user(), $municipality, $school, $class, $date);
                abort_unless($permissions['write'], 403);
                $confirmations = app(LessonConfirmations::class);
                $recent = app(TwoFactorSession::class)->isRecentlyVerified($request, $request->user());
                if ($confirmations->applies($class, $component)) {
                    abort_if(app(GradeAccess::class)->isMunicipalManager($request->user(), $municipality), 403);
                    if (! CurricularComponent::query()->whereKey($component)->where('active', true)->exists()
                        && ! $diary->day($class, $date)->contains('curricular_component_id', $component)
                        && $confirmations->current($class, $date, $component) === null) {
                        throw ValidationException::withMessages(['componente' => 'Selecione um componente válido.']);
                    }
                    $confirmations->save($class, $date, $component, $data, $request->user(), $permissions['director'], $recent);
                } else {
                    if (collect(['aulas_dadas', 'aulas_nao_dadas', 'motivo_nao_dadas', 'reposicao_data', 'docente_atribuicao', 'confirmation_version', 'confirmation_operation_id', 'conferir_aulas'])->contains(fn ($field): bool => isset($data[$field]))) {
                        throw ValidationException::withMessages(['componente' => 'Turmas polivalentes usam a unidade diária.']);
                    }
                    if (! filled($data['conteudo'] ?? null)) {
                        throw ValidationException::withMessages(['conteudo' => 'Informe o conteúdo da aula.']);
                    }
                    $diary->save($class, $date, $component, $data, $request->user()->id, $permissions['director'], $recent);
                }
            });
        } catch (ValidationException $exception) {
            return $return()->withErrors($exception->errors(), 'lesson');
        } catch (QueryException $exception) {
            if ($exception->getCode() !== '23505') {
                throw $exception;
            }

            return $return()->withErrors(['confirmation_operation_id' => 'O registro mudou ou esta operação já foi utilizada. Reabra o formulário.'], 'lesson');
        }

        return $return()->with('lesson_status', app(LessonConfirmations::class)->applies($class, $component) ? 'Registro da aula salvo.' : 'Conteúdo da aula salvo.');
    }

    public function report(Request $request, string $municipio, string $escola, string $turma, LessonAccess $access, LessonDiary $diary, LessonTeachers $teachers): Response
    {
        [$municipality, $school, $class] = $this->context($request, $escola, $turma, $access);
        $input = $request->validate([
            'periodo' => ['nullable', 'uuid'],
            'componente' => ['nullable', 'string', 'max:36'],
            'professor' => ['nullable', 'uuid'],
        ]);
        $periods = AcademicPeriod::query()->where('school_year_id', $class->school_year_id)->orderBy('number')->get();
        $period = isset($input['periodo']) ? $periods->firstWhere('id', $input['periodo'])
            : ($periods->first(fn ($p) => today()->betweenIncluded($p->starts_on, $p->ends_on)) ?? $periods->first());
        abort_if(isset($input['periodo']) && $period === null, 404);
        $records = $period === null ? collect() : $diary->report($class, $period);
        $assignments = $period === null ? collect()
            : $teachers->forClass($class, $period->starts_on->toDateString(), $period->ends_on->toDateString());
        $records = $records->map(function ($record) use ($teachers, $assignments) {
            $assignment = $teachers->assignmentFor($assignments, $record->curricular_component_id, $record->lesson_date);
            $record->setAttribute('teacher_id', $assignment?->staff_member_id);
            $record->setAttribute('teacher_name', $assignment?->staffMember?->full_name);

            return $record;
        });
        $components = $records->map(fn ($record): array => [
            'id' => $record->curricular_component_id ?? 'polivalente',
            'name' => $record->component?->name ?? 'Polivalente (sem componente)',
        ])->unique('id')->sortBy('name')->values();
        $teacherOptions = $assignments->map(fn ($item): array => ['id' => $item->staff_member_id, 'name' => $item->staffMember?->full_name ?? 'Servidor removido'])
            ->unique('id')->sortBy('name')->values();
        $component = $input['componente'] ?? null;
        $teacher = $input['professor'] ?? null;
        // Filtro que não existe neste período (troca de período com filtro marcado) vale como "Todos".
        $component = $components->contains('id', $component) ? $component : null;
        $teacher = $teacherOptions->contains('id', $teacher) ? $teacher : null;
        $filters = array_filter([
            'Componente' => $component === null ? null : $components->firstWhere('id', $component)['name'],
            'Professor(a)' => $teacher === null ? null : $teacherOptions->firstWhere('id', $teacher)['name'],
        ]);
        $records = $records
            ->when($component !== null, fn ($items) => $items->filter(fn ($record): bool => ($record->curricular_component_id ?? 'polivalente') === $component))
            ->when($teacher !== null, fn ($items) => $items->filter(fn ($record): bool => $record->teacher_id === $teacher))
            ->values();

        return response()->view('classes.lesson-report', compact(
            'municipality', 'school', 'class', 'periods', 'period', 'records', 'components', 'teacherOptions', 'component', 'teacher', 'filters',
        ))->header('Cache-Control', 'private, no-store');
    }

    private function context(Request $request, string $schoolId, string $classId, LessonAccess $access): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($schoolId);
        $class = SchoolClass::query()->where('school_id', $school->id)->where('status', 'active')->with('schoolYear')->findOrFail($classId);
        $permissions = $access->forClass($request->user(), $municipality, $school, $class);
        abort_unless($permissions['view'], 403);

        return [$municipality, $school, $class, $permissions];
    }
}
