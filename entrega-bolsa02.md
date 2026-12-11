# **BOLSA02 - Cadastro protegido do Bolsa Família**

**Base:** `main 3ace7c4`, com os ajustes no relatório aplicados após a integração do PR #527. Consultei também o código efetivo do #527, incluindo as alterações realizadas pelo programador-chefe.

## **1. Decisões de arquitetura**

| Item                    | Implementação proposta                                    |
| ----------------------- | --------------------------------------------------------- |
| Migração                | `2026_12_11_000098`                                       |
| Cadastro social         | Tabela `student_social_benefits`, relacionamento 1:1      |
| NIS                     | Opcional, 11 dígitos, dígito verificador validado         |
| Criptografia            | Cast `encrypted` do Laravel                               |
| Beneficiário            | Booleano anulável: sim, não ou não informado              |
| Rastreabilidade         | Autor, data da atualização e revisão                      |
| Direção escolar         | Somente alunos ativos da própria escola                   |
| Secretaria escolar      | Somente alunos ativos da própria escola                   |
| Gestão municipal        | Mediante designação específica                            |
| Professores             | Sem acesso                                                |
| Segundo fator           | Recente, obrigatório, sem bypass                          |
| Cadastro geral do aluno | Apenas link para a área protegida                         |
| Relatório do Presença   | Filtro opcional de beneficiários, com NIS mascarado       |
| Impressão               | NIS sempre mascarado                                      |
| Unificação              | Bloqueada quando o cadastro de origem possui ficha social |

Não utilizaria HMAC nesta etapa. Não existe requisito aprovado de busca pelo NIS ou de unicidade global. A criptografia reversível autenticada permite recuperar o número quando necessário, sem criar um identificador determinístico adicional no banco.

A designação municipal ficará em uma segunda tabela, na mesma migração, vinculada ao identificador do vínculo funcional (`membership_id`). A conta web poderá consultar essa designação, mas não concedê-la a si própria.

O indicador de beneficiário representa a **última informação registrada**, não uma confirmação federal nem uma reconstrução histórica da condição de beneficiário.

## **2. Arquivos novos completos**

### `database/migrations/tenant/2026_12_11_000098_create_student_social_benefits.php`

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
CREATE TABLE student_social_benefits (
    student_id uuid PRIMARY KEY REFERENCES students(id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,

    nis text,

    beneficiary boolean,

    revision integer NOT NULL DEFAULT 1
        CHECK (revision > 0),

    updated_by uuid NOT NULL,

    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),

    CHECK (nis IS NULL OR char_length(nis) > 11)
);

COMMENT ON TABLE student_social_benefits IS
    'Cadastro social opcional e restrito. Não integra a matrícula nem confirma benefício federal.';

COMMENT ON COLUMN student_social_benefits.nis IS
    'NIS criptografado pela aplicação. Nunca armazenar o identificador em texto claro.';

COMMENT ON COLUMN student_social_benefits.beneficiary IS
    'Última informação registrada: true, false ou null quando não informado.';

COMMENT ON COLUMN student_social_benefits.updated_by IS
    'Identificador do usuário responsável pela última alteração.';

CREATE TABLE social_benefit_operator_assignments (
    membership_id uuid PRIMARY KEY,

    designated_by uuid NOT NULL,

    designated_at timestamptz NOT NULL DEFAULT clock_timestamp(),

    revoked_at timestamptz,

    CHECK (
        revoked_at IS NULL
        OR revoked_at >= designated_at
    )
);

COMMENT ON TABLE social_benefit_operator_assignments IS
    'Designações administrativas de gestores municipais autorizados a operar o cadastro social.';

COMMENT ON COLUMN social_benefit_operator_assignments.membership_id IS
    'Vínculo municipal ativo existente na base platform. Conferido pela aplicação a cada acesso.';

CREATE TRIGGER student_merge_reference_guard
    BEFORE INSERT OR UPDATE ON student_social_benefits
    FOR EACH ROW
    EXECUTE FUNCTION guard_student_merge_reference();

REVOKE ALL ON student_social_benefits,
    social_benefit_operator_assignments FROM PUBLIC;

DO $$
BEGIN
    IF EXISTS (
        SELECT 1
        FROM pg_roles
        WHERE rolname = 'astuti_aplicacao'
    ) THEN
        REVOKE ALL ON student_social_benefits,
            social_benefit_operator_assignments
            FROM astuti_aplicacao;

        GRANT SELECT, INSERT (
            student_id,
            nis,
            beneficiary,
            revision,
            updated_by,
            updated_at
        ), UPDATE (
            nis,
            beneficiary,
            revision,
            updated_by,
            updated_at
        ) ON student_social_benefits TO astuti_aplicacao;

        GRANT SELECT ON social_benefit_operator_assignments
            TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        $db = DB::connection('tenant');

        $db->statement(
            'LOCK TABLE student_social_benefits, social_benefit_operator_assignments IN ACCESS EXCLUSIVE MODE'
        );

        if ($db->table('student_social_benefits')->exists()
            || $db->table('social_benefit_operator_assignments')->exists()) {
            throw new RuntimeException(
                'Existem registros sociais ou designações. Reversão recusada.'
            );
        }

        $db->unprepared(<<<'SQL'
DROP TABLE student_social_benefits;
DROP TABLE social_benefit_operator_assignments;
SQL);
    }
};
```

### `app/Models/Tenant/StudentSocialBenefit.php`

```
<?php

namespace App\Models\Tenant;

final class StudentSocialBenefit extends TenantModel
{
    protected $table = 'student_social_benefits';

