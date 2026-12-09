<?php

namespace Tests\Support;

use App\AlimentacaoEscolar\CardapioVersionadoService as Cardapio;
use App\AlimentacaoEscolar\ExecucaoRefeicoesService as Execucao;
use App\Models\User;
use Illuminate\Database\Connection;

/** Fixtures fictícias sobre o cardápio versionado; limpeza somente nas bases de teste. */
trait ExecucaoRefeicoesTelasFixtures
{
    protected function urlExecucaoEscola(string $school = self::ESCOLA_A1): string
    {
        return '/m/municipio-a/escolas/'.$school.'/alimentacao/execucao-refeicoes';
    }

    protected function urlExecucaoRede(): string
    {
        return '/m/municipio-a/alimentacao/execucao-refeicoes';
    }

    protected function prepararExecucaoTela(User $rt, ?User $qt = null, array $qtSchools = []): array
    {
        $this->tenantCardapio(fn (Connection $db) => $this->assertSame(0, $db->table(Execucao::TABLE)->count()));
        $year = $this->prepararCardapio($rt, $qt, $qtSchools);
        $this->entrarCardapio($rt);
        $this->post($this->urlCardapio().'/generos', ['nome' => 'Gênero fictício'])->assertStatus(303)->assertSessionHasNoErrors();
        $recipe = $this->criarFichaCardapio('Preparação fictícia', $this->ultimoCardapio(Cardapio::GENRES)->id);
        $menu = $this->publicarCardapioTela($year, $recipe->id);

        return [$year, $menu, $recipe];
    }

    protected function dadosExecucao(string $menu, array $overrides = []): array
    {
        return array_replace([
            'versao' => $menu, 'dia' => '2027-03-01', 'refeicao' => 2,
            'estado' => 'planned', 'previsto' => 25, 'confirmacao' => '1',
        ], $overrides);
    }

    protected function ultimaExecucao(string $school = self::ESCOLA_A1): object
    {
        return $this->tenantCardapio(fn (Connection $db): object => $db->table(Execucao::TABLE)
            ->where('school_id', $school)->orderByDesc('revision')->first());
    }

    protected function limparExecucaoTela(): void
    {
        try {
            $this->tenantCardapio(function (Connection $db): void {
                $this->assertMatchesRegularExpression('/_test$/D', $db->getDatabaseName());
                $db->statement('TRUNCATE TABLE pnae_meal_execution_versions');
            });
        } finally {
            $this->limparCardapio();
        }
    }
}
