<?php

namespace App\BuscaAtiva;

use App\Attendance\AttendanceCommunication;
use App\Audit\AuditTrail;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Episódios operacionais novos, sem modificar ou recodificar o caso legado. */
final class EpisodiosBuscaAtivaService
{
    public const TABLE = 'active_search_episode_events';

    public const AUDIT_TYPE = 'active_search_episode_event';

    public const LOCK_KEY = 0x4255534300000001;

    public const ABERTURA = 1;

    public const CONTATO_TENTADO = 2;

    public const CONTATO_REALIZADO = 3;

    public const ENCAMINHAMENTO = 4;

    public const RETORNO_COMPROVADO = 5;

    public const ENCERRAMENTO = 6;

    public const TROCA_RESPONSAVEL = 7;

    public const REVISAO_ACAO = 8;

    public const ACOES = [
        1 => 'Contatar', 2 => 'Tentar contato novamente', 3 => 'Avaliação escolar',
        4 => 'Acompanhar encaminhamento', 5 => 'Conferir frequência',
        6 => 'Revisar responsabilidade', 7 => 'Avaliar encerramento',
    ];

    public const ENCERRAMENTOS = [
        1 => 'Retorno comprovado', 2 => 'Transferência sem resolução', 3 => 'Término do vínculo sem resolução',
    ];

