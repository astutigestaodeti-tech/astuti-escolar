<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\AlimentacaoEscolar\LeituraOperacionalCozinha;
use App\Audit\AuditTrail;
use App\Models\Platform\Membership;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Tests\Support\CozinhaOperacionalFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class LeituraOperacionalCozinhaTest extends TwoMunicipalityTestCase
{
    use CozinhaOperacionalFixtures;

    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    public function test_consulta_e_impressao_minimizadas_colisao_e_catalogo_historico(): void
    {
        $ids = $this->prepararCozinha();
        try {
            $user = $this->criarUsuario('cozinha-ficticia@example.invalid');
            $this->vincular($user, $this->municipioA, Membership::SCHOOL_KITCHEN, [self::ESCOLA_A1]);
            $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
            $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
                'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
            ])->assertRedirect();
            $url = $this->url();
            foreach ([$url, $url.'?imprimir=1'] as $page) {
                $response = $this->get($page)->assertOk()
                    ->assertSee('Ana Silva')->assertSee('Ana S.')->assertSee('Pedro O.')->assertSee('Luz')
                    ->assertSee('Turma fictícia A')->assertSee('Turma fictícia B')->assertSee('Turma a confirmar com a direção')
                    ->assertSee('identificação semelhante')->assertSee('Item operacional antigo')->assertSee('Evitar')
                    ->assertSee('Esta lista vale somente para o dia da emissão.')
                    ->assertSee('não significa ausência de restrição alimentar');
                $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
                $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
                foreach (['Ana Intermediária Silva', 'Ana Outra Santos', 'Ana Diferente Sousa', 'Pedro Nome Oliveira', 'Ana Santos',
                    'Pendente', 'Encerrado', 'Futuro', 'Transferido', 'Excluido', 'Anterior', 'Externo',
                    'Item operacional novo', 'confirmation_basis', 'confirmation_document_date', 'confirmed_by',
                    'student_id', 'catalog_version', '900001', 'CID', 'diagnóstico', 'CRN', 'ART', 'DQT'] as $forbidden) {
                    $response->assertDontSee($forbidden);
                }
                foreach ($ids as $identifiers) {
                    foreach ($identifiers as $id) {
                        $response->assertDontSee($id);
                    }
                }
            }
            $this->get($url.'?data=2020-01-01')->assertUnprocessable();
            $this->get($url.'?escola='.self::ESCOLA_A2)->assertUnprocessable();
            $this->get($this->url(self::ESCOLA_A2))->assertForbidden();
            app(TenantContext::class)->runFor($this->municipioA, function () use ($user): void {
                $logs = DB::connection('tenant')->table('audit_logs')->where('action', LeituraOperacionalCozinha::AUDIT_TYPE.'.viewed')->get();
                $this->assertCount(2, $logs);
                foreach ($logs as $log) {
                    $this->assertSame($user->id, $log->user_id);
                    $this->assertSame(self::ESCOLA_A1, $log->auditable_id);
                    $this->assertNull($log->before);
                    $this->assertEquals([
                        'school_id' => self::ESCOLA_A1, 'data' => today('America/Sao_Paulo')->toDateString(), 'quantidade' => 4,
                    ], json_decode($log->after, true, flags: JSON_THROW_ON_ERROR));
                }
            });
        } finally {
            $this->limparCozinha();
        }
    }

    public function test_direcao_secretaria_e_consulta_vazia_sao_auditadas(): void
    {
        foreach (['school_director', 'school_secretary'] as $role) {
            $user = $this->criarUsuario($role.'-cozinha@example.invalid');
            $this->vincular($user, $this->municipioA, $role, [self::ESCOLA_A1]);
            $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
            $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
                'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
            ])->assertRedirect();
            $this->get($this->url())->assertOk()->assertSee('Nenhuma orientação alimentar confirmada');
        }
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $logs = DB::connection('tenant')->table('audit_logs')->where('action', LeituraOperacionalCozinha::AUDIT_TYPE.'.viewed')->get();
            $this->assertCount(2, $logs);
            foreach ($logs as $log) {
                $this->assertEquals([
                    'school_id' => self::ESCOLA_A1, 'data' => today('America/Sao_Paulo')->toDateString(), 'quantidade' => 0,
                ], json_decode($log->after, true, flags: JSON_THROW_ON_ERROR));
            }
        });
    }

    public function test_revogacao_de_escopo_entre_consulta_e_entrega_bloqueia_auditoria(): void
    {
        $this->prepararCozinha();
        try {
            $user = $this->criarUsuario('cozinha-revogada@example.invalid');
            $membership = $this->vincular($user, $this->municipioA, Membership::SCHOOL_KITCHEN, [self::ESCOLA_A1]);
            $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
            $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
                'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
            ])->assertRedirect();
            Gate::after(function ($actor, string $ability) use ($membership): void {
                if ($ability === 'viewMealOrientationOperational') {
                    $membership->forceFill(['status' => 'inactive'])->save();
                }
            });
            $this->get($this->url())->assertForbidden()->assertDontSee('Ana Silva');
            app(TenantContext::class)->runFor($this->municipioA, function (): void {
                $this->assertSame(0, DB::connection('tenant')->table('audit_logs')->where('action', LeituraOperacionalCozinha::AUDIT_TYPE.'.viewed')->count());
            });
        } finally {
            $this->limparCozinha();
        }
    }

    public function test_falha_da_auditoria_nao_entrega_a_lista(): void
    {
        // Produção roda sem página de depuração; com APP_DEBUG ligado o
        // painel de erro listaria consultas e bindings da requisição.
        config(['app.debug' => false]);
        $this->prepararCozinha();
        try {
            $user = $this->criarUsuario('cozinha-auditoria@example.invalid');
            $this->vincular($user, $this->municipioA, Membership::SCHOOL_KITCHEN, [self::ESCOLA_A1]);
            $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
            $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
                'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
            ])->assertRedirect();
            $this->mock(AuditTrail::class, function ($mock): void {
                $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            });
            $this->get($this->url())->assertServerError()->assertDontSee('Ana Silva')->assertDontSee('Item operacional antigo');
        } finally {
            $this->limparCozinha();
        }
    }

    private function url(string $school = self::ESCOLA_A1): string
    {
        return route('school.meals.operational', ['municipio' => 'municipio-a', 'escola' => $school]);
    }
}