    protected $primaryKey = 'student_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'student_id',
        'nis',
        'beneficiary',
        'revision',
        'updated_by',
        'updated_at',
    ];

    protected $hidden = [
        'nis',
        'beneficiary',
    ];

    protected function casts(): array
    {
        return [
            'nis' => 'encrypted',
            'beneficiary' => 'boolean',
            'revision' => 'integer',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function maskedNis(): ?string
    {
        $nis = $this->nis;

        return $nis === null
            ? null
            : '*******'.substr($nis, -4);
    }

    public function beneficiaryLabel(): string
    {
        return match ($this->beneficiary) {
            true => 'Sim',
            false => 'Não',
            null => 'Não informado',
        };
    }
}
```

Não adicionar relacionamento automático em `Student`, nem incluir a ficha social em `$with`, consultas gerais ou serializações do cadastro escolar.

### `app/Students/Nis.php`

```
<?php

namespace App\Students;

use SensitiveParameter;

final class Nis
{
    private const WEIGHTS = [
        3, 2, 9, 8, 7, 6, 5, 4, 3, 2,
    ];

    public static function valid(
        #[SensitiveParameter]
        mixed $value,
    ): bool {
        if (! is_string($value)
            || preg_match('/\A[0-9]{11}\z/D', $value) !== 1) {
            return false;
        }

        // Sequências de dígitos repetidos não representam um NIS válido.
        if (count(array_unique(str_split($value))) === 1) {
            return false;
        }

        $sum = 0;

        foreach (self::WEIGHTS as $index => $weight) {
            $sum += ((int) $value[$index]) * $weight;
        }

        $digit = 11 - ($sum % 11);

        if ($digit >= 10) {
            $digit = 0;
        }

        return $digit === (int) $value[10];
    }
}
```

A validação comprova apenas a consistência matemática do identificador. Não comprova sua existência, titularidade ou vínculo com benefício federal.

### `app/Students/SocialBenefitAccess.php`

```
<?php

namespace App\Students;

use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final class SocialBenefitAccess
{
    public function allows(
        User $user,
        Municipality $municipality,
        ?School $school = null,
    ): bool {
        if ($user->status !== 'active'
            || $municipality->status !== 'active'
            || app(TenantContext::class)->current()?->id
                !== $municipality->id) {
            return false;
        }

        if ($school !== null && $school->status !== 'active') {
            return false;
        }

        $memberships = Membership::query()
            ->where('user_id', $user->id)
            ->where('municipality_id', $municipality->id)
            ->where('status', 'active')
            ->whereIn('role', [
                'municipal_manager',
                'school_director',
                'school_secretary',
            ])
            ->get(['id', 'role']);

        $municipalIds = $memberships
            ->where('role', 'municipal_manager')
            ->pluck('id')
            ->all();

        if ($municipalIds !== []
            && DB::connection('tenant')
                ->table('social_benefit_operator_assignments')
                ->whereIn('membership_id', $municipalIds)
                ->whereNull('revoked_at')
                ->where('designated_at', '<=', now())
                ->exists()) {
            return true;
        }

        // A gestão escolar não recebe acesso à rede.
        if ($school === null) {
            return false;
        }

        $schoolMemberships = $memberships
            ->whereIn('role', [
                'school_director',
                'school_secretary',
            ])
            ->pluck('id')
            ->all();

        if ($schoolMemberships === []) {
            return false;
        }

        return DB::connection('platform')
            ->table('school_scopes')
            ->whereIn('membership_id', $schoolMemberships)
            ->where('school_id', $school->id)
            ->exists();
    }
}
```

### `app/Http/Controllers/StudentSocialBenefitController.php`

```
<?php

namespace App\Http\Controllers;

use App\Audit\AuditTrail;
use App\Models\Tenant\School;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentSocialBenefit;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Students\Nis;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class StudentSocialBenefitController extends Controller
{
    private const PRIVATE_HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function edit(
        Request $request,
        string $municipio,
        string $escola,
        string $aluno,
    ): Response {
        [$municipality, $school, $student] = $this->authorizedStudent(
            $request,
            $escola,
            $aluno,
        );

        $reveal = $request->query('revelar');

        abort_unless(
            $reveal === null || $reveal === '1',
            422,
            'Formato de consulta inválido.',
        );

        $profile = StudentSocialBenefit::query()->find($student->id);

        $maskedNis = $profile?->maskedNis();

        $fullNis = $reveal === '1' ? $profile?->nis : null;

        $beneficiary = $profile?->beneficiaryLabel()
            ?? 'Não informado';

        $revision = $profile?->revision ?? 0;

        $updatedAt = $profile?->updated_at
            ?->setTimezone('America/Sao_Paulo')
            ->format('d/m/Y H:i');

        $updatedBy = $profile === null
            ? null
            : User::query()
                ->whereKey($profile->updated_by)
                ->value('name');

        $this->authorizedStudent($request, $escola, $aluno);

        app(AuditTrail::class)->record(
            'tenant',
            $fullNis !== null
                ? 'social_benefit.nis_revealed'
                : 'social_benefit.viewed',
            StudentSocialBenefit::class,
            $student->id,
            null,
            [
                'student_id' => $student->id,
                'school_id' => $school->id,
                'nis_present' => $maskedNis !== null,
                'revision' => $revision,
            ],
        );

        return response()->view(
            'students.social-benefits.edit',
            compact(
                'municipality',
                'school',
                'student',
                'maskedNis',
                'fullNis',
                'beneficiary',
                'revision',
                'updatedAt',
                'updatedBy',
            ),
            200,
            self::PRIVATE_HEADERS,
        );
    }

    public function update(
        Request $request,
        string $municipio,
        string $escola,
        string $aluno,
    ): RedirectResponse {
        [$municipality, $school, $student] = $this->authorizedStudent(
            $request,
            $escola,
            $aluno,
        );

        abort_if($request->isJson(), 415);

        $parameters = [
            'municipio' => $municipality->slug,
            'escola' => $school->id,
            'aluno' => $student->id,
        ];

        $back = fn (): RedirectResponse => redirect()->route(
            'school.students.social-benefits.edit',
            $parameters,
            303,
        );

        // Ler exclusivamente o corpo do formulário, nunca a query.
        $validator = Validator::make(
            $request->request->all(),
            [
                'nis' => [
                    'nullable',
                    'string',
                    'size:11',
                    function (
                        string $attribute,
                        mixed $value,
                        \Closure $fail,
                    ): void {
                        if (! Nis::valid($value)) {
                            $fail('Informe um NIS com dígito verificador válido.');
                        }
                    },
                ],
                'remove_nis' => [
                    'nullable',
                    Rule::in(['1']),
                ],
                'beneficiary' => [
                    'nullable',
                    Rule::in(['yes', 'no', 'unknown']),
                ],
                'revision' => [
                    'required',
                    'integer',
                    'min:0',
                    'max:2147483646',
                ],
            ],
        );

        // Nunca usar withInput(), old() ou lançar uma ValidationException
        // que possa guardar o identificador recusado na sessão.
        if ($validator->fails()) {
            return $back()->withErrors([
                'social_benefit' => 'Confira o NIS e os demais campos do cadastro social.',
            ]);
        }

        $data = $validator->validated();

        if (($data['remove_nis'] ?? null) === '1'
            && ($data['nis'] ?? null) !== null) {
            return $back()->withErrors([
                'social_benefit' => 'Escolha entre substituir ou remover o NIS.',
            ]);
        }

        $result = DB::connection('tenant')->transaction(
            function () use (
                $request,
                $escola,
                $aluno,
                $data,
            ): string {
                [, $school, $student] = $this->authorizedStudent(
                    $request,
                    $escola,
                    $aluno,
                    lock: true,
                );

                // A identidade do aluno é bloqueada antes da ficha,
                // inclusive na primeira inclusão.
                $profile = StudentSocialBenefit::query()
                    ->lockForUpdate()
                    ->find($student->id);

                $revision = $profile?->revision ?? 0;

                if ($revision !== (int) $data['revision']) {
                    return 'conflict';
                }

                $previousNis = $profile?->nis;
                $previousBeneficiary = $profile?->beneficiary;

                $nis = ($data['remove_nis'] ?? null) === '1'
                    ? null
                    : ($data['nis'] ?? $previousNis);

                $beneficiary = match ($data['beneficiary'] ?? null) {
                    'yes' => true,
                    'no' => false,
                    'unknown' => null,
                    default => $previousBeneficiary,
                };

                $nisChanged = $previousNis !== $nis;

                $beneficiaryChanged =
                    $previousBeneficiary !== $beneficiary;

                if (! $nisChanged && ! $beneficiaryChanged) {
                    return 'unchanged';
                }

                $profile ??= new StudentSocialBenefit([
                    'student_id' => $student->id,
                ]);

                $profile->fill([
                    'beneficiary' => $beneficiary,
                    'revision' => $revision + 1,
                    'updated_by' => $request->user()->id,
                    'updated_at' => now(),
                ]);

                if ($nisChanged) {
                    $profile->nis = $nis;
                }

                $this->authorizedStudent(
                    $request,
                    $escola,
                    $aluno,
                );

                $profile->save();

                app(AuditTrail::class)->record(
                    'tenant',
                    $revision === 0
                        ? 'social_benefit.created'
                        : 'social_benefit.updated',
                    StudentSocialBenefit::class,
                    $student->id,
                    null,
                    [
                        'student_id' => $student->id,
                        'school_id' => $school->id,
                        'nis_present' => $nis !== null,
                        'nis_changed' => $nisChanged,
                        'beneficiary_changed' => $beneficiaryChanged,
                        'revision' => $profile->revision,
                    ],
                );

                return 'saved';
            },
            3,
        );

        if ($result === 'conflict') {
            return $back()->withErrors([
                'social_benefit' => 'O cadastro foi atualizado por outra pessoa. Confira novamente antes de salvar.',
            ]);
        }

        return $back()->with(
            'status',
            $result === 'unchanged'
                ? 'Nenhuma alteração necessária.'
                : 'Cadastro social atualizado.',
        );
    }

    private function authorizedStudent(
        Request $request,
        string $escola,
        string $aluno,
        bool $lock = false,
    ): array {
        $municipality = $request->attributes->get(
            'astuti.municipality',
        );

        $school = School::query()
            ->where('status', 'active')
            ->findOrFail($escola);

        $actor = $request->user()?->fresh();

        abort_if($actor === null, 403);

        Gate::forUser($actor)->authorize(
            'manageSocialBenefits',
            [$school, $municipality],
        );

        abort_unless(
            app(TwoFactorSession::class)
                ->isRecentlyVerifiedWithoutBypass($request, $actor),
            403,
        );

        $query = Student::query()
            ->whereHas(
                'enrollments',
                fn ($query) => $query
                    ->where('school_id', $school->id)
                    ->where('status', 'active'),
            );

        if ($lock) {
            $query->lockForUpdate();
        }

        $student = $query->find($aluno);

        abort_if($student === null, 403);

        if ($lock) {
            $enrollment = StudentEnrollment::query()
                ->where('student_id', $student->id)
                ->where('school_id', $school->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first(['id']);

            abort_if($enrollment === null, 403);
        }

        return [$municipality, $school, $student];
    }
}
```

### `resources/views/students/social-benefits/panel.blade.php`

```
@can('manageSocialBenefits', [$school, $municipality])
    <section class="folha cartao"
             aria-labelledby="titulo-cadastro-social">
        <div class="folha-corpo">
            <h2 id="titulo-cadastro-social">
                Cadastro social
            </h2>

            <p>
                Informações opcionais do Bolsa Família.
                A consulta e a atualização exigem confirmação
                recente do segundo fator de autenticação.
            </p>

            <a class="botao secundario"
               href="{{ route('school.students.social-benefits.edit', [
                   'municipio' => $municipality->slug,
                   'escola' => $school->id,
                   'aluno' => $student->id,
               ]) }}">
                Consultar cadastro social
            </a>
        </div>
    </section>
@endcan
```

### `resources/views/students/social-benefits/edit.blade.php`

```
@extends('layouts.municipal')

@php
    $parameters = [
        'municipio' => $municipality->slug,
        'escola' => $school->id,
        'aluno' => $student->id,
    ];

    $url = route(
        'school.students.social-benefits.edit',
        $parameters,
    );
@endphp

@section('title', 'Cadastro social')
@section('body-class', 'pagina-cadastro-social')

@push('head')
    <link rel="stylesheet"
          href="{{ asset('css/student-social-benefits.css') }}?v={{ filemtime(public_path('css/student-social-benefits.css')) }}">
@endpush

