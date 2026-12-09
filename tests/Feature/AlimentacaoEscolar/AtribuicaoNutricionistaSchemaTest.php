<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

final class AtribuicaoNutricionistaSchemaTest extends TwoMunicipalityTestCase
{
    private const ASSIGNMENTS = 'pnae_nutritionist_assignments';

    private const SCHOOLS = 'pnae_nutritionist_assignment_schools';

    public function test_dominio_identificadores_vinculo_direto_e_marcas_de_criacao(): void
    {
        $this->tenant(function (Connection $db): void {
            $this->assertSame(0, $db->table(self::ASSIGNMENTS)->count());
            $this->assertSame(0, $db->table(self::SCHOOLS)->count());
            $row = $this->row();
            foreach ([
                ['assignment_type' => 0], ['assignment_type' => 4],
                ['crn_region' => 0], ['crn_region' => 21],
                ['direct_individual_employment' => false],
                ['valid_until' => '2027-05-01'],
                ['credential_valid_until' => '2027-03-31'],
            ] as $changes) {
                $this->denied($db, fn () => $db->table(self::ASSIGNMENTS)->insert([...$row, ...$changes]), '23514');
            }
            foreach (['crn_number', 'credential_number', 'designation_reference'] as $field) {
                foreach (['', ' X123', 'X123 ', "X\n123", "X\r123", "X\t123", "X\x01 123"] as $bad) {
                    $this->denied($db, fn () => $db->table(self::ASSIGNMENTS)->insert([...$row, $field => $bad]), '23514');
                }
            }
            $this->denied($db, fn () => $db->table(self::ASSIGNMENTS)->insert([...$row, 'designation_reference' => 'AB']), '23514');
            $this->denied($db, fn () => $db->table(self::ASSIGNMENTS)->insert([...$row, 'recorded_by' => null]), '23502');
            $db->table(self::ASSIGNMENTS)->insert([
                ...$row, 'recorded_at' => '2000-01-01 00:00:00+00',
                'creation_xact' => '1', 'creation_transaction_at' => '2000-01-01 00:00:00+00',
            ]);
            $marker = $db->selectOne(<<<'SQL'
                SELECT CAST(creation_xact = pg_current_xact_id()
                    AND creation_transaction_at = transaction_timestamp()
                    AND recorded_at >= transaction_timestamp() AS integer) AS own_transaction
                FROM pnae_nutritionist_assignments WHERE id = ?
                SQL, [$row['id']]);
            $this->assertSame(1, (int) $marker->own_transaction);

            // Tipos QT não exigem a declaração verdadeira. O documento deve
            // valer no início; a validade em cada confirmação é do N02c.
            $qt = $this->row(['assignment_type' => 2, 'direct_individual_employment' => false, 'crn_region' => 20, 'credential_valid_until' => '2027-04-01']);
            $db->table(self::ASSIGNMENTS)->insert($qt);
            $this->assertSame(2, $db->table(self::ASSIGNMENTS)->count());
        });
    }

