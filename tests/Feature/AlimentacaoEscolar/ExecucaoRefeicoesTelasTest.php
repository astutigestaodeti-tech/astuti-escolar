<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\AlimentacaoEscolar\CardapioVersionadoService as Cardapio;
use App\AlimentacaoEscolar\ExecucaoRefeicoesService as Execucao;
use App\Http\Middleware\RequireConfirmedTwoFactor;
use App\Models\Platform\Membership;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\CardapioVersionadoTelasFixtures;
use Tests\Support\ConfirmacaoPnaeFixtures;
use Tests\Support\ExecucaoRefeicoesTelasFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class ExecucaoRefeicoesTelasTest extends TwoMunicipalityTestCase
{
    use CardapioVersionadoTelasFixtures;
    use ConfirmacaoPnaeFixtures;
    use ExecucaoRefeicoesTelasFixtures;

    public function test_registro_e_revisao_humanos_na_escola_com_confirmacao_tecnica_independente(): void
    {
        $rt = $this->contaConfirmacao();
        $director = $this->contaConfirmacao('school_director', [self::ESCOLA_A1]);
        $kitchen = $this->contaConfirmacao(Membership::SCHOOL_KITCHEN, [self::ESCOLA_A1]);
        $url = $this->urlExecucaoEscola();
        try {
            [, $menu, $recipe] = $this->prepararExecucaoTela($rt);
            $this->entrarCardapio($director);
            $response = $this->get($url)->assertOk()->assertSee('Não registrado')->assertSee('Preparação fictícia')
                ->assertSee('Ainda não há matrículas para contar os alunos esperados.')->assertDontSee('Alunos esperados:')
                ->assertSee('A cozinha ainda não confirmou o que foi servido.');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $response->assertHeader('Referrer-Policy', 'no-referrer');
            $payload = $this->dadosExecucao($menu->id);
            $response = $this->post($url, $payload)->assertStatus(303)->assertSessionHasNoErrors()
                ->assertRedirect($url.'?ano=2027&data=2027-03-01&categoria=3');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $first = $this->ultimaExecucao();
            $this->assertSame('planned', $first->status);
            $this->assertNull($first->served_portions);
            $this->followingRedirects()->post($url, $payload)->assertOk()
                ->assertSee('A revisão está desatualizada ou o motivo é inválido.')->assertDontSee('revisao_desatualizada_ou_invalida');

            $this->entrarCardapio($kitchen);
            $revision = [...$payload, 'anterior' => $first->id, 'motivo_revisao' => 2, 'estado' => 'produced', 'produzido' => 30];
            $this->followingRedirects()->post($url.'/revisar', $revision)->assertOk()->assertSee('Revisão registrada.')
                ->assertSee('Almoço - Produzido')->assertSee('Histórico imutável (2)');
            $second = $this->ultimaExecucao();
            $this->assertSame($first->id, $second->previous_version_id);
            $this->followingRedirects()->post($url.'/revisar', $revision)->assertOk()->assertSee('A revisão está desatualizada');
            $invalid = [...$revision, 'anterior' => $second->id, 'estado' => 'served', 'servido' => 26, 'sobras' => 4, 'versao_servida' => Str::uuid()->toString()];
            $this->followingRedirects()->post($url.'/revisar', $invalid)->assertOk()
                ->assertSee('A versão servida não corresponde à confirmação técnica desta refeição.');

            $this->travel(31)->seconds();
            $this->entrarCardapio($rt);
            $this->post($this->urlCardapioEscola().'/confirmar', ['versao' => $menu->id, 'dia' => '2027-03-01', 'refeicao' => 2, 'fichas' => [$recipe->id], 'confirmacao' => '1'])
                ->assertStatus(303)->assertSessionHasNoErrors();
            $technical = $this->tenantCardapio(fn (Connection $db) => $db->table(Cardapio::SERVED)->where('school_id', self::ESCOLA_A1)->sole()->id);
            $this->travel(31)->seconds();
            $this->entrarCardapio($kitchen);
            $this->get($url)->assertOk()->assertSee('A confirmação diz o que foi servido, mas não registra as quantidades de porções.');
            $served = [...$invalid, 'versao_servida' => $technical];
            $this->followingRedirects()->post($url.'/revisar', [...$served, 'sobras' => 5])->assertOk()
                ->assertSee('Confira a situação, as porções e o motivo: os valores são incompatíveis.');
            $this->followingRedirects()->post($url.'/revisar', $served)->assertOk()->assertSee('Almoço - Servido')->assertSee('Histórico imutável (3)');
            $head = $this->ultimaExecucao();
            $this->assertSame($technical, $head->served_version_id);
            $this->assertSame(26, (int) $head->served_portions);
            $this->assertSame(4, (int) $head->leftover_portions);
            $this->get($url.'?ano=2027&data=2027-03-01&categoria=3&imprimir=1')->assertOk()
                ->assertSee('Prévia A4 do registro do dia.')->assertSee('Almoço - Servido')->assertSee('data-action="print-document"', false)->assertSee('class="doc-timbre"', false)
                ->assertDontSee('name="confirmacao"', false)->assertDontSee('Salvar revisão');
            $this->get($url.'?ano=2027&data=2027-03-04&categoria=3')->assertOk()->assertSee('Não registrado')->assertDontSee('Salvar registro');
            $this->tenantCardapio(function (Connection $db): void {
                $this->assertSame(3, $db->table(Execucao::TABLE)->count());
                $this->assertSame(1, $db->table(Cardapio::SERVED)->count());
                $this->assertSame(0, $db->table('students')->count());
            });
        } finally {
            $this->limparExecucaoTela();
        }
    }

    public function test_rede_soma_apenas_revisao_atual_preserva_ausencia_e_escopo_qt(): void
    {
        $rt = $this->contaConfirmacao();
        $qt = $this->contaConfirmacao();
        $infant = $this->contaConfirmacao();
        $kitchen = $this->contaConfirmacao(Membership::SCHOOL_KITCHEN, [self::ESCOLA_A1]);
        $url = $this->urlExecucaoEscola();
        $network = $this->urlExecucaoRede();
        try {
            // Escolas da QT só podem ser incluídas na criação da atribuição.
            [, $menu] = $this->prepararExecucaoTela($rt, $qt, [self::ESCOLA_A1]);
            $names = $this->tenantCardapio(function (Connection $db) use ($infant): array {
                $infantId = Str::uuid()->toString();
                $db->transaction(function () use ($db, $infant, $infantId): void {
                    $db->table(AtribuicaoNutricionistaService::TABLE)->insert([
                        'id' => $infantId, 'user_id' => $infant->id, 'assignment_type' => 3,
                        'crn_region' => 8, 'crn_number' => 'FICTICIO-INFANTIL', 'credential_number' => 'DOC-FICTICIO-INFANTIL',
                        'credential_valid_until' => '2027-12-31', 'designation_reference' => 'Designação fictícia',
                        'direct_individual_employment' => false, 'valid_from' => '2027-03-01', 'recorded_by' => $this->auditFixtureUser->id,
                    ]);
                    $db->table(AtribuicaoNutricionistaService::SCHOOLS)->insert(['assignment_id' => $infantId, 'school_id' => self::ESCOLA_A1]);
                });

                return $db->table('schools')->whereIn('id', [self::ESCOLA_A1, self::ESCOLA_A2])->pluck('name', 'id')->all();
            });
            $this->entrarCardapio($kitchen);
            $payload = $this->dadosExecucao($menu->id, ['estado' => 'zero', 'servido' => 0, 'motivo' => 1]);
            $this->followingRedirects()->post($url, [...$payload, 'motivo' => 5])->assertOk()->assertSee('os valores são incompatíveis.');
            $this->followingRedirects()->post($url, $payload)->assertOk()->assertSee('Almoço - Zero confirmado')->assertSee('Ausência de demanda');
            $first = $this->ultimaExecucao();
            $this->post($url.'/revisar', $this->dadosExecucao($menu->id, [
                'anterior' => $first->id, 'motivo_revisao' => 3, 'estado' => 'cancelled', 'previsto' => 24, 'motivo' => 5,
            ]))->assertStatus(303)->assertSessionHasNoErrors();
            $second = $this->ultimaExecucao();
            $this->assertNull($second->served_portions);
            $this->followingRedirects()->post($url.'/revisar', $this->dadosExecucao($menu->id, [
                'anterior' => $second->id, 'motivo_revisao' => 3, 'estado' => 'zero', 'previsto' => 23, 'servido' => 0, 'motivo' => 2,
            ]))->assertOk()->assertSee('Almoço - Zero confirmado');
            $this->get($network)->assertForbidden();

            $this->travel(31)->seconds();
            $this->entrarCardapio($rt);
            $response = $this->get($network)->assertOk()->assertSee('Totais em porções por escola')
                ->assertSee($names[self::ESCOLA_A1])->assertSee($names[self::ESCOLA_A2])
                ->assertSee('Zero confirmado: 1 | Canceladas: 0')->assertSee('Não registradas: 1')
                ->assertSee('Não informado')->assertDontSee('Registrar execução');
            $rows = $response->viewData('network')['linhas'];
            $firstRow = collect($rows)->firstWhere('escola', $names[self::ESCOLA_A1]);
            $secondRow = collect($rows)->firstWhere('escola', $names[self::ESCOLA_A2]);
            $this->assertSame(['total' => 23, 'informadas' => 1], $firstRow['planned_portions']);
            $this->assertSame(['total' => 0, 'informadas' => 1], $firstRow['served_portions']);
            $this->assertSame(['total' => null, 'informadas' => 0], $secondRow['served_portions']);
            $this->assertSame(0, $secondRow['registradas']);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->get($url)->assertForbidden();
            $this->post($url, $payload)->assertForbidden();
            $this->entrarCardapio($qt);
            $this->get($network)->assertOk()->assertSee($names[self::ESCOLA_A1])->assertDontSee($names[self::ESCOLA_A2]);
            $this->get($network.'?escola='.self::ESCOLA_A2)->assertForbidden();
            $this->get($network.'?escola='.self::ESCOLA_A1)->assertOk()->assertSee('Zero confirmado: 1 | Canceladas: 0');
            $this->get($url)->assertForbidden();
            $this->entrarCardapio($infant);
            $response = $this->get($network)->assertOk()->assertDontSee('Ensino fundamental - anos iniciais')->assertDontSee($names[self::ESCOLA_A2]);
            $row = $response->viewData('network')['linhas'][0];
            $this->assertSame([1, 2], $row['categorias']);
            $this->assertSame(0, $row['ofertas']);
            $this->assertSame(['total' => null, 'informadas' => 0], $row['planned_portions']);
            $this->tenantCardapio(fn (Connection $db) => $db->table(AtribuicaoNutricionistaService::TABLE)->where('user_id', $infant->id)->update(['valid_until' => '2027-03-01']));
            $this->get($network)->assertForbidden();
        } finally {
            $this->limparExecucaoTela();
        }
    }

    public function test_perfis_2fa_recente_rotas_e_formulario_sem_dados_na_sessao(): void
    {
        $rt = $this->contaConfirmacao();
        $director = $this->contaConfirmacao('school_director', [self::ESCOLA_A1]);
        $secretary = $this->contaConfirmacao('school_secretary', [self::ESCOLA_A1]);
        $manager = $this->contaConfirmacao('municipal_manager');
        $kitchen = $this->contaConfirmacao(Membership::SCHOOL_KITCHEN, [self::ESCOLA_A1]);
        $url = $this->urlExecucaoEscola();
        try {
            [, $menu] = $this->prepararExecucaoTela($rt);
            $payload = $this->dadosExecucao($menu->id);
            foreach ([$secretary, $manager] as $actor) {
                $this->entrarCardapio($actor);
                $this->get($url)->assertForbidden();
                $this->post($url, $payload)->assertForbidden();
                $this->get($this->urlExecucaoRede())->assertForbidden();
            }
            $this->entrarCardapio($director);
            $this->get($this->urlExecucaoEscola(self::ESCOLA_A2))->assertForbidden();
            $this->post($this->urlExecucaoEscola(self::ESCOLA_A2), $payload)->assertForbidden();
            $this->followingRedirects()->post($url, [...$payload, 'aluno' => 'Nome fictício indevido'])->assertOk()
                ->assertSee('Confira os campos e a confirmação.')->assertDontSee('Nome fictício indevido')->assertSessionMissing('_old_input');
            $this->entrarCardapio($kitchen);
            $this->get($this->urlExecucaoEscola(self::ESCOLA_A2))->assertForbidden();
            $this->post($this->urlExecucaoEscola(self::ESCOLA_A2).'/revisar', $payload)->assertForbidden();
            $this->travel(16)->minutes();
            $this->post($url, $payload)->assertRedirect(route('two-factor.challenge'))
                ->assertSessionHas('url.intended', $url)->assertSessionMissing('_old_input')->assertSessionMissing('astuti.two_factor.pending_input');
            $this->entrarCardapio($kitchen);
            $this->get($url)->assertOk()->assertSee('Não registrado');
            $this->tenantCardapio(fn (Connection $db) => $this->assertSame(0, $db->table(Execucao::TABLE)->count()));
            foreach (['meals.execution.index', 'school.meals.execution.index', 'school.meals.execution.store', 'school.meals.execution.revise'] as $name) {
                $this->assertContains(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS,
                    Route::getRoutes()->getByName($name)->gatherMiddleware());
            }
        } finally {
            $this->limparExecucaoTela();
        }
    }
}
