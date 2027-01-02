<?php

namespace Tests\Feature\Audit;

use App\Audit\AuditTrail;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

/** E16: consulta da auditoria com filtros, descrição em palavras e exportação. */
final class AuditConsultationTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private const URL = '/m/municipio-a/auditoria';

    private function entrar(string $role, array $schools = []): User
    {
        $user = $this->criarUsuario(Str::uuid().'@example.invalid');
        $user->forceFill(['name' => 'Fábio Gestor Fictício', 'two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->vincular($user, $this->municipioA, $role, $schools);
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();

        return $user;
    }

    private function registrar(User $autor, string $acao, ?array $antes, ?array $depois, ?Carbon $quando = null): void
    {
        $quando && $this->travelTo($quando);
        app(TenantContext::class)->runFor($this->municipioA, fn () => app(AuditTrail::class)
            ->record('tenant', $acao, 'App\\Models\\Tenant\\WaitlistRequest', (string) Str::uuid(), $antes, $depois, userId: $autor->id));
        $quando && $this->travelBack();
    }

    public function test_so_a_gestao_municipal_consulta(): void
    {
        $this->entrar('school_director', [self::ESCOLA_A1]);
        $this->get(self::URL)->assertForbidden();
        $this->get(self::URL.'/exportar')->assertForbidden();
    }

    public function test_lista_em_palavras_com_o_que_mudou_filtros_impressao_e_planilha(): void
    {
        $gestor = $this->entrar('municipal_manager');
        $outra = $this->criarUsuario('outra@example.invalid');
        $this->vincular($outra, $this->municipioA, 'school_secretary', [self::ESCOLA_A1]);
        $this->registrar($gestor, 'waitlist.status.changed', ['status' => 'aguardando'], ['status' => 'convocado']);
        $this->registrar($outra, 'academic.report_card.published', null, ['versao' => 2]);
        $this->registrar($gestor, 'student.viewed', null, null, now()->subDays(30));

        $tela = $this->get(self::URL)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Consulta da auditoria')->assertSee('Mudou (situação) em Lista de espera')
            ->assertSee('aguardando → convocado')->assertSee('Publicou boletim')
            ->assertDontSee('Abriu a ficha do aluno');
        // Além dos dois, a preparação do teste cadastra as escolas fictícias.
        $this->assertSame(['academic.report_card.published', 'waitlist.status.changed'], collect($tela->viewData('linhas'))->pluck('acao')->reject(fn ($a) => $a === 'created')->values()->all());
        $this->assertStringContainsString('Fábio Gestor Fictício', $tela->getContent());

        // O registro antigo aparece quando o período o inclui.
        $this->get(self::URL.'?de='.now()->subDays(31)->toDateString())->assertOk()->assertSee('Abriu a ficha do aluno');
        $this->get(self::URL.'?usuario='.$outra->id)->assertOk()->assertSee('Publicou boletim')->assertDontSee('Mudou (situação)');
        $this->get(self::URL.'?modulo=waitlist')->assertOk()->assertSee('Mudou (situação)')->assertDontSee('Publicou boletim');
        // A busca entende a frase em palavras, sem acento.
        $this->get(self::URL.'?busca=publicou boletim')->assertOk()->assertSee('Publicou boletim')->assertSee('Total: 1 registro.');
        $this->get(self::URL.'?busca=situacao')->assertOk()->assertSee('Mudou (situação)')->assertDontSee('Publicou boletim');
        $this->get(self::URL.'?de=2027-02-10&ate=2027-01-01')->assertSessionHasErrors('ate');

        $this->get(self::URL.'?imprimir=1')->assertOk()->assertSee('Filtros:')->assertSee('Imprimir / salvar PDF A4');

        $planilha = $this->get(self::URL.'/exportar')->assertOk();
        $csv = $planilha->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('"Data e hora";Usuário;Papel;"O que foi feito"', $csv);
        $this->assertStringContainsString('status: aguardando -> convocado', $csv);
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'audit.exported', 'user_id' => $gestor->id], 'platform');
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'audit.viewed', 'user_id' => $gestor->id], 'platform');
    }

    public function test_entradas_e_contas_mostram_so_pessoas_desta_prefeitura(): void
    {
        $gestor = $this->entrar('municipal_manager');
        $deFora = $this->criarUsuario('fora@example.invalid');
        $this->vincular($deFora, $this->municipioB, 'school_director', [self::ESCOLA_B1]);
        app(AuditTrail::class)->record('platform', 'auth.login', User::class, $gestor->id, userId: $gestor->id);
        app(AuditTrail::class)->record('platform', 'auth.login', User::class, $deFora->id, userId: $deFora->id);
        $tela = $this->get(self::URL.'?origem=acesso')->assertOk()->assertSee('Entrou no sistema');
        $this->assertStringNotContainsString('fora@example.invalid', $tela->getContent());
        $this->assertSame([$gestor->id], collect($tela->viewData('linhas'))->where('acao', 'auth.login')->pluck('usuario')->map(fn () => $gestor->id)->unique()->values()->all());
        $this->assertSame(1, collect($tela->viewData('linhas'))->where('acao', 'auth.login')->count());
    }
}
