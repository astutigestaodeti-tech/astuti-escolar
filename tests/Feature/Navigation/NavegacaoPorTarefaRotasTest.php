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

    public function test_cobertura_das_rotas_get_da_rede_sem_registro(): void
    {
        $catalogo = array_column(CatalogoNavegacao::ITENS, 1);
        $faltam = [];
        foreach (Route::getRoutes() as $rota) {
            if (! in_array('GET', $rota->methods(), true) || ! in_array('municipio', $rota->parameterNames(), true)
                || array_diff($rota->parameterNames(), ['municipio']) !== []) {
                continue;
            }
            if (! in_array($rota->getName(), $catalogo, true) && ! isset(CatalogoNavegacao::EXCECOES_REDE[$rota->getName()])) {
                $faltam[] = $rota->getName() ?? $rota->uri();
            }
        }
        $this->assertSame([], $faltam);
        foreach (CatalogoNavegacao::EXCECOES_REDE as $name => $reason) {
            $this->assertNotNull(Route::getRoutes()->getByName($name));
            $this->assertNotEmpty($reason);
        }
    }

    public function test_historico_escolar_e_boletim_tem_entrada_propria_na_pesquisa(): void
    {
        // Auditoria de 02/01/2027 (AU-026, AU-027).
        foreach (['historico escolar' => 'Histórico escolar', 'boletim escolar' => 'Boletim escolar'] as $busca => $titulo) {
            $achados = array_filter(CatalogoNavegacao::ITENS, function (array $item) use ($busca): bool {
                $texto = CatalogoNavegacao::normalizar($item[2].' '.$item[5]);

                return array_reduce(explode(' ', $busca), fn (bool $ok, string $palavra): bool => $ok && str_contains($texto, $palavra), true);
            });
            $this->assertContains(true, array_map(fn (array $item): bool => str_starts_with($item[2], $titulo), $achados), $busca);
        }
    }

    public function test_busca_normaliza_acentos(): void
    {
        $this->assertSame('matriculas frequencia educacao', CatalogoNavegacao::normalizar('MATRÍCULAS Frequência Educação'));
        $this->assertSame(CatalogoNavegacao::normalizar('episódios'), CatalogoNavegacao::normalizar('episodios'));
    }

    public function test_menu_renderiza_marcadores_vazios_e_ocultos_e_item_unico_direto(): void
    {
        $item = fn (string $rota, ?string $chave): array => [
            'rota' => $rota, 'titulo' => $rota, 'grupo' => 'Disponíveis', 'url' => '/teste', 'ativo' => false,
            'contadorChave' => $chave, 'contadorRotulo' => 'Contador fictício', 'post' => false,
        ];
        $html = view('navigation.menu', ['navegacao' => [
            'escola' => null,
            'contadoresUrl' => '/teste/contadores',
            'menu' => [
                'Único' => [$item('funcao.unica', 'refeicoes')],
                'Disponíveis' => [$item('funcao.a', 'episodios'), $item('funcao.b', 'aee'), $item('funcao.c', null)],
                'Indisponíveis' => [$item('funcao.f', null), $item('funcao.g', null)],
            ],
        ]])->render();

        $this->assertStringContainsString('data-nav-direct="Único"', $html);
        $this->assertStringNotContainsString('data-nav-group="Único"', $html);
        $this->assertStringContainsString('data-nav-count-url="/teste/contadores"', $html);
        $this->assertStringContainsString('data-nav-count-slot="episodios"', $html);
        $this->assertStringContainsString('data-nav-count-slot="aee"', $html);
        $this->assertStringContainsString('data-nav-count-slot="refeicoes"', $html);
        $this->assertStringContainsString('data-nav-count-label="Contador fictício"', $html);
        $this->assertStringNotContainsString('aria-label="0 pendências"', $html);
        $this->assertSame(1, substr_count($html, 'data-nav-group-count'));
        $this->assertSame(4, preg_match_all('/<span[^>]+data-nav-count-slot="[^"]+"[^>]+hidden><\/span>/', $html));
    }
}
