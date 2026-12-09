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
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** S07: fatos funcionais de apoio; escala não é prova de atendimento. */
final class ApoioEscolarService
{
    public const NEEDS = 'school_support_needs';

    public const DECISIONS = 'school_support_decisions';

    public const ASSIGNMENTS = 'school_support_assignments';

    public const ABSENCES = 'school_support_absences';

    public const SUBSTITUTIONS = 'school_support_substitutions';

    public const AUDIT_TYPE = 'school_support_fact';

    public const LOCK_KEY = 0x5041450000000001;

    public const FUNCOES = [1 => 'Higiene', 2 => 'Alimentação', 3 => 'Locomoção', 4 => 'Comunicação', 5 => 'Organização da rotina'];

    public const EM_AVALIACAO = 1;

    public const APOIO_DEFINIDO = 2;

    public const APOIO_NAO_DEFINIDO = 3;

    public function registrarNecessidade(Request $request, string $enrollmentId, int $funcao, string $inicio, string $fim): string
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId);
        $this->date($inicio, $fim);
        $this->functionCode($funcao);

        return $this->transaction($request, $enrollmentId, function (Connection $db, object $entry, object $year, object $person) use ($request, $funcao, $inicio, $fim): string {
            $this->assertWriteWindow($db, $entry, $year, $person, $inicio, $fim, true);
            $overlap = $db->table(self::NEEDS)->where('enrollment_id', $entry->id)->where('function_code', $funcao)
                ->where('valid_from', '<', $fim)->where('valid_until', '>', $inicio)->first();
            if ($overlap !== null) {
                if ($overlap->valid_from === $inicio && $overlap->valid_until === $fim) {
                    return $overlap->id;
                }
                $this->reject('necessidade_sobreposta');
            }
            $row = [
                'id' => Str::uuid()->toString(), 'enrollment_id' => $entry->id,
                'school_id' => $entry->school_id, 'school_year_id' => $entry->school_year_id,
                'function_code' => $funcao, 'valid_from' => $inicio, 'valid_until' => $fim,
            ];

            return $this->insert($db, $request, $entry, (object) $row, self::NEEDS, 'need_registered', $row);
        });
    }

    /** Decisão separada da necessidade, cadeia imutável, cabeça esperada. */
    public function decidir(Request $request, string $enrollmentId, string $needId, ?string $anterior, int $decisao, string $inicio): string
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId, $needId);
        if ($anterior !== null) {
            $this->uuid($anterior);
        }
        $this->date($inicio);
        if (! in_array($decisao, [self::EM_AVALIACAO, self::APOIO_DEFINIDO, self::APOIO_NAO_DEFINIDO], true)) {
            $this->reject('decisao_invalida');
        }

        return $this->transaction($request, $enrollmentId, function (Connection $db, object $entry, object $year, object $person) use ($request, $needId, $anterior, $decisao, $inicio): string {
            $need = $this->need($db, $entry, $needId);
            $this->assertNeedWindow($db, $entry, $year, $person, $need, $inicio, $this->nextDay($inicio), true);
            $head = $this->head($db, self::DECISIONS, $needId);
            $this->assertHead($head, $anterior);
            if ($head !== null && $inicio < $head->effective_on) {
                $this->reject('decisao_retrocede_vigencia');
            }
            if ($head !== null && (int) $head->decision_code === $decisao && $head->effective_on === $inicio) {
                return $head->id;
            }

            return $this->insert($db, $request, $entry, $need, self::DECISIONS, 'decision_registered', [
                'id' => Str::uuid()->toString(), 'need_id' => $needId, 'revision' => $this->nextRevision($head),
                'previous_version_id' => $head?->id, 'decision_code' => $decisao, 'effective_on' => $inicio,
            ]);
        });
    }

    /**
     * Escala explícita por função, sem atribuir exclusividade à pessoa.
     * Nova versão substitui as anteriores desde seu início; NULL retira
     * a escala, sem reviver uma atribuição anterior após o fim.
     */
    public function atribuir(Request $request, string $enrollmentId, string $needId, string $decisionId, ?string $anterior, ?string $staffId, string $inicio, string $fim): string
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId, $needId, $decisionId);
        foreach ([$anterior, $staffId] as $id) {
            if ($id !== null) {
                $this->uuid($id);
            }
        }
        $this->date($inicio, $fim);

        return $this->transaction($request, $enrollmentId, function (Connection $db, object $entry, object $year, object $person) use ($request, $needId, $decisionId, $anterior, $staffId, $inicio, $fim): string {
            $need = $this->need($db, $entry, $needId);
            $this->assertNeedWindow($db, $entry, $year, $person, $need, $inicio, $fim, true);
            $decision = $this->decisionAt($db, $needId, $inicio);
            if ($decision === null || $decision->id !== $decisionId || (int) $decision->decision_code !== self::APOIO_DEFINIDO) {
                $this->reject('decisao_de_apoio_exigida');
            }
            $head = $this->head($db, self::ASSIGNMENTS, $needId);
            $this->assertHead($head, $anterior);
            if ($head !== null && $inicio < $head->valid_from) {
                $this->reject('atribuicao_retrocede_vigencia');
            }
            if ($staffId !== null) {
                $this->assertStaff($db, $entry->school_id, $staffId);
            }
            if ($head !== null && $head->decision_id === $decisionId && $head->staff_member_id === $staffId
                && $head->valid_from === $inicio && $head->valid_until === $fim) {
                return $head->id;
            }

            return $this->insert($db, $request, $entry, $need, self::ASSIGNMENTS, 'assignment_registered', [
                'id' => Str::uuid()->toString(), 'need_id' => $needId, 'decision_id' => $decisionId,
                'revision' => $this->nextRevision($head), 'previous_version_id' => $head?->id, 'staff_member_id' => $staffId,
                'valid_from' => $inicio, 'valid_until' => $fim,
            ]);
        });
    }

    /** Ausência explícita de titular ou substituto vigente, por escola/profissional/dia. */
    public function registrarAusencia(Request $request, string $enrollmentId, string $needId, string $assignmentId, string $dia, ?string $professionalId = null): string
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId, $needId, $assignmentId);
        if ($professionalId !== null) {
            $this->uuid($professionalId);
        }
        $this->date($dia);

        return $this->transaction($request, $enrollmentId, function (Connection $db, object $entry, object $year, object $person) use ($request, $needId, $assignmentId, $dia, $professionalId): string {
            $need = $this->need($db, $entry, $needId);
            $this->assertDailyWrite($db, $entry, $year, $person, $need, $dia);
            $assignment = $this->applicableAssignment($db, $needId, $assignmentId, $dia);
            $staff = $professionalId ?? $assignment->staff_member_id;
            if ($staff !== $assignment->staff_member_id) {
                $substitute = $this->substitutionAt($db, $assignmentId, $dia);
                if ($substitute === null || $substitute->substitute_staff_member_id !== $staff) {
                    $this->reject('profissional_nao_atribuido_no_dia');
                }
            }
            $existing = $this->absence($db, $entry->school_id, $staff, $dia);
            if ($existing !== null) {
                return $existing->id;
            }

            return $this->insert($db, $request, $entry, $need, self::ABSENCES, 'absence_registered', [
                'id' => Str::uuid()->toString(), 'assignment_id' => $assignmentId,
                'staff_member_id' => $staff, 'school_id' => $entry->school_id, 'absent_on' => $dia,
            ], $dia);
        });
    }

    /** Substituição versionada por atribuição/dia, com ausência expressa do titular. */
    public function substituir(Request $request, string $enrollmentId, string $needId, string $assignmentId, string $substituteId, string $dia, ?string $anterior = null): string
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId, $needId, $assignmentId, $substituteId);
        if ($anterior !== null) {
            $this->uuid($anterior);
        }
        $this->date($dia);

        return $this->transaction($request, $enrollmentId, function (Connection $db, object $entry, object $year, object $person) use ($request, $needId, $assignmentId, $substituteId, $dia, $anterior): string {
            $need = $this->need($db, $entry, $needId);
            $this->assertDailyWrite($db, $entry, $year, $person, $need, $dia);
            $assignment = $this->applicableAssignment($db, $needId, $assignmentId, $dia);
            $absence = $this->absence($db, $entry->school_id, $assignment->staff_member_id, $dia);
            if ($absence === null) {
                $this->reject('ausencia_registrada_exigida');
            }
            if ($assignment->staff_member_id === $substituteId || $this->absence($db, $entry->school_id, $substituteId, $dia) !== null) {
                $this->reject('substituto_indisponivel');
            }
            $this->assertStaff($db, $entry->school_id, $substituteId);
            $existing = $this->substitutionAt($db, $assignmentId, $dia);
            if ($existing !== null && $existing->substitute_staff_member_id === $substituteId
                && ($existing->id === $anterior || $existing->previous_version_id === $anterior)) {
                return $existing->id;
            }
            $this->assertHead($existing, $anterior);

            return $this->insert($db, $request, $entry, $need, self::SUBSTITUTIONS, 'substitution_registered', [
                'id' => Str::uuid()->toString(), 'assignment_id' => $assignmentId,
                'absence_id' => $absence->id, 'substitute_staff_member_id' => $substituteId, 'service_on' => $dia,
                'revision' => $this->nextRevision($existing), 'previous_version_id' => $existing?->id,
            ], $dia);
        });
    }

    /**
     * Leitura diária por vínculo e função. Sem inferir presença, atendimento,
     * diagnóstico, exclusividade ou ausência de necessidade. Não consultar
     * folha de frequência ou cadastro clínico.
     */
    public function cobertura(Request $request, string $enrollmentId, string $dia): array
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
            $result = [];
            foreach (array_keys(self::FUNCOES) as $function) {
                $need = $available ? $db->table(self::NEEDS)->where('enrollment_id', $entry->id)
                    ->where('school_id', $entry->school_id)->where('school_year_id', $entry->school_year_id)->where('function_code', $function)
                    ->where('valid_from', '<=', $dia)->where('valid_until', '>', $dia)->first() : null;
                $result[$function] = $available
                    ? $this->coverageFor($db, $entry, $need, $dia)
                    : $this->result('vinculo_ou_ano_fora_do_recorte', true);
            }
            $actor = $this->authorize($request, $entry->school_id);
            app(AuditTrail::class)->record('tenant', self::AUDIT_TYPE.'.viewed', self::AUDIT_TYPE, null, null, [
                'enrollment_id' => $entry->id, 'school_id' => $entry->school_id, 'school_year_id' => $entry->school_year_id, 'day' => $dia,
            ], userId: $actor->id);

            return ['dia' => $dia, 'prova_atendimento' => false, 'funcoes' => $result];
        });
    }

    private function coverageFor(Connection $db, object $entry, ?object $need, string $day): array
    {
        if ($need === null) {
            return $this->result('necessidade_nao_registrada', true);
        }
        $decision = $this->decisionAt($db, $need->id, $day);
        if ($decision === null || (int) $decision->decision_code === self::EM_AVALIACAO) {
            return $this->result('decisao_pendente', true, $need);
        }
        if ((int) $decision->decision_code !== self::APOIO_DEFINIDO) {
            return $this->result('apoio_nao_definido_na_decisao', true, $need, $decision);
        }
        $assignment = $this->assignmentAt($db, $need->id, $day);
        if ($assignment === null || $assignment->valid_until <= $day || $assignment->decision_id !== $decision->id || $assignment->staff_member_id === null) {
            return $this->result('profissional_nao_atribuido', true, $need, $decision);
        }
        $absence = $this->absence($db, $entry->school_id, $assignment->staff_member_id, $day);
        if ($absence === null) {
            if (! $this->staffAvailable($db, $entry->school_id, $assignment->staff_member_id)) {
                return $this->result('cadastro_profissional_indisponivel', true, $need, $decision, $assignment);
            }

            return $this->result('atribuicao_registrada_sem_ausencia_registrada', false, $need, $decision, $assignment);
        }
        $replacement = $this->substitutionAt($db, $assignment->id, $day);
        if ($replacement === null) {
            return $this->result('ausencia_sem_substituicao', true, $need, $decision, $assignment, $absence);
        }
        if ($this->absence($db, $entry->school_id, $replacement->substitute_staff_member_id, $day) !== null
            || ! $this->staffAvailable($db, $entry->school_id, $replacement->substitute_staff_member_id)) {
            return $this->result('substituto_indisponivel', true, $need, $decision, $assignment, $absence, $replacement);
        }

        return $this->result('substituicao_registrada', false, $need, $decision, $assignment, $absence, $replacement);
    }

    private function result(string $state, bool $pending, ?object $need = null, ?object $decision = null, ?object $assignment = null, ?object $absence = null, ?object $replacement = null): array
    {
        return [
            'situacao' => $state, 'pendencia' => $pending,
            'necessidade_id' => $need?->id, 'decisao_id' => $decision?->id,
            'atribuicao_id' => $assignment?->id, 'ausencia_id' => $absence?->id, 'substituicao_id' => $replacement?->id,
        ];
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

    private function need(Connection $db, object $entry, string $id): object
    {
        $need = $db->table(self::NEEDS)->where('id', $id)->where('enrollment_id', $entry->id)
            ->where('school_id', $entry->school_id)->where('school_year_id', $entry->school_year_id)->first();
        abort_if($need === null, 404);

        return $need;
    }

    private function head(Connection $db, string $table, string $needId): ?object
    {
        // Imutável: sem FOR UPDATE nas versões; a trava consultiva e os
        // pais serializam INSERTs, inclusive pelo trigger em DML direto.
        return $db->table($table)->where('need_id', $needId)->orderByDesc('revision')->first();
    }

    private function decisionAt(Connection $db, string $needId, string $day): ?object
    {
        return $db->table(self::DECISIONS)->where('need_id', $needId)->where('effective_on', '<=', $day)
            ->orderByDesc('effective_on')->orderByDesc('revision')->first();
    }

    private function assignmentAt(Connection $db, string $needId, string $day): ?object
    {
        return $db->table(self::ASSIGNMENTS)->where('need_id', $needId)->where('valid_from', '<=', $day)
            ->orderByDesc('valid_from')->orderByDesc('revision')->first();
    }

    private function applicableAssignment(Connection $db, string $needId, string $id, string $day): object
    {
        $assignment = $this->assignmentAt($db, $needId, $day);
        $decision = $this->decisionAt($db, $needId, $day);
        if ($assignment === null || $assignment->id !== $id || $assignment->staff_member_id === null || $assignment->valid_until <= $day
            || $decision === null || (int) $decision->decision_code !== self::APOIO_DEFINIDO || $decision->id !== $assignment->decision_id) {
            $this->reject('atribuicao_nao_aplicavel');
        }

        return $assignment;
    }

    private function substitutionAt(Connection $db, string $assignmentId, string $day): ?object
    {
        return $db->table(self::SUBSTITUTIONS)->where('assignment_id', $assignmentId)
            ->where('service_on', $day)->orderByDesc('revision')->first();
    }

    private function absence(Connection $db, string $school, string $staff, string $day): ?object
    {
        return $db->table(self::ABSENCES)->where('school_id', $school)->where('staff_member_id', $staff)->where('absent_on', $day)->first();
    }

    private function staffAvailable(Connection $db, string $school, string $staff): bool
    {
        return $db->table('staff_members')->where('id', $staff)->where('school_id', $school)
            ->where('status', 'active')->whereNull('deleted_at')->sharedLock()->first(['id']) !== null;
    }

    private function assertStaff(Connection $db, string $school, string $staff): void
    {
        if (! $this->staffAvailable($db, $school, $staff)) {
            $this->reject('profissional_indisponivel_na_escola');
        }
    }

    private function assertWriteWindow(Connection $db, object $entry, object $year, object $person, string $start, string $end, bool $prospective): void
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
            || $start < $entry->started_at || $start < $year->start_date || $end <= $start
            || $end > $this->nextDay($year->end_date)) {
            $this->reject('periodo_fora_da_vigencia');
        }
    }

    private function assertNeedWindow(Connection $db, object $entry, object $year, object $person, object $need, string $start, string $end, bool $prospective): void
    {
        $this->assertWriteWindow($db, $entry, $year, $person, $start, $end, $prospective);
        if ($start < $need->valid_from || $end > $need->valid_until) {
            $this->reject('periodo_fora_da_necessidade');
        }
    }

    private function assertDailyWrite(Connection $db, object $entry, object $year, object $person, object $need, string $day): void
    {
        if ($day > $this->today()) {
            $this->reject('dia_futuro');
        }
        $this->assertNeedWindow($db, $entry, $year, $person, $need, $day, $this->nextDay($day), false);
    }

    private function assertHead(?object $head, ?string $expected): void
    {
        if ($head?->id !== ($expected === null ? null : strtolower($expected))) {
            $this->reject('versao_desatualizada_refaca_consulta');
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

    private function insert(Connection $db, Request $request, object $entry, object $need, string $table, string $action, array $row, ?string $day = null): string
    {
        $actor = $this->authorize($request, $entry->school_id);
        $db->table($table)->insert([...$row, 'recorded_by' => $actor->id]);
        // Allowlist explícita: nem decisão, nem profissional, nem texto.
        $metadata = [
            'id' => $row['id'], 'enrollment_id' => $entry->id, 'school_id' => $entry->school_id,
            'school_year_id' => $entry->school_year_id, 'function_code' => (int) $need->function_code,
            'need_id' => $need->id,
        ] + array_intersect_key($row, array_flip(['revision', 'previous_version_id', 'decision_id', 'assignment_id', 'absence_id', 'valid_from', 'valid_until', 'effective_on']));
        if ($day !== null) {
            $metadata['day'] = $day;
        }
        app(AuditTrail::class)->record('tenant', self::AUDIT_TYPE.'.'.$action, self::AUDIT_TYPE, $row['id'], null, $metadata, userId: $actor->id);

        return $row['id'];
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

    private function functionCode(int $function): void
    {
        if (! isset(self::FUNCOES[$function])) {
            $this->reject('funcao_invalida');
        }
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
        throw ValidationException::withMessages(['apoio_escolar' => $reason]);
    }
}
