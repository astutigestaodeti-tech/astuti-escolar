<?php

namespace App\Http\Controllers;

use App\Audit\AuditTrail;
use App\EducacaoEspecial\ApoioEscolarService;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ApoioEscolarController extends Controller
{
    private const DECISIONS = [1 => 'Em avaliação', 2 => 'Apoio definido', 3 => 'Apoio não definido nesta decisão'];

    private const STATES = [
        'necessidade_nao_registrada' => 'Necessidade não registrada',
        'decisao_pendente' => 'Decisão pendente',
        'apoio_nao_definido_na_decisao' => 'Apoio não definido nesta decisão',
        'profissional_nao_atribuido' => 'Profissional não atribuído',
        'cadastro_profissional_indisponivel' => 'Cadastro profissional indisponível',
        'atribuicao_registrada_sem_ausencia_registrada' => 'Atribuição registrada, sem ausência registrada',
        'ausencia_sem_substituicao' => 'Ausência sem substituição',
        'substituto_indisponivel' => 'Substituto indisponível',
        'substituicao_registrada' => 'Substituição registrada',
        'vinculo_ou_ano_fora_do_recorte' => 'Vínculo ou ano fora do recorte',
    ];

    private const REASONS = [
        'necessidade_sobreposta' => 'Já existe necessidade desta função no período informado. Consulte o período registrado.',
        'decisao_invalida' => 'Selecione uma decisão pedagógica válida.',
        'decisao_retrocede_vigencia' => 'O início não pode anteceder a última decisão registrada.',
        'decisao_de_apoio_exigida' => 'A atribuição exige decisão de apoio definido aplicável ao início informado.',
        'atribuicao_retrocede_vigencia' => 'O início não pode anteceder a última atribuição registrada.',
        'profissional_nao_atribuido_no_dia' => 'O profissional não é titular ou substituto aplicável neste dia.',
        'ausencia_registrada_exigida' => 'Registre primeiro a ausência do titular.',
        'substituto_indisponivel' => 'O substituto deve ser outro profissional sem ausência registrada neste dia.',
        'atribuicao_nao_aplicavel' => 'A atribuição não é aplicável neste dia. Refaça a consulta.',
        'profissional_indisponivel_na_escola' => 'Selecione um profissional ativo cadastrado nesta escola.',
        'vinculo_inativo_ou_encerrado' => 'O vínculo está inativo ou encerrado. Não é possível registrar novo fato de apoio.',
        'ano_letivo_indisponivel' => 'O ano letivo está indisponível para esta operação.',
        'inicio_retroativo_nao_permitido' => 'Não é permitido iniciar necessidade, decisão ou atribuição em data anterior à de hoje.',
        'periodo_fora_da_vigencia' => 'O período deve respeitar a vigência do vínculo e do ano letivo, com fim exclusivo posterior ao início.',
        'periodo_fora_da_necessidade' => 'O período deve estar contido na necessidade registrada.',
        'dia_futuro' => 'Não registre ausência ou substituição em dia futuro.',
        'versao_desatualizada_refaca_consulta' => 'Existe uma versão mais recente. Refaça a consulta antes de gravar.',
        'limite_revisoes' => 'O limite de revisões foi atingido.',
        'escopo_alterado_refaca_consulta' => 'O vínculo mudou. Confira a ficha e refaça a consulta.',
        'funcao_invalida' => 'Selecione uma das cinco funções de apoio.',
        'data_invalida' => 'Informe uma data válida.',
    ];

    public function show(Request $request, string $municipio, string $escola, string $aluno, string $matricula): Response|RedirectResponse
    {
        $this->identity($request, $escola);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }
        $day = $this->dayQuery($request);

        return $this->scoped($request, $escola, $aluno, $matricula, function (Connection $db, Municipality $municipality, School $school, object $entry) use ($request, $day): Response {
            $coverage = app(ApoioEscolarService::class)->cobertura($request, $entry->id, $day);
            $student = $db->table('students')->where('id', $entry->student_id)->whereNull('deleted_at')->first(['id', 'full_name']);
            $year = $db->table('school_years')->where('id', $entry->school_year_id)->first(['year', 'status', 'start_date', 'end_date', 'deleted_at']);
            abort_if($student === null || $year === null, 404);
            $today = $this->today();
            $canWrite = $this->canWrite($db, $entry, $year);
            $rows = [];
            foreach ($coverage['funcoes'] as $code => $fact) {
                $need = $this->findNeed($db, $entry, $fact['necessidade_id']);
                $head = $need === null ? null : $db->table(ApoioEscolarService::DECISIONS)->where('need_id', $need->id)->orderByDesc('revision')->first(['id', 'revision', 'decision_code', 'effective_on']);
                $assignmentHead = $need === null ? null : $db->table(ApoioEscolarService::ASSIGNMENTS)->where('need_id', $need->id)->orderByDesc('revision')->first(['id', 'revision', 'decision_id', 'staff_member_id', 'valid_from', 'valid_until']);
                $decisions = $need === null ? collect() : $db->table(ApoioEscolarService::DECISIONS)->where('need_id', $need->id)
                    ->whereIn('id', array_filter([$fact['decisao_id'], $head?->id]))->where('decision_code', ApoioEscolarService::APOIO_DEFINIDO)
                    ->orderByDesc('revision')->get(['id', 'revision', 'effective_on']);
                $rows[] = [
                    'code' => $code, 'label' => ApoioEscolarService::FUNCOES[$code], 'fact' => $fact, 'need' => $need,
                    'head' => $head, 'assignmentHead' => $assignmentHead, 'decisions' => $decisions,
                    'assignmentName' => $this->staffName($db, $school->id, $assignmentHead?->staff_member_id),
                ];
            }

            return response()->view('educacao-especial.apoio-vinculo', [
                'municipality' => $municipality, 'school' => $school, 'student' => $student, 'year' => $year,
                'params' => $this->params($request), 'day' => $day, 'today' => $today, 'canWrite' => $canWrite,
                'start' => max($today, $entry->started_at ?? $today, $year->start_date ?? $today),
                'rows' => $rows, 'states' => self::STATES, 'decisionLabels' => self::DECISIONS, 'staff' => $this->staff($db, $school->id),
            ]);
        });
    }

    public function need(Request $request, string $municipio, string $escola, string $aluno, string $matricula): RedirectResponse
    {
        return $this->write($request, $escola, $aluno, $matricula, false, function (ApoioEscolarService $service, array $data) use ($request, $matricula): string {
            $service->registrarNecessidade($request, $matricula, (int) $data['funcao'], $data['inicio'], $data['fim']);

            return 'Necessidade funcional registrada.';
        }, ['funcao' => ['required', 'integer', 'between:1,5'], 'inicio' => ['required', 'date_format:Y-m-d'], 'fim' => ['required', 'date_format:Y-m-d']]);
    }

    public function decision(Request $request, string $municipio, string $escola, string $aluno, string $matricula): RedirectResponse
    {
        return $this->write($request, $escola, $aluno, $matricula, false, function (ApoioEscolarService $service, array $data) use ($request, $matricula): string {
            $service->decidir($request, $matricula, $data['necessidade'], $data['anterior'] ?? null, (int) $data['decisao'], $data['inicio']);

            return 'Decisão pedagógica registrada em nova versão.';
        }, [
            'necessidade' => ['required', 'uuid'], 'anterior' => ['nullable', 'uuid'],
            'decisao' => ['required', 'integer', 'in:1,2,3'], 'inicio' => ['required', 'date_format:Y-m-d'],
        ]);
    }

    public function assign(Request $request, string $municipio, string $escola, string $aluno, string $matricula): RedirectResponse
    {
        return $this->write($request, $escola, $aluno, $matricula, false, function (ApoioEscolarService $service, array $data) use ($request, $matricula): string {
            $service->atribuir($request, $matricula, $data['necessidade'], $data['decisao'], $data['anterior'] ?? null,
                $data['profissional'] ?? null, $data['inicio'], $data['fim']);

            return 'Atribuição registrada em nova versão.';
        }, [
            'necessidade' => ['required', 'uuid'], 'decisao' => ['required', 'uuid'], 'anterior' => ['nullable', 'uuid'],
            'profissional' => ['present', 'nullable', 'uuid'], 'inicio' => ['required', 'date_format:Y-m-d'],
            'fim' => ['required', 'date_format:Y-m-d'],
        ]);
    }

    public function absence(Request $request, string $municipio, string $escola, string $aluno, string $matricula): RedirectResponse
    {
        return $this->write($request, $escola, $aluno, $matricula, true, function (ApoioEscolarService $service, array $data) use ($request, $matricula): string {
            $service->registrarAusencia($request, $matricula, $data['necessidade'], $data['atribuicao'], $data['dia'], $data['profissional'] ?? null);

            return 'Ausência registrada. A falta de apoio não bloqueia direitos.';
        }, [
            'necessidade' => ['required', 'uuid'], 'atribuicao' => ['required', 'uuid'], 'dia' => ['required', 'date_format:Y-m-d'],
            'profissional' => ['nullable', 'uuid'], 'confirmacao' => ['accepted'],
        ]);
    }

    public function substitute(Request $request, string $municipio, string $escola, string $aluno, string $matricula): RedirectResponse
    {
        return $this->write($request, $escola, $aluno, $matricula, true, function (ApoioEscolarService $service, array $data) use ($request, $matricula): string {
            $service->substituir($request, $matricula, $data['necessidade'], $data['atribuicao'], $data['profissional'], $data['dia'], $data['anterior'] ?? null);

            return 'Substituição registrada em nova versão.';
        }, [
            'necessidade' => ['required', 'uuid'], 'atribuicao' => ['required', 'uuid'], 'dia' => ['required', 'date_format:Y-m-d'],
            'profissional' => ['required', 'uuid'], 'anterior' => ['nullable', 'uuid'], 'confirmacao' => ['accepted'],
        ]);
    }

    public function daily(Request $request, string $municipio, string $escola): Response|RedirectResponse
    {
        return $this->dailyRead($request, $escola, false);
    }

    public function print(Request $request, string $municipio, string $escola): Response|RedirectResponse
    {
        return $this->dailyRead($request, $escola, true);
    }

    private function dailyRead(Request $request, string $escola, bool $print): Response|RedirectResponse
    {
        [$municipality, $school, $actor] = $this->identity($request, $escola);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }
        $day = $this->dayQuery($request, true);
        $db = DB::connection('tenant');
        // Seleção nominal limitada à unidade e aos vínculos com fato de
        // necessidade no dia. Sem materializar pessoa-dia da rede.
        $page = $db->table('student_enrollments as e')->join('students as s', 's.id', '=', 'e.student_id')
            ->join('school_years as y', 'y.id', '=', 'e.school_year_id')
            ->where('e.school_id', $school->id)->whereNull('e.deleted_at')->whereNull('s.deleted_at')->whereNull('y.deleted_at')
            ->where('e.started_at', '<=', $day)->where('y.start_date', '<=', $day)->where('y.end_date', '>=', $day)
            ->where(fn ($q) => $q->whereNull('e.ended_at')->orWhere('e.ended_at', '>', $day))
            ->where(fn ($q) => $q->where('e.status', 'active')->orWhereNotNull('e.ended_at'))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from(ApoioEscolarService::NEEDS.' as n')
                ->whereColumn('n.enrollment_id', 'e.id')->whereColumn('n.school_id', 'e.school_id')
                ->whereColumn('n.school_year_id', 'e.school_year_id')->where('n.valid_from', '<=', $day)->where('n.valid_until', '>', $day))
            ->orderBy('s.full_name')->orderBy('e.id')
            ->paginate($print ? 500 : 25, ['e.id', 'e.student_id', 'e.school_year_id'], 'page', $print ? 1 : (int) $request->query('page', 1));
        $rows = [];
        foreach ($page as $candidate) {
            $rows[] = $this->scoped($request, $escola, $candidate->student_id, $candidate->id, function (Connection $connection, Municipality $unit, School $authorizedSchool, object $entry) use ($request, $day, $candidate, $print): array {
                abort_unless($entry->school_year_id === $candidate->school_year_id, 403);
                $coverage = app(ApoioEscolarService::class)->cobertura($request, $entry->id, $day);
                $student = $connection->table('students')->where('id', $entry->student_id)->whereNull('deleted_at')->first(['full_name']);
                $year = $connection->table('school_years')->where('id', $entry->school_year_id)->first(['year', 'status', 'deleted_at']);
                abort_if($student === null || $year === null, 404);
                $functions = [];
                foreach ($coverage['funcoes'] as $code => $fact) {
                    if ($fact['necessidade_id'] === null) {
                        continue;
                    }
                    $need = $this->findNeed($connection, $entry, $fact['necessidade_id']);
                    $assignment = $fact['atribuicao_id'] === null ? null : $connection->table(ApoioEscolarService::ASSIGNMENTS)->where('id', $fact['atribuicao_id'])
                        ->where('need_id', $need->id)->first(['id', 'staff_member_id']);
                    $replacement = $assignment === null || $fact['substituicao_id'] === null ? null : $connection->table(ApoioEscolarService::SUBSTITUTIONS)->where('id', $fact['substituicao_id'])
                        ->where('assignment_id', $assignment->id)->where('service_on', $day)->first(['id', 'substitute_staff_member_id']);
                    $row = [
                        'label' => ApoioEscolarService::FUNCOES[$code], 'state' => self::STATES[$fact['situacao']], 'pending' => $fact['pendencia'],
                        'holder' => $this->staffName($connection, $authorizedSchool->id, $assignment?->staff_member_id),
                        'replacement' => $this->staffName($connection, $authorizedSchool->id, $replacement?->substitute_staff_member_id),
                        'absent' => $fact['ausencia_id'] !== null,
                        'assigned' => $assignment !== null,
                        'replacementAbsent' => $replacement !== null && $connection->table(ApoioEscolarService::ABSENCES)
                            ->where('school_id', $authorizedSchool->id)->where('staff_member_id', $replacement->substitute_staff_member_id)->where('absent_on', $day)->exists(),
                    ];
                    if (! $print) {
                        $row += [
                            'need' => $need->id, 'assignment' => $assignment?->id, 'holderId' => $assignment?->staff_member_id,
                            'replacementId' => $replacement?->substitute_staff_member_id, 'previous' => $replacement?->id,
                            'canRecord' => $assignment !== null && $day <= $this->today() && $this->canWrite($connection, $entry, $year),
                        ];
                    }
                    $functions[] = $row;
                }

                return [
                    'student' => $student->full_name, 'year' => $year->year, 'functions' => $functions,
                    ...($print ? [] : ['params' => ['municipio' => $unit->slug, 'escola' => $authorizedSchool->id, 'aluno' => $entry->student_id, 'matricula' => $entry->id]]),
                ];
            });
        }
        // Conferir a mesma seleção antes de entregar nomes. Cada leitura
        // individual foi auditada pelo serviço; consulta escolar inclusive vazia.
        [$freshMunicipality, $freshSchool, $freshActor] = $this->identity($request, $escola);
        abort_unless($freshMunicipality->id === $municipality->id && $freshMunicipality->db_key === $municipality->db_key
            && $freshSchool->id === $school->id && $freshActor->id === $actor->id
            && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $freshActor), 403);
        foreach ($page as $candidate) {
            abort_unless($this->scope($db, $school->id, $candidate->student_id, $candidate->id)?->school_year_id === $candidate->school_year_id
                && $db->table('students')->where('id', $candidate->student_id)->whereNull('deleted_at')->exists(), 403);
        }
        app(AuditTrail::class)->record('tenant', ApoioEscolarService::AUDIT_TYPE.'.daily_viewed', ApoioEscolarService::AUDIT_TYPE, null, null,
            ['school_id' => $school->id, 'day' => $day], userId: $actor->id);

        return response()->view($print ? 'educacao-especial.apoio-print' : 'educacao-especial.apoio-diario', [
            'municipality' => $municipality, 'school' => $school, 'day' => $day, 'rows' => $rows,
            'currentPage' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total(),
            ...($print ? [] : ['staff' => $this->staff($db, $school->id)]),
        ]);
    }

    private function write(Request $request, string $escola, string $aluno, string $matricula, bool $daily, callable $operation, array $rules): RedirectResponse
    {
        $this->identity($request, $escola);
        abort_unless($request->query() === [], 422);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }
        $request->session()->forget(['_old_input', 'astuti.two_factor.pending_input']);
        $params = $this->params($request);
        $day = $request->input($daily ? 'dia' : 'inicio');
        $date = is_string($day) && $this->validDay($day) ? ['dia' => $day] : [];
        $destination = fn (): RedirectResponse => redirect()->route($daily ? 'school.support.daily' : 'school.students.support.show',
            [...($daily ? array_intersect_key($params, array_flip(['municipio', 'escola'])) : $params), ...$date], 303);
        try {
            $status = $this->scoped($request, $escola, $aluno, $matricula, function () use ($request, $operation, $rules): string {
                $input = $request->except('_token');
                $validator = Validator::make($input, $rules);
                if (array_diff(array_keys($input), array_keys($rules)) !== [] || $validator->fails()) {
                    throw ValidationException::withMessages(['apoio_escolar' => 'formulario_invalido']);
                }

                return $operation(app(ApoioEscolarService::class), $validator->validated());
            });
        } catch (ValidationException $e) {
            $reason = $e->errors()['apoio_escolar'][0] ?? '';

            return $destination()->withErrors(['apoio_escolar' => self::REASONS[$reason] ?? 'Confira os campos, as datas e a confirmação. Nenhum fato foi gravado.']);
        }

        return $destination()->with('status', $status);
    }

    private function findNeed(Connection $db, object $entry, ?string $id): ?object
    {
        if ($id === null) {
            return null;
        }
        $need = $db->table(ApoioEscolarService::NEEDS)->where('id', $id)->where('enrollment_id', $entry->id)
            ->where('school_id', $entry->school_id)->where('school_year_id', $entry->school_year_id)->first(['id', 'valid_from', 'valid_until']);
        abort_if($need === null, 403);

        return $need;
    }

    private function staff(Connection $db, string $school): array
    {
        return $db->table('staff_members')->where('school_id', $school)->where('status', 'active')->whereNull('deleted_at')
            ->orderBy('full_name')->orderBy('id')->get(['id', 'full_name'])->all();
    }

    private function staffName(Connection $db, string $school, ?string $staff): ?string
    {
        if ($staff === null) {
            return null;
        }

        return $db->table('staff_members')->where('id', $staff)->where('school_id', $school)->whereNull('deleted_at')->value('full_name')
            ?? 'Cadastro profissional indisponível';
    }

    private function canWrite(Connection $db, object $entry, object $year): bool
    {
        return $entry->status === 'active' && $entry->ended_at === null && $entry->started_at !== null
            && $year->status !== 'completed' && $year->deleted_at === null
            && ! $db->table('enrollment_transfer_links')->where('source_enrollment_id', $entry->id)->exists();
    }

    private function params(Request $request): array
    {
        return array_intersect_key($request->route()->parameters(), array_flip(['municipio', 'escola', 'aluno', 'matricula']));
    }

    private function validDay(string $day): bool
    {
        return preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $day, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private function dayQuery(Request $request, bool $paged = false): string
    {
        abort_unless(array_diff(array_keys($request->query()), $paged ? ['dia', 'page'] : ['dia']) === [], 422);
        $day = $request->query('dia', $this->today());
        abort_unless(is_string($day) && $this->validDay($day), 422);
        abort_if($paged && Validator::make($request->query(), ['page' => ['sometimes', 'integer', 'between:1,100000']])->fails(), 422);

        return $day;
    }

    private function today(): string
    {
        return today('America/Sao_Paulo')->toDateString();
    }

    private function identity(Request $request, string $schoolId): array
    {
        $context = app(TenantContext::class)->current();
        $municipality = $context?->fresh();
        $actor = $request->user()?->fresh();
        abort_unless($municipality instanceof Municipality && $municipality->status === 'active'
            && $municipality->db_key === $context->db_key
            && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $actor instanceof User, 403);
        $school = School::query()->where('status', 'active')->findOrFail($schoolId, ['id', 'name', 'status', 'inep_code']);
        Gate::forUser($actor)->authorize('manageHealth', [$school, $municipality]);

        return [$municipality, $school, $actor];
    }

    private function challenge(Request $request): ?RedirectResponse
    {
        $actor = $request->user()?->fresh();
        $factor = app(TwoFactorSession::class);
        if ($actor instanceof User && $factor->isRecentlyVerifiedWithoutBypass($request, $actor)) {
            return null;
        }
        $factor->rememberDestination($request, 'Confirme o segundo fator novamente. O conteúdo digitado não será guardado nem reenviado.');

        return redirect()->route('two-factor.challenge');
    }

    private function scope(Connection $db, string $school, string $student, string $entry): ?object
    {
        return $db->table('student_enrollments')->where('id', $entry)->where('school_id', $school)
            ->where('student_id', $student)->whereNull('deleted_at')->first(['id', 'student_id', 'school_id', 'school_year_id', 'status', 'started_at', 'ended_at']);
    }

    private function scoped(Request $request, string $escola, string $aluno, string $matricula, callable $operation): mixed
    {
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $request, $escola, $aluno, $matricula, $operation): mixed {
            $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [ApoioEscolarService::LOCK_KEY]);
            [$municipality, $school, $actor] = $this->identity($request, $escola);
            abort_unless(app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);
            $entry = $this->scope($db, $school->id, $aluno, $matricula);
            abort_if($entry === null || ! $db->table('students')->where('id', $aluno)->whereNull('deleted_at')->exists(), 404);
            $result = $operation($db, $municipality, $school, $entry);
            $current = $this->scope($db, $school->id, $aluno, $matricula);
            [$freshMunicipality, , $freshActor] = $this->identity($request, $escola);
            abort_unless($current !== null && $current->school_year_id === $entry->school_year_id
                && $freshMunicipality->id === $municipality->id && $freshMunicipality->db_key === $municipality->db_key
                && $freshActor->id === $actor->id && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $freshActor), 403);

            return $result;
        }, 3);
    }
}
