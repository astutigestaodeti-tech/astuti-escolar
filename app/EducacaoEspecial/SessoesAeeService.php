<?php

namespace App\EducacaoEspecial;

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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Agenda e fatos de AEE independentes do diário curricular. */
final class SessoesAeeService
{
    public const OFFERS = 'aee_offer_versions';

    public const SESSIONS = 'aee_session_versions';

    public const AUDIT_TYPE = 'aee_session_fact';

    public const LOCK_KEY = 0x4145450000000001;

    public const FUNCAO_AEE = 1;

    public const ESPACOS = [1 => 'Sala de recursos multifuncionais (SRM)', 2 => 'Outro espaço pedagógico da escola'];

    public const REALIZADA = 1;

    public const CANCELADA = 2;

    public const CANCELAMENTOS = [1 => 'Falta do aluno', 2 => 'Ausência do professor AEE', 3 => 'Suspensão de aulas', 4 => 'Outro'];

    public const PRESENCAS = [1 => 'Presente', 2 => 'Ausente'];

    /**
     * Nova série semanal ou revisão da cabeça. Minutos desde meia-noite,
     * fim exclusivo (1440 = 24h). A função AEE é designação explícita,
     * não importada do diário, do Censo ou de uma condição clínica.
     */
    public function registrarOferta(Request $request, string $enrollmentId, ?string $anterior, string $professor, int $espaco, int $diaSemana, int $inicioMinuto, int $fimMinuto, string $inicio, string $fim): string
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId, $professor);
        if ($anterior !== null) {
            $this->uuid($anterior);
        }
        $this->date($inicio, $fim);
        if (! isset(self::ESPACOS[$espaco]) || $diaSemana < 1 || $diaSemana > 7
            || $inicioMinuto < 0 || $fimMinuto > 1440 || $inicioMinuto >= $fimMinuto) {
            $this->reject('agenda_invalida');
        }

        return $this->transaction($request, $enrollmentId, function (Connection $db, object $entry, object $year, object $person) use ($request, $anterior, $professor, $espaco, $diaSemana, $inicioMinuto, $fimMinuto, $inicio, $fim): string {
            $this->assertWindow($db, $entry, $year, $person, $inicio, $fim, true);
            $head = $anterior === null ? null : $this->offerHead($db, $entry, $anterior);
            $data = [
                'active' => true, 'staff_member_id' => $professor, 'function_code' => self::FUNCAO_AEE,
                'space_code' => $espaco, 'weekday' => $diaSemana, 'start_minute' => $inicioMinuto, 'end_minute' => $fimMinuto,
                'valid_from' => $inicio, 'valid_until' => $fim,
            ];
            // Consultar a cadeia antes de travar o profissional.
            $existingHeads = $head === null ? $this->heads($db, $entry) : collect();
            $this->assertTeacher($db, $entry, $professor);
            if ($head !== null && $this->sameOffer($head, $data)) {
                return $head->id;
            }
            if ($head === null) {
                // Repetição idêntica da cabeça de uma série nova não cria
                // outra oferta. Não deduzir exclusividade nem capacidade.
                foreach ($existingHeads as $existing) {
                    if ($this->sameOffer($existing, $data)) {
                        return $existing->id;
                    }
                }
            }

            return $this->appendOffer($db, $request, $entry, $head, $data);
        });
    }

    /** Encerramento explícito por nova versão, sem cancelar sessões já registradas. */
    public function encerrarOferta(Request $request, string $enrollmentId, string $anterior, string $inicio): string
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId, $anterior);
        $this->date($inicio);

        return $this->transaction($request, $enrollmentId, function (Connection $db, object $entry, object $year, object $person) use ($request, $anterior, $inicio): string {
            $head = $this->offerHead($db, $entry, $anterior);
            if (! $head->active) {
                $this->reject('oferta_ja_encerrada');
            }
            $this->assertWindow($db, $entry, $year, $person, $inicio, $head->valid_until, true);
            $data = $this->offerContent($head);
            $data['active'] = false;
            $data['valid_from'] = $inicio;

            return $this->appendOffer($db, $request, $entry, $head, $data);
        });
    }

    /** Resultado humano de uma ocorrência, nunca derivado da agenda. */
    public function registrarSessao(Request $request, string $enrollmentId, string $offerVersionId, string $dia, int $resultado, ?int $cancelamento, ?int $presenca, ?string $observacao = null, ?string $anterior = null): string
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId, $offerVersionId);
        if ($anterior !== null) {
            $this->uuid($anterior);
        }
        $this->date($dia);
        if ($dia > $this->today()) {
            $this->reject('dia_futuro');
        }
        if (! (($resultado === self::REALIZADA && $cancelamento === null && $presenca !== null && isset(self::PRESENCAS[$presenca]))
            || ($resultado === self::CANCELADA && $presenca === null && $cancelamento !== null && isset(self::CANCELAMENTOS[$cancelamento])))) {
            $this->reject('resultado_sessao_invalido');
        }
        if ($observacao !== null) {
            $reason = TextoPedagogico::motivo($observacao);
            if ($reason !== null) {
                $this->reject($reason);
            }
            if (mb_strlen($observacao) > 250) {
                $this->reject('texto_pedagogico_invalido');
            }
        }

        return $this->transaction($request, $enrollmentId, function (Connection $db, object $entry, object $year, object $person) use ($request, $offerVersionId, $dia, $resultado, $cancelamento, $presenca, $observacao, $anterior): string {
            $this->assertWindow($db, $entry, $year, $person, $dia, $this->nextDay($dia), false);
            $offer = $this->scopeOffers($db, $entry)->where('id', $offerVersionId)->first();
            abort_if($offer === null, 404);
            $current = $this->scopeOffers($db, $entry)->where('offer_id', $offer->offer_id)->where('valid_from', '<=', $dia)
                ->orderByDesc('revision')->first();
            if ($current?->id !== $offer->id || ! $offer->active || $dia >= $offer->valid_until
                || CarbonImmutable::parse($dia)->dayOfWeekIso !== (int) $offer->weekday) {
                $this->reject('oferta_nao_aplicavel');
            }
            $head = $this->sessionHead($db, $offer->offer_id, $dia);
            if ($resultado === self::REALIZADA) {
                $this->assertTeacher($db, $entry, $offer->staff_member_id);
            }
            $data = [
                'offer_version_id' => $offer->id, 'offer_id' => $offer->offer_id, 'session_on' => $dia,
                'outcome_code' => $resultado, 'cancellation_code' => $cancelamento, 'presence_code' => $presenca,
                'pedagogical_note' => $observacao,
            ];
            if ($head !== null && ($anterior === $head->id || $anterior === $head->previous_version_id)
                && $this->sessionContent($head) === $data) {
                return $head->id;
            }
            if ($head?->id !== $anterior) {
                $this->reject('versao_desatualizada_refaca_consulta');
            }

            return $this->insert($db, $request, $entry, self::SESSIONS, 'session_recorded', [
                'id' => Str::uuid()->toString(), ...$data, 'revision' => $this->nextRevision($head), 'previous_version_id' => $head?->id,
            ]);
        });
    }

    /**
     * Agenda e resultado do dia, com as cabeças das séries para revisão.
     * Não materializar sessões automaticamente. Sem resultado registrado
     * significa desconhecido, nunca ausência ou atendimento.
     */
    public function consultar(Request $request, string $enrollmentId, string $dia): array
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId);
        $this->date($dia);

        return $this->transaction($request, $enrollmentId, function (Connection $db, object $entry, object $year, object $person) use ($request, $dia): array {
            $available = $entry->deleted_at === null && $person->deleted_at === null && $year->deleted_at === null
                && $entry->started_at !== null && $year->start_date !== null && $year->end_date !== null
                && $dia >= $entry->started_at && $dia >= $year->start_date && $dia <= $year->end_date
                && ($entry->ended_at === null || $dia < $entry->ended_at)
                && ($entry->status === 'active' || $entry->ended_at !== null)
                && ! ($entry->ended_at === null && $db->table('enrollment_transfer_links')->where('source_enrollment_id', $entry->id)->exists());
            $heads = [];
            $sessions = [];
            // DISTINCT ON seleciona a última versão com início até o corte,
            // antes de filtrar active/fim/dia da semana: sem ressuscitar oferta.
            if ($available) {
                $offers = $this->scopeOffers($db, $entry)->where('valid_from', '<=', $dia)
                    ->selectRaw('DISTINCT ON (offer_id) *')->orderBy('offer_id')->orderByDesc('revision')->get();
                foreach ($offers as $offer) {
                    if (! $offer->active || $dia >= $offer->valid_until || CarbonImmutable::parse($dia)->dayOfWeekIso !== (int) $offer->weekday) {
                        continue;
                    }
                    $session = $this->sessionHead($db, $offer->offer_id, $dia);
                    abort_if($session !== null && $session->offer_version_id !== $offer->id, 409);
                    $sessions[] = [
                        'oferta' => $this->offerView($offer),
                        'situacao' => $session === null ? 'resultado_nao_registrado' : ((int) $session->outcome_code === self::REALIZADA ? 'realizada' : 'cancelada'),
                        'sessao' => $session === null ? null : ['id' => $session->id, 'revision' => (int) $session->revision, ...$this->sessionContent($session)],
                    ];
                }
                usort($sessions, fn (array $a, array $b): int => [$a['oferta']['start_minute'], $a['oferta']['id']] <=> [$b['oferta']['start_minute'], $b['oferta']['id']]);
            }
            // Cabeças incluem versões futuras/encerradas, sempre do vínculo.
            if ($person->deleted_at === null && $entry->deleted_at === null && $year->deleted_at === null) {
                $heads = $this->heads($db, $entry)->map(fn (object $offer): array => $this->offerView($offer))->all();
            }
            $actor = $this->authorize($request, $entry->school_id);
            app(AuditTrail::class)->record('tenant', self::AUDIT_TYPE.'.viewed', self::AUDIT_TYPE, null, null, [
                'enrollment_id' => $entry->id, 'school_id' => $entry->school_id, 'school_year_id' => $entry->school_year_id, 'day' => $dia,
            ], userId: $actor->id);

            return ['dia' => $dia, 'disponivel' => $available, 'cabecas' => $heads, 'sessoes' => $sessions];
        });
    }

    private function scopeOffers(Connection $db, object $entry): Builder
    {
        return $db->table(self::OFFERS)->where('enrollment_id', $entry->id)->where('school_id', $entry->school_id)
            ->where('school_year_id', $entry->school_year_id);
    }

    private function heads(Connection $db, object $entry): Collection
    {
        return $this->scopeOffers($db, $entry)->selectRaw('DISTINCT ON (offer_id) *')
            ->orderBy('offer_id')->orderByDesc('revision')->get();
    }

    private function offerHead(Connection $db, object $entry, string $id): object
    {
        $version = $this->scopeOffers($db, $entry)->where('id', $id)->first();
        abort_if($version === null, 404);
        $head = $this->scopeOffers($db, $entry)->where('offer_id', $version->offer_id)->orderByDesc('revision')->first();
        if ($head?->id !== $version->id) {
            $this->reject('versao_desatualizada_refaca_consulta');
        }

        return $head;
    }

    private function appendOffer(Connection $db, Request $request, object $entry, ?object $head, array $data): string
    {
        if ($head !== null && $data['valid_from'] < $head->valid_from) {
            $this->reject('oferta_retrocede_vigencia');
        }
        if ($head !== null && $db->table(self::SESSIONS)->where('offer_id', $head->offer_id)
            ->where('session_on', '>=', $data['valid_from'])->exists()) {
            $this->reject('revisao_afeta_sessao_registrada');
        }
        $id = Str::uuid()->toString();

        return $this->insert($db, $request, $entry, self::OFFERS, 'offer_recorded', [
            'id' => $id, 'offer_id' => $head?->offer_id ?? $id, 'enrollment_id' => $entry->id,
            'school_id' => $entry->school_id, 'school_year_id' => $entry->school_year_id,
            'revision' => $this->nextRevision($head), 'previous_version_id' => $head?->id, ...$data,
        ]);
    }

    private function offerContent(object $offer): array
    {
        return [
            'active' => (bool) $offer->active, 'staff_member_id' => $offer->staff_member_id, 'function_code' => (int) $offer->function_code,
            'space_code' => (int) $offer->space_code, 'weekday' => (int) $offer->weekday,
            'start_minute' => (int) $offer->start_minute, 'end_minute' => (int) $offer->end_minute,
            'valid_from' => $offer->valid_from, 'valid_until' => $offer->valid_until,
        ];
    }

    private function sameOffer(object $offer, array $data): bool
    {
        return $this->offerContent($offer) === $data;
    }

    private function offerView(object $offer): array
    {
        return ['id' => $offer->id, 'offer_id' => $offer->offer_id, 'revision' => (int) $offer->revision, ...$this->offerContent($offer)];
    }

    private function sessionHead(Connection $db, string $offerId, string $day): ?object
    {
        return $db->table(self::SESSIONS)->where('offer_id', $offerId)->where('session_on', $day)->orderByDesc('revision')->first();
    }

    private function sessionContent(object $session): array
    {
        return [
            'offer_version_id' => $session->offer_version_id, 'offer_id' => $session->offer_id, 'session_on' => $session->session_on,
            'outcome_code' => (int) $session->outcome_code,
            'cancellation_code' => $session->cancellation_code === null ? null : (int) $session->cancellation_code,
            'presence_code' => $session->presence_code === null ? null : (int) $session->presence_code,
            'pedagogical_note' => $session->pedagogical_note,
        ];
    }

    private function assertTeacher(Connection $db, object $entry, string $teacher): void
    {
        if ($db->table('staff_members')->where('id', $teacher)->where('school_id', $entry->school_id)
            ->where('role', 'teacher')->where('status', 'active')->whereNull('deleted_at')->sharedLock()->first(['id']) === null) {
            $this->reject('professor_indisponivel_na_escola');
        }
    }

    private function assertWindow(Connection $db, object $entry, object $year, object $person, string $start, string $end, bool $prospective): void
    {
        if ($entry->status !== 'active' || $entry->deleted_at !== null || $entry->ended_at !== null || $person->deleted_at !== null
            || $db->table('enrollment_transfer_links')->where('source_enrollment_id', $entry->id)->exists()) {
            $this->reject('vinculo_inativo_ou_encerrado');
        }
        if ($year->deleted_at !== null || $year->status === 'completed') {
            $this->reject('ano_letivo_indisponivel');
        }
        if ($prospective && $start < $this->today()) {
            $this->reject('inicio_retroativo_nao_permitido');
        }
        if ($entry->started_at === null || $year->start_date === null || $year->end_date === null
            || $start < $entry->started_at || $start < $year->start_date || $end <= $start || $end > $this->nextDay($year->end_date)) {
            $this->reject('periodo_fora_da_vigencia');
        }
    }

    private function nextRevision(?object $head): int
    {
        $revision = ($head === null ? 0 : (int) $head->revision) + 1;
        if ($revision > 2147483647) {
            $this->reject('limite_revisoes');
        }

        return $revision;
    }

    private function insert(Connection $db, Request $request, object $entry, string $table, string $action, array $row): string
    {
        $actor = $this->authorize($request, $entry->school_id);
        $db->table($table)->insert([...$row, 'recorded_by' => $actor->id]);
        // Somente metadados; sem presença, resultado, motivo ou observação.
        $metadata = [
            'id' => $row['id'], 'enrollment_id' => $entry->id, 'school_id' => $entry->school_id, 'school_year_id' => $entry->school_year_id,
        ] + array_intersect_key($row, array_flip(['offer_id', 'offer_version_id', 'revision', 'previous_version_id', 'valid_from', 'valid_until', 'session_on']));
        app(AuditTrail::class)->record('tenant', self::AUDIT_TYPE.'.'.$action, self::AUDIT_TYPE, $row['id'], null, $metadata, userId: $actor->id);

        return $row['id'];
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
        Gate::forUser($user)->authorize('manageHealth', [$school, $municipality]);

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
            if (! preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $value, $parts)
                || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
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
        throw ValidationException::withMessages(['sessao_aee' => $reason]);
    }
}
