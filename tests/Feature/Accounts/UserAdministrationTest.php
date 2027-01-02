<?php

namespace Tests\Feature\Accounts;

use App\Models\Platform\Membership;
use App\Models\User;
use App\Security\Totp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

/** E15: usuários e permissões pela tela da gestão municipal. */
final class UserAdministrationTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private const URL = '/m/municipio-a/usuarios';

    private function entrar(string $role, array $schools = [], ?string $email = null): User
    {
        $user = $this->criarUsuario($email ?? Str::uuid().'@example.invalid');
        $user->forceFill(['name' => 'Gestora Fictícia '.Str::random(4)])->save();
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();

        return $user;
    }

    private function papeis(array $ativos): array
    {
        $saida = [];
        foreach ($ativos as $papel => $escolas) {
            $saida[$papel] = ['ativo' => '1', 'escolas' => $escolas];
        }

        return ['papeis' => $saida];
    }

    public function test_so_a_gestao_municipal_abre_e_a_busca_ignora_acento(): void
    {
        foreach (['school_secretary', 'school_coordinator', 'teacher'] as $role) {
            $this->entrar($role, [self::ESCOLA_A1]);
            $this->get(self::URL)->assertForbidden();
            $this->post(self::URL, ['nome' => 'Qualquer Pessoa', 'email' => 'x@example.invalid'])->assertForbidden();
        }
        $gestora = $this->entrar('municipal_manager');
        $outra = $this->criarUsuario('joao.fabio@example.invalid');
        $outra->forceFill(['name' => 'João Fábio Fictício'])->save();
        $this->vincular($outra, $this->municipioA, 'school_secretary', [self::ESCOLA_A2]);
        $deFora = $this->criarUsuario('fora@example.invalid');
        $this->vincular($deFora, $this->municipioB, 'school_director', [self::ESCOLA_B1]);

        $this->get(self::URL)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Usuários e permissões')->assertSee('João Fábio Fictício')->assertSee('Outra Unidade A')
            ->assertDontSee('fora@example.invalid');
        $this->get(self::URL.'?busca=joao fabio')->assertOk()->assertSee('João Fábio Fictício')->assertDontSee($gestora->email);
        $this->get(self::URL.'?papel=school_secretary&escola='.self::ESCOLA_A2)->assertOk()->assertSee('João Fábio Fictício')->assertSee('Total: 1');
        $this->get('/m/municipio-a/escolas')->assertOk()->assertSee('/m/municipio-a/usuarios');
    }

    public function test_conta_nova_com_papeis_por_escola_e_link_de_primeiro_acesso(): void
    {
        $gestora = $this->entrar('municipal_manager');
        $this->post(self::URL, ['nome' => 'Professora Nova', 'email' => 'Nova.Prof@Example.invalid', ...$this->papeis(['teacher' => []])])
            ->assertSessionHasErrors('papeis.teacher.escolas');
        $this->assertNull(User::query()->where('email', 'nova.prof@example.invalid')->first()?->id ? Membership::query()->where('user_id', User::query()->where('email', 'nova.prof@example.invalid')->value('id'))->first() : null);

        $resposta = $this->post(self::URL, ['nome' => '  Professora   Nova ', 'email' => 'Nova.Prof@Example.invalid',
            ...$this->papeis(['teacher' => [self::ESCOLA_A1, self::ESCOLA_B1], 'school_coordinator' => [self::ESCOLA_A2]])]);
        $nova = User::query()->where('email', 'nova.prof@example.invalid')->sole();
        $resposta->assertRedirect(self::URL.'/'.$nova->id);
        $this->assertSame('Professora Nova', $nova->name);
        $vinculos = Membership::query()->where('user_id', $nova->id)->get()->keyBy('role');
        $this->assertSame(['school_coordinator', 'teacher'], $vinculos->keys()->sort()->values()->all());
        // A escola de outra Prefeitura é ignorada: só as escolas ativas desta base entram.
        $this->assertSame([self::ESCOLA_A1], DB::connection('platform')->table('school_scopes')->where('membership_id', $vinculos['teacher']->id)->pluck('school_id')->all());
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'accounts.user.created', 'user_id' => $gestora->id], 'platform');

        // Link: aparece uma vez, vale uma vez, e o anterior deixa de valer.
        $primeiro = $this->post(self::URL.'/'.$nova->id.'/link-de-acesso')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        preg_match('#/acesso/([A-Za-z0-9]{48})#', $primeiro->getContent(), $m1);
        $segundo = $this->post(self::URL.'/'.$nova->id.'/link-de-acesso')->assertOk();
        preg_match('#/acesso/([A-Za-z0-9]{48})#', $segundo->getContent(), $m2);
        $this->assertNotSame($m1[1], $m2[1]);
        $this->assertDatabaseMissing('account_access_links', ['token_hash' => $m2[1]], 'platform');

        $this->post('/logout');
        $this->get('/acesso/'.$m1[1])->assertStatus(410)->assertSee('Este link não vale mais');
        $this->get('/acesso/'.$m2[1])->assertOk()->assertSee('Primeiro acesso')->assertSee('Professora Nova')
            ->assertSee('<meta name="referrer" content="no-referrer">', false);
        foreach (['curta', 'professoranova2027', 'nova.prof.2027!', '123456789012'] as $fraca) {
            $this->post('/acesso/'.$m2[1], ['password' => $fraca, 'password_confirmation' => $fraca])->assertSessionHasErrors('password');
        }
        $senha = 'Jabuticaba no quintal 2027';
        $this->post('/acesso/'.$m2[1], ['password' => $senha, 'password_confirmation' => $senha])
            ->assertRedirect('/login')->assertSessionHas('status');
        $this->assertTrue(Hash::check($senha, $nova->fresh()->password));
        $this->get('/acesso/'.$m2[1])->assertStatus(410);
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'accounts.access_link.used', 'user_id' => $nova->id], 'platform');
    }

    public function test_link_vencido_nao_vale_e_nova_senha_fecha_as_sessoes(): void
    {
        $this->entrar('municipal_manager');
        $pessoa = $this->criarUsuario('servidora@example.invalid');
        $this->vincular($pessoa, $this->municipioA, 'school_secretary', [self::ESCOLA_A1]);
        $html = $this->post(self::URL.'/'.$pessoa->id.'/link-de-acesso')->assertOk()->getContent();
        preg_match('#/acesso/([A-Za-z0-9]{48})#', $html, $m);
        DB::connection('platform')->table('sessions')->insert(['id' => Str::random(40), 'user_id' => $pessoa->id,
            'payload' => '', 'last_activity' => now()->getTimestamp()]);
        $this->travel(73)->hours();
        $this->get('/acesso/'.$m[1])->assertStatus(410);
        $this->travelBack();
        $this->post('/acesso/'.$m[1], ['password' => 'Cajueiro florido em janeiro', 'password_confirmation' => 'Cajueiro florido em janeiro'])
            ->assertRedirect('/login');
        $this->assertSame(0, DB::connection('platform')->table('sessions')->where('user_id', $pessoa->id)->count());
    }

    public function test_gestao_nao_tira_o_proprio_acesso_nem_o_ultimo_da_prefeitura(): void
    {
        $gestora = $this->entrar('municipal_manager');
        $this->post(self::URL.'/'.$gestora->id, ['nome' => $gestora->name, ...$this->papeis(['school_director' => [self::ESCOLA_A1]])])
            ->assertSessionHasErrors('papeis.municipal_manager.ativo');
        $this->assertSame('active', Membership::query()->where('user_id', $gestora->id)->where('role', 'municipal_manager')->value('status'));
        $this->post(self::URL.'/'.$gestora->id.'/link-de-acesso')->assertSessionHasErrors('link');

        $colega = $this->criarUsuario('colega@example.invalid');
        $this->vincular($colega, $this->municipioA, 'municipal_manager');
        $this->post(self::URL.'/'.$colega->id, ['nome' => 'Colega Fictícia', ...$this->papeis(['school_director' => [self::ESCOLA_A2]])])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('inactive', Membership::query()->where('user_id', $colega->id)->where('role', 'municipal_manager')->value('status'));
        $this->assertSame('Colega Fictícia', $colega->fresh()->name);
        $this->get(self::URL.'/'.$colega->id)->assertOk()->assertSee('(inativo)');
    }

    public function test_direcao_cuida_de_secretaria_coordenacao_e_professor_das_proprias_escolas(): void
    {
        $gestora = $this->criarUsuario('gestora.rede@example.invalid');
        $this->vincular($gestora, $this->municipioA, 'municipal_manager');
        $daEscola = $this->criarUsuario('sec.a1@example.invalid');
        $this->vincular($daEscola, $this->municipioA, 'school_secretary', [self::ESCOLA_A1]);
        $deOutra = $this->criarUsuario('sec.a2@example.invalid');
        $this->vincular($deOutra, $this->municipioA, 'school_secretary', [self::ESCOLA_A2]);
        $dupla = $this->criarUsuario('prof.duas@example.invalid');
        $professorDupla = $this->vincular($dupla, $this->municipioA, 'teacher', [self::ESCOLA_A1, self::ESCOLA_A2]);
        $diretora = $this->entrar('school_director', [self::ESCOLA_A1]);

        $this->get(self::URL)->assertOk()->assertSee('escolas que você dirige')->assertSee('sec.a1@example.invalid')
            ->assertSee('prof.duas@example.invalid')->assertDontSee('sec.a2@example.invalid')->assertDontSee('gestora.rede@example.invalid');
        $this->get(self::URL.'/'.$deOutra->id)->assertNotFound();
        $this->get(self::URL.'/'.$gestora->id)->assertNotFound();
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1)->assertOk()->assertSee('/m/municipio-a/usuarios');

        // Conta nova: só os papéis da direção, só nas escolas dela.
        $this->post(self::URL, ['nome' => 'Sem Papel', 'email' => 'sem.papel@example.invalid'])->assertSessionHasErrors('papeis');
        $this->assertNull(User::query()->where('email', 'sem.papel@example.invalid')->first());
        $this->post(self::URL, ['nome' => 'Professor Novo', 'email' => 'prof.novo@example.invalid',
            ...$this->papeis(['teacher' => [self::ESCOLA_A1, self::ESCOLA_A2], 'municipal_manager' => []])])->assertRedirect();
        $novo = User::query()->where('email', 'prof.novo@example.invalid')->sole();
        $this->assertSame(['teacher'], Membership::query()->where('user_id', $novo->id)->pluck('role')->all());
        $vinculo = Membership::query()->where('user_id', $novo->id)->sole();
        $this->assertSame([self::ESCOLA_A1], DB::connection('platform')->table('school_scopes')->where('membership_id', $vinculo->id)->pluck('school_id')->all());
        $this->post(self::URL.'/'.$novo->id.'/link-de-acesso')->assertOk()->assertSee('/acesso/');

        // Professor também em outra escola: a direção tira só a escola dela; o resto fica.
        $this->get(self::URL.'/'.$dupla->id)->assertOk()->assertSee('fica com a Secretaria de Educação');
        $this->post(self::URL.'/'.$dupla->id.'/link-de-acesso')->assertSessionHasErrors('link');
        $this->post(self::URL.'/'.$dupla->id, ['nome' => 'Nome Trocado', 'papeis' => ['teacher' => ['ativo' => '0']]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('active', $professorDupla->fresh()->status);
        $this->assertSame([self::ESCOLA_A2], DB::connection('platform')->table('school_scopes')->where('membership_id', $professorDupla->id)->pluck('school_id')->all());
        $this->assertNotSame('Nome Trocado', $dupla->fresh()->name);
        // Sem escola da direção, a conta sai da lista dela.
        $this->get(self::URL.'/'.$dupla->id)->assertNotFound();

        // Tirar o único papel da escola deixa o vínculo inativo, sem apagar.
        $this->post(self::URL.'/'.$daEscola->id, ['nome' => $daEscola->name, 'papeis' => ['school_secretary' => ['ativo' => '0']]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('inactive', Membership::query()->where('user_id', $daEscola->id)->value('status'));
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'accounts.membership.changed', 'user_id' => $diretora->id], 'platform');
    }

    public function test_conta_de_outra_prefeitura_nao_troca_nome_nem_recebe_link(): void
    {
        $this->entrar('municipal_manager');
        $dupla = $this->criarUsuario('dupla@example.invalid');
        $this->vincular($dupla, $this->municipioA, 'teacher', [self::ESCOLA_A1]);
        $this->vincular($dupla, $this->municipioB, 'teacher', [self::ESCOLA_B1]);
        $this->get(self::URL.'/'.$dupla->id)->assertOk()->assertSee('também é usada em outra Prefeitura');
        $this->post(self::URL.'/'.$dupla->id.'/link-de-acesso')->assertSessionHasErrors('link');
        $this->post(self::URL.'/'.$dupla->id, ['nome' => 'Outro Nome', ...$this->papeis(['teacher' => [self::ESCOLA_A1]])])
            ->assertSessionHasErrors('nome');
        $this->post(self::URL, ['nome' => 'Dupla', 'email' => 'dupla@example.invalid', ...$this->papeis(['teacher' => [self::ESCOLA_A1]])])
            ->assertSessionHasErrors('email');
    }
}