    public function test_rt_unico_sobreposicao_por_pessoa_tipo_e_fronteiras(): void
    {
        $this->tenant(function (Connection $db): void {
            $rt = $this->row();
            $db->table(self::ASSIGNMENTS)->insert($rt);
            $this->denied($db, fn () => $db->table(self::ASSIGNMENTS)->insert($this->row(['valid_from' => '2027-05-01'])), '23P01');
            $qt = $this->row(['user_id' => $rt['user_id'], 'assignment_type' => 2]);
            $db->table(self::ASSIGNMENTS)->insert($qt);
            $this->denied($db, fn () => $db->table(self::ASSIGNMENTS)->insert($this->row(['user_id' => $rt['user_id'], 'assignment_type' => 2])), '23P01');
            $db->table(self::ASSIGNMENTS)->insert($this->row(['user_id' => $rt['user_id'], 'assignment_type' => 3]));
            $db->table(self::ASSIGNMENTS)->insert($this->row(['assignment_type' => 2]));

            $update = fn (array $values) => $db->table(self::ASSIGNMENTS)->where('id', $rt['id'])->update($values);
            foreach ([
                ['user_id' => (string) Str::uuid()],
                ['assignment_type' => 2],
                ['crn_region' => 2],
                ['crn_number' => '999'],
                ['credential_number' => 'ART-999'],
                ['credential_valid_until' => '2029-01-01'],
                ['designation_reference' => 'Ato 999'],
                ['direct_individual_employment' => false],
                ['valid_from' => '2027-03-01'],
                ['recorded_by' => (string) Str::uuid()],
                ['recorded_at' => '2000-01-01 00:00:00+00'],
                ['creation_xact' => '1'],
                ['creation_transaction_at' => '2000-01-01 00:00:00+00'],
            ] as $change) {
                $this->denied($db, fn () => $update(['valid_until' => '2027-06-01', ...$change]), '23514');
            }
            $this->denied($db, fn () => $update(['valid_until' => '2027-03-31']), '23514');
            $this->denied($db, fn () => $db->table(self::ASSIGNMENTS)->where('id', $rt['id'])->delete(), '23514');
            $this->assertSame(1, $update(['valid_until' => '2027-06-01']));
            $this->denied($db, fn () => $update(['valid_until' => null]), '23514');
            $this->denied($db, fn () => $update(['valid_until' => '2027-06-02']), '23514');
            $this->denied($db, fn () => $db->table(self::ASSIGNMENTS)->where('id', $rt['id'])->delete(), '23514');
            $this->denied($db, fn () => $db->table(self::ASSIGNMENTS)->insert($this->row(['valid_from' => '2027-05-31'])), '23P01');
            $next = $this->row(['valid_from' => '2027-06-01']);
            $db->table(self::ASSIGNMENTS)->insert($next);
            $db->table(self::ASSIGNMENTS)->where('id', $next['id'])->update(['valid_until' => '2027-06-01']);
            $db->table(self::ASSIGNMENTS)->insert($this->row(['valid_from' => '2027-06-01']));
            $this->assertSame(6, $db->table(self::ASSIGNMENTS)->count());
        });
    }

    public function test_escolas_somente_qt_na_transacao_de_criacao(): void
    {
        $this->tenant(function (Connection $db): void {
            $rt = $this->row();
            $qt = $this->row(['assignment_type' => 2]);
            $infantil = $this->row(['assignment_type' => 3]);
            $db->table(self::ASSIGNMENTS)->insert([$rt, $qt, $infantil]);
            $item = ['assignment_id' => $qt['id'], 'school_id' => self::ESCOLA_A1];
            $this->denied($db, fn () => $db->table(self::SCHOOLS)->insert([...$item, 'assignment_id' => $rt['id']]), '23514');
            $this->denied($db, fn () => $db->table(self::SCHOOLS)->insert([...$item, 'assignment_id' => (string) Str::uuid()]), '23503');
            $this->denied($db, fn () => $db->table(self::SCHOOLS)->insert([...$item, 'school_id' => (string) Str::uuid()]), '23503');
            $db->transaction(fn () => $db->table(self::SCHOOLS)->insert($item));
            $this->denied($db, fn () => $db->table(self::SCHOOLS)->insert($item), '23505');
            $db->table(self::SCHOOLS)->insert([...$item, 'assignment_id' => $infantil['id']]);
            $this->denied($db, fn () => $db->table(self::SCHOOLS)->where('assignment_id', $qt['id'])->update(['school_id' => self::ESCOLA_A2]), '23514');
            $this->denied($db, fn () => $db->table(self::SCHOOLS)->where('assignment_id', $qt['id'])->delete(), '23514');
            $db->table(self::ASSIGNMENTS)->where('id', $qt['id'])->update(['valid_until' => '2027-05-01']);
            $this->denied($db, fn () => $db->table(self::SCHOOLS)->insert([...$item, 'school_id' => self::ESCOLA_A2]), '23514');
            $this->assertSame(2, $db->table(self::SCHOOLS)->count());
        });
    }

