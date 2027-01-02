<?php

namespace Tests\Feature\BuscaAtiva;

use App\BuscaAtiva\EpisodiosBuscaAtivaService;
use App\Http\Middleware\RequireConfirmedTwoFactor;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\EpisodiosBuscaAtivaTelasFixtures;
use Tests\Support\PlanoPedagogicoTelasFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class EpisodiosBuscaAtivaTelasTest extends TwoMunicipalityTestCase
{
    use EpisodiosBuscaAtivaTelasFixtures;
    use PlanoPedagogicoTelasFixtures;

    public function test_ciclo_lista_prazo_historico_e_impressao_sem_modificar_legado(): void
    {
        try {
            [$f, $other] = $this->prepararEpisodios();
            $director = $this->contaEpisodio('school_director', [self::ESCOLA_A1], 'Diretor Fictício Episódios');
            $secretary = $this->contaEpisodio('school_secretary', [self::ESCOLA_A1], 'Secretária Fictícia Episódios');
            $outside = $this->contaEpisodio('school_director', [self::ESCOLA_A2], 'Responsável Externo Fictício');
            $this->entrarPei($outside);
            $this->abrirEpisodio($other, $outside);
            $this->entrarPei($director);
            $url = $this->urlEpisodio($f);
            $school = $this->urlBuscaEpisodios($f);
            $list = $school.'/episodios';
            $legacy = $this->tenantPei(function (Connection $db) use ($f, $director): object {
                $id = Str::uuid()->toString();
                $db->table('active_search_cases')->insert([
                    'id' => $id, 'enrollment_id' => $f['entry'], 'school_id' => $f['school'], 'school_year_id' => $f['year'],
                    'student_id' => $f['student'], 'status' => 'open', 'opened_at' => now(), 'updated_by' => $director->id,
                ]);

                return $db->table('active_search_cases')->where('id', $id)->sole();
            });
            $this->get($url)->assertOk()->assertSee('Abrir episódio')->assertSee('Nenhum episódio registrado nesta matrícula.')
                ->assertSee('Não há envio automático de mensagens.')->assertSee('Transferência não é resolução da busca ativa.')
                ->assertSee('Diretor Fictício Episódios')->assertSee('Secretária Fictícia Episódios')->assertDontSee('Responsável Externo Fictício');
            $this->get($school)->assertOk()->assertSee('Episódios de busca ativa em andamento')->assertSee('Nenhum episódio em andamento');
            $this->get('/m/municipio-a/escolas/'.$f['school'].'/alunos/'.$f['student'])->assertOk()->assertSee('Episódios de busca ativa');
            $this->get($school.'/'.$f['entry'])->assertOk()->assertSee('Episódios de busca ativa');
            $opening = $this->abrirEpisodio($f, $director);
            $this->get($school)->assertOk()->assertSee('Responsável: Diretor Fictício Episódios')->assertSee('Próxima ação: Contatar')->assertDontSee('Responsável Externo Fictício');
            $this->post($url.'/transicao', $this->planoEpisodio(['anterior' => $opening, 'evento' => 2, 'acao' => 2]))
                ->assertStatus(303)->assertRedirect($url)->assertSessionHasNoErrors();
            $attempt = $this->cabecaEpisodio($f);
            $this->post($url.'/responsavel', $this->planoEpisodio(['anterior' => $attempt, 'responsavel' => $secretary->id, 'acao' => 5]))
                ->assertStatus(303)->assertSessionHasNoErrors();
            $replacement = $this->cabecaEpisodio($f);
            $this->post($url.'/acao', $this->planoEpisodio(['anterior' => $replacement, 'acao' => 4]))
                ->assertStatus(303)->assertSessionHasNoErrors();
            $head = $this->cabecaEpisodio($f);
            $this->post($url.'/transicao', $this->planoEpisodio(['anterior' => $head, 'evento' => 5]))
                ->assertStatus(303)->assertSessionHasErrors(['episodio_busca_ativa' => 'O retorno exige três presenças em dias letivos consecutivos após a abertura, com frequência e vínculo comprovados.']);
            $this->get($url)->assertOk()->assertSee('Versão 3')->assertSee('Substituição de responsável');
            $this->avancarEpisodio($secretary, '2027-03-04');
            $this->get($list)->assertOk()->assertSee('Prazo vencido')->assertSee('Secretária Fictícia Episódios')->assertSee('Acompanhar encaminhamento')
                ->assertDontSee('Responsável Externo Fictício')->assertDontSee('Outro Aluno Fictício');
            $print = $this->get($list.'/imprimir?ano=2027')->assertOk()->assertViewIs('active-search.episodes-print')->assertSee('class="doc-timbre"', false)
                ->assertSee('Prazo vencido')->assertSee('Secretária Fictícia Episódios')->assertDontSee($head)->assertDontSee($f['entry'])
                ->assertDontSee('Outro Aluno Fictício')->assertDontSee('Registrar transição');
            $this->assertStringContainsString('no-store', (string) $print->headers->get('Cache-Control'));
            $this->presencasEpisodio($f);
            $this->post($url.'/transicao', $this->planoEpisodio(['anterior' => $head, 'evento' => 5, 'acao' => 7]))
                ->assertStatus(303)->assertSessionHasNoErrors();
            $returned = $this->cabecaEpisodio($f);
            $this->get($url)->assertOk()->assertSee('02/03/2027, 03/03/2027, 04/03/2027')->assertSee('Encerrar episódio');
            $this->post($url.'/encerrar', ['anterior' => $returned, 'motivo' => 1, 'confirmacao' => '1'])->assertStatus(303)->assertSessionHasNoErrors();
            $this->get($url)->assertOk()->assertSee('Episódio encerrado')->assertSee('Resolução registrada no ato do encerramento.')->assertSee('Abrir episódio');
            $this->get($list)->assertOk()->assertSee('Nenhum episódio em andamento');
            $this->tenantPei(function (Connection $db) use ($f, $legacy): void {
                $this->assertEquals($legacy, $db->table('active_search_cases')->where('id', $legacy->id)->sole());
                $this->assertSame(0, $db->table('active_search_contacts')->count());
                $this->assertSame(0, $db->table('issued_documents')->where('active_search_case_id', $legacy->id)->count());
                $this->assertSame(3, $db->table('attendance_marks')->where('student_id', $f['student'])->where('status', 'present')->count());
                $this->assertSame(6, $db->table(EpisodiosBuscaAtivaService::TABLE)->where('enrollment_id', $f['entry'])->count());
                $logs = $db->table('audit_logs')->where('auditable_type', EpisodiosBuscaAtivaService::AUDIT_TYPE)->get();
                $this->assertTrue($logs->contains('action', EpisodiosBuscaAtivaService::AUDIT_TYPE.'.list_viewed'));
                foreach ($logs as $log) {
                    $metadata = json_decode($log->after, true, flags: JSON_THROW_ON_ERROR);
                    foreach (['student_id', 'responsible_user_id', 'return_evidence', 'full_name', 'phone', 'address'] as $key) {
                        $this->assertArrayNotHasKey($key, $metadata);
                    }
                }
            });
        } finally {
            $this->limparEpisodios();
        }
    }

    public function test_escopo_2fa_middleware_e_recusas_sem_old_input(): void
    {
        try {
            [$f, $other] = $this->prepararEpisodios();
            $director = $this->contaEpisodio('school_director', [self::ESCOLA_A1], 'Diretor Fictício Episódios');
            $outside = $this->contaEpisodio('school_director', [self::ESCOLA_A2], 'Externo Fictício Episódios');
            $url = $this->urlEpisodio($f);
            $school = $this->urlBuscaEpisodios($f);
            $list = $school.'/episodios';
            $this->actingAs($director)->get($url)->assertRedirect(route('two-factor.challenge'))->assertSessionHas('url.intended', $url);
            $this->entrarPei($director);
            $this->get($url)->assertOk()->assertHeader('Pragma', 'no-cache')->assertHeader('Referrer-Policy', 'no-referrer');
            $this->get($this->urlEpisodio($other))->assertForbidden();
            $this->get($this->urlBuscaEpisodios($other).'/episodios/imprimir')->assertForbidden();
            $this->get($this->urlEpisodio([...$f, 'student' => $other['student']]))->assertNotFound();
            $this->post($this->urlEpisodio([...$f, 'entry' => $other['entry']]).'/abrir', [])->assertNotFound();
            $this->get($list.'?escola='.$other['school'])->assertStatus(422);
            $this->post($url.'/abrir', $this->planoEpisodio(['responsavel' => $outside->id]))->assertStatus(303)
                ->assertSessionHasErrors(['episodio_busca_ativa' => 'Selecione um responsável ativo e autorizado nesta escola.']);
            $this->get($url)->assertOk();
            $this->post($url.'/abrir', $this->planoEpisodio(['responsavel' => $director->id, 'telefone' => '000-fictício']))->assertStatus(303)
                ->assertSessionHasErrors('episodio_busca_ativa')->assertSessionMissing('_old_input');
            $this->get($url)->assertOk()->assertDontSee('000-fictício');
            $opening = $this->abrirEpisodio($f, $director);
            foreach (['teacher', 'school_coordinator', 'municipal_manager'] as $role) {
                $user = $this->contaPei($role, $role === 'municipal_manager' ? [] : [self::ESCOLA_A1]);
                $this->entrarPei($user);
                $this->get($url)->assertForbidden();
                $this->get($list)->assertForbidden();
                $this->get($list.'/imprimir')->assertForbidden();
                $this->post($url.'/transicao', $this->planoEpisodio(['anterior' => $opening, 'evento' => 2]))->assertForbidden();
                if ($role === 'municipal_manager') {
                    $this->get('/m/municipio-a/busca-ativa')->assertOk()->assertDontSee('Diretor Fictício Episódios')->assertDontSee('Episódios de busca ativa em andamento');
                }
            }
            foreach (['open', 'transition', 'replaceResponsible', 'reviseAction', 'close'] as $name) {
                $route = Route::getRoutes()->getByName('school.students.episodes.'.$name);
                $this->assertContains(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS, $route->gatherMiddleware());
            }
            $this->travel(31)->seconds();
            $this->entrarPei($director);
            $this->travel(16)->minutes();
            $this->get($school)->assertOk()->assertSee('Confirme o segundo fator recente')->assertDontSee('Responsável: Diretor Fictício Episódios');
            $response = $this->withSession(['_old_input' => ['ficticio' => 'antigo'], 'astuti.two_factor.pending_input' => ['ficticio' => 'antigo']])
                ->post($url.'/transicao', $this->planoEpisodio(['anterior' => $opening, 'evento' => 2]));
            $response->assertRedirect(route('two-factor.challenge'))->assertSessionHas('url.intended', $url)
                ->assertSessionMissing('_old_input')->assertSessionMissing('astuti.two_factor.pending_input');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->get($list.'/imprimir?ano=2027')->assertRedirect(route('two-factor.challenge'))->assertSessionHas('url.intended', $list);
            $this->entrarPei($director);
            $this->get($url)->assertOk()->assertDontSee('Versão 2 |');
            $this->tenantPei(fn (Connection $db) => $this->assertSame(1, $db->table(EpisodiosBuscaAtivaService::TABLE)->count()));
        } finally {
            $this->limparEpisodios();
        }
    }

    public function test_transferencia_e_responsavel_indisponivel_preservam_origem(): void
    {
        try {
            [$f, $other] = $this->prepararEpisodios();
            $director = $this->contaEpisodio('school_director', [self::ESCOLA_A1], 'Diretor Fictício Episódios');
            $secretary = $this->contaEpisodio('school_secretary', [self::ESCOLA_A1], 'Secretária Fictícia Episódios');
            $this->entrarPei($director);
            $url = $this->urlEpisodio($f);
            $list = $this->urlBuscaEpisodios($f).'/episodios';
            $opening = $this->abrirEpisodio($f, $director);
            DB::connection('platform')->table('school_scopes')->whereIn('membership_id', DB::connection('platform')->table('memberships')
                ->where('user_id', $director->id)->select('id'))->delete();
            $this->entrarPei($secretary);
            $this->get($url)->assertOk()->assertSee('Responsável indisponível')->assertSee('Trocar responsável')->assertDontSee('Diretor Fictício Episódios');
            $this->post($url.'/transicao', $this->planoEpisodio(['anterior' => $opening, 'evento' => 2]))->assertStatus(303)
                ->assertSessionHasErrors(['episodio_busca_ativa' => 'Selecione um responsável ativo e autorizado nesta escola.']);
            $this->get($url)->assertOk();
            $this->post($url.'/responsavel', $this->planoEpisodio(['anterior' => $opening, 'responsavel' => $secretary->id]))
                ->assertStatus(303)->assertSessionHasNoErrors();
            $head = $this->cabecaEpisodio($f);
            $this->post($url.'/transicao', $this->planoEpisodio(['anterior' => $head, 'evento' => 4]))->assertForbidden();
            $this->post($url.'/encerrar', ['anterior' => $head, 'motivo' => 2, 'confirmacao' => '1'])->assertStatus(303)
                ->assertSessionHasErrors(['episodio_busca_ativa' => 'O motivo de encerramento não corresponde à situação cadastral do vínculo.']);
            $this->get($url)->assertOk();
            $this->tenantPei(fn (Connection $db) => $db->table('student_enrollments')->where('id', $f['entry'])->update(['status' => 'transferred', 'ended_at' => '2027-03-01']));
            $this->get($list)->assertOk()->assertSee('Transferência registrada - sem resolução automática.');
            $this->get($url)->assertOk()->assertSee('Transferência sem resolução')->assertSee('Encerrar episódio')->assertDontSee('Registrar transição');
            $this->post($url.'/encerrar', ['anterior' => $head, 'motivo' => 1, 'confirmacao' => '1'])->assertStatus(303)
                ->assertSessionHasErrors(['episodio_busca_ativa' => 'O vínculo está inativo ou encerrado. Não é possível registrar esta ação.']);
            $this->get($url)->assertOk();
            $this->post($url.'/encerrar', ['anterior' => $head, 'motivo' => 2, 'confirmacao' => '1'])->assertStatus(303)->assertSessionHasNoErrors();
            $this->get($url)->assertOk()->assertSee('Encerrado sem resolução.')->assertSee('Transferência sem resolução');
            $this->get($list)->assertOk()->assertSee('Nenhum episódio em andamento');
            $this->tenantPei(fn (Connection $db) => $this->assertSame(0, $db->table(EpisodiosBuscaAtivaService::TABLE)->where('enrollment_id', $other['entry'])->count()));
        } finally {
            $this->limparEpisodios();
        }
    }
}
