<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\AlimentacaoEscolar\CatalogoOrientacaoAlimentarService;
use App\AlimentacaoEscolar\OrientacaoAlimentarService;
use App\Models\Platform\Membership;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CozinhaOperacionalFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class TelaOrientacoesAlimentaresEscolaTest extends TwoMunicipalityTestCase
{
    use CozinhaOperacionalFixtures;

    private const URL = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alimentacao/orientacoes';

    private const OTHER = '/m/municipio-a/escolas/'.self::ESCOLA_A2.'/alimentacao/orientacoes';

    public function test_registro_com_catalogo_atual_encerramento_historico_e_cozinha(): void
    {
        $director = $this->account('school_director');
        $secretary = $this->account('school_secretary');
        $this->loginRecent($director);
        $this->get(self::URL)->assertOk()->assertSee('Não há catálogo publicado');
        $ids = $this->prepararCozinha();
        try {
            $entry = $ids['Ana Outra Santos']['entry'];
            $new = self::URL.'/nova/'.$entry;
            $today = today('America/Sao_Paulo')->toDateString();
            $this->get(self::URL)->assertOk()->assertSee('Pendente Oculto')->assertDontSee('Externo Oculto')->assertDontSee('Excluido Oculto')
                ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Pragma', 'no-cache');
            $this->get(self::URL.'?estado=pending')->assertOk()->assertSee('Pendente Oculto')->assertDontSee('Ana Intermediária Silva');
            $this->get(self::URL.'/nova')->assertOk()->assertSee('Ana Outra Santos')->assertDontSee('Externo Oculto')->assertDontSee('Transferido Oculto')->assertDontSee('Excluido Oculto')->assertDontSee('Anterior Oculto');
            $this->post(self::URL.'/nova', ['nome' => 'Ana Outra'])->assertOk()->assertSee('Ana Outra Santos')->assertDontSee('Pedro Nome Oliveira');
            $this->post(self::URL.'/nova', ['nome' => 'Externo Oculto'])->assertOk()->assertSee('Nenhum vínculo encontrado.');
            $this->get($new)->assertOk()->assertSee('Item operacional novo')->assertDontSee('Item operacional antigo');
            $old = self::URL.'/'.$ids['Ana Intermediária Silva']['orientation'];
            $this->get($old)->assertOk()->assertSee('Item operacional antigo')->assertDontSee('Item operacional novo');
            // Uma publicação entre GET e POST nunca troca silenciosamente o significado de um código.
            app(TenantContext::class)->runFor($this->municipioA, function (): void {
                $db = DB::connection('tenant');
                $db->table(CatalogoOrientacaoAlimentarService::VERSIONS)->insert(['catalog_version' => 3, 'created_by' => $this->auditFixtureUser->id]);
                $db->table(CatalogoOrientacaoAlimentarService::ITEMS)->insert([
                    'catalog_version' => 3, 'code' => 900001, 'action_kind' => 2, 'operational_label' => 'Item operacional atual',
                ]);
                $db->table(CatalogoOrientacaoAlimentarService::VERSIONS)->where('catalog_version', 3)
                    ->update(['status' => 'published', 'published_by' => $this->auditFixtureUser->id]);
            });
            $payload = ['inicio' => $today, 'versao' => 2, 'itens' => [900001]];
            $this->post($new, $payload)->assertStatus(303)->assertRedirect(self::URL)
                ->assertSessionHasErrors(['orientacao' => 'O catálogo publicado mudou. Abra novamente o formulário e escolha os itens da versão atual.']);
            $this->assertSame(0, $this->countFor($entry));
            $this->get($new)->assertOk()->assertSee('Item operacional atual')->assertDontSee('Item operacional novo');
            $this->post($new, [...$payload, 'versao' => 3, 'itens' => [999999]])->assertStatus(303)
                ->assertSessionHasErrors(['orientacao' => 'Os itens selecionados não estão disponíveis no catálogo publicado.']);
            $this->post($new, [...$payload, 'versao' => 3])->assertStatus(303)->assertSessionHasNoErrors();
            $this->post($new, [...$payload, 'versao' => 3])->assertStatus(303)->assertSessionHasNoErrors();
            $this->assertSame(1, $this->countFor($entry));
            $id = app(TenantContext::class)->runFor($this->municipioA, function () use ($entry): string {
                $db = DB::connection('tenant');
                $row = $db->table(OrientacaoAlimentarService::ORIENTATIONS)->where('enrollment_id', $entry)->sole();
                $this->assertSame('pending', $row->status);
                $this->assertSame(3, (int) $db->table(OrientacaoAlimentarService::ITEMS)->where('orientation_id', $row->id)->value('catalog_version'));

                return $row->id;
            });
            $this->get(self::URL.'/'.$id)->assertOk()->assertSee('Item operacional atual')->assertSee('Aguardando confirmação técnica');
            $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alimentacao/orientacoes-cozinha')->assertOk()
                ->assertDontSee('Item operacional atual')->assertDontSee('Ana Santos');
            $this->loginRecent($secretary);
            $close = self::URL.'/'.$id.'/encerrar';
            $this->post($close, ['fim' => $today])->assertStatus(303)->assertSessionHasErrors('orientacao');
            $this->post($close, ['fim' => $today, 'confirmacao' => '1'])->assertStatus(303)->assertSessionHasNoErrors();
            $this->post($close, ['fim' => $today, 'confirmacao' => '1'])->assertStatus(303)->assertSessionHasNoErrors();
            $this->get(self::URL.'/'.$id)->assertOk()->assertSee('Encerrada')->assertDontSee('Confirmar encerramento');
            $this->get($old)->assertOk()->assertSee('Item operacional antigo');
            $transfer = self::URL.'/'.$ids['Transferido Oculto']['orientation'];
            $this->get($transfer)->assertOk()->assertSee('Confirmar encerramento');
            $this->post($transfer.'/encerrar', ['fim' => $today, 'confirmacao' => '1'])->assertStatus(303)->assertSessionHasNoErrors();
        } finally {
            $this->limparCozinha();
        }
    }

    public function test_escopo_query_fechada_e_fronteira_dos_perfis(): void
    {
        $ids = $this->prepararCozinha();
        try {
            $entry = $ids['Ana Outra Santos']['entry'];
            $orientation = $ids['Pendente Oculto']['orientation'];
            foreach (['municipal_manager', 'teacher', 'school_coordinator', Membership::PNAE_NUTRITIONIST, Membership::SCHOOL_KITCHEN] as $role) {
                $this->loginRecent($this->account($role));
                $this->get(self::URL)->assertForbidden();
                $this->get(self::URL.'/nova')->assertForbidden();
                $this->post(self::URL.'/nova', ['nome' => 'Ana'])->assertForbidden();
                $this->get(self::URL.'/nova/'.$entry)->assertForbidden();
                $this->post(self::URL.'/nova/'.$entry)->assertForbidden();
                $this->get(self::URL.'/'.$orientation)->assertForbidden();
                $this->post(self::URL.'/'.$orientation.'/encerrar')->assertForbidden();
            }
            $this->loginRecent($this->account('school_secretary'));
            $this->get(self::OTHER)->assertForbidden();
            $this->get(self::OTHER.'/nova')->assertForbidden();
            $this->get(self::URL.'/nova/'.$ids['Externo Oculto']['entry'])->assertNotFound();
            $this->post(self::URL.'/nova/'.$ids['Externo Oculto']['entry'])->assertNotFound();
            $this->get(self::URL.'/'.$ids['Externo Oculto']['orientation'])->assertNotFound();
            $this->post(self::URL.'/'.$ids['Externo Oculto']['orientation'].'/encerrar')->assertNotFound();
            $this->get(self::URL.'/nova/'.$ids['Transferido Oculto']['entry'])->assertNotFound();
            $this->loginRecent($this->account('school_director', [self::ESCOLA_A1, self::ESCOLA_A2]));
            $this->get(self::OTHER.'/'.$orientation)->assertNotFound();
            $this->post(self::OTHER.'/'.$orientation.'/encerrar')->assertNotFound();
            $this->get(self::OTHER.'/nova/'.$entry)->assertNotFound();
            $this->post(self::OTHER.'/nova/'.$entry)->assertNotFound();
            foreach (['?nome=Ana', '?estado[]=pending', '?page=0', '?imprimir=1'] as $query) {
                $this->get(self::URL.$query)->assertStatus(422);
            }
            $this->get(self::URL.'/nova?estado=pending')->assertStatus(422);
            $this->post(self::URL.'/nova?nome=Ana')->assertStatus(422);
            $this->get(self::URL.'/nova/'.$entry.'?page=1')->assertStatus(422);
            $this->post(self::URL.'/nova/'.$entry.'?page=1')->assertStatus(422);
            $this->get(self::URL.'/'.$orientation.'?page=1')->assertStatus(422);
            $this->post(self::URL.'/'.$orientation.'/encerrar?page=1')->assertStatus(422);
            $this->get(self::URL.'?estado=')->assertOk();
        } finally {
            $this->limparCozinha();
        }
    }

    public function test_desafios_e_recusas_nao_guardam_formulario_nominal(): void
    {
        $director = $this->account('school_director');
        $ids = $this->prepararCozinha();
        try {
            $entry = $ids['Ana Outra Santos']['entry'];
            $new = self::URL.'/nova/'.$entry;
            $payload = ['inicio' => today('America/Sao_Paulo')->toDateString(), 'versao' => 2, 'itens' => [900001],
                'nome' => 'Nome fictício não persistir', 'crn' => 'CRN-FICTICIO-ENVIO', 'documento' => 'ART-FICTICIA-ENVIO'];
            $this->actingAs($director)->withSession(['astuti.two_factor.pending_input' => ['anterior' => 'descartar'], '_old_input' => ['anterior' => 'descartar']])
                ->post($new, $payload)->assertRedirect(route('two-factor.challenge'))
                ->assertSessionMissing('astuti.two_factor.pending_input')->assertSessionMissing('_old_input')->assertSessionHas('url.intended', self::URL);
            $this->loginRecent($director, 901);
            $this->post($new, $payload)->assertRedirect(route('two-factor.challenge'))
                ->assertSessionMissing('astuti.two_factor.pending_input')->assertSessionMissing('_old_input')->assertSessionHas('url.intended', self::URL);
            $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($director->two_factor_secret, now()->getTimestamp())])
                ->assertRedirect(self::URL)->assertSessionMissing('_old_input');
            $this->assertSame(0, $this->countFor($entry));
            $this->post($new, [...$payload, 'itens' => []])->assertStatus(303)->assertSessionHasErrors('orientacao');
            $this->post(self::URL.'/nova', ['nome' => $payload['nome']])->assertOk()->assertSee('Nenhum vínculo encontrado.');
            foreach (['nome', 'crn', 'documento'] as $key) {
                $this->assertStringNotContainsString($payload[$key], serialize(session()->all()));
            }
            $this->assertSame(0, $this->countFor($entry));
        } finally {
            $this->limparCozinha();
        }
    }

    private function account(string $role, array $schools = [self::ESCOLA_A1]): User
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => app(Totp::class)->generateSecret(), 'two_factor_confirmed_at' => now()])->save();

        return $user;
    }

    private function loginRecent(User $user, int $age = 0): void
    {
        $this->actingAs($user)->withSession([
            'astuti.two_factor' => [
                'user_id' => $user->id, 'secret_fingerprint' => hash('sha256', $user->two_factor_secret),
                'verified_at' => now()->subSeconds($age)->getTimestamp(),
            ],
        ]);
    }

    private function countFor(string $entry): int
    {
        return app(TenantContext::class)->runFor($this->municipioA, fn (): int => DB::connection('tenant')
            ->table(OrientacaoAlimentarService::ORIENTATIONS)->where('enrollment_id', $entry)->count());
    }
}
