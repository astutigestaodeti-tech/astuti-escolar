<?php

namespace Tests\Feature\Students;

use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\Guardian;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentCensus;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentGuardian;
use App\Models\Tenant\StudentHealthAlert;
use App\Models\Tenant\StudentPickupAuthorization;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class StudentScopeMatrixTest extends TwoMunicipalityTestCase
{
    // Contratos com identificadores distintos de {escola}/{aluno}, fora da
    // seleção automática. Não são permissões para acessar uma ficha alheia.
    private const OTHER_SCOPE_CONTRACTS = [
        'documents.verify.form' => 'Formulário público sem identificação do aluno.',
        'documents.verify' => 'Verificação pública por código, sem dados pessoais.',
        'school.photos.show' => 'Foto por tipo/id; escopo próprio de identificação.',
        'school.photos.update' => 'Foto por tipo/id; escopo próprio de identificação.',
        'school.photos.destroy' => 'Foto por tipo/id; escopo próprio de identificação.',
        'school.exits.cancel' => 'Saída identificada pelo registro, não pelo aluno.',
    ];

    private const TABLES = [
        'students', 'student_enrollments', 'student_enrollment_destinations',
        'guardians', 'student_guardians', 'student_census', 'student_special_education',
        'student_health_profiles', 'student_health_alerts', 'student_pickup_authorizations',
        'student_pickup_restrictions', 'student_exits', 'issued_documents',
        'student_prior_school_years', 'grade_entries', 'student_final_results',
        'class_year_closures', 'academic_periods', 'audit_logs',
    ];

    private function fixture(): array
    {
        return app(TenantContext::class)->runFor($this->municipioA, function (): array {
            $year = SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2027,
                'start_date' => '2027-02-01', 'end_date' => '2027-12-15', 'status' => 'active',
            ]);
            $class = SchoolClass::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
                'name' => 'Multi 2º ao 4º ano', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                'shift' => 'Manhã', 'status' => 'active',
            ]);
            $student = Student::query()->create([
                'id' => (string) Str::uuid(), 'full_name' => 'Estudante Fictício Matriz Um',
                'birth_date' => '2018-03-01', 'nationality' => 'brasileira',
            ]);
            $own = Student::query()->create([
                'id' => (string) Str::uuid(), 'full_name' => 'Estudante Fictício Matriz Dois',
                'birth_date' => '2018-03-02',
            ]);
            $enrollment = StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $student->id, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year->id, 'school_class_id' => $class->id,
                'status' => 'active', 'started_at' => '2027-02-01', 'inep_stage_code' => 16,
            ]);
            StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $own->id, 'school_id' => self::ESCOLA_A2,
                'school_year_id' => $year->id, 'status' => 'active', 'started_at' => '2027-02-01',
            ]);
            $guardian = Guardian::query()->create([
                'id' => (string) Str::uuid(), 'full_name' => 'Responsável Fictício Matriz', 'phone' => '11999990000',
            ]);
            $link = StudentGuardian::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $student->id, 'guardian_id' => $guardian->id,
                'relationship' => 'mother', 'is_legal_guardian' => true, 'is_primary_contact' => true,
            ]);
            StudentCensus::query()->create([
                'student_id' => $student->id, 'filiation' => 1, 'parent1_name' => 'Responsável Fictício Matriz',
                'nationality_country_code' => 76, 'residence_country_code' => 76,
                'updated_by' => $this->auditFixtureUser->id,
            ]);
            $alert = StudentHealthAlert::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $student->id, 'kind' => 'care',
                'severity' => 'attention', 'alert_text' => 'Alerta fictício de teste',
                'created_by' => $this->auditFixtureUser->id,
            ]);
            $pickup = StudentPickupAuthorization::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $student->id,
                'full_name' => 'Pessoa Fictícia Autorizada', 'phone' => '11999991111',
            ]);

            return [
                'aluno' => $student->id, 'own' => $own->id, 'matricula' => $enrollment->id,
                'turma' => $class->id, 'vinculo' => $link->id, 'guardian' => $guardian->id,
                'alerta' => $alert->id, 'autorizacao' => $pickup->id,
                'periodo' => AcademicPeriod::query()->where('school_year_id', $year->id)->orderBy('number')->firstOrFail()->id,
                'componente' => CurricularComponent::query()->where('code', 'matematica')->sole()->id,
                'student_version' => Student::query()->selectRaw('xmin::text AS token')->findOrFail($student->id)->token,
                'enrollment_version' => StudentEnrollment::query()->selectRaw('xmin::text AS token')->findOrFail($enrollment->id)->token,
            ];
        });
    }

    private function login(string $role, string $school): void
    {
        $user = $this->criarUsuario(Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, [$school]);
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at($secret, now()->getTimestamp()),
        ])->assertRedirect();
    }

    private function snapshot(): array
    {
        // Bancos descartáveis: compara conteúdo completo, inclusive UPDATE
        // sem mudança de quantidade e exclusão/inclusão compensadas. Somente
        // os resumos chegam à asserção, nunca valores de dados pessoais.
        $tenant = app(TenantContext::class)->runFor($this->municipioA, function (): array {
            $columns = array_map(fn (string $table): string => "(SELECT md5(COALESCE(jsonb_agg(to_jsonb(t) ORDER BY to_jsonb(t)::text)::text, '[]')) FROM {$table} t) AS {$table}", self::TABLES);

            return (array) DB::connection('tenant')->selectOne('SELECT '.implode(', ', $columns));
        });
        $platform = DB::connection('platform')->selectOne("SELECT md5(COALESCE(jsonb_agg(to_jsonb(t) ORDER BY to_jsonb(t)::text)::text, '[]')) AS digest FROM platform_audit_logs t");

        return [...$tenant, 'platform_audit_logs' => $platform->digest];
    }

    private function routeUrl(Route $route, string $school, array $ids): string
    {
        $params = ['municipio' => 'municipio-a', 'escola' => $school, ...$ids];
        $uri = preg_replace_callback('/\{([^}?]+)\??\}/', fn (array $match): string => $params[$match[1]] ?? (string) Str::uuid(), $route->uri());

        return '/'.$uri;
    }

    private function payload(?string $name, array $ids): array
    {
        $reason = 'Motivo exclusivamente fictício de teste';

        // Valores plausíveis também para ações que validam antes de verificar
        // o aluno (ex.: saída). A matriz não aceita 422 como recusa de escopo.
        return match ($name) {
            'school.students.update' => [
                'full_name' => 'Alteração Fictícia Matriz', 'birth_date' => '2018-03-01',
                'versao' => $ids['student_version'], 'nationality' => 'estrangeira',
            ],
            'school.students.print.preview' => ['grupos' => ['identificacao']],
            'school.students.declarations.store' => ['kind' => 'enrollment_declaration', 'matricula' => $ids['matricula']],
            'school.students.declarations.revoke' => ['motivo' => $reason],
            'school.students.transcripts.previous.save' => [
                'year' => 2026, 'stage' => '2º ano', 'school' => 'Escola Fictícia',
                'city' => 'Monte Sereno', 'state' => 'SP', 'result' => 'Aprovado',
            ],
            'school.students.transcripts.previous.archive', 'school.students.transcripts.revoke' => ['reason' => $reason],
            'school.students.guardians.store', 'school.students.guardians.update' => [
                'full_name' => 'Responsável Fictício Alterado', 'phone' => '11999992222',
                'relationship' => 'mother', 'is_legal_guardian' => '1', 'is_primary_contact' => '1',
            ],
            'school.students.guardians.unlink', 'school.students.pickups.remove', 'school.students.health.alerts.destroy' => ['motivo' => $reason],
            'school.students.geo.update' => ['latitude' => '-23.3', 'longitude' => '-46.2', 'geo_source' => 'mapa'],
            'school.exits.store' => ['pessoa' => 'guardian:'.$ids['guardian']],
            'school.students.census.update' => ['filiacao' => '0', 'residencia_pais' => '76', 'escolarizacao' => '1'],
            'school.students.special-education.update' => ['conditions' => [], 'learning_disorders' => [], 'aee_activities' => [], 'exam_resources' => []],
            'school.students.health.update' => ['blood_type' => 'unknown'],
            'school.students.health.alerts.store' => ['kind' => 'care', 'severity' => 'attention', 'alert_text' => 'Novo alerta fictício'],
            'school.students.pickup-restrictions.store', 'school.students.pickup-restrictions.verify' => ['target' => 'unknown', 'confirmed' => '1'],
            'school.students.pickup-restrictions.clear', 'school.students.pickup-restrictions.close' => ['confirmed' => '1'],
            'school.students.pickups.store', 'school.students.pickups.update' => ['full_name' => 'Pessoa Fictícia Alterada', 'phone' => '11999993333'],
            'school.enrollments.transfer' => ['versao' => $ids['enrollment_version'], 'escola_destino_id' => self::ESCOLA_A2, 'data' => '2027-05-20', 'confirmar' => '1'],
            'school.enrollments.end' => ['versao' => $ids['enrollment_version'], 'situacao' => 'abandoned', 'data' => '2027-05-20', 'confirmar' => '1'],
            'school.enrollments.delete-registration' => ['versao' => $ids['enrollment_version'], 'motivo' => $reason, 'confirmar' => '1'],
            default => [],
        };
    }

    public function test_matriz_de_rotas_do_aluno_recusa_secretaria_de_outra_escola_sem_gravar(): void
    {
        $this->travelTo(now()->setDate(2027, 5, 20)->setTime(10, 0));
        $ids = $this->fixture();
        $this->login('school_secretary', self::ESCOLA_A2);

        // Controle positivo: escopo A2 e 2FA válidos, não uma sessão bloqueada.
        $ownUrl = '/m/municipio-a/escolas/'.self::ESCOLA_A2.'/alunos/'.$ids['own'].'/censo';
        $this->get($ownUrl)->assertOk();

        $routes = collect(Router::getRoutes()->getRoutes())->filter(
            fn (Route $route): bool => in_array('escola', $route->parameterNames(), true)
                && in_array('aluno', $route->parameterNames(), true),
        );
        $this->assertGreaterThanOrEqual(50, $routes->count(), 'Inventário de rotas cadastrais não pode desaparecer silenciosamente.');
        foreach (self::OTHER_SCOPE_CONTRACTS as $name => $reason) {
            $other = Router::getRoutes()->getByName($name);
            $this->assertNotNull($other, $name);
            $this->assertFalse($routes->containsStrict($other), $name.' passou a ter escola/aluno e deve entrar na matriz: '.$reason);
        }

        $before = $this->snapshot();
        foreach ($routes as $route) {
            foreach ($route->methods() as $method) {
                foreach ([self::ESCOLA_A2, self::ESCOLA_A1] as $school) {
                    $url = $this->routeUrl($route, $school, $ids);
                    $label = $method.' '.$route->uri().' ['.($school === self::ESCOLA_A2 ? 'A2' : 'A1').']';
                    $response = $this->call($method, $url, in_array($method, ['GET', 'HEAD'], true) ? [] : $this->payload($route->getName(), $ids));

                    $this->assertSame($before, $this->snapshot(), 'Alteração fora do escopo: '.$label);
                    $this->assertContains($response->getStatusCode(), [403, 404], 'Resposta fora do contrato: '.$label);
                }
            }
        }
        $this->get($ownUrl)->assertOk();
    }

    public function test_professor_sem_atribuicao_e_ano_encerrado_nao_gravam_notas(): void
    {
        $this->travelTo(now()->setDate(2027, 5, 20)->setTime(10, 0));
        $ids = $this->fixture();
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$ids['turma'].'/notas';
        $payload = [
            'periodo' => $ids['periodo'], 'componente' => $ids['componente'],
            'grades' => [$ids['matricula'] => ['grade' => '8,5', 'absences' => 2]],
        ];
        $this->login('teacher', self::ESCOLA_A1);
        // A política atual permite consulta na escola, mas não escrita sem atribuição.
        $this->get($url)->assertOk();
        $before = $this->snapshot();
        $this->postJson($url, $payload)->assertForbidden();
        $this->assertSame($before, $this->snapshot());
        $studentUrl = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$ids['aluno'];
        $this->putJson($studentUrl, $this->payload('school.students.update', $ids))->assertForbidden();
        $this->assertSame($before, $this->snapshot());

        $this->login('school_secretary', self::ESCOLA_A1);
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$ids['aluno'].'/censo')->assertOk();
        app(TenantContext::class)->runFor($this->municipioA, function () use ($ids): void {
            ClassYearClosure::query()->findOrFail($ids['turma'])->forceFill([
                'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício',
            ])->save();
        });
        $before = $this->snapshot();
        // ClassGradesController usa ValidationException para turma encerrada.
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('periodo');
        $this->assertSame($before, $this->snapshot());
        $this->postJson($url.'/corrigir', [...$payload, 'reason' => 'Correção fictícia justificada'])
            ->assertUnprocessable()->assertJsonValidationErrors('periodo');
        $this->assertSame($before, $this->snapshot());

        // A ficha também protege a mudança de etapa individual da turma encerrada.
        $this->putJson($studentUrl, [
            'full_name' => 'Estudante Fictício Matriz Um', 'birth_date' => '2018-03-01',
            'versao' => $ids['student_version'], 'enrollment_id' => $ids['matricula'],
            'versao_matricula' => $ids['enrollment_version'], 'inep_stage_code' => 17,
        ])->assertUnprocessable()->assertJsonValidationErrors('inep_stage_code')
            ->assertJsonPath('errors.inep_stage_code.0', 'Reabra o ano da turma antes de alterar a etapa individual.');
        $this->assertSame($before, $this->snapshot());
    }
}
