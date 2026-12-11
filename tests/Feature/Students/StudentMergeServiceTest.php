<?php

namespace Tests\Feature\Students;

use App\Models\User;
use App\Security\TwoFactorSession;
use App\Students\StudentMergeInventory;
use App\Students\StudentMergeService;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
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

    public function test_conflito_de_perfil_previa_desatualizada_e_ciencia(): void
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
            $this->assertContains('Conflito de unicidade: student_health_profiles.', $preview['blockers']);
            $this->recusa(fn () => $service->merge($request, $kept, $merged, $preview['sha256'], $reason, true), 'unificacao');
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
