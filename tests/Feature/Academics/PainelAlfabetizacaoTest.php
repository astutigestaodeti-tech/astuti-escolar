<?php

namespace Tests\Feature\Academics;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\LiteracyAssessment;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\CensusAllocationFixture;
use Tests\Support\TwoMunicipalityTestCase;

final class PainelAlfabetizacaoTest extends TwoMunicipalityTestCase
{
    private const URL = '/m/municipio-a/alfabetizacao/indicadores';

    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private string $anoId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-07-15 10:00:00'));
        $this->tenant(function (): void {
            foreach ([self::ESCOLA_A1 => 'Zeta Fictícia', self::ESCOLA_A2 => 'Alfa Fictícia'] as $id => $nome) {
                $escola = School::query()->findOrFail($id);
                $escola->name = $nome;
                $escola->save();
            }
            $ano = SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2027,
                'start_date' => '2027-02-01', 'end_date' => '2027-12-18', 'status' => 'active',
            ]);
            $this->anoId = $ano->id;
            $this->turma($ano, self::ESCOLA_A1, 14, 2, 1);
            $this->turma($ano, self::ESCOLA_A2, 15, 12, 6);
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

    private function turma(SchoolYear $ano, string $escola, int $etapa, int $n, int $avaliadas): void
    {
        $turma = SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $ano->id,
            'name' => ($etapa === 14 ? '1º' : '2º').' Ano Fictício', 'stage' => 'Ensino Fundamental',
            'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
        SchoolClassCensus::query()->create(['school_class_id' => $turma->id, 'inep_stage_code' => $etapa, 'class_type' => 6]);
        for ($i = 0; $i < $n; $i++) {
            $aluno = Student::query()->create([
                'id' => (string) Str::uuid(), 'full_name' => 'Aluno Fictício Sigiloso '.Str::uuid(),
            ]);
            $m = StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $aluno->id, 'school_id' => $escola,
                'school_year_id' => $ano->id, 'school_class_id' => $turma->id, 'status' => 'active', 'started_at' => '2027-02-01',
            ]);
            CensusAllocationFixture::add($m, $turma, $etapa, inicio: '2027-02-01');
            if ($i < $avaliadas) {
                $a = new LiteracyAssessment([
                    'id' => (string) Str::uuid(), 'school_class_id' => $turma->id, 'student_enrollment_id' => $m->id,
                    'term' => 1, 'writing' => 'alphabetic', 'reading' => 'words',
                    'recorded_by' => $this->auditFixtureUser->id, 'updated_by' => $this->auditFixtureUser->id,
                ]);
                $a->timestamps = false;
                $a->created_at = Carbon::parse('2027-03-15 10:00:00');
                $a->updated_at = $a->created_at;
                $a->save();
            }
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

    private function escolaUrl(string $id): string
    {
        return '/m/municipio-a/escolas/'.$id.'/alfabetizacao/indicadores';
    }

    private function auditorias(): int
    {
        return $this->tenant(fn (): int => AuditLog::query()->where('action', 'literacy.indicators.viewed')->count());
    }

    public function test_sem_segundo_fator_recente_redireciona_inclusive_impressao(): void
    {
        $this->login('municipal_manager');
        $this->travel(16)->minutes();
        $this->get(self::URL)->assertRedirect(route('two-factor.challenge'));
        $this->get(self::URL.'?imprimir=1')->assertRedirect(route('two-factor.challenge'));
        self::assertSame(0, $this->auditorias());
    }

    public function test_sem_gate_rede_e_escola_negadas(): void
    {
        $this->login('teacher', [self::ESCOLA_A1]);
        $this->get(self::URL)->assertForbidden();
        $this->get($this->escolaUrl(self::ESCOLA_A1))->assertForbidden();
        self::assertSame(0, $this->auditorias());
    }

    public function test_direcao_so_ve_propria_escola_e_nao_pode_alterar_escopo_pela_query(): void
    {
        $this->login('school_director', [self::ESCOLA_A1]);
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alfabetizacao')
            ->assertOk()->assertSee('Indicadores protegidos de alfabetização');
        $r = $this->get($this->escolaUrl(self::ESCOLA_A1))->assertOk()
            ->assertDontSee('Alfa Fictícia')->assertDontSee('Aluno Fictício Sigiloso');
        $dados = $r->viewData('consulta')['indicadores'];
        self::assertArrayNotHasKey('rede', $dados);
        self::assertSame(['Zeta Fictícia'], array_column($dados['escolas'], 'nome_escola'));
        $this->get(self::URL)->assertForbidden();
        $this->get($this->escolaUrl(self::ESCOLA_A2))->assertForbidden();
        $this->get($this->escolaUrl(self::ESCOLA_A2).'?imprimir=1')->assertForbidden();
        $this->getJson($this->escolaUrl(self::ESCOLA_A1).'?escola='.self::ESCOLA_A2)->assertUnprocessable();
        self::assertSame(1, $this->auditorias());
        $log = $this->tenant(fn () => AuditLog::query()->where('action', 'literacy.indicators.viewed')->sole());
        self::assertSame('escola', $log->after['escopo']);
        self::assertSame(1, $log->after['quantidade_escolas']);
    }