    public function test_escola_nao_pode_ser_acrescentada_em_transacao_posterior(): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $db = DB::connection('tenant');
            $this->assertSame(0, $db->table(self::ASSIGNMENTS)->count());
            $this->assertSame(0, $db->table(self::SCHOOLS)->count());
            try {
                $row = $this->row(['assignment_type' => 2]);
                $db->transaction(fn () => $db->table(self::ASSIGNMENTS)->insert($row));
                $this->denied($db, fn () => $db->table(self::SCHOOLS)->insert([
                    'assignment_id' => $row['id'], 'school_id' => self::ESCOLA_A1,
                ]), '23514');
                $this->assertSame(0, $db->table(self::SCHOOLS)->count());
            } finally {
                // Apenas as duas tabelas inicialmente vazias da base
                // descartável validada pelo setUp; sem CASCADE. O papel
                // web não possui TRUNCATE e os triggers não são desativados.
                $db->statement('TRUNCATE TABLE pnae_nutritionist_assignment_schools, pnae_nutritionist_assignments');
            }
        });
    }

    public function test_concorrencia_real_rt_e_mesma_pessoa_tipo(): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $db = DB::connection('tenant');
            config()->set('database.connections.pnae_concurrent', $db->getConfig());
            DB::purge('pnae_concurrent');
            $second = DB::connection('pnae_concurrent');
            try {
                $second->statement("SET lock_timeout = '150ms'");
                foreach ([1, 2] as $type) {
                    $row = $this->row(['assignment_type' => $type]);
                    $other = $this->row(['assignment_type' => $type, 'user_id' => $type === 1 ? (string) Str::uuid() : $row['user_id']]);
                    $db->beginTransaction();
                    $db->table(self::ASSIGNMENTS)->insert($row);
                    $this->denied($second, fn () => $second->table(self::ASSIGNMENTS)->insert($other), '55P03');
                    // Não persistir fixtures de tabelas que proíbem DELETE.
                    $db->rollBack();
                    $second->beginTransaction();
                    $second->table(self::ASSIGNMENTS)->insert($other);
                    $second->rollBack();
                }
                $this->assertSame(0, $db->table(self::ASSIGNMENTS)->count());
            } finally {
                if ($db->transactionLevel() > 0) {
                    $db->rollBack();
                }
                if ($second->transactionLevel() > 0) {
                    $second->rollBack();
                }
                DB::purge('pnae_concurrent');
            }
        });
    }

    public function test_reversao_vazia_e_bloqueada_com_atribuicao_encerrada(): void
    {
        $this->tenant(function (Connection $db): void {
            $migration = require database_path('migrations/tenant/2026_12_09_000085_create_pnae_nutritionist_assignments.php');
            $schema = $db->getSchemaBuilder();
            $migration->down();
            $this->assertFalse($schema->hasTable(self::ASSIGNMENTS));
            $this->assertFalse($schema->hasTable(self::SCHOOLS));
            $this->assertTrue($schema->hasTable('student_meal_orientations'));
            $this->assertFalse($schema->hasColumn('student_meal_orientations', 'confirmation_basis'));
            $this->assertTrue($schema->hasTable('student_special_education_state_versions'));
            $migration->up();
            $this->assertTrue($schema->hasTable(self::ASSIGNMENTS));
            $this->assertTrue($schema->hasColumn('student_meal_orientations', 'confirmation_document_date'));
            $row = $this->row(['assignment_type' => 2]);
            $db->table(self::ASSIGNMENTS)->insert($row);
            $db->table(self::SCHOOLS)->insert(['assignment_id' => $row['id'], 'school_id' => self::ESCOLA_A1]);
            $this->denied($db, fn () => $migration->down(), '23514');
            $db->table(self::ASSIGNMENTS)->where('id', $row['id'])->update(['valid_until' => '2027-05-01']);
            $this->denied($db, fn () => $migration->down(), '23514');
            $this->assertSame(1, $db->table(self::ASSIGNMENTS)->count());
            $this->assertSame(1, $db->table(self::SCHOOLS)->count());
        });
    }

    private function row(array $changes = []): array
    {
        return [
            'id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(),
            'assignment_type' => 1, 'crn_region' => 8, 'crn_number' => '900001',
            'credential_number' => 'ART-900001', 'credential_valid_until' => '2027-12-31',
            'designation_reference' => 'Portaria fictícia 001', 'direct_individual_employment' => true,
            'valid_from' => '2027-04-01', 'recorded_by' => $this->auditFixtureUser->id, ...$changes,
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

    private function denied(Connection $db, callable $operation, string $state): void
    {
        try {
            $db->transaction($operation);
            $this->fail('Operação indevida aceita.');
        } catch (QueryException $exception) {
            $this->assertSame($state, $exception->getCode());
        }
    }
}
