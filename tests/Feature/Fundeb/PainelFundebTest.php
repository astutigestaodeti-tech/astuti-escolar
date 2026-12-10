<?php

namespace Tests\Feature\Fundeb;

use App\Fundeb\FontesOficiais;
use App\Fundeb\MatriculasPonderadas;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolCensus;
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

final class PainelFundebTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private const URL = '/m/municipio-a/equidade-vaar';

    private SchoolYear $ano;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-15 15:00:00'));
        $this->tenant(function (): void {
            $this->ano = SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2026,
                'start_date' => '2026-02-01', 'end_date' => '2026-12-18', 'status' => 'active',
            ]);
            foreach ([self::ESCOLA_A1 => 'Zeta Fictícia', self::ESCOLA_A2 => 'Alfa Fictícia'] as $id => $nome) {
                $escola = School::query()->findOrFail($id);
                $escola->name = $nome;
                $escola->save();
                SchoolCensus::query()->create([
                    'school_id' => $id, 'operating_status' => 1, 'administrative_dependency' => 3,
                    'location_zone' => 1, 'differentiated_location' => 7,
                ]);
                $this->matriculas($id, 14, 6);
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

    private function matriculas(string $escola, int $etapa, int $n, ?float $horas = 4): void
    {
        $turma = SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $this->ano->id,
            'name' => 'Turma fictícia '.Str::uuid(), 'stage' => 'Ensino Fundamental',
            'modality' => 'Regular', 'shift' => 'Manhã', 'daily_hours' => $horas, 'status' => 'active',
        ]);
        SchoolClassCensus::query()->create([
            'school_class_id' => $turma->id, 'class_type' => 6, 'inep_stage_code' => $etapa,
        ]);
        for ($i = 0; $i < $n; $i++) {
            $aluno = Student::query()->create([
                'id' => (string) Str::uuid(), 'full_name' => 'Aluno sigiloso fictício '.Str::uuid(),
            ]);
            $m = StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $this->ano->id,
                'student_id' => $aluno->id, 'school_class_id' => $turma->id,
                'started_at' => '2026-02-01', 'status' => 'active',
            ]);
            CensusAllocationFixture::add($m, $turma, $etapa, inicio: '2026-02-01');
        }
    }

    private function login(string $papel = 'municipal_manager', array $escolas = []): void
    {
        $usuario = $this->criarUsuario(Str::uuid().'@example.invalid');
        $this->vincular($usuario, $this->municipioA, $papel, $escolas);
        $usuario->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($usuario)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
    }

    public function test_gestao_fontes_minimos_nacionais_somas_e_auditoria(): void
    {
        $this->login();
        $this->get(self::URL.'?ano=2026')->assertOk()->assertSee('Fundeb: matrículas ponderadas')->assertSee('Indicadores de equidade');
        $response = $this->get(self::URL.'?ano=2026&fundeb=1&ano_fundeb=2026')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee(MatriculasPonderadas::ROTULO)
            ->assertSee('R$ 6.030,44')->assertSee('R$ 10.192,38')
            ->assertSee('12,000000')->assertSee('Fundamental parcial, anos iniciais')
            ->assertSee('Condicionalidades I a V do VAAR')
            ->assertDontSee('66.023.544.611,06')->assertDontSee('72.365,28')
            ->assertDontSee('Aluno sigiloso fictício');
        $f = $response->viewData('fundeb');
        self::assertSame(['Alfa Fictícia', 'Zeta Fictícia'], array_column($f['escolas'], 'nome_escola'));
        self::assertTrue($f['projetada_para_divulgacao']);
        self::assertSame('12.000000', $f['rede']['vaaf']['valor']);
        self::assertSame('12.000000', $f['rede']['vaat']['valor']);
        self::assertNotEmpty($f['fontes']);
        $json = json_encode($f, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::ESCOLA_A1, $json);
        self::assertStringNotContainsString('centavos', $json);
        $log = $this->tenant(fn () => AuditLog::query()->where('action', 'fundeb.ponderadas.viewed')->sole());
        $chaves = array_keys($log->after);
        sort($chaves);
        self::assertSame(['ano', 'escopo', 'estado', 'formato', 'referencia', 'revisao'], $chaves);
        self::assertSame('painel', $log->after['formato']);
    }

    public function test_grupo_pequeno_protegido_na_tela_e_impressao_sem_soma_reconstruivel(): void
    {
        $this->tenant(function (): void {
            $this->matriculas(self::ESCOLA_A1, 19, 2);
            $this->matriculas(self::ESCOLA_A2, 14, 2, null);
        });
        $this->login();
        $response = $this->get(self::URL.'?fundeb=1&ano_fundeb=2026')->assertOk()->assertSee('Protegido');
        $f = $response->viewData('fundeb');
        self::assertNull($f['rede']['vaaf']['valor']);
        self::assertNull($f['escolas'][1]['vaaf']['valor']);
        self::assertNull($f['escolas'][1]['segmentos'][1]['matriculas']['valor']);
        self::assertNull($f['escolas'][0]['pendencias']['sem_jornada']['valor']);
        self::assertNull($f['rede']['pendencias']['sem_jornada']['valor']);
        $print = $this->get(self::URL.'?imprimir_fundeb=1&ano_fundeb=2026')->assertOk()
            ->assertViewIs('equity.fundeb-print')->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Imprimir / salvar PDF A4')->assertSee('Protegido')
            ->assertSeeInOrder(['Alfa Fictícia', 'Zeta Fictícia'])
            ->assertDontSee('Condicionalidades I a V do VAAR');
        self::assertSame($f, $print->viewData('fundeb'));
        self::assertStringContainsString('margin:20mm 20mm 20mm 30mm;', file_get_contents(public_path('css/documento-padrao.css')));
        self::assertStringContainsString('size:A4 landscape;', file_get_contents(public_path('css/documento-padrao.css')));
        self::assertSame(2, $this->tenant(fn () => AuditLog::query()->where('action', 'fundeb.ponderadas.viewed')->count()));
    }

    public function test_direcao_nao_ve_nem_consulta_nem_imprime(): void
    {
        $this->login('school_director', [self::ESCOLA_A1]);
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/equidade-vaar';
        $this->get($url)->assertOk()->assertDontSee('Fundeb: matrículas ponderadas');
        $this->get($url.'?fundeb=1&ano_fundeb=2026')->assertForbidden();
        $this->get($url.'?imprimir_fundeb=1&ano_fundeb=2026')->assertForbidden();
        $this->get(self::URL.'?fundeb=1')->assertForbidden();
        self::assertSame(0, $this->tenant(fn () => AuditLog::query()->where('action', 'fundeb.ponderadas.viewed')->count()));
    }

    public function test_segundo_fator_expirado_redireciona_inclusive_impressao(): void
    {
        $this->login();
        $this->travel(16)->minutes();
        $this->get(self::URL.'?fundeb=1&ano_fundeb=2026')->assertRedirect(route('two-factor.challenge'));
        $this->get(self::URL.'?imprimir_fundeb=1&ano_fundeb=2026')->assertRedirect(route('two-factor.challenge'));
        self::assertSame(0, $this->tenant(fn () => AuditLog::query()->where('action', 'fundeb.ponderadas.viewed')->count()));
    }

    public function test_2027_desconhecido_sem_ano_letivo_e_sem_minimos(): void
    {
        $this->login();
        $response = $this->get(self::URL.'?fundeb=1&ano_fundeb=2027')->assertOk()
            ->assertSee('Desconhecido')->assertDontSee('R$ 6.030,44')->assertDontSee('R$ 10.192,38');
        $f = $response->viewData('fundeb');
        self::assertSame('desconhecido', $f['estado']);
        self::assertSame(['vaaf_min' => null, 'vaat_min' => null], $f['minimos']);
        self::assertNull($f['rede']);
        self::assertTrue($f['fatores_publicados']);
    }

    public function test_2027_sem_fatores_sinteticos_avisa_sem_soma(): void
    {
        $catalogo = (new FontesOficiais)->carregar(2027);
        $catalogo['fatores'] = [];
        $dir = sys_get_temp_dir().'/astuti-painel-fundeb-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($dir, 0700));
        $arquivo = $dir.'/2027.json';
        try {
            self::assertNotFalse(file_put_contents($arquivo, json_encode($catalogo, JSON_THROW_ON_ERROR)));
            $this->app->instance(FontesOficiais::class, new FontesOficiais($dir));
            $this->login();
            $this->get(self::URL.'?fundeb=1&ano_fundeb=2027')->assertOk()
                ->assertSee('Desconhecido: fatores do exercício não publicados no catálogo. Não representa zero.');
        } finally {
            if (is_file($arquivo)) {
                unlink($arquivo);
            }
            rmdir($dir);
        }
    }
}
