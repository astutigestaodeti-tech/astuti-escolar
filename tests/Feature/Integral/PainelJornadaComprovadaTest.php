<?php

namespace Tests\Feature\Integral;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\CensusAllocationFixture;
use Tests\Support\TwoMunicipalityTestCase;

final class PainelJornadaComprovadaTest extends TwoMunicipalityTestCase
{
    private const URL = '/m/municipio-a/tempo-integral';

    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-07-15 10:00:00'));
        $this->tenant(function (): void {
            foreach ([self::ESCOLA_A1 => 'Alfa Fictícia', self::ESCOLA_A2 => 'Zeta Fictícia'] as $id => $nome) {
                $escola = School::query()->findOrFail($id);
                $escola->name = $nome;
                $escola->save();
            }
            $ano = SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2027,
                'start_date' => '2027-02-01', 'end_date' => '2027-12-20', 'status' => 'active',
            ]);
            $this->turma($ano, self::ESCOLA_A1, 'Integral regular', '08:00-15:00', 'Integral', 6, 14);
            $this->turma($ano, self::ESCOLA_A1, 'Parcial regular', '08:00-12:00', 'Manhã', 6, 19);
            $this->turma($ano, self::ESCOLA_A1, 'Divergência fictícia', '08:00-12:00', 'Integral', 2, 14);
            $this->turma($ano, self::ESCOLA_A2, 'Turma protegida fictícia', '08:00-15:00', 'Integral', 2, 14);
        });
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function turma(SchoolYear $ano, string $escola, string $nome, string $horario, string $turno, int $n, int $etapa): void
    {
        $turma = SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $ano->id,
            'name' => $nome, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => $turno, 'status' => 'active',
        ]);
        SchoolClassCensus::query()->create([
            'school_class_id' => $turma->id, 'inep_stage_code' => $etapa, 'class_type' => 6, 'mediation' => 1,
            'schedule_monday' => $horario, 'schedule_tuesday' => $horario,
        ]);
        for ($i = 0; $i < $n; $i++) {
            $aluno = Student::query()->create([
                'id' => (string) Str::uuid(), 'full_name' => 'Aluno Fictício Sigiloso '.Str::uuid(),
            ]);
            $m = StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $ano->id,
                'student_id' => $aluno->id, 'school_class_id' => $turma->id, 'status' => 'active', 'started_at' => '2027-02-01',
            ]);
            CensusAllocationFixture::add($m, $turma, $etapa, inicio: '2027-02-01');
        }
    }

    private function login(string $papel, array $escolas = []): void
    {
        $usuario = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($usuario, $this->municipioA, $papel, $escolas);
        $usuario->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($usuario)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
    }

    private function secao(string $html): string
    {
        $doc = new DOMDocument;
        $doc->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $secao = $doc->getElementById('jornada-comprovada');
        self::assertNotNull($secao);

        return $doc->saveHTML($secao);
    }

    public function test_gestao_rede_protecao_e_lista_separada_sem_alunos(): void
    {
        $this->login('municipal_manager');
        $this->get(self::URL.'?ano=2027')->assertOk()->assertSee('Consultar jornada comprovada');
        $r = $this->get(self::URL.'/jornada-comprovada?ano=2027')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertSee('Retrato das matrículas');
        $dados = $r->viewData('jornada');
        self::assertTrue($dados['projetada_para_divulgacao']);
        self::assertSame('2027-07-15', $dados['corte']);
        self::assertSame(['Alfa Fictícia', 'Zeta Fictícia'], array_column($dados['escolas'], 'nome_escola'));
        self::assertNull($dados['rede']['valor']);
        self::assertNull($dados['escolas'][1]['total']['valor']);
        self::assertSame([], $dados['escolas'][1]['etapas']);
        self::assertNull($dados['escolas'][0]['etapas']['fundamental_iniciais']['divergente']['valor']);
        self::assertSame(6, $dados['escolas'][0]['etapas']['fundamental_iniciais']['integral_comprovado']['valor']);
        self::assertSame(['Divergência fictícia'], array_column($dados['operacional'], 'turma'));
        $secao = $this->secao($r->getContent());
        self::assertStringContainsString('Dados desta escola protegidos (menos de 5 pessoas ou proteção complementar)', $secao);
        self::assertStringContainsString('Confira o turno, a jornada diária informada e os horários do Censo', $secao);
        self::assertStringNotContainsString('Aluno Fictício Sigiloso', $secao);
        self::assertStringNotContainsString('Integral regular', $secao);
        self::assertStringNotContainsString(self::ESCOLA_A1, json_encode($dados, JSON_THROW_ON_ERROR));
        $audit = $this->tenant(fn () => AuditLog::query()->where('action', 'integral.jornada.viewed')->sole());
        $after = $audit->after;
        ksort($after);
        self::assertSame(['ano' => 2027, 'escopo' => 'rede', 'formato' => 'painel', 'referencia' => '2027-07-15'], $after);
    }

    public function test_direcao_somente_propria_escola_e_impressao(): void
    {
        $this->login('school_director', [self::ESCOLA_A1]);
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/tempo-integral/jornada-comprovada?ano=2027';
        $r = $this->get($url)->assertOk();
        self::assertArrayNotHasKey('rede', $r->viewData('jornada'));
        self::assertSame(['Alfa Fictícia'], array_column($r->viewData('jornada')['escolas'], 'nome_escola'));
        self::assertStringNotContainsString('Zeta Fictícia', $this->secao($r->getContent()));
        $this->get(self::URL.'/jornada-comprovada?ano=2027')->assertForbidden();
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A2.'/tempo-integral/jornada-comprovada?ano=2027&imprimir=1')->assertForbidden();
        $this->get($url.'&imprimir=1')->assertOk()->assertViewIs('integral.jornada-print')->assertDontSee('Zeta Fictícia');
    }

    public function test_sem_segundo_fator_recente_redireciona_mas_painel_legado_permanece(): void
    {
        $this->login('municipal_manager');
        $this->travel(16)->minutes();
        $this->get(self::URL.'?ano=2027')->assertOk();
        $this->get(self::URL.'/jornada-comprovada?ano=2027')->assertRedirect(route('two-factor.challenge'));
        $this->get(self::URL.'/jornada-comprovada?ano=2027&imprimir=1')->assertRedirect(route('two-factor.challenge'));
        self::assertSame(0, $this->tenant(fn (): int => AuditLog::query()->where('action', 'integral.jornada.viewed')->count()));
    }

    public function test_impressao_a4_compartilha_projecao_sem_retrato_nominal_ou_financas(): void
    {
        $this->login('municipal_manager');
        $url = self::URL.'/jornada-comprovada?ano=2027';
        $tela = $this->get($url)->assertOk();
        $r = $this->get($url.'&imprimir=1')->assertOk()->assertViewIs('integral.jornada-print')
            ->assertHeader('Cache-Control', 'no-store, private')->assertSee('Imprimir / salvar PDF A4')
            ->assertDontSee('Aluno Fictício Sigiloso')->assertDontSee('Retrato das matrículas');
        self::assertSame($tela->viewData('jornada'), $r->viewData('jornada'));
        $doc = new DOMDocument;
        $doc->loadHTML('<?xml encoding="UTF-8">'.$r->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $xpath = new DOMXPath($doc);
        $linhas = $xpath->query('//table[caption="Zeta Fictícia"]/tbody/tr');
        self::assertCount(1, $linhas);
        self::assertStringContainsString('Dados desta escola protegidos', $linhas->item(0)->textContent);
        self::assertStringContainsString('margin:20mm 20mm 20mm 30mm;', file_get_contents(public_path('css/documento-padrao.css')));
        self::assertStringContainsString('size:A4 landscape;', file_get_contents(public_path('css/documento-padrao.css')));
        self::assertSame(1, $this->tenant(fn (): int => AuditLog::query()->where('action', 'integral.panel.viewed')->count()));
        $dump = getenv('ASTUTI_DUMP_TELAS') ?: null;
        if ($dump !== null) {
            foreach (['tempo_integral_jornada_comprovada' => $tela, 'tempo_integral_jornada_impressao' => $r] as $nome => $response) {
                $html = str_replace(rtrim((string) config('app.url'), '/').'/', 'file://'.public_path().'/', $response->getContent());
                file_put_contents(rtrim($dump, '/').'/'.$nome.'.html', preg_replace('/\.(css|js)\?v=\d+/', '.$1', $html));
            }
        }
    }

    public function test_corte_passado_nao_imputa_horario_e_corte_fora_do_ano_indisponivel(): void
    {
        $this->login('municipal_manager');
        $url = self::URL.'/jornada-comprovada?ano=2027&corte=';
        $r = $this->get($url.'2027-05-26')->assertOk();
        self::assertFalse($r->viewData('jornada')['operacional_disponivel']);
        self::assertSame([], $r->viewData('jornada')['operacional']);
        $r = $this->get($url.'2027-01-31')->assertOk()->assertSee('Indisponível para a referência selecionada.');
        self::assertFalse($r->viewData('jornada')['disponivel']);
        self::assertSame([], $r->viewData('jornada')['escolas']);
    }
}
