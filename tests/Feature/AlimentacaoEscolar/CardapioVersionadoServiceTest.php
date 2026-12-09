<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\AlimentacaoEscolar\CardapioVersionadoService;
use App\Audit\AuditTrail;
use App\Models\Platform\Membership;
use App\Models\User;
use App\Security\Totp;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\TwoMunicipalityTestCase;

final class CardapioVersionadoServiceTest extends TwoMunicipalityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-03-01 10:00:00', 'America/Sao_Paulo'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_publicacoes_excecao_e_versao_servida_preservadas(): void
    {
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $outside = $this->requestFor('school_director', [self::ESCOLA_A2]);
        $this->tenant(function (Connection $db) use ($rt, $director, $outside): void {
            $this->assignment($db, $rt);
            $year = $this->year($db);
            $legacy = Str::uuid()->toString();
            $db->table('school_meal_menus')->insert([
                'id' => $legacy, 'school_year_id' => $year, 'week_start' => '2027-03-01', 'weekday' => 1,
                'stage' => 'fundamental', 'meal_type' => 'almoco', 'description' => 'Cardápio fictício legado',
                'updated_by' => $rt->user()->id,
            ]);
            $old = $db->table('school_meal_menus')->where('id', $legacy)->sole();
            $s = app(CardapioVersionadoService::class);
            $genre = $s->incluirGenero($rt, 'Arroz fictício');
            $this->assertSame($genre, $s->incluirGenero($rt, 'arroz fictício'));
            $items = [['genre_id' => $genre, 'unit' => 'g', 'per_capita' => '35.125']];
            $draft = $s->salvarFicha($rt, null, 'Arroz preparado', 'Cozinhar em água.', 20, $items);
            $this->refused(fn () => $s->salvarCardapio($rt, null, $year, 3, '2027-03-01', '2027-03-06', $this->slots($draft)), 'ficha_indisponivel');
            $recipe = $s->validarFicha($rt, $draft);
            $original = $db->table(CardapioVersionadoService::RECIPES)->where('id', $recipe)->sole();
            $nextDraft = $s->salvarFicha($rt, $recipe, 'Arroz preparado revisado', 'Cozinhar e servir.', 25, $items);
            $replacement = $s->validarFicha($rt, $nextDraft);
            $this->assertEquals($original, $db->table(CardapioVersionadoService::RECIPES)->where('id', $recipe)->sole());
            $menuDraft = $s->salvarCardapio($rt, null, $year, 3, '2027-03-01', '2027-03-06', $this->slots($recipe));
            $this->assertNull($s->consultarDia($rt, $year, 3, '2027-03-01')['menu_version_id']);
            $menu = $s->publicarCardapio($rt, $menuDraft);
            $this->refused(fn () => $s->publicarCardapio($rt, $menuDraft), 'versao_desatualizada');
            $oldMenu = $db->table(CardapioVersionadoService::MENUS)->where('id', $menu)->sole();
            $exception = $s->registrarExcecao($rt, self::ESCOLA_A1, $menu, '2027-03-01', 2, 1, $replacement, 1);
            $a = $s->consultarDia($director, $year, 3, '2027-03-01', self::ESCOLA_A1);
            $b = $s->consultarDia($outside, $year, 3, '2027-03-01', self::ESCOLA_A2);
            $this->assertSame($replacement, $a['refeicoes'][0]['previsto'][0]['recipe_id']);
            $this->assertSame($exception, $a['refeicoes'][0]['previsto'][0]['exception_id']);
            $this->assertNull($a['refeicoes'][0]['servido']);
            $this->assertSame($recipe, $b['refeicoes'][0]['previsto'][0]['recipe_id']);
            $this->forbidden(fn () => $s->consultarDia($outside, $year, 3, '2027-03-01', self::ESCOLA_A1));
            $this->refused(fn () => $s->confirmarVersaoServida($rt, self::ESCOLA_A1, $menu, '2027-03-01', 2, [$recipe]), 'confirmacao_diverge_da_oferta');
            $this->refused(fn () => $s->confirmarVersaoServida($rt, self::ESCOLA_A1, $menu, '2027-03-03', 2, [$recipe]), 'servico_futuro');
            $served = $s->confirmarVersaoServida($rt, self::ESCOLA_A1, $menu, '2027-03-01', 2, [$replacement]);
            $this->assertSame($served, $s->confirmarVersaoServida($rt, self::ESCOLA_A1, $menu, '2027-03-01', 2, [$replacement]));
            $this->refused(fn () => $s->registrarExcecao($rt, self::ESCOLA_A1, $menu, '2027-03-01', 2, 1, $replacement, 2), 'excecao_ou_servico_ja_registrado');
            $newDraft = $s->salvarCardapio($rt, $menu, $year, 3, '2027-03-03', '2027-03-06', [
                ['day' => '2027-03-03', 'meal' => 2, 'recipes' => [$replacement]],
            ]);
            $newMenu = $s->publicarCardapio($rt, $newDraft);
            $this->assertEquals($oldMenu, $db->table(CardapioVersionadoService::MENUS)->where('id', $menu)->sole());
            $history = $s->consultarVersoes($rt, $menuDraft);
            $this->assertSame(['rascunho', 'substituido', 'rascunho', 'publicado'], array_column($history, 'estado'));
            $this->assertSame($newMenu, $s->consultarDia($rt, $year, 3, '2027-03-03')['menu_version_id']);
            $after = $s->consultarDia($director, $year, 3, '2027-03-01', self::ESCOLA_A1);
            $this->assertSame($menu, $after['menu_version_id']);
            $this->assertSame($served, $after['refeicoes'][0]['confirmacao_id']);
            $this->assertSame($replacement, $after['refeicoes'][0]['servido'][0]['recipe_id']);
            $this->assertSame($exception, $after['refeicoes'][0]['servido'][0]['exception_id']);
            $this->assertEquals($old, $db->table('school_meal_menus')->where('id', $legacy)->sole());
            $this->assertSame(0, $db->table('school_meal_servings')->count());
            $this->assertSame(0, $db->table('students')->count());
            $logs = $db->table('audit_logs')->where('auditable_type', CardapioVersionadoService::AUDIT_TYPE)->get();
            $this->assertNotEmpty($logs);
            foreach ($logs as $log) {
                $this->assertNull($log->before);
                $meta = json_decode($log->after, true, flags: JSON_THROW_ON_ERROR);
                foreach (['name', 'preparation', 'ingredients', 'slots', 'served_recipes', 'student_id', 'reason_code'] as $key) {
                    $this->assertArrayNotHasKey($key, $meta);
                }
            }
        });
    }

    public function test_autoridade_rt_2fa_e_recusas_de_conteudo_e_periodo(): void
    {
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $qt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $missing = $this->requestFor(Membership::PNAE_NUTRITIONIST, [], false);
        $manager = $this->requestFor('municipal_manager');
        $this->tenant(function (Connection $db) use ($rt, $qt, $missing, $manager): void {
            $s = app(CardapioVersionadoService::class);
            $this->refused(fn () => $s->incluirGenero($rt, 'Gênero fictício'), 'cardapio_sem_autoridade_tecnica');
            $this->assignment($db, $rt);
            $this->assignment($db, $qt, 2, ['crn_number' => '900002']);
            $this->refused(fn () => $s->incluirGenero($qt, 'Gênero fictício'), 'cardapio_sem_autoridade_tecnica');
            $this->refused(fn () => $s->incluirGenero($manager, 'Gênero fictício'), 'cardapio_sem_autoridade_tecnica');
            $this->forbidden(fn () => $s->incluirGenero($missing, 'Gênero fictício'));
            $genre = $s->incluirGenero($rt, 'Gênero fictício');
            $items = [['genre_id' => $genre, 'unit' => 'ml', 'per_capita' => 100]];
            $this->refused(fn () => $s->salvarFicha($rt, null, 'Preparação fictícia', 'Preparar.', 0, $items), 'ficha_invalida');
            foreach ([['unit' => 'kg'], ['per_capita' => '0'], ['per_capita' => '1.0001'], ['genre_id' => Str::uuid()->toString()]] as $change) {
                $reason = isset($change['genre_id']) ? 'genero_duplicado_ou_indisponivel' : 'ingrediente_invalido';
                $this->refused(fn () => $s->salvarFicha($rt, null, 'Preparação fictícia', 'Preparar.', 10, [array_replace($items[0], $change)]), $reason);
            }
            $this->refused(fn () => $s->salvarFicha($rt, null, 'Preparação fictícia', 'Preparar.', 10, [$items[0], $items[0]]), 'genero_duplicado_ou_indisponivel');
            $draft = $s->salvarFicha($rt, null, 'Preparação fictícia', 'Preparar.', 10, $items);
            $this->refused(fn () => $s->validarFicha($qt, $draft), 'cardapio_sem_autoridade_tecnica');
            $recipe = $s->validarFicha($rt, $draft);
            $year = $this->year($db);
            $this->refused(fn () => $s->salvarCardapio($rt, null, $year, 7, '2027-03-01', '2027-03-06', $this->slots($recipe)), 'periodo_cardapio_invalido');
            $this->refused(fn () => $s->salvarCardapio($rt, null, $year, 3, '2027-02-28', '2027-03-06', $this->slots($recipe)), 'periodo_cardapio_invalido');
            $menuDraft = $s->salvarCardapio($rt, null, $year, 3, '2027-03-01', '2027-03-06', $this->slots($recipe));
            $menu = $s->publicarCardapio($rt, $menuDraft);
            $overlap = $s->salvarCardapio($rt, null, $year, 3, '2027-03-01', '2027-03-06', $this->slots($recipe));
            $this->refused(fn () => $s->publicarCardapio($rt, $overlap), 'periodo_sobreposto');
            $retro = $s->salvarCardapio($rt, $menu, $year, 3, '2027-03-01', '2027-03-06', $this->slots($recipe));
            $this->refused(fn () => $s->publicarCardapio($rt, $retro), 'substituicao_retroativa');
            $this->travel(16)->minutes();
            $this->forbidden(fn () => $s->publicarCardapio($rt, $retro));
            app(TwoFactorSession::class)->markVerified($rt, $rt->user());
            $this->refused(fn () => $s->publicarCardapio($rt, $retro), 'substituicao_retroativa');
            $this->travelTo(Carbon::parse('2028-01-02 10:00:00', 'America/Sao_Paulo'));
            app(TwoFactorSession::class)->markVerified($rt, $rt->user());
            $this->refused(fn () => $s->incluirGenero($rt, 'Outro gênero fictício'), 'cardapio_sem_autoridade_tecnica');
        });
    }

    public function test_sql_imutabilidade_down_e_auditoria_atomica(): void
    {
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $this->tenant(function (Connection $db) use ($rt): void {
            $this->assignment($db, $rt);
            $s = app(CardapioVersionadoService::class);
            $this->mock(AuditTrail::class, function ($mock): void {
                $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            });
            try {
                $s->incluirGenero($rt, 'Gênero fictício');
                $this->fail('Falha de auditoria ignorada.');
            } catch (RuntimeException $e) {
                $this->assertSame('Falha fictícia de auditoria', $e->getMessage());
            }
            $this->assertSame(0, $db->table(CardapioVersionadoService::GENRES)->count());
            $this->app->forgetInstance(AuditTrail::class);
            $genre = $s->incluirGenero($rt, 'Gênero fictício');
            // Uma operação bem-sucedida mantém a trava até o rollback externo.
            config()->set('database.connections.menu_concurrent', $db->getConfig());
            DB::purge('menu_concurrent');
            $second = DB::connection('menu_concurrent');
            try {
                $second->beginTransaction();
                $this->assertFalse($second->selectOne('SELECT pg_try_advisory_xact_lock(CAST(? AS bigint)) AS acquired', [CardapioVersionadoService::LOCK_KEY])->acquired);
            } finally {
                $second->rollBack();
                DB::purge('menu_concurrent');
            }
            $this->denied($db, fn () => $db->table(CardapioVersionadoService::GENRES)->where('id', $genre)->update(['name' => 'Outro nome']), '23514');
            $this->denied($db, fn () => $db->table(CardapioVersionadoService::GENRES)->where('id', $genre)->delete(), '23514');
            $id = Str::uuid()->toString();
            $row = [
                'id' => $id, 'series_id' => $id, 'revision' => 1, 'previous_version_id' => null, 'status' => 'draft',
                'name' => 'Ficha fictícia', 'preparation' => 'Preparar.', 'yield_portions' => 10,
                'ingredients' => json_encode([['genre_id' => Str::uuid()->toString(), 'unit' => 'g', 'per_capita' => 20]], JSON_THROW_ON_ERROR),
                'recorded_by' => $rt->user()->id,
            ];
            $this->denied($db, fn () => $db->table(CardapioVersionadoService::RECIPES)->insert($row), '23514');
            $row['ingredients'] = json_encode([['genre_id' => $genre, 'unit' => 'g', 'per_capita' => 20]], JSON_THROW_ON_ERROR);
            $this->assertTrue($db->table(CardapioVersionadoService::RECIPES)->insert($row));
            $publication = [...$row, 'id' => Str::uuid()->toString(), 'revision' => 2, 'previous_version_id' => $id, 'status' => 'published'];
            $this->denied($db, fn () => $db->table(CardapioVersionadoService::RECIPES)->insert([...$publication, 'preparation' => 'Alterar preparo.']), '23514');
            $this->assertTrue($db->table(CardapioVersionadoService::RECIPES)->insert($publication));
            $migration = require database_path('migrations/tenant/2026_12_09_000092_create_versioned_pnae_menu.php');
            $this->denied($db, fn () => $migration->down(), '23514');
        });
    }

    private function denied(Connection $db, callable $operation, string $code): void
    {
        try {
            $db->transaction(fn () => $operation());
            $this->fail('SQL incompatível aceito.');
        } catch (QueryException $e) {
            $this->assertSame($code, (string) $e->getCode());
        }
    }

    private function year(Connection $db): string
    {
        $id = Str::uuid()->toString();
        $db->table('school_years')->insert([
            'id' => $id, 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active',
        ]);

        return $id;
    }

    private function slots(string $recipe): array
    {
        return [
            ['day' => '2027-03-01', 'meal' => 2, 'recipes' => [$recipe]],
            ['day' => '2027-03-03', 'meal' => 2, 'recipes' => [$recipe]],
        ];
    }

    private function tenant(callable $callback): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function () use ($callback): void {
            $db = DB::connection('tenant');
            $db->beginTransaction();
            try {
                $callback($db);
            } finally {
                $db->rollBack();
            }
        });
    }

    private function requestFor(string $role, array $schools = [], bool $verified = true): Request
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => app(Totp::class)->generateSecret(), 'two_factor_confirmed_at' => now()])->save();
        $request = Request::create('/teste-cardapio-versionado', 'POST');
        $request->setUserResolver(fn (): User => $user);
        $request->setLaravelSession(new Store('cardapio-versionado', new ArraySessionHandler(120)));
        $request->attributes->set('astuti.municipality', $this->municipioA);
        if ($verified) {
            app(TwoFactorSession::class)->markVerified($request, $user);
        }

        return $request;
    }

    private function assignment(Connection $db, Request $request, int $type = 1, array $changes = []): string
    {
        $id = (string) Str::uuid();
        $db->table(AtribuicaoNutricionistaService::TABLE)->insert([
            'id' => $id, 'user_id' => $request->user()->id, 'assignment_type' => $type,
            'crn_region' => 8, 'crn_number' => '900001', 'credential_number' => 'DOC-FICTICIO',
            'credential_valid_until' => '2027-12-31', 'designation_reference' => 'Portaria fictícia',
            'direct_individual_employment' => $type === 1, 'valid_from' => '2027-03-01',
            'recorded_by' => $this->auditFixtureUser->id, ...$changes,
        ]);

        return $id;
    }

    private function refused(callable $operation, string $reason): void
    {
        try {
            $operation();
            $this->fail('Operação incompatível aceita.');
        } catch (ValidationException $exception) {
            $this->assertSame([$reason], $exception->errors()['cardapio_versionado']);
        }
    }

    private function forbidden(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Operação não autorizada aceita.');
        } catch (AuthorizationException $exception) {
            $this->assertFalse($exception->hasStatus() && $exception->status() !== 403);
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

}
