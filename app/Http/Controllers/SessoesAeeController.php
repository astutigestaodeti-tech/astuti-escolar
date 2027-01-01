<?php

namespace App\Http\Controllers;

use App\Audit\AuditTrail;
use App\EducacaoEspecial\SessoesAeeService;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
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

final class SessoesAeeController extends Controller
{
    private const DAYS = [1 => 'Segunda-feira', 2 => 'Terça-feira', 3 => 'Quarta-feira', 4 => 'Quinta-feira', 5 => 'Sexta-feira', 6 => 'Sábado', 7 => 'Domingo'];

    private const STATES = ['resultado_nao_registrado' => 'Resultado não registrado', 'realizada' => 'Realizada', 'cancelada' => 'Cancelada'];

    private const REASONS = [
        'agenda_invalida' => 'Confira espaço, dia da semana e horário da oferta.',
        'oferta_ja_encerrada' => 'Esta oferta já está encerrada.',
        'dia_futuro' => 'Não é permitido registrar resultado de sessão em dia futuro.',
        'resultado_sessao_invalido' => 'Realização exige presença; cancelamento exige motivo e não admite presença.',
        'texto_pedagogico_invalido' => 'A observação deve ter de 3 a 250 caracteres, em uma única linha, sem espaços nas extremidades.',
        'conteudo_clinico_nao_permitido' => 'Não registre CID, diagnóstico, laudo, medicação, terapia ou texto clínico. Use somente observação pedagógica.',
        'oferta_nao_aplicavel' => 'A oferta não é aplicável neste dia. Refaça a consulta.',
        'versao_desatualizada_refaca_consulta' => 'Existe uma versão mais recente. Refaça a consulta antes de gravar.',
        'oferta_retrocede_vigencia' => 'O início não pode anteceder o da última versão da oferta.',
        'revisao_afeta_sessao_registrada' => 'A revisão afetaria sessão já registrada. Escolha um início posterior às sessões registradas.',
        'professor_indisponivel_na_escola' => 'Selecione um professor ativo cadastrado nesta escola.',
        'vinculo_inativo_ou_encerrado' => 'O vínculo está inativo ou encerrado. Não é possível registrar novo fato do AEE.',
        'ano_letivo_indisponivel' => 'O ano letivo está indisponível para esta operação.',
        'inicio_retroativo_nao_permitido' => 'O início da oferta não pode ser anterior a hoje.',
        'periodo_fora_da_vigencia' => 'O período deve respeitar a vigência do vínculo e do ano letivo, com fim exclusivo posterior ao início.',
        'limite_revisoes' => 'O limite de revisões foi atingido.',
        'escopo_alterado_refaca_consulta' => 'O vínculo mudou. Confira a ficha e refaça a consulta.',
        'data_invalida' => 'Informe uma data válida.',
    ];

    public function show(Request $request, string $municipio, string $escola, string $aluno, string $matricula): Response|RedirectResponse
    {
        $this->identity($request, $escola);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }
        $day = $this->dayQuery($request, true);

