<?php

namespace Tests\Feature\Equity;

use App\Equity\LeituraProtegidaEquidade;
use App\Http\Middleware\ResolveMunicipality;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use App\Security\DevelopmentAdminAccess;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\CensusAllocationFixture;
use Tests\Support\TwoMunicipalityTestCase;

final class LeituraProtegidaEquidadeTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private const URL = '/m/municipio-a/equidade-vaar';

    private const SERVICO = '/m/municipio-a/_teste/equidade-protegida/';

    private string $aluno;

    private string $matricula;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-10-15 15:00:00'));
        $this->tenant(function (): void {
            $ano = SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2027,
                'start_date' => '2027-02-01', 'end_date' => '2027-12-15', 'status' => 'active',
            ]);
            $turma = SchoolClass::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $ano->id,
                'name' => 'Turma fictícia', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                'shift' => 'Manhã', 'status' => 'active',
            ]);
            SchoolClassCensus::query()->create([
                'school_class_id' => $turma->id, 'inep_stage_code' => 14, 'class_type' => 6,
                'schedule_monday' => '07:00-11:00',
            ]);
            $aluno = Student::query()->create([
                'id' => (string) Str::uuid(), 'full_name' => 'Aluno fictício protegido', 'race_color' => 'parda',
            ]);
            $matricula = StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $aluno->id, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $ano->id, 'school_class_id' => $turma->id,
                'started_at' => '2027-02-01', 'status' => 'active',
            ]);
            CensusAllocationFixture::add($matricula, $turma, 14, inicio: '2027-02-01');
            $this->aluno = $aluno->id;
            $this->matricula = $matricula->id;
        });

        // Rota exclusiva do ensaio: a aplicação ainda não consome o serviço.
        // Sem middleware recente aqui, para provar também a guarda do serviço.
        Route::get('/m/{municipio}/_teste/equidade-protegida/{indicador}', function (Request $request, string $municipio, string $indicador) {
            $referencia = $indicador === 'frequencia' ? 5 : '2027-05-26';

            return response()->json(app(LeituraProtegidaEquidade::class)->para($request, $indicador, 2027, $referencia, $request->query('escola')));
        })->middleware(['web', 'auth', ResolveMunicipality::class]);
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

    private function usuario(string $papel, array $escolas = [], bool $confirmar = true): User
    {
        $user = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $papel, $escolas);
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user);
        if ($confirmar) {
            $this->post('/seguranca/segundo-fator/desafio', [
                'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
            ])->assertRedirect();
        }

        return $user;
    }

    private function eventos(): int
    {
        return $this->tenant(fn (): int => AuditLog::query()->where('action', 'equity.indicators.viewed')->count());
    }

    public function test_gets_exigem_confirmacao_recente_e_servico_nao_calcula_sem_ela(): void
    {
        $user = $this->usuario('municipal_manager', confirmar: false);
        $urls = [self::URL, '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/equidade-vaar', self::URL.'/condicionalidades/1/documento?ano=2027'];
        foreach ($urls as $url) {
            $this->get($url)->assertRedirect(route('two-factor.challenge'));
        }
        $this->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
        $this->get(self::URL)->assertOk();
        $this->travel(16)->minutes();
        foreach ($urls as $url) {
            $this->get($url)->assertRedirect(route('two-factor.challenge'));
        }
        $this->getJson(self::SERVICO.'universo')->assertForbidden();
        $this->assertSame(0, $this->eventos());
        $this->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
        $this->get(self::URL)->assertOk();
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/equidade-vaar')->assertOk();
        $this->get(self::URL.'/condicionalidades/1/documento?ano=2027')->assertNotFound();
        $this->assertSame($user->id, auth()->id());
    }

    public function test_direcao_so_consulta_propria_escola_e_secretaria_nao_ganha_acesso(): void
    {
        $this->usuario('school_director', [self::ESCOLA_A1]);
        $this->get(self::URL)->assertForbidden();
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A2.'/equidade-vaar')->assertForbidden();
        $this->get(self::URL.'/condicionalidades/1/documento?ano=2027')->assertForbidden();
        $this->getJson(self::SERVICO.'universo')->assertForbidden();
        $this->getJson(self::SERVICO.'universo?escola='.self::ESCOLA_A2)->assertForbidden();
        $this->assertSame(0, $this->eventos());
        $this->getJson(self::SERVICO.'universo?escola='.self::ESCOLA_A1)
            ->assertOk()->assertJsonPath('projetada_para_divulgacao', true)
            ->assertJsonPath('escopo', 'escola')->assertJsonCount(1, 'escolas')->assertJsonMissingPath('rede');
        $this->assertSame(1, $this->eventos());
        $this->usuario('school_secretary', [self::ESCOLA_A1]);
        $this->getJson(self::SERVICO.'universo?escola='.self::ESCOLA_A1)->assertForbidden();
        $this->assertSame(1, $this->eventos());
    }

    public function test_gestao_recebe_os_quatro_indicadores_apenas_projetados_e_auditoria_minima(): void
    {
        $user = $this->usuario('municipal_manager');
        foreach (['universo', 'frequencia', 'desempenho', 'cobertura'] as $indicador) {
            $resposta = $this->getJson(self::SERVICO.$indicador)->assertOk()
                ->assertJsonPath('projetada_para_divulgacao', true)->assertJsonPath('escopo', 'rede')
                ->assertJsonCount(2, 'escolas')->assertJsonMissingPath('exige_projecao_de_divulgacao')
                ->assertJsonMissingPath('uso_interno')->assertJsonPath('escolas.0.total.valor', null);
            $dados = $resposta->json();
            foreach ([$this->aluno, $this->matricula, self::ESCOLA_A1, self::ESCOLA_A2, 'Aluno fictício protegido', '"aluno"', '"matricula"', '"nome"', 'student_id', 'enrollment_id'] as $proibido) {
                $this->assertStringNotContainsString($proibido, $resposta->getContent());
            }
            $log = $this->tenant(fn () => AuditLog::query()->where('action', 'equity.indicators.viewed')
                ->where('after->indicador', $indicador)->sole());
            $this->assertSame($user->id, $log->user_id);
            $this->assertNull($log->before);
            $this->assertNull($log->auditable_id);
            $contagem = 0;
            array_walk_recursive($dados, function ($valor, $chave) use (&$contagem): void {
                if ($chave === 'motivo' && in_array($valor, ['grupo_pequeno', 'supressao_complementar'], true)) {
                    $contagem++;
                }
            });
            $this->assertGreaterThan(0, $contagem);
            $esperado = ['escopo' => 'rede', 'ano' => 2027,
                ...($indicador === 'frequencia' ? ['mes' => 5] : ['referencia' => '2027-05-26']),
                'indicador' => $indicador, 'celulas_suprimidas' => $contagem];
            // JSONB não garante ordem das chaves; nenhum campo extra é aceito.
            $after = $log->after;
            ksort($esperado);
            ksort($after);
            $this->assertSame($esperado, $after);
        }
        $this->assertSame(4, $this->eventos());
    }

    public function test_excecao_local_nao_substitui_confirmacao_real_nas_tres_consultas(): void
    {
        $user = $this->criarUsuario('admin@usuarios.astuti.invalid');
        $this->vincular($user, $this->municipioA, 'municipal_manager');
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $expira = now()->addHour()->getTimestamp();
        app()->detectEnvironment(fn () => 'local');
        config()->set('app.env', 'local');
        config()->set('auth.development_admin', ['enabled' => true, 'ip' => '8.8.4.4', 'expires_at' => (string) $expira]);
        try {
            $this->actingAs($user)->withServerVariables(['REMOTE_ADDR' => '8.8.4.4', 'HTTPS' => 'on'])
                ->withSession([DevelopmentAdminAccess::SESSION_KEY => [
                    'user_id' => $user->id, 'ip' => '8.8.4.4', 'expires_at' => $expira, 'started_at' => now()->getTimestamp(),
                ]]);
            $this->get('https://localhost/m/municipio-a/escolas')->assertOk();
            foreach ([self::URL, '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/equidade-vaar', self::URL.'/condicionalidades/1/documento?ano=2027'] as $url) {
                $this->get('https://localhost'.$url)->assertRedirect(route('two-factor.challenge'));
            }
            $this->getJson('https://localhost'.self::SERVICO.'universo')->assertForbidden();
            $this->assertSame(0, $this->eventos());
        } finally {
            app()->detectEnvironment(fn () => 'testing');
            config()->set('app.env', 'testing');
        }
    }
}
