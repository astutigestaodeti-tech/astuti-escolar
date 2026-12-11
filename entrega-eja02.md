`database/migrations/tenant/2026_12_11_000097_create_student_eja_completion_versions.php`

```
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
CREATE TABLE eja_completion_policies (
    id uuid PRIMARY KEY,
    version integer NOT NULL UNIQUE CHECK (version > 0),
    inep_stage_code integer NOT NULL CHECK (inep_stage_code = 70),
    required_minutes integer NOT NULL CHECK (required_minutes >= 96000),
    confirmation_role varchar(24) NOT NULL CHECK (
        confirmation_role IN ('school_director', 'school_secretary', 'both')
    ),
    normative_reference varchar(1000) NOT NULL CHECK (
        char_length(btrim(normative_reference)) BETWEEN 10 AND 1000
    ),
    curricular_requirements jsonb NOT NULL CHECK (
        jsonb_typeof(curricular_requirements) = 'array'
        AND jsonb_array_length(curricular_requirements) > 0
    ),
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (id, inep_stage_code, required_minutes)
);

COMMENT ON TABLE eja_completion_policies IS
    'Configuração normativa própria do município, versionada por INSERT. Ausência de política impede confirmação.';

COMMENT ON COLUMN eja_completion_policies.required_minutes IS
    'Carga mínima em minutos de hora-relógio. Piso nacional de 96000 minutos para o segundo segmento.';

COMMENT ON COLUMN eja_completion_policies.confirmation_role IS
    'Autoridade escolar prevista na regulamentação municipal, sempre com escopo na própria escola.';

COMMENT ON COLUMN eja_completion_policies.curricular_requirements IS
    'Unidades curriculares distintas e identificáveis, aprovadas pela rede municipal.';

CREATE TABLE student_eja_completion_versions (
    id uuid PRIMARY KEY,
    student_id uuid NOT NULL REFERENCES students(id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    school_id uuid NOT NULL REFERENCES schools(id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    school_year_id uuid NOT NULL REFERENCES school_years(id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    student_enrollment_id uuid NOT NULL,
    policy_id uuid NOT NULL,
    inep_stage_code integer NOT NULL CHECK (inep_stage_code = 70),
    version integer NOT NULL CHECK (version > 0),
    previous_version_id uuid,
    previous_version_number integer GENERATED ALWAYS AS (
        CASE WHEN version > 1 THEN version - 1 ELSE NULL END
    ) STORED,
    decision varchar(20) NOT NULL CHECK (
        decision IN ('reconhecida', 'nao_reconhecida')
    ),
    required_minutes integer NOT NULL CHECK (
        required_minutes >= 96000
    ),
    recognized_minutes integer NOT NULL CHECK (
        recognized_minutes >= 0
    ),
    completed_on date,
    recognized_units jsonb NOT NULL CHECK (
        jsonb_typeof(recognized_units) = 'array'
    ),
    evidence_sha256 char(64) NOT NULL CHECK (
        evidence_sha256 COLLATE "C" ~ '^[0-9a-f]{64}$'
    ),
    reason_code varchar(32) NOT NULL CHECK (
        reason_code IN (
            'integralizacao_confirmada',
            'carga_insuficiente',
            'evidencia_pendente',
            'revisao_academica'
        )
    ),
    confirmed_by uuid NOT NULL,
    confirmed_at timestamptz NOT NULL DEFAULT clock_timestamp(),

    UNIQUE (student_id, version),
    UNIQUE (id, student_id, version),
    UNIQUE (previous_version_id),

    FOREIGN KEY (
        student_enrollment_id, school_id, student_id, school_year_id
    ) REFERENCES student_enrollments (
        id, school_id, student_id, school_year_id
    ) ON DELETE RESTRICT ON UPDATE RESTRICT,

    FOREIGN KEY (
        policy_id, inep_stage_code, required_minutes
    ) REFERENCES eja_completion_policies (
        id, inep_stage_code, required_minutes
    ) ON DELETE RESTRICT ON UPDATE RESTRICT,

    FOREIGN KEY (
        previous_version_id, student_id, previous_version_number
    ) REFERENCES student_eja_completion_versions (
        id, student_id, version
    ) ON DELETE RESTRICT ON UPDATE RESTRICT,

    CHECK (
        (version = 1 AND previous_version_id IS NULL)
        OR
        (version > 1 AND previous_version_id IS NOT NULL)
    ),

    CHECK (
        (
            decision = 'reconhecida'
            AND recognized_minutes >= required_minutes
            AND completed_on IS NOT NULL
            AND isfinite(completed_on)
            AND jsonb_array_length(recognized_units) > 0
            AND reason_code = 'integralizacao_confirmada'
        )
        OR
        (
            decision = 'nao_reconhecida'
            AND completed_on IS NULL
            AND reason_code IN (
                'carga_insuficiente',
                'evidencia_pendente',
                'revisao_academica'
            )
        )
    ),

    CHECK (
        reason_code <> 'carga_insuficiente'
        OR recognized_minutes < required_minutes
    ),

    CHECK (
        (jsonb_array_length(recognized_units) = 0)
        = (recognized_minutes = 0)
    )
);

CREATE INDEX student_eja_completion_school_student_idx
    ON student_eja_completion_versions(school_id, student_id, version DESC);

CREATE INDEX student_eja_completion_enrollment_idx
    ON student_eja_completion_versions(student_enrollment_id);

COMMENT ON TABLE student_eja_completion_versions IS
    'Decisão acadêmica individual de integralização da EJA, independente da emissão de certificado. Revisões somente por INSERT.';

COMMENT ON COLUMN student_eja_completion_versions.policy_id IS
    'Referência à versão imutável da norma e dos requisitos curriculares municipais aplicados.';

COMMENT ON COLUMN student_eja_completion_versions.recognized_units IS
    'Unidades curriculares reconhecidas, referências administrativas e hashes das fontes. Proibidos textos pessoais, clínicos ou pedagógicos livres.';

COMMENT ON COLUMN student_eja_completion_versions.evidence_sha256 IS
    'SHA-256 semântico calculado sobre a política, a decisão e as evidências estruturadas. Não equivale a assinatura digital.';

CREATE FUNCTION protect_eja_completion_version()
RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Registro versionado da EJA é imutável.'
        USING ERRCODE = '23514';
END;
$$;

CREATE TRIGGER eja_completion_policy_immutable
    BEFORE UPDATE OR DELETE ON eja_completion_policies
    FOR EACH STATEMENT
    EXECUTE FUNCTION protect_eja_completion_version();

CREATE TRIGGER student_eja_completion_immutable
    BEFORE UPDATE OR DELETE ON student_eja_completion_versions
    FOR EACH STATEMENT
    EXECUTE FUNCTION protect_eja_completion_version();

CREATE FUNCTION guard_eja_completion_insert()
RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    prior record;
BEGIN
    -- Namespace próprio da integralização da EJA.
    PERFORM pg_advisory_xact_lock(
        hashtextextended('student_eja_completion:' || NEW.student_id::text, 0)
    );

    SELECT id, version INTO prior
        FROM student_eja_completion_versions
        WHERE student_id = NEW.student_id
        ORDER BY version DESC
        LIMIT 1;

    IF NOT FOUND THEN
        IF NEW.version <> 1 OR NEW.previous_version_id IS NOT NULL THEN
            RAISE EXCEPTION 'Primeira versão da integralização inválida.'
                USING ERRCODE = '23514';
        END IF;
    ELSIF NEW.version::bigint <> prior.version::bigint + 1
        OR NEW.previous_version_id IS DISTINCT FROM prior.id THEN
        RAISE EXCEPTION 'Versão da integralização desatualizada.'
            USING ERRCODE = '23514';
    END IF;

    NEW.confirmed_at := clock_timestamp();

    RETURN NEW;
END;
$$;

CREATE TRIGGER student_eja_completion_insert_guard
    BEFORE INSERT ON student_eja_completion_versions
    FOR EACH ROW
    EXECUTE FUNCTION guard_eja_completion_insert();

-- Reutiliza as proteções de identidade e de dependência da 000096.
CREATE TRIGGER student_merge_reference_guard
    BEFORE INSERT ON student_eja_completion_versions
    FOR EACH ROW
    EXECUTE FUNCTION guard_student_merge_reference();

CREATE TRIGGER student_merge_dependency_guard
    BEFORE INSERT ON student_eja_completion_versions
    FOR EACH ROW
    EXECUTE FUNCTION guard_student_merge_enrollment_dependency(
        'student_enrollment_id'
    );

REVOKE ALL ON eja_completion_policies,
    student_eja_completion_versions FROM PUBLIC;

DO $$
BEGIN
    IF EXISTS (
        SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao'
    ) THEN
        REVOKE ALL ON eja_completion_policies,
            student_eja_completion_versions FROM astuti_aplicacao;

        GRANT SELECT ON eja_completion_policies
            TO astuti_aplicacao;

        GRANT SELECT, INSERT (
            id,
            student_id,
            school_id,
            school_year_id,
            student_enrollment_id,
            policy_id,
            inep_stage_code,
            version,
            previous_version_id,
            decision,
            required_minutes,
            recognized_minutes,
            completed_on,
            recognized_units,
            evidence_sha256,
            reason_code,
            confirmed_by
        ) ON student_eja_completion_versions TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        $db = DB::connection('tenant');

        $db->statement(
            'LOCK TABLE student_eja_completion_versions, eja_completion_policies IN ACCESS EXCLUSIVE MODE'
        );

        if ($db->table('student_eja_completion_versions')->exists()
            || $db->table('eja_completion_policies')->exists()) {
            throw new RuntimeException(
                'Existem registros ou políticas da EJA. Reversão recusada.'
            );
        }

        $db->unprepared(<<<'SQL'
DROP TABLE student_eja_completion_versions;
DROP TABLE eja_completion_policies;
DROP FUNCTION guard_eja_completion_insert();
DROP FUNCTION protect_eja_completion_version();
SQL);
    }
};
```

`app/Models/Tenant/StudentEjaCompletionVersion.php`

```
<?php

namespace App\Models\Tenant;

final class StudentEjaCompletionVersion extends TenantModel
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'student_id',
        'school_id',
        'school_year_id',
        'student_enrollment_id',
        'policy_id',
        'inep_stage_code',
        'version',
        'previous_version_id',
        'decision',
        'required_minutes',
        'recognized_minutes',
        'completed_on',
        'recognized_units',
        'evidence_sha256',
        'reason_code',
        'confirmed_by',
    ];

    protected function casts(): array
    {
        return [
            'inep_stage_code' => 'integer',
            'version' => 'integer',
            'previous_version_number' => 'integer',
            'required_minutes' => 'integer',
            'recognized_minutes' => 'integer',
            'completed_on' => 'date',
            'recognized_units' => 'array',
            'confirmed_at' => 'datetime',
        ];
    }
}
```

`app/Models/Tenant/EjaCompletionPolicy.php`

```
<?php

namespace App\Models\Tenant;

final class EjaCompletionPolicy extends TenantModel
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'version',
        'inep_stage_code',
        'required_minutes',
        'confirmation_role',
        'normative_reference',
        'curricular_requirements',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'inep_stage_code' => 'integer',
            'required_minutes' => 'integer',
            'curricular_requirements' => 'array',
            'recorded_at' => 'datetime',
        ];
    }
}
```

`app/Documents/EjaCompletionUnits.php`

