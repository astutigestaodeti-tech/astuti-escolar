<?php

namespace Tests\Support;

use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\AlimentacaoEscolar\CardapioVersionadoService as Cardapio;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Fixtures exclusivamente fictícias, com limpeza restrita ao tenant descartável. */
trait CardapioVersionadoTelasFixtures
{
    protected function tenantCardapio(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, fn () => $callback(DB::connection('tenant')));
    }

    /** @param list<string> $qtSchools escolas da QT, incluídas na criação (exigência do trigger da 000085). */
    protected function prepararCardapio(User $rt, ?User $qt = null, array $qtSchools = []): string
    {
        $this->travelTo(Carbon::parse('2027-03-01 10:00:00', 'America/Sao_Paulo'));

        return $this->tenantCardapio(function (Connection $db) use ($rt, $qt, $qtSchools): string {
            $year = Str::uuid()->toString();
            $db->table('school_years')->insert([
                'id' => $year, 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active',
            ]);
            foreach (array_filter([1 => $rt, 2 => $qt]) as $type => $actor) {
                $assignment = Str::uuid()->toString();
                // Atribuição e escolas na mesma transação (exigência do trigger da 000085).
                $db->transaction(function () use ($db, $assignment, $actor, $type, $qtSchools): void {
                    $db->table(AtribuicaoNutricionistaService::TABLE)->insert([
                        'id' => $assignment, 'user_id' => $actor->id, 'assignment_type' => $type,
                        'crn_region' => 8, 'crn_number' => 'FICTICIO-'.$type, 'credential_number' => 'DOC-FICTICIO-'.$type,
                        'credential_valid_until' => '2027-12-31', 'designation_reference' => 'Designação fictícia',
                        'direct_individual_employment' => $type === 1, 'valid_from' => '2027-03-01',
                        'recorded_by' => $this->auditFixtureUser->id,
                    ]);
                    foreach ($type === 2 ? $qtSchools : [] as $school) {
                        $db->table(AtribuicaoNutricionistaService::SCHOOLS)->insert(['assignment_id' => $assignment, 'school_id' => $school]);
                    }
                });
            }

            return $year;
        });
    }

    protected function entrarCardapio(User $user): void
    {
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at($user->two_factor_secret, now()->getTimestamp()),
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('astuti.two_factor.user_id', $user->id);
    }

    protected function urlCardapio(): string
    {
        return '/m/municipio-a/alimentacao/cardapio-versionado';
    }

    protected function urlCardapioEscola(string $school = self::ESCOLA_A1): string
    {
        return '/m/municipio-a/escolas/'.$school.'/alimentacao/cardapio-versionado';
    }

    protected function dadosFicha(string $genre, string $name, ?string $previous = null): array
    {
        return [
            'anterior' => $previous, 'nome' => $name, 'preparo' => 'Preparar em água.', 'rendimento' => 20,
            'payload' => json_encode([['genre_id' => $genre, 'unit' => 'g', 'per_capita' => '35.125']], JSON_THROW_ON_ERROR),
        ];
    }

    protected function dadosCardapio(string $year, string $recipe, ?string $previous = null, string $start = '2027-03-01'): array
    {
        $slots = [['day' => '2027-03-04', 'meal' => 2, 'recipes' => [$recipe]]];
        if ($start === '2027-03-01') {
            array_unshift($slots, ['day' => '2027-03-01', 'meal' => 2, 'recipes' => [$recipe]]);
        }

        return [
            'anterior' => $previous, 'ano' => $year, 'categoria' => 3, 'inicio' => $start, 'fim' => '2027-03-06',
            'payload' => json_encode($slots, JSON_THROW_ON_ERROR),
        ];
    }

    protected function ultimoCardapio(string $table, ?string $series = null): object
    {
        return $this->tenantCardapio(fn (Connection $db): object => $db->table($table)
            ->when($series !== null, fn ($query) => $query->where('series_id', $series))
            ->orderByDesc('recorded_at')->orderByDesc('id')->first());
    }

    protected function criarFichaCardapio(string $name, string $genre): object
    {
        $this->post($this->urlCardapio().'/fichas', $this->dadosFicha($genre, $name))->assertStatus(303)->assertSessionHasNoErrors();
        $draft = $this->ultimoCardapio(Cardapio::RECIPES);
        $this->post($this->urlCardapio().'/fichas/publicar', ['rascunho' => $draft->id, 'confirmacao' => '1'])->assertStatus(303)->assertSessionHasNoErrors();

        return $this->ultimoCardapio(Cardapio::RECIPES, $draft->series_id);
    }

    protected function publicarCardapioTela(string $year, string $recipe, ?string $previous = null, string $start = '2027-03-01'): object
    {
        $this->post($this->urlCardapio().'/series', $this->dadosCardapio($year, $recipe, $previous, $start))->assertStatus(303)->assertSessionHasNoErrors();
        $draft = $this->ultimoCardapio(Cardapio::MENUS);
        $this->post($this->urlCardapio().'/series/publicar', ['rascunho' => $draft->id, 'confirmacao' => '1'])->assertStatus(303)->assertSessionHasNoErrors();

        return $this->ultimoCardapio(Cardapio::MENUS, $draft->series_id);
    }

    protected function limparCardapio(): void
    {
        try {
            $this->tenantCardapio(function (Connection $db): void {
                $this->assertMatchesRegularExpression('/_test$/D', $db->getDatabaseName());
                $db->statement('TRUNCATE TABLE pnae_menu_served_versions, pnae_menu_exceptions, pnae_menu_versions, pnae_recipe_versions, pnae_food_genres');
            });
            $this->limparFilaConfirmacao();
        } finally {
            $this->travelBack();
        }
    }
}
