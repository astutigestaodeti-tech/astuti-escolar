<?php

namespace Tests\Feature\Security;

use App\Academics\EnrollmentRenewal;
use App\Audit\AuditActor;
use App\Audit\AuditTrail;
use App\Documents\VerificationCode;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use App\Services\EnrollmentMovementService;
use App\Students\EnrollmentAdmission;
use App\Students\EnrollmentEligibility;
use App\Tenancy\TenantContext;
use App\Waitlist\WaitlistAdmission;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use PDOException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PostgresProductionRolesTest extends TestCase
{
    public function test_conta_web_real_nao_altera_auditoria_e_consegue_login_e_gravacao_auditada(): void
    {
        if (getenv('ASTUTI_PG_ROLE_INTEGRATION') !== '1') {
            $this->markTestSkipped('Exige as duas bases PostgreSQL 17 descartaveis e as duas contas reais do CI.');
        }

        $platformName = (string) getenv('PLATFORM_DB_DATABASE');
        $tenantName = (string) getenv('TENANT_DB_DATABASE');
        if (! preg_match('/\A[a-z][a-z0-9_]*_test\z/D', $platformName)
            || ! preg_match('/\A[a-z][a-z0-9_]*_test\z/D', $tenantName)
            || $platformName === $tenantName) {
            throw new RuntimeException('Teste de papeis recusou os bancos que nao sao descartaveis.');
        }

        $tenantMigration = array_replace(config('database.connections.pgsql'), [
            'driver' => 'pgsql',
            'url' => null,
            'host' => '127.0.0.1',
            'port' => '5432',
            'database' => $tenantName,
            'username' => 'astuti_migracao',
            'password' => (string) getenv('ASTUTI_PG_TEST_MIGRATION_PASSWORD'),
        ]);

        config()->set('database.connections.tenant', $tenantMigration);
        DB::purge('tenant');

        // As migrations executam autenticadas como dono, nunca como a conta web.
        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'platform',
            '--path' => database_path('migrations/platform'),
            '--realpath' => true,
            '--force' => true,
        ]));
        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'tenant',
            '--path' => database_path('migrations/tenant'),
            '--realpath' => true,
            '--force' => true,
        ]));

        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));

        $email = 'conta-web-'.strtolower(Str::random(12)).'@astuti.invalid';
        $user = User::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Teste ficticio de login com papel restrito',
            'email' => $email,
            'password' => 'SenhaForteFicticia2026!',
            'status' => 'active',
        ]);

        $appPlatform = $this->connectAsApplication($platformName);
        $appTenant = $this->connectAsApplication($tenantName);

        foreach ([[$appPlatform, 'platform_audit_logs'], [$appTenant, 'audit_logs']] as [$pdo, $table]) {
            $this->assertSame('astuti_aplicacao', $pdo->query('SELECT current_user')->fetchColumn());
            $this->assertDenied($pdo, "UPDATE public.{$table} SET action = 'alterada' WHERE false");
            $this->assertDenied($pdo, "DELETE FROM public.{$table} WHERE false");
            $this->assertDenied($pdo, "TRUNCATE TABLE public.{$table}");
            $this->assertDenied($pdo, "ALTER TABLE public.{$table} DISABLE TRIGGER ALL");
            $trigger = $table === 'audit_logs' ? 'audit_logs_block_mutation' : 'platform_audit_logs_block_mutation';
            $this->assertDenied($pdo, "DROP TRIGGER {$trigger} ON public.{$table}");
            $this->assertDenied($pdo, 'CREATE TABLE public.astuti_invasao_teste (id integer)');
            $this->assertDenied($pdo, "ALTER TABLE public.{$table} ADD COLUMN violacao integer");
            $this->assertSame(0, (int) $pdo->query("SELECT CASE WHEN has_table_privilege(current_user, 'public.{$table}', 'TRIGGER') THEN 1 ELSE 0 END")->fetchColumn());

            $owner = $pdo->query("SELECT pg_get_userbyid(relowner) FROM pg_class WHERE oid = 'public.{$table}'::regclass")->fetchColumn();
            $this->assertSame('astuti_migracao', $owner);
        }

        foreach (['memberships', 'users', 'account_access_links'] as $table) {
            $this->assertDenied($appPlatform, "DELETE FROM public.{$table} WHERE false");
        }
        // E15: tirar uma escola de um vínculo apaga só a linha de escopo.
        $this->assertSame(0, $appPlatform->exec('DELETE FROM public.school_scopes WHERE false'));
        foreach (['students', 'schools'] as $table) {
            $this->assertDenied($appTenant, "DELETE FROM public.{$table} WHERE false");
        }

        // Restrições precisam de leitura, criação e atualização pela conta web,
        // mas o histórico não pode ser apagado nem sua estrutura alterada.
        foreach (['SELECT', 'INSERT', 'UPDATE'] as $privilege) {
            $this->assertSame(1, (int) $appTenant->query("SELECT CASE WHEN has_table_privilege(current_user, 'public.student_pickup_restrictions', '{$privilege}') THEN 1 ELSE 0 END")->fetchColumn());
        }
        $appTenant->exec('UPDATE public.student_pickup_restrictions SET verified_candidates = verified_candidates WHERE false');
        $this->assertDenied($appTenant, 'DELETE FROM public.student_pickup_restrictions WHERE false');
        $this->assertDenied($appTenant, 'TRUNCATE TABLE public.student_pickup_restrictions');
        $this->assertDenied($appTenant, 'ALTER TABLE public.student_pickup_restrictions ADD COLUMN violacao integer');

        // O papel web grava o registro corrente, mas nunca reescreve a revisão.
        $studentId = (string) Str::uuid();
        $priorId = (string) Str::uuid();
        $appTenant->prepare('INSERT INTO students (id, full_name) VALUES (?, ?)')->execute([$studentId, 'Estudante Fictício de Revisões']);
        $appTenant->prepare('INSERT INTO student_prior_school_years (id, student_id, school_year, school_stage, school_name, city, state, result, recorded_by, updated_by) VALUES (?, ?, 2025, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$priorId, $studentId, '2º ano', 'Escola Fictícia', 'Cidade Fictícia', 'SP', 'Aprovado', $user->id, $user->id]);
        $appTenant->prepare('UPDATE student_prior_school_years SET revision_reason = ?, school_name = ? WHERE id = ?')
            ->execute(['Correção fictícia do ano.', 'Outra Escola Fictícia', $priorId]);
        $statement = $appTenant->prepare('SELECT revision_number FROM student_prior_school_year_revisions WHERE prior_school_year_id = ? ORDER BY revision_number');
        $statement->execute([$priorId]);
        $this->assertSame([1, 2], array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN)));
        try {
            $appTenant->exec("UPDATE student_prior_school_year_revisions SET reason = 'alteração indevida' WHERE prior_school_year_id = '{$priorId}'");
            $this->fail('Revisão imutável alterada pelo papel web.');
        } catch (PDOException $exception) {
            $this->assertContains($exception->getCode(), ['23514', '42501']);
        }
        $this->assertDenied($appTenant, "DELETE FROM student_prior_school_year_revisions WHERE prior_school_year_id = '{$priorId}'");
        $this->assertDenied($appTenant, 'TRUNCATE TABLE student_prior_school_year_revisions');
        $this->assertDenied($appTenant, 'ALTER TABLE student_prior_school_year_revisions DISABLE TRIGGER ALL');

        try {
            $appTenant->exec('UPDATE curriculum_matrices SET version = version WHERE false');
            $this->fail('Matriz curricular alterável pela conta web.');
        } catch (PDOException $exception) {
            $this->assertContains($exception->getCode(), ['23514', '42501']);
        }
        $this->assertDenied($appTenant, 'DELETE FROM curriculum_matrices WHERE false');
        $this->assertDenied($appTenant, 'TRUNCATE TABLE curriculum_matrices');
        $this->assertDenied($appTenant, 'ALTER TABLE curriculum_matrices DISABLE TRIGGER ALL');

        try {
            $appTenant->exec('UPDATE weekly_lesson_schedules SET version = version WHERE false');
            $this->fail('Grade semanal alterável pela conta web.');
        } catch (PDOException $exception) {
            $this->assertContains($exception->getCode(), ['23514', '42501']);
        }
        $this->assertDenied($appTenant, 'DELETE FROM weekly_lesson_schedules WHERE false');
        $this->assertDenied($appTenant, 'TRUNCATE TABLE weekly_lesson_schedules');
        $this->assertDenied($appTenant, 'ALTER TABLE weekly_lesson_schedules DISABLE TRIGGER ALL');

        $this->assertDenied($appTenant, 'DELETE FROM issued_documents WHERE false');
        $this->assertDenied($appTenant, 'TRUNCATE TABLE issued_documents');
        $this->assertDenied($appTenant, 'ALTER TABLE issued_documents DISABLE TRIGGER ALL');

        // H18: a conta web real tenta mutar vias existentes, não WHERE false.
        $schoolId = Str::uuid()->toString();
        $appTenant->prepare('INSERT INTO school_years (id, year, start_date, end_date) VALUES (?, 2026, ?, ?) ON CONFLICT (year) DO NOTHING')
            ->execute([Str::uuid()->toString(), '2026-02-01', '2026-12-18']);
        $yearId = $appTenant->query('SELECT id FROM school_years WHERE year = 2026')->fetchColumn();
        $this->assertIsString($yearId);
        $enrollmentId = Str::uuid()->toString();
        $firstId = Str::uuid()->toString();
        $secondId = Str::uuid()->toString();
        $firstCode = VerificationCode::generate();
        $secondCode = VerificationCode::generate();
        $appTenant->prepare('INSERT INTO schools (id, name) VALUES (?, ?)')->execute([$schoolId, 'Escola Fictícia H18']);
        $appTenant->prepare('INSERT INTO student_enrollments (id, student_id, school_id, school_year_id) VALUES (?, ?, ?, ?)')->execute([$enrollmentId, $studentId, $schoolId, $yearId]);
        $snapshot = '{"years":[]}';
        $hash = hash('sha256', $snapshot);
        $insert = $appTenant->prepare("INSERT INTO issued_documents (id, kind, student_id, school_id, enrollment_id, verification_code, issued_by, issued_at, snapshot_student_name, snapshot_school_name, snapshot_municipality_name, snapshot_school_year, transcript_snapshot, transcript_sha256, transcript_version, previous_transcript_id, transcript_revision_reason, transcript_operation_id) VALUES (?, 'school_transcript', ?, ?, ?, ?, ?, now(), 'Estudante Fictício', 'Escola Fictícia', 'Município Fictício', 2026, ?::jsonb, ?, ?, ?, ?, ?)");
        $insert->execute([$firstId, $studentId, $schoolId, $enrollmentId, $firstCode, $user->id, $snapshot, $hash, 1, null, null, Str::uuid()->toString()]);
        $insert->execute([$secondId, $studentId, $schoolId, $enrollmentId, $secondCode, $user->id, $snapshot, $hash, 2, $firstId, 'Retificação fictícia H18.', Str::uuid()->toString()]);
        foreach ([
            "transcript_snapshot = '{\"alterado\":true}'::jsonb",
            "transcript_sha256 = '".str_repeat('0', 64)."'",
            'transcript_version = 9',
            'previous_transcript_id = NULL',
            "verification_code = '".VerificationCode::generate()."'",
        ] as $mutation) {
            try {
                $appTenant->prepare('UPDATE issued_documents SET '.$mutation.' WHERE id = ?')->execute([$secondId]);
                $this->fail('Via imutável alterada pela conta web.');
            } catch (PDOException $exception) {
                $this->assertContains($exception->getCode(), ['23514', '42501']);
            }
        }
        $this->assertDenied($appTenant, "DELETE FROM issued_documents WHERE id = '{$secondId}'");
        $preserved = $appTenant->prepare('SELECT transcript_snapshot, transcript_sha256, transcript_version, previous_transcript_id, verification_code FROM issued_documents WHERE id = ?');
        $preserved->execute([$secondId]);
        $row = $preserved->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['years' => []], json_decode($row['transcript_snapshot'], true));
        $this->assertSame($hash, $row['transcript_sha256']);
        $this->assertSame(2, (int) $row['transcript_version']);
        $this->assertSame($firstId, $row['previous_transcript_id']);
        $this->assertSame($secondCode, $row['verification_code']);

        // A05: a conta web pode inserir uma vigência, mas não reescrever a linha.
        $scheduleYear = (int) date('Y') + 2;
        $scheduleStart = $scheduleYear.'-02-01';
        $scheduleEnd = $scheduleYear.'-12-15';
        $appTenant->prepare('INSERT INTO school_years (id, year, start_date, end_date) VALUES (?, ?, ?, ?) ON CONFLICT (year) DO NOTHING')
            ->execute([Str::uuid()->toString(), $scheduleYear, $scheduleStart, $scheduleEnd]);
        $statement = $appTenant->prepare('SELECT id FROM school_years WHERE year = ?');
        $statement->execute([$scheduleYear]);
        $scheduleYearId = $statement->fetchColumn();
        $scheduleClass = Str::uuid()->toString();
        $appTenant->prepare("INSERT INTO school_classes (id, school_id, school_year_id, name, stage, modality, shift, status) VALUES (?, ?, ?, 'Turma Fictícia A05', 'Fundamental', 'Regular', 'Manhã', 'active')")
            ->execute([$scheduleClass, $schoolId, $scheduleYearId]);
        $appTenant->prepare('INSERT INTO school_class_census (school_class_id, census_code, inep_stage_code) VALUES (?, ?, 19)')
            ->execute([$scheduleClass, strtoupper(Str::random(20))]);
        $component = $appTenant->query("SELECT id, name FROM curricular_components WHERE code = 'matematica'")->fetch(PDO::FETCH_ASSOC);
        $statement = $appTenant->prepare('SELECT COALESCE(max(version), 0) + 1 FROM curriculum_matrices WHERE school_year_id = ? AND inep_stage_code = 19');
        $statement->execute([$scheduleYearId]);
        $matrixVersion = (int) $statement->fetchColumn();
        $matrixId = Str::uuid()->toString();
        $appTenant->prepare('INSERT INTO curriculum_matrices (id, school_year_id, inep_stage_code, version, components, created_by, created_at, reason) VALUES (?, ?, 19, ?, ?::jsonb, ?, now(), ?)')
            ->execute([$matrixId, $scheduleYearId, $matrixVersion, json_encode([['component_id' => $component['id'], 'name' => $component['name'], 'hours' => 80]]), $user->id, 'Matriz fictícia A05']);
        $scheduleId = Str::uuid()->toString();
        $appTenant->prepare('INSERT INTO weekly_lesson_schedules (id, school_class_id, curriculum_matrix_id, version, starts_on, ends_on, lesson_minutes, weekly_counts, created_by) VALUES (?, ?, ?, 1, ?, ?, 45, ?::jsonb, ?)')
            ->execute([$scheduleId, $scheduleClass, $matrixId, $scheduleStart, $scheduleEnd, json_encode([$component['id'] => [2, 1, 0, 0, 0, 0, 0]]), $user->id]);
        try {
            $appTenant->prepare('UPDATE weekly_lesson_schedules SET lesson_minutes = 60 WHERE id = ?')->execute([$scheduleId]);
            $this->fail('Vigência alterada pela conta web.');
        } catch (PDOException $exception) {
            $this->assertContains($exception->getCode(), ['23514', '42501']);
        }
        $this->assertDenied($appTenant, "DELETE FROM weekly_lesson_schedules WHERE id = '{$scheduleId}'");
        $statement = $appTenant->prepare('SELECT lesson_minutes FROM weekly_lesson_schedules WHERE id = ?');
        $statement->execute([$scheduleId]);
        $this->assertSame(45, (int) $statement->fetchColumn());

        // A10/A11: conta web real escreve a revisão aberta, mas não a altera,
        // não lança normalmente em período fechado nem corrige ano fechado.
        // O CI roda este teste mais de uma vez na mesma base descartável.
        // Nunca reutilize um ano já fechado pelo cenário anterior.
        $confirmationYear = min((int) date('Y') - 2, (int) $appTenant->query('SELECT COALESCE(min(year), 2099) FROM school_years')->fetchColumn() - 1);
        $confirmationDay = $confirmationYear.'-06-15';
        $appTenant->prepare('INSERT INTO school_years (id, year, start_date, end_date) VALUES (?, ?, ?, ?) ON CONFLICT (year) DO NOTHING')
            ->execute([Str::uuid()->toString(), $confirmationYear, $confirmationYear.'-01-01', $confirmationYear.'-12-31']);
        $statement = $appTenant->prepare('SELECT id FROM school_years WHERE year = ?');
        $statement->execute([$confirmationYear]);
        $confirmationYearId = $statement->fetchColumn();
        $confirmationClass = Str::uuid()->toString();
        $appTenant->prepare("INSERT INTO school_classes (id, school_id, school_year_id, name, stage, modality, shift, status) VALUES (?, ?, ?, 'Turma Fictícia A11', 'Fundamental', 'Regular', 'Manhã', 'active')")
            ->execute([$confirmationClass, $schoolId, $confirmationYearId]);
        // F05/F06: o mesmo papel web grava protocolo, revisão e efeito válidos.
        $justStudent = Str::uuid()->toString();
        $justEntry = Str::uuid()->toString();
        $justId = Str::uuid()->toString();
        $revisionId = Str::uuid()->toString();
        $markId = Str::uuid()->toString();
        $sessionId = Str::uuid()->toString();
        $appTenant->prepare('INSERT INTO students (id, full_name) VALUES (?, ?)')->execute([$justStudent, 'Estudante Fictício Justificativa']);
        $appTenant->prepare("INSERT INTO student_enrollments (id, student_id, school_id, school_year_id, school_class_id, started_at, status) VALUES (?, ?, ?, ?, ?, ?, 'active')")
            ->execute([$justEntry, $justStudent, $schoolId, $confirmationYearId, $confirmationClass, $confirmationYear.'-01-01']);
        $appTenant->prepare('INSERT INTO attendance_sessions (id, school_class_id, attendance_date, recorded_by, recorded_at) VALUES (?, ?, ?, ?, now())')
            ->execute([$sessionId, $confirmationClass, $confirmationDay, $user->id]);
        $appTenant->prepare("INSERT INTO attendance_marks (id, attendance_session_id, student_id, status) VALUES (?, ?, ?, 'absent')")
            ->execute([$markId, $sessionId, $justStudent]);
        $appTenant->prepare("INSERT INTO absence_justifications (id, student_id, student_enrollment_id, school_id, school_class_id, starts_on, ends_on, document_type, protocol, received_on, received_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'certificate', ?, ?, ?, now())")
            ->execute([$justId, $justStudent, $justEntry, $schoolId, $confirmationClass, $confirmationDay, $confirmationDay, 'F-'.str_replace('-', '', $justId), $confirmationDay, $user->id]);
        $appTenant->prepare("INSERT INTO absence_justification_revisions (id, absence_justification_id, version, status, author_id, created_at) VALUES (?, ?, 1, 'received', ?, now())")
            ->execute([Str::uuid()->toString(), $justId, $user->id]);
        $appTenant->prepare("INSERT INTO absence_justification_revisions (id, absence_justification_id, version, status, author_id, created_at, reviewed_by, reviewed_at) VALUES (?, ?, 2, 'confirmed', ?, now(), ?, now())")
            ->execute([$revisionId, $justId, $user->id, $user->id]);
        $appTenant->prepare("UPDATE attendance_marks SET status = 'justified', absence_justification_revision_id = ? WHERE id = ?")->execute([$revisionId, $markId]);
        $appTenant->prepare("INSERT INTO absence_justification_effects (id, revision_id, attendance_mark_id, before_status, after_status) VALUES (?, ?, ?, 'absent', 'justified')")
            ->execute([Str::uuid()->toString(), $revisionId, $markId]);
        $statement = $appTenant->prepare('SELECT status FROM attendance_marks WHERE id = ?');
        $statement->execute([$markId]);
        $this->assertSame('justified', $statement->fetchColumn());

        $insertConfirmation = $appTenant->prepare("INSERT INTO lesson_confirmations (id, school_class_id, lesson_date, curricular_component_id, given_count, not_given_count, not_given_reason, recorded_by, version, operation_id, request_sha256, review_state, closed_period_correction_by, correction_reason) VALUES (?, ?, ?, ?, 0, 1, 'other', ?, ?, ?, ?, 'confirmed', ?, ?)");
        $confirmationId = Str::uuid()->toString();
        $insertConfirmation->execute([$confirmationId, $confirmationClass, $confirmationDay, $component['id'], $user->id, 1, Str::uuid()->toString(), str_repeat('a', 64), null, null]);
        try {
            $appTenant->prepare('UPDATE lesson_confirmations SET given_count = 2 WHERE id = ?')->execute([$confirmationId]);
            $this->fail('Confirmação alterada pelo papel web.');
        } catch (PDOException $exception) {
            $this->assertContains($exception->getCode(), ['23514', '42501']);
        }
        $this->assertDenied($appTenant, "DELETE FROM lesson_confirmations WHERE id = '{$confirmationId}'");
        $this->assertDenied($appTenant, 'TRUNCATE TABLE lesson_confirmations');
        $this->assertDenied($appTenant, 'ALTER TABLE lesson_confirmations DISABLE TRIGGER ALL');
        $appTenant->prepare("UPDATE academic_periods SET closed_at = now(), closed_by = ?, close_reason = 'Fechamento fictício A11' WHERE school_year_id = ? AND ?::date BETWEEN starts_on AND ends_on")
            ->execute([$user->id, $confirmationYearId, $confirmationDay]);
        try {
            $insertConfirmation->execute([Str::uuid()->toString(), $confirmationClass, $confirmationDay, $component['id'], $user->id, 2, Str::uuid()->toString(), str_repeat('b', 64), null, null]);
            $this->fail('Lançamento comum em período fechado aceito pelo papel web.');
        } catch (PDOException $exception) {
            $this->assertSame('23514', $exception->getCode());
        }
        $appTenant->prepare("UPDATE class_year_closures SET closed_at = now(), closed_by = ?, close_reason = 'Encerramento fictício A11' WHERE school_class_id = ?")
            ->execute([$user->id, $confirmationClass]);
        try {
            $insertConfirmation->execute([Str::uuid()->toString(), $confirmationClass, $confirmationDay, $component['id'], $user->id, 2, Str::uuid()->toString(), str_repeat('c', 64), $user->id, 'Correção fictícia indevida.']);
            $this->fail('Ano fechado aceitou correção pelo papel web.');
        } catch (PDOException $exception) {
            $this->assertSame('23514', $exception->getCode());
        }

        // F05/F06: novos registros são append-only também para o papel web.
        foreach (['absence_justifications', 'absence_justification_revisions', 'absence_justification_effects'] as $table) {
            $this->assertDenied($appTenant, "DELETE FROM public.{$table} WHERE false");
            $this->assertDenied($appTenant, "TRUNCATE TABLE public.{$table}");
            $this->assertDenied($appTenant, "ALTER TABLE public.{$table} DISABLE TRIGGER ALL");
            try {
                $appTenant->exec("UPDATE public.{$table} SET id = id WHERE false");
                $this->fail('Registro de justificativa alterável pelo papel web.');
            } catch (PDOException $exception) {
                $this->assertContains($exception->getCode(), ['23514', '42501']);
            }
        }

        // Somente estas tabelas operacionais efemeras podem receber DELETE.
        foreach (['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens'] as $table) {
            $exists = $appPlatform->query("SELECT to_regclass('public.{$table}')")->fetchColumn();
            if ($exists !== null) {
                $this->assertSame(1, (int) $appPlatform->query("SELECT CASE WHEN has_table_privilege(current_user, 'public.{$table}', 'DELETE') THEN 1 ELSE 0 END")->fetchColumn());
            }
        }

        foreach ([[$appPlatform, 'teacher_devices'], [$appTenant, 'attendance_operations'], [$appTenant, 'attendance_sessions']] as [$pdo, $table]) {
            foreach (['SELECT', 'INSERT', 'UPDATE'] as $privilege) {
                $this->assertSame(1, (int) $pdo->query("SELECT CASE WHEN has_table_privilege(current_user, 'public.{$table}', '{$privilege}') THEN 1 ELSE 0 END")->fetchColumn());
            }
            $this->assertDenied($pdo, "DELETE FROM public.{$table} WHERE false");
        }

        // Default privileges: nova tabela permite leitura e inclusao, mas
        // so recebe UPDATE apos uma reaplicacao explicita dos grants.
        $migrationPdo = $this->connectAsMigration($platformName);
        $migrationPdo->exec('CREATE TABLE IF NOT EXISTS public.astuti_role_future_test (id integer PRIMARY KEY)');
        try {
            $appPlatform->exec('INSERT INTO public.astuti_role_future_test (id) VALUES (1) ON CONFLICT DO NOTHING');
            $this->assertNotFalse($appPlatform->query('SELECT id FROM public.astuti_role_future_test'));
            $this->assertDenied($appPlatform, 'UPDATE public.astuti_role_future_test SET id = 2 WHERE false');

            $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
            $appPlatform->exec('UPDATE public.astuti_role_future_test SET id = 2 WHERE false');
        } finally {
            $migrationPdo->exec('DROP TABLE IF EXISTS public.astuti_role_future_test');
        }

        $platformSettings = config('database.connections.platform');
        config()->set('database.connections.platform', array_replace($platformSettings, [
            'username' => 'astuti_aplicacao',
            'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD'),
        ]));
        DB::purge('platform');

        // O middleware HTTP e o cache devem usar o banco, nao os drivers
        // array do phpunit.xml, para reproduzir a exclusao real de sessoes.
        $this->assertSame('database', config('session.driver'));
        $this->assertSame('database', config('cache.default'));
        $this->assertInstanceOf(DatabaseSessionHandler::class, app('session')->driver()->getHandler());
        $this->assertInstanceOf(DatabaseStore::class, Cache::store()->getStore());

        // O Laravel agora usa a mesma credencial web que os SQLs proibidos.
        $login = $this->post('/login', [
            'email' => strtoupper($email),
            'password' => 'SenhaForteFicticia2026!',
        ]);
        $login->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, DB::connection('platform')->table('platform_audit_logs')
            ->where('action', 'auth.login')->where('user_id', $user->id)->count());

        $sessionId = DB::connection('platform')->table('sessions')->where('user_id', $user->id)->value('id');
        $this->assertNotNull($sessionId, 'O login precisa persistir a sessao no PostgreSQL.');
        $sessionCookie = collect($login->headers->getCookies())->first(
            fn ($cookie): bool => $cookie->getName() === config('session.cookie'),
        );
        $this->assertNotNull($sessionCookie);

        // A resposta ja traz o cookie criptografado: com withCookie() o
        // teste o criptografaria novamente e abriria outra sessao.
        Auth::forgetGuards();
        $this->withUnencryptedCookie(config('session.cookie'), $sessionCookie->getValue())
            ->get('/seguranca/segundo-fator')->assertOk();
        $this->assertAuthenticatedAs($user);

        $cacheKey = 'papel-web-ci-'.strtolower(Str::random(10));
        Cache::put($cacheKey, 'dado-ficticio', 60);
        $this->assertSame('dado-ficticio', Cache::get($cacheKey));
        $this->assertTrue(Cache::forget($cacheKey));
        $this->assertNull(Cache::get($cacheKey));

        Auth::forgetGuards();
        $this->withUnencryptedCookie(config('session.cookie'), $sessionCookie->getValue())
            ->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
        $this->assertSame(0, DB::connection('platform')->table('sessions')->where('id', $sessionId)->count());
        $this->assertSame(1, DB::connection('platform')->table('platform_audit_logs')
            ->where('action', 'auth.logout')->where('user_id', $user->id)->count());

        $dbKey = 'municipio_papeis_'.strtolower(Str::random(8));
        $municipality = Municipality::query()->create([
            'id' => (string) Str::uuid(),
            'slug' => 'municipio-ficticio-'.strtolower(Str::random(8)),
            'legal_name' => 'Municipio inteiramente ficticio',
            'db_key' => $dbKey,
            'status' => 'active',
        ]);

        // Desativação por SQL administrativo usando a conta web restrita:
        // a revogação e seu evento precisam ocorrer na mesma transação.
        $deviceId = (string) Str::uuid();
        DB::connection('platform')->table('teacher_devices')->insert([
            'id' => $deviceId, 'user_id' => $user->id, 'municipality_id' => $municipality->id,
            'name' => 'Aparelho fictício CI', 'key_hash' => hash('sha256', 'chave fictícia descartável'),
            'created_at' => now(), 'offline_valid_until' => now()->addHours(72),
        ]);
        DB::connection('platform')->table('users')->where('id', $user->id)->update(['status' => 'inactive']);
        $this->assertSame('user_disabled', DB::connection('platform')->table('teacher_devices')->where('id', $deviceId)->value('revoke_reason'));
        $this->assertSame(1, DB::connection('platform')->table('platform_audit_logs')
            ->where('action', 'teacher_device.revoked')->where('auditable_id', $deviceId)->count());

        $tenantApp = array_replace($tenantMigration, [
            'username' => 'astuti_aplicacao',
            'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD'),
        ]);
        config()->set('tenancy.connections', [$dbKey => $tenantApp]);
        $context = app(TenantContext::class);
        $context->enter($municipality);

        try {
            app(AuditTrail::class)->record('tenant', 'roles.test.verified', userId: $user->id);
            $this->assertSame(1, DB::connection('tenant')->table('audit_logs')
                ->where('action', 'roles.test.verified')->where('user_id', $user->id)->count());
        } finally {
            $context->leave();
            config()->set('database.connections.platform', $platformSettings);
            DB::purge('platform');
        }
    }

    public function test_diagnostico_matriculas_usa_escopo_sql_com_conta_web_real(): void
    {
        if (getenv('ASTUTI_PG_ROLE_INTEGRATION') !== '1') {
            $this->markTestSkipped('Exige banco PostgreSQL 17 descartável e papel web do CI.');
        }
        $name = (string) getenv('TENANT_DB_DATABASE');
        if (! preg_match('/\A[a-z][a-z0-9_]*_test\z/D', $name)) {
            throw new RuntimeException('Banco de testes deve terminar em _test.');
        }
        $migration = array_replace(config('database.connections.pgsql'), [
            'driver' => 'pgsql', 'url' => null, 'host' => '127.0.0.1', 'port' => '5432',
            'database' => $name, 'username' => 'astuti_migracao',
            'password' => (string) getenv('ASTUTI_PG_TEST_MIGRATION_PASSWORD'),
        ]);
        config()->set('database.connections.tenant', $migration);
        DB::purge('tenant');
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--force' => true]));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        config()->set('database.connections.tenant', array_replace($migration, [
            'username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD'),
        ]));
        DB::purge('tenant');
        try {
            $db = DB::connection('tenant');
            $this->assertSame('astuti_aplicacao', $db->selectOne('SELECT current_user AS role')->role);
            $year = (string) Str::uuid();
            $db->table('school_years')->insertOrIgnore(['id' => $year, 'year' => 2098, 'start_date' => '2098-02-01', 'end_date' => '2098-12-17', 'status' => 'planned']);
            $year = $db->table('school_years')->where('year', 2098)->value('id');
            $student = (string) Str::uuid();
            $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno Fictício Escopo SQL']);
            $schools = $links = [];
            for ($i = 0; $i < 2; $i++) {
                $schools[] = $school = (string) Str::uuid();
                $class = (string) Str::uuid();
                $links[] = $link = (string) Str::uuid();
                $db->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia '.Str::random(8), 'status' => 'active']);
                $db->table('school_classes')->insert(['id' => $class, 'school_id' => $school, 'school_year_id' => $year,
                    'name' => 'Turma fictícia', 'stage' => 'Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
                $db->table('student_enrollments')->insert(['id' => $link, 'student_id' => $student, 'school_id' => $school,
                    'school_year_id' => $year, 'school_class_id' => $class, 'status' => 'active', 'started_at' => '2098-02-01']);
            }
            $service = app(EnrollmentEligibility::class);
            $query = $service->diagnostics([$schools[0]], $year, 'regular_overlap');
            $this->assertStringContainsString('"e"."school_id" in', $query->toSql());
            $this->assertStringContainsString('"e"."school_year_id" =', $query->toSql());
            $row = $query->sole();
            $this->assertSame($links[0], $row->enrollment_id);
            $this->assertTrue($row->regular_overlap);
            $this->assertStringNotContainsString($links[1], json_encode($row));
            $this->assertStringNotContainsString($schools[1], json_encode($row));
            $this->assertSame(0, $service->diagnostics([], $year)->count());
        } finally {
            DB::purge('tenant');
            config()->set('database.connections.tenant', $migration);
        }
    }

    public function test_ingressos_concorrentes_com_duas_conexoes_e_papel_web_restrito(): void
    {
        if (getenv('ASTUTI_PG_ROLE_INTEGRATION') !== '1') {
            $this->markTestSkipped('Exige PostgreSQL descartável com papel web real.');
        }
        $name = (string) getenv('TENANT_DB_DATABASE');
        $platform = config('database.connections.platform');
        if (! preg_match('/\\A[a-z0-9_]+_test\\z/D', $name)
            || ! preg_match('/\\A[a-z0-9_]+_test\\z/D', $platform['database']) || $name === $platform['database']) {
            throw new RuntimeException('Bancos de testes devem ser distintos e descartáveis.');
        }
        $migration = array_replace(config('database.connections.pgsql'), [
            'driver' => 'pgsql', 'url' => null, 'host' => '127.0.0.1', 'port' => '5432',
            'database' => $name, 'username' => 'astuti_migracao',
            'password' => (string) getenv('ASTUTI_PG_TEST_MIGRATION_PASSWORD'),
        ]);
        config()->set('database.connections.tenant', $migration);
        DB::purge('tenant');
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--force' => true]));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        $settings = array_replace($migration, ['username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD')]);
        $municipality = new Municipality;
        $municipality->forceFill(['id' => (string) Str::uuid(), 'db_key' => 'ingresso_teste', 'slug' => 'ingresso-teste', 'legal_name' => 'Monte Sereno Fictício', 'status' => 'active']);
        $municipality->exists = true;
        config()->set('tenancy.connections', ['ingresso_teste' => $settings]);
        config()->set('tenancy.deployed_db_key', 'ingresso_teste');
        $actor = (string) Str::uuid();
        $process = null;
        try {
            app(TenantContext::class)->runFor($municipality, function () use ($municipality, $platform, $settings, $actor, &$process): void {
                $db = DB::connection('tenant');
                $this->assertSame('astuti_aplicacao', $db->selectOne('SELECT current_user AS role')->role);
                $year = (string) Str::uuid();
                $db->table('school_years')->insertOrIgnore(['id' => $year, 'year' => 2097, 'start_date' => '2097-02-01', 'end_date' => '2097-12-17', 'status' => 'planned']);
                $year = $db->table('school_years')->where('year', 2097)->value('id');
                $student = (string) Str::uuid();
                $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno Fictício Concorrência']);
                $schools = [];
                for ($i = 0; $i < 2; $i++) {
                    $schools[] = $school = (string) Str::uuid();
                    $db->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia '.Str::random(8), 'status' => 'active']);
                }
                $operation = (string) Str::uuid();
                $label = 'ingresso-'.Str::random(12);
                $db->beginTransaction();
                try {
                    app(AuditActor::class)->runAs($actor, fn () => app(EnrollmentAdmission::class)->existing($student, $schools[0], $year, '2097-02-01', $operation));
                    $process = new Process([PHP_BINARY, base_path('tests/Support/EnrollmentAdmissionWorker.php')], base_path());
                    $process->setInput(json_encode(['tenant' => $settings, 'platform' => $platform, 'municipality' => $municipality->getAttributes(),
                        'actor' => $actor, 'student' => $student, 'school' => $schools[1], 'year' => $year,
                        'start' => '2097-02-01', 'operation' => (string) Str::uuid(), 'label' => $label], JSON_THROW_ON_ERROR));
                    $process->setTimeout(25);
                    $process->start();
                    $blocked = false;
                    for ($i = 0; $i < 100 && $process->isRunning(); $i++) {
                        $db->select('SELECT pg_stat_clear_snapshot()');
                        $activity = $db->selectOne('SELECT wait_event_type FROM pg_stat_activity WHERE application_name = ?', [$label]);
                        if ($activity?->wait_event_type === 'Lock') {
                            $blocked = true;
                            break;
                        }
                        usleep(100000);
                    }
                    $this->assertTrue($blocked, 'A segunda conexão deve esperar o lock, antes do commit da primeira.');
                    $db->commit();
                } finally {
                    if ($db->transactionLevel() > 0) {
                        $db->rollBack();
                    }
                }
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $this->assertStringContainsString('conflict', $process->getOutput());
                $this->assertStringNotContainsString('accepted', $process->getOutput());
                $this->assertSame(1, $db->table('student_enrollments')->where('student_id', $student)->count());
                $this->assertSame($operation, $db->table('student_enrollments')->where('student_id', $student)->value('id'));
                $this->assertSame(1, $db->table('audit_logs')->where('auditable_id', $operation)->where('action', 'created')->count());
            });
        } finally {
            if ($process !== null && $process->isRunning()) {
                $process->stop();
            }
            DB::purge('tenant');
            config()->set('database.connections.tenant', $migration);
        }
    }

    public function test_retornos_concorrentes_com_duas_conexoes_e_papel_web_restrito(): void
    {
        if (getenv('ASTUTI_PG_ROLE_INTEGRATION') !== '1') {
            $this->markTestSkipped('Exige PostgreSQL descartável com papel web real.');
        }
        $name = (string) getenv('TENANT_DB_DATABASE');
        $platform = config('database.connections.platform');
        if (! preg_match('/\\A[a-z0-9_]+_test\\z/D', $name)
            || ! preg_match('/\\A[a-z0-9_]+_test\\z/D', $platform['database']) || $name === $platform['database']) {
            throw new RuntimeException('Bancos de testes devem ser distintos e descartáveis.');
        }
        $migration = array_replace(config('database.connections.pgsql'), [
            'driver' => 'pgsql', 'url' => null, 'host' => $platform['host'], 'port' => $platform['port'],
            'database' => $name, 'username' => 'astuti_migracao',
            'password' => (string) getenv('ASTUTI_PG_TEST_MIGRATION_PASSWORD'),
        ]);
        config()->set('database.connections.tenant', $migration);
        DB::purge('tenant');
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--force' => true]));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        $settings = array_replace($migration, ['username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD')]);
        $municipality = new Municipality;
        $municipality->forceFill(['id' => (string) Str::uuid(), 'db_key' => 'ingresso_teste', 'slug' => 'ingresso-teste', 'legal_name' => 'Monte Sereno Fictício', 'status' => 'active']);
        $municipality->exists = true;
        config()->set('tenancy.connections', ['ingresso_teste' => $settings]);
        config()->set('tenancy.deployed_db_key', 'ingresso_teste');
        $actor = (string) Str::uuid();
        $process = null;
        try {
            app(TenantContext::class)->runFor($municipality, function () use ($municipality, $platform, $settings, $actor, &$process): void {
                $db = DB::connection('tenant');
                $this->assertSame('astuti_aplicacao', $db->selectOne('SELECT current_user AS role')->role);
                $year = (string) Str::uuid();
                $db->table('school_years')->insertOrIgnore(['id' => $year, 'year' => 2097, 'start_date' => '2097-02-01', 'end_date' => '2097-12-17', 'status' => 'planned']);
                $year = $db->table('school_years')->where('year', 2097)->value('id');
                $student = (string) Str::uuid();
                $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno Fictício Retorno']);
                $schools = [];
                for ($i = 0; $i < 2; $i++) {
                    $schools[] = $school = (string) Str::uuid();
                    $db->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia '.Str::random(8), 'status' => 'active']);
                }
                $prior = (string) Str::uuid();
                $db->table('student_enrollments')->insert(['id' => $prior, 'student_id' => $student, 'school_id' => $schools[0],
                    'school_year_id' => $year, 'status' => 'left_network', 'started_at' => '2097-02-01', 'ended_at' => '2097-03-01']);
                $before = (array) $db->table('student_enrollments')->where('id', $prior)->sole();
                $operation = (string) Str::uuid();
                $label = 'ingresso-'.Str::random(12);
                $db->beginTransaction();
                try {
                    app(AuditActor::class)->runAs($actor, fn () => app(EnrollmentAdmission::class)->existing($student, $schools[0], $year, '2097-04-01', $operation));
                    $process = new Process([PHP_BINARY, base_path('tests/Support/EnrollmentAdmissionWorker.php')], base_path());
                    $process->setInput(json_encode(['tenant' => $settings, 'platform' => $platform, 'municipality' => $municipality->getAttributes(),
                        'actor' => $actor, 'student' => $student, 'school' => $schools[1], 'year' => $year,
                        'start' => '2097-04-01', 'operation' => (string) Str::uuid(), 'label' => $label], JSON_THROW_ON_ERROR));
                    $process->setTimeout(25);
                    $process->start();
                    $blocked = false;
                    for ($i = 0; $i < 100 && $process->isRunning(); $i++) {
                        $db->select('SELECT pg_stat_clear_snapshot()');
                        $activity = $db->selectOne('SELECT wait_event_type FROM pg_stat_activity WHERE application_name = ?', [$label]);
                        if ($activity?->wait_event_type === 'Lock') {
                            $blocked = true;
                            break;
                        }
                        usleep(100000);
                    }
                    $this->assertTrue($blocked, 'A segunda conexão deve esperar o lock, antes do commit da primeira.');
                    $db->commit();
                } finally {
                    if ($db->transactionLevel() > 0) {
                        $db->rollBack();
                    }
                }
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $this->assertStringContainsString('conflict', $process->getOutput());
                $this->assertStringNotContainsString('accepted', $process->getOutput());
                $this->assertSame(2, $db->table('student_enrollments')->where('student_id', $student)->count());
                $this->assertSame($before, (array) $db->table('student_enrollments')->where('id', $prior)->sole());
                $this->assertSame($operation, $db->table('student_enrollments')->where('student_id', $student)->where('status', 'active')->sole()->id);
                $this->assertSame(1, $db->table('audit_logs')->where('auditable_id', $operation)->where('action', 'created')->count());
            });
        } finally {
            if ($process !== null && $process->isRunning()) {
                $process->stop();
            }
            DB::purge('tenant');
            config()->set('database.connections.tenant', $migration);
        }
    }

    public function test_fila_concorrente_mesmo_pedido_e_mesma_crianca_no_papel_web(): void
    {
        if (getenv('ASTUTI_PG_ROLE_INTEGRATION') !== '1') {
            $this->markTestSkipped('Exige PostgreSQL descartável com papel web real.');
        }
        $name = (string) getenv('TENANT_DB_DATABASE');
        $platform = config('database.connections.platform');
        if (! preg_match('/\\A[a-z0-9_]+_test\\z/D', $name)
            || ! preg_match('/\\A[a-z0-9_]+_test\\z/D', $platform['database']) || $name === $platform['database']) {
            throw new RuntimeException('Bancos de testes devem ser distintos e descartáveis.');
        }
        $migration = array_replace(config('database.connections.pgsql'), [
            'driver' => 'pgsql', 'url' => null, 'host' => $platform['host'], 'port' => $platform['port'],
            'database' => $name, 'username' => 'astuti_migracao',
            'password' => (string) getenv('ASTUTI_PG_TEST_MIGRATION_PASSWORD'),
        ]);
        config()->set('database.connections.tenant', $migration);
        DB::purge('tenant');
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--force' => true]));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        $settings = array_replace($migration, ['username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD')]);
        $municipality = new Municipality;
        $municipality->forceFill(['id' => (string) Str::uuid(), 'db_key' => 'fila_teste', 'slug' => 'fila-teste', 'legal_name' => 'Monte Sereno Fictício', 'status' => 'active']);
        $municipality->exists = true;
        config()->set('tenancy.connections', ['fila_teste' => $settings]);
        config()->set('tenancy.deployed_db_key', 'fila_teste');
        $actor = (string) Str::uuid();
        $process = null;
        try {
            app(TenantContext::class)->runFor($municipality, function () use ($municipality, $platform, $settings, $actor, &$process): void {
                $db = DB::connection('tenant');
                $this->assertSame('astuti_aplicacao', $db->selectOne('SELECT current_user AS role')->role);
                $yearNumber = 2096;
                $db->table('school_years')->insertOrIgnore(['id' => (string) Str::uuid(), 'year' => $yearNumber,
                    'start_date' => '2096-02-01', 'end_date' => '2096-12-17', 'status' => 'planned']);
                $year = $db->table('school_years')->where('year', $yearNumber)->value('id');
                $schools = [];
                $classes = [];
                for ($i = 0; $i < 2; $i++) {
                    $schools[] = $school = (string) Str::uuid();
                    $classes[] = $class = (string) Str::uuid();
                    $db->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia '.Str::random(8), 'status' => 'active']);
                    $db->table('school_classes')->insert(['id' => $class, 'school_id' => $school, 'school_year_id' => $year,
                        'name' => 'Maternal I', 'stage' => 'Educação Infantil', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active', 'capacity' => 1]);
                }

                foreach (['same_request', 'same_child'] as $scenario) {
                    $student = (string) Str::uuid();
                    $child = 'Criança fictícia '.Str::random(12);
                    $db->table('students')->insert(['id' => $student, 'full_name' => $child, 'birth_date' => '2093-10-01']);
                    $requests = [];
                    for ($i = 0; $i < ($scenario === 'same_request' ? 1 : 2); $i++) {
                        $requests[] = $request = (string) Str::uuid();
                        $db->table('waitlist_requests')->insert(['id' => $request, 'protocol' => strtoupper(Str::random(10)),
                            'child_name' => $child, 'birth_date' => '2093-10-01', 'guardian_name' => 'Responsável fictício',
                            'guardian_phone' => '11987654321', 'postal_code' => '01001-000', 'address_street' => 'Rua fictícia',
                            'address_number' => '10', 'address_district' => 'Bairro fictício', 'address_city' => 'Cidade fictícia',
                            'address_state' => 'SP', 'intake_year' => $yearNumber, 'cutoff_date' => '2096-03-31',
                            'stage' => 'maternal_2', 'desired_shift' => 'manha', 'priority_criteria' => '{}', 'priority_count' => 0,
                            'status' => 'convocado', 'requested_at' => now(), 'created_by' => $actor]);
                        foreach ($schools as $position => $school) {
                            $db->table('waitlist_preferences')->insert(['id' => (string) Str::uuid(), 'waitlist_request_id' => $request,
                                'school_id' => $school, 'preference_order' => $position + 1]);
                        }
                    }
                    $label = 'fila-'.Str::random(12);
                    $operation = (string) Str::uuid();
                    $db->beginTransaction();
                    try {
                        $first = app(AuditActor::class)->runAs($actor, fn (): array => app(WaitlistAdmission::class)->attend(
                            $requests[0], $classes[0], '2096-02-01', 'other', $student, $operation, $actor,
                            fn (School $school): bool => $school->id === $schools[0]));
                        $this->assertSame($operation, $first['enrollment_id']);
                        $this->assertFalse($first['replayed']);
                        $process = new Process([PHP_BINARY, base_path('tests/Support/WaitlistAdmissionWorker.php')], base_path());
                        $process->setInput(json_encode(['tenant' => $settings, 'platform' => $platform, 'municipality' => $municipality->getAttributes(),
                            'actor' => $actor, 'request' => $requests[1] ?? $requests[0], 'student' => $student,
                            'class' => $classes[1], 'school' => $schools[1], 'operation' => (string) Str::uuid(), 'label' => $label], JSON_THROW_ON_ERROR));
                        $process->setTimeout(25);
                        $process->start();
                        $blocked = false;
                        for ($i = 0; $i < 100 && $process->isRunning(); $i++) {
                            $db->select('SELECT pg_stat_clear_snapshot()');
                            $activity = $db->selectOne('SELECT wait_event_type FROM pg_stat_activity WHERE application_name = ?', [$label]);
                            if ($activity?->wait_event_type === 'Lock') {
                                $blocked = true;
                                break;
                            }
                            usleep(100000);
                        }
                        $this->assertTrue($blocked, 'A segunda conexão deve aguardar o commit da primeira.');
                        $db->commit();
                    } finally {
                        if ($db->transactionLevel() > 0) {
                            $db->rollBack();
                        }
                    }
                    $process->wait();
                    $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                    $this->assertStringContainsString('conflict', $process->getOutput());
                    $this->assertStringNotContainsString('accepted', $process->getOutput());
                    $entries = StudentEnrollment::query()->where('student_id', $student)->where('school_year_id', $year)->get();
                    $this->assertCount(1, $entries);
                    $this->assertSame($operation, $entries->sole()->id);
                    $this->assertSame(1, $db->table('waitlist_requests')->whereIn('id', $requests)->where('status', 'atendido')->count());
                    $this->assertSame($operation, $db->table('waitlist_requests')->where('id', $requests[0])->value('enrollment_id'));
                    $this->assertSame(1, $db->table('waitlist_status_changes')->whereIn('waitlist_request_id', $requests)->count());
                    if (isset($requests[1])) {
                        $this->assertNull($db->table('waitlist_requests')->where('id', $requests[1])->value('enrollment_id'));
                    }
                }
            });
        } finally {
            if ($process !== null && $process->isRunning()) {
                $process->stop();
            }
            DB::purge('tenant');
            config()->set('database.connections.tenant', $migration);
        }
    }

    public function test_renovacao_contra_ingresso_e_transferencia_com_papel_web_restrito(): void
    {
        if (getenv('ASTUTI_PG_ROLE_INTEGRATION') !== '1') {
            $this->markTestSkipped('Exige PostgreSQL descartável com papel web real.');
        }
        $name = (string) getenv('TENANT_DB_DATABASE');
        $platform = config('database.connections.platform');
        if (! preg_match('/\\A[a-z0-9_]+_test\\z/D', $name)
            || ! preg_match('/\\A[a-z0-9_]+_test\\z/D', $platform['database']) || $name === $platform['database']) {
            throw new RuntimeException('Bancos de testes devem ser distintos e descartáveis.');
        }
        $migration = array_replace(config('database.connections.pgsql'), [
            'driver' => 'pgsql', 'url' => null, 'host' => $platform['host'], 'port' => $platform['port'],
            'database' => $name, 'username' => 'astuti_migracao',
            'password' => (string) getenv('ASTUTI_PG_TEST_MIGRATION_PASSWORD'),
        ]);
        config()->set('database.connections.tenant', $migration);
        DB::purge('tenant');
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--force' => true]));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        $settings = array_replace($migration, ['username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD')]);
        $municipality = new Municipality;
        $municipality->forceFill(['id' => (string) Str::uuid(), 'db_key' => 'renovacao_teste', 'slug' => 'renovacao-teste', 'legal_name' => 'Monte Sereno Fictício', 'status' => 'active']);
        $municipality->exists = true;
        config()->set('tenancy.connections', ['renovacao_teste' => $settings]);
        config()->set('tenancy.deployed_db_key', 'renovacao_teste');
        $actor = (string) Str::uuid();
        $process = null;
        try {
            app(TenantContext::class)->runFor($municipality, function () use ($municipality, $platform, $settings, $actor, &$process): void {
                $db = DB::connection('tenant');
                $this->assertSame('astuti_aplicacao', $db->selectOne('SELECT current_user AS role')->role);
                $years = [];
                foreach ([2094, 2095] as $number) {
                    $db->table('school_years')->insertOrIgnore(['id' => (string) Str::uuid(), 'year' => $number,
                        'start_date' => $number.'-02-01', 'end_date' => $number.'-12-17', 'status' => 'planned']);
                    $years[] = $db->table('school_years')->where('year', $number)->value('id');
                }
                $schools = [];
                for ($i = 0; $i < 3; $i++) {
                    $schools[] = $school = (string) Str::uuid();
                    $db->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia '.Str::random(8), 'status' => 'active']);
                }
                $source = (string) Str::uuid();
                $destination = (string) Str::uuid();
                foreach ([[$source, $years[0], '2º Ano A'], [$destination, $years[1], '3º Ano A']] as [$class, $year, $name]) {
                    $db->table('school_classes')->insert(['id' => $class, 'school_id' => $schools[0], 'school_year_id' => $year,
                        'name' => $name, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active', 'capacity' => 1]);
                }
                $students = [];
                foreach (['ingresso', 'transferencia', 'ingresso-primeiro'] as $scenario) {
                    $student = (string) Str::uuid();
                    $entry = (string) Str::uuid();
                    $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício '.$scenario.' '.Str::random(8)]);
                    $db->table('student_enrollments')->insert(['id' => $entry, 'student_id' => $student, 'school_id' => $schools[0],
                        'school_year_id' => $years[0], 'school_class_id' => $source, 'status' => 'active', 'started_at' => '2094-02-01']);
                    $db->table('student_final_results')->insert(['id' => (string) Str::uuid(), 'student_enrollment_id' => $entry,
                        'school_class_id' => $source, 'result' => 'aprovado', 'suggested_result' => 'aprovado',
                        'confirmed_by' => $actor, 'confirmed_at' => now()]);
                    $students[$scenario] = [$student, $entry];
                }
                $db->table('class_year_closures')->where('school_class_id', $source)->update([
                    'closed_at' => now(), 'closed_by' => $actor, 'close_reason' => 'Fechamento fictício']);
                foreach ($students as $scenario => [$student, $entry]) {
                    $label = 'renovacao-'.Str::random(12);
                    $operation = (string) Str::uuid();
                    $script = 'tests/Support/EnrollmentAdmissionWorker.php';
                    $input = ['tenant' => $settings, 'platform' => $platform, 'municipality' => $municipality->getAttributes(),
                        'actor' => $actor, 'student' => $student, 'school' => $schools[1], 'year' => $years[1],
                        'start' => '2095-02-01', 'operation' => $operation, 'label' => $label,
                        'source' => $source, 'entry' => $entry, 'destination' => $destination];
                    $prior = null;
                    if ($scenario === 'transferencia') {
                        // A transferência já tem uma origem ativa no ano
                        // destino. Ela deve ganhar sem criar renovação extra.
                        $prior = (string) Str::uuid();
                        $db->table('student_enrollments')->insert(['id' => $prior, 'student_id' => $student, 'school_id' => $schools[1],
                            'school_year_id' => $years[1], 'status' => 'active', 'started_at' => '2095-02-01']);
                    }
                    $db->beginTransaction();
                    try {
                        app(AuditActor::class)->runAs($actor, function () use ($scenario, $source, $entry, $destination, $years, $student, $schools, $operation, &$script, $prior): void {
                            if ($scenario === 'ingresso') {
                                $summary = app(EnrollmentRenewal::class)->renew(SchoolClass::query()->findOrFail($source),
                                    [$entry => $destination], $years[1]);
                                $this->assertSame(1, $summary['renewed']);
                            } elseif ($scenario === 'ingresso-primeiro') {
                                app(EnrollmentAdmission::class)->existing($student, $schools[1], $years[1], '2095-02-01', $operation);
                                $script = 'tests/Support/EnrollmentRenewalWorker.php';
                            } else {
                                $old = StudentEnrollment::query()->selectRaw('student_enrollments.*, xmin::text AS row_token')->findOrFail($prior);
                                app(EnrollmentMovementService::class)->transfer($old, (string) $old->row_token, $schools[2], '2095-03-01');
                                $script = 'tests/Support/EnrollmentRenewalWorker.php';
                            }
                        });
                        $process = new Process([PHP_BINARY, base_path($script)], base_path());
                        $process->setInput(json_encode($input, JSON_THROW_ON_ERROR));
                        $process->setTimeout(25);
                        $process->start();
                        $blocked = false;
                        for ($i = 0; $i < 100 && $process->isRunning(); $i++) {
                            $db->select('SELECT pg_stat_clear_snapshot()');
                            $activity = $db->selectOne('SELECT wait_event_type FROM pg_stat_activity WHERE application_name = ?', [$label]);
                            if ($activity?->wait_event_type === 'Lock') {
                                $blocked = true;
                                break;
                            }
                            usleep(100000);
                        }
                        $this->assertTrue($blocked, 'A segunda conexão deve aguardar o commit da primeira.');
                        $db->commit();
                    } finally {
                        if ($db->transactionLevel() > 0) {
                            $db->rollBack();
                        }
                    }
                    $process->wait();
                    $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                    $this->assertStringContainsString('conflict', $process->getOutput());
                    $this->assertStringNotContainsString('accepted', $process->getOutput());
                    $entries = StudentEnrollment::query()->where('student_id', $student)->where('school_year_id', $years[1])->get();
                    $this->assertCount($scenario === 'transferencia' ? 2 : 1, $entries);
                    $this->assertSame(1, $entries->where('status', 'active')->count());
                    $this->assertSame($scenario === 'ingresso' ? $schools[0] : ($scenario === 'transferencia' ? $schools[2] : $schools[1]),
                        $entries->where('status', 'active')->sole()->school_id);
                    $this->assertSame('active', StudentEnrollment::query()->findOrFail($entry)->status);
                }
            });
        } finally {
            if ($process !== null && $process->isRunning()) {
                $process->stop();
            }
            DB::purge('tenant');
            config()->set('database.connections.tenant', $migration);
        }
    }

    public function test_transferencia_concorrente_com_ingresso_e_alocacao_no_papel_web(): void
    {
        if (getenv('ASTUTI_PG_ROLE_INTEGRATION') !== '1') {
            $this->markTestSkipped('Exige PostgreSQL descartável com papel web real.');
        }
        $name = (string) getenv('TENANT_DB_DATABASE');
        $platform = config('database.connections.platform');
        if (! preg_match('/\\A[a-z0-9_]+_test\\z/D', $name)
            || ! preg_match('/\\A[a-z0-9_]+_test\\z/D', $platform['database']) || $name === $platform['database']) {
            throw new RuntimeException('Bancos de testes devem ser distintos e descartáveis.');
        }
        $migration = array_replace(config('database.connections.pgsql'), [
            'driver' => 'pgsql', 'url' => null, 'host' => '127.0.0.1', 'port' => '5432',
            'database' => $name, 'username' => 'astuti_migracao',
            'password' => (string) getenv('ASTUTI_PG_TEST_MIGRATION_PASSWORD'),
        ]);
        config()->set('database.connections.tenant', $migration);
        DB::purge('tenant');
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--force' => true]));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        $settings = array_replace($migration, ['username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD')]);
        $municipality = new Municipality;
        $municipality->forceFill(['id' => (string) Str::uuid(), 'db_key' => 'movimento_teste', 'slug' => 'movimento-teste',
            'legal_name' => 'Monte Sereno Fictício', 'status' => 'active']);
        $municipality->exists = true;
        config()->set('tenancy.connections', ['movimento_teste' => $settings]);
        config()->set('tenancy.deployed_db_key', 'movimento_teste');
        $actor = (string) Str::uuid();
        $process = null;
        try {
            app(TenantContext::class)->runFor($municipality, function () use ($municipality, $platform, $settings, $actor, &$process): void {
                $db = DB::connection('tenant');
                $this->assertSame('astuti_aplicacao', $db->selectOne('SELECT current_user AS role')->role);
                $year = (string) Str::uuid();
                $db->table('school_years')->insertOrIgnore(['id' => $year, 'year' => 2096, 'start_date' => '2096-02-01', 'end_date' => '2096-12-17', 'status' => 'planned']);
                $year = $db->table('school_years')->where('year', 2096)->value('id');
                $schools = [];
                for ($i = 0; $i < 3; $i++) {
                    $schools[] = $school = (string) Str::uuid();
                    $db->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia '.Str::random(8), 'status' => 'active']);
                }
                $classes = [];
                foreach (['A', 'B'] as $label) {
                    $classes[] = $class = (string) Str::uuid();
                    $db->table('school_classes')->insert(['id' => $class, 'school_id' => $schools[0], 'school_year_id' => $year,
                        'name' => 'Turma fictícia '.$label, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
                }
                foreach (['ingresso', 'alocacao'] as $scenario) {
                    $student = (string) Str::uuid();
                    $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno Fictício Movimento']);
                    $entryId = (string) Str::uuid();
                    $db->table('student_enrollments')->insert(['id' => $entryId, 'student_id' => $student, 'school_id' => $schools[0],
                        'school_year_id' => $year, 'school_class_id' => $classes[0], 'status' => 'active', 'started_at' => '2096-02-01']);
                    $entry = StudentEnrollment::query()->selectRaw('student_enrollments.*, xmin::text AS row_token')->findOrFail($entryId);
                    $label = 'movimento-'.Str::random(12);
                    $db->beginTransaction();
                    try {
                        if ($scenario === 'ingresso') {
                            app(AuditActor::class)->runAs($actor, fn () => app(EnrollmentMovementService::class)->transfer($entry, (string) $entry->row_token, $schools[1], '2096-04-01'));
                            $script = 'tests/Support/EnrollmentAdmissionWorker.php';
                        } else {
                            // Reproduz o protocolo de locks e save auditado da
                            // troca do #380, sem criar uma sessão HTTP no worker.
                            SchoolClass::query()->whereIn('id', $classes)->orderBy('id')->lockForUpdate()->get(['id']);
                            Student::query()->lockForUpdate()->findOrFail($student);
                            $locked = StudentEnrollment::query()->lockForUpdate()->findOrFail($entryId);
                            app(AuditActor::class)->runAs($actor, fn () => $locked->update(['school_class_id' => $classes[1]]));
                            $script = 'tests/Support/EnrollmentTransferWorker.php';
                        }
                        $process = new Process([PHP_BINARY, base_path($script)], base_path());
                        $process->setInput(json_encode(['tenant' => $settings, 'platform' => $platform, 'municipality' => $municipality->getAttributes(),
                            'actor' => $actor, 'student' => $student, 'school' => $scenario === 'ingresso' ? $schools[2] : $schools[1],
                            'year' => $year, 'start' => '2096-04-01', 'operation' => (string) Str::uuid(), 'label' => $label,
                            'entry' => $entryId, 'version' => (string) $entry->row_token], JSON_THROW_ON_ERROR));
                        $process->setTimeout(25);
                        $process->start();
                        $blocked = false;
                        for ($i = 0; $i < 100 && $process->isRunning(); $i++) {
                            $db->select('SELECT pg_stat_clear_snapshot()');
                            $activity = $db->selectOne('SELECT wait_event_type FROM pg_stat_activity WHERE application_name = ?', [$label]);
                            if ($activity?->wait_event_type === 'Lock') {
                                $blocked = true;
                                break;
                            }
                            usleep(100000);
                        }
                        $this->assertTrue($blocked, 'O segundo escritor deve aguardar o lock da primeira transação.');
                        $db->commit();
                    } finally {
                        if ($db->transactionLevel() > 0) {
                            $db->rollBack();
                        }
                    }
                    $process->wait();
                    $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                    $this->assertStringContainsString('conflict', $process->getOutput());
                    $this->assertStringNotContainsString('accepted', $process->getOutput());
                    $this->assertSame($scenario === 'ingresso' ? 2 : 1, StudentEnrollment::query()->where('student_id', $student)->count());
                    $this->assertSame(1, StudentEnrollment::query()->where('student_id', $student)->where('status', 'active')->count());
                    $this->assertSame($scenario === 'ingresso' ? 1 : 0, $db->table('enrollment_transfer_links')->where('source_enrollment_id', $entryId)->count());
                }
            });
        } finally {
            if ($process !== null && $process->isRunning()) {
                $process->stop();
            }
            DB::purge('tenant');
            config()->set('database.connections.tenant', $migration);
        }
    }

    private function connectAsApplication(string $database): PDO
    {
        return $this->connect($database, 'astuti_aplicacao', (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD'));
    }

    private function connectAsMigration(string $database): PDO
    {
        return $this->connect($database, 'astuti_migracao', (string) getenv('ASTUTI_PG_TEST_MIGRATION_PASSWORD'));
    }

    private function connect(string $database, string $user, string $password): PDO
    {
        return new PDO('pgsql:host=127.0.0.1;port=5432;dbname='.$database, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }

    private function assertDenied(PDO $pdo, string $sql): void
    {
        try {
            $pdo->exec($sql);
            $this->fail('Operacao administrativa foi permitida para a conta web: '.$sql);
        } catch (PDOException $exception) {
            $this->assertSame('42501', $exception->getCode(), 'A recusa deve ser por falta de privilegio.');
        }
    }
}