```
<?php

namespace App\Documents;

use Illuminate\Validation\ValidationException;

final class EjaCompletionUnits
{
    public const NATIONAL_MINIMUM_MINUTES = 96000;

    public const AREAS = [
        'linguagens',
        'matematica',
        'ciencias_natureza',
        'ciencias_humanas',
    ];

    public const SOURCE_TYPES = [
        'rede',
        'estudos_anteriores',
        'aproveitamento_formal',
    ];

    private const MAX_UNITS = 1000;

    /**
     * A configuração curricular é estabelecida pela rede.
     * Nenhuma unidade ou carga curricular é criada pelo formulário do aluno.
     *
     * @return array<string, array>
     */
    public static function requirements(array $units, int $requiredMinutes): array
    {
        if ($requiredMinutes < self::NATIONAL_MINIMUM_MINUTES
            || ! array_is_list($units)
            || $units === []
            || count($units) > self::MAX_UNITS) {
            self::reject('Configuração curricular da EJA inválida.');
        }

        $normalized = [];
        $areas = [];
        $total = 0;

        foreach ($units as $unit) {
            if (! is_array($unit)
                || ! self::exactKeys($unit, [
                    'unit_id',
                    'component_id',
                    'area',
                    'module',
                    'minutes',
                ])
                || ! self::uuid($unit['unit_id'])
                || ! self::uuid($unit['component_id'])
                || ! in_array($unit['area'], self::AREAS, true)
                || ! is_int($unit['module'])
                || $unit['module'] < 1
                || $unit['module'] > 100
                || ! is_int($unit['minutes'])
                || $unit['minutes'] < 1
                || $unit['minutes'] > 1000000) {
                self::reject('Unidade curricular da política inválida.');
            }

            if (isset($normalized[$unit['unit_id']])) {
                self::reject('A política contém unidade curricular duplicada.');
            }

            $normalized[$unit['unit_id']] = [
                'unit_id' => $unit['unit_id'],
                'component_id' => $unit['component_id'],
                'area' => $unit['area'],
                'module' => $unit['module'],
                'minutes' => $unit['minutes'],
            ];

            $areas[$unit['area']] = true;
            $total += $unit['minutes'];
        }

        if ($total < $requiredMinutes
            || array_diff(self::AREAS, array_keys($areas)) !== []) {
            self::reject(
                'A configuração não contempla a carga ou as áreas curriculares exigidas.'
            );
        }

        ksort($normalized, SORT_STRING);

        return $normalized;
    }

    /**
     * Entrada do serviço: identificadores, nunca nomes, carga horária,
     * hashes fornecidos pelo operador ou conteúdo documental livre.
     */
    public static function selections(array $selections): array
    {
        if (! array_is_list($selections)
            || count($selections) > self::MAX_UNITS) {
            self::reject('Seleção de unidades curriculares inválida.');
        }

        $normalized = [];

        foreach ($selections as $selection) {
            if (! is_array($selection)
                || ! self::exactKeys($selection, [
                    'unit_id',
                    'source_type',
                    'source_id',
                ])
                || ! self::uuid($selection['unit_id'])
                || ! self::uuid($selection['source_id'])
                || ! in_array(
                    $selection['source_type'],
                    self::SOURCE_TYPES,
                    true
                )) {
                self::reject('Referência curricular inválida.');
            }

            if (isset($normalized[$selection['unit_id']])) {
                self::reject('Unidade curricular duplicada.');
            }

            $normalized[$selection['unit_id']] = [
                'unit_id' => $selection['unit_id'],
                'source_type' => $selection['source_type'],
                'source_id' => $selection['source_id'],
            ];
        }

        ksort($normalized, SORT_STRING);

        return array_values($normalized);
    }

    /**
     * O resolvedor interno verifica a fonte e calcula sua impressão digital.
     * O chamador externo nunca fornece capacidade ou hash de evidência.
     *
     * @return array{units: array, total: int, complete: bool}
     */
    public static function compile(
        array $requirements,
        array $selections,
        callable $resolve,
    ): array {
        $units = [];
        $budgets = [];
        $used = [];
        $total = 0;

        foreach (self::selections($selections) as $selection) {
            $requirement = $requirements[$selection['unit_id']] ?? null;

            if ($requirement === null) {
                self::reject('Unidade não prevista na configuração curricular.');
            }

            $evidence = $resolve($requirement, $selection);

            if (! is_array($evidence)
                || ! self::exactKeys($evidence, [
                    'source_sha256',
                    'source_revision',
                    'matrix_id',
                    'budget_key',
                    'capacity_minutes',
                    'exclusive_key',
                ])
                || ! is_string($evidence['source_sha256'])
                || preg_match(
                    '/\A[0-9a-f]{64}\z/D',
                    $evidence['source_sha256']
                ) !== 1
                || ! is_int($evidence['source_revision'])
                || $evidence['source_revision'] < 1
                || ($evidence['matrix_id'] !== null
                    && ! self::uuid($evidence['matrix_id']))
                || ! is_string($evidence['budget_key'])
                || $evidence['budget_key'] === ''
                || ! is_int($evidence['capacity_minutes'])
                || $evidence['capacity_minutes'] < 1
                || ($evidence['exclusive_key'] !== null
                    && ! is_string($evidence['exclusive_key']))) {
                self::reject('Fonte curricular inválida.');
            }

            $exclusive = $evidence['exclusive_key'];

            if ($exclusive !== null && isset($used[$exclusive])) {
                self::reject('A mesma evidência curricular foi utilizada mais de uma vez.');
            }

            if ($exclusive !== null) {
                $used[$exclusive] = true;
            }

            $key = $evidence['budget_key'];

            if (isset($budgets[$key])
                && $budgets[$key]['capacity'] !== $evidence['capacity_minutes']) {
                self::reject('Capacidade divergente para a mesma fonte curricular.');
            }

            $budgets[$key] ??= [
                'used' => 0,
                'capacity' => $evidence['capacity_minutes'],
            ];

            $budgets[$key]['used'] += $requirement['minutes'];

            if ($budgets[$key]['used'] > $budgets[$key]['capacity']) {
                self::reject('Carga reconhecida excede a carga comprovada pela fonte.');
            }

            // Somente estas chaves chegam ao JSON persistido.
            $units[] = [
                'unit_id' => $requirement['unit_id'],
                'component_id' => $requirement['component_id'],
                'area' => $requirement['area'],
                'module' => $requirement['module'],
                'minutes' => $requirement['minutes'],
                'source_type' => $selection['source_type'],
                'source_id' => $selection['source_id'],
                'source_revision' => $evidence['source_revision'],
                'matrix_id' => $evidence['matrix_id'],
                'source_sha256' => $evidence['source_sha256'],
            ];

            $total += $requirement['minutes'];
        }

        return [
            'units' => $units,
            'total' => $total,
            'complete' => count($units) === count($requirements),
        ];
    }

    public static function uuid(mixed $value): bool
    {
        return is_string($value)
            && preg_match(
                '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D',
                $value
            ) === 1;
    }

    private static function exactKeys(array $value, array $keys): bool
    {
        $actual = array_keys($value);

        sort($actual, SORT_STRING);
        sort($keys, SORT_STRING);

        return $actual === $keys;
    }

    private static function reject(string $message): never
    {
        throw ValidationException::withMessages([
            'recognized_units' => $message,
        ]);
    }
}
```

`app/Documents/EjaCompletionAccess.php`

```
<?php

namespace App\Documents;

use App\Models\Platform\Municipality;
use App\Models\Tenant\EjaCompletionPolicy;
use App\Models\Tenant\School;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final class EjaCompletionAccess
{
    public function view(
        User $user,
        School $school,
        Municipality $municipality,
    ): bool {
        return $this->hasRole(
            $user,
            $school,
            $municipality,
            ['school_director', 'school_secretary']
        );
    }

    public function confirm(
        User $user,
        School $school,
        Municipality $municipality,
    ): bool {
        if (! $this->view($user, $school, $municipality)) {
            return false;
        }

        $policy = EjaCompletionPolicy::query()
            ->orderByDesc('version')
            ->first();

        return $policy !== null
            && $this->confirmUnderPolicy(
                $user,
                $school,
                $municipality,
                $policy
            );
    }

    public function confirmUnderPolicy(
        User $user,
        School $school,
        Municipality $municipality,
        EjaCompletionPolicy $policy,
    ): bool {
        $roles = match ($policy->confirmation_role) {
            'school_director' => ['school_director'],
            'school_secretary' => ['school_secretary'],
            'both' => ['school_director', 'school_secretary'],
            default => [],
        };

        return $this->hasRole(
            $user,
            $school,
            $municipality,
            $roles
        );
    }

    private function hasRole(
        User $user,
        School $school,
        Municipality $municipality,
        array $roles,
    ): bool {
        if ($roles === []
            || $user->status !== 'active'
            || $municipality->status !== 'active'
            || $school->status !== 'active'
            || $school->trashed()
            || app(TenantContext::class)->current()?->id !== $municipality->id) {
            return false;
        }

        // Verifica a vinculação municipal da instância recebida.
        $school->getConnectionName();

        return DB::connection('platform')
            ->table('memberships as membership')
            ->join(
                'school_scopes as scope',
                'scope.membership_id',
                '=',
                'membership.id'
            )
            ->where('membership.user_id', $user->id)
            ->where('membership.municipality_id', $municipality->id)
            ->where('membership.status', 'active')
            ->whereIn('membership.role', $roles)
            ->where('scope.school_id', $school->id)
            ->exists();
    }
}
```

`app/Providers/AppServiceProvider.php`

```
<?php

namespace App\Providers;

use App\Audit\AuditActor;
use App\Documents\EjaCompletionAccess;
use App\Models\Tenant\School;
use App\Policies\SchoolPolicy;
use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(AuditActor::class, fn (): AuditActor => new AuditActor);

        $this->app->scoped(TenantContext::class, function ($app): TenantContext {
            return new TenantContext($app->make(TenantConnectionManager::class));
        });
    }

    public function boot(): void
    {
        Gate::policy(School::class, SchoolPolicy::class);
        Gate::define('viewEjaCompletion', [EjaCompletionAccess::class, 'view']);
        Gate::define('confirmEjaCompletion', [EjaCompletionAccess::class, 'confirm']);

        Paginator::defaultView('pagination.astuti');
        Paginator::defaultSimpleView('pagination.astuti-simple');

        RateLimiter::for('astuti-login', fn (Request $request) => Limit::perMinute(5)->by(
            hash('sha256', strtolower(trim((string) $request->input('email'))).'|'.(string) $request->ip()),
        ));

        // Dois limites somados: por conta e IP, e por conta em qualquer IP.
        // O segundo impede contornar o primeiro trocando de endereço.
        RateLimiter::for('astuti-second-factor', fn (Request $request) => [
            Limit::perMinute(5)->by(
                hash('sha256', (string) $request->user()?->getAuthIdentifier().'|'.(string) $request->ip()),
            ),
            Limit::perMinute(10)->by(
                hash('sha256', 'conta|'.(string) $request->user()?->getAuthIdentifier()),
            ),
        ]);
    }
}
```

`app/Documents/EjaCompletionEvidence.php`