@section('trilha')
    <a href="{{ route('school.students.show', $parameters) }}">
        {{ $student->full_name }}
    </a>

    <x-icon name="seta" :size="16" />

    <span aria-current="page">Cadastro social</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Acesso restrito</span>

            <h1>Cadastro social</h1>

            <p>{{ $student->full_name }} · {{ $school->name }}</p>
        </div>

        <a class="botao secundario"
           href="{{ route('school.students.show', $parameters) }}">
            Voltar à ficha do aluno
        </a>
    </div>

    @if (session('status'))
        <div class="status-sucesso" role="status">
            {{ session('status') }}
        </div>
    @endif

    @error('social_benefit')
        <div class="erro" role="alert">
            {{ $message }}
        </div>
    @enderror

    <div class="nota" role="note">
        <x-icon name="escudo" />

        <div>
            <strong>Informações de acesso restrito</strong>

            <p>
                O NIS e a condição de beneficiário são opcionais.
                A falta dessas informações não impede a matrícula
                nem a frequência escolar.
            </p>

            <p>
                O cadastro representa a última informação registrada.
                Não constitui confirmação do Governo Federal.
            </p>

            <p>
                A consulta, a visualização do NIS completo
                e as alterações são auditadas.
            </p>
        </div>
    </div>

    <section class="folha"
             aria-labelledby="titulo-informacoes-sociais">
        <div class="folha-cabecalho">
            <div>
                <h2 id="titulo-informacoes-sociais">
                    Informações registradas
                </h2>
            </div>
        </div>

        <div class="folha-corpo">
            <dl class="cadastro-social-dados">
                <div>
                    <dt>NIS</dt>

                    <dd>{{ $maskedNis ?? 'Não informado' }}</dd>
                </div>

                <div>
                    <dt>Beneficiário do Bolsa Família</dt>

                    <dd>{{ $beneficiary }}</dd>
                </div>

                <div>
                    <dt>Última atualização</dt>

                    <dd>{{ $updatedAt ?? 'Nenhuma atualização' }}</dd>
                </div>

                <div>
                    <dt>Atualizado por</dt>

                    <dd>{{ $updatedBy ?? 'Não informado' }}</dd>
                </div>
            </dl>

            @if ($maskedNis !== null)
                <div class="cadastro-social-reservado">
                    @if ($fullNis !== null)
                        <div class="nota cadastro-social-revelado">
                            <div>
                                <strong>NIS completo</strong>

                                <p>{{ $fullNis }}</p>

                                <a class="botao secundario"
                                   href="{{ $url }}">
                                    Ocultar NIS completo
                                </a>
                            </div>
                        </div>
                    @else
                        <a class="botao secundario"
                           href="{{ route(
                               'school.students.social-benefits.edit',
                               [...$parameters, 'revelar' => '1'],
                           ) }}">
                            Visualizar NIS completo
                        </a>
                    @endif
                </div>
            @endif
        </div>
    </section>

    <section class="folha cadastro-social-reservado"
             aria-labelledby="titulo-atualizacao-social">
        <div class="folha-cabecalho">
            <div>
                <h2 id="titulo-atualizacao-social">
                    Atualizar cadastro social
                </h2>

                <p>Todos os dados sociais são opcionais.</p>
            </div>
        </div>

        <div class="folha-corpo">
            <form method="POST"
                  autocomplete="off"
                  action="{{ route(
                      'school.students.social-benefits.update',
                      $parameters,
                  ) }}">
                @csrf

                <input type="hidden"
                       name="revision"
                       value="{{ $revision }}">

                <div class="formulario-grade">
                    <div class="formulario-campo">
                        <label class="rotulo" for="nis">
                            Novo NIS
                        </label>

                        <input class="entrada"
                               id="nis"
                               name="nis"
                               type="text"
                               inputmode="numeric"
                               pattern="[0-9]{11}"
                               maxlength="11"
                               autocomplete="off"
                               aria-describedby="ajuda-nis">

                        <small id="ajuda-nis">
                            Informe os 11 dígitos sem pontuação.
                            Deixe em branco para manter o NIS atual.
                        </small>
                    </div>

                    <div class="formulario-campo">
                        <label class="rotulo" for="beneficiary">
                            Beneficiário do Bolsa Família
                        </label>

                        <select class="entrada"
                                name="beneficiary"
                                id="beneficiary">
                            <option value="unknown"
                                @selected($beneficiary === 'Não informado')>
                                Não informado
                            </option>

                            <option value="yes"
                                @selected($beneficiary === 'Sim')>
                                Sim
                            </option>

                            <option value="no"
                                @selected($beneficiary === 'Não')>
                                Não
                            </option>
                        </select>
                    </div>
                </div>

                @if ($maskedNis !== null)
                    <div class="cadastro-social-remover">
                        <label>
                            <input type="checkbox"
                                   name="remove_nis"
                                   value="1">

                            Remover o NIS cadastrado
                        </label>
                    </div>
                @endif

                <div class="cadastro-social-acoes">
                    <button class="botao" type="submit">
                        Salvar cadastro social
                    </button>

                    <a class="botao secundario"
                       href="{{ route(
                           'school.students.show',
                           $parameters,
                       ) }}">
                        Cancelar
                    </a>
                </div>
            </form>
        </div>
    </section>
@endsection
```

### `public/css/student-social-benefits.css`

```
.cadastro-social-dados {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 16px;
    margin: 0 0 16px;
}

.cadastro-social-dados dt {
    font-weight: 600;
}

.cadastro-social-dados dd {
    margin: 6px 0 0;
    overflow-wrap: anywhere;
}

.cadastro-social-revelado {
    margin-top: 12px;
}

.cadastro-social-revelado p {
    margin: 8px 0 12px;
    font-size: 1.15rem;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
}

.cadastro-social-remover {
    margin-top: 16px;
}

.cadastro-social-remover label {
    display: flex;
    align-items: center;
    gap: 8px;
}

.cadastro-social-acoes {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin-top: 18px;
}

@media screen and (max-width: 640px) {
    .cadastro-social-dados {
        grid-template-columns: minmax(0, 1fr);
    }

    .cadastro-social-acoes {
        flex-direction: column;
        align-items: stretch;
    }
}

@media print {
    .pagina-cadastro-social .cadastro-social-reservado {
        display: none !important;
    }
}
```

### `app/Presenca/SocialBenefitReportSelection.php`

```
<?php

namespace App\Presenca;

use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentSocialBenefit;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Students\SocialBenefitAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

final class SocialBenefitReportSelection
{
    public function __construct(
        private readonly SocialBenefitAccess $access,
        private readonly TwoFactorSession $twoFactor,
    ) {}

    public function allowed(
        Request $request,
        Municipality $municipality,
        ?School $school,
    ): bool {
        $actor = $request->user()?->fresh();

        return $actor instanceof User
            && $this->access->allows(
                $actor,
                $municipality,
                $school,
            )
            && $this->twoFactor->isRecentlyVerifiedWithoutBypass(
                $request,
                $actor,
            );
    }

    /**
     * Retorna exclusivamente identificadores internos e NIS mascarados.
     *
     * Não consulta fichas sociais fora dos alunos já selecionados
     * pelo relatório original.
     *
     * Para a escola, exige também vínculo ativo na unidade, evitando
     * revelar o cadastro social atual de alunos já transferidos.
     *
     * @return Collection<string, string|null>
     */
    public function select(
        Request $request,
        Municipality $municipality,
        ?School $school,
        Collection $studentIds,
    ): Collection {
        abort_unless(
            $this->allowed($request, $municipality, $school),
            403,
        );

        $result = collect();

        foreach ($studentIds->unique()->values()->chunk(1000) as $chunk) {
            $query = Student::query()
                ->whereIn('students.id', $chunk->all());

            if ($school !== null) {
                $query->whereHas(
                    'enrollments',
                    fn ($enrollments) => $enrollments
                        ->where('school_id', $school->id)
                        ->where('status', 'active'),
                );
            }

            $authorizedIds = $query->pluck('students.id');

            $profiles = StudentSocialBenefit::query()
                ->whereIn('student_id', $authorizedIds)
                ->where('beneficiary', true)
                ->get(['student_id', 'nis']);

            foreach ($profiles as $profile) {
                $result->put(
                    $profile->student_id,
                    $profile->maskedNis(),
                );
            }
        }

        abort_unless(
            $this->allowed($request, $municipality, $school),
            403,
        );

        return $result;
    }
}
```

O serviço do relatório não retorna o NIS completo em nenhuma circunstância, nem mesmo para o gestor municipal designado. Para visualizar o identificador integral, o operador precisa abrir a ficha individual e produzir o respectivo evento de auditoria.

## **3. Alterações nos arquivos existentes, por âncoras**

### `app/Policies/SchoolPolicy.php`

**Acrescentar após:**

```
use App\Models\User;
```

**O seguinte import:**

```
use App\Students\SocialBenefitAccess;
```

**Acrescentar antes de:**

```
    /** N02b: designação administrativa pela Entidade Executora, sem autoridade técnica. */
```

**O seguinte método:**

```
    /**
     * Cadastro social: gestão escolar com escopo próprio ou
     * gestão municipal especificamente designada.
     */
    public function manageSocialBenefits(
        User $user,
        School|Municipality $scope,
        ?Municipality $municipality = null,
    ): bool {
        $access = app(SocialBenefitAccess::class);

        if ($scope instanceof Municipality) {
            return $access->allows($user, $scope);
        }

        return $municipality !== null
            && $access->allows($user, $municipality, $scope);
    }
```

### `app/Audit/AuditTrail.php`

**Acrescentar após:**

```
use App\Models\Tenant\Student;
```

**O import:**

```
use App\Models\Tenant\StudentSocialBenefit;
```

**Acrescentar após a entrada:**

```
        PresenceRegistration::class => ['id', 'school_id', 'school_year_id', 'student_id', 'period', 'source_hash'],
```

**A nova allowlist:**

```
        StudentSocialBenefit::class => [
            'student_id',
            'school_id',
            'nis_present',
            'nis_changed',
            'beneficiary_changed',
            'revision',
        ],
```

**Substituir:**

```
        'presenca_lista' => ['school_id', 'exercicio', 'periodo', 'quantidade_linhas'],
```

**Por:**

```
        'presenca_lista' => [
            'school_id',
            'exercicio',
            'periodo',
            'quantidade_linhas',
            'somente_beneficiarios',
        ],
```

A auditoria não registra o NIS completo, seus quatro últimos dígitos, o conteúdo criptografado ou o valor da condição de beneficiário. Registra somente a operação, autoria, escola, estudante e os indicadores de alteração.

### `routes/web.php`

**Acrescentar após:**

```
use App\Http\Controllers\StudentHealthController;
```

**O import:**

```
use App\Http\Controllers\StudentSocialBenefitController;
```

**Acrescentar antes de:**

```
    Route::get('/escolas/{escola}/alunos/{aluno}/saude', [StudentHealthController::class, 'edit'])
```

**As seguintes rotas:**

```
    Route::get(
        '/escolas/{escola}/alunos/{aluno}/cadastro-social',
        [StudentSocialBenefitController::class, 'edit'],
    )
        ->whereUuid('escola')
        ->whereUuid('aluno')
        ->middleware(
            RequireConfirmedTwoFactor::class
            .':'.RequireConfirmedTwoFactor::RECENT
            .','.RequireConfirmedTwoFactor::WITHOUT_BYPASS
        )
        ->name('school.students.social-benefits.edit');

    Route::post(
        '/escolas/{escola}/alunos/{aluno}/cadastro-social',
        [StudentSocialBenefitController::class, 'update'],
    )
        ->whereUuid('escola')
        ->whereUuid('aluno')
        ->middleware(
            RequireConfirmedTwoFactor::class
            .':'.RequireConfirmedTwoFactor::RECENT
            .','.RequireConfirmedTwoFactor::WITHOUT_BYPASS
        )
        ->name('school.students.social-benefits.update');
