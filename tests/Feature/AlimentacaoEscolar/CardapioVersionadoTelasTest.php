<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\AlimentacaoEscolar\CardapioVersionadoService as Cardapio;
use App\Http\Middleware\RequireConfirmedTwoFactor;
use App\Models\Platform\Membership;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Route;
use Tests\Support\CardapioVersionadoTelasFixtures;
use Tests\Support\ConfirmacaoPnaeFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class CardapioVersionadoTelasTest extends TwoMunicipalityTestCase
{
    use CardapioVersionadoTelasFixtures;
    use ConfirmacaoPnaeFixtures;

    public function test_rt_edita_rascunhos_publica_e_preserva_semana_servida(): void
    {
        $rt = $this->contaConfirmacao();
        $qt = $this->contaConfirmacao();
        $director = $this->contaConfirmacao('school_director', [self::ESCOLA_A1]);
        $kitchen = $this->contaConfirmacao(Membership::SCHOOL_KITCHEN, [self::ESCOLA_A1]);
        try {
            $year = $this->prepararCardapio($rt, $qt);
            $url = $this->urlCardapio();
            $school = $this->urlCardapioEscola();
            $this->entrarCardapio($rt);
            $this->get($url)->assertOk()->assertSee('Nenhum gênero cadastrado.')->assertSee('Incluir gênero')->assertHeader('Referrer-Policy', 'no-referrer');
            $this->post($url.'/generos', ['nome' => 'Arroz fictício'])->assertStatus(303)->assertSessionHasNoErrors();
            $genre = $this->ultimoCardapio(Cardapio::GENRES)->id;
            $this->post($url.'/fichas', $this->dadosFicha($genre, 'Ficha inicial fictícia'))->assertStatus(303)->assertSessionHasNoErrors();
            $draft = $this->ultimoCardapio(Cardapio::RECIPES);
            $this->get($url.'/fichas/'.$draft->series_id)->assertOk()->assertSee('Editar rascunho')->assertSee('35.125');
            $this->post($url.'/fichas', $this->dadosFicha($genre, 'Arroz publicado fictício', $draft->id))->assertStatus(303)->assertSessionHasNoErrors();
            $next = $this->ultimoCardapio(Cardapio::RECIPES, $draft->series_id);
            $this->post($url.'/fichas/publicar', ['rascunho' => $draft->id, 'confirmacao' => '1'])->assertStatus(303)
                ->assertSessionHasErrors(['cardapio_versionado' => 'Existe versão mais recente. Refaça a consulta.']);
            // A mensagem aparece na página de destino do PRG (seguir o redirecionamento).
            $this->followingRedirects()->post($url.'/fichas/publicar', ['rascunho' => $draft->id, 'confirmacao' => '1'])
                ->assertOk()->assertSee('Existe versão mais recente.');
            $this->post($url.'/fichas/publicar', ['rascunho' => $next->id, 'confirmacao' => '1'])->assertStatus(303)->assertSessionHasNoErrors();
            $recipe = $this->ultimoCardapio(Cardapio::RECIPES, $draft->series_id);
            $this->get($url.'/fichas/'.$draft->series_id)->assertOk()->assertSee('Histórico imutável')->assertSee('Ficha inicial fictícia')->assertSee('Criar revisão em rascunho');
            $substitute = $this->criarFichaCardapio('Preparação substituta fictícia', $genre);
            $this->post($url.'/series', $this->dadosCardapio($year, $recipe->id))->assertStatus(303)->assertSessionHasNoErrors();
            $menuDraft = $this->ultimoCardapio(Cardapio::MENUS);
            $this->get($url.'/series/'.$menuDraft->series_id)->assertOk()->assertSee('Editar rascunho')->assertSee('Publicar cardápio');
            $this->post($url.'/series/publicar', ['rascunho' => $menuDraft->id, 'confirmacao' => '1'])->assertStatus(303)->assertSessionHasNoErrors();
            $menu = $this->ultimoCardapio(Cardapio::MENUS, $menuDraft->series_id);
            $this->entrarCardapio($director);
            $this->get($school)->assertOk()->assertSee('Trocar uma preparação nesta escola')->assertDontSee('Confirmar o que foi servido');
            $this->post($school.'/excecao', [
                'versao' => $menu->id, 'dia' => '2027-03-01', 'refeicao' => 2, 'posicao' => 1,
                'ficha' => $substitute->id, 'motivo' => 1, 'confirmacao' => '1',
            ])->assertStatus(303)->assertSessionHasNoErrors();
            $this->get($school)->assertOk()->assertSee('Preparação substituta fictícia')->assertSee('troca nesta escola')->assertSee('A cozinha ainda não confirmou o que foi servido.');
            $this->travel(31)->seconds();
            $this->entrarCardapio($rt);
            $this->get($school)->assertOk()->assertSee('Confirmar o que foi servido');
            $this->post($school.'/confirmar', [
                'versao' => $menu->id, 'dia' => '2027-03-01', 'refeicao' => 2, 'fichas' => [$substitute->id], 'confirmacao' => '1',
            ])->assertStatus(303)->assertSessionHasNoErrors();
            $this->publicarCardapioTela($year, $recipe->id, $menu->id, '2027-03-03');
            $this->entrarCardapio($kitchen);
            $this->get($school)->assertOk()->assertSee('Servido, confirmado pela cozinha:')->assertSee('Preparação substituta fictícia')
                ->assertDontSee('Trocar uma preparação nesta escola')->assertDontSee('Confirmar o que foi servido')->assertDontSee('Nome do estudante');
            $preview = $this->get($school.'?ano=2027&data=2027-03-01&categoria=3&imprimir=1')->assertOk()
                ->assertSee('Servido, confirmado pela cozinha:')->assertSee('Arroz publicado fictício')->assertSee('Preparação substituta fictícia')
                ->assertSee('data-action="print-document"', false)->assertSee('class="doc-timbre"', false)->assertDontSee('Trocar uma preparação nesta escola');
            $this->assertStringContainsString('no-store', (string) $preview->headers->get('Cache-Control'));
            $this->get($this->urlCardapioEscola(self::ESCOLA_A2))->assertForbidden();
            $this->get($url)->assertForbidden();
            $this->entrarCardapio($qt);
            $this->get($url)->assertOk()->assertSee('A QT vigente consulta')->assertDontSee('Incluir gênero')->assertDontSee('Ficha inicial fictícia');
            $this->get($url.'/semana?ano=2027&data=2027-03-01')->assertOk()->assertSee('Arroz publicado fictício')->assertDontSee('Preparação substituta fictícia');
            $this->get($url.'/fichas/'.$draft->series_id)->assertForbidden();
            $this->post($url.'/generos', ['nome' => 'Gênero não autorizado'])->assertForbidden();
            $this->tenantCardapio(function (Connection $db): void {
                $this->assertSame(1, $db->table(Cardapio::SERVED)->count());
                $this->assertSame(1, $db->table(Cardapio::EXCEPTIONS)->count());
                $this->assertSame(0, $db->table('school_meal_menus')->count());
                $this->assertSame(0, $db->table('school_meal_servings')->count());
                $this->assertSame(0, $db->table('students')->count());
            });
        } finally {
            $this->limparCardapio();
        }
    }

    public function test_escopo_recente_recusas_e_impressao_legada(): void
    {
        $rt = $this->contaConfirmacao();
        $director = $this->contaConfirmacao('school_director', [self::ESCOLA_A1]);
        $secretary = $this->contaConfirmacao('school_secretary', [self::ESCOLA_A1]);
        $kitchen = $this->contaConfirmacao(Membership::SCHOOL_KITCHEN, [self::ESCOLA_A1]);
        try {
            $year = $this->prepararCardapio($rt);
            $url = $this->urlCardapio();
            $school = $this->urlCardapioEscola();
            $this->entrarCardapio($rt);
            $this->post($url.'/generos', ['nome' => 'Arroz fictício', 'aluno' => 'Nome fictício indevido'])->assertStatus(303)
                ->assertSessionHasErrors('cardapio_versionado')->assertSessionMissing('_old_input');
            $this->get($url)->assertOk()->assertDontSee('Nome fictício indevido');
            $this->post($url.'/generos', ['nome' => 'Arroz fictício'])->assertStatus(303)->assertSessionHasNoErrors();
            $recipe = $this->criarFichaCardapio('Arroz fictício', $this->ultimoCardapio(Cardapio::GENRES)->id);
            $menu = $this->publicarCardapioTela($year, $recipe->id);
            $this->travel(16)->minutes();
            $this->post($url.'/generos', ['nome' => 'Gênero não reenviado'])->assertRedirect(route('two-factor.challenge'))
                ->assertSessionHas('url.intended', $url)->assertSessionMissing('_old_input')->assertSessionMissing('astuti.two_factor.pending_input');
            $this->entrarCardapio($rt);
            $this->get($url)->assertOk()->assertDontSee('Gênero não reenviado');
            foreach ([$secretary, $kitchen, $director] as $actor) {
                $this->entrarCardapio($actor);
                $this->get($school)->assertOk();
                $this->get($this->urlCardapioEscola(self::ESCOLA_A2))->assertForbidden();
                $this->post($school.'/confirmar', [])->assertForbidden();
                if ($actor->id !== $director->id) {
                    $this->post($school.'/excecao', [])->assertForbidden();
                }
            }
            $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alimentacao/cardapio?ano=2027&semana=2027-03-01&imprimir=1')
                ->assertOk()->assertSee('data-cardapio-imprimir', false)->assertSee('Prévia para o mural');
            $this->post($school.'/excecao', ['versao' => $menu->id, 'dia' => '2027-03-01', 'refeicao' => 2, 'posicao' => 1,
                'ficha' => $recipe->id, 'motivo' => 1, 'confirmacao' => '1'])->assertStatus(303)
                ->assertSessionHasErrors(['cardapio_versionado' => 'Confira a data, a preparação substituta, a posição e o motivo.']);
            foreach (['meals.versioned.genre', 'meals.versioned.recipe.save', 'meals.versioned.recipe.publish', 'meals.versioned.menu.save',
                'meals.versioned.menu.publish', 'school.meals.versioned.exception', 'school.meals.versioned.confirm'] as $name) {
                $this->assertContains(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS,
                    Route::getRoutes()->getByName($name)->gatherMiddleware());
            }
        } finally {
            $this->limparCardapio();
        }
    }
}
