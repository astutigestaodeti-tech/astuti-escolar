<?php

namespace Tests\Feature\Academics;

use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

final class RubricaAlfabetizacaoSchemaTest extends TwoMunicipalityTestCase
{
    private const VERSIONS = 'literacy_rubric_versions';

    private const LEVELS = 'literacy_rubric_levels';

    public function test_catalogo_da_rede_dominios_publicacao_e_imutabilidade(): void
    {
        $this->tenant(function (Connection $db): void {
            $this->assertFalse($db->getSchemaBuilder()->hasColumn(self::VERSIONS, 'school_id'));
            $actor = $this->auditFixtureUser->id;
            $id = (string) Str::uuid();
            $row = ['id' => $id, 'version' => 1, 'created_by' => $actor];
            foreach ([
                ['version' => 0], ['status' => 'published'], ['status' => 'invalid'],
                ['published_by' => $actor], ['published_at' => now()],
            ] as $change) {
                $this->denied($db, fn () => $db->table(self::VERSIONS)->insert([...$row, ...$change]), '23514');
            }
            $db->table(self::VERSIONS)->insert([...$row, 'created_at' => '2000-01-01 00:00:00+00']);
            $draft = $db->table(self::VERSIONS)->sole();
            $this->assertSame('draft', $draft->status);
            $this->assertNotSame('2000', substr($draft->created_at, 0, 4));
            $this->assertNull($draft->published_by);
            $this->assertNull($draft->published_at);
            $this->denied($db, fn () => $db->table(self::VERSIONS)->insert([...$row, 'id' => (string) Str::uuid()]), '23505');
            $publish = fn (array $change = []) => $db->table(self::VERSIONS)->where('id', $id)
                ->update(['status' => 'published', 'published_by' => $actor, ...$change]);
            $this->denied($db, fn () => $publish(), '23514');
            $level = ['rubric_version_id' => $id, 'domain_code' => 1, 'level_code' => 1, 'label' => 'Nível fictício', 'description' => 'Critério fictício'];
            foreach ([
                ['domain_code' => 3], ['level_code' => -1], ['level_code' => 0],
                ['label' => 'Não observado'], ['label' => 'AB'], ['label' => ' ABC'], ['label' => 'ABC '],
                ['label' => "A\nBC"], ['label' => "A\x01BC"], ['description' => "A\rBC"], ['description' => "A\u{2028}BC"],
            ] as $change) {
                $this->denied($db, fn () => $db->table(self::LEVELS)->insert([...$level, ...$change]), '23514');
            }
            $this->denied($db, fn () => $db->table(self::LEVELS)->insert([...$level, 'rubric_version_id' => (string) Str::uuid()]), '23503');
            foreach ([1, 2] as $domain) {
                $db->table(self::LEVELS)->insert([...$level, 'domain_code' => $domain, 'level_code' => 0, 'label' => 'Não observado']);
            }
            $db->table(self::LEVELS)->insert($level);
            $this->denied($db, fn () => $publish(), '23514');
            $db->table(self::LEVELS)->insert([...$level, 'domain_code' => 2]);
            $this->denied($db, fn () => $db->table(self::LEVELS)->where('rubric_version_id', $id)->update(['label' => 'Outro nível']), '23514');
            $this->denied($db, fn () => $db->table(self::LEVELS)->where('rubric_version_id', $id)->delete(), '23514');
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
            $this->denied($db, fn () => $db->table(self::LEVELS)->insert([...$level, 'level_code' => 2]), '23514');
            $this->assertSame(4, $db->table(self::LEVELS)->count());
            $this->assertEquals($published, $db->table(self::VERSIONS)->sole());
        });
    }

    public function test_reversao_vazia_e_bloqueio_de_rascunho_sem_alterar_legado(): void
    {
        $this->tenant(function (Connection $db): void {
            $migration = require database_path('migrations/tenant/2026_12_09_000087_create_literacy_observations.php');
            $schema = $db->getSchemaBuilder();
            $before = $schema->getColumnListing('literacy_assessments');
            $migration->down();
            $this->assertFalse($schema->hasTable(self::VERSIONS));
            $this->assertFalse($schema->hasTable(self::LEVELS));
            $this->assertFalse($schema->hasTable('literacy_observation_versions'));
            $this->assertSame($before, $schema->getColumnListing('literacy_assessments'));
            $migration->up();
            $this->assertSame($before, $schema->getColumnListing('literacy_assessments'));
            $this->assertSame(0, $db->table(self::VERSIONS)->count());
            $db->table(self::VERSIONS)->insert([
                'id' => (string) Str::uuid(), 'version' => 1, 'created_by' => $this->auditFixtureUser->id,
            ]);
            $this->denied($db, fn () => $migration->down(), '23514');
            $this->assertSame(1, $db->table(self::VERSIONS)->count());
        });
    }

    public function test_publicacao_e_inclusao_disputam_a_mesma_linha_em_duas_conexoes(): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $db = DB::connection('tenant');
            $this->assertSame(0, $db->table(self::VERSIONS)->count());
            $this->assertSame(0, $db->table(self::LEVELS)->count());
            $this->assertSame(0, $db->table('literacy_observation_versions')->count());
            config()->set('database.connections.rubric_concurrent', $db->getConfig());
            DB::purge('rubric_concurrent');
            $second = DB::connection('rubric_concurrent');
            try {
                $second->statement("SET lock_timeout = '150ms'");
                $id = (string) Str::uuid();
                $actor = $this->auditFixtureUser->id;
                $db->transaction(function () use ($db, $id, $actor): void {
                    $db->table(self::VERSIONS)->insert(['id' => $id, 'version' => 1, 'created_by' => $actor]);
                    foreach ([1, 2] as $domain) {
                        foreach ([0, 1] as $code) {
                            $db->table(self::LEVELS)->insert([
                                'rubric_version_id' => $id, 'domain_code' => $domain, 'level_code' => $code,
                                'label' => $code === 0 ? 'Não observado' : 'Nível fictício', 'description' => 'Critério fictício',
                            ]);
                        }
                    }
                });
                $item = ['rubric_version_id' => $id, 'domain_code' => 1, 'level_code' => 2, 'label' => 'Outro nível', 'description' => 'Critério fictício'];
                $db->beginTransaction();
                $db->table(self::VERSIONS)->where('id', $id)->update(['status' => 'published', 'published_by' => $actor]);
                $this->denied($second, fn () => $second->table(self::LEVELS)->insert($item), '55P03');
                $db->commit();
                $this->denied($second, fn () => $second->table(self::LEVELS)->insert($item), '23514');
                $this->assertSame(4, $db->table(self::LEVELS)->count());
            } finally {
                if ($db->transactionLevel() > 0) {
                    $db->rollBack();
                }
                DB::purge('rubric_concurrent');
                // Somente bases descartáveis validadas no setUp e tabelas inicialmente vazias.
                $db->statement('TRUNCATE TABLE literacy_observation_versions, literacy_rubric_levels, literacy_rubric_versions');
            }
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
