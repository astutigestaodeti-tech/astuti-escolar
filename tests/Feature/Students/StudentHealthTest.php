<?php

namespace Tests\Feature\Students;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentHealthAlert;
use App\Models\Tenant\StudentHealthProfile;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class StudentHealthTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private string $student;

    private string $class;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->student, $this->class] = $this->inMunicipality(function (): array {
            $year = SchoolYear::query()->create(['id' => (string) Str::uuid(), 'year' => (int) today()->format('Y'), 'start_date' => today()->startOfYear()->toDateString(), 'end_date' => today()->endOfYear()->toDateString(), 'status' => 'active']);
            $class = SchoolClass::query()->create(['id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id, 'name' => 'Turma Fictícia da Saúde', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Nina Fictícia da Saúde']);
            StudentEnrollment::query()->create(['id' => (string) Str::uuid(), 'student_id' => $student->id, 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id, 'school_class_id' => $class->id, 'status' => 'active']);

            return [$student->id, $class->id];
        });
    }

    private function inMunicipality(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function user(string $role, array $schools): User
    {
        $user = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        if ($role === 'teacher') {
            // Plano 2: o professor só vê as turmas atribuídas a ele.
            foreach ($schools as $schoolId) {
                $this->atribuirTurmasDaEscola($user, $schoolId);
            }
        }
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();

        return $user;
    }

    private function url(string $suffix = '', string $school = self::ESCOLA_A1): string
    {
        return '/m/municipio-a/escolas/'.$school.'/alunos/'.$this->student.'/saude'.$suffix;
    }

    private function ficha(): string
    {
        return '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->student;
    }

    private function addAlerts(): void
    {
        $this->post($this->url('/alertas'), ['kind' => 'allergy', 'severity' => 'critical', 'alert_text' => 'Alergia grave a amendoim', 'care_instructions' => 'Não oferecer; em caso de contato, chamar o SAMU (192) e a família.'])
            ->assertRedirect($this->url())->assertSessionHas('status', 'Alerta de saúde adicionado.');
        $this->post($this->url('/alertas'), ['kind' => 'care', 'severity' => 'attention', 'alert_text' => 'Usa óculos para leitura'])->assertRedirect($this->url());
    }

    public function test_gestao_registra_alertas_e_tipo_sanguineo_com_auditoria_sem_o_valor(): void
    {
        $this->user('school_secretary', [self::ESCOLA_A1]);

        $this->get($this->url())->assertOk()->assertSee('Nenhum alerta de saúde informado pela família.')->assertSee('Não escreva diagnóstico, CID ou nome de laudo');

        $this->post($this->url('/alertas'), ['kind' => 'allergy', 'severity' => 'critical', 'alert_text' => 'Alergia a camarão'])
            ->assertSessionHasErrors(['care_instructions' => 'Para alerta grave, diga o que o professor deve fazer.']);
        $this->addAlerts();

        $this->post($this->url(), ['blood_type' => 'O+', 'informed_by' => 'Mãe, na matrícula', 'informed_on' => today()->toDateString()])
            ->assertSessionHas('status', 'Ficha de saúde atualizada.');
        $this->post($this->url(), ['blood_type' => 'Z+'])->assertSessionHasErrors(['blood_type' => 'Escolha um tipo sanguíneo da lista.']);

        $this->assertSame('O+', $this->inMunicipality(fn () => StudentHealthProfile::query()->findOrFail($this->student)->blood_type));

        $this->get($this->ficha())->assertOk()
            ->assertSeeInOrder(['Saúde e cuidados', 'Grave', 'Alergia grave a amendoim', 'O que fazer:', 'Atenção', 'Usa óculos para leitura', 'Tipo sanguíneo:', 'O+'])
            ->assertSee('Editar ficha de saúde');

        $logs = $this->inMunicipality(fn (): array => AuditLog::query()->whereIn('action', ['health_alert.created', 'health_profile.created'])->get(['action', 'after'])->map(fn ($log) => $log->after)->all());
        $this->assertCount(3, $logs);
        foreach ($logs as $after) {
            $this->assertStringNotContainsString('amendoim', json_encode($after, JSON_UNESCAPED_UNICODE));
            $this->assertStringNotContainsString('O+', json_encode($after));
        }
    }

    public function test_auditoria_da_origem_da_saude_mascara_texto_livre_e_preserva_autoria(): void
    {
        $secretary = $this->user('school_secretary', [self::ESCOLA_A1]);
        $first = 'Origem familiar fictícia alfa';
        $second = 'Origem familiar fictícia beta';
        $this->post($this->url(), ['blood_type' => 'O+', 'informed_by' => $first, 'informed_on' => today()->toDateString()])
            ->assertSessionHas('status', 'Ficha de saúde atualizada.');

        $director = $this->user('school_director', [self::ESCOLA_A1]);
        $this->post($this->url(), ['blood_type' => 'AB-', 'informed_by' => $second, 'informed_on' => today()->toDateString()])
            ->assertSessionHas('status', 'Ficha de saúde atualizada.');
        $this->get($this->url())->assertOk()->assertSee($second);

        $this->inMunicipality(function () use ($secretary, $director, $first, $second): void {
            $profile = StudentHealthProfile::query()->findOrFail($this->student);
            $this->assertSame($second, $profile->informed_by);
            $this->assertSame('AB-', $profile->blood_type);
            $this->assertSame($director->id, $profile->updated_by);

            $events = AuditLog::query()->where('auditable_type', StudentHealthProfile::class)
                ->where('auditable_id', $this->student)->get()->keyBy('action');
            $this->assertCount(2, $events);
            $created = $events->get('health_profile.created');
            $updated = $events->get('health_profile.updated');
            $this->assertSame($secretary->id, $created->user_id);
            $this->assertSame('school_secretary', $created->role);
            $this->assertNull($created->before);
            $this->assertSame($director->id, $updated->user_id);
            $this->assertSame('school_director', $updated->role);
            $this->assertNotSame($created->id, $updated->id);

            foreach ([$created->after, $updated->before, $updated->after] as $snapshot) {
                $this->assertSame($this->student, $snapshot['student_id']);
                $this->assertSame('[REDACTED]', $snapshot['blood_type']);
                $this->assertSame('[REDACTED]', $snapshot['informed_by']);
                $this->assertSame(today()->toDateString(), $snapshot['informed_on']);
                $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE);
                $this->assertStringNotContainsString($first, $json);
                $this->assertStringNotContainsString($second, $json);
            }
        });
    }

    public function test_professor_ve_so_alerta_grave_na_ficha_e_na_chamada_e_nao_edita(): void
    {
        $this->user('school_secretary', [self::ESCOLA_A1]);
        $this->addAlerts();
        $this->post($this->url(), ['blood_type' => 'AB-']);

        $this->user('teacher', [self::ESCOLA_A1]);
        $this->get($this->ficha())->assertOk()
            ->assertSee('Alergia grave a amendoim')
            ->assertSee('chamar o SAMU (192)')
            ->assertDontSee('Usa óculos para leitura')
            ->assertDontSee('Tipo sanguíneo:')
            ->assertDontSee('AB-')
            ->assertDontSee('Editar ficha de saúde');

        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->class.'/chamada')->assertOk()
            ->assertSeeInOrder(['Nina Fictícia da Saúde', 'Alerta de saúde', 'Alergia grave a amendoim'])
            ->assertDontSee('Usa óculos para leitura');

        $this->get($this->url())->assertForbidden();
        $this->post($this->url('/alertas'), ['kind' => 'allergy', 'severity' => 'critical', 'alert_text' => 'Tentativa', 'care_instructions' => 'Tentativa'])->assertForbidden();
        $this->post($this->url(), ['blood_type' => 'O-'])->assertForbidden();
        $this->assertSame('AB-', $this->inMunicipality(fn () => StudentHealthProfile::query()->findOrFail($this->student)->blood_type));
    }

    public function test_remover_alerta_exige_motivo_e_nao_guarda_o_motivo_na_auditoria(): void
    {
        $this->user('school_director', [self::ESCOLA_A1]);
        $this->addAlerts();
        $alert = $this->inMunicipality(fn (): string => StudentHealthAlert::query()->where('severity', 'attention')->sole()->id);

        $this->post($this->url('/alertas/'.$alert.'/remover'), ['motivo' => 'curto'])->assertSessionHasErrors('motivo');
        $this->post($this->url('/alertas/'.$alert.'/remover'), ['motivo' => 'Família informou que não usa mais óculos.'])
            ->assertSessionHas('status', 'Alerta de saúde removido.');

        $this->assertSame(1, $this->inMunicipality(fn (): int => StudentHealthAlert::query()->count()));
        $log = $this->inMunicipality(fn () => AuditLog::query()->where('action', 'health_alert.removed')->sole());
        $this->assertSame(['motivo' => '[REDACTED]'], $log->after);
        $this->assertSame('[REDACTED]', $log->before['alert_text']);
    }

    public function test_remover_alerta_exige_segundo_fator_recente_sem_guardar_motivo_sensivel(): void
    {
        $director = $this->user('school_director', [self::ESCOLA_A1]);
        $this->addAlerts();
        $alert = $this->inMunicipality(fn (): string => StudentHealthAlert::query()->where('severity', 'critical')->sole()->id);
        $url = $this->url('/alertas/'.$alert.'/remover');
        $reason = 'Motivo de saúde inteiramente fictício e reservado.';
        $snapshot = fn (): array => $this->inMunicipality(fn (): array => [
            StudentHealthAlert::query()->orderBy('id')->get()->toJson(),
            AuditLog::query()->where('auditable_type', StudentHealthAlert::class)->orderBy('id')->get()->toJson(),
        ]);
        $before = $snapshot();

        $this->travel(16)->minutes();
        try {
            $this->postJson($url, ['motivo' => $reason])->assertForbidden();
            $this->from($this->url())->post($url, ['motivo' => $reason])
                ->assertRedirect(route('two-factor.challenge'))
                ->assertSessionHas('url.intended', $this->url())
                ->assertSessionMissing('astuti.two_factor.pending_input')
                ->assertSessionMissing('_old_input');
            $this->assertSame($before, $snapshot());

            $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
            $this->get($this->url())->assertOk()->assertDontSee($reason);
            $this->assertSame($before, $snapshot());
            $this->post($url, ['motivo' => $reason])->assertRedirect($this->url())
                ->assertSessionHas('status', 'Alerta de saúde removido.');

            $this->inMunicipality(function () use ($director, $alert, $reason): void {
                $this->assertFalse(StudentHealthAlert::query()->whereKey($alert)->exists());
                $this->assertSame(1, StudentHealthAlert::query()->count());
                $event = AuditLog::query()->where('action', 'health_alert.removed')->where('auditable_id', $alert)->sole();
                $this->assertSame($director->id, $event->user_id);
                $this->assertSame('school_director', $event->role);
                $this->assertSame('[REDACTED]', $event->before['alert_text']);
                $this->assertSame('[REDACTED]', $event->before['care_instructions']);
                $this->assertSame(['motivo' => '[REDACTED]'], $event->after);
                $this->assertStringNotContainsString($reason, json_encode([$event->before, $event->after], JSON_UNESCAPED_UNICODE));
            });
        } finally {
            $this->travelBack();
        }
    }

    public function test_remocao_de_alerta_recusa_perfil_escola_e_identificador_de_outro_aluno(): void
    {
        $this->user('school_director', [self::ESCOLA_A1]);
        $this->addAlerts();
        $alert = $this->inMunicipality(fn (): string => StudentHealthAlert::query()->where('severity', 'critical')->sole()->id);
        $otherStudent = $this->inMunicipality(function (): string {
            $class = SchoolClass::query()->findOrFail($this->class);
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Outro Aluno Fictício']);
            StudentEnrollment::query()->create(['id' => (string) Str::uuid(), 'student_id' => $student->id, 'school_id' => self::ESCOLA_A1, 'school_year_id' => $class->school_year_id, 'school_class_id' => $class->id, 'status' => 'active']);

            return $student->id;
        });
        $otherUrl = str_replace($this->student, $otherStudent, $this->url());
        $this->post($otherUrl.'/alertas', ['kind' => 'care', 'severity' => 'attention', 'alert_text' => 'Alerta fictício de outro aluno'])
            ->assertRedirect($otherUrl);

        $snapshot = fn (): array => $this->inMunicipality(fn (): array => [
            StudentHealthAlert::query()->orderBy('id')->get()->toJson(),
            AuditLog::query()->where('auditable_type', StudentHealthAlert::class)->orderBy('id')->get()->toJson(),
        ]);
        $before = $snapshot();
        $payload = ['motivo' => 'Motivo inteiramente fictício de regressão.'];
        $url = $this->url('/alertas/'.$alert.'/remover');

        $this->postJson($otherUrl.'/alertas/'.$alert.'/remover', $payload)->assertNotFound();
        $this->assertSame($before, $snapshot());

        $this->user('teacher', [self::ESCOLA_A1]);
        $this->postJson($url, $payload)->assertForbidden();
        $this->assertSame($before, $snapshot());

        $this->user('school_director', [self::ESCOLA_A2]);
        $this->postJson($url, $payload)->assertForbidden();
        $this->postJson($this->url('/alertas/'.$alert.'/remover', self::ESCOLA_A2), $payload)->assertForbidden();
        $this->assertSame($before, $snapshot());
    }

    public function test_outra_escola_nao_alcanca_a_ficha_de_saude(): void
    {
        $this->user('school_secretary', [self::ESCOLA_A1]);
        $this->addAlerts();

        $this->user('school_director', [self::ESCOLA_A2]);
        $this->get($this->url())->assertForbidden();
        $this->get($this->url('', self::ESCOLA_A2))->assertForbidden();
        $this->post($this->url('/alertas', self::ESCOLA_A2), ['kind' => 'allergy', 'severity' => 'attention', 'alert_text' => 'Tentativa de outra escola'])->assertForbidden();
        $this->assertSame(2, $this->inMunicipality(fn (): int => StudentHealthAlert::query()->count()));
    }

    public function test_gravacoes_de_saude_exigem_segundo_fator_da_conta_e_auditoria_mascarada(): void
    {
        $this->user('school_director', [self::ESCOLA_A1]);
        $this->addAlerts();
        $this->post($this->url(), ['blood_type' => 'O+', 'informed_by' => 'Origem fictícia inicial'])
            ->assertSessionHas('status', 'Ficha de saúde atualizada.');

        $snapshot = fn (): array => $this->inMunicipality(fn (): array => [
            StudentHealthProfile::query()->orderBy('student_id')->get()->toJson(),
            StudentHealthAlert::query()->orderBy('id')->get()->toJson(),
            AuditLog::query()->whereIn('auditable_type', [StudentHealthProfile::class, StudentHealthAlert::class])->orderBy('id')->get()->toJson(),
        ]);
        $before = $snapshot();
        $profile = ['blood_type' => 'AB-', 'informed_by' => 'Origem fictícia reservada'];
        $alert = ['kind' => 'care', 'severity' => 'critical', 'alert_text' => 'Alerta fictício reservado', 'care_instructions' => 'Orientação fictícia reservada'];

        $secretary = $this->criarUsuario('saude-sem-confirmacao@example.invalid');
        $this->vincular($secretary, $this->municipioA, 'school_secretary', [self::ESCOLA_A1]);
        $this->actingAs($secretary);
        $this->postJson($this->url(), $profile)->assertForbidden();
        $this->postJson($this->url('/alertas'), $alert)->assertForbidden();
        $this->assertSame($before, $snapshot());

        $secretary->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($secretary);
        $this->postJson($this->url(), $profile)->assertForbidden();
        $this->postJson($this->url('/alertas'), $alert)->assertForbidden();
        $this->assertSame($before, $snapshot());

        $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
        $this->post($this->url(), $profile)->assertSessionHas('status', 'Ficha de saúde atualizada.');
        $this->post($this->url('/alertas'), $alert)->assertSessionHas('status', 'Alerta de saúde adicionado.');

        $this->inMunicipality(function () use ($secretary, $profile, $alert): void {
            $savedProfile = StudentHealthProfile::query()->findOrFail($this->student);
            $this->assertSame($profile['blood_type'], $savedProfile->blood_type);
            $this->assertSame($profile['informed_by'], $savedProfile->informed_by);
            $savedAlert = StudentHealthAlert::query()->where('alert_text', $alert['alert_text'])->sole();
            $this->assertSame($alert['care_instructions'], $savedAlert->care_instructions);
            $this->assertSame($secretary->id, $savedAlert->created_by);

            $updated = AuditLog::query()->where('action', 'health_profile.updated')->sole();
            $created = AuditLog::query()->where('action', 'health_alert.created')->where('auditable_id', $savedAlert->id)->sole();
            foreach ([$updated, $created] as $event) {
                $this->assertSame($secretary->id, $event->user_id);
                $this->assertSame('school_secretary', $event->role);
            }
            foreach ([$updated->before, $updated->after] as $values) {
                $this->assertSame('[REDACTED]', $values['blood_type']);
                $this->assertSame('[REDACTED]', $values['informed_by']);
            }
            $this->assertNull($created->before);
            $this->assertSame('[REDACTED]', $created->after['alert_text']);
            $this->assertSame('[REDACTED]', $created->after['care_instructions']);
            $this->assertEqualsCanonicalizing(['id', 'student_id', 'kind', 'severity', 'alert_text', 'care_instructions'], array_keys($created->after));
        });
    }

    public function test_sem_segundo_fator_a_gestao_ve_so_alertas_graves_e_nao_abre_saude_nem_deficiencia(): void
    {
        $this->user('school_director', [self::ESCOLA_A1]);
        $this->post($this->url('/alertas'), ['kind' => 'allergy', 'severity' => 'critical', 'alert_text' => 'Alergia grave a amendoim', 'care_instructions' => 'Chamar o SAMU (192) e a família.']);
        $this->post($this->url('/alertas'), ['kind' => 'care', 'severity' => 'attention', 'alert_text' => 'Usa óculos para leitura']);

        // Mesma direção, agora numa conta sem segundo fator.
        $semFator = $this->criarUsuario('direcao-sem-fator@example.invalid');
        $this->vincular($semFator, $this->municipioA, 'school_director', [self::ESCOLA_A1]);
        $this->actingAs($semFator);

        $this->get($this->ficha())->assertOk()
            ->assertSee('Alergia grave a amendoim')
            ->assertDontSee('Usa óculos para leitura')
            ->assertDontSee('Editar ficha de saúde')
            ->assertDontSee('Editar educação especial')
            ->assertSee('Ativar o segundo fator');
        foreach (['/saude', '/educacao-especial', '/responsaveis/novo', '/pessoas-autorizadas/nova', '/declaracoes/nova'] as $tela) {
            $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->student.$tela)->assertRedirect(route('two-factor.challenge'));
        }
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alimentacao/restricoes')->assertRedirect(route('two-factor.challenge'));
    }
}
