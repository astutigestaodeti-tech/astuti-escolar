<?php

namespace Tests\Feature\Documents;

use App\Models\Tenant\ArchiveDocument;
use App\Models\Tenant\ArchiveDocumentVersion;
use App\Models\Tenant\ArchiveOriginal;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class ArchiveCatalogTest extends TwoMunicipalityTestCase
{
    private const MIGRATION = 'migrations/tenant/2026_12_04_000080_create_archive_catalog.php';

    public function test_escopo_composto_ano_opcional_e_restricao_dos_pais(): void
    {
        $this->tenant(function (): void {
            $a = $this->custody(self::ESCOLA_A1, 2027);
            $b = $this->custody(self::ESCOLA_A2, 2028);
            $attributes = $this->document($a);
            $document = ArchiveDocument::query()->create($attributes);
            $other = ArchiveDocument::query()->create($this->document($b));
            $withoutYear = ArchiveDocument::query()->create([
                ...$attributes, 'id' => $this->uuid(), 'school_year_id' => null,
            ]);
            $this->assertNull($withoutYear->school_year_id);

            foreach ([
                ['school_id' => $b->school_id],
                ['student_id' => $b->student_id],
                ['school_year_id' => $b->school_year_id],
                ['school_year_id' => null, 'school_id' => $b->school_id],
                ['school_year_id' => null, 'student_id' => $b->student_id],
            ] as $override) {
                $this->denied(fn () => ArchiveDocument::query()->create([
                    ...$attributes, 'id' => $this->uuid(), ...$override,
                ]), '23503');
            }

            $original = ArchiveOriginal::query()->create($this->original($document));
            $otherOriginal = ArchiveOriginal::query()->create($this->original($other));
            $this->denied(fn () => ArchiveOriginal::query()->create([
                ...$this->original($document), 'school_id' => $other->school_id,
            ]), '23503');
            $this->denied(fn () => ArchiveOriginal::query()->create([
                ...$this->original($document), 'student_id' => $other->student_id,
            ]), '23503');
            $this->denied(fn () => ArchiveDocumentVersion::query()->create($this->version($document, $otherOriginal)), '23503');
            $this->denied(fn () => ArchiveDocumentVersion::query()->create([
                ...$this->version($document, $original), 'student_id' => $other->student_id,
            ]), '23503');
            $this->denied(fn () => ArchiveDocumentVersion::query()->create([
                ...$this->version($document, $original), 'school_id' => $other->school_id,
            ]), '23503');

            $version = ArchiveDocumentVersion::query()->create($this->version($document, $original));
            $this->assertSame($document->id, $version->document->id);
            $this->assertSame($original->id, $version->original->id);
            $db = DB::connection('tenant');
            $this->denied(fn () => $db->table('archive_originals')->where('id', $original->id)->delete(), '23503');
            $this->denied(fn () => $db->table('archive_documents')->where('id', $document->id)->delete(), '23503');
            $this->denied(fn () => $db->table('student_enrollments')->where('id', $a->id)->delete(), '23503');
        });
    }

    public function test_checks_versoes_sequenciais_e_transicoes_sem_alterar_metadados(): void
    {
        $this->tenant(function (): void {
            $entry = $this->custody(self::ESCOLA_A1, 2027);
            foreach ([
                ['series' => 'other'],
                ['status' => 'archived'],
                ['source_type' => 'unknown'],
                ['origin_year_from' => 2025, 'origin_year_until' => 2024],
            ] as $override) {
                $this->denied(fn () => ArchiveDocument::query()->create([...$this->document($entry), ...$override]), '23514');
            }
            $document = ArchiveDocument::query()->create($this->document($entry));
            foreach ([
                ['size_bytes' => 0],
                ['size_bytes' => -1],
                ['sha256' => str_repeat('A', 64)],
                ['sha256' => str_repeat('g', 64)],
                ['sha256' => str_repeat('a', 63)],
                ['mime_type' => 'arquivo'],
                ['status' => 'recovered'],
                ['status' => 'deleted'],
            ] as $override) {
                $this->denied(fn () => ArchiveOriginal::query()->create([...$this->original($document), ...$override]), '23514');
            }
            $original = ArchiveOriginal::query()->create($this->original($document));
            $another = ArchiveOriginal::query()->create($this->original($document));
            // Duplicidade de bytes não elimina nem impede preservar outra recepção.
            $this->assertSame($original->sha256, $another->sha256);
            $this->assertNotSame($original->storage_key, $another->storage_key);
            $this->assertArrayNotHasKey('storage_key', $original->toArray());
            $this->assertArrayNotHasKey('sha256', $original->toArray());

            foreach ([
                ['version_number' => 0],
                ['version_number' => 1, 'reason_code' => 'new_capture'],
                ['status' => 'confirmed'],
                ['source_type' => 'unknown'],
            ] as $override) {
                $this->denied(fn () => ArchiveDocumentVersion::query()->create([
                    ...$this->version($document, $original), ...$override,
                ]), '23514');
            }
            $this->denied(fn () => ArchiveDocumentVersion::query()->create($this->version($document, $original, 2)), '23503');
            $first = ArchiveDocumentVersion::query()->create($this->version($document, $original));
            $this->denied(fn () => ArchiveDocumentVersion::query()->create($this->version($document, $another)), '23505');
            $this->denied(fn () => ArchiveDocumentVersion::query()->create($this->version($document, $original, 2)), '23505');
            $this->denied(fn () => ArchiveDocumentVersion::query()->create($this->version($document, $another, 3)), '23503');

            $db = DB::connection('tenant');
            $originals = fn () => $db->table('archive_originals')->where('id', $original->id);
            $versions = fn () => $db->table('archive_document_versions')->where('id', $first->id);
            $documents = fn () => $db->table('archive_documents')->where('id', $document->id);
            foreach ([
                ['sha256' => str_repeat('b', 64)],
                ['size_bytes' => 2],
                ['storage_key' => $this->uuid()],
                ['received_at' => '2027-01-01 10:00:00'],
            ] as $override) {
                $this->denied(fn () => $originals()->update($override), '23514');
            }
            foreach ([
                ['version_number' => 4],
                ['source_type' => 'digital_received'],
                ['received_by' => $this->uuid()],
                ['original_id' => $another->id],
                ['status' => 'superseded'],
            ] as $override) {
                $this->denied(fn () => $versions()->update($override), '23514');
            }
            $this->denied(fn () => $documents()->update(['student_id' => $this->uuid()]), '23514');
            $this->denied(fn () => $originals()->update(['status' => 'recovered']), '23514');

            $this->assertSame(1, $originals()->update(['status' => 'available']));
            $this->assertSame(1, $originals()->update(['status' => 'integrity_mismatch']));
            $this->denied(fn () => $originals()->update(['status' => 'available']), '23514');
            $this->assertSame(1, $originals()->update(['status' => 'recovered']));
            $this->assertSame(1, $versions()->update(['status' => 'review_divergent']));
            $this->assertSame(1, $versions()->update(['status' => 'confirmed']));
            $second = ArchiveDocumentVersion::query()->create($this->version($document, $another, 2));
            $this->assertSame(1, $versions()->update(['status' => 'superseded']));
            $this->denied(fn () => $versions()->update(['status' => 'confirmed']), '23514');
            $this->assertSame(1, $documents()->update(['status' => 'archived']));
            $this->denied(fn () => $documents()->update(['status' => 'active']), '23514');
            $this->assertSame(1, $second->fresh()->previous_version_number);
            $this->assertSame(2, ArchiveOriginal::query()->count());
            $this->assertSame(2, ArchiveDocumentVersion::query()->count());
        });
    }

    public function test_duas_conexoes_nao_gravam_a_mesma_versao_simultaneamente(): void
    {
        $this->tenant(function (): void {
            $document = ArchiveDocument::query()->create($this->document($this->custody(self::ESCOLA_A1, 2027)));
            $original = ArchiveOriginal::query()->create($this->original($document));
            $first = ArchiveOriginal::query()->create($this->original($document));
            $second = ArchiveOriginal::query()->create($this->original($document));
            ArchiveDocumentVersion::query()->create($this->version($document, $original));

            $db = DB::connection('tenant');
            config()->set('database.connections.archive_concurrent', $db->getConfig());
            DB::purge('archive_concurrent');
            $concurrent = DB::connection('archive_concurrent');
            try {
                $concurrent->statement("SET lock_timeout = '150ms'");
                $db->beginTransaction();
                $db->table('archive_document_versions')->insert($this->version($document, $first, 2));
                $attempt = $this->version($document, $second, 2);
                $this->denied(fn () => $concurrent->table('archive_document_versions')->insert($attempt), '55P03');
                $db->commit();
                $this->denied(fn () => $concurrent->table('archive_document_versions')->insert($attempt), '23505');
                $concurrent->table('archive_document_versions')->insert($this->version($document, $second, 3));
                $this->assertSame([1, 2, 3], ArchiveDocumentVersion::query()->orderBy('version_number')->pluck('version_number')->all());
                $this->assertSame(3, ArchiveOriginal::query()->count());
            } finally {
                if ($db->transactionLevel() > 0) {
                    $db->rollBack();
                }
                DB::purge('archive_concurrent');
                config()->set('database.connections.archive_concurrent', null);
            }
        });
    }

    public function test_migration_reversivel_quando_vazia_e_recusa_perda_de_acervo(): void
    {
        $this->tenant(function (): void {
            $entry = $this->custody(self::ESCOLA_A1, 2027);
            $db = DB::connection('tenant');
            $migration = require database_path(self::MIGRATION);
            // A 000097 referencia o escopo de matrícula criado pela 000080;
            // reverter na ordem inversa, como o migrate:rollback faria.
            $eja = require database_path('migrations/tenant/2026_12_11_000097_create_student_eja_completion_versions.php');
            $before = [];
            foreach (['schools', 'students', 'school_years', 'student_enrollments', 'enrollment_class_allocations', 'issued_documents', 'audit_logs'] as $table) {
                $before[$table] = $db->table($table)->orderBy('id')->get()->all();
            }
            $db->transaction(function () use ($migration, $eja, $before, $db): void {
                $eja->down();
                $migration->down();
                foreach (['archive_documents', 'archive_originals', 'archive_document_versions'] as $table) {
                    $this->assertFalse(Schema::connection('tenant')->hasTable($table));
                }
                $migration->up();
                $eja->up();
                foreach ($before as $table => $rows) {
                    $this->assertEquals($rows, $db->table($table)->orderBy('id')->get()->all());
                }
                foreach (['archive_documents', 'archive_originals', 'archive_document_versions'] as $table) {
                    $this->assertTrue(Schema::connection('tenant')->hasTable($table));
                    $this->assertSame(0, $db->table($table)->count());
                }
            });

            $document = ArchiveDocument::query()->create($this->document($entry));
            $this->denied(fn () => $db->transaction(fn () => $migration->down()), '23514');
            $this->assertSame($document->id, ArchiveDocument::query()->sole()->id);
        });
    }

    private function denied(callable $operation, string $state): void
    {
        try {
            $operation();
            $this->fail('Operação incompatível aceita.');
        } catch (QueryException $exception) {
            $this->assertSame($state, $exception->getCode());
        }
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function uuid(): string
    {
        return (string) Str::uuid();
    }

    private function custody(string $school, int $year): StudentEnrollment
    {
        $academicYear = SchoolYear::query()->create([
            'id' => $this->uuid(), 'year' => $year,
            'start_date' => $year.'-02-01', 'end_date' => $year.'-12-17', 'status' => 'active',
        ]);
        $student = Student::query()->create(['id' => $this->uuid(), 'full_name' => 'Estudante Fictício da Silva']);

        return StudentEnrollment::query()->create([
            'id' => $this->uuid(), 'student_id' => $student->id, 'school_id' => $school,
            'school_year_id' => $academicYear->id, 'status' => 'active', 'started_at' => $year.'-02-01',
        ]);
    }

    private function document(StudentEnrollment $entry): array
    {
        return [
            'id' => $this->uuid(), 'school_id' => $entry->school_id, 'student_id' => $entry->student_id,
            'custody_enrollment_id' => $entry->id, 'school_year_id' => $entry->school_year_id,
            'source_type' => 'physical_scan', 'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(),
        ];
    }

    private function original(ArchiveDocument $document): array
    {
        return [
            'id' => $this->uuid(), 'document_id' => $document->id, 'school_id' => $document->school_id,
            'student_id' => $document->student_id, 'storage_key' => $this->uuid(),
            'mime_type' => 'application/pdf', 'size_bytes' => 100, 'sha256' => str_repeat('a', 64), 'received_at' => now(),
        ];
    }

    private function version(ArchiveDocument $document, ArchiveOriginal $original, int $number = 1): array
    {
        return [
            'id' => $this->uuid(), 'document_id' => $document->id, 'school_id' => $document->school_id,
            'student_id' => $document->student_id, 'original_id' => $original->id, 'version_number' => $number,
            'received_at' => now(), 'received_by' => $this->auditFixtureUser->id, 'source_type' => 'physical_scan',
            'reason_code' => $number > 1 ? 'new_capture' : null,
        ];
    }
}
