<?php

namespace Tests\Feature\Students;

use App\Models\User;
use App\Security\TwoFactorSession;
use App\Students\StudentMergeInventory;
use App\Students\StudentMergeService;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\TwoMunicipalityTestCase;

/** Serviço sem rotas expostas nesta entrega parcial. Fixtures sempre revertidas. */
final class StudentMergeServiceTest extends TwoMunicipalityTestCase
{
    public function test_previa_movimentos_desfazer_e_reenvio(): void
    {
        $this->scenario(function (Connection $db, Request $request, string $kept, string $merged): void {
            $db->table('student_census')->insert(['student_id' => $merged]);
            $service = app(StudentMergeService::class);
            $preview = $service->preview($request, $kept, $merged);
            $this->assertSame([], $preview['blockers']);
            $this->assertSame(['move' => 1, 'stay' => 0], $preview['counts']['student_census']);
            $this->assertSame('********', $preview['merged']['cpf']);
            $this->assertTrue($preview['requires_acknowledgement']);
            $this->assertStringNotContainsString('123.456.789-09', json_encode($preview, JSON_THROW_ON_ERROR));
            $reason = 'Conferência de duplicidade fictícia';
            $id = $service->merge($request, $kept, $merged, $preview['sha256'], $reason, true);
            $this->assertSame($id, $service->merge($request, $kept, $merged, $preview['sha256'], $reason, true));
            $this->assertSame($kept, $db->table('students')->where('id', $merged)->value('merged_into_id'));
            $this->assertSame($kept, $db->table('student_census')->value('student_id'));
            $this->assertSame(1, $db->table('student_merge_moves')->where('merge_id', $id)->count());
            $this->assertSame(1, $db->table('audit_logs')->where('action', 'student.merged')->count());

            $service->revert($request, $id, 'Revisão de duplicidade fictícia');
            $service->revert($request, $id, 'Revisão de duplicidade fictícia');
            $this->assertNull($db->table('students')->where('id', $merged)->value('merged_into_id'));
            $this->assertSame($merged, $db->table('student_census')->value('student_id'));
            $this->assertNotNull($db->table('student_merges')->where('id', $id)->value('reverted_at'));
            $this->assertSame(1, $db->table('audit_logs')->where('action', 'student.merge_reverted')->count());
            $this->assertSame(2, $db->table('students')->whereIn('id', [$kept, $merged])->count());
        });
    }

    public function test_perfil_preservado_previa_desatualizada_e_ciencia(): void
    {
        $this->scenario(function (Connection $db, Request $request, string $kept, string $merged): void {
            $service = app(StudentMergeService::class);
            $preview = $service->preview($request, $kept, $merged);
            $this->assertSame([], $preview['blockers']);
            $reason = 'Conferência de duplicidade fictícia';
            $this->recusa(fn () => $service->merge($request, $kept, $merged, $preview['sha256'], $reason, false), 'unificacao');
            $this->recusa(fn () => $service->merge($request, $kept, $merged, $preview['sha256'], 'curto', true), 'motivo');

            $db->table('student_health_profiles')->insert(['student_id' => $merged]);
            $this->recusa(fn () => $service->merge($request, $kept, $merged, $preview['sha256'], $reason, true), 'unificacao');
            $db->table('student_health_profiles')->insert(['student_id' => $kept]);
            $preview = $service->preview($request, $kept, $merged);
            $this->assertSame([], $preview['blockers']);
            $this->assertSame(['move' => 0, 'stay' => 1], $preview['counts']['student_health_profiles']);
            $this->assertCount(1, $preview['warnings']);
            $this->recusa(fn () => $service->merge($request, $kept, $merged, $preview['sha256'], $reason, false), 'unificacao');
            $this->assertSame(0, $db->table('student_merges')->count());
        });
    }

