<?php

namespace Tests\Feature\Documents;

use App\Documents\TranscriptFingerprint;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class SchoolTranscriptViewAuditTest extends TwoMunicipalityTestCase
{
    public function test_audita_apenas_leitura_autorizada_de_via_com_hash_integro(): void
    {
        [$studentId, $validId, $invalidId] = $this->tenant(function (): array {
            $student = Student::query()->create([
                'id' => (string) Str::uuid(), 'full_name' => 'Estudante Fictício da Silva',
                'birth_date' => '2016-03-10',
            ]);
            $year = SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2027,
                'start_date' => '2027-02-01', 'end_date' => '2027-12-16', 'status' => 'active',
            ]);
            $entry = StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $student->id,
                'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id, 'status' => 'active',
            ]);
            $snapshot = [
                'header' => [
                    'municipality' => 'Município Fictício', 'issuer_school' => 'Unidade A', 'issuer_inep' => null,
                    'student' => $student->full_name, 'birth_date' => '10/03/2016', 'birthplace' => null,
                    'birth_state' => null, 'ra' => null, 'student_inep' => null,
                ],
                'years' => [[
                    'year' => 2026, 'stage' => 'Segundo ano', 'school' => 'Escola Fictícia',
                    'city' => 'Cidade Fictícia', 'state' => 'SP', 'result' => 'Aprovado',
                    'frequency' => 95.0, 'grades' => ['Matemática' => '8,0'], 'source' => 'anterior',
                ]],
                'in_progress' => [2027], 'observations' => 'Observação fictícia reservada.',
            ];
            $attributes = [
                'kind' => 'school_transcript', 'student_id' => $student->id,
                'school_id' => self::ESCOLA_A1, 'enrollment_id' => $entry->id,
                'issued_by' => $this->auditFixtureUser->id, 'issued_at' => now(),
                'snapshot_student_name' => $student->full_name, 'snapshot_school_name' => 'Unidade A',
                'snapshot_municipality_name' => 'Município Fictício', 'snapshot_school_year' => 2027,
                'snapshot_stage' => 'Ensino Fundamental', 'transcript_snapshot' => $snapshot,
            ];
            $valid = IssuedDocument::query()->create([
                ...$attributes, 'id' => (string) Str::uuid(), 'verification_code' => 'ABCDEF2345',
                'transcript_sha256' => TranscriptFingerprint::fromSnapshot($snapshot),
                'transcript_version' => 1, 'transcript_operation_id' => (string) Str::uuid(),
            ]);
            // Simular divergência na criação da fixture, sem desabilitar
            // triggers nem modificar uma via emitida.
            $invalid = IssuedDocument::query()->create([
                ...$attributes, 'id' => (string) Str::uuid(), 'verification_code' => 'ABCDEF2346',
                'transcript_sha256' => str_repeat('0', 64),
            ]);

            return [$student->id, $valid->id, $invalid->id];
        });

        $base = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$studentId.'/historico-escolar/documentos/';
        $this->login('school_secretary', [self::ESCOLA_A2]);
        $this->get($base.$validId)->assertForbidden();
        $this->assertViewCount(0);

        $this->login('teacher', [self::ESCOLA_A1]);
        $this->get($base.$validId)->assertForbidden();
        $this->assertViewCount(0);

        $reader = $this->login('school_director', [self::ESCOLA_A1]);
        $this->get($base.$invalidId)->assertStatus(500);
        $this->assertViewCount(0);

        $this->get($base.$validId)->assertOk()->assertSee('Histórico escolar emitido');
        $this->tenant(function () use ($reader, $validId): void {
            $log = AuditLog::query()->where('action', 'school_transcript.viewed')->sole();
            $this->assertSame($reader->id, $log->user_id);
            $this->assertSame(IssuedDocument::class, $log->auditable_type);
            $this->assertSame($validId, $log->auditable_id);
            $this->assertNull($log->before);
            $this->assertEquals([
                'id' => $validId,
                'school_id' => self::ESCOLA_A1,
                'transcript_version' => 1,
                'snapshot_school_year' => 2027,
            ], $log->after);
        });

        auth()->logout();
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $this->get('/verificar/ABCDEF2345')->assertOk();
        $this->assertViewCount(1);
    }

    private function assertViewCount(int $expected): void
    {
        $this->assertSame($expected, $this->tenant(fn (): int => AuditLog::query()
            ->where('action', 'school_transcript.viewed')->count()));
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function login(string $role, array $schools): User
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at($secret, now()->getTimestamp()),
        ])->assertRedirect()->assertSessionHasNoErrors();

        return $user;
    }
}