    public function test_rede_projecao_protegida_sem_nomes_de_alunos_e_auditoria_minima(): void
    {
        $this->login('municipal_manager');
        $this->get('/m/municipio-a/alfabetizacao')->assertOk()->assertSee('Indicadores protegidos de alfabetização');
        $r = $this->get(self::URL)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertViewIs('alfabetizacao.indicadores')->assertSee('Sondagem legada')->assertSee('Protegido - grupo pequeno')
            ->assertSee('Protegido - proteção complementar')->assertSee('Indisponível - bimestre ainda não iniciado')
            ->assertSee('não é ICA nem Saeb')->assertSee('A data de lançamento não é a data observada')
            ->assertSee('Pré-silábica')->assertSee('Lê textos com fluência')->assertDontSee('Aluno Fictício Sigiloso');
        $consulta = $r->viewData('consulta');
        self::assertSame('2027-07-15', $consulta['corte']);
        self::assertSame(['Alfa Fictícia', 'Zeta Fictícia'], array_column($consulta['indicadores']['escolas'], 'nome_escola'));
        $b = $consulta['indicadores']['escolas'][1]['etapas'][14]['bimestres'][1];
        self::assertSame(['valor' => null, 'motivo' => 'grupo_pequeno'], $b['elegiveis']);
        self::assertSame(12, $consulta['indicadores']['escolas'][0]['etapas'][15]['bimestres'][1]['elegiveis']['valor']);
        self::assertNull($consulta['indicadores']['rede']['etapas'][14]['bimestres'][1]['elegiveis']['valor']);
        self::assertStringNotContainsString('Aluno Fictício Sigiloso', json_encode($consulta, JSON_THROW_ON_ERROR));
        // As células exibem texto de proteção, nunca substituição por zero.
        self::assertDoesNotMatchRegularExpression('/<td>\s*0(?:[,.]0)?%?\s*<\/td>/u', $r->getContent());
        $log = $this->tenant(fn () => AuditLog::query()->where('action', 'literacy.indicators.viewed')->sole());
        self::assertNull($log->before);
        self::assertNull($log->auditable_id);
        $after = $log->after;
        ksort($after);
        self::assertSame(['ano' => 2027, 'corte' => '2027-07-15', 'escopo' => 'rede', 'quantidade_escolas' => 2], $after);
    }

    public function test_corte_explicito_botao_hoje_e_impressao_da_mesma_projecao(): void
    {
        $this->login('municipal_manager');
        $url = self::URL.'?ano='.$this->anoId.'&corte=2027-06-30';
        $tela = $this->get($url)->assertOk()->assertSee('Consultar com a data de hoje');
        $impressao = $this->get($url.'&imprimir=1')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertViewIs('alfabetizacao.indicadores-print')->assertSee('Imprimir / salvar PDF A4')
            ->assertDontSee('Aluno Fictício Sigiloso');
        self::assertSame($tela->viewData('consulta')['indicadores'], $impressao->viewData('consulta')['indicadores']);
        self::assertSame(2, $this->auditorias());
        self::assertStringContainsString('margin:20mm 20mm 20mm 30mm;', file_get_contents(public_path('css/documento-padrao.css')));
        self::assertStringContainsString('size:A4 landscape;', file_get_contents(public_path('css/documento-padrao.css')));
        $dump = getenv('ASTUTI_DUMP_TELAS') ?: null;
        if ($dump !== null) {
            foreach (['alfabetizacao_indicadores' => $tela, 'alfabetizacao_indicadores_impressao' => $impressao] as $nome => $response) {
                $html = str_replace(rtrim((string) config('app.url'), '/').'/', 'file://'.public_path().'/', $response->getContent());
                file_put_contents(rtrim($dump, '/').'/'.$nome.'.html', preg_replace('/\.(css|js)\?v=\d+/', '.$1', $html));
            }
        }
    }
}