```

### `app/Security/RotasFormularioProtegido.php`

**Acrescentar imediatamente após:**

```
    private const ROTAS = [
```

**As entradas:**

```
        'school.students.social-benefits.edit' => 'school.students.social-benefits.edit',
        'school.students.social-benefits.update' => 'school.students.social-benefits.edit',
```

**Acrescentar antes de:**

```
        // S06 retorna ao vínculo e tipo da própria rota, nunca a query,
```

**O seguinte bloco:**

```
        // BOLSA02: retorno fixo à ficha social mascarada.
        // Nunca preservar NIS, indicador de benefício ou query de revelação.
        if ($name === 'school.students.social-benefits.edit') {
            $params['aluno'] = $request->route('aluno');
        }
```

Não incluir essas rotas em `RetomadaFormulario::CAMPOS`. O conteúdo digitado não deve ser preservado para retomada após confirmação do segundo fator.

### `app/Security/TwoFactorSession.php`

**Substituir:**

```
    private const NEVER_KEEP = ['_token', '_method', 'password', 'password_confirmation', 'code', 'token', 'arquivo'];
```

**Por:**

```
    private const NEVER_KEEP = [
        '_token',
        '_method',
        'password',
        'password_confirmation',
        'code',
        'token',
        'arquivo',
        'nis',
        'beneficiary',
    ];
```

Essa proteção adicional evita que os campos sejam preservados por algum fluxo futuro de retomada genérica.

### `resources/views/students/show.blade.php`

**Acrescentar antes de:**

```
        @include('health.panel')
```

**A inclusão:**

```
        @include('students.social-benefits.panel')
```

A ficha geral do estudante não recebe os valores sociais. Somente apresenta o link para a área protegida, quando autorizado.

### `app/Navigation/CatalogoNavegacao.php`

**Acrescentar após:**

```
        'school.students.health.edit' => ['school.students.index', 'Exige registro selecionado'],
```

**A entrada:**

```
        'school.students.social-benefits.edit' => [
            'school.students.index',
            'Cadastro social restrito de um estudante selecionado',
        ],
```

Assim, a rota fica contemplada no inventário de navegação sem criar uma listagem nominal independente.

### `app/Console/Commands/ProvisionPostgresProductionRoles.php`

**Acrescentar imediatamente antes de:**

```
                // EJA02: a política municipal é configurada por autoridade
```

**Somente o seguinte bloco novo:**

```
                // BOLSA02: cadastro social individual.
                // A aplicação não pode excluir registros, mudar a
                // identidade do estudante ou conceder designações.
                $check->execute(['public.student_social_benefits']);

                if ($check->fetchColumn() !== null) {
                    $object = $this->ident('student_social_benefits');

                    $columns = 'student_id, nis, beneficiary, revision, updated_by, updated_at';

                    $mutable = 'nis, beneficiary, revision, updated_by, updated_at';

                    $db->exec(
                        "REVOKE ALL ON TABLE public.{$object} FROM {$application}, PUBLIC"
                    );

                    $db->exec(
                        "REVOKE INSERT ({$columns}), UPDATE ({$columns}) ON TABLE public.{$object} FROM {$application}, PUBLIC"
                    );

                    $db->exec(
                        "GRANT SELECT, INSERT ({$columns}), UPDATE ({$mutable}) ON TABLE public.{$object} TO {$application}"
                    );
                }

                // Designação municipal administrada fora da conta web.
                $check->execute([
                    'public.social_benefit_operator_assignments',
                ]);

                if ($check->fetchColumn() !== null) {
                    $object = $this->ident(
                        'social_benefit_operator_assignments'
                    );

                    $columns = 'membership_id, designated_by, designated_at, revoked_at';

                    $db->exec(
                        "REVOKE ALL ON TABLE public.{$object} FROM {$application}, PUBLIC"
                    );

                    $db->exec(
                        "REVOKE INSERT ({$columns}), UPDATE ({$columns}) ON TABLE public.{$object} FROM {$application}, PUBLIC"
                    );

                    $db->exec(
                        "GRANT SELECT ON TABLE public.{$object} TO {$application}"
                    );
                }
```

### `app/Students/StudentMergeInventory.php`

**Acrescentar em&#x20;**`HISTORICAL`**, após:**

```
        'student_eja_completion_versions' => ['id'],
```

**A entrada:**

```
        'student_social_benefits' => ['student_id'],
```

**Acrescentar em&#x20;**`LABELS`**, após:**

```
        'student_eja_completion_versions' => 'Decisões de conclusão da EJA',
```

**A entrada:**

```
        'student_social_benefits' => 'Cadastro social protegido',
```

**Acrescentar no método&#x20;**`blockers()`**, imediatamente após:**

```
        $blocks = [];
```

**O bloqueio:**

```
        // BOLSA02: nunca transferir, comparar ou escolher automaticamente
        // identificadores sociais entre cadastros de estudantes.
        if ($this->for(
            $state['student_social_benefits'],
            $merged,
        ) !== []) {
            $blocks[] = 'O cadastro de origem possui informações sociais protegidas. Solicite conferência administrativa antes da unificação.';
        }
```

Comportamento esperado:

| Cadastro mantido | Cadastro duplicado | Resultado                |
| ---------------- | ------------------ | ------------------------ |
| Sem ficha social | Sem ficha social   | Regra normal             |
| Com ficha social | Sem ficha social   | Preserva a ficha mantida |
| Sem ficha social | Com ficha social   | Bloqueia                 |
| Com ficha social | Com ficha social   | Bloqueia                 |

Nenhum NIS será consultado, descriptografado, comparado ou apresentado durante a unificação.

### `app/Students/StudentMergeService.php`

Para evitar que a mera criação da tabela vazia altere a assinatura de operações anteriores ao BOLSA02:

**No método&#x20;**`fingerprint()`**, acrescentar antes de:**

```
        // Identificadores e tokens MVCC, não o conteúdo dos registros.
```

**O bloco:**

```
        // BOLSA02: uma tabela social vazia não modifica a assinatura
        // de unificações registradas antes da sua criação.
        if (($state['student_social_benefits'] ?? []) === []) {
            unset($state['student_social_benefits']);
        }
```

Quando existir ficha social, seus tokens de versão continuam integrando a assinatura, sem incluir seu conteúdo.

### `tests/Support/LimpaBaseTenantDescartavel.php`

**Acrescentar antes de:**

```
        // Apagar primeiro os vinculos de teste, antes das FKs de
```

**O seguinte bloco:**

```
        // BOLSA02: somente nas bases descartáveis de teste.
        foreach ([
            'student_social_benefits',
            'social_benefit_operator_assignments',
        ] as $table) {
            if (! Schema::connection('tenant')->hasTable($table)) {
                continue;
            }

            if (! preg_match(
                '/\A[a-z0-9_]+_test\z/D',
                DB::connection('tenant')->getDatabaseName(),
            )) {
                throw new RuntimeException(
                    'Limpeza social disponível apenas em banco descartável.'
                );
            }

            DB::connection('tenant')->table($table)->delete();
        }
```

## **4. Integração com o relatório do PR #527**

Estas âncoras correspondem ao código revisado do PR #527, head consultado `468c1abc89442671eda4387bbbfd99bd93983057`.

O relatório continua funcionando para todos os perfis anteriormente autorizados. Somente o recurso adicional de seleção de beneficiários exige a nova autorização.

### `app/Presenca/RelatorioPresencaPeriodo.php`

**Acrescentar no construtor, após:**

```
        private readonly AuditTrail $auditoria,
```

**A dependência:**

```
        private readonly SocialBenefitReportSelection $socialBenefits,
```

**Acrescentar após:**

```
        $imprimir = $request->query('imprimir');
```

**O bloco:**

```
        $beneficiarios = $request->query(
            'somente_beneficiarios'
        );

        abort_unless(
            $beneficiarios === null
                || in_array($beneficiarios, ['0', '1'], true),
            422,
            'Filtro de beneficiários inválido.',
        );

        $podeConsultarBeneficiarios = $this->socialBenefits->allowed(
            $request,
            $municipality,
            $school,
        );

        abort_if(
            $beneficiarios !== null
                && ! $podeConsultarBeneficiarios,
            403,
        );

        $somenteBeneficiarios = $beneficiarios === '1';
```

**Acrescentar após:**

```
                includeBirthDate: true,
            );
```

**O bloco:**

```
            $fichasSociais = collect();

            if ($somenteBeneficiarios) {
                $studentIds = $apuracao
                    ->flatten(1)
                    ->whereIn('situacao', $situacoes)
                    ->pluck('aluno')
                    ->unique()
                    ->values();

                $fichasSociais = $this->socialBenefits->select(
                    $request,
                    $municipality,
                    $school,
                    $studentIds,
                );
            }
```

**Acrescentar após:**

```
                    if (! in_array($linha['situacao'], $situacoes, true)) {
                        continue;
                    }
```

**O filtro:**

```
                    if ($somenteBeneficiarios
                        && ! $fichasSociais->has($linha['aluno'])) {
                        continue;
                    }
```

**Acrescentar após:**

```
                        'nome' => $linha['nome'],
```

**A projeção protegida:**

```
                        ...($somenteBeneficiarios ? [
                            'nis_mascarado' => $fichasSociais->get(
                                $linha['aluno']
                            ),
                        ] : []),
```

**Acrescentar após:**

```
            'incluir_em_dia' => $incluirEmDia ? '1' : '0',
```

**O parâmetro:**

```
            ...($somenteBeneficiarios ? [
                'somente_beneficiarios' => '1',
            ] : []),
