<?php

namespace Tests\Feature\Equity;

use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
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

final class PainelEquidadeProtegidaTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private const URL = '/m/municipio-a/equidade-vaar';

    private array $identificadores = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-10-15 15:00:00'));
        $this->tenant(function (): void {
            $ano = SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2027,
                'start_date' => '2027-02-01', 'end_date' => '2027-12-15', 'status' => 'active',
            ]);
            // A ordem dos nomes é oposta à dos IDs. As quantidades também
            // diferem, para detectar troca de associação ou ranking.
            foreach ([self::ESCOLA_A1 => ['Zeta Fictícia', 12], self::ESCOLA_A2 => ['Alfa Fictícia', 8]] as $id => [$nome, $quantidade]) {
                $escola = School::query()->findOrFail($id);
                $escola->name = $nome;
                $escola->save();
                $turma = SchoolClass::query()->create([
                    'id' => (string) Str::uuid(), 'school_id' => $id, 'school_year_id' => $ano->id,
                    'name' => '2º Ano Fictício', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                    'shift' => 'Manhã', 'status' => 'active',
                ]);
                SchoolClassCensus::query()->create([
                    'school_class_id' => $turma->id, 'inep_stage_code' => 14, 'class_type' => 6,
                    'schedule_monday' => '07:00-11:00',
                ]);
                $chamada = AttendanceSession::query()->create([
                    'id' => (string) Str::uuid(), 'school_class_id' => $turma->id,
                    'attendance_date' => '2027-05-24', 'recorded_at' => now(),
                    'recorded_by' => $this->auditFixtureUser->id,
                ]);
                for ($i = 1; $i <= $quantidade; $i++) {
                    $aluno = Student::query()->create([
                        'id' => (string) Str::uuid(), 'full_name' => 'Estudante Sigiloso Fictício '.$nome.' '.$i,
                        'birth_date' => '2019-02-01', 'race_color' => $id === self::ESCOLA_A1 && $i <= 4 ? 'preta' : 'parda',
                        'sex' => 'female', 'residence_zone' => 'urban',
                    ]);
                    $matricula = StudentEnrollment::query()->create([
                        'id' => (string) Str::uuid(), 'student_id' => $aluno->id, 'school_id' => $id,
                        'school_year_id' => $ano->id, 'school_class_id' => $turma->id,
                        'started_at' => '2027-02-01', 'status' => 'active',
                    ]);
                    CensusAllocationFixture::add($matricula, $turma, 14, inicio: '2027-02-01');
                    AttendanceMark::query()->create([
                        'id' => (string) Str::uuid(), 'attendance_session_id' => $chamada->id,
                        'student_id' => $aluno->id, 'status' => $i === 1 ? 'absent' : 'present',
                    ]);
                    $this->identificadores[] = $aluno->id;
                    $this->identificadores[] = $matricula->id;
                }
            }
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
        $documento = new DOMDocument;
        $documento->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $secao = $documento->getElementById('indicadores-equidade');
        $this->assertNotNull($secao);

        return $documento->saveHTML($secao);
    }

    private function assertSemIdentificacao(string $saida): void
    {
        foreach (['Estudante Sigiloso Fictício', ...$this->identificadores] as $proibido) {
            $this->assertStringNotContainsString($proibido, $saida);
        }
    }

    public function test_gestao_consulta_rede_em_ordem_alfabetica_com_projecao_e_protecao(): void
    {
        $this->login('municipal_manager');
        $inicial = $this->get(self::URL.'?ano=2027')->assertOk()->assertSee('Indicadores de equidade')
            ->assertSee('26/05/2027')->assertSee('Consultar indicadores');
        $this->assertSame([], $inicial->viewData('indicadores'));
        $response = $this->get(self::URL.'?ano=2027&indicadores=1')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Condicionalidades I a V do VAAR');
        $indicadores = $response->viewData('indicadores');
        $this->assertSame(['universo', 'frequencia', 'desempenho', 'cobertura'], array_keys($indicadores));
        foreach ($indicadores as $projecao) {
            $this->assertTrue($projecao['projetada_para_divulgacao']);
            $this->assertSame('rede', $projecao['escopo']);
            $this->assertSame(['Alfa Fictícia', 'Zeta Fictícia'], array_column($projecao['escolas'], 'nome_escola'));
        }
        $this->assertSame('2027-05-26', $indicadores['universo']['referencia']);
        $this->assertSame(5, $indicadores['frequencia']['mes']);
        $alfa = $indicadores['universo']['escolas'][0];
        $zeta = $indicadores['universo']['escolas'][1];
        $this->assertSame(8, $alfa['total']['valor']);
        $this->assertSame(12, $zeta['total']['valor']);
        $this->assertSame(['valor' => null, 'motivo' => 'grupo_pequeno'], $zeta['recortes']['raca']['preta']);
        $secao = $this->secao($response->getContent());
        foreach (['Universo temporal', 'Frequência mensal', 'Notas e resultados confirmados', 'Cobertura de atributos', 'Atributos na emissão, não é indicador oficial.', 'Protegido - Grupo pequeno', 'scope="col"', 'scope="row"', 'scope="rowgroup"'] as $texto) {
            $this->assertStringContainsString($texto, $secao);
        }
        $this->assertLessThan(strpos($secao, 'Zeta Fictícia'), strpos($secao, 'Alfa Fictícia'));
        $this->assertSemIdentificacao($secao);
        $this->assertSemIdentificacao(json_encode($indicadores, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString(self::ESCOLA_A1, json_encode($indicadores, JSON_THROW_ON_ERROR));
        $this->assertSame(4, $this->tenant(fn (): int => AuditLog::query()->where('action', 'equity.indicators.viewed')->count()));
    }

    public function test_direcao_so_ve_propria_unidade_inclusive_na_impressao(): void
    {
        $this->login('school_director', [self::ESCOLA_A1]);
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/equidade-vaar?ano=2027&indicadores=1';
        $response = $this->get($url)->assertOk();
        $secao = $this->secao($response->getContent());
        $this->assertStringContainsString('Própria escola: Zeta Fictícia', $secao);
        $this->assertStringNotContainsString('Alfa Fictícia', $secao);
        $this->assertSemIdentificacao($secao);
        foreach ($response->viewData('indicadores') as $projecao) {
            $this->assertSame('escola', $projecao['escopo']);
            $this->assertArrayNotHasKey('rede', $projecao);
            $this->assertSame(['Zeta Fictícia'], array_column($projecao['escolas'], 'nome_escola'));
        }
        $this->get(self::URL.'?indicadores=1')->assertForbidden();
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A2.'/equidade-vaar?imprimir_indicadores=1')->assertForbidden();
        $print = $this->get($url.'&imprimir_indicadores=1')->assertOk()->assertViewIs('equity.indicators-print');
        $print->assertSee('Zeta Fictícia')->assertDontSee('Alfa Fictícia');
        $this->assertSemIdentificacao($print->getContent());
    }

    public function test_seletor_independente_e_referencia_futura_nao_viram_zero(): void
    {
        $this->login('municipal_manager');
        $response = $this->get(self::URL.'?ano=2027&indicadores=1&ano_indicadores=2027&referencia_indicadores=2027-11-01&mes_indicadores=4')
            ->assertOk();
        $indicadores = $response->viewData('indicadores');
        $this->assertFalse($indicadores['universo']['disponivel']);
        $this->assertFalse($indicadores['desempenho']['disponivel']);
        $this->assertFalse($indicadores['cobertura']['disponivel']);
        $this->assertSame(4, $indicadores['frequencia']['mes']);
        $this->assertStringContainsString('Indisponível para a referência selecionada. Não representa zero.', $this->secao($response->getContent()));
        $this->get(self::URL.'?indicadores=1&ano_indicadores=2030')->assertSessionHasErrors('ano_indicadores');
        $this->get(self::URL.'?indicadores=1&mes_indicadores=13')->assertSessionHasErrors('mes_indicadores');
    }

    public function test_escola_protegida_tem_uma_unica_linha_por_indicador_na_tela_e_impressao(): void
    {
        $this->tenant(function (): void {
            SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2026,
                'start_date' => '2026-02-01', 'end_date' => '2026-12-18', 'status' => 'active',
            ]);
        });
        $this->login('municipal_manager');
        $url = self::URL.'?ano=2027&ano_indicadores=2026&indicadores=1';
        $tela = $this->get($url)->assertOk();
        $impressao = $this->get($url.'&imprimir_indicadores=1')->assertOk()->assertViewIs('equity.indicators-print');
        foreach ([$this->secao($tela->getContent()), $impressao->getContent()] as $html) {
            $doc = new DOMDocument;
            $doc->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
            $xpath = new DOMXPath($doc);
            $tabelas = $xpath->query('//article[contains(@class, "equidade-bloco-indicador")]//table');
            $this->assertCount(8, $tabelas);
            foreach ($tabelas as $tabela) {
                $this->assertCount(1, $xpath->query('./tbody/tr', $tabela));
                $this->assertCount(0, $xpath->query('.//th[@scope="rowgroup"]', $tabela));
                $this->assertStringContainsString('Dados desta escola protegidos (menos de 5 pessoas ou proteção complementar)', $tabela->textContent);
            }
            $this->assertSemIdentificacao($html);
        }
    }

    public function test_mes_sem_chamadas_exibe_motivo_distinto_na_tela_e_impressao(): void
    {
        $this->login('municipal_manager');
        $url = self::URL.'?ano=2027&indicadores=1&mes_indicadores=6';
        $response = $this->get($url)->assertOk();
        foreach ($response->viewData('indicadores')['frequencia']['escolas'] as $unidade) {
            $this->assertSame([
                'valor' => null, 'numerador' => null, 'denominador' => null, 'motivo' => 'sem_chamadas',
            ], $unidade['total']['metricas']['percentual']);
        }
        $this->assertStringContainsString('Sem chamadas registradas no mês', $this->secao($response->getContent()));
        $this->get($url.'&imprimir_indicadores=1')->assertOk()->assertSee('Sem chamadas registradas no mês');
    }

    public function test_sugestao_de_hoje_nao_altera_referencia_padrao_e_preserva_filtros(): void
    {
        // Ano cadastrado sem alocações: todos os totais da fotografia
        // ficam protegidos. Hoje é uma data explícita, não um fallback.
        $this->tenant(function (): void {
            SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2026,
                'start_date' => '2026-02-01', 'end_date' => '2026-12-18', 'status' => 'active',
            ]);
        });
        $this->login('municipal_manager');
        $r = $this->get(self::URL.'?ano=2027&ano_indicadores=2026&indicadores=1&mes_indicadores=4')->assertOk();
        $this->assertSame('2026-05-27', $r->viewData('referenciaIndicadores'));
        $this->assertTrue($r->viewData('indicadores')['universo']['disponivel']);
        $this->assertNull($r->viewData('indicadores')['universo']['rede']['valor']);
        $doc = new DOMDocument;
        $doc->loadHTML('<?xml encoding="UTF-8">'.$this->secao($r->getContent()), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $xpath = new DOMXPath($doc);
        $link = $xpath->query('//a[normalize-space(.)="Consultar com a data de hoje"]');
        $this->assertCount(1, $link);
        $href = $link->item(0)->getAttribute('href');
        parse_str(parse_url($href, PHP_URL_QUERY), $query);
        $this->assertSame('2027', $query['ano']);
        $this->assertSame('2026', $query['ano_indicadores']);
        $this->assertSame('4', $query['mes_indicadores']);
        $this->assertSame('2027-10-15', $query['referencia_indicadores']);
        $this->assertSame('1', $query['indicadores']);

        $hoje = $this->get(parse_url($href, PHP_URL_PATH).'?'.http_build_query($query))->assertOk();
        $this->assertSame('2027-10-15', $hoje->viewData('referenciaIndicadores'));
        $this->assertStringNotContainsString('Consultar com a data de hoje', $this->secao($hoje->getContent()));
        // Quando a fotografia padrão contém totais divulgáveis, não sugerir.
        $normal = $this->get(self::URL.'?ano=2027&indicadores=1')->assertOk();
        $this->assertStringNotContainsString('Consultar com a data de hoje', $this->secao($normal->getContent()));
    }

    public function test_censo_futuro_indisponivel_sugere_hoje_sem_troca_automatica(): void
    {
        $this->travelTo(Carbon::parse('2027-05-01 15:00:00'));
        $this->login('school_director', [self::ESCOLA_A1]);
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/equidade-vaar?ano=2027&indicadores=1';
        $r = $this->get($url)->assertOk()->assertSee('Consultar com a data de hoje');
        $this->assertSame('2027-05-26', $r->viewData('referenciaIndicadores'));
        $this->assertFalse($r->viewData('indicadores')['universo']['disponivel']);
        $this->assertStringContainsString('referencia_indicadores=2027-05-01', $this->secao($r->getContent()));
        $hoje = $this->get($url.'&referencia_indicadores=2027-05-01')->assertOk();
        $this->assertSame('2027-05-01', $hoje->viewData('referenciaIndicadores'));
        $this->assertTrue($hoje->viewData('indicadores')['universo']['disponivel']);
        $this->assertStringNotContainsString('Consultar com a data de hoje', $this->secao($hoje->getContent()));
    }

    public function test_impressao_a4_isolada_nao_executa_lista_operacional_nem_exibe_nominais(): void
    {
        $this->login('municipal_manager');
        $response = $this->get(self::URL.'?ano_indicadores=2027&imprimir_indicadores=1')->assertOk()
            ->assertViewIs('equity.indicators-print')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Imprimir / salvar PDF A4')
            ->assertSee('Protegido - Grupo pequeno')
            ->assertSeeInOrder(['Alfa Fictícia', 'Zeta Fictícia'])
            ->assertDontSee('Condicionalidade II: acompanhamento de faltas')
            ->assertDontSee('Condicionalidades I a V do VAAR');
        $this->assertSemIdentificacao($response->getContent());
        $this->assertStringContainsString('margin:20mm 20mm 20mm 30mm;', file_get_contents(public_path('css/documento-padrao.css')));
        $this->assertStringContainsString('size:A4 landscape;', file_get_contents(public_path('css/documento-padrao.css')));
        $this->assertSame(0, $this->tenant(fn (): int => AuditLog::query()->where('action', 'equity.vaar.panel.viewed')->count()));
        $this->assertSame(4, $this->tenant(fn (): int => AuditLog::query()->where('action', 'equity.indicators.viewed')->count()));
    }
}
