<?php

namespace Tests\Feature\Tce;

use App\Models\Tenant\AuditLog;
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

final class PainelTceTest extends TwoMunicipalityTestCase
{
    private const URL = '/m/municipio-a/tce/indicadores';

    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private string $anoId;

    private string $alunoId;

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
            $turma = SchoolClass::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $ano->id,
                'name' => '1º Ano Fictício', 'stage' => 'Ensino Fundamental',
                'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
            ]);
            SchoolClassCensus::query()->create(['school_class_id' => $turma->id, 'inep_stage_code' => 14, 'class_type' => 6]);
            $aluno = Student::query()->create([
                'id' => (string) Str::uuid(), 'full_name' => 'Aluno Fictício Sigiloso TCE', 'birth_date' => '2018-04-01',
            ]);
            $this->alunoId = $aluno->id;
            $matricula = StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $aluno->id, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $ano->id, 'school_class_id' => $turma->id, 'status' => 'active', 'started_at' => '2027-02-01',
            ]);
            CensusAllocationFixture::add($matricula, $turma, 14, inicio: '2027-02-01');
        });
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->municipioA)) {
                $this->tenant(fn () => $this->limparBaseTenantDescartavel());
            }
        } finally {
            $this->travelBack();
            parent::tearDown();
        }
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

    private function auditorias(): int
    {
        return $this->tenant(fn (): int => AuditLog::query()->where('action', 'tce.indicators.viewed')->count());
    }

    public function test_sem_segundo_fator_recente_redireciona_inclusive_impressao(): void
    {
        $this->login('municipal_manager');
        $this->travel(16)->minutes();
        $this->get(self::URL)->assertRedirect(route('two-factor.challenge'));
        $this->get(self::URL.'?imprimir=1')->assertRedirect(route('two-factor.challenge'));
        self::assertSame(0, $this->auditorias());
    }

    public function test_sem_gate_rede_retorna_403(): void
    {
        $this->login('school_director', [self::ESCOLA_A1]);
        $this->get(self::URL)->assertForbidden();
        $this->get(self::URL.'?imprimir=1')->assertForbidden();
        self::assertSame(0, $this->auditorias());
    }

    public function test_parametros_de_escopo_sao_recusados_inclusive_vazios(): void
    {
        $this->login('municipal_manager');
        foreach (['escola='.self::ESCOLA_A1, 'escolas[]='.self::ESCOLA_A2, 'escopo=rede', 'escola=', 'escolas=', 'escopo='] as $query) {
            $this->getJson(self::URL.'?'.$query)->assertUnprocessable();
            $this->getJson(self::URL.'?imprimir=1&'.$query)->assertUnprocessable();
        }
        self::assertSame(0, $this->auditorias());
    }

    public function test_rede_protegida_sem_nomes_e_auditoria_minima(): void
    {
        $this->login('municipal_manager');
        $this->get('/m/municipio-a/painel-da-rede')->assertOk()->assertSee('Indicadores para o TCE-SP');
        $r = $this->get(self::URL)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertViewIs('tce.indicadores')->assertSee('Protegido - ')
            ->assertSee('questionário i-Educ do IEG-M')->assertSee('não é enviado ao Tribunal')
            ->assertSee('Resumo da rede municipal')->assertSee('Notas sobre os números')
            ->assertSee('Dias que faltam para os 200')->assertSee('Chamadas esperadas')
            // Linguagem clara: nenhum código interno nem jargão técnico no relatório.
            ->assertDontSee('C04')->assertDontSee('turmas-dia')->assertDontSee('escola-dias')->assertDontSee('consumidor')
            ->assertDontSee('Aluno Fictício Sigiloso TCE');
        $consulta = $r->viewData('consulta');
        self::assertSame('2027-07-15', $consulta['corte']);
        self::assertSame(['Alfa Fictícia', 'Zeta Fictícia'], array_column($consulta['indicadores']['escolas'], 'nome_escola'));
        self::assertSame(['valor' => null, 'motivo' => 'grupo_pequeno'], $consulta['indicadores']['escolas'][1]['matriculas']['candidatos_no_corte']);
        self::assertNull($consulta['indicadores']['rede']['matriculas']['candidatos_no_corte']['valor']);
        $json = json_encode($consulta, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('Aluno Fictício Sigiloso TCE', $json);
        self::assertStringNotContainsString($this->alunoId, $json);
        // Grupo pequeno nunca vira zero na tabela por escola.
        self::assertMatchesRegularExpression('/<th scope="row">Zeta Fictícia<\/th>\s*<td class="numero">Protegido - grupo pequeno<\/td>/u', $r->getContent());
        self::assertDoesNotMatchRegularExpression('/<th scope="row">Zeta Fictícia<\/th>\s*<td class="numero">0<\/td>/u', $r->getContent());
        $log = $this->tenant(fn () => AuditLog::query()->where('action', 'tce.indicators.viewed')->sole());
        self::assertNull($log->before);
        self::assertNull($log->auditable_id);
        $after = $log->after;
        ksort($after);
        self::assertSame(['ano' => 2027, 'corte' => '2027-07-15', 'escopo' => 'rede', 'quantidade_escolas' => 2], $after);
    }

    public function test_impressao_usa_mesma_projecao_e_corte_explicito(): void
    {
        $this->login('municipal_manager');
        $url = self::URL.'?ano='.$this->anoId.'&corte=2027-06-30';
        $tela = $this->get($url)->assertOk()->assertSee('Usar a data de hoje')->assertSee('class="barra-filtros folha"', false);
        $impressao = $this->get($url.'&imprimir=1')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertViewIs('tce.indicadores-print')->assertSee('Imprimir / salvar PDF A4')
            ->assertSee('Protegido - ')->assertDontSee('Aluno Fictício Sigiloso TCE');
        self::assertSame($tela->viewData('consulta')['indicadores'], $impressao->viewData('consulta')['indicadores']);
        self::assertSame(2, $this->auditorias());
        self::assertStringContainsString('margin:15mm 15mm 15mm 25mm;', file_get_contents(public_path('css/documento-padrao.css')));
        self::assertStringContainsString('size:A4 landscape;', file_get_contents(public_path('css/documento-padrao.css')));
        $this->get(self::URL.'?corte=2027-07-16')->assertOk()->assertSee('Não há dados para a data de referência escolhida');
    }
}
