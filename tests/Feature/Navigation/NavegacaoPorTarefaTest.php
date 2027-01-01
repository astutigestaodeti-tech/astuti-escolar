<?php

namespace Tests\Feature\Navigation;

use App\Models\Platform\Membership;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\CardapioVersionadoTelasFixtures;
use Tests\Support\ConfirmacaoPnaeFixtures;
use Tests\Support\EpisodiosBuscaAtivaTelasFixtures;
use Tests\Support\ExecucaoRefeicoesTelasFixtures;
use Tests\Support\PlanoPedagogicoTelasFixtures;
use Tests\Support\SessoesAeeTelasFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class NavegacaoPorTarefaTest extends TwoMunicipalityTestCase
{
    use CardapioVersionadoTelasFixtures;
    use ConfirmacaoPnaeFixtures;
    use EpisodiosBuscaAtivaTelasFixtures;
    use ExecucaoRefeicoesTelasFixtures;
    use PlanoPedagogicoTelasFixtures;
    use SessoesAeeTelasFixtures;

    private function url(string $name, ?string $school = null): string
    {
        return route($name, $school === null ? ['municipio' => 'municipio-a'] : ['municipio' => 'municipio-a', 'escola' => $school]);
    }

    private function contadores(?string $school = null): TestResponse
    {
        return $this->getJson($this->url($school === null ? 'navigation.counts' : 'school.navigation.counts', $school));
    }

    private function conferirContadores(?string $school, array $expected): void
    {
        $response = $this->contadores($school)->assertOk()->assertExactJson($expected)
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        if ($expected === []) {
            $this->assertSame('{}', $response->getContent());
        }
    }

    private function rotas(TestResponse $response, bool $search = true): array
    {
        $attribute = $search ? 'data-nav-search-route' : 'data-nav-route';
        preg_match_all('/'.$attribute.'="([^"]+)"/', $response->getContent(), $matches);

        return array_values(array_unique($matches[1]));
    }

    private function conferir(TestResponse $response, array $permitidas, array $proibidas): void
    {
        $response->assertOk();
        $busca = $this->rotas($response);
        $menu = $this->rotas($response, false);
        foreach ($permitidas as $route) {
            $this->assertContains($route, $busca, 'Busca: '.$route);
        }
        foreach ($proibidas as $route) {
            $this->assertNotContains($route, $busca, 'Busca: '.$route);
            $this->assertNotContains($route, $menu, 'Menu: '.$route);
        }
        $this->assertSame([], array_diff($menu, $busca));
    }

    public function test_contextos_e_perfis_usam_o_mesmo_catalogo_sem_ampliar_acesso(): void
    {
        $manager = $this->contaConfirmacao('municipal_manager');
        $director = $this->contaConfirmacao('school_director', [self::ESCOLA_A1]);
        $secretary = $this->contaConfirmacao('school_secretary', [self::ESCOLA_A1]);
        $coordinator = $this->contaConfirmacao('school_coordinator', [self::ESCOLA_A1]);
        $teacher = $this->contaConfirmacao('teacher', [self::ESCOLA_A1]);
        $kitchen = $this->contaConfirmacao(Membership::SCHOOL_KITCHEN, [self::ESCOLA_A1]);
        $rt = $this->contaConfirmacao();
        $qt = $this->contaConfirmacao();
        $team = $this->contaConfirmacao('psicologo');
        try {
            $this->prepararCardapio($rt, $qt, [self::ESCOLA_A1]);
            $this->entrarConfirmacao($manager);
            $rede = $this->get($this->url('schools.index'));
            $this->conferir($rede, ['network.panel.index', 'census.readiness.index', 'meals.nutritionists.index', 'school.enrollments.index'], ['meals.confirmation.index', 'team.index', 'school.active-search.episodes.index']);
            $rede->assertSee('Escolher escola primeiro')->assertSee('data-nav-toggle', false)
                ->assertSee('data-nav-direct="Início"', false)->assertSee('data-nav-direct="Escolas"', false)
                ->assertDontSee('data-nav-school-switch', false)
                // Recursos de acessibilidade no cabeçalho (padrão do Astuti Primeira Infância).
                ->assertSee('aria-controls="painel-acessibilidade"', false)->assertSee('data-acessibilidade-fonte="maior"', false)
                ->assertSee('data-acessibilidade-opcao="contraste"', false)->assertSee('js/acessibilidade.js', false);
            $this->assertNotContains('school.enrollments.index', $this->rotas($rede, false));
            $this->conferir($this->get($this->url('schools.show', self::ESCOLA_A1)), ['school.students.index', 'school.census.school.edit', 'school.aee.daily'], ['school.active-search.episodes.index', 'school.meals.execution.index']);
            $this->entrarConfirmacao($director);
            $direcao = $this->get($this->url('schools.show', self::ESCOLA_A1));
            $this->conferir($direcao, ['school.active-search.episodes.index', 'school.meals.execution.index', 'school.aee.daily', 'school.enrollments.corrections.index'], ['meals.confirmation.index', 'meals.catalog.index', 'network.panel.index']);
            $this->assertContains('school.active-search.episodes.index', $this->rotas($direcao, false));
            $direcao->assertSee('data-nav-school-switch', false)->assertSee('Trocar de escola')
                ->assertSee('data-nav-synonyms="transferência transferências encerrar remanejar"', false);
            $this->assertContains('schools.index', $this->rotas($direcao, false));
            $this->assertContains('schools.index', $this->rotas($direcao));
            preg_match('/<div class="nav-contexto">.*?<\/div>/s', $direcao->getContent(), $contexto);
            $this->assertNotEmpty($contexto);
            $this->assertStringContainsString('Unidade A', $contexto[0]);
            $this->assertStringContainsString('href="'.$this->url('schools.index').'"', $contexto[0]);
            $this->assertSame(1, substr_count($direcao->getContent(), 'data-nav-route="schools.index"'));
            $this->get($this->url('schools.show', self::ESCOLA_A2))->assertForbidden();
            $this->entrarConfirmacao($secretary);
            $this->conferir($this->get($this->url('schools.show', self::ESCOLA_A1)), ['school.active-search.episodes.index', 'school.students.create', 'school.aee.daily'], ['school.meals.execution.index', 'school.enrollments.corrections.index', 'meals.catalog.index']);
            $this->entrarConfirmacao($coordinator);
            $this->conferir($this->get($this->url('school.attendance-conference.index', self::ESCOLA_A1)), ['school.attendance-conference.index', 'school.active-search.index'], ['school.students.create', 'school.aee.daily', 'school.active-search.episodes.index']);
            $this->get($this->url('school.attendance-conference.index', self::ESCOLA_A2))->assertForbidden();
            $this->entrarConfirmacao($teacher);
            $professor = $this->get($this->url('diary.home'));
            $this->conferir($professor, ['diary.home', 'diary.devices.index'], ['school.students.create', 'school.aee.daily', 'school.active-search.episodes.index', 'meals.confirmation.index']);
            $this->assertLessThanOrEqual(5, count($this->rotas($professor, false)));
            $this->entrarConfirmacao($kitchen);
            $this->conferir($this->get($this->url('school.meals.operational', self::ESCOLA_A1)), ['school.meals.operational', 'school.meals.versioned.index', 'school.meals.execution.index'], ['school.students.index', 'school.meals.orientations.index', 'meals.confirmation.index']);
            $this->get($this->url('school.meals.operational', self::ESCOLA_A1))
                ->assertOk()->assertSee('data-nav-route="meals.operational.units"', false)->assertSee('data-nav-school-switch', false)
                ->assertDontSee('data-nav-route="schools.index"', false);
            $this->get($this->url('school.meals.operational', self::ESCOLA_A2))->assertForbidden();
            $this->entrarConfirmacao($rt);
            $this->conferir($this->get($this->url('meals.nutritionist.index')), ['meals.catalog.index', 'meals.confirmation.index', 'meals.execution.index'], ['schools.index', 'school.students.index', 'meals.nutritionists.index']);
            $this->entrarConfirmacao($qt);
            $this->conferir($this->get($this->url('meals.nutritionist.index')), ['meals.confirmation.index', 'meals.execution.index'], ['meals.catalog.index', 'schools.index', 'school.students.index']);
            $this->entrarConfirmacao($team);
            $equipe = $this->get($this->url('team.index'));
            $this->conferir($equipe, ['team.index', 'two-factor.settings'], ['schools.index', 'network.panel.index', 'meals.catalog.index']);
            $this->assertLessThanOrEqual(3, count($this->rotas($equipe, false)));
        } finally {
            $this->limparCardapio();
        }
    }

    public function test_prazos_e_sessoes_agregados_no_escopo(): void
    {
        $director = $this->contaConfirmacao('school_director', [self::ESCOLA_A1]);
        $other = $this->contaConfirmacao('school_director', [self::ESCOLA_A2]);
        $teacher = $this->contaConfirmacao('teacher', [self::ESCOLA_A1]);
        try {
            [$fixture, , $teachers] = $this->prepararAee();
            $this->entrarConfirmacao($director);
            $this->abrirEpisodio($fixture, $director);
            $offer = $this->ofertaAee($fixture, $teachers[0]);
            $this->avancarEpisodio($director, '2027-03-08');
            $url = $this->url('schools.show', self::ESCOLA_A1);
            $response = $this->get($url)->assertOk()
                ->assertSee('data-nav-count-slot="episodios"', false)
                ->assertSee('data-nav-count-slot="aee"', false)
                ->assertDontSee('aria-label="2 pendências"', false);
            $this->conferirContadores(self::ESCOLA_A1, ['episodios' => 1, 'aee' => 1]);
            $this->contadores(self::ESCOLA_A2)->assertForbidden();
            preg_match('/<dialog\b.*?<\/dialog>/s', $response->getContent(), $dialog);
            $this->assertNotEmpty($dialog);
            $this->assertStringNotContainsString($fixture['student'], $dialog[0]);
            $this->assertStringNotContainsString($fixture['entry'], $dialog[0]);
            $this->post($this->urlAee($fixture).'/sessao', $this->dadosSessaoAee($offer, ['dia' => '2027-03-08']))->assertStatus(303)->assertSessionHasNoErrors();
            $this->conferirContadores(self::ESCOLA_A1, ['episodios' => 1]);
            $this->entrarConfirmacao($teacher);
            $this->conferirContadores(self::ESCOLA_A1, []);
            $this->get($url)->assertOk()->assertDontSee('data-nav-count-slot="episodios"', false)
                ->assertDontSee('data-nav-count-slot="aee"', false);
            $this->entrarConfirmacao($other);
            $this->conferirContadores(self::ESCOLA_A2, []);
            $this->contadores(self::ESCOLA_A1)->assertForbidden();
        } finally {
            $this->tenantPei(function (Connection $db): void {
                $this->assertMatchesRegularExpression('/_test$/D', $db->getDatabaseName());
                $db->statement('TRUNCATE TABLE active_search_episode_events, aee_session_versions, aee_offer_versions');
            });
            $this->limparPei();
            $this->travelBack();
        }
    }

    public function test_refeicoes_sem_registro_por_unidade_e_autoridade_tecnica(): void
    {
        $rt = $this->contaConfirmacao();
        $qt = $this->contaConfirmacao();
        $director = $this->contaConfirmacao('school_director', [self::ESCOLA_A1]);
        try {
            [, $menu] = $this->prepararExecucaoTela($rt, $qt, [self::ESCOLA_A1]);
            $this->entrarConfirmacao($rt);
            $this->conferirContadores(null, ['refeicoes' => 2]);
            $this->entrarConfirmacao($qt);
            $this->conferirContadores(null, ['refeicoes' => 1]);
            $this->contadores(self::ESCOLA_A2)->assertForbidden();
            $this->entrarConfirmacao($director);
            $this->conferirContadores(self::ESCOLA_A1, ['refeicoes' => 1]);
            $this->conferirContadores(null, []);
            $this->post($this->urlExecucaoEscola(), $this->dadosExecucao($menu->id))->assertStatus(303)->assertSessionHasNoErrors();
            $this->conferirContadores(self::ESCOLA_A1, []);
            $this->entrarConfirmacao($rt);
            $this->conferirContadores(null, ['refeicoes' => 1]);
            $this->entrarConfirmacao($qt);
            $this->conferirContadores(null, []);
        } finally {
            $this->limparExecucaoTela();
        }
    }

    public function test_orientacoes_pendentes_sem_nomes_e_com_escopo_tecnico(): void
    {
        $manager = $this->contaConfirmacao('municipal_manager');
        $rt = $this->contaConfirmacao();
        $qt = $this->contaConfirmacao();
        try {
            $this->prepararFilaConfirmacao();
            $this->entrarConfirmacao($manager);
            $this->designarPelaTela($rt);
            $this->designarPelaTela($qt, 2, [self::ESCOLA_A1]);
            $this->entrarConfirmacao($rt);
            $this->conferirContadores(null, ['orientacoes' => 7]);
            $this->entrarConfirmacao($qt);
            $this->conferirContadores(null, ['orientacoes' => 5]);
        } finally {
            $this->limparFilaConfirmacao();
        }
    }

    public function test_renderizacao_sem_consulta_de_contadores_e_endpoint_em_uma_agregacao(): void
    {
        $rt = $this->contaConfirmacao();
        $director = $this->contaConfirmacao('school_director', [self::ESCOLA_A1]);
        try {
            $this->prepararExecucaoTela($rt);
            $this->entrarConfirmacao($director);
            $sql = [];
            DB::listen(function (QueryExecuted $event) use (&$sql): void {
                if ($event->connectionName === 'tenant') {
                    $sql[] = $event->sql;
                }
            });
            $counterQueries = fn (array $queries): array => array_values(array_filter($queries, fn (string $query): bool => preg_match(
                '/active_search_episode_events|aee_offer_versions|aee_session_versions|student_meal_orientations|pnae_menu_versions|pnae_meal_execution_versions/i', $query,
            ) === 1));

            $this->get($this->url('schools.show', self::ESCOLA_A1))->assertOk()
                ->assertSee('data-nav-count-url=', false)->assertSee('data-nav-count-slot="refeicoes"', false);
            $this->assertSame([], $counterQueries($sql), implode("\n", $sql));

            $sql = [];
            $this->conferirContadores(self::ESCOLA_A1, ['refeicoes' => 1]);
            $aggregate = $counterQueries($sql);
            $this->assertCount(1, $aggregate, implode("\n", $sql));
            $this->assertStringContainsString('active_search_episode_events', $aggregate[0]);
            $this->assertStringContainsString('aee_offer_versions', $aggregate[0]);
            $this->assertStringContainsString('pnae_meal_execution_versions', $aggregate[0]);
            // Inclui as consultas de contexto/escopo no tenant, não só a agregação.
            $this->assertLessThanOrEqual(6, count($sql), implode("\n", $sql));

            $this->entrarConfirmacao($director, 901);
            $sql = [];
            $this->conferirContadores(self::ESCOLA_A1, []);
            $this->assertSame([], $counterQueries($sql));
        } finally {
            $this->limparExecucaoTela();
        }
    }
}