```
<?php

namespace App\Documents;

use App\Academics\AssessmentCalculation;
use App\Academics\AssessmentStage;
use App\Academics\YearEndResults;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\CurriculumMatrix;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use App\Models\Tenant\StudentPriorSchoolYear;
use App\Models\Tenant\WeeklyLessonSchedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EjaCompletionEvidence
{
    public function __construct(
        private readonly YearEndResults $results,
    ) {}

    public function isSecondSegment(StudentEnrollment $entry): bool
    {
        $class = $entry->schoolClass;

        if ($class === null
            || $class->trashed()
            || $class->school_id !== $entry->school_id
            || $class->school_year_id !== $entry->school_year_id
            || AssessmentStage::classCode($class) !== 70) {
            return false;
        }

        $classification = EjaCertificateStage::forEnrollment($entry);

        return $classification['modality'] === 'eja'
            && $classification['segment'] === 'segundo'
            && $classification['impediment'] === 'conclusao_integral_nao_comprovada';
    }

    /**
     * Reutiliza o resultado existente, sem alterar sua regra ou seus registros.
     *
     * @return array{
     *     result: StudentFinalResult,
     *     closure: ClassYearClosure,
     *     record: array
     * }
     */
    public function approvedResult(StudentEnrollment $entry): array
    {
        if (! $this->isSecondSegment($entry)
            || ! in_array($entry->status, ['active', 'completed'], true)) {
            self::reject('A matrícula não pertence ao segundo segmento elegível da EJA.');
        }

        $class = $entry->schoolClass;

        $closure = ClassYearClosure::query()
            ->whereKey($class->id)
            ->lockForUpdate()
            ->first();

        if ($closure === null
            || $closure->closed_at === null
            || $closure->closed_at->isFuture()) {
            self::reject('A turma precisa estar efetivamente fechada.');
        }

        $result = StudentFinalResult::query()
            ->where('student_enrollment_id', $entry->id)
            ->where('school_class_id', $class->id)
            ->lockForUpdate()
            ->first();

        if ($result === null
            || $result->result !== 'aprovado'
            || $result->confirmed_by === null
            || $result->confirmed_at === null
            || $result->confirmed_at->isFuture()
            || $result->confirmed_at->gt($closure->closed_at)
            || $result->assessment_needs_review) {
            self::reject('É necessário resultado aprovado, confirmado e sem revisão pendente.');
        }

        $data = $this->results->forClass($class, false);
        $record = $data['records']->firstWhere('enrollment.id', $entry->id);

        if (! $data['allPeriodsClosed']
            || $record === null
            || $record['needsReview']
            || $record['confirmed']?->id !== $result->id) {
            self::reject('O resultado acadêmico precisa ser conferido novamente.');
        }

        return [
            'result' => $result,
            'closure' => $closure,
            'record' => $record,
        ];
    }

    /**
     * A matrícula de origem é obtida de consulta previamente delimitada
     * ao estudante e à escola, dentro da transação.
     */
    public function network(
        StudentEnrollment $entry,
        array $requirement,
    ): array {
        $academic = $this->approvedResult($entry);
        $result = $academic['result'];
        $record = $academic['record'];

        $componentId = $requirement['component_id'];

        // Sem equivalência automática de conceito ou parecer em nota.
        // Essas formas precisam de reconhecimento documental específico.
        $mean = $record['averages'][$componentId] ?? null;

        if (! AssessmentCalculation::numeric($record['policy'])
            || $mean === null
            || $mean < $record['policy']['minimum']) {
            self::reject('Não há aprovação numérica comprovada no componente curricular.');
        }

        $schedules = WeeklyLessonSchedule::query()
            ->where('school_class_id', $entry->school_class_id)
            ->orderBy('version')
            ->get();

        $matrixIds = $schedules->pluck('curriculum_matrix_id')
            ->unique()
            ->values();

        // Não presumir qual matriz foi cursada quando a oferta é ambígua.
        if ($matrixIds->count() !== 1) {
            self::reject('A matriz curricular da fonte exige conferência.');
        }

        $matrix = CurriculumMatrix::query()
            ->where('school_year_id', $entry->school_year_id)
            ->where('inep_stage_code', 70)
            ->find($matrixIds->first());

        if ($matrix === null) {
            self::reject('A fonte não possui matriz curricular EJA compatível.');
        }

        $components = collect($matrix->components)
            ->where('component_id', $componentId)
            ->values();

        if ($components->count() !== 1) {
            self::reject('Componente curricular não identificado de forma inequívoca na matriz.');
        }

        $capacity = self::hoursToMinutes(
            $components->first()['hours'] ?? null
        );

        if ($capacity < 1) {
            self::reject('Carga curricular da fonte não comprovada.');
        }

        $grades = GradeEntry::query()
            ->where('student_enrollment_id', $entry->id)
            ->where('school_class_id', $entry->school_class_id)
            ->where('curricular_component_id', $componentId)
            ->orderBy('id')
            ->get()
            ->map(fn (GradeEntry $grade): array => [
                'id' => $grade->id,
                'period_id' => $grade->academic_period_id,
                'grade' => $grade->grade,
                'absences' => $grade->absences,
                'updated_at' => $grade->updated_at?->toIso8601String(),
            ])->all();

        $hash = TranscriptFingerprint::fromSnapshot([
            'source_type' => 'rede',
            'enrollment_id' => $entry->id,
            'class_id' => $entry->school_class_id,
            'stage_code' => 70,
            'final_result_id' => $result->id,
            'confirmed_at' => $result->confirmed_at->toIso8601String(),
            'closed_at' => $academic['closure']->closed_at->toIso8601String(),
            'assessment_policy_id' => $result->assessment_policy_id,
            'assessment_input_hash' => $result->assessment_input_hash,
            'component_id' => $componentId,
            'component_mean' => $mean,
            'frequency' => $record['frequency'],
            'matrix_id' => $matrix->id,
            'matrix_version' => $matrix->version,
            'capacity_minutes' => $capacity,
            'schedule_versions' => $schedules->map(
                fn (WeeklyLessonSchedule $schedule): array => [
                    'id' => $schedule->id,
                    'version' => $schedule->version,
                ]
            )->all(),
            'grades' => $grades,
        ]);

        // Uma mesma aprovação anual de componente não pode ser usada
        // como se comprovasse dois módulos curriculares distintos.
        $key = 'rede:'.$entry->id.':'.$componentId;

        return [
            'source_sha256' => $hash,
            'source_revision' => $matrix->version,
            'matrix_id' => $matrix->id,
            'budget_key' => $key,
            'capacity_minutes' => $capacity,
            'exclusive_key' => $key,
        ];
    }

    /**
     * Reconhecimento expresso de estudos anteriores pelo responsável escolar.
     * A mera existência de uma nota externa não gera crédito de horas.
     */
    public function prior(
        StudentEnrollment $terminal,
        array $requirement,
        array $selection,
    ): array {
        $prior = StudentPriorSchoolYear::query()
            ->where('student_id', $terminal->student_id)
            ->lockForUpdate()
            ->find($selection['source_id']);

        if ($prior === null
            || $prior->confirmed_by === null
            || $prior->confirmed_at === null
            || $prior->confirmed_at->isFuture()
            || $prior->source_type === null
            || $prior->source_reference === null
            || trim($prior->source_reference) === ''
            || $prior->school_year >= (int) $terminal->schoolYear->year) {
            self::reject('Registro de estudos anteriores sem comprovação suficiente.');
        }

        // Não contar o mesmo ano como registro externo e vínculo da rede.
        $overlap = StudentEnrollment::query()
            ->where('student_id', $terminal->student_id)
            ->whereHas(
                'schoolYear',
                fn ($query) => $query->where('year', $prior->school_year)
            )
            ->exists();

        if ($overlap) {
            self::reject('Registro anterior sobreposto a vínculo escolar da rede.');
        }

        if ($selection['source_type'] === 'aproveitamento_formal') {
            // Nesta primeira etapa, o aproveitamento formal deve estar
            // comprovado por ata referenciada e registro conferido.
            if ($prior->source_type !== 'ata') {
                self::reject('O aproveitamento formal exige referência à ata correspondente.');
            }
        } else {
            $component = CurricularComponent::query()
                ->find($requirement['component_id']);

            $grades = $prior->component_grades ?? [];

            if ($component === null
                || ! array_key_exists($component->name, $grades)
                || ! is_string($grades[$component->name])
                || trim($grades[$component->name]) === '') {
                self::reject('O registro anterior não identifica o componente reconhecido.');
            }
        }

        $capacity = self::hoursToMinutes($prior->workload_hours);

        if ($capacity < 1) {
            self::reject('A carga horária dos estudos anteriores não está comprovada.');
        }

        $revisionExists = DB::connection('tenant')
            ->table('student_prior_school_year_revisions')
            ->where('prior_school_year_id', $prior->id)
            ->where('revision_number', $prior->revision_number)
            ->exists();

        if (! $revisionExists) {
            self::reject('Revisão documental de origem indisponível.');
        }

        // Não persistir nome da escola de origem, notas, documentos,
        // pareceres ou referências textuais no JSON da integralização.
        $hash = TranscriptFingerprint::fromSnapshot([
            'prior_school_year_id' => $prior->id,
            'revision_number' => $prior->revision_number,
            'school_year' => $prior->school_year,
            'source_type' => $prior->source_type,
            'confirmed_at' => $prior->confirmed_at->toIso8601String(),
            'capacity_minutes' => $capacity,
        ]);

        // Os dois tipos de reconhecimento compartilham o mesmo limite.
        // Alterar o tipo não permite duplicar as horas da fonte.
        return [
            'source_sha256' => $hash,
            'source_revision' => $prior->revision_number,
            'matrix_id' => null,
            'budget_key' => 'anterior:'.$prior->id,
            'capacity_minutes' => $capacity,
            'exclusive_key' => null,
        ];
    }

    private static function hoursToMinutes(mixed $hours): int
    {
        if (! is_numeric($hours)
            || ! is_finite((float) $hours)
            || (float) $hours <= 0
            || (float) $hours > 99999.99) {
            return 0;
        }

        // Conversão conservadora, sem arredondar fração para cima.
        return (int) floor(((float) $hours * 60) + 0.000001);
    }

    private static function reject(string $message): never
    {
        throw ValidationException::withMessages([
            'recognized_units' => $message,
        ]);
    }
}
```

`app/Documents/EjaCompletionRecords.php`

```
<?php

namespace App\Documents;

use App\Audit\AuditTrail;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\EjaCompletionPolicy;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEjaCompletionVersion;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class EjaCompletionRecords
{
    private const LOCK_NAMESPACE = 'student_eja_completion:';

    public const RECOGNIZED = 'reconhecida';

    public const NOT_RECOGNIZED = 'nao_reconhecida';

    public const REASONS = [
        'integralizacao_confirmada',
        'carga_insuficiente',
        'evidencia_pendente',
        'revisao_academica',
    ];

    public function __construct(
        private readonly EjaCompletionEvidence $evidence,
        private readonly EjaCompletionAccess $access,
        private readonly TwoFactorSession $twoFactor,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * Leitura restrita aos registros da própria escola.
     * Não representa necessariamente a última versão de toda a rede.
     */
    public function latestForSchool(
        Request $request,
        string $schoolId,
        string $studentId,
    ): ?StudentEjaCompletionVersion {
        $municipality = app(TenantContext::class)->current();

        abort_unless($municipality !== null, 403);

        $actor = $this->actor($request);
        $school = School::query()->where('status', 'active')->findOrFail($schoolId);

        Gate::forUser($actor)->authorize(
            'viewEjaCompletion',
            [$school, $municipality]
        );

        abort_unless(
            StudentEnrollment::query()
                ->where('student_id', $studentId)
                ->where('school_id', $school->id)
                ->exists(),
            404
        );

        return StudentEjaCompletionVersion::query()
            ->where('school_id', $school->id)
            ->where('student_id', $studentId)
            ->orderByDesc('version')
            ->first();
    }

    /**
     * Confirma nova versão da decisão acadêmica, não emite certificado.
     *
     * expectedVersion = 0 indica que ainda não existe decisão.
     * selections contém somente unit_id, source_type e source_id.
     */
    public function confirm(
        Request $request,
        string $schoolId,
        string $enrollmentId,
        int $expectedVersion,
        string $decision,
        string $reasonCode,
        ?string $completedOn,
        array $selections,
    ): StudentEjaCompletionVersion {
        $municipality = app(TenantContext::class)->current();

        abort_unless($municipality !== null, 403);

        $actor = $this->actor($request);
        $school = School::query()->where('status', 'active')->findOrFail($schoolId);

        Gate::forUser($actor)->authorize(
            'confirmEjaCompletion',
            [$school, $municipality]
        );

        abort_unless(
            $this->twoFactor->isRecentlyVerifiedWithoutBypass($request, $actor),
            403
        );

        Validator::make([
            'enrollment_id' => $enrollmentId,
            'expected_version' => $expectedVersion,
            'decision' => $decision,
            'reason_code' => $reasonCode,
            'completed_on' => $completedOn,
        ], [
            'enrollment_id' => ['required', 'uuid'],
            'expected_version' => ['required', 'integer', 'min:0', 'max:2147483646'],
            'decision' => ['required', 'in:reconhecida,nao_reconhecida'],
            'reason_code' => ['required', 'in:'.implode(',', self::REASONS)],
            'completed_on' => [
                'nullable',
                'date_format:Y-m-d',
                'before_or_equal:today',
                'required_if:decision,reconhecida',
                'prohibited_if:decision,nao_reconhecida',
            ],
        ])->validate();

        if (($decision === self::RECOGNIZED)
            !== ($reasonCode === 'integralizacao_confirmada')) {
            self::reject('reason_code', 'Motivo incompatível com a decisão.');
        }

        $selections = EjaCompletionUnits::selections($selections);

        return DB::connection('tenant')->transaction(function () use (
            $request,
            $municipality,
            $schoolId,
            $enrollmentId,
            $expectedVersion,
            $decision,
            $reasonCode,
            $completedOn,
            $selections,
        ): StudentEjaCompletionVersion {
            $db = DB::connection('tenant');

            $candidate = StudentEnrollment::query()
                ->where('school_id', $schoolId)
                ->findOrFail($enrollmentId);

            $studentId = $candidate->student_id;

            // Mesmo namespace do gatilho de encadeamento da 000097.
            $db->selectOne(
                'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                [self::LOCK_NAMESPACE.$studentId]
            );

            $actor = $this->actor($request);

            $networkIds = collect($selections)
                ->where('source_type', 'rede')
                ->pluck('source_id')
                ->push($enrollmentId)
                ->unique()
                ->sort()
                ->values();

            $candidates = StudentEnrollment::query()
                ->where('school_id', $schoolId)
                ->where('student_id', $studentId)
                ->whereIn('id', $networkIds)
                ->get()
                ->keyBy('id');

            if ($candidates->count() !== $networkIds->count()) {
                self::reject(
                    'recognized_units',
                    'Uma das fontes não pertence ao percurso escolar autorizado.'
                );
            }

            if ($candidates->contains(
                fn (StudentEnrollment $entry): bool => $entry->school_class_id === null
            )) {
                self::reject('enrollment_id', 'Matrícula sem turma vinculada.');
            }

            // Ordem compatível com o fechamento acadêmico e a mudança
            // de alocação: turmas, escola, anos, Censo, fechamento,
            // estudante, matrículas e resultados.
            $classIds = $candidates->pluck('school_class_id')
                ->unique()->sort()->values();

            $classes = SchoolClass::query()
                ->whereIn('id', $classIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $school = School::query()
                ->where('status', 'active')
                ->sharedLock()
                ->findOrFail($schoolId);

            $yearIds = $candidates->pluck('school_year_id')
                ->unique()->sort()->values();

            $years = SchoolYear::query()
                ->whereIn('id', $yearIds)
                ->orderBy('id')
                ->sharedLock()
                ->get()
                ->keyBy('id');

            SchoolClassCensus::query()
                ->whereIn('school_class_id', $classIds)
                ->orderBy('school_class_id')
                ->sharedLock()
                ->get();

            ClassYearClosure::query()
                ->whereIn('school_class_id', $classIds)
                ->orderBy('school_class_id')
                ->lockForUpdate()
                ->get();

            Student::query()
                ->lockForUpdate()
                ->findOrFail($studentId);

            $entries = StudentEnrollment::query()
                ->where('school_id', $schoolId)
                ->where('student_id', $studentId)
                ->whereIn('id', $networkIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($entries->count() !== $networkIds->count()) {
                self::reject('enrollment_id', 'Percurso escolar alterado. Confira novamente.');
            }

            foreach ($entries as $entry) {
                $original = $candidates->get($entry->id);
                $class = $classes->get($entry->school_class_id);
                $year = $years->get($entry->school_year_id);

                if ($original === null
                    || $entry->school_class_id !== $original->school_class_id
                    || $entry->school_year_id !== $original->school_year_id
                    || $class === null
                    || $year === null
                    || $year->status === 'planned'
                    || $class->school_id !== $schoolId
                    || $class->school_year_id !== $year->id) {
                    self::reject(
                        'enrollment_id',
                        'Vínculo acadêmico alterado ou indisponível.'
                    );
                }

                $entry->setRelation('schoolClass', $class);
                $entry->setRelation('schoolYear', $year);
            }

            Gate::forUser($actor)->authorize(
                'confirmEjaCompletion',
                [$school, $municipality]
            );

            abort_unless(
                $this->twoFactor->isRecentlyVerifiedWithoutBypass($request, $actor),
                403
            );

            $policy = EjaCompletionPolicy::query()
                ->where('inep_stage_code', 70)
                ->orderByDesc('version')
                ->first();

            if ($policy === null) {
                self::reject(
                    'decision',
                    'Não existe configuração municipal aprovada para a EJA.'
                );
            }

            abort_unless(
                $this->access->confirmUnderPolicy(
                    $actor,
                    $school,
                    $municipality,
                    $policy
                ),
                403
            );

            $terminal = $entries->get($enrollmentId);

            if (! $this->evidence->isSecondSegment($terminal)
                || ! in_array($terminal->status, ['active', 'completed'], true)) {
                self::reject(
                    'enrollment_id',
                    'Somente matrícula coerente de turma 70 admite esta decisão.'
                );
            }

            $previous = StudentEjaCompletionVersion::query()
                ->where('student_id', $studentId)
                ->orderByDesc('version')
                ->first();

            // A transferência da responsabilidade por uma decisão existente
            // entre escolas depende de fluxo específico futuro.
            if ($previous !== null && $previous->school_id !== $schoolId) {
                self::reject(
                    'expected_version',
                    'A revisão não está disponível no escopo escolar atual.'
                );
            }

            if (($previous?->version ?? 0) !== $expectedVersion) {
                self::reject(
                    'expected_version',
                    'A decisão mudou. Confira a versão atual antes de confirmar.'
                );
            }

            $requirements = EjaCompletionUnits::requirements(
                $policy->curricular_requirements,
                $policy->required_minutes
            );

            $componentIds = collect($requirements)
                ->pluck('component_id')
                ->unique()
                ->values();

            if (CurricularComponent::query()->whereIn('id', $componentIds)->count()
                !== $componentIds->count()) {
                self::reject(
                    'decision',
                    'A configuração municipal contém componente curricular indisponível.'
                );
            }

            $academic = null;

            if ($decision === self::RECOGNIZED) {
                $academic = $this->evidence->approvedResult($terminal);

                if ($completedOn < $terminal->schoolYear->start_date->toDateString()
                    || $completedOn > $terminal->schoolYear->end_date->toDateString()
                    || $completedOn > $academic['closure']->closed_at->toDateString()) {
                    self::reject(
                        'completed_on',
                        'A data de conclusão é incompatível com o percurso acadêmico.'
                    );
                }
            }

            $compiled = EjaCompletionUnits::compile(
                $requirements,
                $selections,
                function (array $requirement, array $selection) use (
                    $entries,
                    $terminal,
                ): array {
                    if ($selection['source_type'] === 'rede') {
                        $source = $entries->get($selection['source_id']);

                        if ($source === null
                            || (int) $source->schoolYear->year
                                > (int) $terminal->schoolYear->year) {
                            self::reject(
                                'recognized_units',
                                'Fonte acadêmica posterior ou indisponível.'
                            );
                        }

                        return $this->evidence->network(
                            $source,
                            $requirement
                        );
                    }

                    return $this->evidence->prior(
                        $terminal,
                        $requirement,
                        $selection
                    );
                }
            );

            $recognizedMinutes = $compiled['total'];

            if ($decision === self::RECOGNIZED
                && ($recognizedMinutes < $policy->required_minutes
                    || ! $compiled['complete'])) {
                self::reject(
                    'recognized_units',
                    'A carga horária e todos os requisitos curriculares precisam estar integralizados.'
                );
            }

            if ($reasonCode === 'carga_insuficiente'
                && $recognizedMinutes >= $policy->required_minutes) {
                self::reject(
                    'reason_code',
                    'A carga reconhecida não é compatível com o motivo selecionado.'
                );
            }

            // Hash canônico; a ordem da seleção enviada não muda a evidência.
            // A política é imutável e seu identificador permanece referenciado.
            $hash = TranscriptFingerprint::fromSnapshot([
                'contract_version' => 1,
                'student_id' => $studentId,
                'school_id' => $schoolId,
                'school_year_id' => $terminal->school_year_id,
                'enrollment_id' => $terminal->id,
                'policy_id' => $policy->id,
                'policy_version' => $policy->version,
                'stage_code' => 70,
                'decision' => $decision,
                'reason_code' => $reasonCode,
                'completed_on' => $completedOn,
                'required_minutes' => $policy->required_minutes,
                'recognized_minutes' => $recognizedMinutes,
                'requirements' => array_values($requirements),
                'units' => $compiled['units'],
                'terminal_result' => $academic === null ? null : [
                    'id' => $academic['result']->id,
                    'confirmed_at' => $academic['result']->confirmed_at->toIso8601String(),
                    'assessment_policy_id' => $academic['result']->assessment_policy_id,
                    'assessment_input_hash' => $academic['result']->assessment_input_hash,
                    'closed_at' => $academic['closure']->closed_at->toIso8601String(),
                ],
            ]);

            // A política é somente leitura para o papel web.
            // Não confirmar silenciosamente se outra versão entrou em uso.
            if (EjaCompletionPolicy::query()
                ->orderByDesc('version')
                ->value('id') !== $policy->id) {
                self::reject(
                    'decision',
                    'A configuração municipal mudou. Confira novamente.'
                );
            }

            $version = StudentEjaCompletionVersion::query()->create([
                'id' => (string) Str::uuid(),
                'student_id' => $studentId,
                'school_id' => $schoolId,
                'school_year_id' => $terminal->school_year_id,
                'student_enrollment_id' => $terminal->id,
                'policy_id' => $policy->id,
                'inep_stage_code' => 70,
                'version' => $expectedVersion + 1,
                'previous_version_id' => $previous?->id,
                'decision' => $decision,
                'required_minutes' => $policy->required_minutes,
                'recognized_minutes' => $recognizedMinutes,
                'completed_on' => $completedOn,
                'recognized_units' => $compiled['units'],
                'evidence_sha256' => $hash,
                'reason_code' => $reasonCode,
                'confirmed_by' => $actor->id,
            ]);

            $this->audit->record(
                'tenant',
                $decision === self::RECOGNIZED
                    ? 'academic.eja_completion.recognized'
                    : 'academic.eja_completion.not_recognized',
                StudentEjaCompletionVersion::class,
                $version->id,
                null,
                null,
                $actor->id
            );

            return $version->refresh();
        }, 3);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();

        abort_unless($actor instanceof User, 403);

        $actor = $actor->fresh();

        abort_unless($actor !== null && $actor->status === 'active', 403);

        return $actor;
    }

    private static function reject(string $field, string $message): never
    {
        throw ValidationException::withMessages([
            $field => $message,
        ]);
    }
}
```

