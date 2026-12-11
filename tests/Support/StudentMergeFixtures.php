<?php

namespace Tests\Support;

use App\Documents\TranscriptFingerprint;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

trait StudentMergeFixtures
{
    private function mergeTenant(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $operation);
    }

    private function mergeLogin(string $role, array $schools = []): User
    {
        $user = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at($secret, now()->getTimestamp()),
        ])->assertRedirect();

        return $user;
    }

    private function mergePair(bool $withEnrollment = true): array
    {
        return $this->mergeTenant(function () use ($withEnrollment): array {
            $kept = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Pessoa Fictícia Mantida', 'birth_date' => '2018-02-01']);
            $merged = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Pessoa Fictícia Original', 'birth_date' => '2018-02-02', 'cpf' => '123.456.789-09']);
            $pair = ['kept' => $kept->id, 'merged' => $merged->id];
            if (! $withEnrollment) {
                return $pair;
            }
            $year = SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2027,
                'start_date' => '2027-02-01', 'end_date' => '2027-12-18', 'status' => 'active',
            ]);
            $class = SchoolClass::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
                'name' => 'Turma Fictícia', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                'shift' => 'Manhã', 'status' => 'active',
            ]);
            $enrollment = StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $merged->id, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year->id, 'school_class_id' => $class->id,
                'status' => 'active', 'started_at' => '2027-02-03',
            ]);
            $snapshot = ['nome' => 'Pessoa Fictícia Original', 'anos' => []];
            $sha = TranscriptFingerprint::fromSnapshot($snapshot);
            $document = IssuedDocument::query()->create([
                'id' => (string) Str::uuid(), 'kind' => 'school_transcript', 'student_id' => $merged->id,
                'school_id' => self::ESCOLA_A1, 'enrollment_id' => $enrollment->id, 'verification_code' => 'ABCDEFGHJK',
                'issued_by' => $this->auditFixtureUser->id, 'issued_at' => now(),
                'snapshot_student_name' => $merged->full_name, 'snapshot_school_name' => 'Unidade A',
                'snapshot_municipality_name' => 'Município Fictício', 'snapshot_school_year' => 2027,
                'transcript_snapshot' => $snapshot, 'transcript_sha256' => $sha,
            ]);

            return $pair + ['enrollment' => $enrollment->id, 'class' => $class->id,
                'year' => $year->id, 'document' => $document->id, 'sha' => $sha];
        });
    }

    private function mergeUrl(): string
    {
        return '/m/municipio-a/alunos/unificacoes';
    }

    private function previewUrl(array $pair): string
    {
        return $this->mergeUrl().'/previa?'.http_build_query(['mantido' => $pair['kept'], 'origem' => $pair['merged']]);
    }

    private function mergePayload(array $pair, string $sha): array
    {
        return ['mantido' => $pair['kept'], 'origem' => $pair['merged'],
            'preview_sha256' => $sha, 'motivo' => 'Conferência fictícia de duplicidade', 'ciencia' => '1'];
    }

    /** A única limpeza extra é a das tabelas deste teste, nas bases descartáveis. */
    private function cleanStudentMergeFixture(): void
    {
        $this->mergeTenant(function (): void {
            $db = DB::connection('tenant');
            if (! preg_match('/\A[a-z0-9_]+_test\z/D', $db->getDatabaseName())) {
                throw new RuntimeException('Limpeza de unificação disponível apenas em banco descartável.');
            }
            $db->statement('TRUNCATE TABLE student_merge_moves, student_merges');
        });
    }
}
