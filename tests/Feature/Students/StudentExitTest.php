<?php

namespace Tests\Feature\Students;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Guardian;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentExit;
use App\Models\Tenant\StudentGuardian;
use App\Models\Tenant\StudentPickupAuthorization;
use App\Models\User;
use App\Security\Totp;
use App\Students\PickupRestriction;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\TwoMunicipalityTestCase;

class StudentExitTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    /** @var array<string, string> */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ids = $this->inMunicipality(function (): array {
            $year = SchoolYear::query()->create(['id' => (string) Str::uuid(), 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-18', 'status' => 'active']);
            $make = function (string $name, string $school) use ($year): string {
                $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => $name, 'ra' => '000'.random_int(100000000, 999999999).'-1/SP']);
                StudentEnrollment::query()->create(['id' => (string) Str::uuid(), 'student_id' => $student->id, 'school_id' => $school, 'school_year_id' => $year->id, 'status' => 'active']);

                return $student->id;
            };

            $ids = [
                'aluno' => $make('Lívia Fictícia da Saída', self::ESCOLA_A1),
                'sem_autorizados' => $make('Otávio Fictício Sem Ninguém', self::ESCOLA_A1),
                'outra_escola' => $make('Lívia Fictícia de Outra Escola', self::ESCOLA_A2),
            ];
            $mae = Guardian::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Marta Fictícia Mãe', 'phone' => '11987654321']);
            StudentGuardian::query()->create(['id' => (string) Str::uuid(), 'student_id' => $ids['aluno'], 'guardian_id' => $mae->id, 'relationship' => 'mother', 'is_primary_contact' => true]);
            $ids['mae'] = $mae->id;
            $ids['vizinha'] = StudentPickupAuthorization::query()->create(['id' => (string) Str::uuid(), 'student_id' => $ids['aluno'], 'full_name' => 'Vera Fictícia Vizinha', 'relationship' => 'Vizinha', 'phone' => '11955554444', 'document' => 'RG 00.000.000-0'])->id;
            $ids['vencida'] = StudentPickupAuthorization::query()->create(['id' => (string) Str::uuid(), 'student_id' => $ids['aluno'], 'full_name' => 'Ivo Fictício Vencido', 'relationship' => 'Tio', 'phone' => '11944443333', 'expires_at' => today()->subDay()])->id;

            return $ids;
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

    private function url(string $school = self::ESCOLA_A1): string
    {
        return '/m/municipio-a/escolas/'.$school.'/saida';
    }

    public function test_professor_acha_o_aluno_sem_acento_e_ve_so_quem_pode_buscar_agora(): void
    {
        $this->user('teacher', [self::ESCOLA_A1]);

        $this->get($this->url())->assertOk()->assertSee('Nenhuma saída registrada hoje.');

        $this->get($this->url().'?busca=livia')
            ->assertOk()
            ->assertSee('Lívia Fictícia da Saída')
            ->assertDontSee('Lívia Fictícia de Outra Escola')
            ->assertSeeInOrder(['Marta Fictícia Mãe', 'Mãe', 'Entregar a Marta', 'Vera Fictícia Vizinha', 'Vizinha', 'Documento: RG 00.000.000-0', 'Entregar a Vera'])
            ->assertDontSee('Ivo Fictício Vencido')
            ->assertSee('(11) 98765-4321');

        // Busca pelo nome da mãe também acha o aluno.
        $this->get($this->url().'?busca='.urlencode('marta ficticia'))->assertOk()->assertSee('Lívia Fictícia da Saída');

        $this->get($this->url().'?busca=otavio')
            ->assertOk()
            ->assertSee('Nenhuma pessoa autorizada cadastrada.');
    }

    public function test_entrega_registra_saida_com_auditoria_e_aparece_nas_saidas_de_hoje(): void
    {
        $user = $this->user('teacher', [self::ESCOLA_A1]);

        $this->post($this->url().'/'.$this->ids['aluno'], ['pessoa' => 'authorization:'.$this->ids['vizinha']])
            ->assertRedirect($this->url())
            ->assertSessionHas('status', fn (string $message): bool => str_starts_with($message, 'Saída registrada: Lívia Fictícia da Saída entregue a Vera Fictícia Vizinha (Vizinha) às '));

        $exit = $this->inMunicipality(fn (): array => StudentExit::query()->sole()->only(['student_id', 'school_id', 'person_type', 'person_name', 'person_relationship', 'recorded_by']));
        $this->assertSame([
            'student_id' => $this->ids['aluno'], 'school_id' => self::ESCOLA_A1, 'person_type' => 'authorization',
            'person_name' => 'Vera Fictícia Vizinha', 'person_relationship' => 'Vizinha', 'recorded_by' => $user->id,
        ], $exit);

        $after = $this->inMunicipality(fn (): array => AuditLog::query()->where('action', 'student_exit.recorded')->sole()->after);
        $this->assertSame('Vera Fictícia Vizinha', $after['person_name']);
        $this->assertArrayNotHasKey('phone', $after);

        $this->get($this->url())->assertOk()->assertSeeInOrder(['Saídas de hoje', 'Lívia Fictícia da Saída', 'Vera Fictícia Vizinha']);
        $this->get($this->url().'?busca=livia')->assertSee('Já saiu hoje às');
    }

    public function test_pessoa_vencida_ou_de_outro_aluno_nao_pode_receber(): void
    {
        $this->user('school_secretary', [self::ESCOLA_A1]);

        $this->post($this->url().'/'.$this->ids['aluno'], ['pessoa' => 'authorization:'.$this->ids['vencida']])
            ->assertSessionHasErrors(['pessoa' => 'Esta pessoa não está autorizada a buscar o aluno. Não entregue e procure a secretaria.']);
        $this->post($this->url().'/'.$this->ids['sem_autorizados'], ['pessoa' => 'guardian:'.$this->ids['mae']])
            ->assertSessionHasErrors('pessoa');
        $this->post($this->url().'/'.$this->ids['aluno'], ['pessoa' => 'qualquer coisa'])
            ->assertSessionHasErrors('pessoa');

        $this->assertSame(0, $this->inMunicipality(fn (): int => StudentExit::query()->count()));
    }

    public function test_saida_recusa_identificador_invalido_e_autorizacao_revogada_apos_consulta(): void
    {
        $this->user('teacher', [self::ESCOLA_A1]);
        $this->get($this->url().'?busca=livia')->assertOk()->assertSee('Vera Fictícia Vizinha');
        $this->inMunicipality(fn () => StudentPickupAuthorization::query()->whereKey($this->ids['vizinha'])->delete());

        $this->post($this->url().'/'.$this->ids['aluno'], ['pessoa' => 'authorization:'.$this->ids['vizinha']])
            ->assertSessionHasErrors('pessoa');
        $this->post($this->url().'/'.$this->ids['aluno'], ['pessoa' => 'guardian:'.str_repeat('-', 36)])
            ->assertSessionHasErrors('pessoa');
        $this->assertSame(0, $this->inMunicipality(fn (): int => StudentExit::query()->count()));
        $this->assertSame(0, $this->inMunicipality(fn (): int => AuditLog::query()->where('action', 'student_exit.recorded')->count()));
    }

    public function test_revogacao_real_bloqueia_retirada_sem_prejudicar_outro_vinculo(): void
    {
        $link = $this->inMunicipality(function (): string {
            StudentGuardian::query()->create([
                'id' => (string) Str::uuid(),
                'student_id' => $this->ids['sem_autorizados'],
                'guardian_id' => $this->ids['mae'],
                'relationship' => 'mother',
                'is_primary_contact' => true,
            ]);

            return StudentGuardian::query()->where('student_id', $this->ids['aluno'])->where('guardian_id', $this->ids['mae'])->sole()->id;
        });
        $studentUrl = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->ids['aluno'];
        $unlink = $studentUrl.'/responsaveis/'.$link.'/desvincular';
        $revoke = $studentUrl.'/pessoas-autorizadas/'.$this->ids['vizinha'].'/remover';
        $reason = ['motivo' => 'Revogação fictícia solicitada à secretaria.'];
        $exitUrl = $this->url().'/'.$this->ids['aluno'];

        $this->user('teacher', [self::ESCOLA_A1]);
        $this->get($this->url().'?busca=livia')->assertOk()
            ->assertSee('Marta Fictícia Mãe')->assertSee('Vera Fictícia Vizinha');
        $this->post($unlink, $reason)->assertForbidden();
        $this->post($revoke, $reason)->assertForbidden();

        $this->user('school_secretary', [self::ESCOLA_A1]);
        $this->travel(16)->minutes();
        foreach ([$unlink, $revoke] as $target) {
            $this->postJson($target, $reason)->assertForbidden()
                ->assertJson(['message' => 'Esta ação exige confirmar o segundo fator novamente.']);
        }
        $this->inMunicipality(function () use ($link): void {
            $this->assertTrue(StudentGuardian::query()->whereKey($link)->exists());
            $this->assertTrue(StudentPickupAuthorization::query()->whereKey($this->ids['vizinha'])->exists());
            $this->assertSame(0, AuditLog::query()->where('action', 'deleted')->whereIn('auditable_id', [$link, $this->ids['vizinha']])->count());
        });

        $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
        $this->post($unlink, $reason)->assertRedirect()->assertSessionHas('status');
        $this->post($revoke, $reason)->assertRedirect()->assertSessionHas('status');

        $teacher = $this->user('teacher', [self::ESCOLA_A1]);
        $this->get($this->url().'?busca=livia')->assertOk()
            ->assertDontSee('Marta Fictícia Mãe')->assertDontSee('Vera Fictícia Vizinha');
        foreach (['guardian:'.$this->ids['mae'], 'authorization:'.$this->ids['vizinha']] as $person) {
            $this->post($exitUrl, ['pessoa' => $person])
                ->assertSessionHasErrors(['pessoa' => 'Esta pessoa não está autorizada a buscar o aluno. Não entregue e procure a secretaria.']);
        }
        $this->inMunicipality(function () use ($link): void {
            $this->assertFalse(StudentGuardian::query()->whereKey($link)->exists());
            $this->assertFalse(StudentPickupAuthorization::query()->whereKey($this->ids['vizinha'])->exists());
            $this->assertSame(2, AuditLog::query()->where('action', 'deleted')->whereIn('auditable_id', [$link, $this->ids['vizinha']])->count());
            $this->assertSame(0, StudentExit::query()->count());
            $this->assertSame(0, AuditLog::query()->where('action', 'student_exit.recorded')->count());
        });

        // O desvínculo não revoga a autorização decorrente de outro vínculo.
        $this->get($this->url().'?busca=otavio')->assertOk()->assertSee('Marta Fictícia Mãe');
        $this->post($this->url().'/'.$this->ids['sem_autorizados'], ['pessoa' => 'guardian:'.$this->ids['mae']])->assertRedirect($this->url());
        $this->inMunicipality(function () use ($teacher): void {
            $exit = StudentExit::query()->sole();
            $this->assertSame($this->ids['sem_autorizados'], $exit->student_id);
            $this->assertSame($this->ids['mae'], $exit->person_id);
            $this->assertSame($teacher->id, $exit->recorded_by);
            $this->assertSame($exit->id, AuditLog::query()->where('action', 'student_exit.recorded')->sole()->auditable_id);
        });
    }

    public function test_restricao_prevalece_sobre_vinculo_e_exige_conferencia_de_outros_candidatos(): void
    {
        $user = $this->user('school_secretary', [self::ESCOLA_A1]);
        $restriction = (string) Str::uuid();
        $this->inMunicipality(function () use ($user, $restriction): void {
            $link = StudentGuardian::query()->where('student_id', $this->ids['aluno'])
                ->where('guardian_id', $this->ids['mae'])->sole();
            $link->update(['is_legal_guardian' => true]);
            $link->load('guardian');
            $person = StudentPickupAuthorization::query()->findOrFail($this->ids['vizinha']);
            $fingerprints = [
                app(PickupRestriction::class)->fingerprint($this->ids['aluno'], $link),
                app(PickupRestriction::class)->fingerprint($this->ids['aluno'], $person),
            ];
            DB::connection('tenant')->table('student_pickup_restrictions')->insert([
                'id' => $restriction,
                'student_id' => $this->ids['aluno'],
                'blocked_type' => 'guardian',
                'blocked_id' => $this->ids['mae'],
                'recorded_by' => $user->id,
                'recorded_at' => now(),
                'verified_candidates' => json_encode($fingerprints, JSON_THROW_ON_ERROR),
            ]);
        });

        $url = $this->url().'/'.$this->ids['aluno'];
        $this->post($url, ['pessoa' => 'guardian:'.$this->ids['mae']])->assertSessionHasErrors('pessoa');
        $this->post($url, ['pessoa' => 'authorization:'.$this->ids['vizinha']])->assertRedirect($this->url());
        $other = $this->inMunicipality(function (): string {
            $person = StudentPickupAuthorization::query()->findOrFail($this->ids['vizinha']);
            $person->update(['full_name' => 'Identidade Fictícia Alterada']);

            return StudentPickupAuthorization::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $this->ids['aluno'],
                'full_name' => 'Cadastro Adicional Fictício', 'phone' => '11955554444',
            ])->id;
        });
        $this->post($url, ['pessoa' => 'authorization:'.$this->ids['vizinha']])->assertSessionHasErrors('pessoa');
        $this->post($url, ['pessoa' => 'authorization:'.$other])->assertSessionHasErrors('pessoa');
        $this->inMunicipality(function (): void {
            $this->assertSame(1, StudentExit::query()->count());
            $this->assertSame(1, AuditLog::query()->where('action', 'student_exit.recorded')->count());
            $this->assertTrue(StudentGuardian::query()->where('student_id', $this->ids['aluno'])->where('guardian_id', $this->ids['mae'])->exists());
        });
    }

    public function test_restricao_sem_identidade_confirmada_bloqueia_entrega_ordinaria(): void
    {
        $user = $this->user('school_secretary', [self::ESCOLA_A1]);
        $this->inMunicipality(function () use ($user): void {
            DB::connection('tenant')->table('student_pickup_restrictions')->insert([
                'id' => (string) Str::uuid(),
                'student_id' => $this->ids['aluno'],
                'recorded_by' => $user->id,
                'recorded_at' => now(),
            ]);
        });

        $this->post($this->url().'/'.$this->ids['aluno'], ['pessoa' => 'guardian:'.$this->ids['mae']])
            ->assertSessionHasErrors('pessoa');
        $this->post($this->url().'/'.$this->ids['aluno'], ['pessoa' => 'authorization:'.$this->ids['vizinha']])
            ->assertSessionHasErrors('pessoa');
        $this->assertSame(0, $this->inMunicipality(fn (): int => StudentExit::query()->count()));
        $this->assertSame(0, $this->inMunicipality(fn (): int => AuditLog::query()->where('action', 'student_exit.recorded')->count()));
    }

    public function test_gestao_registra_confere_e_encerra_restricao_com_auditoria(): void
    {
        $director = $this->user('school_director', [self::ESCOLA_A1]);
        $base = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->ids['aluno'].'/restricoes-retirada';
        [$blocked, $allowed] = $this->inMunicipality(function (): array {
            $link = StudentGuardian::query()->where('student_id', $this->ids['aluno'])->where('guardian_id', $this->ids['mae'])->with('guardian')->sole();
            $person = StudentPickupAuthorization::query()->findOrFail($this->ids['vizinha']);

            return [app(PickupRestriction::class)->token($this->ids['aluno'], $link), app(PickupRestriction::class)->token($this->ids['aluno'], $person)];
        });
        $this->get($base)->assertOk()->assertSee('Registrar impedimento');
        $this->post($base, ['target' => $blocked])->assertSessionHasErrors('confirmed');
        $this->post($base, ['target' => $blocked, 'confirmed' => '1'])->assertRedirect($base);
        $id = $this->inMunicipality(fn (): string => DB::connection('tenant')->table('student_pickup_restrictions')->sole()->id);
        $this->post($base.'/'.$id.'/conferir', ['target' => $blocked, 'confirmed' => '1'])->assertSessionHasErrors('target');
        $this->post($base.'/'.$id.'/conferir', ['target' => $allowed, 'confirmed' => '1'])->assertRedirect($base);
        $this->get($base)->assertOk()->assertSee('Restrição vigente');
        $this->get($this->url().'?busca=livia')->assertOk()->assertSee('Retirada sob conferência especial')->assertDontSee('Entregar a Marta')->assertSee('Entregar a Vera');
        $this->get(str_replace('/restricoes-retirada', '', $base))->assertOk()->assertSee('1 pessoa autorizada');
        $this->user('teacher', [self::ESCOLA_A1]);
        $this->get($base)->assertForbidden();
        $this->post($base.'/'.$id.'/encerrar', ['confirmed' => '1'])->assertForbidden();
        $this->user('school_secretary', [self::ESCOLA_A1]);
        $this->get($base)->assertForbidden();
        $this->post($base.'/'.$id.'/encerrar', ['confirmed' => '1'])->assertForbidden();
        $this->user('school_director', [self::ESCOLA_A2]);
        $this->get($base)->assertForbidden();
        $this->actingAs($director)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
        $this->travel(16)->minutes();
        $this->postJson($base.'/'.$id.'/encerrar', ['confirmed' => '1'])->assertForbidden();
        $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
        $this->post($base.'/'.$id.'/limpar-conferencias', ['confirmed' => '1'])->assertRedirect($base);
        $this->get($this->url().'?busca=livia')->assertOk()->assertDontSee('Entregar a Vera');
        $this->post($base.'/'.$id.'/encerrar', ['confirmed' => '1'])->assertRedirect($base);
        $this->get($this->url().'?busca=livia')->assertOk()->assertSee('Entregar a Marta')->assertSee('Entregar a Vera');
        $this->inMunicipality(function () use ($director, $id): void {
            $record = DB::connection('tenant')->table('student_pickup_restrictions')->where('id', $id)->sole();
            $this->assertSame($director->id, $record->closed_by);
            $this->assertNotNull($record->closed_at);
            $events = AuditLog::query()->where('auditable_id', $id)->get();
            $this->assertCount(4, $events);
            foreach ($events as $event) {
                $this->assertSame($director->id, $event->user_id);
                $this->assertArrayNotHasKey('verified_candidates', $event->after);
                $this->assertArrayNotHasKey('document', $event->after);
            }
        });
    }

    public function test_falha_da_auditoria_reverte_registro_de_saida(): void
    {
        $this->user('teacher', [self::ESCOLA_A1]);
        AuditLog::creating(function (AuditLog $log): void {
            if ($log->action === 'student_exit.recorded') {
                throw new RuntimeException('Falha fictícia na auditoria de saída');
            }
        });
        $this->withoutExceptionHandling();
        try {
            $this->post($this->url().'/'.$this->ids['aluno'], ['pessoa' => 'guardian:'.$this->ids['mae']]);
            $this->fail('A falha fictícia deveria interromper o registro.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Falha fictícia na auditoria de saída', $exception->getMessage());
        }

        $this->assertSame(0, $this->inMunicipality(fn (): int => StudentExit::query()->count()));
        $this->assertSame(0, $this->inMunicipality(fn (): int => AuditLog::query()->where('action', 'student_exit.recorded')->count()));
    }

    private function recordExit(): string
    {
        $this->post($this->url().'/'.$this->ids['aluno'], ['pessoa' => 'guardian:'.$this->ids['mae']])->assertRedirect($this->url());

        return $this->inMunicipality(fn (): string => StudentExit::query()->latest('exited_at')->firstOrFail()->id);
    }

    private function undoUrl(string $exit): string
    {
        return $this->url().'/registro/'.$exit.'/desfazer';
    }

    public function test_quem_registrou_desfaz_em_ate_10_minutos_com_motivo_e_auditoria(): void
    {
        $this->travelTo(today()->setTime(15, 0));
        $user = $this->user('teacher', [self::ESCOLA_A1]);
        $exit = $this->recordExit();

        $this->get($this->url())->assertOk()->assertSee('Desfazer saída')->assertSee('1 saída nesta escola');
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->ids['aluno'])->assertOk()
            ->assertSee('Última saída:')->assertSee('entregue a Marta Fictícia Mãe (Mãe)');

        $this->post($this->undoUrl($exit), ['motivo' => 'curto'])->assertSessionHasErrors(['motivo' => 'Escreva o motivo com pelo menos 10 caracteres.']);

        $this->post($this->undoUrl($exit), ['motivo' => 'Cliquei na aluna errada, ela ainda está na sala.'])
            ->assertRedirect($this->url())
            ->assertSessionHas('status', fn (string $message): bool => str_starts_with($message, 'Saída desfeita: Lívia Fictícia da Saída volta a constar como na escola.'));

        $saved = $this->inMunicipality(fn (): array => StudentExit::query()->findOrFail($exit)->only(['cancelled_by', 'cancel_reason']));
        $this->assertSame(['cancelled_by' => $user->id, 'cancel_reason' => 'Cliquei na aluna errada, ela ainda está na sala.'], $saved);

        $after = $this->inMunicipality(fn (): array => AuditLog::query()->where('action', 'student_exit.cancelled')->sole()->after);
        $this->assertSame('[REDACTED]', $after['cancel_reason']);
        $this->assertSame($user->id, $after['cancelled_by']);

        // Fica visível como desfeita, não conta como saída e não avisa "já saiu".
        $this->get($this->url())->assertOk()->assertSee('Desfeita às')->assertSee('0 saídas nesta escola')->assertDontSee('Desfazer saída');
        $this->get($this->url().'?busca=livia')->assertDontSee('Já saiu hoje às');
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->ids['aluno'])->assertDontSee('Última saída:');

        $this->post($this->undoUrl($exit), ['motivo' => 'Tentando desfazer de novo.'])->assertSessionHasErrors(['motivo' => 'Esta saída já foi desfeita.']);
        $this->assertSame(1, $this->inMunicipality(fn (): int => AuditLog::query()->where('action', 'student_exit.cancelled')->count()));
    }

    public function test_depois_de_10_minutos_so_a_gestao_desfaz_e_outro_professor_nao(): void
    {
        $this->travelTo(today()->setTime(15, 0));
        $this->user('teacher', [self::ESCOLA_A1]);
        $exit = $this->recordExit();
        $this->inMunicipality(fn () => StudentExit::query()->whereKey($exit)->update(['exited_at' => now()->subMinutes(11)]));

        $this->get($this->url())->assertDontSee('Desfazer saída');
        $this->post($this->undoUrl($exit), ['motivo' => 'Registrei a saída errada.'])
            ->assertSessionHasErrors(['motivo' => 'Passou o prazo de 10 minutos para desfazer. Peça à secretaria ou à direção.']);

        $this->user('teacher', [self::ESCOLA_A1]);
        $this->post($this->undoUrl($exit), ['motivo' => 'Registro de outra pessoa.'])->assertSessionHasErrors('motivo');

        $this->user('school_secretary', [self::ESCOLA_A1]);
        $this->get($this->url())->assertSee('Desfazer saída');
        $this->post($this->undoUrl($exit), ['motivo' => 'A família ligou: a aluna não foi retirada.'])->assertSessionHas('status');
        $this->assertNotNull($this->inMunicipality(fn () => StudentExit::query()->findOrFail($exit)->cancelled_at));
    }

    public function test_saida_de_outra_escola_nao_pode_ser_desfeita(): void
    {
        $this->user('school_secretary', [self::ESCOLA_A1]);
        $exit = $this->recordExit();

        $this->user('school_secretary', [self::ESCOLA_A2]);
        $this->post($this->undoUrl($exit), ['motivo' => 'Tentativa de outra escola.'])->assertForbidden();
        $this->post('/m/municipio-a/escolas/'.self::ESCOLA_A2.'/saida/registro/'.$exit.'/desfazer', ['motivo' => 'Tentativa de outra escola.'])->assertNotFound();
        $this->assertNull($this->inMunicipality(fn () => StudentExit::query()->findOrFail($exit)->cancelled_at));
    }

    public function test_outra_escola_nao_alcanca_o_aluno(): void
    {
        $this->user('teacher', [self::ESCOLA_A2]);

        $this->get($this->url())->assertForbidden();
        $this->get($this->url(self::ESCOLA_A2).'?busca=livia')->assertOk()->assertDontSee('Lívia Fictícia da Saída');
        $this->post($this->url(self::ESCOLA_A2).'/'.$this->ids['aluno'], ['pessoa' => 'guardian:'.$this->ids['mae']])->assertNotFound();
    }
}
