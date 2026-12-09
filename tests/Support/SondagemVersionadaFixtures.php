<?php

namespace Tests\Support;

use App\Alfabetizacao\ObservacaoAlfabetizacaoService;
use App\Alfabetizacao\RubricaAlfabetizacaoService;
use App\Models\User;
use App\Security\Totp;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Fixtures fictícias nas bases descartáveis validadas por TwoMunicipalityTestCase. */
trait SondagemVersionadaFixtures
{
    protected function contaSondagem(string $role, array $schools = [self::ESCOLA_A1]): User
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => app(Totp::class)->generateSecret(), 'two_factor_confirmed_at' => now()])->save();

        return $user;
    }

    protected function entrarSondagem(User $user, int $age = 0): void
    {
        $this->actingAs($user)->withSession(['astuti.two_factor' => [
            'user_id' => $user->id, 'secret_fingerprint' => hash('sha256', $user->two_factor_secret),
            'verified_at' => now()->subSeconds($age)->getTimestamp(),
        ]]);
    }

    protected function tenantSondagem(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, fn () => $callback(DB::connection('tenant')));
    }

    protected function prepararSondagem(): array
    {
        return $this->tenantSondagem(function (Connection $db): array {
            // Toda a preparação é atômica, inclusive vínculo/alocação.
            return $db->transaction(function () use ($db): array {
                foreach ([ObservacaoAlfabetizacaoService::TABLE, RubricaAlfabetizacaoService::LEVELS, RubricaAlfabetizacaoService::VERSIONS] as $table) {
                    $this->assertSame(0, $db->table($table)->count());
                }
                $year = Str::uuid()->toString();
                $class = Str::uuid()->toString();
                $other = Str::uuid()->toString();
                $db->table('school_years')->insert([
                    'id' => $year, 'year' => 2003, 'start_date' => '2003-02-01', 'end_date' => '2003-12-15', 'status' => 'active',
                ]);
                $period = $db->table('academic_periods')->where('school_year_id', $year)->where('kind', 'bimestre')->where('number', 1)->sole()->id;
                foreach ([$class => self::ESCOLA_A1, $other => self::ESCOLA_A2] as $id => $school) {
                    $db->table('school_classes')->insert([
                        'id' => $id, 'school_id' => $school, 'school_year_id' => $year,
                        'name' => '1º Ano Fictício', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                        'shift' => 'Manhã', 'status' => 'active',
                    ]);
                }
                $entries = [];
                foreach (['Aluno Fictício Um' => $class, 'Aluno Fictício Dois' => $class, 'Aluno Fictício Três' => $class, 'Aluno Externo Fictício' => $other] as $name => $classId) {
                    $school = $classId === $class ? self::ESCOLA_A1 : self::ESCOLA_A2;
                    $student = Str::uuid()->toString();
                    $entry = Str::uuid()->toString();
                    $db->table('students')->insert(['id' => $student, 'full_name' => $name]);
                    $db->table('student_enrollments')->insert([
                        'id' => $entry, 'student_id' => $student, 'school_id' => $school, 'school_year_id' => $year,
                        'school_class_id' => $classId, 'status' => 'active', 'started_at' => '2003-02-01',
                    ]);
                    $db->table('enrollment_class_allocations')->insert([
                        'id' => Str::uuid()->toString(), 'enrollment_id' => $entry, 'school_id' => $school,
                        'school_year_id' => $year, 'school_class_id' => $classId, 'class_type' => 6, 'class_inep_stage_code' => 14,
                        'valid_from' => '2003-02-01', 'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id,
                        'source' => 'ingresso', 'reason' => 'Fixture fictícia',
                    ]);
                    $entries[] = $entry;
                }

                return compact('year', 'class', 'other', 'period', 'entries');
            });
        });
    }

    protected function publicarSondagem(User $manager, int $code = 1): string
    {
        $request = Request::create('/teste-rubrica', 'POST');
        $request->setUserResolver(fn (): User => $manager);
        $request->setLaravelSession(new Store('literacy-test', new ArraySessionHandler(120)));
        $request->attributes->set('astuti.municipality', $this->municipioA);
        app(TwoFactorSession::class)->markVerified($request, $manager);

        return $this->tenantSondagem(function (Connection $db) use ($request, $code): string {
            return $db->transaction(function () use ($request, $code): string {
                $service = app(RubricaAlfabetizacaoService::class);
                $id = $service->criarRascunho($request);
                foreach ([1, 2] as $domain) {
                    $service->incluirNivel($request, $id, $domain, 0, 'Não observado', 'Critério fictício');
                    $service->incluirNivel($request, $id, $domain, $code, 'Nível fictício '.$code, 'Critério fictício');
                }

                return $service->publicar($request, $id);
            });
        });
    }

    protected function atribuirDocenteSondagem(User $teacher, string $class, string $start = '2003-02-01'): string
    {
        return $this->tenantSondagem(function (Connection $db) use ($teacher, $class, $start): string {
            return $db->transaction(function () use ($db, $teacher, $class, $start): string {
                $staff = Str::uuid()->toString();
                $assignment = Str::uuid()->toString();
                $db->table('staff_members')->insert([
                    'id' => $staff, 'school_id' => self::ESCOLA_A1, 'full_name' => 'Docente fictício', 'role' => 'teacher',
                    'institutional_email' => $teacher->email, 'status' => 'active',
                ]);
                $db->table('class_teacher_assignments')->insert([
                    'id' => $assignment, 'school_class_id' => $class, 'staff_member_id' => $staff,
                    'subject' => 'Polivalente', 'is_main' => true, 'starts_on' => $start,
                ]);

                return $assignment;
            });
        });
    }

    protected function urlSondagem(array $fixture): string
    {
        return '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$fixture['class'].'/alfabetizacao';
    }

    protected function limparSondagem(): void
    {
        $this->tenantSondagem(function (Connection $db): void {
            // Somente bancos descartáveis já verificados no setUp. As três
            // tabelas imutáveis são limpas juntas, antes de suas referências.
            $db->statement('TRUNCATE TABLE literacy_observation_versions, literacy_rubric_levels, literacy_rubric_versions');
            $this->limparBaseTenantDescartavel();
        });
    }
}
