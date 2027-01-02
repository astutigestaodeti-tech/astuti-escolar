<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Security\Totp;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

/** Pedido do Jefferson em 02/01/2027: login só com e-mail e senha, segundo fator desligado por instalação. */
final class SegundoFatorDesligadoTest extends TwoMunicipalityTestCase
{
    private const SENHA = 'senha-ficticia-de-teste-123';

    private function conta(string $role, bool $comSegundoFator = false): User
    {
        $user = $this->criarUsuario(Str::uuid().'@example.invalid');
        $user->forceFill(['password' => self::SENHA])->save();
        if ($comSegundoFator) {
            $user->forceFill(['two_factor_secret' => app(Totp::class)->generateSecret(), 'two_factor_confirmed_at' => now()])->save();
        }
        $this->vincular($user, $this->municipioA, $role, $role === 'municipal_manager' ? [] : [self::ESCOLA_A1]);

        return $user;
    }

    public function test_desligado_o_login_pede_so_senha_e_as_acoes_delicadas_passam(): void
    {
        config(['auth.two_factor.required' => false]);
        $gestora = $this->conta('municipal_manager');
        $this->post('/login', ['email' => $gestora->email, 'password' => self::SENHA])->assertRedirect('/');
        $this->get('/m/municipio-a/escolas')->assertOk()->assertDontSee('Segurança da conta');
        $this->get('/m/municipio-a/usuarios')->assertOk()->assertDontSee('Não ativado');
        $this->post('/m/municipio-a/usuarios', ['nome' => 'Secretária Fictícia', 'email' => 'sec.ficticia@example.invalid',
            'papeis' => ['school_secretary' => ['ativo' => '1', 'escolas' => [self::ESCOLA_A1]]]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/logout');

        // Quem já tinha o código configurado também entra só com a senha.
        $diretora = $this->conta('school_director', true);
        $this->post('/login', ['email' => $diretora->email, 'password' => self::SENHA])->assertRedirect('/');
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1)->assertOk();
    }

    public function test_ligado_o_login_continua_pedindo_o_codigo(): void
    {
        config(['auth.two_factor.required' => true]);
        $diretora = $this->conta('school_director', true);
        $this->post('/login', ['email' => $diretora->email, 'password' => self::SENHA])->assertRedirect(route('two-factor.challenge'));
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1)->assertRedirect(route('two-factor.challenge'));
    }
}
