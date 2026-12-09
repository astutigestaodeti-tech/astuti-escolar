<?php

namespace Tests\Feature\EducacaoEspecial;

use App\EducacaoEspecial\EstadoEducacaoEspecialService;
use App\EducacaoEspecial\PlanoPedagogicoService;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Tests\Support\PlanoPedagogicoTelasFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class PlanoPedagogicoTelasTest extends TwoMunicipalityTestCase
{
    use PlanoPedagogicoTelasFixtures;

    public function test_ficha_duas_cadeias_rascunho_vigencia_impressao_e_encerramento(): void
    {
        try {
            [$f] = $this->prepararPei();
            $director = $this->contaPei('school_director', [self::ESCOLA_A1]);
            $this->entrarPei($director);
            $url = $this->urlPei($f);
            $estudo = $this->urlPei($f, 'estudo-de-caso');
            $ficha = '/m/municipio-a/escolas/'.$f['school'].'/alunos/'.$f['student'];
            $this->get($ficha)->assertOk()->assertSee('Estudo de caso pedagógico')->assertSee('Plano educacional individualizado (PEI)')
                ->assertDontSee('Ruído durante a atividade coletiva');
            $this->get($url)->assertOk()->assertSee('Não há versão vigente')->assertSee('Salvar rascunho')
                ->assertSee('Não registre CID, diagnóstico, laudo, medicação ou texto clínico.')
                ->assertSee('A falta de plano não bloqueia matrícula, frequência nem atendimento.')
                ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Pragma', 'no-cache');
            $this->get($url.'/imprimir')->assertNotFound();
            $this->post($url.'/rascunho', $this->dadosPei())->assertStatus(303)->assertRedirect($url)->assertSessionHasNoErrors();
            $draft = $this->cabecaPei($f);
            $this->get($url)->assertOk()->assertSee('Rascunho')->assertSee('Tornar vigente')
                ->assertDontSee('Imprimir versão vigente em A4');
            $this->get($url.'/imprimir')->assertNotFound()->assertDontSee('Ruído durante a atividade coletiva');
            $this->post($url.'/vigente', ['anterior' => $draft])->assertStatus(303)->assertSessionHasErrors('plano_pedagogico');
            $this->get($url)->assertOk();
            $this->post($url.'/vigente', ['anterior' => $draft, 'confirmacao' => '1'])->assertStatus(303)->assertSessionHasNoErrors();
            $active = $this->cabecaPei($f);
            $this->assertNotSame($draft, $active);
            $print = $this->get($url.'/imprimir')->assertOk()->assertViewIs('educacao-especial.plano-print')
                ->assertSee('class="doc-timbre"', false)->assertSee('Versão vigente na emissão')->assertSee('Ler de 5 a 10 palavras e de 2 em 2 semanas comunicar escolhas')
                ->assertDontSee('Salvar rascunho')->assertDontSee($director->id);
            $this->assertStringContainsString('no-store', (string) $print->headers->get('Cache-Control'));
            $this->assertArrayNotHasKey('cabeca', $print->original->getData());
            $this->assertSame($active, $print->viewData('vigente')['id']);

            $this->post($url.'/rascunho', $this->dadosPei(['anterior' => $active, 'objectives' => 'Objetivo novo reservado ao rascunho']))
                ->assertStatus(303)->assertSessionHasNoErrors();
            $revised = $this->cabecaPei($f);
            $this->get($url)->assertOk()->assertSee('Objetivo novo reservado ao rascunho')->assertSee('Ler de 5 a 10 palavras');
            $this->get($url.'/imprimir')->assertOk()->assertDontSee('Objetivo novo reservado ao rascunho')->assertSee('Ler de 5 a 10 palavras');
            $this->post($url.'/vigente', ['anterior' => $active, 'confirmacao' => '1'])->assertStatus(303)
                ->assertSessionHasErrors(['plano_pedagogico' => 'Há uma versão mais recente. Confira o planejamento atual antes de tentar novamente.']);
            $this->get($url)->assertOk();
            $this->post($url.'/vigente', ['anterior' => $revised, 'confirmacao' => '1'])->assertStatus(303)->assertSessionHasNoErrors();
            $this->get($url.'/imprimir')->assertOk()->assertSee('Objetivo novo reservado ao rascunho')->assertDontSee('Ler de 5 a 10 palavras');

            $this->get($estudo)->assertOk()->assertSee('Nenhum planejamento registrado.')->assertDontSee('Objetivo novo reservado ao rascunho');
            $this->post($estudo.'/rascunho', $this->dadosPei(['objectives' => 'Objetivo do estudo de caso fictício']))->assertStatus(303)->assertSessionHasNoErrors();
            $case = $this->cabecaPei($f, 1);
            $this->post($estudo.'/vigente', ['anterior' => $case, 'confirmacao' => '1'])->assertStatus(303)->assertSessionHasNoErrors();
            $this->get($estudo.'/imprimir')->assertOk()->assertSee('Objetivo do estudo de caso fictício')->assertDontSee('Objetivo novo reservado ao rascunho');

            $this->post($url.'/encerrar', ['anterior' => $this->cabecaPei($f), 'fim' => '2027-03-01', 'confirmacao' => '1'])
                ->assertStatus(303)->assertSessionHasNoErrors();
            $this->get($url)->assertOk()->assertSee('Encerrada')->assertSee('Não há versão vigente')->assertDontSee('Imprimir versão vigente em A4');
            $this->get($url.'/imprimir')->assertNotFound();
            $this->get($estudo.'/imprimir')->assertOk();
            $this->get($ficha)->assertOk()->assertDontSee('Objetivo novo reservado ao rascunho');
            $this->tenantPei(function (Connection $db) use ($f, $draft): void {
                $this->assertSame(7, $db->table(PlanoPedagogicoService::TABLE)->count());
                $this->assertSame('draft', $db->table(PlanoPedagogicoService::TABLE)->where('id', $draft)->value('status'));
                $this->assertSame('active', $db->table('student_enrollments')->where('id', $f['entry'])->value('status'));
                $this->assertSame(0, $db->table(EstadoEducacaoEspecialService::TABLE)->count());
                $logs = $db->table('audit_logs')->where('auditable_type', PlanoPedagogicoService::AUDIT_TYPE)->get();
                $this->assertSame(7, $logs->filter(fn ($log): bool => ! str_ends_with($log->action, '.viewed'))->count());
                foreach ($logs as $log) {
                    $this->assertNull($log->before);
                    $metadata = json_decode($log->after, true, flags: JSON_THROW_ON_ERROR);
                    $this->assertSame($f['entry'], $metadata['enrollment_id']);
                    foreach (['student_id', 'barriers', 'objectives', 'strategies', 'accessibility_resources', 'family_informed'] as $field) {
                        $this->assertArrayNotHasKey($field, $metadata);
                    }
                    $this->assertStringNotContainsString('rascunho reservado', $log->after);
                }
            });
        } finally {
            $this->limparPei();
        }
    }

    public function test_planejamento_antes_do_ano_letivo_publicacao_agendada_e_recusa_retroativa(): void
    {
        try {
            [$f] = $this->prepararPei();
            $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-15 10:00:00', 'America/Sao_Paulo'));
            $director = $this->contaPei('school_director', [self::ESCOLA_A1]);
            $this->entrarPei($director);
            foreach ([1 => 'estudo-de-caso', 2 => 'pei'] as $kind => $tipo) {
                $url = $this->urlPei($f, $tipo);
                $this->get($url)->assertOk()->assertSee('min="2027-02-15"', false);
                $this->followingRedirects()->post($url.'/rascunho', $this->dadosPei(['inicio' => '2027-02-01']))
                    ->assertOk()->assertSee('O início e a revisão prevista devem respeitar a vigência do vínculo');
                $this->post($url.'/rascunho', $this->dadosPei(['inicio' => '2027-02-15']))->assertStatus(303)->assertSessionHasNoErrors();
                $draft = $this->cabecaPei($f, $kind);
                $this->post($url.'/vigente', ['anterior' => $draft, 'confirmacao' => '1'])->assertStatus(303)->assertSessionHasNoErrors();
                $this->get($url)->assertOk()->assertSee('Não há versão vigente')->assertSee('Vigência a partir de 15/02/2027')
                    ->assertSee('Imprimir versão agendada em A4')->assertDontSee('Imprimir versão vigente em A4');
                $this->get($url.'/imprimir')->assertOk()->assertSee('class="doc-timbre"', false)
                    ->assertSee('Vigência a partir de 15/02/2027')->assertDontSee('Versão vigente na emissão');
            }
            $this->travelTo(\Illuminate\Support\Carbon::parse('2027-02-15 10:00:00', 'America/Sao_Paulo'));
            $this->entrarPei($director);
            $url = $this->urlPei($f);
            $this->get($url)->assertOk()->assertSee('Imprimir versão vigente em A4')->assertDontSee('Vigência agendada');
            $this->post($url.'/rascunho', $this->dadosPei([
                'anterior' => $this->cabecaPei($f), 'inicio' => '2027-02-16', 'objectives' => 'Objetivo futuro fictício',
            ]))->assertStatus(303)->assertSessionHasNoErrors();
            $draft = $this->cabecaPei($f);
            $this->post($url.'/vigente', ['anterior' => $draft, 'confirmacao' => '1'])->assertStatus(303)->assertSessionHasNoErrors();
            $this->get($url)->assertOk()->assertSee('Imprimir versão vigente em A4')->assertSee('Vigência a partir de 16/02/2027');
            $this->get($url.'/imprimir')->assertOk()->assertSee('Versão vigente na emissão')->assertDontSee('Objetivo futuro fictício');
            $this->post($url.'/rascunho', $this->dadosPei(['anterior' => $this->cabecaPei($f), 'inicio' => '2027-02-17']))
                ->assertStatus(303)->assertSessionHasNoErrors();
            $late = $this->cabecaPei($f);
            $this->travelTo(\Illuminate\Support\Carbon::parse('2027-02-18 10:00:00', 'America/Sao_Paulo'));
            $this->entrarPei($director);
            $this->followingRedirects()->post($url.'/vigente', ['anterior' => $late, 'confirmacao' => '1'])->assertOk()
                ->assertSee('Não é permitido iniciar uma nova versão em data anterior à de hoje.')->assertSee('Objetivo futuro fictício');
            $this->get($url.'/imprimir')->assertOk()->assertSee('Objetivo futuro fictício')->assertDontSee('Ler de 5 a 10 palavras');
            $this->assertSame($late, $this->cabecaPei($f));
        } finally {
            $this->limparPei();
        }
    }

    public function test_gate_escopo_e_2fa_recente_sem_reenvio_do_formulario(): void
    {
        try {
            [$f, $other] = $this->prepararPei();
            $url = $this->urlPei($f);
            $director = $this->contaPei('school_director', [self::ESCOLA_A1]);
            $this->actingAs($director)->get($url)->assertRedirect(route('two-factor.challenge'))->assertSessionHas('url.intended', $url);
            $this->entrarPei($director);
            $this->get($url)->assertOk();
            $this->get($this->urlPei($other))->assertForbidden();
            $this->get($this->urlPei([...$f, 'entry' => $other['entry']]))->assertNotFound();
            $this->get($this->urlPei([...$f, 'student' => $other['student']]))->assertNotFound();
            $this->post($this->urlPei([...$f, 'student' => $other['student']]).'/rascunho', $this->dadosPei())->assertNotFound();
            $this->get($url.'?versao='.Str::uuid())->assertStatus(422);
            $this->get(str_replace('municipio-a', 'municipio-b', $url))->assertForbidden();
            foreach (['teacher', 'school_coordinator'] as $role) {
                $denied = $this->contaPei($role, [self::ESCOLA_A1]);
                $this->entrarPei($denied);
                $this->get($url)->assertForbidden();
                $this->get($url.'/imprimir')->assertForbidden();
                $this->post($url.'/rascunho', $this->dadosPei())->assertForbidden();
                $this->post($url.'/vigente', [])->assertForbidden();
                $this->post($url.'/encerrar', [])->assertForbidden();
            }
            $this->travel(31)->seconds();
            $this->entrarPei($director);
            $this->post($url.'/rascunho', $this->dadosPei())->assertStatus(303)->assertSessionHasNoErrors();
            $draft = $this->cabecaPei($f);
            $this->travel(16)->minutes();
            $response = $this->withSession(['_old_input' => ['antigo' => 'fictício'], 'astuti.two_factor.pending_input' => ['antigo' => 'fictício']])
                ->post($url.'/rascunho', $this->dadosPei(['anterior' => $draft, 'objectives' => 'Texto fictício não guardado']));
            $response->assertRedirect(route('two-factor.challenge'))->assertSessionHas('url.intended', $url)
                ->assertSessionMissing('_old_input')->assertSessionMissing('astuti.two_factor.pending_input');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->post($url.'/vigente', ['anterior' => $draft, 'confirmacao' => '1'])
                ->assertRedirect(route('two-factor.challenge'))->assertSessionHas('url.intended', $url);
            $this->get($url.'/imprimir')->assertRedirect(route('two-factor.challenge'))->assertSessionHas('url.intended', $url);
            $this->entrarPei($director);
            $this->get($url)->assertOk()->assertDontSee('Texto fictício não guardado')->assertSee('Rascunho');
            $this->assertSame($draft, $this->cabecaPei($f));
            $this->tenantPei(fn (Connection $db) => $this->assertSame(1, $db->table(PlanoPedagogicoService::TABLE)->count()));
            $secretary = $this->contaPei('school_secretary', [self::ESCOLA_A1]);
            $this->entrarPei($secretary);
            $this->get($url)->assertOk();
            $this->post($url.'/vigente', ['anterior' => $draft, 'confirmacao' => '1'])->assertStatus(303)->assertSessionHasNoErrors();
            $manager = $this->contaPei('municipal_manager');
            $this->entrarPei($manager);
            $this->get($url.'/imprimir')->assertOk();
        } finally {
            $this->limparPei();
        }
    }

    public function test_recusas_traduzidas_sem_texto_na_sessao_e_sem_gravacao(): void
    {
        try {
            [$f] = $this->prepararPei();
            $this->entrarPei($this->contaPei('school_director', [self::ESCOLA_A1]));
            $url = $this->urlPei($f);
            foreach (['CID F84.0', 'diagnóstico fictício', 'laudo informado', 'medicação 5 mg'] as $clinical) {
                $this->post($url.'/rascunho', $this->dadosPei(['strategies' => $clinical]))->assertStatus(303)
                    ->assertSessionHasErrors(['plano_pedagogico' => 'Não registre CID, diagnóstico, laudo, medicação ou texto clínico. Descreva somente aspectos pedagógicos e funcionais.'])
                    ->assertSessionMissing('_old_input');
                $this->get($url)->assertOk()->assertDontSee($clinical);
            }
            $this->post($url.'/rascunho', $this->dadosPei(['nome_familiar' => 'Pessoa fictícia']))->assertStatus(303)
                ->assertSessionHasErrors('plano_pedagogico')->assertSessionMissing('_old_input');
            $this->get($url)->assertOk();
            $this->post($url.'/rascunho', $this->dadosPei(['inicio' => '2027-02-28']))->assertStatus(303)
                ->assertSessionHasErrors(['plano_pedagogico' => 'Não é permitido iniciar uma nova versão em data anterior à de hoje. Salve um rascunho com início hoje ou futuro, dentro do vínculo e do ano letivo.']);
            $this->get($url)->assertOk();
            $this->tenantPei(fn (Connection $db) => $this->assertSame(0, $db->table(PlanoPedagogicoService::TABLE)->count()));
            $this->post($url.'/rascunho', $this->dadosPei(['coordination_participated' => '0']))->assertStatus(303)->assertSessionHasNoErrors();
            $draft = $this->cabecaPei($f);
            $this->post($url.'/vigente', ['anterior' => $draft, 'confirmacao' => '1'])->assertStatus(303)
                ->assertSessionHasErrors(['plano_pedagogico' => 'Registre a participação da coordenação e de pelo menos um professor antes de tornar vigente.']);
            $this->get($url)->assertOk();
            $this->assertSame($draft, $this->cabecaPei($f));
            $this->post($url.'/encerrar', ['anterior' => $draft, 'fim' => '2027-12-31', 'confirmacao' => '1'])->assertStatus(303)
                ->assertSessionHasErrors('plano_pedagogico');
            $this->get($url)->assertOk();
            $this->tenantPei(fn (Connection $db) => $this->assertSame(1, $db->table(PlanoPedagogicoService::TABLE)->count()));
        } finally {
            $this->limparPei();
        }
    }
}
