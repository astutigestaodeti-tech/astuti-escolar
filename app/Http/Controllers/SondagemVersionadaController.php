<?php

namespace App\Http\Controllers;

use App\Academics\EnrollmentAllocationHistory;
use App\Academics\GradeAccess;
use App\Academics\Literacy;
use App\Academics\PedagogicalAccess;
use App\Alfabetizacao\ObservacaoAlfabetizacaoService;
use App\Alfabetizacao\RubricaAlfabetizacaoService;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SondagemVersionadaController extends Controller
{
    private const REASONS = [
        1 => 'Correção de lançamento',
        2 => 'Correção da data informada',
        3 => 'Revisão pedagógica da classificação',
        4 => 'Correção de domínio registrado indevidamente',
    ];

    private const REFUSALS = [
        'bimestre_fechado' => 'Bimestre fechado: somente revisão pela direção ou coordenação.',
        'observacao_divergente_exige_revisao' => 'Já existe uma observação nessa data. Utilize a revisão individual.',
        'data_observacao_conflitante' => 'A data já pertence a outra observação. Confira o histórico.',
        'motivo_revisao_invalido' => 'Selecione um motivo de revisão válido.',
        'revisao_nao_pode_alterar_turma' => 'A revisão não pode mudar a turma da observação.',
        'versao_observacao_desatualizada' => 'A observação já foi revisada. Refaça a consulta.',
        'revisao_sem_alteracao' => 'Informe pelo menos uma alteração para revisar.',
        'limite_revisoes_observacao' => 'O limite de revisões foi atingido.',
        'escopo_alterado_refaca_consulta' => 'O vínculo foi alterado. Refaça a consulta.',
        'alocacao_curricular_nao_comprovada' => 'Não foi comprovada alocação elegível na turma e na data informadas.',
        'data_observacao_futura' => 'A data da observação não pode ser futura.',
        'data_fora_da_vigencia' => 'A data deve estar na vigência do vínculo, do ano letivo e do bimestre.',
        'turma_ou_escola_indisponivel' => 'A turma ou a escola não está disponível para lançamento.',
        'rubrica_nao_publicada' => 'A rubrica selecionada não está publicada.',
        'nivel_rubrica_invalido' => 'Selecione os níveis da versão correta da rubrica.',
        'data_invalida' => 'Informe uma data de observação válida.',
    ];

    public function show(Request $request, string $municipio, string $escola, string $turma): Response|RedirectResponse
    {
        $this->scope($request, $escola, $turma);
        abort_unless(array_diff(array_keys($request->query()), ['bimestre']) === [], 422);
        $validator = Validator::make($request->query(), ['bimestre' => ['sometimes', 'integer', 'between:1,4']]);
        abort_if($validator->fails(), 422);
        if (null !== ($challenge = $this->challenge($request))) {
            return $challenge;
        }
        $term = (int) ($validator->validated()['bimestre'] ?? 1);
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $request, $escola, $turma, $term): Response {
            $this->lockRubric($db);
            [$municipality, $actor, $school, $class, $management] = $this->scope($request, $escola, $turma, true);
            $rubric = $this->latestRubric($db);
            abort_if($rubric === null, 404);
            $period = $this->period($db, $class, $term);
            $today = today('America/Sao_Paulo')->toDateString();
            $roster = $this->roster($db, $school, $class, $today);
            $entries = $db->query()->fromSub($roster->select(['e.id', 'e.student_id']), 'eligible')
                ->join('students as student', 'student.id', '=', 'eligible.student_id')
                ->orderBy('student.full_name')->orderBy('eligible.id')->get(['eligible.id', 'student.full_name']);
            $observations = $period === null ? collect() : $this->observations($db, $school, $class, $period->id)
                ->whereIn('o.enrollment_id', $entries->pluck('id'))
                ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from(ObservacaoAlfabetizacaoService::TABLE.' as successor')
                    ->whereColumn('successor.previous_version_id', 'o.id'))
                ->orderBy('o.observed_on', 'desc')->orderBy('o.id')
                ->get(['o.id', 'o.enrollment_id', 'o.observed_on', 'o.revision', 'o.rubric_version_id', 'o.writing_level_code', 'o.reading_level_code', 'r.version'])
                ->filter(fn (object $row): bool => $management || app(GradeAccess::class)->isAssignedTeacher(
                    $actor, $municipality, $school, $class, Carbon::parse($row->observed_on, 'America/Sao_Paulo'),
                ))->groupBy('enrollment_id');
            $rubricIds = $observations->flatten(1)->pluck('rubric_version_id')->push($rubric->id)->unique()->values();
            $levels = $db->table(RubricaAlfabetizacaoService::LEVELS)->whereIn('rubric_version_id', $rubricIds)
                ->orderBy('domain_code')->orderBy('level_code')->get(['rubric_version_id', 'domain_code', 'level_code', 'label', 'description'])
                ->groupBy('rubric_version_id')->map(fn (Collection $items): Collection => $items->groupBy('domain_code')
                    ->map(fn (Collection $domain): Collection => $domain->keyBy('level_code')));
            $legacy = $db->table('literacy_assessments')->where('school_class_id', $class->id)
                ->whereIn('student_enrollment_id', $entries->pluck('id'))->where('term', $term)
                ->get(['student_enrollment_id', 'writing', 'reading'])->keyBy('student_enrollment_id');
            $closed = $class->schoolYear->status !== 'active' || $db->table('class_year_closures')
                ->where('school_class_id', $class->id)->whereNotNull('closed_at')->exists();
            $periodClosed = $period !== null && $period->closed_at !== null;
            $min = $period === null ? null : max($period->starts_on, $class->schoolYear->start_date?->toDateString() ?? $period->starts_on);
            $max = $period === null ? null : min($period->ends_on, $today, $class->schoolYear->end_date?->toDateString() ?? $period->ends_on);
            $canRegister = ! $closed && ! $periodClosed && $period !== null && $min <= $max;
            $canRevise = ! $closed && $period !== null && (! $periodClosed || $management) && $min <= $max;
            $response = response()->view('literacy.classroom-versioned', compact(
                'municipality', 'school', 'class', 'term', 'entries', 'rubric', 'levels', 'observations',
                'legacy', 'closed', 'periodClosed', 'canRegister', 'canRevise', 'min', 'max',
            ) + ['reasons' => self::REASONS, 'ocultarVoltar' => true]);
            // Revalidar perfil, tenant, 2FA e lista elegível antes de entregar.
            [$current, $freshActor, , , $stillManagement] = $this->scope($request, $escola, $turma, true);
            abort_unless($current->id === $municipality->id && $current->db_key === $municipality->db_key
                && $freshActor->id === $actor->id && $management === $stillManagement
                && $today === today('America/Sao_Paulo')->toDateString()
                && $this->roster($db, $school, $class, $today)->pluck('e.id')->sort()->values()->all() === $entries->pluck('id')->sort()->values()->all(), 403);

            return $response->header('Cache-Control', 'private, no-store, max-age=0')->header('Referrer-Policy', 'no-referrer');
        });
    }

    public function store(Request $request, string $municipio, string $escola, string $turma, ObservacaoAlfabetizacaoService $service): RedirectResponse
    {
        $this->scope($request, $escola, $turma);
        abort_unless($request->query() === [], 422);
        if (null !== ($challenge = $this->challenge($request))) {
            return $challenge;
        }
        $term = $this->term($request);
        $validator = Validator::make($request->only(['bimestre', 'rubrica', 'observado_em', 'sondagem']), [
            'bimestre' => ['required', 'integer', 'between:1,4'],
            'rubrica' => ['required', 'uuid'],
            'observado_em' => ['required', 'date_format:Y-m-d'],
            'sondagem' => ['required', 'array', 'max:80'],
            'sondagem.*' => ['required', 'array:escrita,leitura'],
            'sondagem.*.escrita' => ['nullable', 'integer', 'between:0,32767'],
            'sondagem.*.leitura' => ['nullable', 'integer', 'between:0,32767'],
        ]);
        if ($validator->fails()) {
            return $this->refused($municipio, $escola, $turma, $term, 'Confira o bimestre, a data da observação e os níveis selecionados.');
        }
        $data = $validator->validated();
        $items = [];
        foreach ($data['sondagem'] as $id => $row) {
            $writing = $row['escrita'] ?? null;
            $reading = $row['leitura'] ?? null;
            if ($writing === null && $reading === null) {
                continue;
            }
            if (! Str::isUuid((string) $id) || $writing === null || $reading === null || isset($items[strtolower($id)])) {
                return $this->refused($municipio, $escola, $turma, $term, 'Informe os dois níveis de cada aluno ou deixe ambos em branco.');
            }
            $items[strtolower($id)] = [(int) $writing, (int) $reading];
        }
        if ($items === []) {
            return $this->refused($municipio, $escola, $turma, $term, 'Informe a observação de pelo menos um aluno.');
        }
        $db = DB::connection('tenant');
        try {
            $db->transaction(function () use ($db, $request, $escola, $turma, $term, $data, $items, $service): void {
                $this->lockRubric($db);
                [$municipality, $actor, $school, $class, $management] = $this->scope($request, $escola, $turma, true);
                $rubric = $this->latestRubric($db);
                if ($rubric === null || $rubric->id !== strtolower($data['rubrica'])) {
                    throw ValidationException::withMessages(['sondagem' => 'A rubrica vigente mudou. Reabra a sondagem e selecione os níveis novamente.']);
                }
                $date = $data['observado_em'];
                if ($date > today('America/Sao_Paulo')->toDateString()) {
                    throw ValidationException::withMessages(['sondagem' => self::REFUSALS['data_observacao_futura']]);
                }
                // A ordem global do lote é ano, todas as pessoas (UUID),
                // todos os vínculos (UUID), período. Não adquirir período
                // antes de todos os vínculos: cada chamada do serviço
                // reutiliza essas travas na mesma transação.
                $this->lockRoster($db, $school, $class, array_keys($items), $date);
                $period = $this->period($db, $class, $term);
                if ($period === null || $date < $period->starts_on || $date > $period->ends_on) {
                    throw ValidationException::withMessages(['sondagem' => self::REFUSALS['data_fora_da_vigencia']]);
                }
                abort_unless($management || app(GradeAccess::class)->isAssignedTeacher($actor, $municipality, $school, $class, Carbon::parse($date, 'America/Sao_Paulo')), 403);
                ksort($items);
                foreach ($items as $entry => [$writing, $reading]) {
                    $this->scope($request, $escola, $turma, true);
                    $service->registrar($request, $entry, $period->id, $rubric->id, $date, $writing, $reading);
                }
                $this->scope($request, $escola, $turma, true);
            }, 3);
        } catch (ValidationException $exception) {
            return $this->serviceRefusal($municipio, $escola, $turma, $term, $exception);
        }

        return $this->destination($municipio, $escola, $turma, $term)->with('status', 'Observações registradas ou já existentes, sem duplicação.');
    }

    public function revise(Request $request, string $municipio, string $escola, string $turma, string $versao, ObservacaoAlfabetizacaoService $service): RedirectResponse
    {
        $this->scope($request, $escola, $turma);
        abort_unless($request->query() === [], 422);
        if (null !== ($challenge = $this->challenge($request))) {
            return $challenge;
        }
        $term = $this->term($request);
        $validator = Validator::make($request->only(['bimestre', 'motivo', 'observado_em', 'escrita', 'leitura']), [
            'bimestre' => ['required', 'integer', 'between:1,4'],
            'motivo' => ['required', 'integer', 'in:1,2,3,4'],
            'observado_em' => ['required', 'date_format:Y-m-d'],
            'escrita' => ['required', 'integer', 'between:0,32767'],
            'leitura' => ['required', 'integer', 'between:0,32767'],
        ]);
        if ($validator->fails()) {
            return $this->refused($municipio, $escola, $turma, $term, 'Confira a data, os níveis e o motivo codificado da revisão.');
        }
        $data = $validator->validated();
        $db = DB::connection('tenant');
        try {
            $db->transaction(function () use ($db, $request, $escola, $turma, $versao, $term, $data, $service): void {
                $this->lockRubric($db);
                [, , $school, $class] = $this->scope($request, $escola, $turma, true);
                $period = $this->period($db, $class, $term);
                abort_if($period === null, 404);
                $row = $this->observations($db, $school, $class, $period->id)->where('o.id', $versao)
                    ->first(['o.enrollment_id', 'o.observed_on']);
                abort_if($row === null, 404);
                $this->lockRoster($db, $school, $class, [$row->enrollment_id], $data['observado_em']);
                $service->revisar($request, $versao, (int) $data['motivo'], $data['observado_em'], (int) $data['escrita'], (int) $data['leitura']);
                $this->scope($request, $escola, $turma, true);
            }, 3);
        } catch (ValidationException $exception) {
            return $this->serviceRefusal($municipio, $escola, $turma, $term, $exception);
        }

        return $this->destination($municipio, $escola, $turma, $term)->with('status', 'Revisão registrada. A versão anterior foi preservada.');
    }

    private function scope(Request $request, string $escola, string $turma, bool $recent = false): array
    {
        $context = app(TenantContext::class)->current();
        $municipality = $context?->fresh();
        $actor = $request->user()?->fresh();
        abort_unless($municipality instanceof Municipality && $municipality->status === 'active' && $municipality->db_key === $context->db_key
            && $request->attributes->get('astuti.municipality')?->id === $municipality->id && $actor instanceof User
            && (! $recent || app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor)), 403);
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        $class = SchoolClass::query()->where('school_id', $school->id)->where('status', 'active')->with('schoolYear')->findOrFail($turma);
        $management = app(PedagogicalAccess::class)->directs($actor, $municipality, $school);
        abort_unless($management || app(GradeAccess::class)->isAssignedTeacher($actor, $municipality, $school, $class), 403);
        // A rota existente continua disponível às turmas tradicionais.
        // Turmas multietapa só entram com etapa individual comprovada.
        abort_unless(Literacy::grade($class) !== null || $this->roster(DB::connection('tenant'), $school, $class, today('America/Sao_Paulo')->toDateString())->exists(), 404);

        return [$municipality, $actor, $school, $class, $management];
    }

    private function challenge(Request $request): ?RedirectResponse
    {
        $actor = $request->user()?->fresh();
        $twoFactor = app(TwoFactorSession::class);
        if ($actor instanceof User && $twoFactor->isRecentlyVerifiedWithoutBypass($request, $actor)) {
            return null;
        }
        $twoFactor->rememberDestination($request, 'Confirme o segundo fator novamente e refaça a consulta.');

        return redirect()->route('two-factor.challenge');
    }

    private function lockRubric(Connection $db): void
    {
        $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [RubricaAlfabetizacaoService::LOCK_KEY]);
    }

    private function latestRubric(Connection $db): ?object
    {
        return $db->table(RubricaAlfabetizacaoService::VERSIONS)->where('status', 'published')->orderByDesc('version')->first(['id', 'version']);
    }

    private function period(Connection $db, SchoolClass $class, int $term): ?object
    {
        return $db->table('academic_periods')->where('school_year_id', $class->school_year_id)
            ->where('kind', 'bimestre')->where('number', $term)->first(['id', 'starts_on', 'ends_on', 'closed_at']);
    }

    private function eligibleAllocation(string $date, SchoolClass $class): Builder
    {
        // A elegibilidade definitiva permanece no serviço e no trigger 000087.
        return EnrollmentAllocationHistory::atDate($date)->where('school_class_id', $class->id)
            ->where('school_id', $class->school_id)->where('school_year_id', $class->school_year_id)
            ->whereIn('class_type', [6, 9])->where(function (Builder $q): void {
                $q->where(fn (Builder $stage) => $stage->whereIn('class_inep_stage_code', [14, 15])
                    ->where(fn (Builder $individual) => $individual->whereNull('inep_stage_code')->orWhereColumn('inep_stage_code', 'class_inep_stage_code')))
                    ->orWhere(fn (Builder $stage) => $stage->whereIn('class_inep_stage_code', [22, 23, 56])->whereIn('inep_stage_code', [14, 15]));
            });
    }

    private function roster(Connection $db, School $school, SchoolClass $class, string $today): Builder
    {
        return $db->table('student_enrollments as e')->where('e.school_id', $school->id)->where('e.school_year_id', $class->school_year_id)
            ->where('e.school_class_id', $class->id)->where('e.status', 'active')->whereNull('e.deleted_at')
            ->whereNull('e.ended_at')->where('e.started_at', '<=', $today)
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('students as s')->whereColumn('s.id', 'e.student_id')->whereNull('s.deleted_at'))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('enrollment_transfer_links as transfer')->whereColumn('transfer.source_enrollment_id', 'e.id'))
            ->whereExists($this->eligibleAllocation($today, $class)->whereColumn('enrollment_id', 'e.id'));
    }

    private function lockRoster(Connection $db, School $school, SchoolClass $class, array $ids, string $date): void
    {
        $today = today('America/Sao_Paulo')->toDateString();
        $db->table('school_years')->where('id', $class->school_year_id)->sharedLock()->sole(['id']);
        $initial = $this->roster($db, $school, $class, $today)->whereIn('e.id', $ids)->get(['e.id', 'e.student_id']);
        abort_unless($initial->count() === count($ids), 404);
        $db->table('students')->whereIn('id', $initial->pluck('student_id')->unique())->orderBy('id')->lockForUpdate()->get(['id']);
        $db->table('student_enrollments')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
        $locked = $this->roster($db, $school, $class, $today)->whereIn('e.id', $ids)->get(['e.id', 'e.student_id']);
        abort_unless($locked->pluck('student_id', 'id')->sortKeys()->all() === $initial->pluck('student_id', 'id')->sortKeys()->all(), 404);
        if ($this->eligibleAllocation($date, $class)->whereIn('enrollment_id', $ids)->distinct()->count('enrollment_id') !== count($ids)) {
            throw ValidationException::withMessages(['sondagem' => self::REFUSALS['alocacao_curricular_nao_comprovada']]);
        }
    }

    private function observations(Connection $db, School $school, SchoolClass $class, string $period): Builder
    {
        return $db->table(ObservacaoAlfabetizacaoService::TABLE.' as o')
            ->join(RubricaAlfabetizacaoService::VERSIONS.' as r', 'r.id', '=', 'o.rubric_version_id')
            ->where('o.school_id', $school->id)->where('o.school_year_id', $class->school_year_id)
            ->where('o.school_class_id', $class->id)->where('o.academic_period_id', $period)->where('r.status', 'published');
    }

    private function term(Request $request): int
    {
        $value = filter_var($request->input('bimestre'), FILTER_VALIDATE_INT);

        return $value !== false && $value >= 1 && $value <= 4 ? $value : 1;
    }

    private function destination(string $municipio, string $escola, string $turma, int $term): RedirectResponse
    {
        return redirect()->route('school.literacy.classroom', ['municipio' => $municipio, 'escola' => $escola, 'turma' => $turma, 'bimestre' => $term], 303);
    }

    private function refused(string $municipio, string $escola, string $turma, int $term, string $message): RedirectResponse
    {
        return $this->destination($municipio, $escola, $turma, $term)->withErrors(['sondagem' => $message]);
    }

    private function serviceRefusal(string $municipio, string $escola, string $turma, int $term, ValidationException $exception): RedirectResponse
    {
        $reason = $exception->errors()['observacao_alfabetizacao'][0] ?? '';
        // Mensagens locais fixas; nunca propagar input ou códigos internos.
        $message = $exception->errors()['sondagem'][0] ?? self::REFUSALS[$reason] ?? 'Não foi possível concluir a sondagem. Confira os dados.';

        return $this->refused($municipio, $escola, $turma, $term, $message);
    }
}
