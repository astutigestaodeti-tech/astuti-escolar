<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\AlimentacaoEscolar\CardapioVersionadoService;
use App\AlimentacaoEscolar\ExecucaoRefeicoesService;
use App\Audit\AuditTrail;
use App\Models\Platform\Membership;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use App\Security\Totp;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\CensusAllocationFixture;
use Tests\Support\TwoMunicipalityTestCase;

final class ExecucaoRefeicoesServiceTest extends TwoMunicipalityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-03-01 10:00:00', 'America/Sao_Paulo'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_estados_revisoes_versao_tecnica_e_escola_propria(): void
    {
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $kitchen = $this->requestFor(Membership::SCHOOL_KITCHEN, [self::ESCOLA_A1]);
        $outside = $this->requestFor(Membership::SCHOOL_KITCHEN, [self::ESCOLA_A2]);
        $secretary = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $manager = $this->requestFor('municipal_manager');
        $missing = $this->requestFor(Membership::SCHOOL_KITCHEN, [self::ESCOLA_A1], false);
        $this->tenant(function (Connection $db) use ($rt, $director, $kitchen, $outside, $secretary, $manager, $missing): void {
            [$year, $menu, $recipe] = $this->menuFixture($db, $rt);
            $s = app(ExecucaoRefeicoesService::class);
            $school = self::ESCOLA_A1;
            $day = '2027-03-01';
            $read = fn (Request $request): array => $s->consultarDia($request, $school, $year, 3, $day);
            $initial = $read($kitchen);
            $this->assertSame(['not_recorded', 'not_recorded', 'not_recorded', 'not_recorded'], array_column($initial['refeicoes'], 'estado'));
            $this->assertNull($initial['alunos_esperados']['quantidade']);
            foreach ([$outside, $secretary, $manager, $rt, $missing] as $forbidden) {
                $this->forbidden(fn () => $read($forbidden));
                $this->forbidden(fn () => $s->registrar($forbidden, $school, $menu, $day, 2, 'planned', 25, null, null, null, null, null, true));
            }
            $this->refused(fn () => $s->registrar($director, $school, $menu, $day, 2, 'planned', 25, null, null, null, null, null, false), 'confirmacao_ou_data_invalida');
            $this->refused(fn () => $s->registrar($director, $school, $menu, '2027-03-03', 2, 'planned', 25, null, null, null, null, null, true), 'confirmacao_ou_data_invalida');
            $first = $s->registrar($director, $school, $menu, $day, 2, 'planned', 25, null, null, null, null, null, true);
            $original = $db->table(ExecucaoRefeicoesService::TABLE)->where('id', $first)->sole();
            $this->refused(fn () => $s->registrar($director, $school, $menu, $day, 2, 'planned', 25, null, null, null, null, null, true), 'revisao_desatualizada_ou_invalida');
            $second = $s->revisar($kitchen, $school, $menu, $day, 2, $first, 2, 'produced', 25, 30, null, null, null, null, true);
            $this->refused(fn () => $s->revisar($director, $school, $menu, $day, 2, $first, 1, 'produced', 25, 30, null, null, null, null, true), 'revisao_desatualizada_ou_invalida');
            $this->assertSame('produced', $read($director)['refeicoes'][1]['estado']);
            $cardapio = app(CardapioVersionadoService::class);
            $wrong = $cardapio->confirmarVersaoServida($rt, self::ESCOLA_A2, $menu, $day, 2, [$recipe]);
            $this->refused(fn () => $s->revisar($director, $school, $menu, $day, 2, $second, 2, 'served', 25, 30, 26, 4, $wrong, null, true), 'versao_servida_incompativel');
            $technical = $cardapio->confirmarVersaoServida($rt, $school, $menu, $day, 2, [$recipe]);
            $this->assertTrue($read($director)['refeicoes'][1]['confirmacao_tecnica_sem_execucao_servida']);
            $this->refused(fn () => $s->revisar($director, $school, $menu, $day, 2, $second, 2, 'served', 25, 30, 26, 5, $technical, null, true), 'estado_ou_quantidades_incompativeis');
            $third = $s->revisar($director, $school, $menu, $day, 2, $second, 2, 'served', 25, 30, 26, 4, $technical, null, true);
            $this->refused(fn () => $s->registrar($kitchen, $school, $menu, $day, 1, 'zero', null, null, 0, null, null, null, true), 'estado_ou_quantidades_incompativeis');
            $s->registrar($kitchen, $school, $menu, $day, 1, 'zero', 5, 0, 0, 0, null, 1, true);
            $this->refused(fn () => $s->registrar($director, $school, $menu, $day, 3, 'cancelled', 7, null, 0, null, null, 5, true), 'estado_ou_quantidades_incompativeis');
            $s->registrar($director, $school, $menu, $day, 3, 'cancelled', 7, null, null, null, null, 5, true);
            $r = $read($director);
            $this->assertSame(['zero', 'served', 'cancelled', 'not_recorded'], array_column($r['refeicoes'], 'estado'));
            $this->assertSame(0, (int) $r['refeicoes'][0]['atual']['served_portions']);
            $this->assertNull($r['refeicoes'][2]['atual']['served_portions']);
            $this->assertNull($r['refeicoes'][3]['atual']);
            $this->assertSame([$third, $second, $first], array_column($r['refeicoes'][1]['historico'], 'id'));
            $this->assertSame($technical, $r['refeicoes'][1]['atual']['served_version_id']);
            $this->assertEquals($original, $db->table(ExecucaoRefeicoesService::TABLE)->where('id', $first)->sole());
            $this->assertSame(0, $db->table('school_meal_servings')->count());
            $this->assertSame('not_recorded', $s->consultarDia($outside, self::ESCOLA_A2, $year, 3, $day)['refeicoes'][1]['estado']);
            $this->travel(16)->minutes();
            $this->forbidden(fn () => $read($kitchen));
            foreach ($db->table('audit_logs')->where('auditable_type', ExecucaoRefeicoesService::AUDIT_TYPE)->get() as $log) {
                $this->assertNull($log->before);
                $meta = json_decode($log->after, true, flags: JSON_THROW_ON_ERROR);
                foreach (['planned_portions', 'produced_portions', 'served_portions', 'leftover_portions', 'reason_code', 'revision_reason_code', 'student_id', 'recorded_by'] as $key) {
                    $this->assertArrayNotHasKey($key, $meta);
                }
            }
        });
    }

    public function test_integridade_sql_fonte_preservada_e_auditoria_atomica(): void
    {
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($rt, $director): void {
            [$year, $menu, $recipe] = $this->menuFixture($db, $rt);
            $s = app(ExecucaoRefeicoesService::class);
            $day = '2027-03-01';
            $school = self::ESCOLA_A1;
            $this->mock(AuditTrail::class, function ($mock): void {
                $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            });
            try {
                $s->registrar($director, $school, $menu, $day, 2, 'cancelled', 10, null, null, null, null, 5, true);
                $this->fail('Falha de auditoria ignorada.');
            } catch (RuntimeException $e) {
                $this->assertSame('Falha fictícia de auditoria', $e->getMessage());
            }
            $this->assertSame(0, $db->table(ExecucaoRefeicoesService::TABLE)->count());
            $this->app->forgetInstance(AuditTrail::class);
            $id = $s->registrar($director, $school, $menu, $day, 2, 'cancelled', 10, null, null, null, null, 5, true);
            $row = (array) $db->table(ExecucaoRefeicoesService::TABLE)->where('id', $id)->sole();
            unset($row['recorded_at']);
            $this->denied($db, fn () => $db->table(ExecucaoRefeicoesService::TABLE)->where('id', $id)->update(['status' => 'zero']), '23514');
            $this->denied($db, fn () => $db->table(ExecucaoRefeicoesService::TABLE)->where('id', $id)->delete(), '23514');
            $this->denied($db, fn () => $db->table(ExecucaoRefeicoesService::TABLE)->insert([...$row, 'id' => Str::uuid()->toString(), 'menu_version_id' => Str::uuid()->toString()]), '23514');
            $this->denied($db, fn () => $db->table(ExecucaoRefeicoesService::TABLE)->insert([...$row, 'id' => Str::uuid()->toString(), 'revision' => 2, 'previous_version_id' => $id, 'revision_reason_code' => 1, 'meal_code' => 3]), '23514');
            $this->denied($db, fn () => $db->table(ExecucaoRefeicoesService::TABLE)->insert([...$row, 'id' => Str::uuid()->toString(), 'revision' => 2, 'previous_version_id' => $id, 'revision_reason_code' => 1, 'reason_code' => null]), '23514');
            $cardapio = app(CardapioVersionadoService::class);
            $genre = $cardapio->incluirGenero($rt, 'Outro gênero fictício');
            $draft = $cardapio->salvarFicha($rt, null, 'Outra ficha fictícia', 'Preparar em água.', 10, [['genre_id' => $genre, 'unit' => 'g', 'per_capita' => 20]]);
            $replacement = $cardapio->validarFicha($rt, $draft);
            try {
                $cardapio->registrarExcecao($director, $school, $menu, $day, 2, 1, $replacement, 1);
                $this->fail('Exceção alterou execução preservada.');
            } catch (ValidationException $exception) {
                $this->assertSame(['cardapio_fato_incompativel'], $exception->errors()['cardapio_versionado']);
            }
            $this->travelTo(Carbon::parse('2027-03-03 10:00:00', 'America/Sao_Paulo'));
            app(TwoFactorSession::class)->markVerified($director, $director->user());
            app(TwoFactorSession::class)->markVerified($rt, $rt->user());
            $s->registrar($director, $school, $menu, '2027-03-03', 2, 'zero', null, null, 0, null, null, 1, true);
            $next = $cardapio->salvarCardapio($rt, $menu, $year, 3, '2027-03-03', '2027-03-06', [
                ['day' => '2027-03-03', 'meal' => 2, 'recipes' => [$recipe]],
            ]);
            try {
                $cardapio->publicarCardapio($rt, $next);
                $this->fail('Publicação alterou execução preservada.');
            } catch (ValidationException $exception) {
                $this->assertSame(['cardapio_fato_incompativel'], $exception->errors()['cardapio_versionado']);
            }
            $this->denied($db, fn () => $db->statement('TRUNCATE TABLE pnae_menu_served_versions, pnae_menu_exceptions, pnae_menu_versions'), '23514');
            $migration = require database_path('migrations/tenant/2026_12_09_000093_create_pnae_meal_execution_versions.php');
            $this->denied($db, fn () => $migration->down(), '23514');
            config()->set('database.connections.execution_concurrent', $db->getConfig());
            DB::purge('execution_concurrent');
            $second = DB::connection('execution_concurrent');
            try {
                $second->beginTransaction();
                $this->assertFalse($second->selectOne('SELECT pg_try_advisory_xact_lock(CAST(? AS bigint)) AS acquired', [ExecucaoRefeicoesService::LOCK_KEY])->acquired);
            } finally {
                $second->rollBack();
                DB::purge('execution_concurrent');
            }
        });
    }

    public function test_referencia_de_alunos_por_codigo_e_historico_sem_inferencia_textual(): void
    {
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($rt, $director): void {
            [$year] = $this->menuFixture($db, $rt);
            $t = SchoolClass::query()->create([
                'id' => Str::uuid()->toString(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year,
                'name' => 'Creche fictícia', 'stage' => 'Educação Infantil', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
            ]);
            SchoolClassCensus::query()->create(['school_class_id' => $t->id, 'inep_stage_code' => 14, 'class_type' => 6, 'mediation' => 1]);
            $p = Student::query()->create(['id' => Str::uuid()->toString(), 'full_name' => 'Pessoa fictícia', 'birth_date' => '2018-04-01']);
            $v = StudentEnrollment::query()->create([
                'id' => Str::uuid()->toString(), 'student_id' => $p->id, 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year,
                'school_class_id' => $t->id, 'started_at' => '2027-02-01', 'status' => 'active',
            ]);
            CensusAllocationFixture::add($v, $t, 14, 6, '2027-02-01');
            $s = app(ExecucaoRefeicoesService::class);
            $r = $s->consultarDia($director, self::ESCOLA_A1, $year, 3, '2027-03-01');
            $this->assertSame(1, $r['alunos_esperados']['quantidade']);
            $this->assertSame(0, $s->consultarDia($director, self::ESCOLA_A1, $year, 1, '2027-03-01')['alunos_esperados']['quantidade']);
            $this->assertNull($s->consultarDia($director, self::ESCOLA_A1, $year, 6, '2027-03-01')['alunos_esperados']['quantidade']);
            $this->assertStringNotContainsString($p->id, json_encode($r, JSON_THROW_ON_ERROR));
            $this->assertStringNotContainsString($v->id, json_encode($r, JSON_THROW_ON_ERROR));
        });
    }

    private function menuFixture(Connection $db, Request $rt): array
    {
        $this->assignment($db, $rt);
        $year = $this->year($db);
        $s = app(CardapioVersionadoService::class);
        $genre = $s->incluirGenero($rt, 'Gênero fictício');
        $draft = $s->salvarFicha($rt, null, 'Ficha fictícia', 'Preparar em água.', 20, [['genre_id' => $genre, 'unit' => 'g', 'per_capita' => 20]]);
        $recipe = $s->validarFicha($rt, $draft);
        $slots = [];
        foreach ([1, 2, 3, 4] as $meal) {
            $slots[] = ['day' => '2027-03-01', 'meal' => $meal, 'recipes' => [$recipe]];
        }
        $slots[] = ['day' => '2027-03-03', 'meal' => 2, 'recipes' => [$recipe]];
        $menuDraft = $s->salvarCardapio($rt, null, $year, 3, '2027-03-01', '2027-03-06', $slots);

        return [$year, $s->publicarCardapio($rt, $menuDraft), $recipe];
    }

    private function denied(Connection $db, callable $operation, string $code): void
    {
        try {
            $db->transaction(fn () => $operation());
            $this->fail('SQL incompatível aceito.');
        } catch (QueryException $e) {
            $this->assertSame($code, (string) $e->getCode());
        }
    }

    private function year(Connection $db): string
    {
        $id = Str::uuid()->toString();
        $db->table('school_years')->insert([
            'id' => $id, 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active',
        ]);

        return $id;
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

    private function requestFor(string $role, array $schools = [], bool $verified = true): Request
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => app(Totp::class)->generateSecret(), 'two_factor_confirmed_at' => now()])->save();
        $request = Request::create('/teste-execucao-refeicoes', 'POST');
        $request->setUserResolver(fn (): User => $user);
        $request->setLaravelSession(new Store('execucao-refeicoes', new ArraySessionHandler(120)));
        $request->attributes->set('astuti.municipality', $this->municipioA);
        if ($verified) {
            app(TwoFactorSession::class)->markVerified($request, $user);
        }

        return $request;
    }

    private function assignment(Connection $db, Request $request, int $type = 1, array $changes = []): string
    {
        $id = (string) Str::uuid();
        $db->table(AtribuicaoNutricionistaService::TABLE)->insert([
            'id' => $id, 'user_id' => $request->user()->id, 'assignment_type' => $type,
            'crn_region' => 8, 'crn_number' => '900001', 'credential_number' => 'DOC-FICTICIO',
            'credential_valid_until' => '2027-12-31', 'designation_reference' => 'Portaria fictícia',
            'direct_individual_employment' => $type === 1, 'valid_from' => '2027-03-01',
            'recorded_by' => $this->auditFixtureUser->id, ...$changes,
        ]);

        return $id;
    }

    private function refused(callable $operation, string $reason): void
    {
        try {
            $operation();
            $this->fail('Operação incompatível aceita.');
        } catch (ValidationException $exception) {
            $this->assertSame([$reason], $exception->errors()['execucao_refeicoes']);
        }
    }

    private function forbidden(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Operação não autorizada aceita.');
        } catch (AuthorizationException $exception) {
            $this->assertFalse($exception->hasStatus() && $exception->status() !== 403);
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }
}