```

**Acrescentar antes do registro de auditoria:**

```
        $this->auditoria->record(
```

**A reconferência:**

```
        if ($somenteBeneficiarios) {
            abort_unless(
                $this->socialBenefits->allowed(
                    $request,
                    $municipality,
                    $school,
                ),
                403,
            );
        }
```

**Acrescentar após:**

```
                'quantidade_linhas' => $total,
```

**O indicador de finalidade da consulta:**

```
                ...($somenteBeneficiarios ? [
                    'somente_beneficiarios' => true,
                ] : []),
```

**Acrescentar na chamada&#x20;**`compact()`**, após:**

```
                'incluirEmDia',
```

**As variáveis:**

```
                'podeConsultarBeneficiarios',
                'somenteBeneficiarios',
```

### `resources/views/presence/report.blade.php`

**Substituir:**

```
            <p>Este relatório apresenta alunos na faixa etária acompanhada pelo Sistema Presença. A inclusão de um aluno nesta relação não indica que ele seja beneficiário do Bolsa Família.</p>
```

**Por:**

```
            @if ($somenteBeneficiarios)
                <p>
                    <strong>Seleção de beneficiários informados.</strong>
                    A relação considera a última condição registrada
                    no cadastro social, não a situação histórica
                    do estudante no período selecionado.
                </p>

                <p>
                    A escola consulta somente cadastros sociais de
                    estudantes com vínculo ativo na própria unidade.
                    O NIS é apresentado exclusivamente de forma mascarada.
                </p>
            @else
                <p>
                    Este relatório apresenta alunos na faixa etária
                    acompanhada pelo Sistema Presença.
                    A inclusão de um aluno nesta relação não indica
                    que ele seja beneficiário do Bolsa Família.
                </p>
            @endif
```

**Acrescentar antes de:**

```
                <button class="botao" type="submit">
                    Consultar
                </button>
```

**O filtro protegido:**

```
                @if ($podeConsultarBeneficiarios)
                    <div class="relatorio-presenca-campo">
                        <label for="somente_beneficiarios">
                            Cadastro social
                        </label>

                        <select id="somente_beneficiarios"
                                name="somente_beneficiarios">
                            <option value="0"
                                @selected(! $somenteBeneficiarios)>
                                Todos os alunos
                            </option>

                            <option value="1"
                                @selected($somenteBeneficiarios)>
                                Somente beneficiários informados
                            </option>
                        </select>
                    </div>
                @endif
```

### `resources/views/presence/report-data.blade.php`

**Substituir:**

```
                        <th scope="row">
                            {{ $linha['nome'] }}
                        </th>
```

**Por:**

```
                        <th scope="row">
                            {{ $linha['nome'] }}

                            @if ($somenteBeneficiarios)
                                <small class="relatorio-presenca-nis">
                                    NIS: {{ $linha['nis_mascarado'] ?? 'Não informado' }}
                                </small>
                            @endif
                        </th>
```

O NIS mascarado aparece abaixo do nome, sem acrescentar uma nona coluna à tabela A4.

### `resources/views/presence/report-print.blade.php`

**Acrescentar após:**

```
            : 'Somente situações de atenção',
```

**A identificação da seleção social:**

```
        ...($somenteBeneficiarios ? [
            'Cadastro social' => 'Somente beneficiários informados',
        ] : []),
```

**Substituir:**

```
        <p>A inclusão nesta relação não identifica o aluno como beneficiário do Bolsa Família. Os dados representam a apuração escolar local.</p>
```

**Por:**

```
        @if ($somenteBeneficiarios)
            <p>
                Relação de estudantes identificados como beneficiários
                no cadastro social local. A informação corresponde
                à última atualização disponível, sem comprovação federal
                ou histórica do benefício no período.
            </p>

            <p>
                NIS parcialmente oculto para proteção dos estudantes.
            </p>
        @else
            <p>
                A inclusão nesta relação não identifica o aluno
                como beneficiário do Bolsa Família.
                Os dados representam a apuração escolar local.
            </p>
        @endif
```

### `public/css/presenca-relatorio-periodo.css`

**Acrescentar ao final:**

```
.relatorio-presenca-nis {
    display: block;
    margin-top: 4px;
    font-size: 0.8em;
    font-weight: 400;
    overflow-wrap: anywhere;
    font-variant-numeric: tabular-nums;
}

@media print {
    .documento-relatorio-presenca .relatorio-presenca-nis {
        display: block;
        margin-top: 1mm;
        font-size: 7.5pt;
    }
}
```

As margens e a orientação A4 existentes no PR #527 permanecem inalteradas.

## **5. Testes novos completos**

### `tests/Unit/Students/NisTest.php`

```
<?php

namespace Tests\Unit\Students;

use App\Students\Nis;
use PHPUnit\Framework\TestCase;

final class NisTest extends TestCase
{
    public function test_validacao_do_digito_verificador(): void
    {
        $base = '0000001234';

        $weights = [
            3, 2, 9, 8, 7, 6, 5, 4, 3, 2,
        ];

        $sum = 0;

        foreach ($weights as $index => $weight) {
            $sum += (int) $base[$index] * $weight;
        }

        $digit = 11 - ($sum % 11);

        $digit = $digit >= 10 ? 0 : $digit;

        $valid = $base.$digit;

        $this->assertTrue(Nis::valid($valid));

        $this->assertFalse(
            Nis::valid($base.(($digit + 1) % 10))
        );
    }

    public function test_rejeita_formatos_invalidos(): void
    {
        foreach ([
            null,
            '',
            [],
            12345,
            '12345',
            '000000123456',
            'abcdefghijk',
            '00000-12345',
            str_repeat('0', 11),
            str_repeat('1', 11),
            str_repeat('9', 11),
        ] as $invalid) {
            $this->assertFalse(Nis::valid($invalid));
        }
    }
}
```

### `tests/Feature/Students/StudentSocialBenefitAllSchoolPagesOpenTest.php`

```
<?php

namespace Tests\Feature\Students;

use App\Http\Middleware\RequireConfirmedTwoFactor;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentSocialBenefit;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\StudentMergeFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class StudentSocialBenefitAllSchoolPagesOpenTest extends TwoMunicipalityTestCase
{
    use StudentMergeFixtures;

    private array $ids = [];

    private string $membershipId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(
            Carbon::parse('2026-04-06 10:00:00')
        );

        $this->tenant(function (): void {
            $year = SchoolYear::query()->create([
                'id' => (string) Str::uuid(),
                'year' => 2026,
                'start_date' => '2026-02-02',
                'end_date' => '2026-12-15',
                'status' => 'active',
            ]);

            foreach ([
                'first' => [
                    self::ESCOLA_A1,
                    'Estudante Ficticio Um',
                ],
                'second' => [
                    self::ESCOLA_A1,
                    'Estudante Ficticio Dois',
                ],
                'other' => [
                    self::ESCOLA_A2,
                    'Estudante Ficticio Outra Escola',
                ],
            ] as $key => [$school, $name]) {
                $class = SchoolClass::query()->firstOrCreate([
                    'school_id' => $school,
                    'school_year_id' => $year->id,
                    'name' => 'Turma Ficticia',
                ], [
                    'id' => (string) Str::uuid(),
                    'stage' => 'Ensino Fundamental',
                    'modality' => 'Regular',
                    'shift' => 'Manhã',
                    'status' => 'active',
                ]);

                $student = Student::query()->create([
                    'id' => (string) Str::uuid(),
                    'full_name' => $name,
                    'birth_date' => '2018-03-01',
                ]);

                StudentEnrollment::query()->create([
                    'id' => (string) Str::uuid(),
                    'student_id' => $student->id,
                    'school_id' => $school,
                    'school_year_id' => $year->id,
                    'school_class_id' => $class->id,
                    'status' => 'active',
                    'started_at' => '2026-02-02',
                ]);

                $this->ids[$key] = $student->id;
            }
        });
    }

    protected function tearDown(): void
    {
        $this->travelBack();

        parent::tearDown();
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor(
            $this->municipioA,
            $callback,
        );
    }

    private function nis(): string
    {
        // Identificador sintético calculado exclusivamente para teste.
        // Não obtido de pessoa, cadastro federal ou base externa.
        $base = '0000001234';

        $sum = 0;

        foreach ([
            3, 2, 9, 8, 7, 6, 5, 4, 3, 2,
        ] as $index => $weight) {
            $sum += (int) $base[$index] * $weight;
        }

        $digit = 11 - ($sum % 11);

        return $base.($digit >= 10 ? 0 : $digit);
    }

    private function masked(): string
    {
        return '*******'.substr($this->nis(), -4);
    }

    private function login(
        string $role,
        array $schools = [],
        bool $confirm = true,
        bool $designate = false,
    ): User {
        $user = $this->criarUsuario(
            Str::uuid().'@example.invalid'
        );

        $membership = $this->vincular(
            $user,
            $this->municipioA,
            $role,
            $schools,
        );

        $this->membershipId = $membership->id;

        if ($designate) {
            $this->designate();
        }

        $secret = app(Totp::class)->generateSecret();

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->actingAs($user);

        if ($confirm) {
            $this->post('/seguranca/segundo-fator/desafio', [
                'code' => app(Totp::class)->at(
                    $secret,
                    now()->getTimestamp(),
                ),
            ])->assertRedirect();
        }

        return $user;
    }

    private function designate(): void
    {
        $this->tenant(function (): void {
            DB::connection('tenant')
                ->table('social_benefit_operator_assignments')
                ->insert([
                    'membership_id' => $this->membershipId,
                    'designated_by' => $this->auditFixtureUser->id,
                    'designated_at' => now(),
                ]);
        });
    }

    private function url(
        string $student = 'first',
        string $school = self::ESCOLA_A1,
        string $municipality = 'municipio-a',
    ): string {
        return '/m/'.$municipality
            .'/escolas/'.$school
            .'/alunos/'.$this->ids[$student]
            .'/cadastro-social';
    }

    private function schoolReport(
        string $school = self::ESCOLA_A1,
    ): string {
        return '/m/municipio-a/escolas/'.$school
            .'/sistema-presenca/relatorio'
            .'?exercicio=2026&periodo=1';
    }

    private function networkReport(): string
    {
        return '/m/municipio-a/sistema-presenca/relatorio'
            .'?exercicio=2026&periodo=1';
    }

    private function saveBeneficiary(
        string $student = 'first',
        string $school = self::ESCOLA_A1,
    ): void {
        $this->post($this->url($student, $school), [
            'revision' => 0,
            'nis' => $this->nis(),
            'beneficiary' => 'yes',
        ])->assertStatus(303)->assertSessionHasNoErrors();
    }

    private function dump(string $name, string $html): void
    {
        $directory = getenv('ASTUTI_DUMP_TELAS');

        if ($directory === false || $directory === '') {
            return;
        }

        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }

        $html = str_replace(
            rtrim((string) config('app.url'), '/').'/',
            'file://'.public_path().'/',
            $html,
        );

        file_put_contents(
            rtrim($directory, '/').'/'.$name.'.html',
            preg_replace('/\.(css|js)\?v=\d+/', '.$1', $html),
        );
    }

    public function test_campos_opcionais_e_matricula_independente(): void
    {
        $this->login(
            'school_secretary',
            [self::ESCOLA_A1],
        );

        $this->get($this->url())
            ->assertOk()
            ->assertSee('Não informado')
            ->assertSee('Nenhuma atualização');

        $this->post($this->url(), [
            'revision' => 0,
            'nis' => '',
            'beneficiary' => 'unknown',
        ])->assertStatus(303)->assertSessionHasNoErrors();

        $this->tenant(function (): void {
            $this->assertSame(
                0,
                StudentSocialBenefit::query()->count(),
            );

            $this->assertTrue(
                StudentEnrollment::query()
                    ->where('student_id', $this->ids['first'])
                    ->where('status', 'active')
                    ->exists(),
            );
        });

        // A condição de beneficiário pode existir sem NIS.
        $this->post($this->url(), [
            'revision' => 0,
            'beneficiary' => 'yes',
        ])->assertStatus(303)->assertSessionHasNoErrors();

        $this->tenant(function (): void {
            $profile = StudentSocialBenefit::query()
                ->findOrFail($this->ids['first']);

            $this->assertNull($profile->nis);
            $this->assertTrue($profile->beneficiary);
        });

        // Não informado é diferente de não beneficiário.
        $this->post($this->url(), [
            'revision' => 1,
            'beneficiary' => 'no',
        ])->assertStatus(303)->assertSessionHasNoErrors();

        $this->tenant(function (): void {
            $this->assertFalse(
                StudentSocialBenefit::query()
                    ->findOrFail($this->ids['first'])
                    ->beneficiary,
            );
        });

        $this->post($this->url(), [
            'revision' => 2,
            'beneficiary' => 'unknown',
        ])->assertStatus(303)->assertSessionHasNoErrors();

        $this->tenant(function (): void {
            $this->assertNull(
                StudentSocialBenefit::query()
                    ->findOrFail($this->ids['first'])
                    ->beneficiary,
            );
        });
    }

    public function test_recusa_nis_invalido_sem_guardar_input_na_sessao(): void
    {
        $this->login(
            'school_secretary',
            [self::ESCOLA_A1],
        );

        $valid = $this->nis();

        $invalid = substr($valid, 0, 10)
            .(((int) $valid[10] + 1) % 10);

        $this->post($this->url(), [
            'revision' => 0,
            'nis' => $invalid,
            'beneficiary' => 'yes',
        ])
            ->assertStatus(303)
            ->assertSessionHasErrors('social_benefit')
            ->assertSessionMissing('_old_input');

        $this->assertStringNotContainsString(
            $invalid,
            serialize(session()->all()),
        );

        $this->assertSame(
            0,
            $this->tenant(
                fn (): int => StudentSocialBenefit::query()->count()
            ),
        );
    }

    public function test_criptografia_autoria_mascara_e_revelacao_auditada(): void
    {
        $user = $this->login(
            'school_director',
            [self::ESCOLA_A1],
        );

        $this->saveBeneficiary();

        $this->tenant(function () use ($user): void {
            $profile = StudentSocialBenefit::query()
                ->findOrFail($this->ids['first']);

            $raw = DB::connection('tenant')
                ->table('student_social_benefits')
                ->where('student_id', $this->ids['first'])
                ->value('nis');

            $this->assertSame($this->nis(), $profile->nis);
            $this->assertNotSame($this->nis(), $raw);

            $this->assertStringNotContainsString(
                $this->nis(),
                $raw,
            );

            $this->assertSame($user->id, $profile->updated_by);
            $this->assertNotNull($profile->updated_at);
            $this->assertSame(1, $profile->revision);

            $this->assertArrayNotHasKey(
                'nis',
                $profile->toArray(),
            );

            $this->assertArrayNotHasKey(
                'beneficiary',
                $profile->toArray(),
            );
        });

        $response = $this->get($this->url())
            ->assertOk()
            ->assertSee($this->masked())
            ->assertDontSee($this->nis())
            ->assertSee('Visualizar NIS completo');

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control'),
        );

        $this->dump(
            'bolsa02_cadastro_social_mascarado',
            $response->getContent(),
        );

        $this->get($this->url().'?revelar=1')
            ->assertOk()
            ->assertSee($this->nis())
            ->assertSee('NIS completo')
            ->assertSee('Ocultar NIS completo');

        $this->get(
            str_replace('/cadastro-social', '', $this->url())
        )
            ->assertOk()
            ->assertSee('Consultar cadastro social')
            ->assertDontSee($this->nis())
            ->assertDontSee($this->masked());

        $logs = $this->tenant(
            fn () => AuditLog::query()
                ->where(
                    'auditable_type',
                    StudentSocialBenefit::class,
                )
                ->get()
        );

        $this->assertEqualsCanonicalizing([
            'social_benefit.created',
            'social_benefit.viewed',
            'social_benefit.nis_revealed',
        ], $logs->pluck('action')->all());

        foreach ($logs as $log) {
            $this->assertSame($user->id, $log->user_id);

            $this->assertSame(
                $this->ids['first'],
                $log->auditable_id,
            );

            $this->assertArrayNotHasKey(
                'nis',
                $log->after,
            );

            $this->assertArrayNotHasKey(
                'beneficiary',
                $log->after,
            );
        }

        $this->assertStringNotContainsString(
            $this->nis(),
            $logs->toJson(),
        );

        $this->assertStringNotContainsString(
            $this->masked(),
            $logs->toJson(),
        );
    }

    public function test_nis_sem_indicador_e_remocao_explicita(): void
    {
        $this->login(
            'school_secretary',
            [self::ESCOLA_A1],
        );

        $this->post($this->url(), [
            'revision' => 0,
            'nis' => $this->nis(),
        ])->assertStatus(303)->assertSessionHasNoErrors();

        $this->tenant(function (): void {
            $profile = StudentSocialBenefit::query()
                ->findOrFail($this->ids['first']);

            $this->assertNull($profile->beneficiary);
            $this->assertSame($this->nis(), $profile->nis);
        });

        $this->post($this->url(), [
            'revision' => 1,
            'remove_nis' => '1',
            'beneficiary' => 'unknown',
        ])->assertStatus(303)->assertSessionHasNoErrors();

        $this->tenant(function (): void {
            $profile = StudentSocialBenefit::query()
                ->findOrFail($this->ids['first']);

            $this->assertNull($profile->nis);
            $this->assertNull($profile->beneficiary);
            $this->assertSame(2, $profile->revision);

            $log = AuditLog::query()
                ->where('action', 'social_benefit.updated')
                ->sole();

            $this->assertTrue($log->after['nis_changed']);
            $this->assertFalse($log->after['nis_present']);

            $this->assertStringNotContainsString(
                $this->nis(),
                $log->toJson(),
            );
        });
    }

    public function test_revisao_desatualizada_nao_sobrescreve_dados(): void
    {
        $this->login(
            'school_director',
            [self::ESCOLA_A1],
        );

        $this->saveBeneficiary();

        $this->post($this->url(), [
            'revision' => 0,
            'beneficiary' => 'no',
        ])
            ->assertStatus(303)
            ->assertSessionHasErrors('social_benefit');

        $this->tenant(function (): void {
            $profile = StudentSocialBenefit::query()
                ->findOrFail($this->ids['first']);

            $this->assertTrue($profile->beneficiary);
            $this->assertSame(1, $profile->revision);
        });
    }

    public function test_professor_coordenacao_e_outra_escola_sao_negados(): void
    {
        foreach ([
            'teacher',
            'school_coordinator',
        ] as $role) {
            $this->login($role, [self::ESCOLA_A1]);

            $this->get($this->url())
                ->assertForbidden();

            $this->get($this->url().'?revelar=1')
                ->assertForbidden();

            $this->post($this->url(), [
                'revision' => 0,
                'nis' => $this->nis(),
            ])->assertForbidden();
        }

        $this->login(
            'school_secretary',
            [self::ESCOLA_A2],
        );

        $this->get($this->url())
            ->assertForbidden();

        $this->post($this->url(), [
            'revision' => 0,
            'nis' => $this->nis(),
        ])->assertForbidden();

        // A escola autorizada não basta: o estudante também
        // precisa possuir vínculo ativo nessa escola.
        $this->get(
            $this->url('first', self::ESCOLA_A2)
        )->assertForbidden();

        $this->get(
            $this->url('other', self::ESCOLA_A2)
        )->assertOk();
    }

    public function test_outro_municipio_nao_acessa(): void
    {
        $this->login(
            'municipal_manager',
            designate: true,
        );

        $url = $this->url(
            'first',
            self::ESCOLA_B1,
            'municipio-b',
        );

        $this->get($url)->assertForbidden();

        $this->get($url.'?revelar=1')
            ->assertForbidden();

        $this->post($url, [
            'revision' => 0,
            'nis' => $this->nis(),
        ])->assertForbidden();
    }

    public function test_gestao_municipal_exige_designacao_especifica(): void
    {
        $this->login('municipal_manager');

        $this->get($this->url())
            ->assertForbidden();

        $this->get($this->url().'?revelar=1')
            ->assertForbidden();

        $this->post($this->url(), [
            'revision' => 0,
            'nis' => $this->nis(),
        ])->assertForbidden();

        $this->designate();

        $this->get($this->url())
            ->assertOk();

        $this->get(
            $this->url('other', self::ESCOLA_A2)
        )->assertOk();

        $this->saveBeneficiary();

        $this->tenant(function (): void {
            DB::connection('tenant')
                ->table('social_benefit_operator_assignments')
                ->where('membership_id', $this->membershipId)
                ->update(['revoked_at' => now()]);
        });

        $this->get($this->url())
            ->assertForbidden();

        $this->get($this->url().'?revelar=1')
            ->assertForbidden();
    }

    public function test_segundo_fator_recente_e_retomada_sem_nis(): void
    {
        $this->login(
            'school_secretary',
            [self::ESCOLA_A1],
            confirm: false,
        );

        $this->get($this->url())
            ->assertRedirect(route('two-factor.challenge'));

        $this->get($this->url().'?revelar=1')
            ->assertRedirect(route('two-factor.challenge'));

        $this->login(
            'school_secretary',
            [self::ESCOLA_A1],
        );

        $this->travel(16)->minutes();

        $this->get($this->url().'?revelar=1')
            ->assertRedirect(route('two-factor.challenge'));

        $this->post($this->url(), [
            'revision' => 0,
            'nis' => $this->nis(),
            'beneficiary' => 'yes',
        ])->assertRedirect(route('two-factor.challenge'));

        $this->assertStringNotContainsString(
            $this->nis(),
            serialize(session()->all()),
        );

        $this->assertFalse(
            session()->has('_old_input')
        );

        $this->assertFalse(
            session()->has('astuti.two_factor.pending_input')
        );

        $this->assertSame(
            0,
            $this->tenant(
                fn (): int => StudentSocialBenefit::query()->count()
            ),
        );
    }

    public function test_rotas_possuem_middleware_recente_sem_bypass(): void
    {
        $middleware = RequireConfirmedTwoFactor::class
            .':'.RequireConfirmedTwoFactor::RECENT
            .','.RequireConfirmedTwoFactor::WITHOUT_BYPASS;

        foreach ([
            'school.students.social-benefits.edit',
            'school.students.social-benefits.update',
            'presence.report',
            'school.presence.report',
        ] as $name) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route);

            $this->assertContains(
                $middleware,
                $route->gatherMiddleware(),
            );
        }
    }

    public function test_relatorio_sem_autorizacao_social_preserva_contrato_anterior(): void
    {
        $this->login(
            'school_director',
            [self::ESCOLA_A1],
        );

        $this->saveBeneficiary();

        $this->login('municipal_manager');

        $this->get($this->networkReport())
            ->assertOk()
            ->assertSee('Estudante Ficticio Um')
            ->assertSee('Estudante Ficticio Dois')
            ->assertDontSee('name="somente_beneficiarios"', false)
            ->assertDontSee($this->nis())
            ->assertDontSee($this->masked());

        $this->get(
            $this->networkReport().'&somente_beneficiarios=1'
        )->assertForbidden();

        $this->get(
            $this->networkReport()
                .'&somente_beneficiarios=1&imprimir=1'
        )->assertForbidden();
    }

    public function test_relatorio_filtra_beneficiarios_e_mascara_nis_na_impressao(): void
    {
        $this->login(
            'municipal_manager',
            designate: true,
        );

        $this->saveBeneficiary();

        // O segundo aluno tem informação explicitamente negativa.
        $this->post($this->url('second'), [
            'revision' => 0,
            'beneficiary' => 'no',
        ])->assertStatus(303);

        // Beneficiário sem NIS continua elegível para o filtro.
        $this->post(
            $this->url('other', self::ESCOLA_A2),
            [
                'revision' => 0,
                'beneficiary' => 'yes',
            ],
        )->assertStatus(303);

        $url = $this->networkReport()
            .'&somente_beneficiarios=1';

        $screen = $this->get($url)
            ->assertOk()
            ->assertSee('Somente beneficiários informados')
            ->assertSee('Estudante Ficticio Um')
            ->assertSee('Estudante Ficticio Outra Escola')
            ->assertDontSee('Estudante Ficticio Dois')
            ->assertSee($this->masked())
            ->assertDontSee($this->nis())
            ->assertSee('NIS: Não informado');

        $print = $this->get($url.'&imprimir=1')
            ->assertOk()
            ->assertSee('documento-retrato')
            ->assertSee($this->masked())
            ->assertDontSee($this->nis())
            ->assertSee('Estudante Ficticio Um')
            ->assertSee('Estudante Ficticio Outra Escola')
            ->assertDontSee('Estudante Ficticio Dois')
            ->assertSee('Uso restrito - reunião intersetorial Educação e Assistência Social');

        $this->dump(
            'bolsa02_relatorio_beneficiarios',
            $screen->getContent(),
        );

        $this->dump(
            'bolsa02_relatorio_beneficiarios_impressao',
            $print->getContent(),
        );

        $logs = $this->tenant(
            fn () => AuditLog::query()
                ->whereIn('action', [
                    'presenca.relatorio.viewed',
                    'presenca.relatorio.print_requested',
                ])
                ->get()
        );

        $this->assertCount(2, $logs);

        foreach ($logs as $log) {
            $this->assertTrue(
                $log->after['somente_beneficiarios']
            );

            $this->assertSame(
                2,
                $log->after['quantidade_linhas'],
            );
        }

        $this->assertStringNotContainsString(
            $this->nis(),
            $logs->toJson(),
        );

        $this->assertStringNotContainsString(
            'Estudante Ficticio',
            $logs->toJson(),
        );
    }

    public function test_relatorio_escolar_nao_amplia_escopo(): void
    {
        $this->login(
            'municipal_manager',
            designate: true,
        );

        $this->saveBeneficiary();

        $this->saveBeneficiary(
            'other',
            self::ESCOLA_A2,
        );

        $this->login(
            'school_secretary',
            [self::ESCOLA_A1],
        );

        $url = $this->schoolReport()
            .'&somente_beneficiarios=1';

        foreach (['', '&imprimir=1'] as $suffix) {
            $this->get($url.$suffix)
                ->assertOk()
                ->assertSee('Estudante Ficticio Um')
                ->assertDontSee('Estudante Ficticio Outra Escola')
                ->assertDontSee('Estudante Ficticio Dois')
                ->assertSee($this->masked())
                ->assertDontSee($this->nis());
        }

        $this->get(
            $this->schoolReport(self::ESCOLA_A2)
                .'&somente_beneficiarios=1'
        )->assertForbidden();

        $this->get(
            $this->networkReport()
                .'&somente_beneficiarios=1'
        )->assertForbidden();

        $this->get(
            $this->schoolReport()
                .'&somente_beneficiarios=2'
        )->assertStatus(422);

        $this->travel(16)->minutes();

        $this->get($url)
            ->assertRedirect(route('two-factor.challenge'));

        $this->get($url.'&imprimir=1')
            ->assertRedirect(route('two-factor.challenge'));
    }

    public function test_unificacao_bloqueia_ficha_social_na_origem(): void
    {
        $pair = $this->mergePair(false);

        $this->mergeLogin('municipal_manager');

        $this->tenant(function () use ($pair): void {
            StudentSocialBenefit::query()->create([
                'student_id' => $pair['merged'],
                'nis' => $this->nis(),
                'beneficiary' => true,
                'revision' => 1,
                'updated_by' => $this->auditFixtureUser->id,
                'updated_at' => now(),
            ]);
        });

        $response = $this->get($this->previewUrl($pair))
            ->assertOk()
            ->assertSee('O cadastro de origem possui informações sociais protegidas')
            ->assertDontSee($this->nis())
            ->assertDontSee($this->masked());

        $plan = $response->viewData('plan');

        $this->assertContains(
            'O cadastro de origem possui informações sociais protegidas. Solicite conferência administrativa antes da unificação.',
            $plan['blockers'],
        );

        $this->post(
            $this->mergeUrl(),
            $this->mergePayload($pair, $plan['sha256']),
        )
            ->assertStatus(303)
            ->assertSessionHas('merge_errors');

        $this->tenant(function () use ($pair): void {
            $this->assertSame(
                0,
                DB::connection('tenant')
                    ->table('student_merges')
                    ->count(),
            );

            $this->assertTrue(
                StudentSocialBenefit::query()
                    ->whereKey($pair['merged'])
                    ->exists(),
            );

            $this->assertFalse(
                StudentSocialBenefit::query()
                    ->whereKey($pair['kept'])
                    ->exists(),
            );
        });
    }

    public function test_unificacao_preserva_ficha_do_cadastro_mantido(): void
    {
        $pair = $this->mergePair(false);

        $this->mergeLogin('municipal_manager');

        $this->tenant(function () use ($pair): void {
            StudentSocialBenefit::query()->create([
                'student_id' => $pair['kept'],
                'nis' => $this->nis(),
                'beneficiary' => true,
                'revision' => 1,
                'updated_by' => $this->auditFixtureUser->id,
                'updated_at' => now(),
            ]);
        });

        $before = $this->tenant(
            fn () => DB::connection('tenant')
                ->table('student_social_benefits')
                ->where('student_id', $pair['kept'])
                ->sole()
        );

        try {
            $plan = $this->get($this->previewUrl($pair))
                ->assertOk()
                ->assertDontSee($this->nis())
                ->viewData('plan');

            $this->assertSame([], $plan['blockers']);

            $this->post(
                $this->mergeUrl(),
                $this->mergePayload($pair, $plan['sha256']),
            )->assertStatus(303);

            $this->tenant(function () use ($pair, $before): void {
                $db = DB::connection('tenant');

                $this->assertSame(
                    1,
                    $db->table('student_merges')->count(),
                );

                $after = $db
                    ->table('student_social_benefits')
                    ->where('student_id', $pair['kept'])
                    ->sole();

                $this->assertEquals($before, $after);

                $this->assertFalse(
                    $db->table('student_social_benefits')
                        ->where('student_id', $pair['merged'])
                        ->exists(),
                );
            });
        } finally {
            $this->cleanStudentMergeFixture();
        }
    }

    public function test_css_de_impressao_preserva_mascara_e_margens(): void
    {
        $profileCss = file_get_contents(
            public_path('css/student-social-benefits.css')
        );

        $this->assertStringContainsString(
            '.pagina-cadastro-social .cadastro-social-reservado',
            $profileCss,
        );

        $reportCss = file_get_contents(
            public_path('css/presenca-relatorio-periodo.css')
        );

        $this->assertMatchesRegularExpression(
            '/@page relatorio-presenca-retrato\s*\{\s*size:\s*A4 portrait;\s*margin:\s*20mm 20mm 20mm 30mm;/',
            $reportCss,
        );
    }
}
```

## **6. Documentação nova**

### `docs/arquitetura/cadastro-social-bolsa-familia.md`

```
# Cadastro social do Bolsa Família - BOLSA02

