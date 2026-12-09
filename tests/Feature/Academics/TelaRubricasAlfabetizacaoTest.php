<?php

namespace Tests\Feature\Academics;

use App\Alfabetizacao\RubricaAlfabetizacaoService;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Tests\Support\GestaoRubricasAlfabetizacaoFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class TelaRubricasAlfabetizacaoTest extends TwoMunicipalityTestCase
{
    use GestaoRubricasAlfabetizacaoFixtures;

    public function test_rascunho_inclusao_publicacao_copia_impressao_e_auditoria_minima(): void
    {
        try {
            $this->conferirBaseRubricasVazia();
            $manager = $this->contaRubricas('municipal_manager');
            $this->entrarRubricas($manager);
            $url = $this->urlRubricas();
            $this->get('/m/municipio-a/alfabetizacao')->assertOk()->assertSee('Gestão de rubricas de alfabetização');
            $this->get($url)->assertOk()->assertSee('Nenhuma rubrica cadastrada.')
                ->assertSee('Rubrica pedagógica interna provisória da rede municipal. Não equivale ao ICA nem ao Saeb.')
                ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Pragma', 'no-cache');
            $id = $this->criarRascunhoRubricas();
            $detalhe = $url.'/'.$id;
            $this->get($detalhe)->assertOk()->assertSee('Incluir nível no rascunho')
                ->assertSee('Inclua o código 0 e pelo menos um código positivo em cada domínio antes de publicar.')
                ->assertDontSee('Confirmo a publicação definitiva');
            $this->get($detalhe.'?imprimir=1')->assertStatus(422);
            $this->post($detalhe.'/publicar', ['confirmacao' => 1])->assertStatus(303)
                ->assertSessionHasErrors(['rubrica_alfabetizacao' => 'Inclua o código 0 e pelo menos um código positivo em cada domínio antes de publicar.']);
            $this->get($detalhe)->assertOk();
            $this->post($url, ['copiar' => $id])->assertStatus(303)
                ->assertSessionHasErrors(['rubrica_alfabetizacao' => 'Somente uma versão publicada pode servir de origem para a cópia.']);
            $this->get($url)->assertOk();
            $this->post($detalhe.'/niveis', [
                'dominio' => 1, 'codigo' => 0, 'rotulo' => 'Rótulo inválido fictício', 'descricao' => 'Critério fictício',
            ])->assertStatus(303)->assertSessionHasErrors('rubrica_alfabetizacao')->assertSessionMissing('_old_input');
            $this->get($detalhe)->assertOk()->assertDontSee('Rótulo inválido fictício');
            $this->incluirNiveisRubricas($id);
            $this->post($detalhe.'/niveis', [
                'dominio' => 1, 'codigo' => 1, 'rotulo' => 'Nível pedagógico fictício', 'descricao' => 'Critério pedagógico fictício',
            ])->assertStatus(303)->assertSessionHasNoErrors();
            $this->post($detalhe.'/niveis', [
                'dominio' => 1, 'codigo' => 1, 'rotulo' => 'Outro nível fictício', 'descricao' => 'Outro critério fictício',
            ])->assertStatus(303)->assertSessionHasErrors('rubrica_alfabetizacao')->assertSessionMissing('_old_input');
            $this->get($detalhe)->assertOk()->assertSee('Confirmo a publicação definitiva desta versão.');
            $this->post($detalhe.'/publicar')->assertStatus(303)->assertSessionHasErrors('rubrica_alfabetizacao');
            $this->get($detalhe)->assertOk();
            $this->publicarRubricas($id);
            $this->publicarRubricas($id); // reenvio idempotente do mesmo gestor
            $publicada = $this->get($detalhe)->assertOk()->assertSee('Publicada - somente consulta')
                ->assertDontSee('Incluir nível no rascunho')->assertDontSee('Confirmo a publicação definitiva');
            $this->assertStringContainsString('no-store', (string) $publicada->headers->get('Cache-Control'));
            $this->get($detalhe.'?imprimir=1')->assertOk()->assertViewIs('alfabetizacao.rubrica-print')
                ->assertSee('Nível pedagógico fictício')->assertSee('Imprimir / salvar PDF A4')
                ->assertDontSee('Incluir nível no rascunho')->assertDontSee($manager->id);
            $this->post($detalhe.'/niveis', [
                'dominio' => 1, 'codigo' => 2, 'rotulo' => 'Novo nível fictício', 'descricao' => 'Critério pedagógico fictício',
            ])->assertStatus(303)->assertSessionHasErrors(['rubrica_alfabetizacao' => 'A versão publicada é somente para consulta.']);
            $this->get($detalhe)->assertOk();
            $copy = $this->criarRascunhoRubricas($id);
            $this->get($url.'/'.$copy)->assertOk()->assertSee('Rubrica versão 2')->assertSee('Nível pedagógico fictício')
                ->assertSee('Confirmo a publicação definitiva');
            $this->tenantRubricas(function (Connection $db) use ($id, $copy, $manager): void {
                $columns = ['domain_code', 'level_code', 'label', 'description'];
                self::assertEquals(
                    $db->table(RubricaAlfabetizacaoService::LEVELS)->where('rubric_version_id', $id)->orderBy('domain_code')->orderBy('level_code')->get($columns),
                    $db->table(RubricaAlfabetizacaoService::LEVELS)->where('rubric_version_id', $copy)->orderBy('domain_code')->orderBy('level_code')->get($columns),
                );
                self::assertSame('published', $db->table(RubricaAlfabetizacaoService::VERSIONS)->where('id', $id)->value('status'));
                self::assertSame('draft', $db->table(RubricaAlfabetizacaoService::VERSIONS)->where('id', $copy)->value('status'));
                $logs = $db->table('audit_logs')->where('auditable_type', RubricaAlfabetizacaoService::AUDIT_TYPE)->get();
                self::assertCount(7, $logs);
                foreach ($logs as $log) {
                    self::assertNull($log->before);
                    self::assertSame($manager->id, $log->user_id);
                    self::assertEqualsCanonicalizing(['version', 'writing_level_count', 'reading_level_count'],
                        array_keys(json_decode($log->after, true, flags: JSON_THROW_ON_ERROR)));
                }
            });
        } finally {
            $this->limparRubricas();
        }
    }

    public function test_perfis_negados_2fa_recente_sem_reenvio_e_retorno_fixo(): void
    {
        try {
            $this->conferirBaseRubricasVazia();
            $manager = $this->contaRubricas('municipal_manager');
            $this->entrarRubricas($manager);
            $id = $this->criarRascunhoRubricas();
            $url = $this->urlRubricas();
            $detalhe = $url.'/'.$id;
            $this->incluirNiveisRubricas($id);
            foreach (['school_director', 'school_secretary', 'school_coordinator', 'teacher'] as $papel) {
                $this->entrarRubricas($this->contaRubricas($papel, [self::ESCOLA_A1]));
                $this->get($url)->assertForbidden();
                $this->get($detalhe)->assertForbidden();
                $this->get($detalhe.'?imprimir=1')->assertForbidden();
                $this->post($url, [])->assertForbidden();
                $this->post($detalhe.'/niveis', [])->assertForbidden();
                $this->post($detalhe.'/publicar', ['confirmacao' => 1])->assertForbidden();
            }
            // TOTP da conta gestora deve avançar para um novo passo.
            $this->travel(31)->seconds();
            $this->entrarRubricas($manager);
            $this->get($detalhe)->assertOk();
            $this->travel(16)->minutes();
            $this->withSession(['astuti.two_factor.pending_input' => ['antigo' => 'fictício'], '_old_input' => ['antigo' => 'fictício']])
                ->post($detalhe.'/niveis', ['dominio' => 1, 'codigo' => 2, 'rotulo' => 'Texto fictício reservado', 'descricao' => 'Critério fictício'])
                ->assertRedirect(route('two-factor.challenge'))->assertSessionHas('url.intended', $url)
                ->assertSessionMissing('astuti.two_factor.pending_input')->assertSessionMissing('_old_input');
            $this->post($detalhe.'/publicar', ['confirmacao' => 1])->assertRedirect(route('two-factor.challenge'))
                ->assertSessionHas('url.intended', $url);
            $this->get($detalhe.'?imprimir=1')->assertRedirect(route('two-factor.challenge'));
            $this->tenantRubricas(function (Connection $db) use ($id): void {
                self::assertSame('draft', $db->table(RubricaAlfabetizacaoService::VERSIONS)->where('id', $id)->value('status'));
                self::assertSame(4, $db->table(RubricaAlfabetizacaoService::LEVELS)->count());
                self::assertSame(5, $db->table('audit_logs')->where('auditable_type', RubricaAlfabetizacaoService::AUDIT_TYPE)->count());
            });
            $this->entrarRubricas($manager);
            $this->get($url)->assertOk()->assertSee('Rascunho');
            $this->get($url.'/'.Str::uuid())->assertNotFound();
            $this->get($url.'?escola='.self::ESCOLA_A2)->assertStatus(422);
            $this->publicarRubricas($id);
        } finally {
            $this->travelBack();
            $this->limparRubricas();
        }
    }
}
