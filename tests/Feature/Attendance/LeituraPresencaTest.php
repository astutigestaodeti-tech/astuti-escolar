<?php

namespace Tests\Feature\Attendance;

use App\Http\Middleware\ResolveMunicipality;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\InepIdentifier;
use App\Models\Tenant\SchoolCalendarDay;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use App\Presenca\LeituraPresenca;
use App\Security\DevelopmentAdminAccess;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\CensusAllocationFixture;
use Tests\Support\TwoMunicipalityTestCase;

final class LeituraPresencaTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private const URL = '/m/municipio-a/_teste/operador-presenca';

    private const INEP = '000000000123';

    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-06-01 10:00:00'));
        $this->tenant(function (): void {
            $ano = $this->ano(2026);
            $a = $this->turma($ano, self::ESCOLA_A1, 'Turma fictícia A');
            $b = $this->turma($ano, self::ESCOLA_A2, 'Turma fictícia B');
            foreach (['2026-02-03', '2026-03-03'] as $dia) {
                SchoolCalendarDay::query()->create([
                    'id' => (string) Str::uuid(), 'school_year_id' => $ano->id, 'school_id' => null,
                    'date' => $dia, 'kind' => 'event', 'description' => 'Calendário fictício',
                ]);
            }
            $completo = $this->aluno($ano, $a, 'Fictício Completo', '2020-02-01');
            InepIdentifier::query()->create([
                'id' => (string) Str::uuid(), 'kind' => InepIdentifier::STUDENT,
                'entity_id' => $completo, 'inep_code' => self::INEP, 'census_year' => 2026,
                'imported_by' => $this->auditFixtureUser->id,
            ]);
            $parcial = $this->aluno($ano, $a, 'Fictício Parcial', '2021-02-01');
            $quatro = $this->aluno($ano, $a, 'Fictício Quatro', '2022-02-01');
            $mudanca = $this->aluno($ano, $a, 'Fictício Aniversário', '2020-03-15');
            $fora = $this->aluno($ano, $a, 'Fictício Dezoito', '2008-02-01');
            $tres = $this->aluno($ano, $a, 'Fictício Três', '2023-02-01');
            $dezessete = $this->aluno($ano, $a, 'Fictício Dezessete', '2009-02-01');
            $semNascimento = $this->aluno($ano, $a, 'Fictício Sem Data', null);
            $naoLetivo = $this->aluno($ano, $a, 'Fictício Dia Extra', '2018-01-01');
            $outro = $this->aluno($ano, $b, 'Fictício Outra Escola', '2018-01-01');
            foreach (['2026-02-02', '2026-02-09', '2026-02-16', '2026-02-23', '2026-03-02', '2026-03-09', '2026-03-16', '2026-03-23', '2026-03-30'] as $i => $dia) {
                $this->marcar($completo, $a, $dia, $i === 0 ? 'justified' : 'present');
                foreach ([$mudanca, $fora, $tres, $dezessete, $semNascimento, $naoLetivo] as $aluno) {
                    $this->marcar($aluno, $a, $dia, 'present');
                }
                $this->marcar($quatro, $a, $dia, 'absent');
                if ($i === 0) {
                    $this->marcar($parcial, $a, $dia, 'present');
                }
                $this->marcar($outro, $b, $dia, 'present');
            }
            // #420 preserva a marca fora do calendário: a nova fronteira não
            // pode confundir o percentual da projeção com dias letivos.
            $this->marcar($naoLetivo, $a, '2026-02-03', 'absent');
            $anoNovo = $this->ano(2027);
            $turmaNova = $this->turma($anoNovo, self::ESCOLA_A1, 'Turma fictícia nova');
            $this->aluno($anoNovo, $turmaNova, 'Fictício Calendário Desconhecido', '2019-01-01');
        });

        // Rotas exclusivas do ensaio; não há rota nem tela de produção no PR5.
        // A proteção deve funcionar mesmo sem middleware de 2FA na rota.
        Route::get('/m/{municipio}/_teste/operador-presenca/escolas', fn (Request $request) => response()->json(app(LeituraPresenca::class)->escolas($request)))
            ->middleware(['web', 'auth', ResolveMunicipality::class]);
        Route::get('/m/{municipio}/_teste/operador-presenca/lista/{ano}/{periodo}', fn (Request $request, string $municipio, string $ano, string $periodo) => response()->json(
            app(LeituraPresenca::class)->para($request, (int) $ano, (int) $periodo, $request->query('escola'))
        ))->middleware(['web', 'auth', ResolveMunicipality::class]);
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

    private function ano(int $ano): SchoolYear
    {
        return SchoolYear::query()->create([
            'id' => (string) Str::uuid(), 'year' => $ano, 'status' => 'active',
            'start_date' => $ano.'-02-01', 'end_date' => $ano.'-12-15',
        ]);
    }

    private function turma(SchoolYear $ano, string $escola, string $nome): SchoolClass
    {
        $turma = SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $ano->id,
            'name' => $nome, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
        SchoolClassCensus::query()->create([
            'school_class_id' => $turma->id, 'inep_stage_code' => 14, 'class_type' => 6,
            'schedule_monday' => '07:00-11:00',
        ]);

        return $turma;
    }

    private function aluno(SchoolYear $ano, SchoolClass $turma, string $nome, ?string $nascimento): string
    {
        $aluno = Student::query()->create([
            'id' => (string) Str::uuid(), 'full_name' => $nome, 'birth_date' => $nascimento,
            'race_color' => 'parda', 'residence_zone' => 'urban', 'sex' => 'female',
        ]);
        $matricula = StudentEnrollment::query()->create([
            'id' => (string) Str::uuid(), 'student_id' => $aluno->id, 'school_id' => $turma->school_id,
            'school_year_id' => $ano->id, 'school_class_id' => $turma->id,
            'started_at' => $ano->year.'-02-01', 'status' => 'active',
        ]);
        CensusAllocationFixture::add($matricula, $turma, 14, inicio: $ano->year.'-02-01');
        $this->ids[] = $aluno->id;
        $this->ids[] = $matricula->id;

        return $aluno->id;
    }

    private function marcar(string $aluno, SchoolClass $turma, string $dia, string $estado): void
    {
        $sessao = AttendanceSession::query()->firstOrCreate(['school_class_id' => $turma->id, 'attendance_date' => $dia], [
            'id' => (string) Str::uuid(), 'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(),
        ]);
        AttendanceMark::query()->create([
            'id' => (string) Str::uuid(), 'attendance_session_id' => $sessao->id,
            'student_id' => $aluno, 'status' => $estado,
        ]);
    }

    private function usuario(string $papel, array $escolas = [], bool $confirmar = true): User
    {
        $usuario = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($usuario, $this->municipioA, $papel, $escolas);
        $usuario->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($usuario);
        if ($confirmar) {
            $this->post('/seguranca/segundo-fator/desafio', [
                'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
            ])->assertRedirect();
        }

        return $usuario;
    }

    private function lista(?string $escola = self::ESCOLA_A1, int $ano = 2026, int $periodo = 1): string
    {
        return self::URL.'/lista/'.$ano.'/'.$periodo.($escola === null ? '' : '?escola='.$escola);
    }

    private function eventos(): int
    {
        return $this->tenant(fn (): int => AuditLog::query()->where('action', 'presenca.lista.viewed')->count());
    }

    public function test_perfis_autorizados_e_auditoria_sem_dados_nominais(): void
    {
        foreach (['school_director', 'school_secretary'] as $papel) {
            $usuario = $this->usuario($papel, [self::ESCOLA_A1]);
            $this->getJson(self::URL.'/escolas')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', self::ESCOLA_A1);
            $resposta = $this->getJson($this->lista())->assertOk()->assertJsonCount(1, 'escolas')
                ->assertJsonPath('escolas.0.escola', self::ESCOLA_A1)->assertJsonCount(9, 'escolas.0.linhas');
            $resposta->assertDontSee('Fictício Outra Escola');
            foreach ($resposta->json('escolas.0.linhas') as $linha) {
                $this->assertSame(['nome', 'codigo_inep', 'turma', 'motivo', 'frequencias'], array_keys($linha));
                foreach ($linha['frequencias'] as $frequencia) {
                    $this->assertSame(['mes', 'percentual', 'motivo'], array_keys($frequencia));
                }
            }
            foreach ([...$this->ids, '"nis"', '"beneficio"', '"renda"', '"race_color"', '"birth_date"', '"sex"', '"deficiencia"', '"saude"', '"justificadas"', '"pendencias"', '"matricula"', 'parda', 'urban'] as $proibido) {
                $this->assertStringNotContainsString($proibido, $resposta->getContent());
            }
            $log = $this->tenant(fn () => AuditLog::query()->where('action', 'presenca.lista.viewed')->where('user_id', $usuario->id)->sole());
            $this->assertNull($log->before);
            $esperado = ['school_id' => self::ESCOLA_A1, 'exercicio' => 2026, 'periodo' => 1, 'quantidade_linhas' => 9];
            $after = $log->after;
            ksort($esperado);
            ksort($after);
            $this->assertSame($esperado, $after);
        }
        $gestor = $this->usuario('municipal_manager');
        $this->getJson(self::URL.'/escolas')->assertOk()->assertJsonCount(2);
        $rede = $this->getJson($this->lista(null))->assertOk()->assertJsonCount(2, 'escolas')->json('escolas');
        $grupos = collect($rede)->keyBy('escola');
        $this->assertCount(9, $grupos[self::ESCOLA_A1]['linhas']);
        $this->assertCount(1, $grupos[self::ESCOLA_A2]['linhas']);
        $this->assertSame('Fictício Outra Escola', $grupos[self::ESCOLA_A2]['linhas'][0]['nome']);
        $this->assertSame(4, $this->eventos());
        $this->assertSame(2, $this->tenant(fn () => AuditLog::query()->where('action', 'presenca.lista.viewed')->where('user_id', $gestor->id)->count()));
    }

    public function test_perfis_negados_e_escopo_nao_herdam_outros_vinculos(): void
    {
        foreach (['teacher', 'school_coordinator'] as $papel) {
            $this->usuario($papel, [self::ESCOLA_A1]);
            $this->getJson(self::URL.'/escolas')->assertForbidden();
            $this->getJson($this->lista())->assertForbidden();
            $this->getJson($this->lista(null))->assertForbidden();
        }
        foreach (['school_secretary', 'school_director'] as $papel) {
            $usuario = $this->usuario($papel, [self::ESCOLA_A1]);
            $this->vincular($usuario, $this->municipioA, 'teacher', [self::ESCOLA_A2]);
            $this->getJson(self::URL.'/escolas')->assertOk()->assertJsonCount(1);
            $this->getJson($this->lista(self::ESCOLA_A2))->assertForbidden();
            $this->getJson($this->lista(null))->assertForbidden();
        }
        $this->assertSame(0, $this->eventos());
    }

    public function test_confirmacao_e_recencia_sao_guardas_distintas(): void
    {
        $this->usuario('school_secretary', [self::ESCOLA_A1], confirmar: false);
        $this->getJson(self::URL.'/escolas')->assertForbidden();
        $this->getJson($this->lista())->assertForbidden();
        $this->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
        $this->travel(16)->minutes();
        $this->getJson(self::URL.'/escolas')->assertOk();
        $this->getJson($this->lista())->assertForbidden();
        $this->getJson($this->lista(ano: 2027))->assertForbidden();
        $this->assertSame(0, $this->eventos());
    }

    public function test_bypass_de_desenvolvimento_nao_autoriza_leitura(): void
    {
        $usuario = $this->criarUsuario('admin@usuarios.astuti.invalid');
        $this->vincular($usuario, $this->municipioA, 'municipal_manager');
        $usuario->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $expira = now()->addHour()->getTimestamp();
        app()->detectEnvironment(fn () => 'local');
        config()->set('app.env', 'local');
        config()->set('auth.development_admin', ['enabled' => true, 'ip' => '8.8.4.4', 'expires_at' => (string) $expira]);
        try {
            $this->actingAs($usuario)->withServerVariables(['REMOTE_ADDR' => '8.8.4.4', 'HTTPS' => 'on'])
                ->withSession([DevelopmentAdminAccess::SESSION_KEY => [
                    'user_id' => $usuario->id, 'ip' => '8.8.4.4', 'expires_at' => $expira, 'started_at' => now()->getTimestamp(),
                ]]);
            $this->getJson('https://localhost'.self::URL.'/escolas')->assertForbidden();
            $this->getJson('https://localhost'.$this->lista())->assertForbidden();
            $this->assertSame(0, $this->eventos());
        } finally {
            app()->detectEnvironment(fn () => 'testing');
            config()->set('app.env', 'testing');
        }
    }

    public function test_percentuais_mensais_e_bloqueios_de_cobertura_e_faixa(): void
    {
        $this->usuario('municipal_manager');
        $dados = $this->getJson($this->lista())->assertOk()
            ->assertJsonPath('estado_calendario', 'oficial')->assertJsonPath('natureza_percentual', 'frequencia_diaria_local')
            ->assertJsonPath('meses', [2, 3])->json('escolas.0.linhas');
        $linhas = collect($dados)->keyBy('nome');
        $completo = $linhas['Fictício Completo'];
        $this->assertSame(self::INEP, $completo['codigo_inep']);
        $this->assertSame('Turma fictícia A', $completo['turma']);
        $this->assertSame([['mes' => 2, 'percentual' => 75, 'motivo' => null], ['mes' => 3, 'percentual' => 100, 'motivo' => null]], $completo['frequencias']);
        $this->assertNull($linhas['Fictício Quatro']['codigo_inep']);
        $this->assertSame(0, $linhas['Fictício Quatro']['frequencias'][0]['percentual']);
        $this->assertSame(100, $linhas['Fictício Dezessete']['frequencias'][0]['percentual']);
        foreach (['Fictício Parcial' => 'cobertura_parcial', 'Fictício Aniversário' => 'pendencia', 'Fictício Dezoito' => 'fora_faixa_etaria', 'Fictício Três' => 'fora_faixa_etaria', 'Fictício Sem Data' => 'pendencia'] as $nome => $motivo) {
            foreach ($linhas[$nome]['frequencias'] as $frequencia) {
                $this->assertNull($frequencia['percentual']);
                $this->assertSame($motivo, $frequencia['motivo']);
            }
        }
        $this->assertSame(['mes' => 2, 'percentual' => null, 'motivo' => 'pendencia'], $linhas['Fictício Dia Extra']['frequencias'][0]);
    }

    public function test_calendario_desconhecido_nao_inventa_meses_nem_percentual(): void
    {
        $this->usuario('school_director', [self::ESCOLA_A1]);
        $dados = $this->getJson($this->lista(ano: 2027))->assertOk()
            ->assertJsonPath('estado_calendario', 'desconhecido')->assertJsonPath('meses', [])
            ->assertJsonCount(1, 'escolas.0.linhas')->json('escolas.0.linhas.0');
        $this->assertSame([
            'nome' => 'Fictício Calendário Desconhecido', 'codigo_inep' => null, 'turma' => null,
            'motivo' => 'calendario_desconhecido', 'frequencias' => [],
        ], $dados);
        $this->assertSame(1, $this->eventos());
    }
}