    public function test_reversao_recusa_registro_novo_e_preserva_toda_a_operacao(): void
    {
        $this->scenario(function (Connection $db, Request $request, string $kept, string $merged): void {
            $db->table('student_census')->insert(['student_id' => $merged]);
            $service = app(StudentMergeService::class);
            $preview = $service->preview($request, $kept, $merged);
            $id = $service->merge($request, $kept, $merged, $preview['sha256'], 'Conferência de duplicidade fictícia', true);
            $db->table('student_health_profiles')->insert(['student_id' => $kept]);
            $this->recusa(fn () => $service->revert($request, $id, 'Revisão de duplicidade fictícia'), 'unificacao');
            $this->assertSame($kept, $db->table('students')->where('id', $merged)->value('merged_into_id'));
            $this->assertSame($kept, $db->table('student_census')->value('student_id'));
            $this->assertNull($db->table('student_merges')->where('id', $id)->value('reverted_at'));
        });
    }

    public function test_inventario_e_segundo_fator_no_servico(): void
    {
        $this->scenario(function (Connection $db, Request $request, string $kept, string $merged): void {
            $this->assertCount(20, StudentMergeInventory::MUTABLE + StudentMergeInventory::HISTORICAL);
            $this->assertTrue(app(StudentMergeInventory::class)->schemaMatches($db));
            $service = app(StudentMergeService::class);
            $preview = $service->preview($request, $kept, $merged);
            app(TwoFactorSession::class)->clear($request);
            try {
                $service->merge($request, $kept, $merged, $preview['sha256'], 'Conferência de duplicidade fictícia', true);
                $this->fail('Gravação sem segundo fator.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
            $this->assertSame(0, $db->table('student_merges')->count());
        });
    }

    public function test_perfis_e_responsaveis_preservados_com_ciencia_e_reversao(): void
    {
        $this->scenario(function (Connection $db, Request $request, string $kept, string $merged): void {
            // Nomes e nascimentos iguais: somente os avisos exigem ciência.
            $db->table('students')->where('id', $merged)->update(['full_name' => 'Aluno Fictício Mantido', 'birth_date' => '2019-01-01']);
            $tables = ['student_health_profiles', 'student_special_education', 'student_census'];
            $service = app(StudentMergeService::class);
            foreach ($tables as $table) {
                $db->table($table)->insert(['student_id' => $merged]);
            }
            $before = $service->preview($request, $kept, $merged);
            $this->assertFalse($before['requires_acknowledgement']);
            foreach ($tables as $table) {
                $db->table($table)->insert(['student_id' => $kept]);
            }

            $shared = (string) Str::uuid();
            $primary = (string) Str::uuid();
            $other = (string) Str::uuid();
            foreach ([$shared, $primary, $other] as $guardian) {
                $db->table('guardians')->insert(['id' => $guardian, 'full_name' => 'Responsável Fictício', 'phone' => '11900000000']);
            }
            $sharedLink = (string) Str::uuid();
            $primaryLink = (string) Str::uuid();
            $otherLink = (string) Str::uuid();
            foreach ([
                [(string) Str::uuid(), $kept, $shared, true],
                [$sharedLink, $merged, $shared, false],
                [$primaryLink, $merged, $primary, true],
                [$otherLink, $merged, $other, false],
            ] as [$id, $student, $guardian, $isPrimary]) {
                $db->table('student_guardians')->insert(['id' => $id, 'student_id' => $student, 'guardian_id' => $guardian,
                    'relationship' => 'other', 'is_primary_contact' => $isPrimary]);
            }
            $reason = 'Conferência de duplicidade fictícia';
            $plan = $service->preview($request, $kept, $merged);
            $this->assertSame([], $plan['blockers']);
            $this->assertCount(5, $plan['warnings']);
            $this->assertTrue($plan['requires_acknowledgement']);
            foreach ($tables as $table) {
                $this->assertSame(['move' => 0, 'stay' => 1], $plan['counts'][$table]);
            }
            $this->assertSame(['move' => 1, 'stay' => 2], $plan['counts']['student_guardians']);
            $this->recusa(fn () => $service->merge($request, $kept, $merged, $before['sha256'], $reason, true), 'unificacao');
            $this->recusa(fn () => $service->merge($request, $kept, $merged, $plan['sha256'], $reason, false), 'unificacao');

            $original = fn (): array => array_map(fn (string $table): array => (array) $db->table($table)->where('student_id', $merged)->first(), $tables);
            $links = fn (): array => $db->table('student_guardians')->whereIn('id', [$sharedLink, $primaryLink])->orderBy('id')->get()->all();
            $originalProfiles = $original();
            $originalLinks = $links();
            $id = $service->merge($request, $kept, $merged, $plan['sha256'], $reason, true);
            $this->assertSame($originalProfiles, $original());
            $this->assertEquals($originalLinks, $links());
            $this->assertSame([$otherLink], $db->table('student_merge_moves')->where('merge_id', $id)->pluck('row_id')->all());
            $this->assertSame($kept, $db->table('student_guardians')->where('id', $otherLink)->value('student_id'));
            $this->assertSame([], $service->reversalPreview($request, $id)['blockers']);

            // O gatilho vigente recusa nova referência e alteração explícita da FK.
            foreach ([...$tables, 'student_guardians'] as $table) {
                try {
                    $db->transaction(fn () => $db->table($table)->where('student_id', $merged)->update(['student_id' => $merged]));
                    $this->fail('Referência unificada deveria ser recusada.');
                } catch (QueryException $exception) {
                    $this->assertSame('23514', (string) $exception->getCode());
                }
            }

            $service->revert($request, $id, 'Revisão de duplicidade fictícia');
            $this->assertSame($originalProfiles, $original());
            $this->assertEquals($originalLinks, $links());
            $this->assertSame($merged, $db->table('student_guardians')->where('id', $otherLink)->value('student_id'));
        });
    }

    public function test_reversao_detecta_edicao_direta_de_registro_preservado(): void
    {
        $this->scenario(function (Connection $db, Request $request, string $kept, string $merged): void {
            $db->table('student_census')->insert([['student_id' => $kept], ['student_id' => $merged]]);
            $service = app(StudentMergeService::class);
            $plan = $service->preview($request, $kept, $merged);
            $id = $service->merge($request, $kept, $merged, $plan['sha256'], 'Conferência fictícia de duplicidade', true);
            // SQL direto sem escrever a FK não é interceptado pela migration 000096.
            // A assinatura pós-operação precisa detectar até esta alteração.
            $db->table('student_census')->where('student_id', $merged)->update(['updated_at' => now()]);
            $this->assertNotEmpty($service->reversalPreview($request, $id)['blockers']);
            $this->recusa(fn () => $service->revert($request, $id, 'Revisão fictícia de duplicidade'), 'unificacao');
        });
    }

    private function recusa(callable $action, string $field): void
    {
        try {
            $action();
            $this->fail('A operação deveria ser recusada.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    private function scenario(callable $test): void
    {
        $user = $this->criarUsuario('unificacao-ficticia@example.invalid');
        $this->vincular($user, $this->municipioA, 'municipal_manager');
        $user->forceFill(['two_factor_secret' => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 'two_factor_confirmed_at' => now()])->save();
        $request = Request::create('/teste-unificacao', 'POST');
        $session = new Store('unificacao-teste', new ArraySessionHandler(120));
        $session->start();
        $request->setLaravelSession($session);
        $request->setUserResolver(fn (): User => $user);
        // Teste do contrato do serviço: estado de sessão confirmado. O teste
        // HTTP do desafio TOTP real pertence à etapa de publicação das rotas.
        app(TwoFactorSession::class)->markVerified($request, $user);

        app(TenantContext::class)->runFor($this->municipioA, function () use ($request, $test): void {
            $db = DB::connection('tenant');
            $db->beginTransaction();
            try {
                $kept = (string) Str::uuid();
                $merged = (string) Str::uuid();
                $db->table('students')->insert([
                    ['id' => $kept, 'full_name' => 'Aluno Fictício Mantido', 'birth_date' => '2019-01-01', 'cpf' => null],
                    ['id' => $merged, 'full_name' => 'Aluno Fictício Duplicado', 'birth_date' => '2019-02-01', 'cpf' => '123.456.789-09'],
                ]);
                $test($db, $request, $kept, $merged);
            } finally {
                $db->rollBack();
            }
        });
    }
}
