<?php

namespace Tests\Feature\EducacaoEspecial;

use App\EducacaoEspecial\SessoesAeeService;
use App\Http\Middleware\RequireConfirmedTwoFactor;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Route;
use Tests\Support\PlanoPedagogicoTelasFixtures;
use Tests\Support\SessoesAeeTelasFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class SessoesAeeTelasTest extends TwoMunicipalityTestCase
{
    use PlanoPedagogicoTelasFixtures;
    use SessoesAeeTelasFixtures;

    public function test_oferta_agenda_realizacao_cancelamento_historico_e_impressao(): void
    {
        try {
            [$f, , $teachers] = $this->prepararAee();
            $this->entrarPei($this->contaPei('school_director', [self::ESCOLA_A1]));
            $url = $this->urlAee($f);
            $daily = $this->urlAgendaAee($f);
            $day = '?dia=2027-03-01';
            $before = $this->tenantPei(fn (Connection $db): array => $this->curricularSnapshot($db));
            $this->get('/m/municipio-a/escolas/'.$f['school'].'/alunos/'.$f['student'])->assertOk()->assertSee('Oferta e sessões do AEE');
            $this->get('/m/municipio-a/escolas/'.$f['school'])->assertOk()->assertSee('Sessões diárias do AEE');
            $this->get($url)->assertOk()->assertSee('Nenhum atendimento do AEE registrado para este estudante.')->assertSee('Registrar oferta')
                ->assertSee('Não registre CID, diagnóstico, laudo, medicação, terapia ou texto clínico.')
                ->assertSee('A falta de oferta ou sessão do AEE não bloqueia matrícula, frequência nem atendimento.')
                ->assertSee('Professor AEE Fictício')->assertDontSee('Professor Externo Fictício')->assertDontSee('Auxiliar Fictício');
            $this->get($daily.$day)->assertOk()->assertSee('Nenhuma oferta aplicável');
            $offer = $this->ofertaAee($f, $teachers[0]);
            $second = $this->ofertaAee($f, $teachers[0], ['hora_inicio' => '14:00', 'hora_fim' => '15:00', 'espaco' => 2]);
            $this->get($url.$day)->assertOk()->assertSee('Oferta semanal - versão 1')->assertSee('Revisar oferta')->assertSee('Histórico das sessões do AEE');
            $this->get($daily.$day)->assertOk()->assertSee('08:00 - 09:00')->assertSee('14:00 - 15:00')->assertSee('Resultado não registrado')
                ->assertSee('Registrar realização')->assertSee('Registrar cancelamento')->assertDontSee('Outro Aluno Fictício');
            $this->get($daily.'?dia=2027-03-02')->assertOk()->assertSee('Nenhuma oferta aplicável');
            $this->post($url.'/sessao', $this->dadosSessaoAee($offer))->assertStatus(303)->assertRedirect($daily.$day)->assertSessionHasNoErrors();
            $original = $this->tenantPei(fn (Connection $db): object => $db->table(SessoesAeeService::SESSIONS)->where('offer_id', $offer)->sole());
            $this->post($url.'/sessao', [
                'oferta' => $second, 'dia' => '2027-03-01', 'resultado' => 2, 'cancelamento' => 2, 'confirmacao' => '1',
            ])->assertStatus(303)->assertSessionHasNoErrors();
            $this->get($daily.$day)->assertOk()->assertSee('Realizada')->assertSee('Presente')->assertSee('Cancelada')->assertSee('Ausência do professor AEE')
                ->assertSee('Leu de 5 a 10 palavras.');
            $print = $this->get($daily.'/imprimir'.$day)->assertOk()->assertViewIs('educacao-especial.aee-print')->assertSee('class="doc-timbre"', false)
                ->assertSee('Agenda diária do AEE')->assertSee('Realizada')->assertSee('Cancelada')->assertSee('Ausência do professor AEE')
                ->assertDontSee('Leu de 5 a 10 palavras.')->assertDontSee($offer)->assertDontSee($original->id)->assertDontSee('Registrar realização');
            $this->assertStringContainsString('no-store', (string) $print->headers->get('Cache-Control'));
            $this->post($url.'/sessao', $this->dadosSessaoAee($offer, ['anterior' => $original->id, 'presenca' => 2, 'observacao' => null]))
                ->assertStatus(303)->assertSessionHasNoErrors();
            $this->get($url.$day)->assertOk()->assertSee('Versão da sessão 1')->assertSee('Versão da sessão 2')->assertSee('Leu de 5 a 10 palavras.');
            $this->get($daily.$day)->assertOk()->assertSee('Presença no AEE: Ausente.');
            $this->post($url.'/oferta', $this->dadosOfertaAee($teachers[1], ['anterior' => $offer]))
                ->assertStatus(303)->assertSessionHasErrors(['sessao_aee' => 'A revisão afetaria sessão já registrada. Escolha um início posterior às sessões registradas.']);
            $this->get($url)->assertOk();
            $new = $this->ofertaAee($f, $teachers[1], ['anterior' => $offer, 'inicio' => '2027-03-08', 'hora_inicio' => '10:00', 'hora_fim' => '11:00']);
            $this->get($daily.'?dia=2027-03-08')->assertOk()->assertSee('10:00 - 11:00')->assertSee('Data futura: somente agenda prevista.')->assertDontSee('Registrar realização');
            $this->post($url.'/encerrar', ['anterior' => $new, 'inicio' => '2027-03-15', 'confirmacao' => '1'])->assertStatus(303)->assertSessionHasNoErrors();
            $this->get($url.'?dia=2027-03-15')->assertOk()->assertSee('Encerramento registrado')->assertSee('Versão da sessão 2');
            $this->get($daily.'?dia=2027-03-15')->assertOk()->assertDontSee('10:00 - 11:00')->assertSee('14:00 - 15:00');
            $this->tenantPei(function (Connection $db) use ($before, $f, $original, $teachers): void {
                $this->assertSame($before, $this->curricularSnapshot($db));
                $this->assertSame('active', $db->table('student_enrollments')->where('id', $f['entry'])->value('status'));
                $this->assertEquals($original, $db->table(SessoesAeeService::SESSIONS)->where('id', $original->id)->sole());
                $logs = $db->table('audit_logs')->where('auditable_type', SessoesAeeService::AUDIT_TYPE)->get();
                $this->assertSame(7, $logs->filter(fn ($log): bool => ! str_ends_with($log->action, 'viewed'))->count());
                $this->assertTrue($logs->contains('action', SessoesAeeService::AUDIT_TYPE.'.history_viewed'));
                $this->assertTrue($logs->contains('action', SessoesAeeService::AUDIT_TYPE.'.daily_viewed'));
                foreach ($logs as $log) {
                    $metadata = json_decode($log->after, true, flags: JSON_THROW_ON_ERROR);
                    foreach (['student_id', 'staff_member_id', 'presence_code', 'cancellation_code', 'outcome_code', 'pedagogical_note', 'full_name'] as $key) {
                        $this->assertArrayNotHasKey($key, $metadata);
                    }
                    $this->assertStringNotContainsString($teachers[0], $log->after);
                    $this->assertStringNotContainsString('Leu de 5 a 10 palavras.', $log->after);
                }
            });
        } finally {
            $this->limparAee();
        }
    }

    public function test_gate_escopo_middleware_e_retorno_2fa_sem_payload(): void
    {
        try {
            [$f, $other, $teachers] = $this->prepararAee();
            $director = $this->contaPei('school_director', [self::ESCOLA_A1]);
            $url = $this->urlAee($f);
            $daily = $this->urlAgendaAee($f);
            $this->actingAs($director)->get($url)->assertRedirect(route('two-factor.challenge'))->assertSessionHas('url.intended', $url);
            $this->entrarPei($director);
            $this->get($url)->assertOk()->assertHeader('Pragma', 'no-cache')->assertHeader('Referrer-Policy', 'no-referrer');
            $this->get($this->urlAee($other))->assertForbidden();
            $this->get($this->urlAgendaAee($other))->assertForbidden();
            $this->get($this->urlAee([...$f, 'student' => $other['student']]))->assertNotFound();
            $this->post($this->urlAee([...$f, 'entry' => $other['entry']]).'/oferta', [])->assertNotFound();
            $this->get($daily.'?escola='.$other['school'])->assertStatus(422);
            $this->get($url.'?dia=2027-02-30')->assertStatus(422);
            foreach (['teacher', 'school_coordinator'] as $role) {
                $this->entrarPei($this->contaPei($role, [self::ESCOLA_A1]));
                $this->get($url)->assertForbidden();
                $this->get($daily)->assertForbidden();
                $this->get($daily.'/imprimir')->assertForbidden();
                foreach (['oferta', 'encerrar', 'sessao'] as $operation) {
                    $this->post($url.'/'.$operation, [])->assertForbidden();
                }
            }
            foreach (['offer', 'close', 'session'] as $name) {
                $route = Route::getRoutes()->getByName('school.students.aee.'.$name);
                $this->assertContains(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS, $route->gatherMiddleware());
            }
            $this->travel(31)->seconds();
            $this->entrarPei($director);
            $offer = $this->ofertaAee($f, $teachers[0]);
            $this->travel(16)->minutes();
            $response = $this->withSession(['_old_input' => ['ficticio' => 'antigo'], 'astuti.two_factor.pending_input' => ['ficticio' => 'antigo']])
                ->post($url.'/sessao', $this->dadosSessaoAee($offer));
            $response->assertRedirect(route('two-factor.challenge'))->assertSessionHas('url.intended', $daily)
                ->assertSessionMissing('_old_input')->assertSessionMissing('astuti.two_factor.pending_input');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->post($url.'/oferta', $this->dadosOfertaAee($teachers[0]))->assertRedirect(route('two-factor.challenge'))->assertSessionHas('url.intended', $url);
            $this->get($daily.'/imprimir')->assertRedirect(route('two-factor.challenge'))->assertSessionHas('url.intended', $daily);
            $this->entrarPei($director);
            $this->get($daily)->assertOk()->assertSee('Resultado não registrado')->assertDontSee('Leu de 5 a 10 palavras.');
            $this->tenantPei(fn (Connection $db) => $this->assertSame(0, $db->table(SessoesAeeService::SESSIONS)->count()));
            $this->entrarPei($this->contaPei('school_secretary', [self::ESCOLA_A1]));
            $this->get($url)->assertOk();
            $this->entrarPei($this->contaPei('municipal_manager'));
            $this->get($daily.'/imprimir')->assertOk();
        } finally {
            $this->limparAee();
        }
    }

    public function test_recusas_traduzidas_sem_old_input_ou_gravacao_clinica(): void
    {
        try {
            [$f, , $teachers] = $this->prepararAee();
            $this->entrarPei($this->contaPei('school_director', [self::ESCOLA_A1]));
            $url = $this->urlAee($f);
            $daily = $this->urlAgendaAee($f);
            foreach ([$teachers[2], $teachers[3]] as $teacher) {
                $this->post($url.'/oferta', $this->dadosOfertaAee($teacher))->assertStatus(303)
                    ->assertSessionHasErrors(['sessao_aee' => 'Selecione um professor ativo cadastrado nesta escola.']);
                $this->get($url)->assertOk();
            }
            $this->post($url.'/oferta', $this->dadosOfertaAee($teachers[0], ['hora_fim' => '07:00']))->assertStatus(303)
                ->assertSessionHasErrors(['sessao_aee' => 'Confira espaço, dia da semana e horário da oferta.']);
            $this->get($url)->assertOk();
            $offer = $this->ofertaAee($f, $teachers[0]);
            foreach (['CID F84.0', 'Terapia de fala', 'Medicação 5 mg'] as $clinical) {
                $this->post($url.'/sessao', $this->dadosSessaoAee($offer, ['observacao' => $clinical]))->assertStatus(303)
                    ->assertSessionHasErrors(['sessao_aee' => 'Não registre CID, diagnóstico, laudo, medicação, terapia ou texto clínico. Use somente observação pedagógica.'])
                    ->assertSessionMissing('_old_input');
                $this->get($daily)->assertOk()->assertDontSee($clinical);
            }
            $this->post($url.'/sessao', $this->dadosSessaoAee($offer, ['cid' => 'F84.0']))->assertStatus(303)
                ->assertSessionHasErrors('sessao_aee')->assertSessionMissing('_old_input');
            $this->get($daily)->assertOk()->assertDontSee('F84.0');
            $this->post($url.'/sessao', $this->dadosSessaoAee($offer, ['resultado' => 2, 'cancelamento' => 1]))->assertStatus(303)
                ->assertSessionHasErrors(['sessao_aee' => 'Realização exige presença; cancelamento exige motivo e não admite presença.']);
            $this->get($daily)->assertOk();
            $this->post($url.'/sessao', $this->dadosSessaoAee($offer, ['dia' => '2027-03-08']))->assertStatus(303)
                ->assertSessionHasErrors(['sessao_aee' => 'Não é permitido registrar resultado de sessão em dia futuro.']);
            $this->get($daily)->assertOk();
            $this->tenantPei(fn (Connection $db) => $this->assertSame(0, $db->table(SessoesAeeService::SESSIONS)->count()));
        } finally {
            $this->limparAee();
        }
    }

    private function curricularSnapshot(Connection $db): array
    {
        return (array) $db->selectOne(<<<'SQL'
            SELECT (SELECT md5(COALESCE(jsonb_agg(to_jsonb(t) ORDER BY to_jsonb(t)::text)::text, '[]')) FROM attendance_sessions t) AS sessions,
                (SELECT md5(COALESCE(jsonb_agg(to_jsonb(t) ORDER BY to_jsonb(t)::text)::text, '[]')) FROM attendance_marks t) AS marks
            SQL);
    }
}
