<?php

namespace Tests\Feature\Navigation;

use App\Navigation\CatalogoNavegacao;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class NavegacaoPorTarefaRotasTest extends TestCase
{
    public function test_cobertura_das_rotas_get_de_escola(): void
    {
        $escola = [];
        $todas = [];
        foreach (CatalogoNavegacao::ITENS as [$grupo, $nome, $titulo, $contexto, $acesso, $sinonimos]) {
            $rota = Route::getRoutes()->getByName($nome);
            $this->assertNotNull($rota, $nome);
            $this->assertNotEmpty($grupo);
            $this->assertNotEmpty($titulo);
            $this->assertNotEmpty($acesso);
            $this->assertNotEmpty($sinonimos);
            $this->assertContains($contexto, ['rede', 'escola', 'ambos']);
            $this->assertSame([], array_diff($rota->parameterNames(), ['municipio', 'escola']), $nome);
            $todas[$nome] = true;
            if ($contexto === 'escola') {
                $this->assertContains('escola', $rota->parameterNames(), $nome);
                $escola[$nome] = true;
            }
        }
        foreach (CatalogoNavegacao::EXCECOES as $nome => [$pai, $motivo]) {
            $rota = Route::getRoutes()->getByName($nome);
            $this->assertNotNull($rota, $nome);
            $this->assertContains('GET', $rota->methods(), $nome);
            $this->assertContains('escola', $rota->parameterNames(), $nome);
            $this->assertArrayHasKey($pai, $todas, $nome);
            $this->assertNotEmpty($motivo);
            $this->assertArrayNotHasKey($nome, $escola);
        }
        $faltam = [];
        foreach (Route::getRoutes() as $rota) {
            if (in_array('GET', $rota->methods(), true) && in_array('escola', $rota->parameterNames(), true)
                && ! isset($escola[$rota->getName()]) && ! isset(CatalogoNavegacao::EXCECOES[$rota->getName()])) {
                $faltam[] = $rota->getName() ?? $rota->uri();
            }
        }
        $this->assertSame([], $faltam, 'Cadastrar as novas telas ou justificar individualmente as exceções.');
    }

    public function test_busca_normaliza_acentos(): void
    {
        $this->assertSame('matriculas frequencia educacao', CatalogoNavegacao::normalizar('MATRÍCULAS Frequência Educação'));
        $this->assertSame(CatalogoNavegacao::normalizar('episódios'), CatalogoNavegacao::normalizar('episodios'));
    }

    public function test_menu_soma_somente_contadores_disponiveis_e_renderiza_item_unico_direto(): void
    {
        $item = fn (string $rota, ?int $contador): array => [
            'rota' => $rota, 'titulo' => $rota, 'url' => '/teste', 'ativo' => false,
            'contador' => $contador, 'contadorRotulo' => 'Contador fictício', 'post' => false,
        ];
        $html = view('navigation.menu', ['navegacao' => [
            'escola' => null,
            'menu' => [
                'Único' => [$item('funcao.unica', 4)],
                'Disponíveis' => [$item('funcao.a', 2), $item('funcao.b', 1), $item('funcao.c', null)],
                'Zero' => [$item('funcao.d', 0), $item('funcao.e', null)],
                'Indisponíveis' => [$item('funcao.f', null), $item('funcao.g', null)],
            ],
        ]])->render();

        $this->assertStringContainsString('data-nav-direct="Único"', $html);
        $this->assertStringNotContainsString('data-nav-group="Único"', $html);
        $this->assertStringContainsString('Contador fictício: 4', $html);
        $this->assertStringContainsString('aria-label="3 pendências">3</span>', $html);
        // Zero pendência não vira selo: o menu fica calmo e o painel da escola mostra "Tudo em dia".
        $this->assertStringNotContainsString('aria-label="0 pendências"', $html);
        $this->assertSame(1, substr_count($html, 'data-nav-group-count'));
    }
}