`tests/Unit/EjaCompletionUnitsTest.php`

```
<?php

namespace Tests\Unit;

use App\Documents\EjaCompletionUnits;
use App\Documents\TranscriptFingerprint;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class EjaCompletionUnitsTest extends TestCase
{
    public function test_unidades_sao_ordenadas_e_o_total_e_calculado(): void
    {
        $requirements = EjaCompletionUnits::requirements(
            $this->requirements(),
            96000
        );

        $selection = $this->selections();

        $first = EjaCompletionUnits::compile(
            $requirements,
            $selection,
            fn (): array => $this->evidence()
        );

        $second = EjaCompletionUnits::compile(
            $requirements,
            array_reverse($selection),
            fn (): array => $this->evidence()
        );

        $this->assertSame($first, $second);
        $this->assertSame(96000, $first['total']);
        $this->assertTrue($first['complete']);
        $this->assertCount(4, $first['units']);

        $this->assertSame(
            TranscriptFingerprint::fromSnapshot($first),
            TranscriptFingerprint::fromSnapshot($second)
        );

        foreach ($first['units'] as $unit) {
            $this->assertSame(24000, $unit['minutes']);
            $this->assertMatchesRegularExpression(
                '/\A[0-9a-f]{64}\z/D',
                $unit['source_sha256']
            );

            $this->assertArrayNotHasKey('budget_key', $unit);
            $this->assertArrayNotHasKey('capacity_minutes', $unit);
            $this->assertArrayNotHasKey('exclusive_key', $unit);
        }
    }

    public function test_politica_abaixo_do_piso_nacional_e_recusada(): void
    {
        $this->expectException(ValidationException::class);

        EjaCompletionUnits::requirements(
            $this->requirements(),
            95999
        );
    }

    public function test_politica_pode_exigir_carga_superior_ao_piso(): void
    {
        $requirements = array_map(function (array $unit): array {
            $unit['minutes'] = 27000;

            return $unit;
        }, $this->requirements());

        $normalized = EjaCompletionUnits::requirements(
            $requirements,
            108000
        );

        $result = EjaCompletionUnits::compile(
            $normalized,
            $this->selections(),
            fn (): array => $this->evidence(108000)
        );

        $this->assertSame(108000, $result['total']);
        $this->assertTrue($result['complete']);
    }

    public function test_politica_sem_uma_area_do_conhecimento_e_recusada(): void
    {
        $requirements = $this->requirements();
        $requirements[3]['area'] = 'linguagens';

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::requirements($requirements, 96000);
    }

    public function test_unidade_duplicada_na_politica_e_recusada(): void
    {
        $requirements = $this->requirements();
        $requirements[] = $requirements[0];

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::requirements($requirements, 96000);
    }

    public function test_unidade_duplicada_na_selecao_e_recusada(): void
    {
        $selection = $this->selections();
        $selection[] = $selection[0];

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::selections($selection);
    }

    public function test_carga_enviada_pelo_operador_e_recusada(): void
    {
        $selection = $this->selections();
        $selection[0]['minutes'] = 96000;

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::selections($selection);
    }

    public function test_hash_enviado_pelo_operador_e_recusado(): void
    {
        $selection = $this->selections();
        $selection[0]['source_sha256'] = str_repeat('a', 64);

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::selections($selection);
    }

    public function test_chave_de_texto_livre_na_selecao_e_recusada(): void
    {
        $selection = $this->selections();
        $selection[0]['observation'] = 'Texto fictício não permitido';

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::selections($selection);
    }

    public function test_tipo_de_reconhecimento_desconhecido_e_recusado(): void
    {
        $selection = $this->selections();
        $selection[0]['source_type'] = 'outro';

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::selections($selection);
    }

    public function test_unidade_nao_prevista_na_politica_e_recusada(): void
    {
        $requirements = EjaCompletionUnits::requirements(
            $this->requirements(),
            96000
        );

        $selection = $this->selections();
        $selection[0]['unit_id'] = $this->uuid(999);

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::compile(
            $requirements,
            $selection,
            fn (): array => $this->evidence()
        );
    }

    public function test_mesma_fonte_nao_pode_superar_sua_capacidade(): void
    {
        $requirements = EjaCompletionUnits::requirements(
            $this->requirements(),
            96000
        );

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::compile(
            $requirements,
            $this->selections(),
            fn (): array => $this->evidence(48000)
        );
    }

    public function test_evidencia_exclusiva_nao_pode_ser_reutilizada(): void
    {
        $requirements = EjaCompletionUnits::requirements(
            $this->requirements(),
            96000
        );

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::compile(
            $requirements,
            $this->selections(),
            fn (): array => [
                ...$this->evidence(),
                'exclusive_key' => 'mesma-aprovacao-curricular',
            ]
        );
    }

    public function test_carga_parcial_nao_representa_integralizacao(): void
    {
        $requirements = EjaCompletionUnits::requirements(
            $this->requirements(),
            96000
        );

        $result = EjaCompletionUnits::compile(
            $requirements,
            array_slice($this->selections(), 0, 3),
            fn (): array => $this->evidence()
        );

        $this->assertSame(72000, $result['total']);
        $this->assertFalse($result['complete']);
    }

    public function test_minutos_nulos_negativos_ou_fracionarios_nao_sao_aceitos(): void
    {
        foreach ([null, 0, -1, 10.5, '24000'] as $minutes) {
            $requirements = $this->requirements();
            $requirements[0]['minutes'] = $minutes;

            try {
                EjaCompletionUnits::requirements($requirements, 96000);
                $this->fail('Carga inválida foi aceita.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey(
                    'recognized_units',
                    $exception->errors()
                );
            }
        }
    }

    private function requirements(): array
    {
        $requirements = [];

        foreach (EjaCompletionUnits::AREAS as $index => $area) {
            $requirements[] = [
                'unit_id' => $this->uuid($index + 1),
                'component_id' => $this->uuid($index + 101),
                'area' => $area,
                'module' => 1,
                'minutes' => 24000,
            ];
        }

        return $requirements;
    }

    private function selections(): array
    {
        return array_map(fn (array $unit): array => [
            'unit_id' => $unit['unit_id'],
            'source_type' => 'estudos_anteriores',
            'source_id' => $this->uuid(201),
        ], $this->requirements());
    }

    private function evidence(int $capacity = 96000): array
    {
        return [
            'source_sha256' => str_repeat('a', 64),
            'source_revision' => 2,
            'matrix_id' => null,
            'budget_key' => 'fonte-ficticia',
            'capacity_minutes' => $capacity,
            'exclusive_key' => null,
        ];
    }

    private function uuid(int $number): string
    {
        return sprintf(
            '00000000-0000-4000-8000-%012d',
            $number
        );
    }
}
```

