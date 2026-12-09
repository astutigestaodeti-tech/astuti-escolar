<?php

namespace Tests\Feature\Academics;

use App\Alfabetizacao\ObservacaoAlfabetizacaoService;
use App\Alfabetizacao\RubricaAlfabetizacaoService;
use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\Audit\AuditTrail;
use App\Models\Tenant\School;
use App\Models\User;
use App\Security\DevelopmentAdminAccess;
use App\Security\Totp;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Process\Process;
use Tests\Support\TwoMunicipalityTestCase;

final class AlfabetizacaoServicesTest extends TwoMunicipalityTestCase
{
    private const VERSIONS = RubricaAlfabetizacaoService::VERSIONS;

    private const LEVELS = RubricaAlfabetizacaoService::LEVELS;

    private const OBSERVATIONS = ObservacaoAlfabetizacaoService::TABLE;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2003-03-01 10:00:00', 'America/Sao_Paulo'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_rubrica_rede_copia_publicacao_idempotencia_e_auditoria(): void
    {
        $manager = $this->requestFor('municipal_manager');
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $secretary = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $teacher = $this->requestFor('teacher', [self::ESCOLA_A1]);
        $coordinator = $this->requestFor('school_coordinator', [self::ESCOLA_A1]);
        $expired = $this->requestFor('municipal_manager');
        $expired->session()->put('astuti.two_factor.verified_at', now()->subSeconds(901)->getTimestamp());
        $missing = $this->requestFor('municipal_manager', verified: false);
        $this->tenant(function (Connection $db) use ($manager, $director, $secretary, $teacher, $coordinator, $expired, $missing): void {
            $service = app(RubricaAlfabetizacaoService::class);
            $this->assertNotSame(AtribuicaoNutricionistaService::LOCK_KEY, RubricaAlfabetizacaoService::LOCK_KEY);
            $this->assertTrue(Gate::forUser($manager->user())->allows('publishLiteracyRubric', [School::class, $this->municipioA]));
            foreach ([$director, $secretary, $teacher, $coordinator] as $denied) {
                $this->assertFalse(Gate::forUser($denied->user())->allows('publishLiteracyRubric', [School::class, $this->municipioA]));
                $this->forbidden(fn () => $service->criarRascunho($denied));
            }
            foreach ([$expired, $missing] as $denied) {
                $this->forbidden(fn () => $service->criarRascunho($denied));
            }
            $id = $service->criarRascunho($manager);
            $this->assertSame(0, $db->table(self::LEVELS)->count());
            $this->refused(fn () => $service->publicar($manager, $id), 'rubrica_incompleta');
            $this->refused(fn () => $service->criarRascunho($manager, $id), 'rubrica_origem_nao_publicada');
            $this->refused(fn () => $service->incluirNivel($manager, $id, 3, 1, 'Nível fictício', 'Critério fictício'), 'dominio_ou_codigo_invalido');
            $this->refused(fn () => $service->incluirNivel($manager, $id, 1, 32768, 'Nível fictício', 'Critério fictício'), 'dominio_ou_codigo_invalido');
            $this->refused(fn () => $service->incluirNivel($manager, $id, 1, 0, 'Nível fictício', 'Critério fictício'), 'rotulo_nao_observado_invalido');
            $this->refused(fn () => $service->incluirNivel($manager, $id, 1, 1, 'Não observado', 'Critério fictício'), 'rotulo_nao_observado_invalido');
            $this->refused(fn () => $service->incluirNivel($manager, $id, 1, 1, "Nível\nfictício", 'Critério fictício'), 'texto_rubrica_invalido');
            $this->fillRubric($manager, $id);
            $this->assertSame($id, $service->incluirNivel($manager, $id, 1, 1, 'Nível fictício', 'Critério fictício'));
            $this->refused(fn () => $service->incluirNivel($manager, $id, 1, 1, 'Outro nível', 'Critério fictício'), 'nivel_rubrica_divergente');
            $this->assertSame($id, $service->publicar($manager, $id));
            $this->assertSame($id, $service->publicar($manager, $id));
            $this->refused(fn () => $service->incluirNivel($manager, $id, 2, 2, 'Nível fictício', 'Critério fictício'), 'rubrica_publicada');
            $copy = $service->criarRascunho($manager, $id);
            $this->assertNotSame($id, $copy);
            $this->assertSame([1, 2], $db->table(self::VERSIONS)->orderBy('version')->pluck('version')->map(fn ($v): int => (int) $v)->all());
            $this->assertSame('draft', $db->table(self::VERSIONS)->where('id', $copy)->value('status'));
            $columns = ['domain_code', 'level_code', 'label', 'description'];
            $this->assertEquals(
                $db->table(self::LEVELS)->where('rubric_version_id', $id)->orderBy('domain_code')->orderBy('level_code')->get($columns),
                $db->table(self::LEVELS)->where('rubric_version_id', $copy)->orderBy('domain_code')->orderBy('level_code')->get($columns),
            );
            $logs = $db->table('audit_logs')->where('auditable_type', RubricaAlfabetizacaoService::AUDIT_TYPE)->get();
            $this->assertCount(7, $logs);
            foreach ($logs as $log) {
                $this->assertSame($manager->user()->id, $log->user_id);
                $this->assertNull($log->before);
                $this->assertEqualsCanonicalizing(['version', 'writing_level_count', 'reading_level_count'], array_keys(json_decode($log->after, true, flags: JSON_THROW_ON_ERROR)));
            }
            $last = $logs->firstWhere('auditable_id', $copy);
            $this->assertEquals(['version' => 2, 'writing_level_count' => 2, 'reading_level_count' => 2], json_decode($last->after, true, flags: JSON_THROW_ON_ERROR));
        });
    }

