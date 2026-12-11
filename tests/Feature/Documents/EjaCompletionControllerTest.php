<?php

namespace Tests\Feature\Documents;

use App\Models\Tenant\EjaCompletionPolicy;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEjaCompletionVersion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\EjaCompletionTelasFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class EjaCompletionControllerTest extends TwoMunicipalityTestCase
{
    use EjaCompletionTelasFixtures;

    private function prepare(): void
    {
        $this->travelTo(Carbon::parse('2025-12-18 15:00:00'));
        config()->set('tenancy.deployed_db_key', 'municipio_a');
    }

    #[DataProvider('allowedRoles')]
    public function test_direcao_e_secretaria_consultam_apuracao(
        string $role,
    ): void {
        $this->prepare();

        $fixture = $this->ejaFixture();
        $this->ejaLogin($role);

        $this->get($this->ejaBase())
            ->assertOk()
            ->assertSee('Estudante Fictício da EJA')
            ->assertSee('Conclusão da EJA')
            ->assertSee('Sem decisão registrada')
            ->assertHeader('Referrer-Policy', 'no-referrer');

        $response = $this->get(
            $this->ejaBase().'/'.$fixture['enrollment']
        )->assertOk()
            ->assertSee('Resultado aprovado e fechamento conferidos.')
            ->assertSee('Unidades curriculares e fontes de comprovação')
            ->assertSee('Registrar decisão acadêmica')
            ->assertSee('1.600 h')
            ->assertDontSee('HISTORICO-FICTICIO-EJA');

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );

        $assessment = $response->viewData('assessment');

        $this->assertTrue($assessment['approved']);
        $this->assertTrue($assessment['policyValid']);
        $this->assertCount(4, $assessment['units']);
        $this->assertSame([], $assessment['pending']);

        foreach ($assessment['units'] as $unit) {
            $this->assertContains(
                'estudos_anteriores:'.$fixture['prior'],
                array_column($unit['options'], 'value')
            );

            $this->assertArrayNotHasKey('source_sha256', $unit);
        }
    }

    public static function allowedRoles(): array
    {
        return [
            'direcao' => ['school_director'],
            'secretaria' => ['school_secretary'],
        ];
    }

    public function test_lista_apenas_turmas_70_encerradas_da_propria_escola(): void
    {
        $this->prepare();

        $this->ejaFixture(
            studentName: 'Estudante EJA Elegível Fictício'
        );

        $this->ejaFixture(
            classCode: 69,
            studentName: 'Estudante Anos Iniciais Fictício'
        );

        $this->ejaFixture(
            classCode: 72,
            studentName: 'Estudante Multietapas Fictício'
        );

        $this->ejaFixture(
            closed: false,
            studentName: 'Estudante Turma Aberta Fictício'
        );

        $foreign = $this->ejaFixture(
            schoolId: self::ESCOLA_A2,
            studentName: 'Estudante Escola Alheia Fictício'
        );

        $this->ejaLogin();

        $this->get($this->ejaBase())
            ->assertOk()
            ->assertSee('Estudante EJA Elegível Fictício')
            ->assertDontSee('Estudante Anos Iniciais Fictício')
            ->assertDontSee('Estudante Multietapas Fictício')
            ->assertDontSee('Estudante Turma Aberta Fictício')
            ->assertDontSee('Estudante Escola Alheia Fictício');

        $this->get($this->ejaBase().'/'.$foreign['enrollment'])
            ->assertNotFound();
    }

    #[DataProvider('deniedRoles')]
    public function test_outros_perfis_nao_consultam_nem_confirmam(
        string $role,
    ): void {
        $this->prepare();

        $fixture = $this->ejaFixture();

        $this->ejaLogin($role);

        $this->get($this->ejaBase())->assertForbidden();

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $this->get($url)->assertForbidden();
        $this->post($url, $this->ejaPayload($fixture))
            ->assertForbidden();

        $this->ejaTenant(fn () => $this->assertSame(
            0,
            StudentEjaCompletionVersion::query()->count()
        ));
    }

    public static function deniedRoles(): array
    {
        return [
            'professor' => ['teacher'],
            'gestao municipal sem autoridade escolar' => ['municipal_manager'],
        ];
    }

    public function test_politica_pode_restringir_confirmacao_a_direcao(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture(
            confirmationRole: 'school_director'
        );

        $this->ejaLogin('school_secretary');

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $this->get($url)
            ->assertOk()
            ->assertSee('Confirmação indisponível para o seu perfil')
            ->assertDontSee('Registrar decisão acadêmica');

        $this->post($url, $this->ejaPayload($fixture))
            ->assertForbidden();
    }

    public function test_escola_alheia_e_municipio_alheio_nao_acessam(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture();

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $this->ejaLogin(
            schoolId: self::ESCOLA_A2
        );

        $this->get($this->ejaBase())->assertForbidden();
        $this->get($url)->assertForbidden();
        $this->post($url, $this->ejaPayload($fixture))
            ->assertForbidden();

        $this->get(
            $this->ejaBase(self::ESCOLA_A2).'/'.$fixture['enrollment']
        )->assertNotFound();

        $this->ejaLogin(
            schoolId: self::ESCOLA_B1,
            otherMunicipality: true
        );

        $this->get($url)->assertForbidden();

        $this->postJson($url, $this->ejaPayload($fixture))
            ->assertForbidden();
    }

    public function test_politica_ausente_mostra_pendencia_e_impede_gravacao(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture(withPolicy: false);

        $this->ejaLogin();

        $this->get($this->ejaBase())
            ->assertOk()
            ->assertSee('Configuração municipal pendente');

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $this->get($url)
            ->assertOk()
            ->assertSee('O município ainda não possui política')
            ->assertDontSee('Registrar decisão acadêmica');

        $payload = $this->ejaPayload($fixture);
        $payload['policy_id'] = (string) Str::uuid();

        $this->post($url, $payload)
            ->assertStatus(303)
            ->assertSessionHasErrors('decision')
            ->assertSessionMissing('_old_input');

        $this->ejaTenant(fn () => $this->assertSame(
            0,
            StudentEjaCompletionVersion::query()->count()
        ));
    }

    public function test_resultado_pendente_aparece_e_impede_reconhecimento(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture(confirmed: false);

        $this->ejaLogin();

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $response = $this->get($url)
            ->assertOk()
            ->assertSee('Pendências encontradas')
            ->assertSee('É necessário resultado aprovado, confirmado e sem revisão pendente.');

        $this->assertFalse($response->viewData('canRecognize'));

        $this->post($url, $this->ejaPayload($fixture))
            ->assertStatus(303)
            ->assertSessionHasErrors('recognized_units');
    }

    public function test_sem_segundo_fator_real_nao_confirma(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture();

        $this->ejaLogin(verify: false);

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $this->get($url)
            ->assertRedirect(route('two-factor.challenge'));

        $this->postJson($url, $this->ejaPayload($fixture))
            ->assertForbidden();

        $this->ejaTenant(fn () => $this->assertSame(
            0,
            StudentEjaCompletionVersion::query()->count()
        ));
    }

    public function test_segundo_fator_expirado_nao_guarda_formulario(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture();

        $this->ejaLogin();

        $this->travel(16)->minutes();

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $this->post($url, $this->ejaPayload($fixture))
            ->assertRedirect(route('two-factor.challenge'))
            ->assertSessionMissing('_old_input')
            ->assertSessionMissing('astuti.two_factor.pending_input')
            ->assertSessionHas('url.intended', $this->ejaBase());

        $this->postJson($url, $this->ejaPayload($fixture))
            ->assertForbidden();

        $this->ejaTenant(fn () => $this->assertSame(
            0,
            StudentEjaCompletionVersion::query()->count()
        ));
    }

    public function test_registra_reconhecimento_e_nova_versao_sem_emitir(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture();

        $this->ejaLogin('school_secretary');

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $this->post($url, $this->ejaPayload($fixture))
            ->assertStatus(303)
            ->assertRedirect($url)
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('_old_input');

        $this->get($url)
            ->assertOk()
            ->assertSee('Conclusão reconhecida')
            ->assertSee('Histórico de decisões nesta escola');

        $firstId = $this->ejaTenant(function (): string {
            $first = StudentEjaCompletionVersion::query()->sole();

            $this->assertSame(1, $first->version);
            $this->assertSame(96000, $first->recognized_minutes);
            $this->assertSame('reconhecida', $first->decision);

            return $first->id;
        });

        $payload = $this->ejaPayload($fixture, 1);
        $payload['decision'] = 'nao_reconhecida';
        $payload['reason_code'] = 'revisao_academica';
        $payload['completed_on'] = null;
        $payload['sources'] = [];

        $this->post($url, $payload)
            ->assertStatus(303)
            ->assertSessionHasNoErrors();

        $this->get($url)
            ->assertOk()
            ->assertSee('Conclusão reconhecida')
            ->assertSee('Conclusão não reconhecida')
            ->assertSee('Revisão acadêmica necessária');

        $this->ejaTenant(function () use ($firstId, $fixture): void {
            $versions = StudentEjaCompletionVersion::query()
                ->orderBy('version')
                ->get();

            $this->assertCount(2, $versions);
            $this->assertSame($firstId, $versions[1]->previous_version_id);
            $this->assertSame(2, $versions[1]->version);
            $this->assertSame('nao_reconhecida', $versions[1]->decision);
            $this->assertSame(0, $versions[1]->recognized_minutes);
            $this->assertSame('reconhecida', $versions[0]->decision);

            $this->assertSame(
                0,
                IssuedDocument::query()
                    ->where('student_id', $fixture['student'])
                    ->count()
            );
        });

        $this->post($url, $payload)
            ->assertStatus(303)
            ->assertSessionHasErrors('expected_version');
    }

    public function test_formulario_com_politica_antiga_e_recusado(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture();

        $this->ejaLogin();

        $this->ejaTenant(function () use ($fixture): void {
            EjaCompletionPolicy::query()->create([
                'id' => (string) Str::uuid(),
                'version' => 2,
                'inep_stage_code' => 70,
                'required_minutes' => 96000,
                'confirmation_role' => 'both',
                'normative_reference' => 'Segunda norma municipal fictícia para ensaio.',
                'curricular_requirements' => $fixture['requirements'],
                'recorded_by' => $this->auditFixtureUser->id,
            ]);
        });

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $this->post($url, $this->ejaPayload($fixture))
            ->assertStatus(303)
            ->assertSessionHasErrors('decision')
            ->assertSessionMissing('_old_input');

        $this->ejaTenant(fn () => $this->assertSame(
            0,
            StudentEjaCompletionVersion::query()->count()
        ));
    }

    public function test_recusa_carga_injetada_e_fonte_de_outro_aluno(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture();
        $other = $this->ejaFixture(
            studentName: 'Outro Estudante Fictício'
        );

        $this->ejaLogin();

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $payload = $this->ejaPayload($fixture);
        $payload['recognized_minutes'] = 1000000;

        $this->post($url, $payload)
            ->assertStatus(303)
            ->assertSessionHasErrors('decision')
            ->assertSessionMissing('_old_input');

        $payload = $this->ejaPayload($fixture);

        $unitId = array_key_first($payload['sources']);

        $payload['sources'][$unitId] = 'estudos_anteriores:'.$other['prior'];

        $this->post($url, $payload)
            ->assertStatus(303)
            ->assertSessionHasErrors('recognized_units');

        $this->ejaTenant(fn () => $this->assertSame(
            0,
            StudentEjaCompletionVersion::query()->count()
        ));
    }

    public function test_previa_de_unificacao_bloqueia_cadastro_com_decisao_eja(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture();

        $this->ejaLogin();

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $this->post($url, $this->ejaPayload($fixture))
            ->assertStatus(303)
            ->assertSessionHasNoErrors();

        $kept = $this->ejaTenant(fn (): string => Student::query()->create([
            'id' => (string) Str::uuid(),
            'full_name' => 'Cadastro Mantido Fictício',
            'birth_date' => '1995-03-10',
        ])->id);

        $this->ejaLogin('municipal_manager');

        $base = '/m/municipio-a/alunos/unificacoes';

        $preview = $this->get($base.'/previa?'.http_build_query([
            'mantido' => $kept,
            'origem' => $fixture['student'],
        ]))->assertOk()
            ->assertSee('O cadastro duplicado possui decisões de conclusão da EJA.')
            ->assertSee('A unificação fica bloqueada');

        $plan = $preview->viewData('plan');

        $this->assertSame(
            ['move' => 0, 'stay' => 1],
            $plan['counts']['student_eja_completion_versions']
        );

        $this->post($base, [
            'mantido' => $kept,
            'origem' => $fixture['student'],
            'preview_sha256' => $plan['sha256'],
            'motivo' => 'Conferência de duplicidade fictícia',
            'ciencia' => '1',
        ])->assertStatus(303)
            ->assertSessionHas('merge_errors');

        $this->ejaTenant(function () use ($fixture): void {
            $db = DB::connection('tenant');

            $this->assertSame(
                0,
                $db->table('student_merges')->count()
            );

            $this->assertSame(
                $fixture['student'],
                $db->table('student_enrollments')
                    ->where('id', $fixture['enrollment'])
                    ->value('student_id')
            );

            $this->assertSame(
                $fixture['student'],
                StudentEjaCompletionVersion::query()->sole()->student_id
            );
        });
    }
}