## Finalidade

Apoiar o acompanhamento escolar das condicionalidades de educação,
sem realizar integração automática com sistemas federais ou
transferência automática de informações à Assistência Social.

O cadastro é opcional e não constitui requisito de matrícula,
frequência, avaliação, transferência ou emissão de documentos.

## Dados

A tabela student_social_benefits mantém um registro por estudante.

- NIS opcional, com 11 dígitos e verificação matemática.
- Indicador de beneficiário: sim, não ou não informado.
- Identificador de quem realizou a última atualização.
- Data e hora da atualização.
- Revisão para prevenção de sobrescrita concorrente.

A condição de beneficiário representa a última informação registrada.
Não constitui comprovação federal nem histórico da concessão do benefício.

## Criptografia

O NIS utiliza o cast encrypted do Laravel.

O valor persistido não permite busca por igualdade nem índice de
unicidade baseado no identificador original.

Não há HMAC nesta entrega, pois não existe necessidade autorizada
de busca ou deduplicação pelo NIS.

Se uma futura operação exigir pesquisa exata, deverá ser avaliado
um HMAC-SHA-256 com chave dedicada, distinta da APP_KEY,
com procedimento próprio de gestão e rotação.

Não utilizar SHA-256 simples para indexar identificadores de baixa
entropia.