    public function test_observacao_revisoes_colisao_e_auditoria_sem_dados_pessoais(): void
    {
        $manager = $this->requestFor('municipal_manager');
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($manager, $director): void {
            $fixture = $this->fixture($db);
            $rubric = $this->published($manager);
            $service = app(ObservacaoAlfabetizacaoService::class);
            $first = $service->registrar($director, $fixture['entry'], $fixture['period'], $rubric, '2003-02-15', 1, 0);
            $this->assertSame($first, $service->registrar($director, $fixture['entry'], $fixture['period'], $rubric, '2003-02-15', 1, 0));
            $this->refused(fn () => $service->registrar($director, $fixture['entry'], $fixture['period'], $rubric, '2003-02-15', 0, 0), 'observacao_divergente_exige_revisao');
            $original = $db->table(self::OBSERVATIONS)->where('id', $first)->sole();
            $second = $service->registrar($director, $fixture['entry'], $fixture['period'], $rubric, '2003-02-16', 0, 1);
            $revision = $service->revisar($director, $first, 2, '2003-02-17', 1, 1);
            $this->assertSame($revision, $service->revisar($director, $first, 2, '2003-02-17', 1, 1));
            $this->refused(fn () => $service->revisar($director, $first, 2, '2003-02-18', 1, 1), 'versao_observacao_desatualizada');
            foreach (['2003-02-15', '2003-02-17'] as $day) {
                $this->refused(fn () => $service->revisar($director, $second, 2, $day, 0, 1), 'data_observacao_conflitante');
            }
            $this->refused(fn () => $service->registrar($director, $fixture['entry'], $fixture['period'], $rubric, '2003-02-17', 1, 1), 'data_observacao_conflitante');
            $this->assertEquals($original, $db->table(self::OBSERVATIONS)->where('id', $first)->sole());
            $row = $db->table(self::OBSERVATIONS)->where('id', $revision)->sole();
            $this->assertSame($first, $row->previous_version_id);
            $this->assertSame($first, $row->observation_id);
            $this->assertSame($rubric, $row->rubric_version_id);
            $this->assertSame(2, (int) $row->revision);
            $this->assertSame('2003-02-17', $row->observed_on);
            $this->assertSame(3, $db->table(self::OBSERVATIONS)->count());
            $this->assertSame(0, $db->table('literacy_assessments')->count());

            $logs = $db->table('audit_logs')->where('auditable_type', ObservacaoAlfabetizacaoService::AUDIT_TYPE)->get();
            $this->assertCount(3, $logs);
            foreach ($logs as $log) {
                $this->assertSame($director->user()->id, $log->user_id);
                $this->assertNull($log->before);
                $this->assertEqualsCanonicalizing([
                    'id', 'observation_id', 'revision', 'previous_version_id', 'enrollment_id', 'school_id', 'school_year_id',
                    'school_class_id', 'academic_period_id', 'term', 'rubric_version_id', 'writing_level_code', 'reading_level_code', 'revision_reason_code',
                ], array_keys(json_decode($log->after, true, flags: JSON_THROW_ON_ERROR)));
                $this->assertStringNotContainsString($fixture['student'], $log->after);
                $this->assertStringNotContainsString('Aluno fictício', $log->after);
            }

            $this->mock(AuditTrail::class, function ($mock): void {
                $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            });
            try {
                $service->revisar($director, $revision, 1, '2003-02-17', 0, 1);
                $this->fail('Falha de auditoria ignorada.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Falha fictícia de auditoria', $exception->getMessage());
            }
            $this->assertSame(3, $db->table(self::OBSERVATIONS)->count());
        });
    }

    public function test_perfis_atribuicao_historica_2fa_e_bimestre_fechado(): void
    {
        $manager = $this->requestFor('municipal_manager');
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $coordinator = $this->requestFor('school_coordinator', [self::ESCOLA_A1]);
        $otherSchool = $this->requestFor('school_director', [self::ESCOLA_A2]);
        $secretary = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $teacher = $this->requestFor('teacher', [self::ESCOLA_A1]);
        $unassigned = $this->requestFor('teacher', [self::ESCOLA_A1]);
        $missing = $this->requestFor('school_director', [self::ESCOLA_A1], false);
        $this->tenant(function (Connection $db) use ($manager, $director, $coordinator, $otherSchool, $secretary, $teacher, $unassigned, $missing): void {
            $fixture = $this->fixture($db);
            $rubric = $this->published($manager);
            $service = app(ObservacaoAlfabetizacaoService::class);
            $record = fn (Request $request): string => $service->registrar($request, $fixture['entry'], $fixture['period'], $rubric, '2003-02-15', 1, 0);
            foreach ([$manager, $otherSchool, $secretary, $unassigned, $missing] as $denied) {
                $this->forbidden(fn () => $record($denied));
            }

            $staff = (string) Str::uuid();
            $assignment = (string) Str::uuid();
            $db->table('staff_members')->insert([
                'id' => $staff, 'school_id' => self::ESCOLA_A1, 'full_name' => 'Docente fictícia',
                'role' => 'teacher', 'institutional_email' => $teacher->user()->email, 'status' => 'active',
            ]);
            $db->table('class_teacher_assignments')->insert([
                'id' => $assignment, 'school_class_id' => $fixture['class'], 'staff_member_id' => $staff,
                'subject' => 'Polivalente', 'is_main' => true, 'starts_on' => '2003-02-16',
            ]);
            $this->forbidden(fn () => $record($teacher));
            $db->table('class_teacher_assignments')->where('id', $assignment)->update(['starts_on' => '2003-02-01', 'ends_on' => '2003-02-28']);
            $this->forbidden(fn () => $record($teacher));
            $db->table('class_teacher_assignments')->where('id', $assignment)->update(['ends_on' => null]);
            $teacher->session()->put('astuti.two_factor.verified_at', now()->subSeconds(901)->getTimestamp());
            $first = $record($teacher);
            $revision = $service->revisar($teacher, $first, 1, '2003-02-15', 1, 1);

            // A exceção de desenvolvimento não substitui a sessão de entrada.
            $this->mock(DevelopmentAdminAccess::class, function ($mock): void {
                $mock->shouldReceive('active')->andReturnTrue();
            });
            $this->assertTrue(app(TwoFactorSession::class)->isVerified($missing, $missing->user()));
            $this->forbidden(fn () => $record($missing));
            $teacher->session()->put('astuti.two_factor.verified_at', now()->subSeconds(43201)->getTimestamp());
            $this->forbidden(fn () => $record($teacher));
            app(TwoFactorSession::class)->markVerified($teacher, $teacher->user());

            $db->table('academic_periods')->where('id', $fixture['period'])->update([
                'closed_at' => now(), 'closed_by' => $manager->user()->id, 'close_reason' => 'Fechamento fictício',
            ]);
            $this->refused(fn () => $record($director), 'bimestre_fechado');
            $this->forbidden(fn () => $service->revisar($teacher, $revision, 1, '2003-02-15', 0, 1));
            $coordinator->session()->put('astuti.two_factor.verified_at', now()->subSeconds(901)->getTimestamp());
            $this->forbidden(fn () => $service->revisar($coordinator, $revision, 1, '2003-02-15', 0, 1));
            app(TwoFactorSession::class)->markVerified($coordinator, $coordinator->user());
            $this->refused(fn () => $service->revisar($coordinator, $revision, 5, '2003-02-15', 0, 1), 'motivo_revisao_invalido');
            $closed = $service->revisar($coordinator, $revision, 1, '2003-02-15', 0, 1);
            $this->assertSame($closed, $service->revisar($coordinator, $revision, 1, '2003-02-15', 0, 1));
            $this->assertSame(3, $db->table(self::OBSERVATIONS)->count());
        });
    }

    public function test_datas_rubrica_dominios_e_alocacao(): void
    {
        $manager = $this->requestFor('municipal_manager');
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($manager, $director): void {
            $fixture = $this->fixture($db);
            $rubric = $this->published($manager);
            $draft = app(RubricaAlfabetizacaoService::class)->criarRascunho($manager, $rubric);
            $service = app(ObservacaoAlfabetizacaoService::class);
            $record = fn (string $date, string $version, int $writing = 1, int $reading = 0): string => $service->registrar($director, $fixture['entry'], $fixture['period'], $version, $date, $writing, $reading);
            $this->refused(fn () => $record('2003-02-30', $rubric), 'data_invalida');
            $this->refused(fn () => $record('2003-03-02', $rubric), 'data_observacao_futura');
            $this->refused(fn () => $record('2003-02-15', $draft), 'rubrica_nao_publicada');
            $this->refused(fn () => $record('2003-02-15', $rubric, 2), 'nivel_rubrica_invalido');
            $this->refused(fn () => $record('2003-02-15', $rubric, 1, -1), 'nivel_rubrica_invalido');
            $db->table('enrollment_class_allocations')->where('enrollment_id', $fixture['entry'])->update(['valid_until' => '2003-02-15']);
            $this->refused(fn () => $record('2003-02-15', $rubric), 'alocacao_curricular_nao_comprovada');
            $id = $record('2003-02-14', $rubric, 0, 0);
            $this->assertSame($fixture['class'], $db->table(self::OBSERVATIONS)->where('id', $id)->value('school_class_id'));
            $this->assertSame(1, $db->table(self::OBSERVATIONS)->count());
        });
    }

    public function test_concorrencia_real_rubrica_e_colisao_de_cadeias(): void
    {
        $manager = $this->requestFor('municipal_manager');
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        app(TenantContext::class)->runFor($this->municipioA, function () use ($manager, $director): void {
            $db = DB::connection('tenant');
            foreach ([self::VERSIONS, self::LEVELS, self::OBSERVATIONS] as $table) {
                $this->assertSame(0, $db->table($table)->count());
            }
            $process = null;
            try {
                $db->beginTransaction();
                $first = app(RubricaAlfabetizacaoService::class)->criarRascunho($manager);
                $name = 'literacy_test_'.Str::random(16);
                $process = $this->concurrent($manager, $name, ['kind' => 'draft']);
                $this->waitForLock($db, $process, $name);
                $db->commit();
                $process->wait();
                $this->assertSame(0, $process->getExitCode(), $process->getOutput());
                $second = trim($process->getOutput());
                $this->assertNotSame($first, $second);
                $this->assertSame(2, (int) $db->table(self::VERSIONS)->where('id', $second)->value('version'));
                $this->fillRubric($manager, $first);
                app(RubricaAlfabetizacaoService::class)->publicar($manager, $first);

                $fixture = $this->fixture($db);
                $service = app(ObservacaoAlfabetizacaoService::class);
                $left = $service->registrar($director, $fixture['entry'], $fixture['period'], $first, '2003-02-15', 1, 0);
                $right = $service->registrar($director, $fixture['entry'], $fixture['period'], $first, '2003-02-16', 0, 1);
                $db->beginTransaction();
                $revision = $service->revisar($director, $left, 2, '2003-02-17', 1, 0);
                $name = 'literacy_test_'.Str::random(16);
                $process = $this->concurrent($director, $name, ['kind' => 'revision', 'id' => $right, 'date' => '2003-02-17', 'writing' => 0, 'reading' => 1]);
                $this->waitForLock($db, $process, $name);
                $db->commit();
                $process->wait();
                $this->assertSame(0, $process->getExitCode(), $process->getOutput());
                $this->assertSame('data_observacao_conflitante', trim($process->getOutput()));
                $this->assertSame(3, $db->table(self::OBSERVATIONS)->count());
                $this->assertSame($revision, $db->table(self::OBSERVATIONS)->where('observation_id', $left)->where('revision', 2)->value('id'));

                // Mesmo predecessor, mesmos valores: o segundo serviço retorna
                // a revisão criada pelo primeiro, sem ramificação ou auditoria dupla.
                $db->beginTransaction();
                $rightRevision = $service->revisar($director, $right, 2, '2003-02-18', 0, 1);
                $name = 'literacy_test_'.Str::random(16);
                $process = $this->concurrent($director, $name, ['kind' => 'revision', 'id' => $right, 'date' => '2003-02-18', 'writing' => 0, 'reading' => 1]);
                $this->waitForLock($db, $process, $name);
                $db->commit();
                $process->wait();
                $this->assertSame(0, $process->getExitCode(), $process->getOutput());
                $this->assertSame($rightRevision, trim($process->getOutput()));
                $this->assertSame(4, $db->table(self::OBSERVATIONS)->count());
                $this->assertSame(4, $db->table('audit_logs')->where('auditable_type', ObservacaoAlfabetizacaoService::AUDIT_TYPE)->count());
            } finally {
                if (null !== $process && $process->isRunning()) {
                    $process->stop(1);
                }
                if ($db->transactionLevel() > 0) {
                    $db->rollBack();
                }
                // Somente nas bases descartáveis já verificadas no setUp;
                // todas as tabelas novas estavam vazias antes do teste.
                $db->statement('TRUNCATE TABLE literacy_observation_versions, literacy_rubric_levels, literacy_rubric_versions');
                $this->limparBaseTenantDescartavel();
            }
        });
    }

    private function waitForLock(Connection $db, Process $process, string $name): void
    {
        $process->start();
        $deadline = microtime(true) + 10;
        $waiting = false;
        do {
            $db->selectOne('SELECT pg_stat_clear_snapshot()');
            $waiting = 1 === (int) $db->selectOne(<<<'SQL'
                SELECT CAST(EXISTS (
                    SELECT 1 FROM pg_stat_activity a
                    WHERE a.application_name = ? AND pg_backend_pid() = ANY(pg_blocking_pids(a.pid))
                ) AS integer) AS waiting
                SQL, [$name])->waiting;
            if (! $waiting && $process->isRunning()) {
                usleep(20000);
            }
        } while (! $waiting && $process->isRunning() && microtime(true) < $deadline);
        $this->assertTrue($waiting, 'O segundo processo deve aguardar uma trava real da primeira transação.');
        $this->assertTrue($process->isRunning());
    }

    private function concurrent(Request $request, string $name, array $operation): Process
    {
        // Mesmo padrão do #479: outro processo PHP, banco PostgreSQL real,
        // configuração descartável via stdin e identidade sintética.
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            try {
                $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
                if (! $app->environment('testing')
                    || ! preg_match('/\A[a-z0-9_]+_test\z/D', $input['platform']['database'])
                    || ! preg_match('/\A[a-z0-9_]+_test\z/D', $input['tenant']['database'])
                    || $input['platform']['database'] === $input['tenant']['database']) {
                    exit(2);
                }
                config()->set('database.connections.platform', $input['platform']);
                config()->set('tenancy.connections', ['municipio_a' => $input['tenant']]);
                \Illuminate\Support\Facades\DB::purge('platform');
                \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2003-03-01 10:00:00', 'America/Sao_Paulo'));
                $municipality = \App\Models\Platform\Municipality::query()->findOrFail($input['municipality']);
                $actor = \App\Models\User::query()->findOrFail($input['actor']);
                $request = \Illuminate\Http\Request::create('/teste-alfabetizacao', 'POST');
                $request->setUserResolver(fn () => $actor);
                $request->setLaravelSession(new \Illuminate\Session\Store('literacy-test', new \Illuminate\Session\ArraySessionHandler(120)));
                $request->attributes->set('astuti.municipality', $municipality);
                app(\App\Security\TwoFactorSession::class)->markVerified($request, $actor);
                app(\App\Tenancy\TenantContext::class)->runFor($municipality, function () use ($request, $input): void {
                    $db = \Illuminate\Support\Facades\DB::connection('tenant');
                    $db->selectOne("SELECT set_config('application_name', ?, false)", [$input['name']]);
                    $db->statement("SET lock_timeout = '15s'");
                    $op = $input['operation'];
                    if ($op['kind'] === 'draft') {
                        echo app(\App\Alfabetizacao\RubricaAlfabetizacaoService::class)->criarRascunho($request);
                    } else {
                        echo app(\App\Alfabetizacao\ObservacaoAlfabetizacaoService::class)->revisar(
                            $request, $op['id'], 2, $op['date'], $op['writing'], $op['reading'],
                        );
                    }
                });
            } catch (\Illuminate\Validation\ValidationException $exception) {
                echo $exception->errors()['observacao_alfabetizacao'][0] ?? 'recusa_inesperada';
            } catch (\Throwable) {
                echo 'falha_inesperada';
                exit(4);
            }
            PHP;

        $process = new Process([PHP_BINARY, '-r', $script], base_path(), [
            'APP_ENV' => 'testing', 'APP_KEY' => config('app.key'),
        ]);
        $process->setInput(json_encode([
            'platform' => config('database.connections.platform'), 'tenant' => DB::connection('tenant')->getConfig(),
            'municipality' => $this->municipioA->id, 'actor' => $request->user()->id,
            'name' => $name, 'operation' => $operation,
        ], JSON_THROW_ON_ERROR));
        $process->setTimeout(25);

        return $process;
    }

    private function fixture(Connection $db): array
    {
        $year = (string) Str::uuid();
        $class = (string) Str::uuid();
        $student = (string) Str::uuid();
        $entry = (string) Str::uuid();
        $db->table('school_years')->insert([
            'id' => $year, 'year' => 2003, 'start_date' => '2003-02-01', 'end_date' => '2003-12-15', 'status' => 'active',
        ]);
        $period = $db->table('academic_periods')->where('school_year_id', $year)->where('kind', 'bimestre')->where('number', 1)->sole()->id;
        $db->table('school_classes')->insert([
            'id' => $class, 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year,
            'name' => 'Turma fictícia', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
        $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício']);
        $db->table('student_enrollments')->insert([
            'id' => $entry, 'student_id' => $student, 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year,
            'school_class_id' => $class, 'status' => 'active', 'started_at' => '2003-02-01',
        ]);
        $db->table('enrollment_class_allocations')->insert([
            'id' => (string) Str::uuid(), 'enrollment_id' => $entry, 'school_id' => self::ESCOLA_A1,
            'school_year_id' => $year, 'school_class_id' => $class, 'class_type' => 6, 'class_inep_stage_code' => 14,
            'valid_from' => '2003-02-01', 'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(),
            'source' => 'ingresso', 'reason' => 'Fixture fictícia',
        ]);

        return compact('year', 'class', 'student', 'entry', 'period');
    }

    private function fillRubric(Request $request, string $id): void
    {
        $service = app(RubricaAlfabetizacaoService::class);
        foreach ([1, 2] as $domain) {
            $service->incluirNivel($request, $id, $domain, 0, 'Não observado', 'Critério fictício');
            $service->incluirNivel($request, $id, $domain, 1, 'Nível fictício', 'Critério fictício');
        }
    }

    private function published(Request $manager): string
    {
        $service = app(RubricaAlfabetizacaoService::class);
        $id = $service->criarRascunho($manager);
        $this->fillRubric($manager, $id);

        return $service->publicar($manager, $id);
    }

    private function requestFor(string $role, array $schools = [], bool $verified = true): Request
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => app(Totp::class)->generateSecret(), 'two_factor_confirmed_at' => now()])->save();
        $request = Request::create('/teste-alfabetizacao', 'POST');
        $request->setUserResolver(fn (): User => $user);
        $request->setLaravelSession(new Store('literacy-test', new ArraySessionHandler(120)));
        $request->attributes->set('astuti.municipality', $this->municipioA);
        if ($verified) {
            app(TwoFactorSession::class)->markVerified($request, $user);
        }

        return $request;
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

    private function refused(callable $operation, string $reason): void
    {
        try {
            $operation();
            $this->fail('Operação incompatível aceita.');
        } catch (ValidationException $exception) {
            $this->assertSame([$reason], array_values($exception->errors())[0]);
        }
    }

    private function forbidden(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Operação não autorizada aceita.');
        } catch (AuthorizationException $exception) {
            $this->assertFalse($exception->hasStatus() && 403 !== $exception->status());
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }
}
