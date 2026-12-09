<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\AlimentacaoEscolar\OrientacaoAlimentarService;
use App\Models\Platform\Membership;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\ConfirmacaoPnaeFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class TelaConfirmacaoAlimentarTest extends TwoMunicipalityTestCase
{
    use ConfirmacaoPnaeFixtures;

    private const URL = '/m/municipio-a/alimentacao/confirmacoes';

    private const PORTAL = '/m/municipio-a/alimentacao/nutricionista';

    public function test_abrangencia_rt_qt_e_etapa_infantil_comprovada(): void
    {
        $manager = $this->contaConfirmacao('municipal_manager');
        $rt = $this->contaConfirmacao();
        $qt = $this->contaConfirmacao();
        $network = $this->contaConfirmacao();
        $infant = $this->contaConfirmacao();
        $infantNetwork = $this->contaConfirmacao();
        $ids = $this->prepararFilaConfirmacao();
        try {
            $this->entrarConfirmacao($rt);
            $this->get(self::URL)->assertForbidden();
            $this->get(self::PORTAL)->assertOk()->assertDontSee('Fila de confirmação técnica');
            $this->entrarConfirmacao($manager);
            $this->designarPelaTela($rt);
            $this->designarPelaTela($qt, 2, [self::ESCOLA_A1]);
            $this->designarPelaTela($network, 2);
            $this->designarPelaTela($infant, 3, [self::ESCOLA_A1]);
            $this->designarPelaTela($infantNetwork, 3);
            foreach ([
                [$rt, array_keys($ids)],
                [$network, array_keys($ids)],
                [$qt, ['Infantil Fictício Silva', 'Regular Fictício Costa', 'Sem Prova Fictício Reis', 'Mista Fictício Souza', 'Divergente Fictício Dias']],
                [$infant, ['Infantil Fictício Silva', 'Mista Fictício Souza']],
                [$infantNetwork, ['Infantil Fictício Silva', 'Mista Fictício Souza', 'Infantil Externo Fictício Melo']],
            ] as [$user, $allowed]) {
                $this->entrarConfirmacao($user);
                $this->get(self::PORTAL)->assertOk()->assertSee('Fila de confirmação técnica');
                $response = $this->get(self::URL)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Pragma', 'no-cache');
                $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
                $response->assertDontSee('Data de nascimento')->assertDontSee('Filiação')->assertDontSee('CRN-FICTICIO-FILA')->assertDontSee('DOC-FICTICIO-FILA');
                foreach ($ids as $name => $row) {
                    $url = self::URL.'/'.$row['orientation'];
                    if (in_array($name, $allowed, true)) {
                        $response->assertSee($name);
                        $this->get($url)->assertOk()->assertSee($name)->assertSee('Item fictício histórico')->assertSee('Base documental');
                    } else {
                        $response->assertDontSee($name)->assertDontSee($row['orientation']);
                        $this->get($url)->assertNotFound();
                        $this->post($url, ['base' => 1, 'data_documento' => today('America/Sao_Paulo')->toDateString()])->assertNotFound();
                    }
                }
            }
            $this->entrarConfirmacao($qt);
            $this->get(self::URL.'?escola='.self::ESCOLA_A2)->assertNotFound();
            $this->get(self::URL.'?escola='.self::ESCOLA_A1)->assertOk()->assertSee('Regular Fictício Costa')->assertDontSee('Externo Fictício Lima');
            $this->get('/m/municipio-b/alimentacao/confirmacoes')->assertForbidden();
            $this->get(self::URL.'?nome=Infantil')->assertStatus(422);
            $this->get(self::URL.'?page=0')->assertStatus(422);
            $this->get(self::URL.'?imprimir=1')->assertStatus(422);
            $this->get(self::URL.'/'.$ids['Infantil Fictício Silva']['orientation'].'?page=1')->assertStatus(422);
            foreach (['municipal_manager', 'school_director', 'school_secretary', 'teacher', Membership::SCHOOL_KITCHEN] as $role) {
                $this->entrarConfirmacao($this->contaConfirmacao($role, [self::ESCOLA_A1]));
                $this->get(self::URL)->assertForbidden();
                $this->get(self::URL.'/'.$ids['Infantil Fictício Silva']['orientation'])->assertForbidden();
                $this->post(self::URL.'/'.$ids['Infantil Fictício Silva']['orientation'])->assertForbidden();
            }
            $this->entrarConfirmacao($manager);
            $assignment = app(TenantContext::class)->runFor($this->municipioA, fn () => DB::connection('tenant')->table('pnae_nutritionist_assignments')->where('user_id', $rt->id)->value('id'));
            $this->post('/m/municipio-a/alimentacao/nutricionistas/'.$assignment.'/encerrar', [
                'fim' => today('America/Sao_Paulo')->toDateString(), 'confirmacao' => '1',
            ])->assertStatus(303)->assertSessionHasNoErrors();
            $this->entrarConfirmacao($network);
            $this->get(self::URL)->assertForbidden();
            $this->post(self::URL.'/'.$ids['Infantil Fictício Silva']['orientation'], ['base' => 1, 'data_documento' => today('America/Sao_Paulo')->toDateString()])->assertForbidden();
        } finally {
            $this->limparFilaConfirmacao();
        }
    }

    public function test_confirmacao_individual_data_prg_2fa_e_auditoria(): void
    {
        $manager = $this->contaConfirmacao('municipal_manager');
        $rt = $this->contaConfirmacao();
        $qt = $this->contaConfirmacao();
        $ids = $this->prepararFilaConfirmacao();
        try {
            $this->entrarConfirmacao($manager);
            $this->designarPelaTela($rt);
            $this->designarPelaTela($qt, 2, [self::ESCOLA_A1]);
            $url = self::URL.'/'.$ids['Infantil Fictício Silva']['orientation'];
            $today = today('America/Sao_Paulo');
            $payload = ['base' => 2, 'data_documento' => $today->toDateString(), 'documento' => 'DADO-FICTICIO-NAO-GUARDAR'];
            $this->actingAs($qt)->withSession(['astuti.two_factor.pending_input' => ['anterior' => 'descartar'], '_old_input' => ['anterior' => 'descartar']])
                ->post($url, $payload)->assertRedirect(route('two-factor.challenge'))
                ->assertSessionMissing('astuti.two_factor.pending_input')->assertSessionMissing('_old_input')->assertSessionHas('url.intended', self::PORTAL);
            $this->entrarConfirmacao($qt, 901);
            $this->post($url, $payload)->assertRedirect(route('two-factor.challenge'))
                ->assertSessionMissing('astuti.two_factor.pending_input')->assertSessionMissing('_old_input')->assertSessionHas('url.intended', self::PORTAL);
            $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($qt->two_factor_secret, now()->getTimestamp())])
                ->assertRedirect(self::PORTAL)->assertSessionMissing('_old_input');
            $this->get($url)->assertOk();
            $this->post($url, [...$payload, 'base' => 4])->assertStatus(303)->assertSessionHasErrors('confirmacao');
            $this->post($url, [...$payload, 'data_documento' => $today->copy()->addDay()->toDateString()])->assertStatus(303)
                ->assertSessionHasErrors(['confirmacao' => 'A data do documento não pode ser futura.']);
            $this->post($url, [...$payload, 'data_documento' => $today->copy()->startOfYear()->subDay()->toDateString()])->assertStatus(303)
                ->assertSessionHasErrors(['confirmacao' => 'A data do documento não pode ser anterior ao início do ano letivo.']);
            $this->assertStringNotContainsString($payload['documento'], serialize(session()->all()));
            $this->get(self::URL)->assertOk()->assertSee('Infantil Fictício Silva')->assertDontSee('data_documento_anterior_ao_ano_letivo');
            $this->post($url.'?page=1', $payload)->assertStatus(422);
            $this->post($url, $payload)->assertStatus(303)->assertRedirect(self::URL)->assertSessionHasNoErrors();
            $this->post($url, $payload)->assertStatus(303)->assertSessionHasNoErrors();
            $this->get($url)->assertNotFound();
            $this->get(self::URL)->assertOk()->assertDontSee('Infantil Fictício Silva');
            app(TenantContext::class)->runFor($this->municipioA, function () use ($ids, $qt): void {
                $db = DB::connection('tenant');
                $row = $db->table(OrientacaoAlimentarService::ORIENTATIONS)->where('id', $ids['Infantil Fictício Silva']['orientation'])->sole();
                $this->assertSame('confirmed', $row->status);
                $this->assertSame($qt->id, $row->confirmed_by);
                $this->assertSame(2, (int) $row->confirmation_basis);
                $logs = $db->table('audit_logs')->where('action', OrientacaoAlimentarService::AUDIT_TYPE.'.confirmed')->get();
                $this->assertCount(1, $logs);
                $this->assertStringNotContainsString('Infantil Fictício Silva', $logs->first()->after);
                $this->assertStringNotContainsString('Item fictício histórico', $logs->first()->after);
            });
        } finally {
            $this->limparFilaConfirmacao();
        }
    }

    public function test_ponta_a_ponta_designacao_catalogo_escola_confirmacao_e_cozinha(): void
    {
        // Este draft é independente do N02h; após sua integração, o teste
        // passa a exigir as quatro telas reais, sem substituição por serviço.
        if (! Route::has('school.meals.orientations.store')) {
            $this->markTestSkipped('Integre o N02h (#489) antes de executar o fluxo integral das quatro telas.');
        }
        $manager = $this->contaConfirmacao('municipal_manager');
        $rt = $this->contaConfirmacao();
        $director = $this->contaConfirmacao('school_director', [self::ESCOLA_A1]);
        $kitchen = $this->contaConfirmacao(Membership::SCHOOL_KITCHEN, [self::ESCOLA_A1]);
        $ids = $this->prepararFilaConfirmacao(false);
        try {
            $entry = $ids['Infantil Fictício Silva']['entry'];
            $school = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alimentacao';
            $catalog = '/m/municipio-a/alimentacao/catalogo-orientacoes';
            $date = today('America/Sao_Paulo')->toDateString();
            $this->entrarConfirmacao($manager);
            $this->designarPelaTela($rt);
            $this->entrarConfirmacao($rt);
            $this->get($catalog)->assertOk();
            $this->post($catalog)->assertStatus(303)->assertRedirect($catalog.'/1');
            $this->get($catalog.'/1')->assertOk()->assertSee('Incluir item');
            $this->post($catalog.'/1/itens', ['codigo' => 1, 'acao' => 1, 'rotulo' => 'Orientação operacional fictícia E2E'])->assertStatus(303)->assertSessionHasNoErrors();
            $this->post($catalog.'/1/publicar', ['confirmacao' => '1'])->assertStatus(303)->assertSessionHasNoErrors();
            $this->entrarConfirmacao($director);
            $this->get($school.'/orientacoes')->assertOk();
            $this->get($school.'/orientacoes/nova')->assertOk()->assertSee('Infantil Fictício Silva');
            $this->get($school.'/orientacoes/nova/'.$entry)->assertOk()->assertSee('Orientação operacional fictícia E2E');
            $this->post($school.'/orientacoes/nova/'.$entry, ['inicio' => $date, 'versao' => 1, 'itens' => [1]])
                ->assertStatus(303)->assertSessionHasNoErrors();
            $this->entrarConfirmacao($kitchen);
            $this->get($school.'/orientacoes-cozinha')->assertOk()->assertDontSee('Orientação operacional fictícia E2E');
            $this->entrarConfirmacao($rt);
            $this->get(self::URL)->assertOk()->assertSee('Infantil Fictício Silva')->assertSee('Orientação operacional fictícia E2E');
            $id = app(TenantContext::class)->runFor($this->municipioA, fn () => DB::connection('tenant')->table(OrientacaoAlimentarService::ORIENTATIONS)->where('enrollment_id', $entry)->value('id'));
            $this->get(self::URL.'/'.$id)->assertOk()->assertSee('Confirmar orientação');
            $this->post(self::URL.'/'.$id, ['base' => 3, 'data_documento' => $date])->assertStatus(303)->assertSessionHasNoErrors();
            $this->get(self::URL)->assertOk()->assertSee('Nenhuma orientação pendente disponível.');
            $this->entrarConfirmacao($kitchen);
            $this->get($school.'/orientacoes-cozinha')->assertOk()->assertSee('Infantil S.')->assertSee('Orientação operacional fictícia E2E')
                ->assertDontSee('Infantil Fictício Silva');
        } finally {
            $this->limparFilaConfirmacao();
        }
    }
}