A chave da aplicação precisa permanecer protegida, fora do Git,
com procedimento seguro de backup e recuperação.

## Autorização

- Direção escolar: estudantes ativos da própria escola.
- Secretaria escolar: estudantes ativos da própria escola.
- Gestão municipal: somente mediante designação administrativa.
- Professor: proibido.
- Coordenação pedagógica sem função autorizada: proibido.
- Assistência Social e CRAS: nenhum novo acesso ao sistema.

A designação municipal é vinculada a uma membership ativa da função
municipal_manager, pertencente ao próprio município.

A tabela social_benefit_operator_assignments é somente leitura
para o papel PostgreSQL da aplicação.

Nesta entrega, não há interface de concessão de designações.
A autoridade administrativa deverá manter registro formal da
designação e da eventual revogação, conferindo a identidade
e o vínculo funcional na base platform.

A existência de uma linha de designação não concede acesso
se a membership correspondente estiver inativa ou não pertencer
ao usuário e ao município.

Toda leitura nominal da ficha social e toda alteração exigem
segundo fator recente real, sem bypass.

## Exibição

A ficha geral do estudante apresenta apenas um link protegido.
Não recebe o NIS nem o indicador de beneficiário.

A ficha social apresenta inicialmente o NIS mascarado.
A visualização integral exige ação explícita e auditoria própria.

