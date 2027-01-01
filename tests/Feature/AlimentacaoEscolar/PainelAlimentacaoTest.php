<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolMealServing;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentHealthAlert;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CensusAllocationFixture;
use Tests\Support\TwoMunicipalityTestCase;

final class PainelAlimentacaoTest extends TwoMunicipalityTestCase
{
    private const URL = '/m/municipio-a/alimentacao/indicadores';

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
            $this->turma($ano, self::ESCOLA_A1, 2, 1);
            $this->turma($ano, self::ESCOLA_A2, 12, 6);
            SchoolMealServing::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $ano->id,
                'meal_date' => '2027-07-15', 'stage' => 'fundamental', 'meal_type' => 'almoco',
                'quantity' => 1, 'suggested_present' => 1, 'confirmed_at' => now(),
                'confirmed_by' => $this->auditFixtureUser->id,
            ]);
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

    private function turma(SchoolYear $ano, string $escola, int $n, int $comMarca): void
    {
        $turma = SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $ano->id,
            'name' => '1º Ano Fictício', 'stage' => 'Ensino Fundamental',
            'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
        SchoolClassCensus::query()->create(['school_class_id' => $turma->id, 'inep_stage_code' => 14, 'class_type' => 6]);
        $sessao = AttendanceSession::query()->create([
            'id' => (string) Str::uuid(), 'school_class_id' => $turma->id, 'attendance_date' => '2027-07-15',
            'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id,
        ]);
        for ($i = 0; $i < $n; $i++) {
            $aluno = Student::query()->create([
                'id' => (string) Str::uuid(), 'full_name' => 'Aluno Fictício Sigiloso '.Str::uuid(), 'birth_date' => '2018-04-01',
            ]);
            $m = StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $aluno->id, 'school_id' => $escola,
                'school_year_id' => $ano->id, 'school_class_id' => $turma->id, 'status' => 'active', 'started_at' => '2027-02-01',
            ]);
            CensusAllocationFixture::add($m, $turma, 14, inicio: '2027-02-01');
            if ($escola === self::ESCOLA_A1 && $i === 0) {
                $this->alunoId = $aluno->id;
                StudentHealthAlert::query()->create([
                    'id' => (string) Str::uuid(), 'student_id' => $aluno->id,
                    'kind' => 'allergy', 'severity' => 'attention',
                    'alert_text' => 'Alergia fictícia a amendoim', 'care_instructions' => 'Instrução alimentar fictícia reservada',
                    'created_by' => $this->auditFixtureUser->id,
                ]);
            }
            if ($i < $comMarca) {
                AttendanceMark::query()->create([
                    'id' => (string) Str::uuid(), 'attendance_session_id' => $sessao->id,
                    'student_id' => $aluno->id, 'status' => 'present', 'observation' => 'Observação Fictícia Sigilosa',
                ]);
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
        return '/m/municipio-a/escolas/'.$id.'/alimentacao/indicadores';
    }

    private function auditorias(): int
    {
        return $this->tenant(fn (): int => AuditLog::query()->where('action', 'school_meals.indicators.viewed')->count());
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
        $this->get($this->escolaUrl(self::ESCOLA_A1).'?imprimir=1')->assertForbidden();
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alimentacao/relatorio')->assertForbidden();
        self::assertSame(0, $this->auditorias());
    }

    public function test_direcao_so_ve_propria_escola_e_nao_pode_alterar_escopo_pela_query(): void
    {
        $this->login('school_director', [self::ESCOLA_A1]);
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alimentacao/relatorio')
            ->assertOk()->assertSee('Indicadores protegidos de alimentação escolar');
        $r = $this->get($this->escolaUrl(self::ESCOLA_A1))->assertOk()
            ->assertDontSee('Alfa Fictícia')->assertDontSee('Aluno Fictício Sigiloso');
        $dados = $r->viewData('consulta')['indicadores'];
        self::assertArrayNotHasKey('rede', $dados);
        self::assertSame(['Zeta Fictícia'], array_column($dados['escolas'], 'nome_escola'));
        $this->get(self::URL)->assertForbidden();
        $this->get($this->escolaUrl(self::ESCOLA_A2))->assertForbidden();
        $this->get($this->escolaUrl(self::ESCOLA_A2).'?imprimir=1')->assertForbidden();
        foreach (['escola='.self::ESCOLA_A2, 'escolas[]='.self::ESCOLA_A2, 'escopo=rede', 'escola='] as $query) {
            $this->getJson($this->escolaUrl(self::ESCOLA_A1).'?'.$query)->assertUnprocessable();
        }
        self::assertSame(1, $this->auditorias());
        $log = $this->tenant(fn () => AuditLog::query()->where('action', 'school_meals.indicators.viewed')->sole());
        self::assertSame('escola', $log->after['escopo']);
        self::assertSame(1, $log->after['quantidade_escolas']);
    }

    public function test_rede_projecao_protegida_sem_nomes_e_auditoria_minima(): void
    {
        $this->login('municipal_manager');
        $this->get('/m/municipio-a/alimentacao/relatorio')->assertOk()->assertSee('Indicadores protegidos de alimentação escolar');
        $consultas = [];
        DB::listen(function ($query) use (&$consultas): void {
            $consultas[] = $query->sql;
        });
        $r = $this->get(self::URL)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertViewIs('alimentacao.indicadores')->assertSee('Protegido - grupo pequeno')
            ->assertSee('Protegido - proteção complementar')->assertSee('não são prescrição da nutricionista')->assertDontSee('N02/N06')
            ->assertSee('Calendário (dias de aula somados das escolas)')->assertSee('Sugestão de presentes')->assertSee('Porções e serviços registrados')
            ->assertSee('Titularidade no corte (vínculos)')->assertSee('Modalidades curriculares no corte (vínculos)')
            ->assertSee('Jornada curricular no corte (vínculos)')->assertSee('Cobertura de marcas no corte (vínculos)')
            ->assertSee('Orientação alimentar: Indisponível - fonte estruturada não disponível')
            ->assertDontSee('Aluno Fictício Sigiloso')->assertDontSee('Observação Fictícia Sigilosa')->assertDontSee('Alergia fictícia a amendoim')
            ->assertDontSee('Instrução alimentar fictícia reservada')->assertDontSee('Amendoim');
        self::assertStringNotContainsString('student_health_alerts', strtolower(implode("\n", $consultas)));
        $consulta = $r->viewData('consulta');
        self::assertSame('2027-07-15', $consulta['corte']);
        self::assertSame(['Alfa Fictícia', 'Zeta Fictícia'], array_column($consulta['indicadores']['escolas'], 'nome_escola'));
        self::assertSame(['valor' => null, 'motivo' => 'grupo_pequeno'], $consulta['indicadores']['escolas'][1]['titularidade']['curriculares_elegiveis']);
        self::assertSame(12, $consulta['indicadores']['escolas'][0]['titularidade']['curriculares_elegiveis']['valor']);
        self::assertNull($consulta['indicadores']['rede']['titularidade']['curriculares_elegiveis']['valor']);
        $json = json_encode($consulta, JSON_THROW_ON_ERROR);
        foreach (['Aluno Fictício Sigiloso', $this->alunoId, 'Alergia fictícia a amendoim', 'Instrução alimentar fictícia reservada', 'alert_text', 'care_instructions', 'allergy'] as $valor) {
            self::assertStringNotContainsString($valor, $json);
        }
        self::assertSame(['valor' => 1, 'motivo' => null], $consulta['indicadores']['escolas'][1]['porcoes']['quantidade_registrada']);
        self::assertSame(['valor' => 0, 'motivo' => null], $consulta['indicadores']['escolas'][1]['porcoes']['slots_zero_confirmado']);
        self::assertSame(['valor' => null, 'motivo' => 'grupo_pequeno'], $consulta['indicadores']['escolas'][1]['sugestao']['presencas_identificadas_pessoas_dia']);
        // Zeros operacionais são válidos. Verificar especificamente a
        // célula protegida, sem proibir os zeros legítimos de dias/slots.
        self::assertMatchesRegularExpression('/<th scope="row">Curriculares elegíveis<\/th><td>Protegido - grupo pequeno<\/td>/u', $r->getContent());
        self::assertDoesNotMatchRegularExpression('/<th scope="row">(?:Curriculares elegíveis|Presenças identificadas \(pessoas-dia\)|Presentes identificados)<\/th><td>0<\/td>/u', $r->getContent());
        $log = $this->tenant(fn () => AuditLog::query()->where('action', 'school_meals.indicators.viewed')->sole());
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
        $tela = $this->get($url)->assertOk()->assertSee('Consultar com a data de hoje')->assertSee('class="acoes-linha"', false);
        $impressao = $this->get($url.'&imprimir=1')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertViewIs('alimentacao.indicadores-print')->assertSee('Imprimir / salvar PDF A4')
            ->assertDontSee('Aluno Fictício Sigiloso')->assertDontSee('Observação Fictícia Sigilosa')->assertDontSee('Alergia fictícia a amendoim')
            ->assertDontSee('Instrução alimentar fictícia reservada')->assertDontSee('Amendoim');
        self::assertSame($tela->viewData('consulta')['indicadores'], $impressao->viewData('consulta')['indicadores']);
        self::assertSame(2, $this->auditorias());
        self::assertStringContainsString('margin:15mm 15mm 15mm 25mm;', file_get_contents(public_path('css/documento-padrao.css')));
        self::assertStringContainsString('size:A4 landscape;', file_get_contents(public_path('css/documento-padrao.css')));
        $this->get(self::URL.'?corte=2027-07-16')->assertOk()->assertSee('Indisponível - corte fora da referência');
    }
}
