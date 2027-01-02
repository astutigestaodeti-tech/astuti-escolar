<?php

namespace Tests\Feature\Layout;

use App\Security\Totp;
use Tests\Support\TwoMunicipalityTestCase;

/** Auditoria de 02/01/2027: identidade do município fictício de demonstração. */
final class AuditoriaDemonstracaoTest extends TwoMunicipalityTestCase
{
    public function test_cabecalho_mostra_demonstracao_so_na_rede_ficticia(): void
    {
        $user = $this->criarUsuario('demonstracao-cabecalho@example.invalid');
        $this->vincular($user, $this->municipioA, 'municipal_manager');
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())]);

        $this->get('/m/municipio-a/escolas')->assertOk()->assertDontSee('selo-demonstracao', false);
        config()->set('tenancy.demonstration_slugs', ['municipio-a']);
        $this->get('/m/municipio-a/escolas')->assertOk()->assertSee('class="selo-demonstracao"', false)->assertSee('Demonstração');
    }

    public function test_enderecos_ficticios_so_rodam_em_monte_sereno(): void
    {
        $this->artisan('astuti:demo-enderecos-ficticios')->assertFailed()
            ->expectsOutputToContain('Só vale para o município fictício de Monte Sereno');
        $this->artisan('astuti:demo-enderecos-ficticios', ['--aplicar' => true])->assertFailed();
    }
}