O formulário nunca recebe o NIS anteriormente cadastrado
como valor inicial de um campo de edição.

O NIS não pode ser preservado na sessão como old_input,
pending_input ou conteúdo para retomada após segundo fator.

## Relatório do Sistema Presença

O filtro de beneficiários é opcional e está condicionado à
autorização de cadastro social e segundo fator recente real.

O relatório original permanece disponível para os perfis
anteriormente autorizados.

A seleção considera a condição de beneficiário atualmente
registrada, não a condição no exercício ou período histórico.

Na visão escolar, o filtro utiliza apenas fichas sociais de
estudantes com vínculo ativo na própria unidade.

O NIS aparece exclusivamente mascarado, inclusive na impressão.

A impressão conserva A4 retrato e margens de 20 mm no topo,
direita e base, e 30 mm à esquerda.

## Auditoria

Eventos:

- social_benefit.viewed
- social_benefit.nis_revealed
- social_benefit.created
- social_benefit.updated

A auditoria contém autoria, data, escola, identidade interna do
estudante, revisão e indicadores da operação.

Não registra NIS integral, NIS mascarado, conteúdo criptografado
nem o valor do indicador de beneficiário.

Consultas filtradas ao relatório registram também a finalidade
somente_beneficiarios no evento de auditoria existente.

## Unificação

O cadastro social integra o inventário explícito de dependências.

Uma ficha social existente no cadastro de origem bloqueia
a unificação, inclusive quando os campos sociais foram limpos.

A ficha do cadastro mantido permanece intacta quando o cadastro
de origem não possui ficha social.

Nenhuma operação de unificação lê, compara, transfere ou
descriptografa o NIS.

## Limites

Não há API, sincronização, exportador de arquivos, consulta
federal, identificação automática de beneficiários,
importação em lote ou integração externa.

A criptografia protege o identificador em repouso.
Não substitui controle de acesso, proteção das chaves,
segurança do servidor e tratamento institucional dos documentos.

A proteção das informações também exige política de retenção,
controle dos exemplares impressos e revisão periódica das
designações municipais.
```

## **7. Comandos de validação**

Executar somente no ambiente de desenvolvimento e nas bases descartáveis já configuradas pelo projeto.

### **Conferência da base**

```
git status --short
git log -1 --oneline

git log --oneline -- \
    database/migrations/tenant/2026_12_11_000097_create_student_eja_completion_versions.php

git diff --check
git diff --stat
```

### **Formatação**

```
vendor/bin/pint --dirty

vendor/bin/pint --test --dirty

git diff --check
```

### **Testes unitários e de integração**

```
php artisan test --filter=NisTest

php artisan test \
    --filter=StudentSocialBenefitAllSchoolPagesOpenTest

php artisan test --filter=StudentMerge

php artisan test --filter=SistemaPresencaTest

php artisan test \
    --filter=RelatorioPresencaAllSchoolPagesOpenTest

php artisan test --filter=RetomadaFormularioTest

php artisan test --filter=StrictTwoFactorSessionTest

php artisan test \
    --filter=NavegacaoPorTarefaRotasTest
```

### **Conferência das rotas**

```
php artisan route:list \
    --path=cadastro-social -vv

php artisan route:list \
    --path=sistema-presenca/relatorio -vv
```

Conferir nas quatro rotas a presença do middleware:

```
App\Http\Middleware\RequireConfirmedTwoFactor:recente,sem-bypass
```

### **Margens das telas**

```
ASTUTI_DUMP_TELAS=/tmp/telas-bolsa02 \
    php artisan test --filter=AllSchoolPagesOpenTest

python3 scripts/qualidade/checar-margens.py \
    /tmp/telas-bolsa02 1440 390
```

Resultado esperado:

```
Problemas de margem: 0
```

### **Identidade visual**

```
npm run test:ui
```

### **Ensaio da suíte completa**

```
php artisan test --testsuite=Unit

php artisan test --testsuite=Feature

git diff --check

git diff --stat
```

### **Conferência dos privilégios PostgreSQL**

Executar no banco tenant descartável, com os papéis de produção provisionados conforme o ensaio existente:

```
SELECT
    has_table_privilege(
        'astuti_aplicacao',
        'student_social_benefits',
        'SELECT'
    ) AS pode_consultar,

    has_column_privilege(
        'astuti_aplicacao',
        'student_social_benefits',
        'nis',
        'UPDATE'
    ) AS pode_atualizar_nis,

    has_column_privilege(
        'astuti_aplicacao',
        'student_social_benefits',
        'student_id',
        'UPDATE'
    ) AS pode_trocar_identidade,

    has_table_privilege(
        'astuti_aplicacao',
        'student_social_benefits',
        'DELETE'
    ) AS pode_excluir,

    has_table_privilege(
        'astuti_aplicacao',
        'student_social_benefits',
        'TRUNCATE'
    ) AS pode_truncar;
```

Resultado esperado:

| Verificação              | Esperado |
| ------------------------ | -------- |
| `pode_consultar`         | true     |
| `pode_atualizar_nis`     | true     |
| `pode_trocar_identidade` | false    |
| `pode_excluir`           | false    |
| `pode_truncar`           | false    |

```
SELECT
    has_table_privilege(
        'astuti_aplicacao',
        'social_benefit_operator_assignments',
        'SELECT'
    ) AS pode_consultar,

    has_table_privilege(
        'astuti_aplicacao',
        'social_benefit_operator_assignments',
        'INSERT'
    ) AS pode_designar,

    has_table_privilege(
        'astuti_aplicacao',
        'social_benefit_operator_assignments',
        'UPDATE'
    ) AS pode_alterar_designacao,

    has_table_privilege(
        'astuti_aplicacao',
        'social_benefit_operator_assignments',
        'DELETE'
    ) AS pode_excluir_designacao;
```

Resultado esperado:

| Verificação               | Esperado |
| ------------------------- | -------- |
| `pode_consultar`          | true     |
| `pode_designar`           | false    |
| `pode_alterar_designacao` | false    |
| `pode_excluir_designacao` | false    |

## **8. Riscos remanescentes e situação da entrega**

- **Validação executada:** PHP 8.4 disponível neste ambiente. Executei a verificação sintática isolada da classe de validação do NIS e sete verificações independentes da regra matemática, todas aprovadas.
- **Validação pendente:** não disponho neste ambiente do checkout executável do projeto, das dependências Laravel, do Pint ou dos bancos PostgreSQL de integração. Portanto, não afirmo aprovação dos testes de feature, Pint, margens ou CI. A entrega é uma proposta de código para revisão, ainda não homologada.
- **Designação municipal:** optei pela designação administrativa explícita, sem interface de concessão pela conta web. O procedimento operacional e sua rastreabilidade administrativa precisam ser aprovados pelo proprietário.
- **Criptografia:** a proteção depende da segurança e disponibilidade da `APP_KEY`. A recuperação e rotação da chave precisam considerar os registros criptografados.
- **Privilégios PostgreSQL:** a tabela própria permite restringir operações SQL, mas o papel compartilhado da aplicação não distingue professores de gestores. Essa separação continua sendo responsabilidade dos Gates, do escopo escolar e do segundo fator.
- **Unificação:** o bloqueio é deliberadamente conservador. Uma ficha social existente na origem impede a unificação mesmo após a limpeza de seus campos. Não há procedimento de conciliação social nesta entrega.
- **Impressão:** o relatório recebe somente o NIS mascarado. A ocultação da visualização integral na impressão da ficha individual utiliza CSS e não impede capturas de tela ou cópia manual por usuários autorizados.
- **Ensaios adicionais recomendados antes da integração:** execução real com bypass de desenvolvimento ativo, concorrência entre atualização social e unificação, recusa do `down()` com dados, transferência escolar seguida de tentativa de consulta social pela escola anterior e conferência visual dos PDFs A4.
- Nenhuma publicação, integração externa, alteração em `.github`, implantação ou modificação do histórico foi realizada.

**Status: BOLSA02 entregue para revisão técnica do programador-chefe, condicionado à integração prévia do PR #527 e à aprovação dos testes.**