`tests/Feature/Documents/EjaCompletionRecordsTest.php`

```
<?php

namespace Tests\Feature\Documents;

use App\Academics\YearEndResults;
use App\Documents\EjaCompletionRecords;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\CurriculumMatrix;
use App\Models\Tenant\EjaCompletionPolicy;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEjaCompletionVersion;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use App\Models\Tenant\StudentPriorSchoolYear;
use App\Models\Tenant\WeeklyLessonSchedule;
use App\Security\Totp;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\TwoMunicipalityTestCase;
use Throwable;

final class EjaCompletionRecordsTest extends TwoMunicipalityTestCase
{
    public function test_grava_decisao_reconhecida_sem_emitir_certificado(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();

            $version = $this->recognize($request, $fixture);

            $this->assertSame(1, $version->version);
            $this->assertNull($version->previous_version_id);
            $this->assertSame('reconhecida', $version->decision);
            $this->assertSame(70, $version->inep_stage_code);
            $this->assertSame(96000, $version->required_minutes);
            $this->assertSame(96000, $version->recognized_minutes);
            $this->assertSame('2025-12-18', $version->completed_on->toDateString());
            $this->assertSame($request->user()->id, $version->confirmed_by);
            $this->assertNotNull($version->confirmed_at);
            $this->assertCount(4, $version->recognized_units);
            $this->assertMatchesRegularExpression(
                '/\A[0-9a-f]{64}\z/D',
                $version->evidence_sha256
            );

            foreach ($version->recognized_units as $unit) {
                $this->assertSame('estudos_anteriores', $unit['source_type']);
                $this->assertSame($fixture['prior_id'], $unit['source_id']);
                $this->assertSame(24000, $unit['minutes']);
                $this->assertArrayNotHasKey('source_reference', $unit);
                $this->assertArrayNotHasKey('student_name', $unit);
                $this->assertArrayNotHasKey('grade', $unit);
            }

            $this->assertSame(
                0,
                IssuedDocument::query()
                    ->where('student_id', $fixture['student_id'])
                    ->count()
            );

            $audit = DB::connection('tenant')
                ->table('audit_logs')
                ->where('action', 'academic.eja_completion.recognized')
                ->where('auditable_id', $version->id)
                ->sole();

            $this->assertSame($request->user()->id, $audit->user_id);
            $this->assertNull($audit->before);
            $this->assertNull($audit->after);
        });
    }

    public function test_reconhece_componentes_da_rede_com_resultado_e_matriz_identificados(): void
    {
        $request = $this->requestFor('school_secretary');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture(network: true);

            $version = $this->recognize($request, $fixture);

            $this->assertSame(96000, $version->recognized_minutes);

            foreach ($version->recognized_units as $unit) {
                $this->assertSame('rede', $unit['source_type']);
                $this->assertSame($fixture['enrollment_id'], $unit['source_id']);
                $this->assertNotNull($unit['matrix_id']);
                $this->assertSame(1, $unit['source_revision']);
            }
        });
    }

    public function test_recusa_reconhecimento_abaixo_de_1600_horas(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();

            $fixture['selections'] = array_slice(
                $fixture['selections'],
                0,
                3
            );

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                ValidationException::class,
                'recognized_units'
            );

            $this->assertSame(
                0,
                StudentEjaCompletionVersion::query()->count()
            );
        });
    }

    public function test_grava_nao_reconhecimento_com_carga_parcial(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();

            $version = app(EjaCompletionRecords::class)->confirm(
                $request,
                self::ESCOLA_A1,
                $fixture['enrollment_id'],
                0,
                'nao_reconhecida',
                'carga_insuficiente',
                null,
                array_slice($fixture['selections'], 0, 3)
            );

            $this->assertSame('nao_reconhecida', $version->decision);
            $this->assertSame(72000, $version->recognized_minutes);
            $this->assertNull($version->completed_on);
        });
    }

    public function test_recusa_unidade_duplicada(): void
    {
        $request = $this->requestFor('school_secretary');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();

            $fixture['selections'][] = $fixture['selections'][0];

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                ValidationException::class,
                'recognized_units'
            );

            $this->assertSame(
                0,
                StudentEjaCompletionVersion::query()->count()
            );
        });
    }

    public function test_recusa_carga_maior_que_a_fonte_documentada(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture(priorHours: '1200.00');

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                ValidationException::class,
                'recognized_units'
            );
        });
    }

    #[DataProvider('excludedStages')]
    public function test_recusa_codigo_fora_do_escopo(
        int $classCode,
        ?int $enrollmentCode,
    ): void {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use (
            $request,
            $classCode,
            $enrollmentCode,
        ): void {
            $fixture = $this->fixture(
                classCode: $classCode,
                enrollmentCode: $enrollmentCode
            );

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                ValidationException::class,
                'enrollment_id'
            );

            $this->assertSame(
                0,
                StudentEjaCompletionVersion::query()->count()
            );
        });
    }

    public static function excludedStages(): array
    {
        return [
            'anos iniciais' => [69, 69],
            'ensino medio' => [71, 71],
            'multietapas anos iniciais' => [72, 69],
            'multietapas anos finais' => [72, 70],
            'fic integrado fundamental' => [73, 73],
            'regular' => [41, 41],
            'turma 70 com etapa individual divergente' => [70, 41],
        ];
    }

    public function test_recusa_sem_resultado_confirmado(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture(
                confirmed: false,
                closed: true
            );

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                ValidationException::class,
                'recognized_units'
            );
        });
    }

    public function test_recusa_turma_aberta(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture(
                confirmed: true,
                closed: false
            );

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                ValidationException::class,
                'recognized_units'
            );
        });
    }

    public function test_recusa_resultado_marcado_para_revisao(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture(needsReview: true);

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                ValidationException::class,
                'recognized_units'
            );
        });
    }

    public function test_recusa_professor_e_gestao_municipal(): void
    {
        $teacher = $this->requestFor('teacher');
        $manager = $this->requestFor('municipal_manager');

        $this->inTenant(function () use ($teacher, $manager): void {
            $fixture = $this->fixture();

            foreach ([$teacher, $manager] as $request) {
                $this->rejects(
                    fn () => $this->recognize($request, $fixture),
                    AuthorizationException::class
                );
            }

            $this->assertSame(
                0,
                StudentEjaCompletionVersion::query()->count()
            );
        });
    }

    public function test_recusa_sem_segundo_fator_recente(): void
    {
        $request = $this->requestFor(
            'school_director',
            verified: false
        );

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                HttpException::class,
                status: 403
            );
        });
    }

    public function test_recusa_segundo_fator_expirado(): void
    {
        $request = $this->requestFor('school_director');

        $this->travel(16)->minutes();

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                HttpException::class,
                status: 403
            );
        });
    }

    public function test_configuracao_municipal_pode_restringir_autoridade(): void
    {
        $secretary = $this->requestFor('school_secretary');
        $director = $this->requestFor('school_director');

        $this->inTenant(function () use ($secretary, $director): void {
            $fixture = $this->fixture(
                confirmationRole: 'school_director'
            );

            $this->rejects(
                fn () => $this->recognize($secretary, $fixture),
                AuthorizationException::class
            );

            $version = $this->recognize($director, $fixture);

            $this->assertSame($director->user()->id, $version->confirmed_by);
        });
    }

    public function test_configuracao_municipal_pode_exigir_1800_horas(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture(
                requiredMinutes: 108000,
                priorHours: '1800.00'
            );

            $version = $this->recognize($request, $fixture);

            $this->assertSame(108000, $version->required_minutes);
            $this->assertSame(108000, $version->recognized_minutes);
        });
    }

    public function test_sem_configuracao_municipal_nao_confirma(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture(withPolicy: false);

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                AuthorizationException::class
            );
        });
    }

    public function test_outra_escola_e_outro_municipio_nao_acessam_decisao(): void
    {
        $director = $this->requestFor('school_director');
        $otherSchool = $this->requestFor(
            'school_director',
            schoolId: self::ESCOLA_A2
        );
        $otherMunicipality = $this->requestFor(
            'school_director',
            schoolId: self::ESCOLA_B1,
            municipalityB: true
        );

        $this->inTenant(function () use (
            $director,
            $otherSchool,
            $otherMunicipality,
        ): void {
            $fixture = $this->fixture();
            $version = $this->recognize($director, $fixture);
            $service = app(EjaCompletionRecords::class);

            $this->assertSame(
                $version->id,
                $service->latestForSchool(
                    $director,
                    self::ESCOLA_A1,
                    $fixture['student_id']
                )?->id
            );

            foreach ([$otherSchool, $otherMunicipality] as $request) {
                $this->rejects(
                    fn () => $service->latestForSchool(
                        $request,
                        self::ESCOLA_A1,
                        $fixture['student_id']
                    ),
                    AuthorizationException::class
                );

                $this->rejects(
                    fn () => $this->recognize($request, $fixture),
                    AuthorizationException::class
                );
            }

            $this->rejects(
                fn () => $service->latestForSchool(
                    $otherSchool,
                    self::ESCOLA_A2,
                    $fixture['student_id']
                ),
                HttpException::class,
                status: 404
            );
        });
    }

    public function test_nova_versao_encadeia_anterior_e_hash_e_deterministico(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();

            $first = $this->recognize($request, $fixture);

            $fixture['selections'] = array_reverse(
                $fixture['selections']
            );

            $second = $this->recognize(
                $request,
                $fixture,
                expectedVersion: 1
            );

            $this->assertSame(2, $second->version);
            $this->assertSame(1, $second->previous_version_number);
            $this->assertSame($first->id, $second->previous_version_id);
            $this->assertSame($first->evidence_sha256, $second->evidence_sha256);
            $this->assertSame($first->recognized_units, $second->recognized_units);
            $this->assertSame(
                2,
                StudentEjaCompletionVersion::query()->count()
            );

            $this->rejects(
                fn () => $this->recognize(
                    $request,
                    $fixture,
                    expectedVersion: 1
                ),
                ValidationException::class,
                'expected_version'
            );
        });
    }

    public function test_nova_versao_pode_nao_reconhecer_conclusao_anterior(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();

            $first = $this->recognize($request, $fixture);

            $second = app(EjaCompletionRecords::class)->confirm(
                $request,
                self::ESCOLA_A1,
                $fixture['enrollment_id'],
                1,
                'nao_reconhecida',
                'revisao_academica',
                null,
                []
            );

            $this->assertSame('nao_reconhecida', $second->decision);
            $this->assertSame($first->id, $second->previous_version_id);
            $this->assertSame(0, $second->recognized_minutes);
            $this->assertNull($second->completed_on);
            $this->assertSame('reconhecida', $first->refresh()->decision);
        });
    }

    public function test_banco_recusa_update_delete_e_revisao_fora_da_cadeia(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();
            $version = $this->recognize($request, $fixture);
            $db = DB::connection('tenant');

            $this->rejects(
                fn () => $db->transaction(
                    fn () => $db->table('student_eja_completion_versions')
                        ->where('id', $version->id)
                        ->update(['recognized_minutes' => 120000])
                ),
                QueryException::class,
                sqlState: '23514'
            );

            $this->rejects(
                fn () => $db->transaction(
                    fn () => $db->table('student_eja_completion_versions')
                        ->where('id', $version->id)
                        ->delete()
                ),
                QueryException::class,
                sqlState: '23514'
            );

            $this->rejects(
                fn () => $db->transaction(
                    fn () => StudentEjaCompletionVersion::query()->create([
                        ...$version->only([
                            'student_id',
                            'school_id',
                            'school_year_id',
                            'student_enrollment_id',
                            'policy_id',
                            'inep_stage_code',
                            'decision',
                            'required_minutes',
                            'recognized_minutes',
                            'completed_on',
                            'recognized_units',
                            'evidence_sha256',
                            'reason_code',
                            'confirmed_by',
                        ]),
                        'id' => (string) Str::uuid(),
                        'version' => 3,
                        'previous_version_id' => $version->id,
                    ])
                ),
                QueryException::class,
                sqlState: '23514'
            );

            $this->assertSame(
                96000,
                $version->refresh()->recognized_minutes
            );

            $this->assertSame(
                1,
                StudentEjaCompletionVersion::query()->count()
            );
        });
    }

    public function test_banco_recusa_configuracao_abaixo_do_piso(): void
    {
        $this->inTenant(function (): void {
            $fixture = $this->fixture();
            $db = DB::connection('tenant');

            $this->rejects(
                fn () => $db->transaction(
                    fn () => EjaCompletionPolicy::query()->create([
                        'id' => (string) Str::uuid(),
                        'version' => 2,
                        'inep_stage_code' => 70,
                        'required_minutes' => 95999,
                        'confirmation_role' => 'both',
                        'normative_reference' => 'Norma municipal fictícia',
                        'curricular_requirements' => $fixture['requirements'],
                        'recorded_by' => $this->auditFixtureUser->id,
                    ])
                ),
                QueryException::class,
                sqlState: '23514'
            );
        });
    }

    public function test_down_recusa_reversao_com_registro_preservado(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();
            $version = $this->recognize($request, $fixture);

            $migration = require database_path(
                'migrations/tenant/2026_12_11_000097_create_student_eja_completion_versions.php'
            );

            $this->rejects(
                fn () => DB::connection('tenant')->transaction(
                    fn () => $migration->down()
                ),
                RuntimeException::class
            );

            $this->assertTrue(
                StudentEjaCompletionVersion::query()
                    ->whereKey($version->id)
                    ->exists()
            );
        });
    }

    /**
     * Cada cenário reverte todos os seus dados no tenant descartável.
     * Não altera a rotina compartilhada de limpeza, não suspende
     * gatilhos e não usa TRUNCATE.
     */
    private function inTenant(callable $callback): void
    {
        app(TenantContext::class)->runFor(
            $this->municipioA,
            function () use ($callback): void {
                $db = DB::connection('tenant');

                if (! preg_match(
                    '/\A[a-z0-9_]+_test\z/D',
                    $db->getDatabaseName()
                )) {
                    throw new RuntimeException('Teste exige banco descartável.');
                }

                $level = $db->transactionLevel();
                $db->beginTransaction();

                try {
                    $callback();
                } finally {
                    $db->rollBack($level);
                }
            }
        );
    }

    private function requestFor(
        string $role,
        string $schoolId = self::ESCOLA_A1,
        bool $verified = true,
        bool $municipalityB = false,
    ): Request {
        $user = $this->criarUsuario(
            Str::uuid()->toString().'@example.invalid'
        );

        $this->vincular(
            $user,
            $municipalityB ? $this->municipioB : $this->municipioA,
            $role,
            $role === 'municipal_manager' ? [] : [$schoolId]
        );

        $user->forceFill([
            'two_factor_secret' => app(Totp::class)->generateSecret(),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $request = Request::create('/teste-interno-eja', 'POST');

        $session = new Store(
            'eja-test',
            new ArraySessionHandler(120)
        );

        $session->start();

        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $user);

        if ($verified) {
            app(TwoFactorSession::class)->markVerified($request, $user);
        }

        return $request;
    }

    private function fixture(
        int $classCode = 70,
        ?int $enrollmentCode = 70,
        bool $confirmed = true,
        bool $closed = true,
        bool $needsReview = false,
        bool $network = false,
        bool $withPolicy = true,
        int $requiredMinutes = 96000,
        string $priorHours = '1600.00',
        string $confirmationRole = 'both',
    ): array {
        $actorId = $this->auditFixtureUser->id;

        $year = SchoolYear::query()->firstOrCreate(
            ['year' => 2025],
            [
                'id' => (string) Str::uuid(),
                'start_date' => '2025-02-01',
                'end_date' => '2025-12-18',
                'status' => 'active',
            ]
        );

        $class = SchoolClass::query()->create([
            'id' => (string) Str::uuid(),
            'school_id' => self::ESCOLA_A1,
            'school_year_id' => $year->id,
            'name' => 'Turma Fictícia '.Str::uuid()->toString(),
            'stage' => 'Ensino Fundamental',
            'modality' => 'EJA',
            'shift' => 'Noite',
            'status' => 'active',
        ]);

        SchoolClassCensus::query()->updateOrCreate(
            ['school_class_id' => $class->id],
            ['inep_stage_code' => $classCode]
        );

        $student = Student::query()->create([
            'id' => (string) Str::uuid(),
            'full_name' => 'Estudante Fictício Integralização',
            'birth_date' => '1995-03-10',
        ]);

        $entry = StudentEnrollment::query()->create([
            'id' => (string) Str::uuid(),
            'student_id' => $student->id,
            'school_id' => self::ESCOLA_A1,
            'school_year_id' => $year->id,
            'school_class_id' => $class->id,
            'inep_stage_code' => $enrollmentCode,
            'started_at' => '2025-02-01',
            'status' => 'active',
        ]);

        $areaByCode = [
            'lingua-portuguesa' => 'linguagens',
            'matematica' => 'matematica',
            'ciencias' => 'ciencias_natureza',
            'historia' => 'ciencias_humanas',
        ];

        $components = CurricularComponent::query()
            ->whereIn('code', array_keys($areaByCode))
            ->orderBy('code')
            ->get();

        $this->assertCount(4, $components);

        $requirements = $components->map(
            fn (CurricularComponent $component): array => [
                'unit_id' => (string) Str::uuid(),
                'component_id' => $component->id,
                'area' => $areaByCode[$component->code],
                'module' => 1,
                'minutes' => intdiv($requiredMinutes, 4),
            ]
        )->values()->all();

        if ($withPolicy) {
            EjaCompletionPolicy::query()->create([
                'id' => (string) Str::uuid(),
                'version' => 1,
                'inep_stage_code' => 70,
                'required_minutes' => $requiredMinutes,
                'confirmation_role' => $confirmationRole,
                'normative_reference' => 'Norma municipal fictícia de Monte Sereno',
                'curricular_requirements' => $requirements,
                'recorded_by' => $actorId,
            ]);
        }

        $periods = AcademicPeriod::query()
            ->where('school_year_id', $year->id)
            ->orderBy('number')
            ->get();

        $this->assertCount(4, $periods);

        if ($network) {
            $matrix = CurriculumMatrix::query()->create([
                'id' => (string) Str::uuid(),
                'school_year_id' => $year->id,
                'inep_stage_code' => 70,
                'version' => 1,
                'components' => $components->map(
                    fn (CurricularComponent $component): array => [
                        'component_id' => $component->id,
                        'name' => $component->name,
                        'hours' => intdiv($requiredMinutes, 240),
                    ]
                )->all(),
                'created_by' => $actorId,
                'created_at' => now(),
            ]);

            $counts = $components->mapWithKeys(
                fn (CurricularComponent $component): array => [
                    $component->id => [2, 2, 2, 2, 2, 0, 0],
                ]
            )->all();

            WeeklyLessonSchedule::query()->create([
                'id' => (string) Str::uuid(),
                'school_class_id' => $class->id,
                'curriculum_matrix_id' => $matrix->id,
                'version' => 1,
                'starts_on' => '2025-02-01',
                'ends_on' => '2025-12-18',
                'lesson_minutes' => 60,
                'weekly_counts' => $counts,
                'created_by' => $actorId,
                'created_at' => now(),
                'reason' => 'Vigência retroativa exclusivamente fictícia',
            ]);

            foreach ($periods as $period) {
                foreach ($components as $component) {
                    GradeEntry::query()->create([
                        'id' => (string) Str::uuid(),
                        'student_enrollment_id' => $entry->id,
                        'school_class_id' => $class->id,
                        'academic_period_id' => $period->id,
                        'curricular_component_id' => $component->id,
                        'grade' => 8,
                        'absences' => 0,
                        'recorded_by' => $actorId,
                        'updated_by' => $actorId,
                    ]);
                }
            }
        }

        foreach ($periods as $period) {
            $period->forceFill([
                'closed_at' => now()->subMinutes(2),
                'closed_by' => $actorId,
                'close_reason' => 'Fechamento fictício do período',
            ])->save();
        }

        if ($confirmed) {
            $data = app(YearEndResults::class)->forClass($class, false);

            $record = $data['records']->firstWhere(
                'enrollment.id',
                $entry->id
            );

            $this->assertNotNull($record);

            $suggested = $record['suggestion'] ?? 'cursando';

            StudentFinalResult::query()->create([
                'id' => (string) Str::uuid(),
                'school_class_id' => $class->id,
                'student_enrollment_id' => $entry->id,
                'suggested_result' => $suggested,
                'result' => 'aprovado',
                'override_reason' => $suggested === 'aprovado'
                    ? null
                    : 'Decisão acadêmica exclusivamente fictícia',
                'confirmed_by' => $actorId,
                'confirmed_at' => now()->subMinute(),
                'assessment_policy_id' => $record['policy_id'],
                'assessment_input_hash' => $record['input_hash'],
                'assessment_needs_review' => $needsReview,
            ]);
        }

        if ($closed) {
            ClassYearClosure::query()
                ->findOrFail($class->id)
                ->forceFill([
                    'closed_at' => now(),
                    'closed_by' => $actorId,
                    'close_reason' => 'Fechamento fictício da turma',
                ])->save();
        }

        $prior = null;

        if (! $network) {
            $grades = $components->mapWithKeys(
                fn (CurricularComponent $component): array => [
                    $component->name => '8,0',
                ]
            )->all();

            $prior = StudentPriorSchoolYear::query()->create([
                'id' => (string) Str::uuid(),
                'student_id' => $student->id,
                'school_year' => 2024,
                'school_stage' => 'EJA - Ensino Fundamental',
                'school_name' => 'Escola Anterior Fictícia',
                'city' => 'Monte Sereno',
                'state' => 'SP',
                'result' => 'Aprovado',
                'attendance_percent' => 90,
                'component_grades' => $grades,
                'source_type' => 'historico',
                'source_reference' => 'HISTORICO-FICTICIO-001',
                'workload_hours' => $priorHours,
                'recorded_by' => $actorId,
                'updated_by' => $actorId,
            ]);

            $prior->forceFill([
                'confirmed_by' => $actorId,
                'confirmed_at' => now(),
                'revision_reason' => 'Conferência exclusivamente fictícia',
                'updated_by' => $actorId,
            ])->save();

            $prior->refresh();
        }

        $selections = array_map(
            fn (array $unit): array => [
                'unit_id' => $unit['unit_id'],
                'source_type' => $network ? 'rede' : 'estudos_anteriores',
                'source_id' => $network ? $entry->id : $prior->id,
            ],
            $requirements
        );

        return [
            'student_id' => $student->id,
            'enrollment_id' => $entry->id,
            'prior_id' => $prior?->id,
            'requirements' => $requirements,
            'selections' => $selections,
        ];
    }

    private function recognize(
        Request $request,
        array $fixture,
        int $expectedVersion = 0,
    ): StudentEjaCompletionVersion {
        return app(EjaCompletionRecords::class)->confirm(
            $request,
            self::ESCOLA_A1,
            $fixture['enrollment_id'],
            $expectedVersion,
            'reconhecida',
            'integralizacao_confirmada',
            '2025-12-18',
            $fixture['selections']
        );
    }

    private function rejects(
        callable $action,
        string $exceptionClass,
        ?string $field = null,
        ?int $status = null,
        ?string $sqlState = null,
    ): void {
        try {
            $action();
        } catch (Throwable $exception) {
            $this->assertInstanceOf(
                $exceptionClass,
                $exception
            );

            if ($field !== null) {
                $this->assertInstanceOf(
                    ValidationException::class,
                    $exception
                );

                $this->assertArrayHasKey(
                    $field,
                    $exception->errors()
                );
            }

            if ($status !== null) {
                $this->assertInstanceOf(
                    HttpException::class,
                    $exception
                );

                $this->assertSame(
                    $status,
                    $exception->getStatusCode()
                );
            }

            if ($sqlState !== null) {
                $this->assertInstanceOf(
                    QueryException::class,
                    $exception
                );

                $this->assertSame(
                    $sqlState,
                    (string) $exception->getCode()
                );
            }

            return;
        }

        $this->fail(
            'A operação deveria ter sido recusada por '.$exceptionClass.'.'
        );
    }
}
```

