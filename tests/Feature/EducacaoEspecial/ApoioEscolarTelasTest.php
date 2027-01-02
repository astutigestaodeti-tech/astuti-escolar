<?php

namespace Tests\Feature\EducacaoEspecial;

use App\EducacaoEspecial\ApoioEscolarService;
use App\Http\Middleware\RequireConfirmedTwoFactor;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\ApoioEscolarTelasFixtures;
use Tests\Support\PlanoPedagogicoTelasFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class ApoioEscolarTelasTest extends TwoMunicipalityTestCase
{
    use ApoioEscolarTelasFixtures;
    use PlanoPedagogicoTelasFixtures;

    public function test_ficha_cobertura_pendencias_ausencia_substituicao_impressao_e_retirada(): void
    {
        try {
            [$f, , $staff] = $this->prepararApoio();
            $this->entrarPei($this->contaPei('school_director', [self::ESCOLA_A1]));
            $url = $this->urlApoio($f);
            $daily = $this->urlCobertura($f);
            $day = '?dia=2027-03-01';
            $this->get('/m/municipio-a/escolas/'.$f['school'].'/alunos/'.$f['student'])->assertOk()->assertSee('Apoio escolar PAE/AVE');
            $this->get('/m/municipio-a/escolas/'.$f['school'])->assertOk()->assertSee('Cobertura diária de apoio PAE/AVE');
            $this->get($url)->assertOk()->assertSee('Necessidade não registrada')->assertSee('A falta de profissional atribuído não bloqueia matrícula, frequência nem atendimento.')
                ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Pragma', 'no-cache');
            $this->get($daily.$day)->assertOk()->assertSee('Nenhum estudante tem necessidade de apoio PAE/AVE registrada');
            // AU-041: nas férias, a tela avisa que a data está fora do ano letivo e leva ao início do próximo.
            $this->get($daily.'?dia=2027-01-05')->assertOk()->assertSee('05/01/2027 não está dentro de nenhum ano letivo')
                ->assertSee('O ano letivo 2027 começa em')->assertSee('início de 2027');
            $this->get($daily.$day)->assertOk()->assertDontSee('não está dentro de nenhum ano letivo');
            $need = $this->registrarNecessidadeApoio($f);
            $this->get($url.$day)->assertOk()->assertSee('Decisão pendente');
            $decision = $this->decidirApoio($f, $need);
            $this->get($daily.$day)->assertOk()->assertSee('Pendência: Profissional não atribuído')->assertDontSee('Outro Aluno Fictício');
            $this->get($url.$day)->assertOk()->assertSee('Atribuir ou retirar profissional')->assertSee('Titular Fictício Apoio')->assertDontSee('Servidor Externo Fictício');
            $assignment = $this->atribuirApoio($f, $need, $decision, $staff[0]);
            $this->get($daily.$day)->assertOk()->assertSee('Atribuição registrada, sem ausência registrada')->assertSee('Registrar ausência');
            $this->post($url.'/substituicao', $this->ausenciaApoio($f, $need, $assignment, $staff[1]))->assertStatus(303)
                ->assertSessionHasErrors(['apoio_escolar' => 'Registre primeiro a ausência do titular.']);
            $this->get($daily.$day)->assertOk();
            $this->post($url.'/ausencia', $this->ausenciaApoio($f, $need, $assignment, $staff[0]))->assertStatus(303)->assertRedirect($daily.$day)->assertSessionHasNoErrors();
            $this->get($daily.$day)->assertOk()->assertSee('Pendência: Ausência sem substituição')->assertSee('Registrar substituição');
            $this->post($url.'/substituicao', $this->ausenciaApoio($f, $need, $assignment, $staff[1]))->assertStatus(303)->assertSessionHasNoErrors();
            $sub = $this->tenantPei(fn (Connection $db): string => $db->table(ApoioEscolarService::SUBSTITUTIONS)->where('assignment_id', $assignment)->value('id'));
            $this->get($daily.$day)->assertOk()->assertSee('Substituição registrada')->assertSee('Substituto Fictício Apoio');
            $print = $this->get($daily.'/imprimir'.$day)->assertOk()->assertViewIs('educacao-especial.apoio-print')->assertSee('class="doc-timbre"', false)
                ->assertSee('Substituição registrada')->assertSee('Substituto Fictício Apoio')->assertDontSee('Registrar ausência')->assertDontSee('Servidor Externo Fictício')
                ->assertDontSee($assignment)->assertDontSee($sub);
            $this->assertStringContainsString('no-store', (string) $print->headers->get('Cache-Control'));
            $this->post($url.'/ausencia', $this->ausenciaApoio($f, $need, $assignment, $staff[1]))->assertStatus(303)->assertSessionHasNoErrors();
            $this->get($daily.$day)->assertOk()->assertSee('Pendência: Substituto indisponível')->assertSee('Ausência do substituto registrada.');
            $this->post($url.'/substituicao', [...$this->ausenciaApoio($f, $need, $assignment, $staff[2]), 'anterior' => $sub])->assertStatus(303)->assertSessionHasNoErrors();
            $this->get($daily.'/imprimir'.$day)->assertOk()->assertSee('Segundo Substituto Fictício')->assertSee('Substituição registrada')->assertDontSee('Substituto Fictício Apoio');
            $this->post($url.'/atribuicao', [
                'necessidade' => $need, 'decisao' => $decision, 'anterior' => $assignment, 'profissional' => '',
                'inicio' => '2027-03-02', 'fim' => '2027-06-01',
            ])->assertStatus(303)->assertSessionHasNoErrors();
            $this->get($daily.'?dia=2027-03-02')->assertOk()->assertSee('Pendência: Profissional não atribuído')->assertDontSee('Registrar ausência');
            $this->get($daily.$day)->assertOk()->assertSee('Substituição registrada');
            $this->tenantPei(function (Connection $db) use ($f, $assignment, $staff): void {
                $this->assertSame('active', $db->table('student_enrollments')->where('id', $f['entry'])->value('status'));
                $this->assertSame(2, $db->table(ApoioEscolarService::ASSIGNMENTS)->count());
                $this->assertSame($staff[0], $db->table(ApoioEscolarService::ASSIGNMENTS)->where('id', $assignment)->value('staff_member_id'));
                $this->assertSame(2, $db->table(ApoioEscolarService::SUBSTITUTIONS)->count());
                $this->assertSame(2, $db->table(ApoioEscolarService::ABSENCES)->count());
                $logs = $db->table('audit_logs')->where('auditable_type', ApoioEscolarService::AUDIT_TYPE)->get();
                $this->assertSame(8, $logs->filter(fn ($log): bool => ! str_ends_with($log->action, 'viewed'))->count());
                foreach ($logs as $log) {
                    $metadata = json_decode($log->after, true, flags: JSON_THROW_ON_ERROR);
                    foreach (['student_id', 'staff_member_id', 'substitute_staff_member_id', 'full_name', 'decision_code', 'text'] as $field) {
                        $this->assertArrayNotHasKey($field, $metadata);
                    }
                }
            });
        } finally {
            $this->limparApoio();
        }
    }

    public function test_escopo_middleware_2fa_recente_e_retorno_sem_payload(): void
    {
        try {
            [$f, $other, $staff] = $this->prepararApoio();
            $director = $this->contaPei('school_director', [self::ESCOLA_A1]);
            $url = $this->urlApoio($f);
            $daily = $this->urlCobertura($f);
            $this->actingAs($director)->get($url)->assertRedirect(route('two-factor.challenge'))->assertSessionHas('url.intended', $url);
            $this->entrarPei($director);
            $this->get($url)->assertOk();
            $this->get($this->urlApoio($other))->assertForbidden();
            $this->get($this->urlCobertura($other))->assertForbidden();
            $this->get($this->urlApoio([...$f, 'student' => $other['student']]))->assertNotFound();
            $this->post($this->urlApoio([...$f, 'entry' => $other['entry']]).'/necessidade', [])->assertNotFound();
            $this->get($daily.'?escola='.$other['school'])->assertStatus(422);
            $this->get($daily.'?dia=2027-02-30')->assertStatus(422);
            foreach (['teacher', 'school_coordinator'] as $role) {
                $this->entrarPei($this->contaPei($role, [self::ESCOLA_A1]));
                $this->get($url)->assertForbidden();
                $this->get($daily)->assertForbidden();
                $this->get($daily.'/imprimir')->assertForbidden();
                foreach (['necessidade', 'decisao', 'atribuicao', 'ausencia', 'substituicao'] as $operation) {
                    $this->post($url.'/'.$operation, [])->assertForbidden();
                }
            }
            foreach (['need', 'decision', 'assign', 'absence', 'substitute'] as $name) {
                $route = Route::getRoutes()->getByName('school.students.support.'.$name);
                $this->assertContains(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS, $route->gatherMiddleware());
            }
            $this->travel(31)->seconds();
            $this->entrarPei($director);
            $need = $this->registrarNecessidadeApoio($f);
            $decision = $this->decidirApoio($f, $need);
            $assignment = $this->atribuirApoio($f, $need, $decision, $staff[0]);
            $this->travel(16)->minutes();
            $response = $this->withSession(['_old_input' => ['antigo' => 'fictício'], 'astuti.two_factor.pending_input' => ['antigo' => 'fictício']])
                ->post($url.'/ausencia', $this->ausenciaApoio($f, $need, $assignment, $staff[0]));
            $response->assertRedirect(route('two-factor.challenge'))->assertSessionHas('url.intended', $daily)
                ->assertSessionMissing('_old_input')->assertSessionMissing('astuti.two_factor.pending_input');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->post($url.'/decisao', ['necessidade' => $need, 'decisao' => 3, 'inicio' => '2027-03-01'])->assertRedirect(route('two-factor.challenge'))
                ->assertSessionHas('url.intended', $url);
            $this->entrarPei($director);
            $this->get($daily)->assertOk()->assertSee('Atribuição registrada, sem ausência registrada');
            $this->tenantPei(fn (Connection $db) => $this->assertSame(0, $db->table(ApoioEscolarService::ABSENCES)->count()));
            $this->entrarPei($this->contaPei('school_secretary', [self::ESCOLA_A1]));
            $this->get($url)->assertOk();
            $this->entrarPei($this->contaPei('municipal_manager'));
            $this->get($daily.'/imprimir')->assertOk();
        } finally {
            $this->limparApoio();
        }
    }

    public function test_recusas_fechadas_sem_old_input_e_sem_gravacao_indevida(): void
    {
        try {
            [$f, , $staff] = $this->prepararApoio();
            $this->entrarPei($this->contaPei('school_director', [self::ESCOLA_A1]));
            $url = $this->urlApoio($f);
            $daily = $this->urlCobertura($f);
            $this->post($url.'/necessidade', [
                'funcao' => 1, 'inicio' => '2027-03-01', 'fim' => '2027-06-01', 'cid' => 'F84.0',
            ])->assertStatus(303)->assertSessionHasErrors('apoio_escolar')->assertSessionMissing('_old_input');
            $this->get($url)->assertOk()->assertDontSee('F84.0');
            $need = $this->registrarNecessidadeApoio($f);
            $this->post($url.'/necessidade', ['funcao' => 1, 'inicio' => '2027-04-01', 'fim' => '2027-07-01'])->assertStatus(303)
                ->assertSessionHasErrors(['apoio_escolar' => 'Já existe necessidade desta função no período informado. Consulte o período registrado.']);
            $this->get($url)->assertOk();
            $decision = $this->decidirApoio($f, $need);
            $this->post($url.'/atribuicao', [
                'necessidade' => $need, 'decisao' => $decision, 'profissional' => $staff[3], 'inicio' => '2027-03-01', 'fim' => '2027-06-01',
            ])->assertStatus(303)->assertSessionHasErrors(['apoio_escolar' => 'Selecione um profissional ativo cadastrado nesta escola.']);
            $this->get($url)->assertOk();
            $assignment = $this->atribuirApoio($f, $need, $decision, $staff[0]);
            $this->post($url.'/ausencia', [...$this->ausenciaApoio($f, $need, $assignment, $staff[0]), 'dia' => '2027-03-02'])->assertStatus(303)
                ->assertSessionHasErrors(['apoio_escolar' => 'Não registre ausência ou substituição em dia futuro.']);
            $this->get($daily)->assertOk();
            $this->post($url.'/ausencia', [...$this->ausenciaApoio($f, $need, $assignment, $staff[0]), 'profissional' => Str::uuid()->toString()])
                ->assertStatus(303)->assertSessionHasErrors(['apoio_escolar' => 'O profissional não é titular ou substituto aplicável neste dia.']);
            $this->get($daily)->assertOk();
            $this->tenantPei(fn (Connection $db) => $this->assertSame(0, $db->table(ApoioEscolarService::ABSENCES)->count()));
        } finally {
            $this->limparApoio();
        }
    }
}
