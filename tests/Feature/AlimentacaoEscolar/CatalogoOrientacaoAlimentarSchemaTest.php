<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

final class CatalogoOrientacaoAlimentarSchemaTest extends TwoMunicipalityTestCase
{
    private const VERSIONS = 'meal_orientation_catalog_versions';

    private const ITEMS = 'meal_orientation_catalog';

    public function test_dominio_publicacao_autoria_e_imutabilidade(): void
    {
        $this->tenant(function (Connection $db): void {
            $actor = $this->auditFixtureUser->id;
            $version = ['catalog_version' => 1, 'created_by' => $actor];
            foreach ([
                ['catalog_version' => 0],
                ['status' => 'published'],
                ['status' => 'unknown'],
                ['published_by' => $actor],
                ['published_at' => now()],
            ] as $change) {
                $this->denied($db, fn () => $db->table(self::VERSIONS)->insert([...$version, ...$change]), '23514');
            }
            $db->table(self::VERSIONS)->insert([...$version, 'created_at' => '2000-01-01 00:00:00+00']);
            $draft = $db->table(self::VERSIONS)->sole();
            $this->assertSame('draft', $draft->status);
            $this->assertNotSame('2000-01-01 00:00:00+00', $draft->created_at);
            $this->assertNull($draft->published_by);
            $this->assertNull($draft->published_at);
            $publish = fn (array $changes = []) => $db->table(self::VERSIONS)->where('catalog_version', 1)
                ->update(['status' => 'published', 'published_by' => $actor, ...$changes]);
            $this->denied($db, fn () => $publish(), '23514');
            $item = ['catalog_version' => 1, 'code' => 1, 'action_kind' => 1, 'operational_label' => 'Item fictício'];
            foreach (['', 'AB', ' ABC', 'ABC ', "A\nBC", "A\rBC", "A\tBC", "A\x01BC", "A\u{2028}BC", str_repeat('A', 121)] as $invalid) {
                // VARCHAR rejeita excesso antes do CHECK.
                $this->denied($db, fn () => $db->table(self::ITEMS)->insert([...$item, 'operational_label' => $invalid]), strlen($invalid) > 120 ? '22001' : '23514');
            }
            $this->denied($db, fn () => $db->table(self::ITEMS)->insert([...$item, 'catalog_version' => 99]), '23503');
            $db->table(self::ITEMS)->insert($item);
            $this->denied($db, fn () => $db->table(self::ITEMS)->where('catalog_version', 1)->update(['operational_label' => 'Outro item']), '23514');
            $this->denied($db, fn () => $db->table(self::ITEMS)->where('catalog_version', 1)->delete(), '23514');
            $this->denied($db, fn () => $publish(['created_by' => (string) Str::uuid()]), '23514');
            $this->denied($db, fn () => $publish(['published_at' => now()]), '23514');
            $this->assertSame(1, $publish());
            $published = $db->table(self::VERSIONS)->sole();
            $this->assertSame('published', $published->status);
            $this->assertSame($actor, $published->created_by);
            $this->assertSame($actor, $published->published_by);
            $this->assertNotNull($published->published_at);
            $this->denied($db, fn () => $publish(), '23514');
            $this->denied($db, fn () => $db->table(self::VERSIONS)->update(['status' => 'draft']), '23514');
            $this->denied($db, fn () => $db->table(self::VERSIONS)->delete(), '23514');
            $this->denied($db, fn () => $db->table(self::ITEMS)->insert([...$item, 'code' => 2]), '23514');
            $this->assertSame(1, $db->table(self::ITEMS)->count());
            $this->assertEquals($published, $db->table(self::VERSIONS)->sole());
            $constraint = $db->selectOne("SELECT confdeltype, confupdtype FROM pg_constraint WHERE conname = 'meal_orientation_catalog_version_fk'");
            $this->assertSame('r', $constraint->confdeltype);
            $this->assertSame('r', $constraint->confupdtype);
        });
    }

