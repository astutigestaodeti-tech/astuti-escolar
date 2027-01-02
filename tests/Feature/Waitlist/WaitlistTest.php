<?php

namespace Tests\Feature\Waitlist;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\WaitlistRequest;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use App\Waitlist\StageCalculator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class WaitlistTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private const ESCOLA_A3 = '44444444-4444-4444-8444-444444444444';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-23 15:00:00'));
        config()->set('waitlist.cutoff_date', '2027-03-31');

        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            School::query()->create(['id' => self::ESCOLA_A3, 'name' => 'Terceira Unidade Fictícia', 'status' => 'active']);
            $year = SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2027,
                'start_date' => '2027-02-01', 'end_date' => '2027-12-20', 'status' => 'active',
            ]);
            foreach ([self::ESCOLA_A1, self::ESCOLA_A2, self::ESCOLA_A3] as $school) {
                SchoolClass::query()->create([
                    'id' => (string) Str::uuid(), 'school_id' => $school, 'school_year_id' => $year->id,
                    'name' => 'Maternal I', 'stage' => 'Educação Infantil', 'modality' => 'Regular',
                    'shift' => 'Manhã', 'status' => 'active',
                ]);
            }
        });
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function login(string $role, array $schoolIds = [self::ESCOLA_A1]): void
    {
        $user = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schoolIds);
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
    }

    private function inMunicipality(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function url(): string
    {
        return '/m/municipio-a/lista-de-espera';
    }

    private function form(string $name = 'Ana Criança Fictícia', array $extra = []): array
    {
        return array_replace([
            'child_name' => $name,
            'birth_date' => '2024-10-01',
            'cpf' => '123.456.789-09',
            'guardian_name' => 'Rosa Responsável Fictícia',
            'guardian_phone' => '(11) 98765-4321',
            'postal_code' => '01001-000',
            'address_street' => 'Rua Fictícia',
            'address_number' => '10',
            'address_district' => 'Bairro Teste',
            'address_city' => 'Cidade Inventada',
            'address_state' => 'SP',
            'desired_shift' => 'manha',
            'preferences' => [self::ESCOLA_A1],
            'confirm_stage' => '1',
        ], $extra);
    }

    private function requestFixture(string $name, string $protocol, int $priority = 0, array $schools = [self::ESCOLA_A1]): string
    {
        return $this->inMunicipality(function () use ($name, $protocol, $priority, $schools): string {
            $criteria = $priority > 0 ? array_slice([
                'sibling' => 'Irmão na unidade fictícia.',
                'vulnerability' => 'Situação fictícia de prioridade.',
            ], 0, $priority, true) : [];

            $record = WaitlistRequest::query()->create([
                'id' => (string) Str::uuid(),
                'protocol' => $protocol, 'child_name' => $name, 'birth_date' => '2024-10-01',
                'cpf' => null, 'guardian_name' => 'Responsável Fictício',
                'guardian_phone' => '11987654321', 'postal_code' => '01001-000',
                'address_street' => 'Rua Fictícia', 'address_number' => '10',
                'address_district' => 'Bairro Teste', 'address_city' => 'Cidade Inventada',
                'address_state' => 'SP', 'intake_year' => 2027, 'cutoff_date' => '2027-03-31',
                'stage' => 'maternal_1', 'desired_shift' => 'manha',
                'priority_criteria' => $criteria, 'priority_count' => count($criteria),
                'status' => 'aguardando', 'requested_at' => now(), 'created_by' => $this->auditFixtureUser->id,
            ]);
            foreach ($schools as $index => $school) {
                $record->preferences()->create([
                    'id' => (string) Str::uuid(), 'school_id' => $school, 'preference_order' => $index + 1,
                ]);
            }

            return $record->id;
        });
    }

    public function test_etapa_por_corte_configuravel_e_confirmacao_obrigatoria(): void
    {
        $calculator = app(StageCalculator::class);
        $this->assertSame('bercario', $calculator->stageFor('2026-04-01'));
        $this->assertSame('maternal_1', $calculator->stageFor('2025-03-31'));
        $this->assertSame('maternal_2', $calculator->stageFor('2024-03-31'));
        $this->assertSame('pre_1', $calculator->stageFor('2023-03-31'));
        $this->assertSame('pre_2', $calculator->stageFor('2022-03-31'));
        $this->assertNull($calculator->stageFor('2019-01-01'));
        $this->assertNull($calculator->stageFor('2027-04-01'));

        config()->set('waitlist.cutoff_date', '2027-04-30');
        $this->assertSame('pre_1', $calculator->stageFor('2023-04-15'));
        config()->set('waitlist.cutoff_date', '2027-03-31');

        $this->login('municipal_manager', []);
        $this->post($this->url(), $this->form(extra: ['confirm_stage' => null]))
            ->assertSessionHasErrors('confirm_stage');
        $this->assertSame(0, $this->inMunicipality(fn (): int => WaitlistRequest::query()->count()));
    }

    public function test_cadastro_gera_protocolo_imutavel_com_prioridade_e_auditoria_mascarada(): void
    {
        $this->login('school_secretary');
        $this->get($this->url().'/novo')->assertOk()->assertSee('Buscar CEP')
            ->assertSee('Data de corte')->assertSee('confirmo a etapa');
        $this->post($this->url(), $this->form(extra: [
            'preferences' => [self::ESCOLA_A1, self::ESCOLA_A2, ''],
            'priority_flags' => ['disability' => '1'],
            'priority_reasons' => ['disability' => 'Atendimento prioritário informado pela família.'],
        ]))->assertRedirect();

        $data = $this->inMunicipality(function (): array {
            $record = WaitlistRequest::query()->with('preferences')->sole();
            $audit = AuditLog::query()->where('action', 'waitlist.created')->sole();

            return [
                'id' => $record->id,
                'protocol' => $record->protocol,
                'status' => $record->status,
                'stage' => $record->stage,
                'phone' => $record->guardian_phone,
                'priority_count' => $record->priority_count,
                'schools' => $record->preferences->pluck('school_id')->all(),
                'audit' => json_encode($audit->after),
            ];
        });

        $this->assertMatchesRegularExpression('/\A[A-HJ-NP-Z2-9]{10}\z/D', $data['protocol']);
        $this->assertSame('aguardando', $data['status']);
        $this->assertSame('maternal_1', $data['stage']);
        $this->assertSame('11987654321', $data['phone']);
        $this->assertSame(1, $data['priority_count']);
        $this->assertSame([self::ESCOLA_A1, self::ESCOLA_A2], $data['schools']);
        $this->assertStringContainsString('[REDACTED]', $data['audit']);
        $this->assertStringNotContainsString('Atendimento prioritário', $data['audit']);
        $this->assertStringNotContainsString('11987654321', $data['audit']);
        $this->assertStringNotContainsString('123.456.789-09', $data['audit']);

        $this->get($this->url().'/'.$data['id'])->assertOk()
            ->assertSee('Atendimento prioritário informado pela família.')
            ->assertSee('123.456.789-09');
    }

    public function test_fila_ordenada_por_prioridade_depois_horario_e_posicao_nao_muda_com_busca(): void
    {
        $this->travelTo(Carbon::parse('2026-11-23 10:00:00'));
        $old = $this->requestFixture('Bruno Criança Fictícia', 'ABCDEFG234');
        $this->travelTo(Carbon::parse('2026-11-23 11:00:00'));
        $first = $this->requestFixture('Carla Criança Fictícia', 'ABCDEFG235', 1, [self::ESCOLA_A1, self::ESCOLA_A2]);
        $this->travelTo(Carbon::parse('2026-11-23 12:00:00'));
        $second = $this->requestFixture('Diana Criança Fictícia', 'ABCDEFG236', 1);
        $this->login('municipal_manager', []);

        $url = $this->url().'?escola='.self::ESCOLA_A1.'&etapa=maternal_1';
        $response = $this->get($url)->assertOk();
        $rows = collect($response->viewData('items')->items())->map(fn ($row): array => [
            'id' => $row->id,
            'position' => (int) $row->queue_position,
        ])->all();

        $this->assertSame([
            ['id' => $first, 'position' => 1],
            ['id' => $second, 'position' => 2],
            ['id' => $old, 'position' => 3],
        ], $rows);

        $filtered = $this->get($url.'&busca=Diana')->assertOk()->viewData('items')->items();
        $this->assertCount(1, $filtered);
        $this->assertSame(2, (int) $filtered[0]->queue_position);
        // Busca sem diferença de acento e de cedilha, como em todas as listas.
        $semAcento = $this->get($url.'&busca=diana+crianca+ficticia')->assertOk()->viewData('items')->items();
        $this->assertCount(1, $semAcento);
        $this->assertSame($second, $semAcento[0]->id);
        $this->get($url.'&busca=%25')->assertOk()->assertDontSee('Diana Criança Fictícia');

        // "Imprimir lista": a tela traz o botão, e a versão de impressão traz a lista inteira da busca.
        $this->get($url)->assertOk()->assertSee('data-imprimir-completa', false)->assertSee('Imprimir lista')
            ->assertSee('data-pesquisa-viva', false)->assertDontSee('data-imprimir-ao-abrir', false);
        $impressao = $this->get($url.'&busca=diana&imprimir=1')->assertOk()->assertSee('data-imprimir-ao-abrir', false);
        $this->assertSame(1000, $impressao->viewData('items')->perPage());
        $this->assertCount(1, $impressao->viewData('items')->items());
        $impressao->assertSee('Total: 1 pedido.')->assertSee('Busca: “diana”', false)->assertSee('Situação: Aguardando e convocados', false);
        $this->get($this->url().'?escola='.self::ESCOLA_A2)->assertOk()->assertSee('Carla Criança Fictícia')
            ->assertDontSee('Bruno Criança Fictícia');

        // Filtros por critério (só os não sigilosos) e por tempo de espera.
        $porCriterio = $this->get($url.'&criterio=sibling')->assertOk()->viewData('items')->items();
        $this->assertSame([$first, $second], array_column($porCriterio, 'id'));
        $this->get($url.'&criterio=protective')->assertSessionHasErrors('criterio');
        $this->travelTo(Carbon::parse('2027-01-22 09:00:00'));
        $this->login('municipal_manager', []);
        $this->assertCount(3, $this->get($url.'&espera=30')->assertOk()->viewData('items')->items());
        $this->assertCount(0, $this->get($url.'&espera=90')->assertOk()->viewData('items')->items());
        $this->get($url)->assertOk()->assertSee('60 dias');
    }

    public function test_pedido_com_mais_de_quatro_criterios_incluindo_cadunico_e_monoparental(): void
    {
        $this->login('school_secretary');
        $this->get($this->url().'/novo')->assertOk()->assertSee('Família no CadÚnico')->assertSee('Lei 14.851/2024');
        $codigos = ['sibling', 'disability', 'vulnerability', 'cadunico', 'monoparental'];
        $this->post($this->url(), $this->form(extra: [
            'priority_flags' => array_fill_keys($codigos, '1'),
            'priority_reasons' => array_fill_keys($codigos, 'Critério fictício informado pela família.'),
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $this->inMunicipality(fn () => $this->assertSame(5, WaitlistRequest::query()->sole()->priority_count));
    }

    public function test_lista_para_publicacao_mostra_ordem_protocolo_e_responsavel_sem_nome_da_crianca(): void
    {
        $this->travelTo(Carbon::parse('2026-11-23 10:00:00'));
        $this->requestFixture('Bruno Criança Fictícia', 'ABCDEFG234');
        $this->travelTo(Carbon::parse('2026-11-23 11:00:00'));
        $this->requestFixture('Carla Criança Fictícia', 'ABCDEFG235', 1);
        $this->login('municipal_manager', []);

        $this->get($this->url())->assertOk()->assertSee('Lista para publicação');
        $response = $this->get($this->url().'/publicacao?ano=2027')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertViewIs('waitlist.publication')
            // LDB art. 5º, § 1º, IV e Lei 14.851/2024, art. 3º, § 2º: ordem, protocolo e responsável.
            ->assertSeeInOrder(['ABCDEFG235', 'ABCDEFG234'])
            ->assertSee('Responsável Fictício')
            ->assertSee('Lei 14.851/2024')
            ->assertSee('Irmão matriculado na escola')
            // Nome da criança nunca aparece; critério sigiloso fica fora da legenda.
            ->assertDontSee('Bruno Criança Fictícia')->assertDontSee('Carla Criança Fictícia')
            ->assertDontSee('Medida protetiva')->assertDontSee('Mãe em situação de violência');
        $this->assertStringContainsString('1º', $response->getContent());
        $this->inMunicipality(fn () => $this->assertSame(1, AuditLog::query()->where('action', 'waitlist.publication.viewed')->count()));

        $this->login('teacher');
        $this->get($this->url().'/publicacao')->assertForbidden();
    }

    public function test_lista_publica_na_internet_so_quando_ligada_com_vagas_turno_e_sem_dados_da_crianca(): void
    {
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $this->travelTo(Carbon::parse('2026-11-23 10:00:00'));
        $this->requestFixture('Bruno Criança Fictícia', 'ABCDEFG234');
        $this->requestFixture('Carla Criança Fictícia', 'ABCDEFG235', 1);

        // Desligada por padrão: ninguém de fora vê a fila.
        $this->get('/lista-de-espera-publica')->assertNotFound();

        $this->login('school_director', [self::ESCOLA_A1]);
        $this->post($this->url().'/publicacao/internet', ['publicar' => '1', 'responsavel' => '1'])->assertForbidden();

        $this->login('municipal_manager', []);
        $this->get($this->url())->assertOk()->assertSee('Publicação na internet')->assertDontSee('target="_blank"', false);
        $this->post($this->url().'/publicacao/internet', ['publicar' => '1', 'responsavel' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->inMunicipality(fn () => $this->assertSame(1, AuditLog::query()->where('action', 'waitlist.publication.settings')->count()));
        $this->get($this->url())->assertOk()->assertSee('/lista-de-espera-publica');

        auth()->logout();
        $response = $this->get('/lista-de-espera-publica?ano=2027')->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSeeInOrder(['ABCDEFG235', 'ABCDEFG234'])
            ->assertSee('Responsável Fictício')->assertSee('Manhã')
            ->assertSee('Vagas totais da unidade em 2027')
            ->assertSee('Irmão matriculado na escola')
            ->assertDontSee('Bruno Criança Fictícia')->assertDontSee('Carla Criança Fictícia')
            ->assertDontSee('01/10/2024')->assertDontSee('Medida protetiva')->assertDontSee('Irmão na unidade fictícia.');
        $this->assertStringNotContainsString('Bairro Teste', $response->getContent());

        // Município que prefere só o protocolo (Lei 2.937/2019 de Santa Isabel).
        $this->login('municipal_manager', []);
        $this->post($this->url().'/publicacao/internet', ['publicar' => '1', 'responsavel' => '0'])->assertRedirect()->assertSessionHasNoErrors();
        auth()->logout();
        $this->get('/lista-de-espera-publica?ano=2027')->assertOk()->assertSee('ABCDEFG234')->assertDontSee('Responsável Fictício')->assertDontSee('Responsável legal');

        $this->login('municipal_manager', []);
        $this->get($this->url().'/publicacao?ano=2027')->assertOk()->assertDontSee('Responsável Fictício')->assertSee('Vagas totais da unidade');
        $this->get($this->url().'/relatorios?ano=2027')->assertOk()->assertSee('Quem espera vaga, por bairro')->assertSee('Bairro Teste')
            ->assertSee('Quem espera vaga, por idade')->assertSee('2 anos');
        $this->post($this->url().'/publicacao/internet', ['publicar' => '0', 'responsavel' => '1'])->assertRedirect();
        auth()->logout();
        $this->get('/lista-de-espera-publica')->assertNotFound();
    }

    public function test_duplicidade_por_nome_nascimento_ou_cpf_pede_confirmacao(): void
    {
        $this->login('municipal_manager', []);
        $this->post($this->url(), $this->form())->assertRedirect();
        $this->post($this->url(), $this->form(extra: ['cpf' => null]))
            ->assertSessionHasErrors('child_name')->assertSessionHas('waitlist_duplicate_warning');
        $this->post($this->url(), $this->form(name: 'Outra Criança Fictícia'))
            ->assertSessionHasErrors('child_name')->assertSessionHas('waitlist_duplicate_warning');
        $this->assertSame(1, $this->inMunicipality(fn (): int => WaitlistRequest::query()->count()));
        $this->post($this->url(), $this->form(name: 'Outra Criança Fictícia', extra: ['confirm_duplicate' => '1']))
            ->assertRedirect();
        $this->assertSame(2, $this->inMunicipality(fn (): int => WaitlistRequest::query()->count()));
    }

    public function test_professor_e_outra_escola_nao_acessam_justificativas(): void
    {
        $id = $this->requestFixture('Criança Privada Fictícia', 'ABCDEFG237', 1);
        $this->login('teacher');
        $this->get($this->url())->assertForbidden();
        $this->get($this->url().'/novo')->assertForbidden();
        $this->get($this->url().'/'.$id)->assertForbidden();

        $this->login('school_secretary', [self::ESCOLA_A2]);
        $this->get($this->url())->assertOk()->assertDontSee('Criança Privada Fictícia');
        $this->get($this->url().'/'.$id)->assertNotFound();
        $this->post($this->url(), $this->form())->assertForbidden();

        $this->login('school_director', [self::ESCOLA_A1]);
        $this->get($this->url().'/'.$id)->assertOk()->assertSee('Irmão na unidade fictícia.');
        $this->get($this->url().'/novo')->assertForbidden();
        $this->post($this->url().'/'.$id.'/situacao', ['status' => 'convocado', 'reason' => 'Encaminhamento fictício'])
            ->assertForbidden();
    }

    public function test_segundo_fator_recente_motivo_e_exclusao_logica_auditada(): void
    {
        $id = $this->requestFixture('Criança de Teste Fictícia', 'ABCDEFG238');
        $this->login('school_secretary');
        $url = $this->url().'/'.$id.'/situacao';
        $this->post($url, ['status' => 'convocado', 'reason' => ''])->assertSessionHasErrors('reason');
        $this->post($url, ['status' => 'convocado', 'reason' => 'Convocação manual de teste.'])
            ->assertSessionHasErrors(['escola_convocada', 'prazo', 'canal']);
        $this->post($url, ['status' => 'convocado', 'reason' => 'Convocação manual de teste.',
            'escola_convocada' => self::ESCOLA_A1, 'prazo' => today()->addDays(5)->toDateString(), 'canal' => 'telefone'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->travelTo(now()->addMinutes(20));
        $this->post($url, ['status' => 'atendido', 'reason' => 'Conclusão fictícia registrada.'])
            ->assertRedirect(route('two-factor.challenge'));
        $this->assertSame('convocado', $this->inMunicipality(fn (): string => WaitlistRequest::query()->findOrFail($id)->status));

        $this->actingAs(auth()->user())->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
        $this->post($this->url().'/'.$id.'/arquivar', ['reason' => 'Pedido duplicado confirmado em teste.'])->assertRedirect();

        $data = $this->inMunicipality(function () use ($id): array {
            $record = WaitlistRequest::withTrashed()->findOrFail($id);
            $audits = AuditLog::query()->whereIn('action', ['waitlist.status.changed', 'waitlist.archived'])
                ->orderBy('occurred_at')->get();

            return [
                'trashed' => $record->trashed(),
                'count' => $audits->count(),
                'snapshots' => $audits->pluck('after')->all(),
                'history_count' => DB::connection('tenant')->table('waitlist_status_changes')
                    ->where('waitlist_request_id', $id)->count(),
            ];
        });

        $this->assertTrue($data['trashed']);
        $this->assertSame(2, $data['count']);
        $this->assertSame(1, $data['history_count']);
        $this->assertStringContainsString('[REDACTED]', json_encode($data['snapshots']));
        $this->assertStringNotContainsString('Pedido duplicado confirmado', json_encode($data['snapshots']));
        $this->get($this->url().'/'.$id)->assertNotFound();
    }

    public function test_convocacao_com_prazo_desistencia_com_motivo_e_alerta_da_pre_escola(): void
    {
        $this->travelTo(Carbon::parse('2026-11-23 10:00:00'));
        $id = $this->requestFixture('Elisa Criança Fictícia', 'ABCDEFG240');
        $this->login('school_secretary');
        $url = $this->url().'/'.$id.'/situacao';

        // A escola da convocação precisa ser uma das escolas do pedido.
        $this->post($url, ['status' => 'convocado', 'reason' => 'Vaga aberta na turma fictícia.',
            'escola_convocada' => self::ESCOLA_A2, 'prazo' => '2026-11-28', 'canal' => 'telefone'])->assertSessionHasErrors('escola_convocada');
        $this->post($url, ['status' => 'convocado', 'reason' => 'Vaga aberta na turma fictícia.',
            'escola_convocada' => self::ESCOLA_A1, 'prazo' => '2026-11-28', 'canal' => 'whatsapp'])->assertSessionHasNoErrors();
        $this->get($this->url().'/'.$id)->assertOk()->assertSee('Convocação')->assertSee('28/11/2026')
            ->assertSee('Aviso por whatsapp, prazo até 28/11/2026');
        $this->get($this->url())->assertOk()->assertSee('Prazo até 28/11/2026');

        // Prazo vencido aparece em destaque.
        $this->travelTo(Carbon::parse('2026-11-30 09:00:00'));
        $this->login('school_secretary');
        $this->get($this->url().'/'.$id)->assertOk()->assertSee('venceu em 28/11/2026');
        $this->get($this->url())->assertOk()->assertSee('Prazo venceu 28/11/2026');

        // Desistência exige o motivo padronizado.
        $this->post($url, ['status' => 'desistiu', 'reason' => 'Família não compareceu no prazo.'])->assertSessionHasErrors('motivo_codigo');
        $this->post($url, ['status' => 'desistiu', 'reason' => 'Família não compareceu no prazo.', 'motivo_codigo' => 'nao_compareceu'])
            ->assertSessionHasNoErrors();
        $this->inMunicipality(function () use ($id): void {
            $this->assertSame('nao_compareceu', DB::connection('tenant')->table('waitlist_status_changes')
                ->where('waitlist_request_id', $id)->orderByDesc('changed_at')->value('reason_code'));
            $this->assertSame('desistiu', WaitlistRequest::query()->findOrFail($id)->status);
        });
        $this->get($this->url().'/'.$id)->assertOk()->assertSee('Não compareceu no prazo da convocação');

        // Pré-escola esperando vaga gera alerta na lista.
        $this->get($this->url().'?ano=2027')->assertOk()->assertDontSee('crianças de pré-escola');
        $pre = $this->requestFixture('Fabio Criança Fictícia', 'ABCDEFG241');
        $this->inMunicipality(fn () => DB::connection('tenant')->statement('ALTER TABLE waitlist_requests DISABLE TRIGGER waitlist_registration_immutable'));
        $this->inMunicipality(fn () => DB::connection('tenant')->table('waitlist_requests')->where('id', $pre)->update(['stage' => 'pre_1']));
        $this->inMunicipality(fn () => DB::connection('tenant')->statement('ALTER TABLE waitlist_requests ENABLE TRIGGER waitlist_registration_immutable'));
        $this->get($this->url().'?ano=2027')->assertOk()->assertSee('1 criança de pré-escola aguarda vaga em 2027');
    }

    public function test_relatorios_agregados_sem_nomes_com_filtros_e_impressao(): void
    {
        $this->travelTo(Carbon::parse('2026-08-01 10:00:00'));
        $a = $this->requestFixture('Gabi Criança Fictícia', 'ABCDEFG250');
        $this->travelTo(Carbon::parse('2026-11-20 10:00:00'));
        $b = $this->requestFixture('Hugo Criança Fictícia', 'ABCDEFG251', 1, [self::ESCOLA_A1, self::ESCOLA_A2]);
        $this->login('school_secretary');
        $this->post($this->url().'/'.$b.'/situacao', ['status' => 'desistiu', 'reason' => 'Família mudou de cidade.', 'motivo_codigo' => 'mudou_cidade'])
            ->assertSessionHasNoErrors();
        $this->login('municipal_manager', []);

        $this->get($this->url())->assertOk()->assertSee('/lista-de-espera/relatorios', false);
        $r = $this->get($this->url().'/relatorios?ano=2027')->assertOk()->assertViewIs('waitlist.reports')
            ->assertSee('Demanda por escola e etapa')->assertSee('Mudou de cidade')
            ->assertSee('Levantamento anual da demanda por creche')
            ->assertDontSee('Gabi Criança Fictícia')->assertDontSee('Responsável Fictício')->assertDontSee('ABCDEFG250');
        // Cada pedido conta uma vez (pela 1ª opção): 2 pedidos, 1 aguardando e 1 desistência.
        $demanda = $r->viewData('demanda');
        $this->assertSame(2, (int) $demanda->sum('total'));
        $this->assertSame(1, (int) $demanda->sum('aguardando'));
        $this->assertSame(1, (int) $demanda->sum('desistiu'));
        $this->assertSame(111, (int) $r->viewData('espera')['maternal_1']->maior);
        $this->assertSame(1, (int) $r->viewData('espera')['maternal_1']->acima_90);

        // AU-010: convocação anterior ao registro de prazo aparece em categoria própria.
        app(TenantContext::class)->runFor($this->municipioA, fn () => WaitlistRequest::query()->findOrFail($a)
            ->forceFill(['status' => 'convocado'])->save());
        $this->get($this->url().'/relatorios?ano=2027')->assertOk()->assertSee('1 sem prazo registrado')
            ->assertSee('Confira esses pedidos na lista de espera');
        $this->get($this->url().'/relatorios?ano=2027&escola='.self::ESCOLA_A2)->assertOk()->assertViewHas('demanda', fn ($d) => $d->isEmpty());
        $this->get($this->url().'/relatorios?ano=2027&imprimir=1')->assertOk()->assertSee('data-documento-padrao', false)
            ->assertSee('Ano de ingresso');
        $this->login('teacher');
        $this->get($this->url().'/relatorios')->assertForbidden();
    }
}
