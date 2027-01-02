<?php

namespace Tests\Feature\Academics;

use App\Alfabetizacao\ObservacaoAlfabetizacaoService;
use App\Security\Totp;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Tests\Support\SondagemVersionadaFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class SondagemVersionadaAlfabetizacaoTest extends TwoMunicipalityTestCase
{
    use SondagemVersionadaFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2003-03-01 10:00:00', 'America/Sao_Paulo'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_transicao_legado_lote_atomico_rubrica_vigente_e_revisao_original(): void
    {
        $manager = $this->contaSondagem('municipal_manager', []);
        $director = $this->contaSondagem('school_director');
        try {
            $fixture = $this->prepararSondagem();
            [$first, $second, $blank, $foreign] = $fixture['entries'];
            $url = $this->urlSondagem($fixture);
            $this->entrarSondagem($director);
            $legacy = ['bimestre' => 1, 'matricula' => $first, 'escrita' => 'alphabetic', 'leitura' => 'words'];
            $this->get($url)->assertOk()->assertSee('Salvar sondagem da turma');
            $this->post($url, $legacy)->assertRedirect()->assertSessionHasNoErrors();
            $rubric = $this->publicarSondagem($manager);
            $this->get($url)->assertOk()->assertSee('Rubrica vigente para novos registros: versão 1')
                ->assertSee('Sondagem anterior')->assertSee('Data da observação')->assertSee('Não observado')
                ->assertDontSee('Aluno Externo Fictício')->assertHeader('Referrer-Policy', 'no-referrer');
            $this->post($url, [...$legacy, 'escrita' => 'pre_syllabic'])->assertStatus(303)->assertSessionHasErrors('sondagem');
            $payload = ['bimestre' => 1, 'rubrica' => $rubric, 'observado_em' => '2003-02-15', 'sondagem' => [
                $first => ['escrita' => 1, 'leitura' => 0], $second => ['escrita' => 0, 'leitura' => 1],
                $blank => ['escrita' => '', 'leitura' => ''],
            ]];
            $store = $url.'/observacoes';
            // Uma linha inválida depois de outra válida não deixa resíduo.
            $ordered = [$first, $second];
            sort($ordered);
            $bad = [...$payload, 'sondagem' => [
                $ordered[0] => ['escrita' => 1, 'leitura' => 1],
                $ordered[1] => ['escrita' => 32767, 'leitura' => 1],
            ]];
            $this->post($store, $bad)->assertStatus(303)->assertSessionHasErrors('sondagem')->assertSessionMissing('_old_input');
            $this->assertSame(0, $this->tenantSondagem(fn (Connection $db): int => $db->table(ObservacaoAlfabetizacaoService::TABLE)->count()));
            $this->post($store, [...$payload, 'sondagem' => [$foreign => ['escrita' => 1, 'leitura' => 1]]])->assertNotFound();
            $this->post($store, [...$payload, 'observado_em' => '2003-03-02'])->assertStatus(303)->assertSessionHasErrors('sondagem');
            $this->post($store, [...$payload, 'observado_em' => '2003-01-31'])->assertStatus(303)->assertSessionHasErrors('sondagem');
            $this->get($url)->assertOk()->assertDontSee('data_fora_da_vigencia');
            $this->post($store, $payload)->assertStatus(303)->assertRedirect($url.'?bimestre=1')->assertSessionHasNoErrors();
            $this->post($store, $payload)->assertStatus(303)->assertSessionHasNoErrors();
            $id = $this->tenantSondagem(function (Connection $db) use ($first, $blank): string {
                $this->assertSame(2, $db->table(ObservacaoAlfabetizacaoService::TABLE)->count());
                $this->assertSame(0, $db->table(ObservacaoAlfabetizacaoService::TABLE)->where('enrollment_id', $blank)->count());
                $this->assertSame('alphabetic', $db->table('literacy_assessments')->sole()->writing);
                $row = $db->table(ObservacaoAlfabetizacaoService::TABLE)->where('enrollment_id', $first)->sole();
                $this->assertSame(0, (int) $row->reading_level_code);
                $this->assertSame(2, $db->table('audit_logs')->where('action', ObservacaoAlfabetizacaoService::AUDIT_TYPE.'.registered')->count());

                return $row->id;
            });
            $newRubric = $this->publicarSondagem($manager, 2);
            $this->get($url)->assertOk()->assertSee('Rubrica vigente para novos registros: versão 2')->assertSee('Rubrica versão 1')->assertSee('Nível fictício 1');
            // Segue o destino real do PRG, onde a mensagem é exibida.
            $this->followingRedirects()->post($store, [...$payload, 'observado_em' => '2003-02-20'])
                ->assertOk()->assertSee('A rubrica vigente mudou');
            $revise = $store.'/'.$id.'/revisar';
            $revision = ['bimestre' => 1, 'motivo' => 3, 'observado_em' => '2003-02-15', 'escrita' => 0, 'leitura' => 1];
            $this->post($revise, [...$revision, 'motivo' => 5])->assertStatus(303)->assertSessionHasErrors('sondagem');
            $this->post($revise, [...$revision, 'escrita' => 2])->assertStatus(303)->assertSessionHasErrors('sondagem');
            $this->get($url)->assertOk();
            $this->post($revise, $revision)->assertStatus(303)->assertSessionHasNoErrors();
            $this->post($revise, $revision)->assertStatus(303)->assertSessionHasNoErrors();
            $this->post($store, [...$payload, 'rubrica' => $newRubric, 'observado_em' => '2003-02-20',
                'sondagem' => [$first => ['escrita' => 2, 'leitura' => 2]],
            ])->assertStatus(303)->assertSessionHasNoErrors();
            $this->get($url)->assertOk()->assertSee('Revisão 2')->assertSee('Rubrica versão 1')->assertSee('Rubrica versão 2');
            $this->tenantSondagem(function (Connection $db) use ($id, $rubric, $newRubric): void {
                $this->assertSame(4, $db->table(ObservacaoAlfabetizacaoService::TABLE)->count());
                $old = $db->table(ObservacaoAlfabetizacaoService::TABLE)->where('id', $id)->sole();
                $new = $db->table(ObservacaoAlfabetizacaoService::TABLE)->where('previous_version_id', $id)->sole();
                $this->assertSame($rubric, $old->rubric_version_id);
                $this->assertSame($rubric, $new->rubric_version_id);
                $this->assertSame(1, (int) $old->writing_level_code);
                $this->assertSame(0, (int) $new->writing_level_code);
                $this->assertSame(3, (int) $new->revision_reason_code);
                $this->assertSame(1, $db->table(ObservacaoAlfabetizacaoService::TABLE)->where('rubric_version_id', $newRubric)->count());
                $this->assertSame(1, $db->table('literacy_assessments')->count());
                $this->assertSame(1, $db->table('audit_logs')->where('action', ObservacaoAlfabetizacaoService::AUDIT_TYPE.'.revised')->count());
            });
        } finally {
            $this->limparSondagem();
        }
    }

    public function test_perfis_atribuicao_dupla_2fa_real_e_fechamentos(): void
    {
        $manager = $this->contaSondagem('municipal_manager', []);
        $director = $this->contaSondagem('school_director');
        $coordinator = $this->contaSondagem('school_coordinator');
        $teacher = $this->contaSondagem('teacher');
        try {
            $fixture = $this->prepararSondagem();
            $rubric = $this->publicarSondagem($manager);
            $url = $this->urlSondagem($fixture);
            $store = $url.'/observacoes';
            $entry = $fixture['entries'][0];
            $payload = ['bimestre' => 1, 'rubrica' => $rubric, 'observado_em' => '2003-02-15',
                'sondagem' => [$entry => ['escrita' => 1, 'leitura' => 0]]];
            foreach ([$manager, $this->contaSondagem('school_secretary'), $this->contaSondagem('school_director', [self::ESCOLA_A2]), $teacher] as $denied) {
                $this->entrarSondagem($denied);
                $this->get($url)->assertForbidden();
                $this->post($store, $payload)->assertForbidden();
            }
            // AU-039: quem recebe acesso negado na sondagem também não recebe o link.
            $this->entrarSondagem($manager);
            $this->get(explode('/turmas/', $url)[0].'/alfabetizacao')->assertOk()->assertDontSee($url, false);
            $assignment = $this->atribuirDocenteSondagem($teacher, $fixture['class'], '2003-02-16');
            $this->entrarSondagem($teacher);
            $this->get($url)->assertOk();
            $this->post($store, $payload)->assertForbidden();
            $this->tenantSondagem(fn (Connection $db) => $db->table('class_teacher_assignments')->where('id', $assignment)->update(['starts_on' => '2003-02-01', 'ends_on' => '2003-02-28']));
            $this->post($store, $payload)->assertForbidden();
            $this->tenantSondagem(fn (Connection $db) => $db->table('class_teacher_assignments')->where('id', $assignment)->update(['ends_on' => null]));
            $this->entrarSondagem($teacher, 901);
            $this->withSession(['astuti.two_factor.pending_input' => ['antigo' => 'descartar'], '_old_input' => ['antigo' => 'descartar']])
                ->post($store, $payload)->assertRedirect(route('two-factor.challenge'))
                ->assertSessionMissing('astuti.two_factor.pending_input')->assertSessionMissing('_old_input')->assertSessionHas('url.intended', $url);
            $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($teacher->two_factor_secret, now()->getTimestamp())])
                ->assertRedirect($url)->assertSessionMissing('_old_input');
            $this->post($store, $payload)->assertStatus(303)->assertSessionHasNoErrors();
            $id = $this->tenantSondagem(function (Connection $db) use ($fixture, $manager): string {
                $db->table('academic_periods')->where('id', $fixture['period'])->update([
                    'closed_at' => now(), 'closed_by' => $manager->id, 'close_reason' => 'Fechamento fictício',
                ]);

                return $db->table(ObservacaoAlfabetizacaoService::TABLE)->sole()->id;
            });
            $revise = $store.'/'.$id.'/revisar';
            $revision = ['bimestre' => 1, 'motivo' => 1, 'observado_em' => '2003-02-15', 'escrita' => 0, 'leitura' => 1];
            $this->post($revise, $revision)->assertForbidden();
            $this->entrarSondagem($director);
            $this->post($store, [...$payload, 'observado_em' => '2003-02-20'])->assertStatus(303)->assertSessionHasErrors('sondagem');
            $this->entrarSondagem($coordinator);
            $this->get($url)->assertOk()->assertSee('Bimestre fechado')->assertSee('Revisar observação')->assertDontSee('Salvar observações da turma');
            $this->post($revise, $revision)->assertStatus(303)->assertSessionHasNoErrors();
            $latest = $this->tenantSondagem(function (Connection $db) use ($fixture, $manager, $id): string {
                $db->table('class_year_closures')->where('school_class_id', $fixture['class'])->update([
                    'closed_at' => now(), 'closed_by' => $manager->id, 'close_reason' => 'Fechamento fictício',
                ]);

                return $db->table(ObservacaoAlfabetizacaoService::TABLE)->where('previous_version_id', $id)->sole()->id;
            });
            $this->get($url)->assertOk()->assertSee('Somente consulta')->assertDontSee('Registrar revisão');
            $this->post($store.'/'.$latest.'/revisar', [...$revision, 'escrita' => 1])->assertStatus(303)->assertSessionHasErrors('sondagem');
            $this->assertSame(2, $this->tenantSondagem(fn (Connection $db): int => $db->table(ObservacaoAlfabetizacaoService::TABLE)->count()));
        } finally {
            $this->limparSondagem();
        }
    }
}