    /** Um episódio em andamento por vínculo; abertura é decisão humana. */
    public function abrir(Request $request, string $enrollmentId, string $responsavel, int $acao, string $prazo): string
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId, $responsavel);
        $this->validatePlan($acao, $prazo);

        return $this->transaction($request, $enrollmentId, function (Connection $db, object $entry, object $year, object $person) use ($request, $responsavel, $acao, $prazo): string {
            $this->assertAvailable($db, $entry, $year, $person);
            $heads = $this->scope($db, $entry)->selectRaw('DISTINCT ON (episode_id) *')->orderBy('episode_id')->orderByDesc('revision')->get();
            if ($heads->contains(fn (object $row): bool => (int) $row->event_code !== self::ENCERRAMENTO)) {
                $this->reject('episodio_em_andamento');
            }
            $this->assertResponsible($request, $entry->school_id, $responsavel);

            return $this->append($db, $request, $entry, null, self::ABERTURA, $responsavel, $acao, $prazo, null);
        });
    }

    /**
     * Contato tentado/realizado, encaminhamento humano já efetuado ou retorno.
     * Não envia mensagem, não emite documento e não comprova entrega externa.
     */
    public function registrarTransicao(Request $request, string $enrollmentId, string $anterior, int $evento, int $acao, string $prazo): string
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId, $anterior);
        if (in_array($evento, [self::CONTATO_TENTADO, self::CONTATO_REALIZADO, self::ENCAMINHAMENTO, self::RETORNO_COMPROVADO], true) === false) {
            $this->reject('transicao_invalida');
        }
        $this->validatePlan($acao, $prazo);

        return $this->transaction($request, $enrollmentId, function (Connection $db, object $entry, object $year, object $person) use ($request, $anterior, $evento, $acao, $prazo): string {
            $this->assertAvailable($db, $entry, $year, $person);
            $head = $this->head($db, $entry, $anterior);
            $this->assertResponsible($request, $entry->school_id, $head->responsible_user_id);
            if ($evento === self::ENCAMINHAMENTO) {
                [$municipality, $actor] = $this->authenticate($request);
                $school = School::query()->where('status', 'active')->findOrFail($entry->school_id, ['id', 'status']);
                abort_unless(in_array('school_director', app(AttendanceCommunication::class)->roles($actor, $municipality, $school), true), 403);
            }
            if ($evento === self::RETORNO_COMPROVADO) {
                $this->assertEvidence($db, $entry, $head);
            }

            return $this->append($db, $request, $entry, $head, $evento, $head->responsible_user_id, $acao, $prazo, null);
        });
    }

    public function substituirResponsavel(Request $request, string $enrollmentId, string $anterior, string $responsavel, int $acao, string $prazo): string
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId, $anterior, $responsavel);
        $this->validatePlan($acao, $prazo);

        return $this->transaction($request, $enrollmentId, function (Connection $db, object $entry, object $year, object $person) use ($request, $anterior, $responsavel, $acao, $prazo): string {
            $this->assertAvailable($db, $entry, $year, $person);
            $head = $this->head($db, $entry, $anterior);
            if ($head->responsible_user_id === $responsavel) {
                $this->reject('responsavel_inalterado');
            }
            $this->assertResponsible($request, $entry->school_id, $responsavel);

            return $this->append($db, $request, $entry, $head, self::TROCA_RESPONSAVEL, $responsavel, $acao, $prazo, null);
        });
    }

    public function revisarAcao(Request $request, string $enrollmentId, string $anterior, int $acao, string $prazo): string
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId, $anterior);
        $this->validatePlan($acao, $prazo);

        return $this->transaction($request, $enrollmentId, function (Connection $db, object $entry, object $year, object $person) use ($request, $anterior, $acao, $prazo): string {
            $this->assertAvailable($db, $entry, $year, $person);
            $head = $this->head($db, $entry, $anterior);
            $this->assertResponsible($request, $entry->school_id, $head->responsible_user_id);
            if ((int) $head->next_action_code === $acao && $head->due_on === $prazo) {
                return $head->id;
            }

            return $this->append($db, $request, $entry, $head, self::REVISAO_ACAO, $head->responsible_user_id, $acao, $prazo, null);
        });
    }

    public function encerrar(Request $request, string $enrollmentId, string $anterior, int $motivo): string
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId, $anterior);
        if (isset(self::ENCERRAMENTOS[$motivo]) === false) {
            $this->reject('encerramento_invalido');
        }

        return $this->transaction($request, $enrollmentId, function (Connection $db, object $entry, object $year, object $person) use ($request, $anterior, $motivo): string {
            $this->assertScopeAvailable($entry, $year, $person);
            $head = $this->head($db, $entry, $anterior);
            $transferred = $this->transferred($db, $entry);
            if ($motivo === 1) {
                $this->assertAvailable($db, $entry, $year, $person);
                $state = $this->scope($db, $entry)->where('episode_id', $head->episode_id)
                    ->whereBetween('event_code', [1, 6])->orderByDesc('revision')->value('event_code');
                if ((int) $state !== self::RETORNO_COMPROVADO) {
                    $this->reject('retorno_deve_ser_registrado');
                }
                $this->assertEvidence($db, $entry, $head);
            } elseif (($motivo === 2 && $transferred === false)
                || ($motivo === 3 && ($transferred || $entry->ended_at === null || $entry->status === 'active'))
                || ($entry->ended_at !== null && $this->today() < $entry->ended_at)) {
                $this->reject('encerramento_sem_suporte_cadastral');
            }

            // Na regularização administrativa não exigir que o antigo
            // responsável ainda esteja ativo; a autoria é do operador atual.
            return $this->append($db, $request, $entry, $head, self::ENCERRAMENTO, $head->responsible_user_id, null, null, $motivo);
        });
    }

    /** Histórico nominal restrito à origem. Nenhuma consulta ao destino ou legado. */
    public function consultar(Request $request, string $enrollmentId): array
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId);

        return $this->transaction($request, $enrollmentId, function (Connection $db, object $entry, object $year, object $person) use ($request): array {
            $this->assertScopeAvailable($entry, $year, $person);
            $events = $this->scope($db, $entry)->orderBy('episode_id')->orderBy('revision')->get([
                'id', 'episode_id', 'revision', 'previous_version_id', 'event_code', 'event_on', 'responsible_user_id',
                'next_action_code', 'due_on', 'closure_code', 'return_evidence',
            ]);
            $episodes = [];
            foreach ($events->groupBy('episode_id') as $id => $chain) {
                $head = $chain->last();
                $closed = (int) $head->event_code === self::ENCERRAMENTO;
                $state = (int) $chain->last(fn (object $row): bool => (int) $row->event_code <= 6)->event_code;
                $episodes[] = [
                    'id' => $id, 'cabeca_id' => $head->id, 'estado' => $state, 'encerrado' => $closed,
                    'resolucao_registrada' => $closed && (int) $head->closure_code === 1,
                    'responsavel_disponivel' => $closed ? null : $this->responsibleAvailable($request, $entry->school_id, $head->responsible_user_id),
                    'prazo_vencido' => $closed === false && $head->due_on < $this->today(),
                    'eventos' => $chain->map(function (object $row): array {
                        // Evidência observada no ato, não uma afirmação de
                        // frequência imutável. Não devolver IDs das marcas.
                        $evidence = $row->return_evidence === null ? [] : json_decode($row->return_evidence, true, flags: JSON_THROW_ON_ERROR);
                        $event = (array) $row;
                        unset($event['return_evidence']);
                        $event['datas_evidencia'] = array_column($evidence, 'day');

                        return $event;
                    })->all(),
                ];
            }
            $actor = $this->authorize($request, $entry->school_id);
            app(AuditTrail::class)->record('tenant', self::AUDIT_TYPE.'.viewed', self::AUDIT_TYPE, null, null,
                ['enrollment_id' => $entry->id, 'school_id' => $entry->school_id, 'school_year_id' => $entry->school_year_id, 'day' => $this->today()], userId: $actor->id);

            return ['transferido' => $this->transferred($db, $entry), 'episodios' => $episodes];
        });
    }

    private function scope(Connection $db, object $entry): Builder
    {
        return $db->table(self::TABLE)->where('enrollment_id', $entry->id)->where('school_id', $entry->school_id)
            ->where('school_year_id', $entry->school_year_id);
    }

    private function head(Connection $db, object $entry, string $id): object
    {
        $version = $this->scope($db, $entry)->where('id', $id)->first();
        abort_if($version === null, 404);
        $head = $this->scope($db, $entry)->where('episode_id', $version->episode_id)->orderByDesc('revision')->first();
        if ($head?->id !== $id) {
            $this->reject('versao_desatualizada_refaca_consulta');
        }
        if ((int) $head->event_code === self::ENCERRAMENTO) {
            $this->reject('episodio_encerrado');
        }

        return $head;
    }

    private function transferred(Connection $db, object $entry): bool
    {
        return $entry->status === 'transferred' || $db->table('enrollment_transfer_links')->where('source_enrollment_id', $entry->id)->exists();
    }

    private function assertScopeAvailable(object $entry, object $year, object $person): void
    {
        if ($entry->deleted_at !== null || $person->deleted_at !== null || $year->deleted_at !== null) {
            $this->reject('escopo_indisponivel');
        }
    }

    private function assertAvailable(Connection $db, object $entry, object $year, object $person): void
    {
        $this->assertScopeAvailable($entry, $year, $person);
        if ($entry->status !== 'active' || $entry->ended_at !== null || $this->transferred($db, $entry)
            || $entry->started_at === null || $this->today() < $entry->started_at) {
            $this->reject('vinculo_inativo_ou_encerrado');
        }
        if ($year->status !== 'active' || $year->start_date === null || $year->end_date === null
            || $this->today() < $year->start_date || $this->today() > $year->end_date) {
            $this->reject('ano_letivo_indisponivel');
        }
    }

    private function responsibleAvailable(Request $request, string $schoolId, string $id): bool
    {
        [$municipality] = $this->authenticate($request);
        $school = School::query()->where('status', 'active')->findOrFail($schoolId, ['id', 'status']);
        $user = User::query()->where('status', 'active')->find($id);

        return $user !== null && Gate::forUser($user)->allows('manageStudents', [$school, $municipality])
            && app(AttendanceCommunication::class)->roles($user, $municipality, $school) !== [];
    }

    private function assertResponsible(Request $request, string $schoolId, string $id): void
    {
        if ($this->responsibleAvailable($request, $schoolId, $id) === false) {
            $this->reject('responsavel_indisponivel_na_escola');
        }
    }

    private function validatePlan(int $action, string $due): void
    {
        $this->date($due);
        if (isset(self::ACOES[$action]) === false) {
            $this->reject('acao_invalida');
        }
        if ($due < $this->nextDay($this->today()) || $due > CarbonImmutable::parse($this->today())->addDays(30)->toDateString()) {
            $this->reject('prazo_interno_invalido');
        }
    }

    private function assertEvidence(Connection $db, object $entry, object $head): void
    {
        $opening = $this->scope($db, $entry)->where('id', $head->episode_id)->where('revision', 1)->first(['event_on']);
        abort_if($opening === null, 409);
        $evidence = $db->selectOne('SELECT active_search_return_evidence(CAST(? AS uuid), CAST(? AS date), CAST(? AS date)) AS evidence',
            [$entry->id, $opening->event_on, $this->today()]);
        if ($evidence->evidence === null) {
            $this->reject('retorno_sem_evidencia');
        }
    }

    private function append(Connection $db, Request $request, object $entry, ?object $head, int $event, string $responsible, ?int $action, ?string $due, ?int $closure): string
    {
        $revision = ($head === null ? 0 : (int) $head->revision) + 1;
        if ($revision > 2147483647) {
            $this->reject('limite_revisoes');
        }
        $actor = $this->authorize($request, $entry->school_id);
        if ($event !== self::ENCERRAMENTO) {
            $this->assertResponsible($request, $entry->school_id, $responsible);
        }
        $id = Str::uuid()->toString();
        $row = [
            'id' => $id, 'episode_id' => $head?->episode_id ?? $id, 'enrollment_id' => $entry->id,
            'school_id' => $entry->school_id, 'school_year_id' => $entry->school_year_id,
            'revision' => $revision, 'previous_version_id' => $head?->id, 'event_code' => $event,
            'event_on' => $this->today(), 'responsible_user_id' => $responsible, 'next_action_code' => $action,
            'due_on' => $due, 'closure_code' => $closure, 'recorded_by' => $actor->id,
        ];
        // O banco recalcula evidência e autoria temporal do fato. A
        // responsabilidade é uma referência à plataforma, validada aqui.
        if ($head !== null && $row['event_on'] < $head->event_on) {
            $this->reject('data_anterior_ao_ultimo_evento');
        }
        $db->table(self::TABLE)->insert($row);
        app(AuditTrail::class)->record('tenant', self::AUDIT_TYPE.'.recorded', self::AUDIT_TYPE, $id, null,
            array_intersect_key($row, array_flip(['id', 'episode_id', 'enrollment_id', 'school_id', 'school_year_id', 'revision',
                'previous_version_id', 'event_code', 'event_on', 'due_on'])), userId: $actor->id);

        return $id;
    }

    private function transaction(Request $request, string $enrollmentId, callable $operation): mixed
    {
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $request, $enrollmentId, $operation): mixed {
            $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [self::LOCK_KEY]);
            [$entry, $year, $person] = $this->lockEnrollment($db, $request, $enrollmentId);
            $this->authorize($request, $entry->school_id);
            $result = $operation($db, $entry, $year, $person);
            $this->authorize($request, $entry->school_id);

            return $result;
        }, 3);
    }

    private function lockEnrollment(Connection $db, Request $request, string $id): array
    {
        $initial = $db->table('student_enrollments')->where('id', $id)
            ->first(['id', 'student_id', 'school_id', 'school_year_id']);
        abort_if($initial === null, 404);
        $this->authorize($request, $initial->school_id);
        // Pais antes do vínculo, na mesma ordem da movimentação escolar.
        // Não trava turma: nenhuma operação depende dela.
        $year = $db->table('school_years')->where('id', $initial->school_year_id)->sharedLock()
            ->first(['id', 'start_date', 'end_date', 'status', 'deleted_at']);
        $student = $db->table('students')->where('id', $initial->student_id)->lockForUpdate()->first(['id', 'deleted_at']);
        $entry = $db->table('student_enrollments')->where('id', $id)->lockForUpdate()
            ->first(['id', 'student_id', 'school_id', 'school_year_id', 'status', 'started_at', 'ended_at', 'deleted_at']);
        abort_if($year === null || $student === null || $entry === null, 404);
        if ($entry->student_id !== $initial->student_id || $entry->school_id !== $initial->school_id
            || $entry->school_year_id !== $initial->school_year_id) {
            $this->reject('escopo_alterado_refaca_consulta');
        }

        return [$entry, $year, $student];
    }

    private function authenticate(Request $request): array
    {
        $context = app(TenantContext::class)->current();
        $municipality = $context?->fresh();
        $user = $request->user()?->fresh();
        abort_unless($municipality instanceof Municipality && $municipality->status === 'active'
            && $municipality->db_key === $context->db_key
            && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $user instanceof User && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $user), 403);

        return [$municipality, $user];
    }

    private function authorize(Request $request, string $schoolId): User
    {
        [$municipality, $user] = $this->authenticate($request);
        $school = School::query()->where('status', 'active')->findOrFail($schoolId, ['id', 'status']);
        Gate::forUser($user)->authorize('manageStudents', [$school, $municipality]);
        abort_unless(app(AttendanceCommunication::class)->roles($user, $municipality, $school) !== [], 403);

        return $user;
    }

    private function today(): string
    {
        return today('America/Sao_Paulo')->toDateString();
    }

    private function nextDay(string $day): string
    {
        return CarbonImmutable::parse($day)->addDay()->toDateString();
    }

    private function date(string ...$dates): void
    {
        foreach ($dates as $value) {
            if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $value, $parts) !== 1
                || checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) === false) {
                $this->reject('data_invalida');
            }
        }
    }

    private function uuid(string ...$ids): void
    {
        foreach ($ids as $id) {
            abort_unless(Str::isUuid($id), 404);
        }
    }

    private function reject(string $reason): never
    {
        throw ValidationException::withMessages(['episodio_busca_ativa' => $reason]);
    }
}