`app/Console/Commands/ProvisionPostgresProductionRoles.php`

```
<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use PDO;
use RuntimeException;
use Throwable;

class ProvisionPostgresProductionRoles extends Command
{
    protected $signature = 'astuti:permissoes-pg {--confirmar= : Informe PERMISSOES-PG para autorizar o provisionamento}';

    protected $description = 'Configura as contas PostgreSQL de migracao e aplicacao, com auditoria somente de insercao.';

    private const MIGRATION_ROLE = 'astuti_migracao';

    private const APPLICATION_ROLE = 'astuti_aplicacao';

    public function handle(): int
    {
        if ($this->option('confirmar') !== 'PERMISSOES-PG') {
            $this->error('Confirmacao obrigatoria: --confirmar=PERMISSOES-PG.');

            return self::FAILURE;
        }

        $isIntegration = app()->environment('testing') && getenv('ASTUTI_PG_ROLE_INTEGRATION') === '1';
        if (! app()->environment('production') && ! $isIntegration) {
            $this->error('Comando exclusivo de producao ou do ensaio PostgreSQL descartavel de CI.');

            return self::FAILURE;
        }

        try {
            [$host, $port, $platform, $tenant] = $this->targets($isIntegration);
            $adminUser = getenv('ASTUTI_PG_ADMIN_USER');
            $adminPassword = getenv('ASTUTI_PG_ADMIN_PASSWORD');

            // O segredo administrativo so e fornecido ao processo CLI de deploy.
            // Nunca o gravar no .env consumido pelo PHP-FPM ou no config:cache.
            if (! is_string($adminUser) || $adminUser === '' || ! is_string($adminPassword) || $adminPassword === '') {
                throw new RuntimeException('Informe as credenciais administrativas exclusivamente no processo de provisionamento.');
            }

            $maintenance = $this->connect($host, $port, 'postgres', $adminUser, $adminPassword);
            $version = (int) $maintenance->query('SHOW server_version_num')->fetchColumn();
            if ($version < 170000) {
                throw new RuntimeException('O provisionamento exige PostgreSQL 17 ou superior.');
            }

            if ((int) $maintenance->query('SELECT CASE WHEN rolsuper THEN 1 ELSE 0 END FROM pg_roles WHERE rolname = current_user')->fetchColumn() !== 1) {
                throw new RuntimeException('A etapa inicial requer uma conta administrativa PostgreSQL superusuaria, nunca a conta web.');
            }

            $this->createRestrictedRole($maintenance, self::MIGRATION_ROLE);
            $this->createRestrictedRole($maintenance, self::APPLICATION_ROLE);

            $membership = $maintenance->prepare('SELECT 1 FROM pg_auth_members JOIN pg_roles ON pg_roles.oid = pg_auth_members.member WHERE pg_roles.rolname = ? LIMIT 1');
            $membership->execute([self::APPLICATION_ROLE]);
            if ($membership->fetchColumn()) {
                throw new RuntimeException('A conta web nao pode pertencer a outros papeis PostgreSQL.');
            }

            foreach ([[$platform, 'platform_audit_logs'], [$tenant, 'audit_logs']] as [$database, $auditTable]) {
                $this->provisionDatabase($maintenance, $host, $port, $adminUser, $adminPassword, $database, $auditTable);
            }

            $this->info('Papeis configurados nas duas bases. Reexecute este comando apos cada migracao, antes de reabrir a aplicacao.');
            $this->info('Senhas existentes preservadas; para contas novas, defina-as interativamente com psql \\password.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            // Nao incluir SQL, DSN nem credenciais administrativas nos logs.
            $this->error('Provisionamento interrompido (codigo '.(string) $exception->getCode().'): confira destinos, versao e direitos do administrador PostgreSQL.');

            return self::FAILURE;
        }
    }

    /** @return array{string, string, string, string} */
    private function targets(bool $isIntegration): array
    {
        $platform = config('database.connections.platform', []);
        $configuredTenants = config('tenancy.connections', []);
        $configuredTenant = is_array($configuredTenants) && count($configuredTenants) === 1
            ? reset($configuredTenants)
            : null;

        $host = (string) ($platform['host'] ?? '');
        $port = (string) ($platform['port'] ?? '');
        $platformDb = (string) ($platform['database'] ?? '');
        $tenantDb = (string) (is_array($configuredTenant)
            ? ($configuredTenant['database'] ?? '')
            : (getenv('TENANT_DB_DATABASE') ?: ''));

        if (! $isIntegration && (! is_array($configuredTenants) || count($configuredTenants) !== 1)) {
            throw new RuntimeException('Em producao, configure exatamente um municipio no VPS.');
        }

        if (($platform['driver'] ?? null) !== 'pgsql' || ! empty($platform['url'])
            || ! in_array(strtolower($host), ['127.0.0.1', 'localhost', '::1'], true)
            || ! ctype_digit($port) || (int) $port < 1 || (int) $port > 65535
            || ! $this->validDatabase($platformDb) || ! $this->validDatabase($tenantDb)
            || $platformDb === $tenantDb
            || ! in_array(strtolower((string) getenv('ASTUTI_PG_ADMIN_HOST')), [$host, '127.0.0.1', 'localhost', '::1'], true)
            || (string) getenv('ASTUTI_PG_ADMIN_PORT') !== $port) {
            throw new RuntimeException('Destinos PostgreSQL locais invalidos ou coincidentes.');
        }

        if (is_array($configuredTenant) && (
            ($configuredTenant['driver'] ?? null) !== 'pgsql'
            || (string) ($configuredTenant['host'] ?? '') !== $host
            || (string) ($configuredTenant['port'] ?? '') !== $port
        )) {
            throw new RuntimeException('Os dois bancos devem pertencer ao mesmo PostgreSQL local.');
        }

        if ($isIntegration && (! str_ends_with($platformDb, '_test') || ! str_ends_with($tenantDb, '_test'))) {
            throw new RuntimeException('O ensaio so pode usar bancos de teste descartaveis.');
        }

        return [$host, $port, $platformDb, $tenantDb];
    }

    private function validDatabase(string $name): bool
    {
        return preg_match('/\A[a-z][a-z0-9_]{0,62}\z/D', $name) === 1
            && ! in_array($name, ['postgres', 'template0', 'template1'], true);
    }

    private function connect(string $host, string $port, string $db, string $user, string $password): PDO
    {
        return new PDO("pgsql:host={$host};port={$port};dbname={$db}", $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    private function createRestrictedRole(PDO $admin, string $name): void
    {
        $lookup = $admin->prepare('SELECT 1 FROM pg_roles WHERE rolname = ?');
        $lookup->execute([$name]);

        if (! $lookup->fetchColumn()) {
            $admin->exec('CREATE ROLE '.$this->ident($name).' LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION PASSWORD NULL');
        } else {
            // Reaplicacao nao revoga nem troca a senha que o operador definiu.
            $admin->exec('ALTER ROLE '.$this->ident($name).' LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION');
        }
    }

    private function provisionDatabase(PDO $maintenance, string $host, string $port, string $adminUser, string $adminPassword, string $database, string $auditTable): void
    {
        $migration = $this->ident(self::MIGRATION_ROLE);
        $application = $this->ident(self::APPLICATION_ROLE);
        $dbName = $this->ident($database);

        $maintenance->exec("ALTER DATABASE {$dbName} OWNER TO {$migration}");
        $maintenance->exec("REVOKE CREATE, TEMPORARY ON DATABASE {$dbName} FROM PUBLIC, {$application}");
        $maintenance->exec("GRANT CONNECT ON DATABASE {$dbName} TO {$migration}, {$application}");

        $db = $this->connect($host, $port, $database, $adminUser, $adminPassword);
        $db->beginTransaction();

        try {
            $db->exec("ALTER SCHEMA public OWNER TO {$migration}");
            $db->exec('REVOKE ALL ON SCHEMA public FROM PUBLIC');
            $db->exec("REVOKE ALL ON SCHEMA public FROM {$application}");
            $db->exec("GRANT USAGE ON SCHEMA public TO {$application}");

            // Objetos antigos criados pela conta DBA tambem passam a pertencer
            // ao papel de deploy. Nao tocar em membros internos de extensoes.
            $relations = $db->query(<<<'SQL'
                SELECT c.relname, c.relkind
                FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p', 'v', 'm', 'S')
                  AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype = 'e')
                  AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype IN ('a', 'i') AND d.refclassid = 'pg_class'::regclass)
                ORDER BY c.relkind, c.relname
                SQL)->fetchAll(PDO::FETCH_ASSOC);

            foreach ($relations as $relation) {
                $object = $this->ident($relation['relname']);
                $type = match ($relation['relkind']) {
                    'S' => 'SEQUENCE',
                    'v' => 'VIEW',
                    'm' => 'MATERIALIZED VIEW',
                    default => 'TABLE',
                };
                $db->exec("ALTER {$type} public.{$object} OWNER TO {$migration}");
            }

            $functions = $db->query(<<<'SQL'
                SELECT p.proname, pg_get_function_identity_arguments(p.oid) AS args
                FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
                WHERE n.nspname = 'public' AND p.prokind = 'f'
                  AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e')
                SQL)->fetchAll(PDO::FETCH_ASSOC);

            foreach ($functions as $function) {
                $name = $this->ident($function['proname']);
                $db->exec("ALTER FUNCTION public.{$name}({$function['args']}) OWNER TO {$migration}");
            }

            $db->exec('REVOKE ALL ON ALL TABLES IN SCHEMA public FROM PUBLIC');
            $db->exec("REVOKE ALL ON ALL TABLES IN SCHEMA public FROM {$application}");
            $db->exec("GRANT SELECT, INSERT, UPDATE ON ALL TABLES IN SCHEMA public TO {$application}");

            $check = $db->prepare('SELECT to_regclass(?)');
            $check->execute(['public.'.$auditTable]);
            if ($check->fetchColumn() !== null) {
                $audit = $this->ident($auditTable);
                $db->exec("REVOKE ALL ON TABLE public.{$audit} FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT ON TABLE public.{$audit} TO {$application}");
            }

            $check->execute(['public.pnae_nutritionist_assignments']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.pnae_nutritionist_assignments FROM {$application}, PUBLIC");
                $db->exec("REVOKE UPDATE (id, user_id, assignment_type, crn_region, crn_number, credential_number, credential_valid_until, designation_reference, direct_individual_employment, valid_from, valid_until, recorded_by, recorded_at, creation_xact, creation_transaction_at) ON TABLE public.pnae_nutritionist_assignments FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT, UPDATE (valid_until) ON TABLE public.pnae_nutritionist_assignments TO {$application}");
            }

            $check->execute(['public.pnae_nutritionist_assignment_schools']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.pnae_nutritionist_assignment_schools FROM {$application}, PUBLIC");
                $db->exec("REVOKE UPDATE (assignment_id, school_id) ON TABLE public.pnae_nutritionist_assignment_schools FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT ON TABLE public.pnae_nutritionist_assignment_schools TO {$application}");
            }

            $check->execute(['public.student_special_education_state_versions']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.student_special_education_state_versions FROM {$application}, PUBLIC");
                $db->exec("REVOKE UPDATE (id, enrollment_id, school_id, school_year_id, domain_code, state_code, source_code, valid_from, valid_until, recorded_by, recorded_at) ON TABLE public.student_special_education_state_versions FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT, UPDATE (valid_until) ON TABLE public.student_special_education_state_versions TO {$application}");
            }

            $check->execute(['public.enrollment_class_allocations']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.enrollment_class_allocations FROM {$application}, PUBLIC");
                $db->exec("REVOKE UPDATE (id, enrollment_id, school_id, school_year_id, school_class_id, inep_stage_code, class_inep_stage_code, class_type, valid_from, valid_until, recorded_by, recorded_at, source, reason) ON TABLE public.enrollment_class_allocations FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT, UPDATE (valid_until) ON TABLE public.enrollment_class_allocations TO {$application}");
            }

            $check->execute(['public.enrollment_additional_participations']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.enrollment_additional_participations FROM {$application}, PUBLIC");
                $db->exec("REVOKE UPDATE (id, enrollment_id, school_id, offering_school_id, school_year_id, school_class_id, class_type, valid_from, valid_until, recorded_by, recorded_at) ON TABLE public.enrollment_additional_participations FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT, UPDATE (valid_until) ON TABLE public.enrollment_additional_participations TO {$application}");
            }

            $check->execute(['public.school_class_schedule_versions']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.school_class_schedule_versions FROM {$application}, PUBLIC");
                $db->exec("REVOKE UPDATE (id, school_class_id, school_id, school_year_id, mediation, alternance, valid_from, valid_until, recorded_by, recorded_at, reason, creation_xact, creation_transaction_at) ON TABLE public.school_class_schedule_versions FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT, UPDATE (valid_until) ON TABLE public.school_class_schedule_versions TO {$application}");
            }

            $check->execute(['public.school_class_schedule_intervals']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.school_class_schedule_intervals FROM {$application}, PUBLIC");
                $db->exec("REVOKE UPDATE (version_id, school_class_id, weekday, start_minute, end_minute) ON TABLE public.school_class_schedule_intervals FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT ON TABLE public.school_class_schedule_intervals TO {$application}");
            }

            $check->execute(['public.meal_orientation_catalog']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.meal_orientation_catalog FROM {$application}, PUBLIC");
                $db->exec("REVOKE INSERT (catalog_version, code, action_kind), UPDATE (catalog_version, code, action_kind) ON TABLE public.meal_orientation_catalog FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT ON TABLE public.meal_orientation_catalog TO {$application}");
                $columns = $db->query("SELECT count(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'meal_orientation_catalog' AND column_name = 'operational_label'");
                if ((int) $columns->fetchColumn() === 1) {
                    $db->exec("REVOKE INSERT (operational_label), UPDATE (operational_label) ON TABLE public.meal_orientation_catalog FROM {$application}, PUBLIC");
                    $db->exec("GRANT INSERT (catalog_version, code, action_kind, operational_label) ON TABLE public.meal_orientation_catalog TO {$application}");
                }
            }

            $check->execute(['public.meal_orientation_catalog_versions']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.meal_orientation_catalog_versions FROM {$application}, PUBLIC");
                $db->exec("REVOKE INSERT (catalog_version, status, created_by, created_at, published_by, published_at), UPDATE (catalog_version, status, created_by, created_at, published_by, published_at) ON TABLE public.meal_orientation_catalog_versions FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT (catalog_version, created_by), UPDATE (status, published_by) ON TABLE public.meal_orientation_catalog_versions TO {$application}");
            }

            $check->execute(['public.student_meal_orientations']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.student_meal_orientations FROM {$application}, PUBLIC");
                $db->exec("REVOKE UPDATE (id, enrollment_id, school_id, school_year_id, status, valid_from, valid_until, recorded_by, recorded_at, reason_code, confirmed_by, confirmed_at, creation_xact, creation_transaction_at) ON TABLE public.student_meal_orientations FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT, UPDATE (status, valid_until, confirmed_by, confirmed_at) ON TABLE public.student_meal_orientations TO {$application}");
                // O comando também precisa funcionar antes da 000085.
                $columns = $db->query("SELECT count(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'student_meal_orientations' AND column_name IN ('confirmation_basis', 'confirmation_document_date')");
                if ((int) $columns->fetchColumn() === 2) {
                    $db->exec("REVOKE UPDATE (confirmation_basis, confirmation_document_date) ON TABLE public.student_meal_orientations FROM {$application}, PUBLIC");
                    $db->exec("GRANT UPDATE (confirmation_basis, confirmation_document_date) ON TABLE public.student_meal_orientations TO {$application}");
                }
            }

            $check->execute(['public.student_meal_orientation_items']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.student_meal_orientation_items FROM {$application}, PUBLIC");
                $db->exec("REVOKE UPDATE (orientation_id, enrollment_id, school_id, school_year_id, catalog_version, code) ON TABLE public.student_meal_orientation_items FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT ON TABLE public.student_meal_orientation_items TO {$application}");
            }

            if ($auditTable === 'audit_logs') {
                $literacyTables = [
                    'literacy_rubric_versions' => [
                        'columns' => 'id, version, status, created_by, created_at, published_by, published_at',
                        'insert' => 'id, version, created_by',
                        'update' => 'status, published_by',
                    ],
                    'literacy_rubric_levels' => [
                        'columns' => 'rubric_version_id, domain_code, level_code, label, description',
                        'insert' => 'rubric_version_id, domain_code, level_code, label, description',
                        'update' => null,
                    ],
                    'literacy_observation_versions' => [
                        'columns' => 'id, observation_id, revision, previous_version_id, enrollment_id, school_id, school_year_id, school_class_id, academic_period_id, term, period_kind, rubric_version_id, observed_on, writing_level_code, reading_level_code, writing_domain_code, reading_domain_code, revision_reason_code, recorded_by, recorded_at',
                        'insert' => 'id, observation_id, revision, previous_version_id, enrollment_id, school_id, school_year_id, school_class_id, academic_period_id, term, rubric_version_id, observed_on, writing_level_code, reading_level_code, revision_reason_code, recorded_by',
                        'update' => null,
                    ],
                ];
                $literacyTables['special_education_pedagogical_versions'] = [
                    'columns' => 'id, enrollment_id, school_id, school_year_id, kind, revision, previous_version_id, status, valid_from, review_due_on, review_interval_days, barriers, accessibility_resources, objectives, strategies, aee_teacher_participated, regular_teacher_participated, coordination_participated, family_informed, closed_on, recorded_by, recorded_at',
                    'insert' => 'id, enrollment_id, school_id, school_year_id, kind, revision, previous_version_id, status, valid_from, review_due_on, review_interval_days, barriers, accessibility_resources, objectives, strategies, aee_teacher_participated, regular_teacher_participated, coordination_participated, family_informed, closed_on, recorded_by',
                    'update' => null,
                ];
                foreach ($literacyTables as $table => $permissions) {
                    $check->execute(['public.'.$table]);
                    if ($check->fetchColumn() === null) {
                        continue;
                    }
                    $object = $this->ident($table);
                    $columns = $permissions['columns'];
                    $db->exec("REVOKE ALL ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("REVOKE INSERT ({$columns}), UPDATE ({$columns}) ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("GRANT SELECT, INSERT ({$permissions['insert']}) ON TABLE public.{$object} TO {$application}");
                    if ($permissions['update'] !== null) {
                        $db->exec("GRANT UPDATE ({$permissions['update']}) ON TABLE public.{$object} TO {$application}");
                    }
                }
            }

            if ($auditTable === 'audit_logs') {
                $check->execute(['public.active_search_episode_events']);
                if ($check->fetchColumn() !== null) {
                    $object = $this->ident('active_search_episode_events');
                    $insert = 'id, episode_id, enrollment_id, school_id, school_year_id, revision, previous_version_id, event_code, event_on, responsible_user_id, next_action_code, due_on, closure_code, recorded_by';
                    $columns = $insert.', return_evidence, recorded_at';
                    $db->exec("REVOKE ALL ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("REVOKE INSERT ({$columns}), UPDATE ({$columns}) ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("GRANT SELECT, INSERT ({$insert}) ON TABLE public.{$object} TO {$application}");
                }
                $menuTables = [
                    'pnae_food_genres' => 'id, name, recorded_by',
                    'pnae_recipe_versions' => 'id, series_id, revision, previous_version_id, status, name, preparation, yield_portions, ingredients, recorded_by',
                    'pnae_menu_versions' => 'id, series_id, revision, previous_version_id, status, school_year_id, category_code, valid_from, valid_until, slots, recorded_by',
                    'pnae_menu_exceptions' => 'id, school_id, menu_version_id, service_on, meal_code, position, replacement_recipe_id, reason_code, recorded_by',
                    'pnae_menu_served_versions' => 'id, school_id, menu_version_id, service_on, meal_code, recorded_by',
                    'assessment_launch_windows' => 'id, school_year_id, academic_period_id, school_id, stage_group, revision, previous_version_id, opens_on, closes_on, recorded_by, reason',
                    'pnae_meal_execution_versions' => 'id, school_id, menu_version_id, service_on, meal_code, revision, previous_version_id, status, planned_portions, produced_portions, served_portions, leftover_portions, served_version_id, reason_code, revision_reason_code, recorded_by',
                ];
                foreach ($menuTables as $table => $insert) {
                    $check->execute(['public.'.$table]);
                    if ($check->fetchColumn() === null) {
                        continue;
                    }
                    $object = $this->ident($table);
                    $columns = $insert.', recorded_at'.($table === 'pnae_menu_served_versions' ? ', served_recipes' : '')
                        .($table === 'assessment_launch_windows' ? ', year_starts_on, year_ends_on' : '');
                    $db->exec("REVOKE ALL ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("REVOKE INSERT ({$columns}), UPDATE ({$columns}) ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("GRANT SELECT, INSERT ({$insert}) ON TABLE public.{$object} TO {$application}");
                }
                $supportTables = [
                    'aee_offer_versions' => 'id, offer_id, enrollment_id, school_id, school_year_id, revision, previous_version_id, active, staff_member_id, function_code, space_code, weekday, start_minute, end_minute, valid_from, valid_until, recorded_by',
                    'aee_session_versions' => 'id, offer_version_id, offer_id, session_on, revision, previous_version_id, outcome_code, cancellation_code, presence_code, pedagogical_note, recorded_by',
                    'school_support_needs' => 'id, enrollment_id, school_id, school_year_id, function_code, valid_from, valid_until, recorded_by',
                    'school_support_decisions' => 'id, need_id, revision, previous_version_id, decision_code, effective_on, recorded_by',
                    'school_support_assignments' => 'id, need_id, decision_id, revision, previous_version_id, staff_member_id, function_code, valid_from, valid_until, recorded_by',
                    'school_support_absences' => 'id, assignment_id, staff_member_id, school_id, absent_on, recorded_by',
                    'school_support_substitutions' => 'id, assignment_id, absence_id, substitute_staff_member_id, service_on, revision, previous_version_id, recorded_by',
                ];
                foreach ($supportTables as $table => $insert) {
                    $check->execute(['public.'.$table]);
                    if ($check->fetchColumn() === null) {
                        continue;
                    }
                    $object = $this->ident($table);
                    $columns = $insert.', recorded_at';
                    $db->exec("REVOKE ALL ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("REVOKE INSERT ({$columns}), UPDATE ({$columns}) ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("GRANT SELECT, INSERT ({$insert}) ON TABLE public.{$object} TO {$application}");
                }
            }

            if ($auditTable === 'audit_logs') {
                $archiveTables = [
                    'archive_documents' => 'id, school_id, student_id, custody_enrollment_id, school_year_id, series, source_type, status, recorded_by, recorded_at',
                    'archive_originals' => 'id, document_id, school_id, student_id, storage_key, mime_type, size_bytes, sha256, received_at, status',
                    'archive_document_versions' => 'id, document_id, school_id, student_id, original_id, version_number, previous_version_number, received_at, received_by, source_type, document_date, digitized_on, reason_code, status',
                ];
                foreach ($archiveTables as $table => $columns) {
                    $check->execute(['public.'.$table]);
                    if ($check->fetchColumn() !== null) {
                        $object = $this->ident($table);
                        $db->exec("REVOKE ALL ON TABLE public.{$object} FROM {$application}, PUBLIC");
                        $db->exec("REVOKE UPDATE ({$columns}) ON TABLE public.{$object} FROM {$application}, PUBLIC");
                        $db->exec("GRANT SELECT, INSERT, UPDATE (status) ON TABLE public.{$object} TO {$application}");
                    }
                }
            }

            // Apenas a base central mantem as tabelas efemeras do Laravel.
            // Logout, limpeza de sessoes, cache e filas precisam de DELETE,
            // mas isso nunca se estende a usuarios, matriculas ou auditoria.
            if ($auditTable === 'audit_logs') {
                $check->execute(['public.student_merges']);
                if ($check->fetchColumn() !== null) {
                    $db->exec("REVOKE ALL ON TABLE public.student_merges FROM {$application}, PUBLIC");
                    $db->exec("GRANT SELECT, INSERT, UPDATE (reverted_by, reverted_at, revert_reason) ON TABLE public.student_merges TO {$application}");
                }
                $check->execute(['public.student_merge_moves']);
                if ($check->fetchColumn() !== null) {
                    $db->exec("REVOKE ALL ON TABLE public.student_merge_moves FROM {$application}, PUBLIC");
                    $db->exec("GRANT SELECT, INSERT ON TABLE public.student_merge_moves TO {$application}");
                }

                // EJA02: a política municipal é configurada por autoridade
                // administrativa, nunca pela conta web.
                $check->execute(['public.eja_completion_policies']);
                if ($check->fetchColumn() !== null) {
                    $object = $this->ident('eja_completion_policies');
                    $columns = 'id, version, inep_stage_code, required_minutes, confirmation_role, normative_reference, curricular_requirements, recorded_by, recorded_at';

                    $db->exec("REVOKE ALL ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("REVOKE INSERT ({$columns}), UPDATE ({$columns}) ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("GRANT SELECT ON TABLE public.{$object} TO {$application}");
                }

                // EJA02: decisões acadêmicas imutáveis, sem UPDATE, DELETE
                // ou TRUNCATE. A confirmação temporal pertence ao banco.
                $check->execute(['public.student_eja_completion_versions']);
                if ($check->fetchColumn() !== null) {
                    $object = $this->ident('student_eja_completion_versions');
                    $insert = 'id, student_id, school_id, school_year_id, student_enrollment_id, policy_id, inep_stage_code, version, previous_version_id, decision, required_minutes, recognized_minutes, completed_on, recognized_units, evidence_sha256, reason_code, confirmed_by';
                    $columns = $insert.', previous_version_number, confirmed_at';

                    $db->exec("REVOKE ALL ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("REVOKE INSERT ({$columns}), UPDATE ({$columns}) ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("GRANT SELECT, INSERT ({$insert}) ON TABLE public.{$object} TO {$application}");
                }
            }
            if ($auditTable === 'platform_audit_logs') {
                foreach (['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens'] as $table) {
                    $check->execute(['public.'.$table]);
                    if ($check->fetchColumn() !== null) {
                        $db->exec('GRANT DELETE ON TABLE public.'.$this->ident($table)." TO {$application}");
                    }
                }
            }

            $db->exec('REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM PUBLIC');
            $db->exec("REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM {$application}");
            $db->exec("GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO {$application}");

            // Futuras tabelas, inclusive novas tabelas de auditoria, nao
            // recebem UPDATE por padrao. Depois de migrar, rode novamente
            // para liberar UPDATE somente nas tabelas operacionais existentes.
            $db->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$migration} REVOKE ALL ON TABLES FROM {$application}");
            $db->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$migration} IN SCHEMA public REVOKE ALL ON TABLES FROM {$application}");
            $db->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$migration} IN SCHEMA public GRANT SELECT, INSERT ON TABLES TO {$application}");
            $db->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$migration} IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO {$application}");

            $db->commit();
        } catch (Throwable $exception) {
            $db->rollBack();

            throw $exception;
        }
    }

    private function ident(string $value): string
    {
        return '"'.str_replace('"', '""', $value).'"';
    }
}
```

**Limites e pendências para revisão:**

- Pint, PHPUnit, migração PostgreSQL e CI não executados. Nenhum commit ou PR publicado. Os arquivos constituem a proposta de implementação para sua validação.
- A configuração normativa é versionada por município e inicialmente vazia. Não existe autorização implícita de confirmação. O fluxo administrativo de cadastramento da política ficará para etapa posterior.
- O reconhecimento de estudos anteriores depende de conferência humana fundamentada. Equivalência de nota, isoladamente, não gera crédito de horas. A distribuição normativa das horas entre áreas deverá ser homologada na configuração curricular municipal.
- A integração com o acervo, a transferência da responsabilidade pela decisão entre escolas e o tratamento de decisões EJA na unificação de estudantes não foram implementados. As referências preservadas podem impedir uma unificação, devendo esse comportamento ser revisado antes da disponibilização operacional.
- A auditoria registra operação, identificador da decisão e ator, sem copiar o conteúdo das evidências.
- EJA03 e EJA04 não iniciados. Nenhuma tela, rota, controlador, emissão ou alteração em `CompletionCertificate`, `RenewalStage`, histórico escolar ou resultados finais. A revalidação integral das evidências e das pendências será obrigatória antes da futura emissão.