        return $this->scoped($request, $escola, $aluno, $matricula, function (Connection $db, Municipality $municipality, School $school, object $entry) use ($request, $day): Response {
            $data = app(SessoesAeeService::class)->consultar($request, $entry->id, $day);
            $student = $db->table('students')->where('id', $entry->student_id)->whereNull('deleted_at')->first(['full_name']);
            $year = $db->table('school_years')->where('id', $entry->school_year_id)->first(['year', 'status', 'start_date', 'end_date', 'deleted_at']);
            abort_if($student === null || $year === null || $year->deleted_at !== null, 404);
            $teachers = $this->teachers($db, $school->id);
            $heads = array_map(fn (array $offer): array => $this->offerView($db, $school->id, $offer), $data['cabecas']);
            // Histórico factual: todas as revisões registradas, não uma
            // reconstrução de presença a partir da agenda. Mesmo escopo
            // já autorizado e travado pelo serviço; sem autores ou nomes externos.
            $history = $db->table(SessoesAeeService::SESSIONS.' as s')
                ->join(SessoesAeeService::OFFERS.' as o', 'o.id', '=', 's.offer_version_id')
                ->where('o.enrollment_id', $entry->id)->where('o.school_id', $entry->school_id)->where('o.school_year_id', $entry->school_year_id)
                ->orderByDesc('s.session_on')->orderBy('o.start_minute')->orderBy('s.offer_id')->orderByDesc('s.revision')
                ->paginate(25, ['s.session_on', 's.revision', 's.outcome_code', 's.presence_code', 's.cancellation_code', 's.pedagogical_note',
                    'o.revision as offer_revision', 'o.staff_member_id', 'o.space_code', 'o.start_minute', 'o.end_minute'], 'page', (int) $request->query('page', 1));
            $historyRows = [];
            foreach ($history as $row) {
                $historyRows[] = [
                    'day' => $row->session_on, 'revision' => (int) $row->revision, 'offerRevision' => (int) $row->offer_revision,
                    'teacher' => $this->teacherName($db, $school->id, $row->staff_member_id),
                    'space' => SessoesAeeService::ESPACOS[$row->space_code],
                    'time' => $this->clock((int) $row->start_minute).' - '.$this->clock((int) $row->end_minute),
                    'state' => self::STATES[(int) $row->outcome_code === SessoesAeeService::REALIZADA ? 'realizada' : 'cancelada'],
                    'presence' => $row->presence_code === null ? null : SessoesAeeService::PRESENCAS[$row->presence_code],
                    'reason' => $row->cancellation_code === null ? null : SessoesAeeService::CANCELAMENTOS[$row->cancellation_code],
                    'note' => $row->pedagogical_note,
                ];
            }
            $actor = $this->identity($request, $school->id)[2];
            app(AuditTrail::class)->record('tenant', SessoesAeeService::AUDIT_TYPE.'.history_viewed', SessoesAeeService::AUDIT_TYPE, null, null,
                ['enrollment_id' => $entry->id, 'school_id' => $entry->school_id, 'school_year_id' => $entry->school_year_id], userId: $actor->id);

            return response()->view('educacao-especial.aee-vinculo', [
                'municipality' => $municipality, 'school' => $school, 'student' => $student, 'year' => $year,
                'params' => $this->params($request), 'day' => $day, 'today' => $this->today(),
                'start' => max($this->today(), $entry->started_at ?? $this->today(), $year->start_date ?? $this->today()),
                'canWrite' => $this->canWrite($db, $entry, $year), 'teachers' => $teachers, 'heads' => $heads,
                'sessions' => $this->sessionViews($db, $school->id, $data['sessoes'], false),
                'history' => $historyRows, 'currentPage' => $history->currentPage(), 'lastPage' => $history->lastPage(), 'total' => $history->total(),
                'days' => self::DAYS, 'spaces' => SessoesAeeService::ESPACOS,
            ]);
        });
    }

    public function offer(Request $request, string $municipio, string $escola, string $aluno, string $matricula): RedirectResponse
    {
        return $this->write($request, $escola, $aluno, $matricula, false, function (SessoesAeeService $service, array $data) use ($request, $matricula): string {
            $service->registrarOferta($request, $matricula, $data['anterior'] ?? null, $data['professor'], (int) $data['espaco'],
                (int) $data['dia_semana'], $this->minutes($data['hora_inicio']), $this->minutes($data['hora_fim']), $data['inicio'], $data['fim']);

            return 'Oferta do AEE registrada em nova versão.';
        }, [
            'anterior' => ['nullable', 'uuid'], 'professor' => ['required', 'uuid'],
            'espaco' => ['required', 'integer', 'in:1,2'], 'dia_semana' => ['required', 'integer', 'between:1,7'],
            'hora_inicio' => ['required', 'string', 'regex:/\A(?:[01]\d|2[0-3]):[0-5]\d\z/D'],
            'hora_fim' => ['required', 'string', 'regex:/\A(?:(?:[01]\d|2[0-3]):[0-5]\d|24:00)\z/D'],
            'inicio' => ['required', 'date_format:Y-m-d'], 'fim' => ['required', 'date_format:Y-m-d'],
        ]);
    }

    public function close(Request $request, string $municipio, string $escola, string $aluno, string $matricula): RedirectResponse
    {
        return $this->write($request, $escola, $aluno, $matricula, false, function (SessoesAeeService $service, array $data) use ($request, $matricula): string {
            $service->encerrarOferta($request, $matricula, $data['anterior'], $data['inicio']);

            return 'Encerramento da oferta registrado em nova versão.';
        }, ['anterior' => ['required', 'uuid'], 'inicio' => ['required', 'date_format:Y-m-d'], 'confirmacao' => ['accepted']]);
    }

    public function session(Request $request, string $municipio, string $escola, string $aluno, string $matricula): RedirectResponse
    {
        return $this->write($request, $escola, $aluno, $matricula, true, function (SessoesAeeService $service, array $data) use ($request, $matricula): string {
            $service->registrarSessao($request, $matricula, $data['oferta'], $data['dia'], (int) $data['resultado'],
                isset($data['cancelamento']) ? (int) $data['cancelamento'] : null,
                isset($data['presenca']) ? (int) $data['presenca'] : null, $data['observacao'] ?? null, $data['anterior'] ?? null);

            return 'Resultado da sessão do AEE registrado. A frequência curricular não foi alterada.';
        }, [
            'oferta' => ['required', 'uuid'], 'dia' => ['required', 'date_format:Y-m-d'], 'anterior' => ['nullable', 'uuid'],
            'resultado' => ['required', 'integer', 'in:1,2'], 'cancelamento' => ['nullable', 'integer', 'in:1,2,3,4'],
            'presenca' => ['nullable', 'integer', 'in:1,2'], 'observacao' => ['nullable', 'string', 'max:250'], 'confirmacao' => ['accepted'],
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
        // Pré-seleção SQL por oferta aplicável; o serviço decide o recorte
        // final e resultados. Não gerar sessões nem enumerar pessoa-dia.
        $page = $db->table('student_enrollments as e')->join('students as s', 's.id', '=', 'e.student_id')
            ->join('school_years as y', 'y.id', '=', 'e.school_year_id')
            ->where('e.school_id', $school->id)->whereNull('e.deleted_at')->whereNull('s.deleted_at')->whereNull('y.deleted_at')
            ->where('e.started_at', '<=', $day)->where('y.start_date', '<=', $day)->where('y.end_date', '>=', $day)
            ->where(fn ($q) => $q->whereNull('e.ended_at')->orWhere('e.ended_at', '>', $day))
            ->where(fn ($q) => $q->where('e.status', 'active')->orWhereNotNull('e.ended_at'))
            ->where(fn ($q) => $q->whereNotNull('e.ended_at')->orWhereNotExists(fn ($transfer) => $transfer->selectRaw('1')
                ->from('enrollment_transfer_links as t')->whereColumn('t.source_enrollment_id', 'e.id')))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from(SessoesAeeService::OFFERS.' as o')
                ->whereColumn('o.enrollment_id', 'e.id')->whereColumn('o.school_id', 'e.school_id')->whereColumn('o.school_year_id', 'e.school_year_id')
                ->where('o.valid_from', '<=', $day)->where('o.valid_until', '>', $day)->where('o.active', true)
                ->where('o.weekday', CarbonImmutable::parse($day)->dayOfWeekIso)
                ->whereNotExists(fn ($new) => $new->selectRaw('1')->from(SessoesAeeService::OFFERS.' as newer')
                    ->whereColumn('newer.offer_id', 'o.offer_id')->whereColumn('newer.revision', '>', 'o.revision')->where('newer.valid_from', '<=', $day)))
            ->orderBy('s.full_name')->orderBy('e.id')
            ->paginate($print ? 500 : 25, ['e.id', 'e.student_id', 'e.school_year_id'], 'page', $print ? 1 : (int) $request->query('page', 1));
        $rows = [];
        foreach ($page as $candidate) {
            $row = $this->scoped($request, $escola, $candidate->student_id, $candidate->id, function (Connection $connection, Municipality $unit, School $authorizedSchool, object $entry) use ($request, $day, $candidate, $print): ?array {
                abort_unless($entry->school_year_id === $candidate->school_year_id, 403);
                $data = app(SessoesAeeService::class)->consultar($request, $entry->id, $day);
                if ($data['sessoes'] === []) {
                    return null;
                }
                $student = $connection->table('students')->where('id', $entry->student_id)->whereNull('deleted_at')->first(['full_name']);
                $year = $connection->table('school_years')->where('id', $entry->school_year_id)->first(['year', 'status', 'deleted_at']);
                abort_if($student === null || $year === null, 404);

                return [
                    'student' => $student->full_name, 'year' => $year->year,
                    'sessions' => $this->sessionViews($connection, $authorizedSchool->id, $data['sessoes'], $print),
                    ...($print ? [] : [
                        'params' => ['municipio' => $unit->slug, 'escola' => $authorizedSchool->id, 'aluno' => $entry->student_id, 'matricula' => $entry->id],
                        'canWrite' => $day <= $this->today() && $this->canWrite($connection, $entry, $year),
                    ]),
                ];
            });
            if ($row !== null) {
                $rows[] = $row;
            }
        }
        [$freshMunicipality, $freshSchool, $freshActor] = $this->identity($request, $escola);
        abort_unless($freshMunicipality->id === $municipality->id && $freshMunicipality->db_key === $municipality->db_key
            && $freshSchool->id === $school->id && $freshActor->id === $actor->id
            && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $freshActor), 403);
        foreach ($page as $candidate) {
            abort_unless($this->scope($db, $school->id, $candidate->student_id, $candidate->id)?->school_year_id === $candidate->school_year_id
                && $db->table('students')->where('id', $candidate->student_id)->whereNull('deleted_at')->exists(), 403);
        }
        app(AuditTrail::class)->record('tenant', SessoesAeeService::AUDIT_TYPE.'.daily_viewed', SessoesAeeService::AUDIT_TYPE, null, null,
            ['school_id' => $school->id, 'day' => $day], userId: $actor->id);

        return response()->view($print ? 'educacao-especial.aee-print' : 'educacao-especial.aee-diario', [
            'municipality' => $municipality, 'school' => $school, 'day' => $day, 'rows' => $rows,
            'currentPage' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total(),
            ...($print ? [] : ['presences' => SessoesAeeService::PRESENCAS, 'reasons' => SessoesAeeService::CANCELAMENTOS]),
        ]);
    }

    private function offerView(Connection $db, string $school, array $offer): array
    {
        return [...$offer, 'teacher' => $this->teacherName($db, $school, $offer['staff_member_id']),
            'space' => SessoesAeeService::ESPACOS[$offer['space_code']], 'weekdayLabel' => self::DAYS[$offer['weekday']],
            'startClock' => $this->clock($offer['start_minute']), 'endClock' => $this->clock($offer['end_minute'])];
    }

    private function sessionViews(Connection $db, string $school, array $sessions, bool $print): array
    {
        $rows = [];
        foreach ($sessions as $item) {
            $offer = $this->offerView($db, $school, $item['oferta']);
            $session = $item['sessao'];
            $row = [
                'time' => $offer['startClock'].' - '.$offer['endClock'], 'teacher' => $offer['teacher'], 'space' => $offer['space'],
                'state' => self::STATES[$item['situacao']], 'offerRevision' => $offer['revision'],
                'presence' => isset($session['presence_code']) ? SessoesAeeService::PRESENCAS[$session['presence_code']] : null,
                'reason' => isset($session['cancellation_code']) ? SessoesAeeService::CANCELAMENTOS[$session['cancellation_code']] : null,
            ];
            if (! $print) {
                $row += ['offerId' => $offer['id'], 'session' => $session];
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private function teachers(Connection $db, string $school): array
    {
        return $db->table('staff_members')->where('school_id', $school)->where('role', 'teacher')->where('status', 'active')
            ->whereNull('deleted_at')->orderBy('full_name')->orderBy('id')->get(['id', 'full_name'])->all();
    }

    private function teacherName(Connection $db, string $school, string $id): string
    {
        return $db->table('staff_members')->where('school_id', $school)->where('id', $id)->whereNull('deleted_at')->value('full_name')
            ?? 'Cadastro do professor indisponível';
    }

    private function minutes(string $time): int
    {
        [$hour, $minute] = explode(':', $time);

        return (int) $hour * 60 + (int) $minute;
    }

    private function clock(int $minute): string
    {
        return sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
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
        $destination = fn (): RedirectResponse => redirect()->route($daily ? 'school.aee.daily' : 'school.students.aee.show',
            [...($daily ? array_intersect_key($params, array_flip(['municipio', 'escola'])) : $params), ...$date], 303);
        try {
            $status = $this->scoped($request, $escola, $aluno, $matricula, function () use ($request, $operation, $rules): string {
                $input = $request->except('_token');
                $validator = Validator::make($input, $rules);
                if (array_diff(array_keys($input), array_keys($rules)) !== [] || $validator->fails()) {
                    throw ValidationException::withMessages(['sessao_aee' => 'formulario_invalido']);
                }

                return $operation(app(SessoesAeeService::class), $validator->validated());
            });
        } catch (ValidationException $e) {
            $reason = $e->errors()['sessao_aee'][0] ?? '';

            return $destination()->withErrors(['sessao_aee' => self::REASONS[$reason] ?? 'Confira os campos, as datas e a confirmação. Nenhum fato foi gravado.']);
        }

        return $destination()->with('status', $status);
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
            $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [SessoesAeeService::LOCK_KEY]);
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
