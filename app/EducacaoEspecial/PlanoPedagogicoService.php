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

/** S06: planejamento pedagógico, não estado cadastral, diagnóstico ou atendimento. */
final class PlanoPedagogicoService
{
    public const TABLE = 'special_education_pedagogical_versions';

    public const AUDIT_TYPE = 'special_education_pedagogical_version';

    public const ESTUDO_DE_CASO = 1;

    public const PEI = 2;

    // Bigint reservado a S06 (PEI), distinto das travas PNAE e alfabetização.
    public const LOCK_KEY = 0x5045490000000001;

    private const TEXTS = ['barriers', 'accessibility_resources', 'objectives', 'strategies'];

    private const PARTICIPANTS = ['aee_teacher_participated', 'regular_teacher_participated', 'coordination_participated', 'family_informed'];

    private const CONTENT = ['valid_from', 'review_due_on', 'review_interval_days', ...self::TEXTS, ...self::PARTICIPANTS];

    /**
     * Uma cadeia por vínculo e tipo. Para revisar, apresentar a cabeça
     * conhecida. Não sobrescrever conteúdo nem interromper plano vigente
     * enquanto uma revisão ainda é rascunho.
     */
    public function salvarRascunho(Request $request, string $enrollmentId, int $tipo, ?string $anterior, string $inicio, int $periodicidade, array $conteudo): string
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId);
        $this->kind($tipo);
        if ($anterior !== null) {
            $this->uuid($anterior);
        }
        $this->date($inicio);
        if ($periodicidade < 1 || $periodicidade > 365) {
            $this->reject('periodicidade_invalida');
        }
        $data = [
            'valid_from' => $inicio,
            'review_due_on' => CarbonImmutable::parse($inicio)->addDays($periodicidade)->toDateString(),
            'review_interval_days' => $periodicidade,
            ...$this->content($conteudo),
        ];

        return $this->transaction($request, $enrollmentId, $tipo, function (Connection $db, object $entry, object $year, object $student, ?object $head, ?object $effective) use ($request, $anterior, $data, $tipo): string {
            $this->assertHead($head, $anterior);
            $this->assertAvailable($db, $entry, $year, $student, $data, $effective);
            if ($head !== null && $head->status === 'draft' && $this->sameContent($head, $data)) {
                return $head->id;
            }

            return $this->append($db, $request, $entry, $tipo, $head, 'draft', $data, null);
        });
    }

    /** Publicação de uma cabeça rascunho: cópia exata, nunca UPDATE. */
    public function tornarVigente(Request $request, string $enrollmentId, int $tipo, string $rascunho): string
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId, $rascunho);
        $this->kind($tipo);

        return $this->transaction($request, $enrollmentId, $tipo, function (Connection $db, object $entry, object $year, object $student, ?object $head, ?object $effective) use ($request, $tipo, $rascunho): string {
            if ($head !== null && $head->status === 'active' && $head->previous_version_id === $rascunho) {
                return $head->id;
            }
            $this->assertHead($head, $rascunho);
            if ($head === null || $head->status !== 'draft') {
                $this->reject('rascunho_exigido');
            }
            $data = $this->copyContent($head);
            $this->assertAvailable($db, $entry, $year, $student, $data, $effective);
            // Não programar vigências futuras nem backfill neste contrato:
            // se mudou o dia, registrar novo rascunho com a data correta.
            if ($data['valid_from'] !== $this->today()) {
                $this->reject('vigencia_exige_inicio_hoje');
            }
            if (! $data['coordination_participated'] || (! $data['aee_teacher_participated'] && ! $data['regular_teacher_participated'])) {
                $this->reject('participacao_pedagogica_nao_registrada');
            }

            return $this->append($db, $request, $entry, $tipo, $head, 'active', $data, null);
        });
    }

    /** Fim exclusivo. Pode regularizar a cadeia da origem após transferência. */
    public function encerrar(Request $request, string $enrollmentId, int $tipo, string $anterior, string $fim): string
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId, $anterior);
        $this->kind($tipo);
        $this->date($fim);

        return $this->transaction($request, $enrollmentId, $tipo, function (Connection $db, object $entry, object $year, object $student, ?object $head, ?object $effective) use ($request, $tipo, $anterior, $fim): string {
            if ($head !== null && $head->status === 'closed' && $head->previous_version_id === $anterior && $head->closed_on === $fim) {
                return $head->id;
            }
            $this->assertHead($head, $anterior);
            if ($head === null || $head->status === 'closed') {
                $this->reject('cadeia_ja_encerrada');
            }
            if ($year->end_date === null || $entry->started_at === null || $fim < $entry->started_at
                || $fim > $this->today() || $fim > CarbonImmutable::parse($year->end_date)->addDay()->toDateString()
                || ($entry->ended_at !== null && $fim > $entry->ended_at)
                || ($effective !== null && $fim < $this->effectiveDate($effective))) {
                $this->reject('fim_fora_da_vigencia');
            }

            return $this->append($db, $request, $entry, $tipo, $head, 'closed', $this->copyContent($head), $fim);
        });
    }

    /**
     * Leitura nominal restrita para a futura tela. A cabeça pode ser
     * rascunho; vigente é o último fato não rascunho aplicável hoje,
     * recortado pela vigência atual do vínculo. Não inventa atendimento.
     * Não expõe autores; consulta auditada inclusive quando vazia.
     */
    public function consultar(Request $request, string $enrollmentId, int $tipo): array
    {
        $this->authenticate($request);
        $this->uuid($enrollmentId);
        $this->kind($tipo);

        return $this->transaction($request, $enrollmentId, $tipo, function (Connection $db, object $entry, object $year, object $student, ?object $head, ?object $effective) use ($request, $tipo): array {
            $hoje = $this->today();
            $vigente = $effective !== null && $effective->status === 'active'
                && $effective->valid_from <= $hoje && $year->start_date !== null && $year->end_date !== null
                && $hoje >= $year->start_date && $hoje <= $year->end_date
                && $year->deleted_at === null && $year->status !== 'completed'
                && $entry->deleted_at === null && $student->deleted_at === null
                && $entry->status === 'active' && $entry->started_at !== null && $entry->started_at <= $hoje
                && ($entry->ended_at === null || $entry->ended_at > $hoje)
                && ! $db->table('enrollment_transfer_links')->where('source_enrollment_id', $entry->id)->exists()
                ? $effective : null;
            $actor = $this->authorize($request, $entry->school_id);
            $this->audit('viewed', $entry, $tipo, $head, $actor);

            return ['cabeca' => $this->view($head), 'vigente' => $this->view($vigente)];
        });
    }

    private function transaction(Request $request, string $id, int $tipo, callable $operation): mixed
    {
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $request, $id, $tipo, $operation): mixed {
            $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [self::LOCK_KEY]);
            [$entry, $year, $student] = $this->lockEnrollment($db, $request, $id);
            $this->authorize($request, $entry->school_id);
            $chain = $db->table(self::TABLE)->where('enrollment_id', $entry->id)
                ->where('school_id', $entry->school_id)->where('school_year_id', $entry->school_year_id)->where('kind', $tipo);
            // Versões não admitem UPDATE nem têm privilégio UPDATE para o
            // papel web: não usar FOR UPDATE nelas. A trava consultiva e a
            // linha do vínculo serializam leitura/inserção; o trigger repete
            // o protocolo, a FK/unique impede bifurcação mesmo em DML direto.
            $head = (clone $chain)->orderByDesc('revision')->first();
            $effective = (clone $chain)->where('status', '<>', 'draft')->orderByDesc('revision')->first();

            return $operation($db, $entry, $year, $student, $head, $effective);
        }, 3);
    }

    private function lockEnrollment(Connection $db, Request $request, string $id): array
    {
        $initial = $db->table('student_enrollments')->where('id', $id)->first(['student_id', 'school_id', 'school_year_id']);
        abort_if($initial === null, 404);
        $this->authorize($request, $initial->school_id);
        // Mesma ordem de EstadoEducacaoEspecialService/movimentação.
        $year = $db->table('school_years')->where('id', $initial->school_year_id)->sharedLock()
            ->first(['id', 'start_date', 'end_date', 'status', 'deleted_at']);
        $student = $db->table('students')->where('id', $initial->student_id)->lockForUpdate()->first(['id', 'deleted_at']);
        $entry = $db->table('student_enrollments')->where('id', $id)->lockForUpdate()
            ->first(['id', 'student_id', 'school_id', 'school_year_id', 'status', 'started_at', 'ended_at', 'deleted_at']);
        abort_if($year === null || $student === null || $entry === null, 404);
        if ($entry->student_id !== $initial->student_id || $entry->school_id !== $initial->school_id || $entry->school_year_id !== $initial->school_year_id) {
            $this->reject('escopo_alterado_refaca_consulta');
        }

        return [$entry, $year, $student];
    }

    private function assertAvailable(Connection $db, object $entry, object $year, object $student, array $data, ?object $effective): void
    {
        if ($entry->status !== 'active' || $entry->deleted_at !== null || $entry->ended_at !== null || $student->deleted_at !== null
            || $db->table('enrollment_transfer_links')->where('source_enrollment_id', $entry->id)->exists()) {
            $this->reject('vinculo_inativo_ou_encerrado');
        }
        if ($year->deleted_at !== null || $year->status === 'completed') {
            $this->reject('ano_letivo_indisponivel');
        }
        if ($data['valid_from'] < $this->today()) {
            $this->reject('inicio_retroativo_nao_permitido');
        }
        if ($entry->started_at === null || $year->start_date === null || $year->end_date === null
            || $data['valid_from'] < $entry->started_at || $data['valid_from'] < $year->start_date || $data['review_due_on'] > $year->end_date
            || ($effective !== null && $data['valid_from'] < $this->effectiveDate($effective))) {
            $this->reject('inicio_ou_revisao_fora_da_vigencia');
        }
    }

    private function effectiveDate(object $row): string
    {
        return $row->status === 'closed' ? $row->closed_on : $row->valid_from;
    }

    private function assertHead(?object $head, ?string $expected): void
    {
        if ($head?->id !== ($expected === null ? null : strtolower($expected))) {
            $this->reject('versao_desatualizada_refaca_consulta');
        }
    }

    private function append(Connection $db, Request $request, object $entry, int $tipo, ?object $head, string $status, array $data, ?string $fim): string
    {
        $revision = ($head === null ? 0 : (int) $head->revision) + 1;
        if ($revision > 2147483647) {
            $this->reject('limite_revisoes_plano');
        }
        $actor = $this->authorize($request, $entry->school_id);
        $id = (string) Str::uuid();
        $row = [
            'id' => $id, 'enrollment_id' => $entry->id, 'school_id' => $entry->school_id,
            'school_year_id' => $entry->school_year_id, 'kind' => $tipo, 'revision' => $revision,
            'previous_version_id' => $head?->id, 'status' => $status,
            ...$data, 'closed_on' => $fim, 'recorded_by' => $actor->id,
        ];
        $db->table(self::TABLE)->insert($row);
        $this->audit(match ($status) {
            'active' => 'activated',
            'closed' => 'closed',
            default => 'drafted',
        }, $entry, $tipo, (object) $row, $actor);

        return $id;
    }

    private function content(array $input): array
    {
        // Lista fechada. Sem chaves clínicas, anexos, listas de nomes ou
        // texto de participação familiar. Validar antes de qualquer insert.
        $keys = [...self::TEXTS, ...self::PARTICIPANTS];
        if (array_diff(array_keys($input), $keys) !== [] || array_diff($keys, array_keys($input)) !== []) {
            $this->reject('campos_pedagogicos_invalidos');
        }
        $data = [];
        foreach (self::TEXTS as $field) {
            $value = $input[$field];
            if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || mb_strlen($value) < 3 || mb_strlen($value) > 500
                || preg_match('/\A[\s\p{Z}]|[\s\p{Z}]\z|\p{Cc}|\p{Zl}|\p{Zp}/u', $value) !== 0) {
                $this->reject('texto_pedagogico_invalido');
            }
            if (preg_match('/\b(?:cid|icd|diagn[oó]stic[oa]s?|laudos?|medica[mç][\p{L}]*|medicamentos?|rem[eé]dios?|prescri[çc][aã]o|receitu[aá]rios?|cl[ií]nic[oa]s?|patologias?|doen[çc]as?|autismo|autista|tea|tdah|transtornos?|terapias?|psiqui[aá]tric[oa]s?)\b|\b[0-9]+(?:[.,][0-9]+)?\s*(?:mg|mcg|ml|µg)\b/iu', $value) !== 0
                || preg_match('/\b[A-Z][0-9]{2}(?:[.,][0-9A-Z]{1,4})?\b/u', $value) !== 0) {
                $this->reject('conteudo_clinico_nao_permitido');
            }
            $data[$field] = $value;
        }
        foreach (self::PARTICIPANTS as $field) {
            if (! is_bool($input[$field])) {
                $this->reject('participacao_invalida');
            }
            $data[$field] = $input[$field];
        }

        return $data;
    }

    private function copyContent(object $row): array
    {
        $data = array_intersect_key((array) $row, array_flip(self::CONTENT));
        $data['review_interval_days'] = (int) $data['review_interval_days'];
        // PDO PostgreSQL entrega booleanos como bool.
        foreach (self::PARTICIPANTS as $field) {
            $data[$field] = (bool) $data[$field];
        }

        return $data;
    }

    private function sameContent(object $row, array $data): bool
    {
        $previous = $this->copyContent($row);

        return array_replace($previous, $data) === $previous;
    }

    private function view(?object $row): ?array
    {
        return $row === null ? null : [
            'id' => $row->id, 'kind' => (int) $row->kind, 'revision' => (int) $row->revision,
            'previous_version_id' => $row->previous_version_id, 'status' => $row->status,
            ...$this->copyContent($row), 'closed_on' => $row->closed_on,
        ];
    }

    private function authenticate(Request $request): array
    {
        $context = app(TenantContext::class)->current();
        $municipality = $context?->fresh();
        $actor = $request->user()?->fresh();
        // Mesma política de EstadoEducacaoEspecialService: 2FA recente
        // real para TODAS as operações sensíveis, não só publicação.
        abort_unless($municipality instanceof Municipality && $municipality->status === 'active'
            && $municipality->db_key === $context->db_key
            && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $actor instanceof User && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);

        return [$municipality, $actor];
    }

    private function authorize(Request $request, string $schoolId): User
    {
        [$municipality, $actor] = $this->authenticate($request);
        $school = School::query()->where('status', 'active')->findOrFail($schoolId, ['id', 'status']);
        Gate::forUser($actor)->authorize('manageHealth', [$school, $municipality]);

        return $actor;
    }

    private function audit(string $action, object $entry, int $tipo, ?object $row, User $actor): void
    {
        // Sem textos, participantes, pessoa, estado cadastral ou diagnóstico.
        $metadata = [
            'enrollment_id' => $entry->id, 'school_id' => $entry->school_id,
            'school_year_id' => $entry->school_year_id, 'kind' => $tipo,
        ];
        if ($row !== null) {
            $metadata += [
                'id' => $row->id, 'revision' => (int) $row->revision,
                'previous_version_id' => $row->previous_version_id, 'status' => $row->status,
                'valid_from' => $row->valid_from, 'review_due_on' => $row->review_due_on, 'closed_on' => $row->closed_on,
            ];
        }
        app(AuditTrail::class)->record('tenant', self::AUDIT_TYPE.'.'.$action, self::AUDIT_TYPE, $row?->id, null, $metadata, userId: $actor->id);
    }

    private function today(): string
    {
        return today('America/Sao_Paulo')->toDateString();
    }

    private function date(string $value): void
    {
        if (! preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $this->reject('data_invalida');
        }
    }

    private function uuid(string ...$ids): void
    {
        foreach ($ids as $id) {
            abort_unless(Str::isUuid($id), 404);
        }
    }

    private function kind(int $kind): void
    {
        if (! in_array($kind, [self::ESTUDO_DE_CASO, self::PEI], true)) {
            $this->reject('tipo_plano_invalido');
        }
    }

    private function reject(string $reason): never
    {
        throw ValidationException::withMessages(['plano_pedagogico' => $reason]);
    }
}
