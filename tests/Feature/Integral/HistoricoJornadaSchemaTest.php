<?php

namespace Tests\Feature\Integral;

use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class HistoricoJornadaSchemaTest extends TwoMunicipalityTestCase
{
    private const VERSIONS = 'school_class_schedule_versions';

    private const INTERVALS = 'school_class_schedule_intervals';

    public function test_escopo_composto_e_validacao_de_intervalos_diarios(): void
    {
        $this->tenantTransaction(function (Connection $db): void {
            [$version, $otherClass, $otherYear] = $this->fixture($db);
            $this->assertSame(0, $db->table(self::VERSIONS)->count());
            $this->assertSame(0, $db->table(self::INTERVALS)->count());
            foreach ([
                ['school_id' => self::ESCOLA_A2],
                ['school_year_id' => $otherYear],
                ['school_class_id' => (string) Str::uuid()],
            ] as $change) {
                $this->denied($db, fn () => $db->table(self::VERSIONS)->insert($this->newVersion($version, $change)), '23503');
            }
            foreach ([
                ['mediation' => 0],
                ['mediation' => 4],
                ['reason' => '   '],
                ['valid_until' => '2027-03-31'],
            ] as $change) {
                $this->denied($db, fn () => $db->table(self::VERSIONS)->insert($this->newVersion($version, $change)), '23514');
            }
            $this->denied($db, fn () => $db->table(self::VERSIONS)->insert($this->newVersion($version, ['recorded_by' => null])), '23502');

            // Desconhecido não vira falso; o controle de transação não é
            // escolhido pelo chamador, mesmo que forneça ambas as colunas.
            $db->table(self::VERSIONS)->insert([
                ...$version, 'creation_xact' => '1', 'creation_transaction_at' => '2000-01-01 00:00:00+00',
            ]);
            $stored = $db->table(self::VERSIONS)->where('id', $version['id'])->first();
            $this->assertNull($stored->mediation);
            $this->assertNull($stored->alternance);
            $this->assertSame(1, (int) $db->selectOne(<<<'SQL'
                SELECT CAST(creation_xact = pg_current_xact_id()
                    AND creation_transaction_at = transaction_timestamp() AS integer) AS own_transaction
                FROM school_class_schedule_versions WHERE id = ?
                SQL, [$version['id']])->own_transaction);

            $interval = $this->interval($version);
            $db->table(self::INTERVALS)->insert($interval);
            $db->table(self::INTERVALS)->insert([...$interval, 'start_minute' => 480, 'end_minute' => 1440]);
            $db->table(self::INTERVALS)->insert([...$interval, 'weekday' => 7, 'start_minute' => 0, 'end_minute' => 1440]);
            // Mesmo xid de topo após um savepoint; dia e versão são independentes.
            $db->transaction(fn () => $db->table(self::INTERVALS)->insert([...$interval, 'weekday' => 2]));
            $this->assertSame(4, $db->table(self::INTERVALS)->count());

            foreach ([
                ['weekday' => 0],
                ['weekday' => 8],
                ['start_minute' => -5],
                ['end_minute' => 1445],
                ['start_minute' => 401],
                ['end_minute' => 481],
                ['start_minute' => 480, 'end_minute' => 480],
                ['start_minute' => 485, 'end_minute' => 480],
            ] as $change) {
                $this->denied($db, fn () => $db->table(self::INTERVALS)->insert([
                    ...$interval, 'weekday' => 3, ...$change,
                ]), '23514');
            }
            $this->denied($db, fn () => $db->table(self::INTERVALS)->insert([
                ...$interval, 'weekday' => 3, 'school_class_id' => $otherClass,
            ]), '23503');
            $this->denied($db, fn () => $db->table(self::INTERVALS)->insert([
                ...$interval, 'weekday' => 3, 'version_id' => (string) Str::uuid(),
            ]), '23503');
            $this->denied($db, fn () => $db->table(self::INTERVALS)->insert([
                ...$interval, 'start_minute' => 450, 'end_minute' => 500,
            ]), '23P01');
            $this->denied($db, fn () => $db->table(self::INTERVALS)->insert($interval), ['23505', '23P01']);
            $this->denied($db, fn () => $db->table(self::INTERVALS)->where('version_id', $version['id'])->update([
                'end_minute' => 600,
            ]), '23514');
            $this->denied($db, fn () => $db->table(self::VERSIONS)->where('id', $version['id'])->delete(), '23503');
            $this->denied($db, fn () => $db->table('school_classes')->where('id', $version['school_class_id'])->delete(), '23503');
        });
    }

    public function test_vigencias_semiabertas_imutabilidade_e_versao_encerrada(): void
    {
        $this->tenantTransaction(function (Connection $db): void {
            [$version, $otherClass] = $this->fixture($db);
            $db->table(self::VERSIONS)->insert($version);
            $db->table(self::INTERVALS)->insert($this->interval($version));
            $this->denied($db, fn () => $db->table(self::VERSIONS)->insert($this->newVersion($version, [
                'valid_from' => '2027-04-15', 'valid_until' => '2027-06-01',
            ])), '23P01');
            $this->denied($db, fn () => $db->table(self::VERSIONS)->insert($this->newVersion($version, [
                'valid_from' => '2027-05-01',
            ])), ['23505', '23P01']);
            $other = $this->newVersion($version, ['school_class_id' => $otherClass, 'school_id' => self::ESCOLA_A2]);
            $db->table(self::VERSIONS)->insert($other);
            $db->table(self::INTERVALS)->insert($this->interval($other));
            foreach ([
                ['mediation' => 1, 'valid_until' => '2027-05-01'],
                ['creation_xact' => '1', 'valid_until' => '2027-05-01'],
                ['creation_transaction_at' => '2000-01-01 00:00:00+00', 'valid_until' => '2027-05-01'],
                ['valid_until' => '2027-03-31'],
            ] as $change) {
                $this->denied($db, fn () => $db->table(self::VERSIONS)->where('id', $version['id'])->update($change), '23514');
            }
            $this->assertSame(1, $db->table(self::VERSIONS)->where('id', $version['id'])->update([
                'valid_until' => '2027-05-01',
            ]));
            $this->denied($db, fn () => $db->table(self::INTERVALS)->insert([
                ...$this->interval($version), 'weekday' => 3,
            ]), '23514');
            foreach ([null, '2027-06-01'] as $end) {
                $this->denied($db, fn () => $db->table(self::VERSIONS)->where('id', $version['id'])->update([
                    'valid_until' => $end,
                ]), '23514');
            }
            $next = $this->newVersion($version, ['valid_from' => '2027-05-01', 'mediation' => 1, 'alternance' => false]);
            $db->table(self::VERSIONS)->insert($next);
            $db->table(self::INTERVALS)->insert($this->interval($next));
            $atDate = fn (string $date) => $db->table(self::VERSIONS)->where('school_class_id', $version['school_class_id'])
                ->where('valid_from', '<=', $date)
                ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>', $date))
                ->pluck('id')->all();
            $this->assertSame([], $atDate('2027-03-31'));
            $this->assertSame([$version['id']], $atDate('2027-04-01'));
            $this->assertSame([$version['id']], $atDate('2027-04-30'));
            $this->assertSame([$next['id']], $atDate('2027-05-01'));
            // Mesmo dia de encerramento: intervalo vazio, como a 000079.
            $db->table(self::VERSIONS)->where('id', $next['id'])->update(['valid_until' => '2027-05-01']);
            $this->assertSame([], $atDate('2027-05-01'));
        });
    }

    public function test_versao_aberta_de_transacao_anterior_nao_recebe_intervalos(): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $db = DB::connection('tenant');
            try {
                $version = $db->transaction(function () use ($db): array {
                    [$version] = $this->fixture($db);
                    $db->table(self::VERSIONS)->insert($version);
                    $db->table(self::INTERVALS)->insert($this->interval($version));

                    return $version;
                });
                $this->assertNull($db->table(self::VERSIONS)->where('id', $version['id'])->value('valid_until'));
                $this->denied($db, fn () => $db->table(self::INTERVALS)->insert([
                    ...$this->interval($version), 'weekday' => 2,
                ]), '23514');
                $this->assertSame(1, $db->table(self::INTERVALS)->where('version_id', $version['id'])->count());
                // Encerramento em transação posterior continua permitido.
                $this->assertSame(1, $db->table(self::VERSIONS)->where('id', $version['id'])->update([
                    'valid_until' => '2027-05-01',
                ]));
            } finally {
                // Apenas fixtures da base descartável já validada no setUp.
                $db->table(self::INTERVALS)->delete();
                $db->table(self::VERSIONS)->delete();
                $this->limparBaseTenantDescartavel();
            }
        });
    }

    public function test_reversao_vazia_e_bloqueio_com_dados(): void
    {
        $this->tenantTransaction(function (Connection $db): void {
            $migration = require database_path('migrations/tenant/2026_12_08_000082_create_school_class_schedule_history.php');
            $schema = $db->getSchemaBuilder();
            $migration->down();
            $this->assertFalse($schema->hasTable(self::INTERVALS));
            $this->assertFalse($schema->hasTable(self::VERSIONS));
            $this->assertTrue($schema->hasTable('enrollment_class_allocations'));
            $this->assertTrue($schema->hasTable('enrollment_additional_participations'));
            $migration->up();
            $this->assertTrue($schema->hasTable(self::INTERVALS));
            $this->assertTrue($schema->hasTable(self::VERSIONS));

            [$version] = $this->fixture($db);
            $db->table(self::VERSIONS)->insert($version);
            $this->denied($db, fn () => $migration->down(), '23514');
            $this->assertSame(1, $db->table(self::VERSIONS)->where('id', $version['id'])->count());
            $this->assertTrue($schema->hasTable(self::INTERVALS));
            $db->table(self::INTERVALS)->insert($this->interval($version));
            $db->table(self::VERSIONS)->where('id', $version['id'])->update(['valid_until' => '2027-05-01']);
            $this->denied($db, fn () => $migration->down(), '23514');
            $this->assertSame(1, $db->table(self::INTERVALS)->where('version_id', $version['id'])->count());
            $this->assertTrue($schema->hasTable(self::VERSIONS));
        });
    }

    private function tenantTransaction(callable $callback): void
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

    private function fixture(Connection $db): array
    {
        $year = (string) Str::uuid();
        $otherYear = (string) Str::uuid();
        $class = (string) Str::uuid();
        $otherClass = (string) Str::uuid();
        $db->table('school_years')->insert([
            ['id' => $year, 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'planned'],
            ['id' => $otherYear, 'year' => 2028, 'start_date' => '2028-02-01', 'end_date' => '2028-12-17', 'status' => 'planned'],
        ]);
        foreach ([[$class, self::ESCOLA_A1], [$otherClass, self::ESCOLA_A2]] as [$id, $school]) {
            $db->table('school_classes')->insert([
                'id' => $id, 'school_id' => $school, 'school_year_id' => $year,
                'name' => 'Turma fictícia '.Str::random(8), 'stage' => 'Ensino Fundamental',
                'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
            ]);
        }

        return [[
            'id' => (string) Str::uuid(), 'school_class_id' => $class,
            'school_id' => self::ESCOLA_A1, 'school_year_id' => $year,
            'mediation' => null, 'alternance' => null,
            'valid_from' => '2027-04-01', 'valid_until' => null,
            'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(), 'reason' => 'Fixture fictícia',
        ], $otherClass, $otherYear];
    }

    private function interval(array $version): array
    {
        return [
            'version_id' => $version['id'], 'school_class_id' => $version['school_class_id'],
            'weekday' => 1, 'start_minute' => 400, 'end_minute' => 480,
        ];
    }

    private function newVersion(array $version, array $changes): array
    {
        return [...$version, 'id' => (string) Str::uuid(), ...$changes];
    }

    private function denied(Connection $db, callable $operation, string|array $states): void
    {
        try {
            $db->transaction($operation);
            $this->fail('Operação incompatível aceita.');
        } catch (QueryException $exception) {
            $this->assertContains($exception->getCode(), (array) $states);
        }
    }
}
