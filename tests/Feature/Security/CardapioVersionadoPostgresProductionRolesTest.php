<?php

namespace Tests\Feature\Security;

use App\AlimentacaoEscolar\CardapioVersionadoService;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class CardapioVersionadoPostgresProductionRolesTest extends TestCase
{
    public function test_papel_web_imutavel_antes_e_depois_do_reprovisionamento(): void
    {
        if (getenv('ASTUTI_PG_ROLE_INTEGRATION') !== '1') {
            $this->markTestSkipped('Exige PostgreSQL descartável com papel web real.');
        }
        $name = (string) getenv('TENANT_DB_DATABASE');
        $platform = config('database.connections.platform');
        if (! preg_match('/\A[a-z0-9_]+_test\z/D', $name)
            || ! preg_match('/\A[a-z0-9_]+_test\z/D', $platform['database']) || $name === $platform['database']) {
            throw new RuntimeException('Bancos de testes devem ser distintos e descartáveis.');
        }
        $migration = array_replace(config('database.connections.pgsql'), [
            'driver' => 'pgsql', 'url' => null, 'host' => $platform['host'], 'port' => $platform['port'],
            'database' => $name, 'username' => 'astuti_migracao',
            'password' => (string) getenv('ASTUTI_PG_TEST_MIGRATION_PASSWORD'),
        ]);
        $web = array_replace($migration, [
            'username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD'),
        ]);
        $connect = function (array $configuration): Connection {
            config()->set('database.connections.tenant', $configuration);
            DB::purge('tenant');

            return DB::connection('tenant');
        };
        $connect($migration);
        try {
            $this->assertSame(0, Artisan::call('migrate', ['--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--force' => true]));
            for ($round = 0; $round < 3; $round++) {
                if ($round > 0) {
                    $connect($migration);
                    $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
                }
                $db = $connect($web);
                $this->assertSame('astuti_aplicacao', $db->selectOne('SELECT current_user AS role')->role);
                $this->assertGreaterThanOrEqual(170000, (int) $db->selectOne("SELECT current_setting('server_version_num') AS version")->version);
                $this->privileges($db);
                $this->dml($db);
            }
        } finally {
            $connect($migration);
            DB::purge('tenant');
        }
    }

    private function privileges(Connection $db): void
    {
        foreach ([
            CardapioVersionadoService::GENRES => ['id', 'name', 'recorded_by'],
            CardapioVersionadoService::RECIPES => ['id', 'series_id', 'revision', 'previous_version_id', 'status', 'name', 'preparation', 'yield_portions', 'ingredients', 'recorded_by'],
            CardapioVersionadoService::MENUS => ['id', 'series_id', 'revision', 'previous_version_id', 'status', 'school_year_id', 'category_code', 'valid_from', 'valid_until', 'slots', 'recorded_by'],
            CardapioVersionadoService::EXCEPTIONS => ['id', 'school_id', 'menu_version_id', 'service_on', 'meal_code', 'position', 'replacement_recipe_id', 'reason_code', 'recorded_by'],
            CardapioVersionadoService::SERVED => ['id', 'school_id', 'menu_version_id', 'service_on', 'meal_code', 'recorded_by'],
        ] as $table => $columns) {
            $rights = $db->selectOne(<<<'SQL'
                SELECT CAST(has_table_privilege(current_user, ?, 'SELECT') AS integer) AS reading,
                    CAST(has_table_privilege(current_user, ?, 'INSERT') AS integer) AS inserting,
                    CAST(has_table_privilege(current_user, ?, 'UPDATE') AS integer) AS updating,
                    CAST(has_table_privilege(current_user, ?, 'DELETE') AS integer) AS deleting,
                    CAST(has_table_privilege(current_user, ?, 'TRUNCATE') AS integer) AS truncating
                SQL, array_fill(0, 5, $table));
            $this->assertSame([1, 0, 0, 0, 0], [(int) $rights->reading, (int) $rights->inserting, (int) $rights->updating, (int) $rights->deleting, (int) $rights->truncating]);
            $generated = $table === CardapioVersionadoService::SERVED ? ['recorded_at', 'served_recipes'] : ['recorded_at'];
            foreach ([...$columns, ...$generated] as $column) {
                $r = $db->selectOne("SELECT CAST(has_column_privilege(current_user, ?, ?, 'INSERT') AS integer) AS inserting,
                    CAST(has_column_privilege(current_user, ?, ?, 'UPDATE') AS integer) AS updating", [$table, $column, $table, $column]);
                $this->assertSame(in_array($column, $generated, true) ? 0 : 1, (int) $r->inserting);
                $this->assertSame(0, (int) $r->updating);
                $this->denied(fn () => $db->statement("UPDATE {$table} SET {$column} = NULL WHERE false"), '42501');
            }
            if ($table === CardapioVersionadoService::SERVED) {
                $this->denied(fn () => $db->statement("INSERT INTO {$table} (served_recipes) SELECT NULL::jsonb WHERE false"), '42501');
            }
            foreach ([
                "INSERT INTO {$table} (recorded_at) SELECT clock_timestamp() WHERE false",
                "DELETE FROM {$table} WHERE false",
                "TRUNCATE TABLE {$table}",
                "ALTER TABLE {$table} DISABLE TRIGGER ALL",
            ] as $sql) {
                $this->denied(fn () => $db->statement($sql), '42501');
            }
        }
    }

    private function dml(Connection $db): void
    {
        $db->beginTransaction();
        try {
            $number = collect(range(2080, 2099))->first(fn (int $candidate): bool => $db->table('school_years')->where('year', $candidate)->exists() === false);
            $this->assertNotNull($number);
            $year = Str::uuid()->toString();
            $school = Str::uuid()->toString();
            $actor = Str::uuid()->toString();
            $start = $number.'-03-01';
            $end = $number.'-03-10';
            $later = $number.'-03-04';
            $db->table('school_years')->insert([
                'id' => $year, 'year' => $number, 'start_date' => $number.'-02-01', 'end_date' => $number.'-12-17', 'status' => 'active',
            ]);
            $db->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia '.Str::random(8), 'status' => 'active']);
            $genre = Str::uuid()->toString();
            $this->assertTrue($db->table(CardapioVersionadoService::GENRES)->insert([
                'id' => $genre, 'name' => 'Gênero fictício '.Str::random(8), 'recorded_by' => $actor,
            ]));
            $draft = Str::uuid()->toString();
            $recipe = [
                'id' => $draft, 'series_id' => $draft, 'revision' => 1, 'previous_version_id' => null, 'status' => 'draft',
                'name' => 'Preparação fictícia', 'preparation' => 'Preparar em água.', 'yield_portions' => 20,
                'ingredients' => json_encode([['genre_id' => $genre, 'unit' => 'g', 'per_capita' => 35.125]], JSON_THROW_ON_ERROR),
                'recorded_by' => $actor,
            ];
            $this->denied(fn () => $db->transaction(fn () => $db->table(CardapioVersionadoService::RECIPES)->insert([...$recipe,
                'ingredients' => json_encode([['genre_id' => $genre, 'unit' => 'kg', 'per_capita' => 2]], JSON_THROW_ON_ERROR)])), '23514');
            $this->assertTrue($db->table(CardapioVersionadoService::RECIPES)->insert($recipe));
            $published = [...$recipe, 'id' => Str::uuid()->toString(), 'revision' => 2, 'previous_version_id' => $draft, 'status' => 'published'];
            $this->denied(fn () => $db->transaction(fn () => $db->table(CardapioVersionadoService::RECIPES)->insert([...$published, 'yield_portions' => 21])), '23514');
            $this->assertTrue($db->table(CardapioVersionadoService::RECIPES)->insert($published));
            $newDraft = [...$recipe, 'id' => Str::uuid()->toString(), 'revision' => 3, 'previous_version_id' => $published['id'], 'name' => 'Outra preparação fictícia'];
            $this->assertTrue($db->table(CardapioVersionadoService::RECIPES)->insert($newDraft));
            $newRecipe = [...$newDraft, 'id' => Str::uuid()->toString(), 'revision' => 4, 'previous_version_id' => $newDraft['id'], 'status' => 'published'];
            $this->assertTrue($db->table(CardapioVersionadoService::RECIPES)->insert($newRecipe));
            $menuId = Str::uuid()->toString();
            $menu = [
                'id' => $menuId, 'series_id' => $menuId, 'revision' => 1, 'previous_version_id' => null, 'status' => 'draft',
                'school_year_id' => $year, 'category_code' => 3, 'valid_from' => $start, 'valid_until' => $end,
                'slots' => json_encode([['day' => $start, 'meal' => 2, 'recipes' => [$published['id']]], ['day' => $later, 'meal' => 2, 'recipes' => [$published['id']]]], JSON_THROW_ON_ERROR),
                'recorded_by' => $actor,
            ];
            $this->denied(fn () => $db->transaction(fn () => $db->table(CardapioVersionadoService::MENUS)->insert([...$menu,
                'slots' => json_encode([['day' => $start, 'meal' => 2, 'recipes' => [$draft]]], JSON_THROW_ON_ERROR)])), '23514');
            $this->assertTrue($db->table(CardapioVersionadoService::MENUS)->insert($menu));
            $publication = [...$menu, 'id' => Str::uuid()->toString(), 'revision' => 2, 'previous_version_id' => $menuId, 'status' => 'published'];
            $this->assertTrue($db->table(CardapioVersionadoService::MENUS)->insert($publication));
            $exception = [
                'id' => Str::uuid()->toString(), 'school_id' => $school, 'menu_version_id' => $publication['id'],
                'service_on' => $start, 'meal_code' => 2, 'position' => 1, 'replacement_recipe_id' => $newRecipe['id'], 'reason_code' => 1, 'recorded_by' => $actor,
            ];
            $this->denied(fn () => $db->transaction(fn () => $db->table(CardapioVersionadoService::EXCEPTIONS)->insert([...$exception, 'position' => 2])), '23514');
            $this->assertTrue($db->table(CardapioVersionadoService::EXCEPTIONS)->insert($exception));
            $served = ['id' => Str::uuid()->toString(), 'school_id' => $school, 'menu_version_id' => $publication['id'],
                'service_on' => $start, 'meal_code' => 2, 'recorded_by' => $actor];
            $this->assertTrue($db->table(CardapioVersionadoService::SERVED)->insert($served));
            $snapshot = json_decode($db->table(CardapioVersionadoService::SERVED)->where('id', $served['id'])->value('served_recipes'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame([['position' => 1, 'recipe_id' => $newRecipe['id'], 'exception_id' => $exception['id']]], array_map(
                fn (array $row): array => ['position' => $row['position'], 'recipe_id' => $row['recipe_id'], 'exception_id' => $row['exception_id']], $snapshot,
            ));
            $this->denied(fn () => $db->transaction(fn () => $db->table(CardapioVersionadoService::EXCEPTIONS)->insert([...$exception, 'id' => Str::uuid()->toString()])), '23514');
            $revised = [...$menu, 'id' => Str::uuid()->toString(), 'revision' => 3, 'previous_version_id' => $publication['id'],
                'valid_from' => $later, 'slots' => json_encode([['day' => $later, 'meal' => 2, 'recipes' => [$newRecipe['id']]]], JSON_THROW_ON_ERROR)];
            $this->assertTrue($db->table(CardapioVersionadoService::MENUS)->insert($revised));
            $newMenu = [...$revised, 'id' => Str::uuid()->toString(), 'revision' => 4, 'previous_version_id' => $revised['id'], 'status' => 'published'];
            $this->assertTrue($db->table(CardapioVersionadoService::MENUS)->insert($newMenu));
            $this->denied(fn () => $db->transaction(fn () => $db->table(CardapioVersionadoService::SERVED)->insert([...$served,
                'id' => Str::uuid()->toString(), 'service_on' => $later])), '23514');
            $this->assertSame($newRecipe['id'], json_decode($db->table(CardapioVersionadoService::SERVED)->where('id', $served['id'])->value('served_recipes'), true, flags: JSON_THROW_ON_ERROR)[0]['recipe_id']);
        } finally {
            $db->rollBack();
        }
    }

    private function denied(callable $operation, string $state): void
    {
        try {
            $operation();
            $this->fail('Operação incompatível aceita pelo papel web.');
        } catch (QueryException $e) {
            $this->assertSame($state, $e->getCode());
        }
    }
}