    public function test_orientacao_nao_referencia_rascunho_e_preserva_versao_publicada(): void
    {
        $this->tenant(function (Connection $db): void {
            $actor = $this->auditFixtureUser->id;
            $year = (string) Str::uuid();
            $student = (string) Str::uuid();
            $entry = (string) Str::uuid();
            $orientation = (string) Str::uuid();
            $db->table('school_years')->insert([
                'id' => $year, 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active',
            ]);
            $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício']);
            $db->table('student_enrollments')->insert([
                'id' => $entry, 'student_id' => $student, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year, 'status' => 'active', 'started_at' => '2027-02-01',
            ]);
            $scope = ['enrollment_id' => $entry, 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year];
            $db->table('student_meal_orientations')->insert([
                'id' => $orientation, ...$scope, 'valid_from' => '2027-04-01', 'recorded_by' => $actor, 'reason_code' => 1,
            ]);
            $item = ['orientation_id' => $orientation, ...$scope, 'catalog_version' => 1, 'code' => 1];
            $db->table(self::VERSIONS)->insert(['catalog_version' => 1, 'created_by' => $actor]);
            $db->table(self::ITEMS)->insert(['catalog_version' => 1, 'code' => 1, 'action_kind' => 1, 'operational_label' => 'Item fictício A']);
            $this->denied($db, fn () => $db->table('student_meal_orientation_items')->insert($item), '23514');
            $db->table(self::VERSIONS)->where('catalog_version', 1)->update(['status' => 'published', 'published_by' => $actor]);
            $db->table('student_meal_orientation_items')->insert($item);
            $db->table(self::VERSIONS)->insert(['catalog_version' => 2, 'created_by' => $actor]);
            $db->table(self::ITEMS)->insert(['catalog_version' => 2, 'code' => 1, 'action_kind' => 2, 'operational_label' => 'Item fictício B']);
            $db->table(self::VERSIONS)->where('catalog_version', 2)->update(['status' => 'published', 'published_by' => $actor]);
            $this->assertSame(1, (int) $db->table('student_meal_orientation_items')->sole()->catalog_version);
            $this->assertSame('Item fictício A', $db->table(self::ITEMS)->where('catalog_version', 1)->value('operational_label'));
            $this->denied($db, fn () => $db->table(self::ITEMS)->where('catalog_version', 1)->delete(), '23503');
        });
    }

    public function test_up_recusa_catalogo_legado_e_down_recusa_ate_rascunho_vazio(): void
    {
        $this->tenant(function (Connection $db): void {
            $migration = require database_path('migrations/tenant/2026_12_09_000086_version_meal_orientation_catalog.php');
            $schema = $db->getSchemaBuilder();
            $migration->down();
            $this->assertFalse($schema->hasTable(self::VERSIONS));
            $this->assertFalse($schema->hasColumn(self::ITEMS, 'operational_label'));
            $db->table(self::ITEMS)->insert(['catalog_version' => 1, 'code' => 1, 'action_kind' => 1]);
            $this->denied($db, fn () => $migration->up(), '23514');
            $this->assertFalse($schema->hasTable(self::VERSIONS));
            $this->assertSame(1, $db->table(self::ITEMS)->count());
            $db->table(self::ITEMS)->delete();
            $migration->up();
            $this->assertTrue($schema->hasColumn(self::ITEMS, 'operational_label'));
            $db->table(self::VERSIONS)->insert(['catalog_version' => 1, 'created_by' => $this->auditFixtureUser->id]);
            $this->denied($db, fn () => $migration->down(), '23514');
            $this->assertSame(1, $db->table(self::VERSIONS)->count());
        });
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

    private function denied(Connection $db, callable $operation, string $state): void
    {
        try {
            $db->transaction($operation);
            $this->fail('Operação incompatível aceita.');
        } catch (QueryException $exception) {
            $this->assertSame($state, $exception->getCode());
        }
    }
}
