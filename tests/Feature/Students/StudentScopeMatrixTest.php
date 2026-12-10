<?php

namespace Tests\Feature\Students;

use App\Http\Middleware\RequireConfirmedTwoFactor;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AuditLog;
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
use App\Models\Tenant\StudentSpecialEducation;
use App\Models\User;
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
        'class_year_closures', 'academic_periods', 'descriptive_assessments', 'assessment_launch_windows', 'audit_logs',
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

    private function login(string $role, string $school): User
    {
        $user = $this->criarUsuario(Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, [$school]);
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at($secret, now()->getTimestamp()),
        ])->assertRedirect();

        return $user;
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
        // {tipo} do planejamento pedagógico (S06) aceita só valores fechados.
        $params = ['municipio' => 'municipio-a', 'escola' => $school, 'tipo' => 'pei', ...$ids];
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
        // Decisão 1 do #260: sem atribuição vigente, nem leitura nominal nem escrita.
        $before = $this->snapshot();
        $this->get($url)->assertForbidden();
        $this->assertSame($before, $this->snapshot());
        $this->postJson($url, $payload)->assertForbidden();
        $this->assertSame($before, $this->snapshot());
        $studentUrl = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$ids['aluno'];
        $this->putJson($studentUrl, $this->payload('school.students.update', $ids))->assertForbidden();
        $this->assertSame($before, $this->snapshot());

        $this->login('school_director', self::ESCOLA_A1);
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

    public function test_pareceres_por_turma_recusam_secretaria_e_docente_sem_atribuicao_sem_gravar(): void
    {
        $this->travelTo(now()->setDate(2027, 5, 20)->setTime(10, 0));
        $ids = $this->fixture();
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$ids['turma'].'/pareceres';
        $data = ['periodo' => $ids['periodo'], 'matricula' => $ids['matricula'], 'action' => 'author',
            'policy_version' => 0, 'revision' => 0, 'opinion' => 'Parecer exclusivamente fictício.'];
        foreach ([['school_secretary', self::ESCOLA_A2], ['school_secretary', self::ESCOLA_A1], ['teacher', self::ESCOLA_A1]] as [$role, $school]) {
            $this->login($role, $school);
            $before = $this->snapshot();
            $this->get($url)->assertForbidden();
            $this->postJson($url, $data)->assertForbidden();
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_rotas_de_escrita_exigem_segundo_fator_sem_gravar_na_escola_propria(): void
    {
        $this->travelTo(now()->setDate(2027, 5, 20)->setTime(10, 0));
        $ids = $this->fixture();
        $user = $this->criarUsuario('matriz-sem-sessao@example.invalid');
        $this->vincular($user, $this->municipioA, 'school_secretary', [self::ESCOLA_A1]);
        $user->forceFill([
            'two_factor_secret' => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ',
            'two_factor_confirmed_at' => now(),
        ])->save();
        $this->actingAs($user);
        $challenge = route('two-factor.challenge');
        $studentUrl = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$ids['aluno'];
        $this->get($studentUrl)->assertRedirect($challenge);

        // Sem 2FA adicional: portão usa a permissão de consulta da escola.
        // A conta que já habilitou 2FA continua sujeita ao middleware de login.
        $withoutAdditional = [
            'school.exits.store' => 'Registro de saída usa Gate view e não exige cadastro de segundo fator.',
        ];
        // A impressão tem exigência própria no controlador. O middleware de
        // login recusa o POST com 403 para não guardar a seleção sensível.
        $controllerTwoFactor = ['school.students.print.preview'];
        $foundWithoutAdditional = [];
        $found = 0;
        $before = $this->snapshot();

        foreach (Router::getRoutes()->getRoutes() as $route) {
            if (! in_array('escola', $route->parameterNames(), true) || ! in_array('aluno', $route->parameterNames(), true)) {
                continue;
            }
            foreach (array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) as $method) {
                $name = $route->getName();
                $label = $method.' '.$route->uri();
                $requires = collect($route->gatherMiddleware())->contains(
                    fn ($middleware): bool => is_string($middleware)
                        && explode(':', $middleware, 2)[0] === RequireConfirmedTwoFactor::class,
                );
                if (! $requires && ! in_array($name, $controllerTwoFactor, true)) {
                    $this->assertArrayHasKey($name, $withoutAdditional, 'Classifique a exigência de 2FA: '.$label);
                    $foundWithoutAdditional[$name] = $withoutAdditional[$name];

                    continue;
                }
                $found++;
                $url = $this->routeUrl($route, self::ESCOLA_A1, $ids);
                $this->app['session']->forget('astuti.two_factor.pending_input');
                $response = $this->call($method, $url, $this->payload($name, $ids));
                if (in_array($name, $controllerTwoFactor, true)) {
                    $response->assertForbidden();
                    $response->assertSessionMissing('astuti.two_factor.pending_input');
                } else {
                    $response->assertRedirect($challenge);
                }
                $this->assertSame($before, $this->snapshot(), 'Gravação sem 2FA: '.$label);
            }
        }
        $this->assertGreaterThanOrEqual(27, $found);
        $this->assertSame($withoutAdditional, $foundWithoutAdditional);

        // Uma conta sem 2FA cadastrado não é bloqueada pelo middleware de login.
        // Assim a segunda passagem comprova também a proteção da própria ação.
        $unenrolled = $this->criarUsuario('matriz-sem-cadastro-2fa@example.invalid');
        $this->vincular($unenrolled, $this->municipioA, 'school_secretary', [self::ESCOLA_A1]);
        $this->actingAs($unenrolled);
        $this->get($studentUrl)->assertOk();
        $before = $this->snapshot();
        foreach (Router::getRoutes()->getRoutes() as $route) {
            if (! in_array('escola', $route->parameterNames(), true) || ! in_array('aluno', $route->parameterNames(), true)
                || array_key_exists($route->getName(), $withoutAdditional)) {
                continue;
            }
            foreach (array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) as $method) {
                $url = $this->routeUrl($route, self::ESCOLA_A1, $ids);
                $this->call($method, $url, $this->payload($route->getName(), $ids))->assertForbidden();
                $this->assertSame($before, $this->snapshot(), 'Gravação sem cadastro de 2FA: '.$method.' '.$route->uri());
            }
        }
    }

    private function auditIds(): array
    {
        return app(TenantContext::class)->runFor($this->municipioA, fn (): array => AuditLog::query()->pluck('id')->all());
    }

    private function assertAuditedWrite(
        User $user,
        array $previous,
        string $type,
        string $action,
        ?string $id,
        array $allowed,
        array $masked,
        array $secrets,
        array $ids,
    ): AuditLog {
        return app(TenantContext::class)->runFor($this->municipioA, function () use ($user, $previous, $type, $action, $id, $allowed, $masked, $secrets, $ids): AuditLog {
            $events = AuditLog::query()->whereNotIn('id', $previous)->get();
            $this->assertCount(1, $events, $action);
            $event = $events->sole();
            $this->assertSame($user->id, $event->user_id);
            $this->assertSame('school_secretary', $event->role);
            $this->assertSame($action, $event->action);
            $this->assertSame($type, $event->auditable_type);
            if ($id !== null) {
                $this->assertSame($id, $event->auditable_id);
            }
            $this->assertTrue(Str::isUuid($event->request_id));

            // O esquema atual não registra a escola da requisição no evento.
            // Conferimos o objeto auditado e seu vínculo escolar, sem alegar
            // que essa relação prova a escola histórica de origem do evento.
            $studentId = match ($type) {
                Guardian::class => StudentGuardian::query()->where('guardian_id', $event->auditable_id)->sole()->student_id,
                StudentHealthAlert::class => StudentHealthAlert::query()->findOrFail($event->auditable_id)->student_id,
                StudentPickupAuthorization::class => StudentPickupAuthorization::query()->findOrFail($event->auditable_id)->student_id,
                default => $event->auditable_id,
            };
            $this->assertSame($ids['aluno'], $studentId);
            $this->assertSame(self::ESCOLA_A1, StudentEnrollment::query()->where('student_id', $studentId)->where('status', 'active')->sole()->school_id);

            foreach ([$event->before, $event->after] as $snapshot) {
                $this->assertSame([], array_diff(array_keys($snapshot ?? []), $allowed), 'Campo não permitido: '.$action);
            }
            foreach ($masked as $field) {
                $this->assertSame('[REDACTED]', $event->after[$field] ?? null, 'Máscara ausente: '.$action.' '.$field);
            }

            // Verifica todas as colunas do evento, inclusive antes/depois, não
            // apenas as chaves conhecidas. Não imprime o valor em caso de falha.
            $json = json_encode($event->toArray(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            foreach ($secrets as $secret) {
                $this->assertFalse(str_contains($json, $secret), 'Valor fictício não mascarado: '.$action);
            }

            return $event;
        });
    }

    public function test_gravacoes_com_2fa_geram_eventos_com_autoria_escopo_e_valores_mascarados(): void
    {
        $this->travelTo(now()->setDate(2027, 5, 20)->setTime(10, 0));
        $ids = $this->fixture();
        $user = $this->login('school_secretary', self::ESCOLA_A1);
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$ids['aluno'];
        $this->get($url.'/censo')->assertOk();

        $studentCpf = '123.456.789-09';
        $guardianCpf = '529.982.247-25';
        $phone = '11999994444';
        $pickupPhone = '11999995555';
        $alertText = 'Alerta fictício marcador de auditoria';
        $care = 'Cuidado fictício marcador de auditoria';
        $condition = 'deficiencia_intelectual';
        $parent = 'Filiação Fictícia Marcador Censo';
        $pickupNotes = 'Observação fictícia marcador retirada';
        $secrets = [
            $studentCpf, str_replace(['.', '-'], '', $studentCpf),
            $guardianCpf, str_replace(['.', '-'], '', $guardianCpf),
            $phone, '(11) 99999-4444', $pickupPhone, '(11) 99999-5555',
            '11999990000', '11999991111', $alertText, $care, $condition, $parent, $pickupNotes,
        ];

        $previous = $this->auditIds();
        $this->put($url, [
            'full_name' => 'Estudante Fictício Matriz Um', 'birth_date' => '2018-03-01',
            'versao' => $ids['student_version'], 'cpf' => $studentCpf,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertAuditedWrite($user, $previous, Student::class, 'updated', $ids['aluno'],
            ['cpf', 'updated_at'], ['cpf'], $secrets, $ids);
        $this->assertSame($studentCpf, app(TenantContext::class)->runFor($this->municipioA, fn () => Student::query()->findOrFail($ids['aluno'])->cpf));

        // Alteração apenas do responsável, preservando o vínculo. Criar
        // responsável e vínculo simultaneamente gera dois eventos legítimos.
        $previous = $this->auditIds();
        $this->put($url.'/responsaveis/'.$ids['vinculo'], [
            'full_name' => 'Responsável Fictício Matriz', 'cpf' => $guardianCpf, 'phone' => $phone,
            'relationship' => 'mother', 'is_legal_guardian' => '1', 'is_primary_contact' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $guardianEvent = $this->assertAuditedWrite($user, $previous, Guardian::class, 'updated', $ids['guardian'],
            ['id', 'full_name', 'cpf', 'phone', 'email', 'phone_secondary', 'workplace', 'work_phone', 'rg_number', 'rg_state'],
            ['cpf', 'phone'], $secrets, $ids);
        $this->assertSame('[REDACTED]', $guardianEvent->before['phone']);
        $this->assertSame([$guardianCpf, $phone], app(TenantContext::class)->runFor($this->municipioA, fn (): array => [
            Guardian::query()->findOrFail($ids['guardian'])->cpf, Guardian::query()->findOrFail($ids['guardian'])->phone,
        ]));

        // Não modificar o campo de escolarização da matrícula nesta operação:
        // a alteração simultânea da matrícula tem auditoria própria.
        $schooling = app(TenantContext::class)->runFor($this->municipioA, fn () => StudentEnrollment::query()->findOrFail($ids['matricula'])->other_schooling_space);
        $previous = $this->auditIds();
        $this->put($url.'/censo', [
            'filiacao' => '1', 'filiacao_1' => $parent, 'residencia_pais' => '76',
            'escolarizacao' => $schooling,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertAuditedWrite($user, $previous, StudentCensus::class, 'student_census.updated', $ids['aluno'],
            ['student_id', 'changed_fields'], ['changed_fields'], $secrets, $ids);
        $this->assertSame($parent, app(TenantContext::class)->runFor($this->municipioA, fn () => StudentCensus::query()->findOrFail($ids['aluno'])->parent1_name));

        $previous = $this->auditIds();
        $this->post($url.'/saude/alertas', [
            'kind' => 'care', 'severity' => 'critical', 'alert_text' => $alertText, 'care_instructions' => $care,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $alert = $this->assertAuditedWrite($user, $previous, StudentHealthAlert::class, 'health_alert.created', null,
            ['id', 'student_id', 'kind', 'severity', 'alert_text', 'care_instructions'], ['alert_text', 'care_instructions'], $secrets, $ids);
        $this->assertSame($alertText, app(TenantContext::class)->runFor($this->municipioA, fn () => StudentHealthAlert::query()->findOrFail($alert->auditable_id)->alert_text));

        $previous = $this->auditIds();
        $this->post($url.'/educacao-especial', [
            'conditions' => [$condition],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertAuditedWrite($user, $previous, StudentSpecialEducation::class, 'special_education.created', $ids['aluno'],
            ['student_id', 'changed_fields'], ['changed_fields'], $secrets, $ids);
        $this->assertSame([$condition], app(TenantContext::class)->runFor($this->municipioA, fn () => StudentSpecialEducation::query()->findOrFail($ids['aluno'])->conditions));

        $previous = $this->auditIds();
        $this->put($url.'/pessoas-autorizadas/'.$ids['autorizacao'], [
            'full_name' => 'Pessoa Fictícia Autorizada', 'phone' => $pickupPhone, 'notes' => $pickupNotes,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $pickup = $this->assertAuditedWrite($user, $previous, StudentPickupAuthorization::class, 'updated', $ids['autorizacao'],
            ['id', 'student_id', 'full_name', 'relationship', 'phone', 'document', 'expires_at', 'notes'],
            ['phone', 'notes'], $secrets, $ids);
        $this->assertSame('[REDACTED]', $pickup->before['phone']);
        $this->assertSame([$pickupPhone, $pickupNotes], app(TenantContext::class)->runFor($this->municipioA, fn (): array => [
            StudentPickupAuthorization::query()->findOrFail($ids['autorizacao'])->phone,
            StudentPickupAuthorization::query()->findOrFail($ids['autorizacao'])->notes,
        ]));
    }
}
