<?php

namespace App\Http\Controllers;

use App\Academics\SchoolYearReference;
use App\Attendance\AttendanceCommunication;
use App\Audit\AuditTrail;
use App\BuscaAtiva\EpisodiosBuscaAtivaService;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class BuscaAtivaEpisodiosController extends Controller
{
    private const EVENTS = [
        1 => 'Abertura', 2 => 'Contato tentado', 3 => 'Contato realizado', 4 => 'Encaminhamento humano',
        5 => 'Retorno comprovado', 6 => 'Encerramento', 7 => 'Substituição de responsável', 8 => 'Revisão de próxima ação e prazo',
    ];

    private const REASONS = [
        'episodio_em_andamento' => 'Já existe um episódio em andamento neste vínculo.',
        'transicao_invalida' => 'Selecione uma transição permitida.',
        'responsavel_inalterado' => 'Selecione um responsável diferente do atual.',
        'encerramento_invalido' => 'Selecione um motivo de encerramento permitido.',
        'retorno_deve_ser_registrado' => 'Registre o retorno comprovado antes de encerrar por retorno.',
        'encerramento_sem_suporte_cadastral' => 'O motivo de encerramento não corresponde à situação cadastral do vínculo.',
        'versao_desatualizada_refaca_consulta' => 'Existe uma versão mais recente. Refaça a consulta antes de gravar.',
        'episodio_encerrado' => 'Este episódio já foi encerrado.',
        'escopo_indisponivel' => 'O vínculo, estudante ou ano letivo está indisponível.',
        'vinculo_inativo_ou_encerrado' => 'O vínculo está inativo ou encerrado. Não é possível registrar esta ação.',
        'ano_letivo_indisponivel' => 'O ano letivo está indisponível para novas ações.',
        'responsavel_indisponivel_na_escola' => 'Selecione um responsável ativo e autorizado nesta escola.',
        'acao_invalida' => 'Selecione uma próxima ação permitida.',
        'prazo_interno_invalido' => 'Informe um prazo interno de 1 a 30 dias corridos a partir de hoje.',
        'retorno_sem_evidencia' => 'O retorno exige três presenças em dias letivos consecutivos após a abertura, com frequência e vínculo comprovados.',
        'limite_revisoes' => 'O limite de revisões foi atingido.',
        'data_anterior_ao_ultimo_evento' => 'A data atual antecede o último evento registrado.',
        'escopo_alterado_refaca_consulta' => 'O vínculo mudou. Refaça a consulta.',
        'data_invalida' => 'Informe uma data válida.',
    ];

    public function index(Request $request, string $municipio, string $escola): Response|RedirectResponse
    {
        return $this->listing($request, $escola, false);
    }

    public function print(Request $request, string $municipio, string $escola): Response|RedirectResponse
    {
        return $this->listing($request, $escola, true);
    }

    private function listing(Request $request, string $escola, bool $print): Response|RedirectResponse
    {
        [$municipality, $school] = $this->identity($request, $escola);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }
        $query = $request->query();
        abort_unless(array_diff(array_keys($query), ['ano', 'page']) === []
            && Validator::make($query, ['ano' => ['sometimes', 'integer', 'between:2024,2100'], 'page' => ['sometimes', 'integer', 'between:1,100000']])->passes(), 422);
        $years = SchoolYear::query()->orderByDesc('year')->get();
        $year = SchoolYearReference::select($years, $query['ano'] ?? null, byNumber: true)->year;
        $page = $this->schoolPage($request, $escola, $year?->id, $print ? 1 : (int) ($query['page'] ?? 1), $print ? 500 : 25);
        if ($print) {
            // Impressão não leva identificadores dos vínculos ou episódios.
            $page['rows'] = array_map(fn (array $row): array => array_diff_key($row, ['params' => true]), $page['rows']);
        }

        return response()->view($print ? 'active-search.episodes-print' : 'active-search.episodes-index', [
            ...$page, 'municipality' => $municipality, 'school' => $school, 'year' => $year, 'years' => $years,
        ]);
    }

    /** Lista também embutida na busca ativa da escola, só após 2FA recente. */
    public function schoolPage(Request $request, string $escola, ?string $yearId, int $page, int $perPage = 25): array
    {
        [$municipality, $school, $actor] = $this->identity($request, $escola);
        abort_unless(app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);
        $db = DB::connection('tenant');
        // Pré-seleção de cabeças abertas por escopo, sem carregar evidência
        // ou histórico de toda a escola. O serviço decide o estado final.
        $heads = $db->table(EpisodiosBuscaAtivaService::TABLE)->where('school_id', $school->id)
            ->where('school_year_id', $yearId)->selectRaw('DISTINCT ON (episode_id) enrollment_id, episode_id, event_code')
            ->orderBy('episode_id')->orderByDesc('revision');
        $candidates = $db->query()->fromSub($heads, 'h')->join('student_enrollments as e', 'e.id', '=', 'h.enrollment_id')
            ->join('students as s', 's.id', '=', 'e.student_id')->join('school_years as y', 'y.id', '=', 'e.school_year_id')
            ->where('h.event_code', '<>', EpisodiosBuscaAtivaService::ENCERRAMENTO)
            ->where('e.school_id', $school->id)->where('e.school_year_id', $yearId)
            ->whereNull('e.deleted_at')->whereNull('s.deleted_at')->whereNull('y.deleted_at')
            ->orderBy('s.full_name')->orderBy('e.id')->orderBy('h.episode_id')
            ->paginate($perPage, ['e.id', 'e.student_id', 'h.episode_id'], 'page', $page);
        $names = $this->responsibles($municipality, $school);
        $rows = [];
        foreach ($candidates as $candidate) {
            $row = $this->scoped($request, $escola, $candidate->student_id, $candidate->id, function (Connection $db, Municipality $unit, School $school, object $entry) use ($request, $candidate, $yearId, $names): ?array {
                abort_unless($entry->school_year_id === $yearId, 403);
                $data = app(EpisodiosBuscaAtivaService::class)->consultar($request, $entry->id);
                $episode = collect($data['episodios'])->firstWhere('id', $candidate->episode_id);
                if ($episode === null || $episode['encerrado']) {
                    return null;
                }
                $student = $db->table('students')->where('id', $entry->student_id)->whereNull('deleted_at')->value('full_name');
                abort_if($student === null, 404);
                $head = end($episode['eventos']);

                return [
                    'student' => $student, 'state' => self::EVENTS[$episode['estado']],
                    'responsible' => $episode['responsavel_disponivel'] ? ($names[$head['responsible_user_id']] ?? 'Responsável indisponível') : 'Responsável indisponível',
                    'action' => EpisodiosBuscaAtivaService::ACOES[$head['next_action_code']], 'due' => $head['due_on'],
                    'overdue' => $episode['prazo_vencido'], 'transferred' => $data['transferido'],
                    'params' => ['municipio' => $unit->slug, 'escola' => $school->id, 'aluno' => $entry->student_id, 'matricula' => $entry->id],
                ];
            });
            if ($row !== null) {
                $rows[] = $row;
            }
        }
        [$fresh, , $freshActor] = $this->identity($request, $escola);
        abort_unless($fresh->id === $municipality->id && $fresh->db_key === $municipality->db_key && $freshActor->id === $actor->id
            && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $freshActor), 403);
        foreach ($candidates as $candidate) {
            abort_unless($this->scope($db, $school->id, $candidate->student_id, $candidate->id)?->school_year_id === $yearId
                && $db->table('students')->where('id', $candidate->student_id)->whereNull('deleted_at')->exists(), 403);
        }
        // A lista vazia também deixa trilha. Não copiar os nomes da lista.
        app(AuditTrail::class)->record('tenant', EpisodiosBuscaAtivaService::AUDIT_TYPE.'.list_viewed', EpisodiosBuscaAtivaService::AUDIT_TYPE, null, null,
            ['school_id' => $school->id, 'school_year_id' => $yearId, 'day' => $this->today()], userId: $actor->id);

        return ['rows' => $rows, 'total' => $candidates->total(), 'currentPage' => $candidates->currentPage(), 'lastPage' => $candidates->lastPage()];
    }

    public function show(Request $request, string $municipio, string $escola, string $aluno, string $matricula): Response|RedirectResponse
    {
        $this->identity($request, $escola);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }
        abort_unless($request->query() === [], 422);

        return $this->scoped($request, $escola, $aluno, $matricula, function (Connection $db, Municipality $municipality, School $school, object $entry) use ($request): Response {
            $year = $db->table('school_years')->where('id', $entry->school_year_id)->whereNull('deleted_at')->first(['year', 'status', 'start_date', 'end_date']);
            $student = $db->table('students')->where('id', $entry->student_id)->whereNull('deleted_at')->value('full_name');
            abort_if($year === null || $student === null, 404);
            $data = app(EpisodiosBuscaAtivaService::class)->consultar($request, $entry->id);
            $names = $this->responsibles($municipality, $school);
            $episodes = [];
            foreach ($data['episodios'] as $episode) {
                $events = [];
                foreach ($episode['eventos'] as $event) {
                    $event['responsible'] = $names[$event['responsible_user_id']] ?? 'Responsável indisponível';
                    $events[] = $event;
                }
                $episode['eventos'] = $events;
                $episode['head'] = end($events);
                $episodes[] = $episode;
            }
            usort($episodes, fn (array $a, array $b): int => ($a['encerrado'] <=> $b['encerrado'])
                ?: ([$b['eventos'][0]['event_on'], $b['id']] <=> [$a['eventos'][0]['event_on'], $a['id']]));
            $today = $this->today();
            $canWrite = $entry->status === 'active' && $entry->ended_at === null && $entry->started_at !== null && $entry->started_at <= $today
                && $year->status === 'active' && $year->start_date !== null && $year->end_date !== null && $today >= $year->start_date && $today <= $year->end_date
                && $data['transferido'] === false;
            $closure = [];
            if ($canWrite) {
                $closure[1] = EpisodiosBuscaAtivaService::ENCERRAMENTOS[1];
            }
            if ($data['transferido'] && ($entry->ended_at === null || $entry->ended_at <= $today)) {
                $closure[2] = EpisodiosBuscaAtivaService::ENCERRAMENTOS[2];
            } elseif ($data['transferido'] === false && $entry->status !== 'active' && $entry->ended_at !== null && $entry->ended_at <= $today) {
                $closure[3] = EpisodiosBuscaAtivaService::ENCERRAMENTOS[3];
            }
            $transitions = array_intersect_key(self::EVENTS, array_flip([2, 3, 4, 5]));
            if (in_array('school_director', app(AttendanceCommunication::class)->roles($request->user()->fresh(), $municipality, $school), true) === false) {
                unset($transitions[4]);
            }

            return response()->view('active-search.episodes-show', [
                'municipality' => $municipality, 'school' => $school, 'student' => $student, 'year' => $year,
                'params' => $this->params($request), 'episodes' => $episodes, 'canWrite' => $canWrite,
                'canOpen' => $canWrite && collect($episodes)->every(fn (array $episode): bool => $episode['encerrado']),
                'transferred' => $data['transferido'], 'responsibles' => $names, 'events' => self::EVENTS,
                'actions' => EpisodiosBuscaAtivaService::ACOES, 'closures' => EpisodiosBuscaAtivaService::ENCERRAMENTOS,
                'closureOptions' => $closure, 'transitions' => $transitions,
                'minDue' => CarbonImmutable::parse($today)->addDay()->toDateString(), 'maxDue' => CarbonImmutable::parse($today)->addDays(30)->toDateString(),
            ]);
        });
    }

    public function open(Request $request, string $municipio, string $escola, string $aluno, string $matricula): RedirectResponse
    {
        return $this->write($request, $escola, $aluno, $matricula, function (EpisodiosBuscaAtivaService $service, array $data) use ($request, $matricula): string {
            $service->abrir($request, $matricula, $data['responsavel'], (int) $data['acao'], $data['prazo']);

            return 'Episódio aberto.';
        }, [...$this->planRules(), 'responsavel' => ['required', 'uuid']]);
    }

    public function transition(Request $request, string $municipio, string $escola, string $aluno, string $matricula): RedirectResponse
    {
        return $this->write($request, $escola, $aluno, $matricula, function (EpisodiosBuscaAtivaService $service, array $data) use ($request, $matricula): string {
            $service->registrarTransicao($request, $matricula, $data['anterior'], (int) $data['evento'], (int) $data['acao'], $data['prazo']);

            return 'Transição registrada.';
        }, [...$this->planRules(), 'anterior' => ['required', 'uuid'], 'evento' => ['required', 'integer', 'in:2,3,4,5']]);
    }

    public function replaceResponsible(Request $request, string $municipio, string $escola, string $aluno, string $matricula): RedirectResponse
    {
        return $this->write($request, $escola, $aluno, $matricula, function (EpisodiosBuscaAtivaService $service, array $data) use ($request, $matricula): string {
            $service->substituirResponsavel($request, $matricula, $data['anterior'], $data['responsavel'], (int) $data['acao'], $data['prazo']);

            return 'Substituição de responsável registrada.';
        }, [...$this->planRules(), 'anterior' => ['required', 'uuid'], 'responsavel' => ['required', 'uuid']]);
    }

    public function reviseAction(Request $request, string $municipio, string $escola, string $aluno, string $matricula): RedirectResponse
    {
        return $this->write($request, $escola, $aluno, $matricula, function (EpisodiosBuscaAtivaService $service, array $data) use ($request, $matricula): string {
            $service->revisarAcao($request, $matricula, $data['anterior'], (int) $data['acao'], $data['prazo']);

            return 'Próxima ação e prazo conferidos.';
        }, [...$this->planRules(), 'anterior' => ['required', 'uuid']]);
    }

    public function close(Request $request, string $municipio, string $escola, string $aluno, string $matricula): RedirectResponse
    {
        return $this->write($request, $escola, $aluno, $matricula, function (EpisodiosBuscaAtivaService $service, array $data) use ($request, $matricula): string {
            $service->encerrar($request, $matricula, $data['anterior'], (int) $data['motivo']);

            return 'Encerramento registrado.';
        }, ['anterior' => ['required', 'uuid'], 'motivo' => ['required', 'integer', 'in:1,2,3'], 'confirmacao' => ['accepted']]);
    }

    private function planRules(): array
    {
        return ['acao' => ['required', 'integer', 'in:1,2,3,4,5,6,7'], 'prazo' => ['required', 'date_format:Y-m-d'], 'confirmacao' => ['accepted']];
    }

    private function write(Request $request, string $escola, string $aluno, string $matricula, callable $operation, array $rules): RedirectResponse
    {
        $this->identity($request, $escola);
        abort_unless($request->query() === [], 422);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }
        $request->session()->forget(['_old_input', 'astuti.two_factor.pending_input']);
        $destination = fn (): RedirectResponse => redirect()->route('school.students.episodes.show', $this->params($request), 303);
        try {
            $status = $this->scoped($request, $escola, $aluno, $matricula, function () use ($request, $operation, $rules): string {
                $input = $request->except('_token');
                $validator = Validator::make($input, $rules);
                if (array_diff(array_keys($input), array_keys($rules)) !== [] || $validator->fails()) {
                    throw ValidationException::withMessages(['episodio_busca_ativa' => 'formulario_invalido']);
                }

                return $operation(app(EpisodiosBuscaAtivaService::class), $validator->validated());
            });
        } catch (ValidationException $e) {
            $reason = $e->errors()['episodio_busca_ativa'][0] ?? '';

            return $destination()->withErrors(['episodio_busca_ativa' => self::REASONS[$reason] ?? 'Confira os campos, as datas e a confirmação. Nenhum fato foi gravado.']);
        }

        return $destination()->with('status', $status);
    }

    /** Somente nome e ID de contas com o mesmo Gate e papel da escola. */
    private function responsibles(Municipality $municipality, School $school): array
    {
        $ids = DB::connection('platform')->table('memberships as m')->join('school_scopes as s', 's.membership_id', '=', 'm.id')
            ->where('m.municipality_id', $municipality->id)->where('m.status', 'active')->where('s.school_id', $school->id)
            ->whereIn('m.role', ['school_director', 'school_secretary'])->distinct()->pluck('m.user_id');

        return User::query()->whereIn('id', $ids)->where('status', 'active')->orderBy('name')->orderBy('id')->get(['id', 'name', 'status'])
            ->filter(fn (User $user): bool => Gate::forUser($user)->allows('manageStudents', [$school, $municipality])
                && app(AttendanceCommunication::class)->roles($user, $municipality, $school) !== [])->pluck('name', 'id')->all();
    }

    private function params(Request $request): array
    {
        return array_intersect_key($request->route()->parameters(), array_flip(['municipio', 'escola', 'aluno', 'matricula']));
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
        Gate::forUser($actor)->authorize('manageStudents', [$school, $municipality]);
        abort_unless(app(AttendanceCommunication::class)->roles($actor, $municipality, $school) !== [], 403);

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
            $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [EpisodiosBuscaAtivaService::LOCK_KEY]);
            [$municipality, $school, $actor] = $this->identity($request, $escola);
            abort_unless(app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);
            $entry = $this->scope($db, $school->id, $aluno, $matricula);
            abort_if($entry === null || $db->table('students')->where('id', $aluno)->whereNull('deleted_at')->exists() === false, 404);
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
