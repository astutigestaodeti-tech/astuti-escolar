<?php

namespace Tests\Feature\Academics;

use App\Alfabetizacao\ObservacaoAlfabetizacaoService;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\GestaoRubricasAlfabetizacaoFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class FluxoAlfabetizacaoVersionadaTest extends TwoMunicipalityTestCase
{
    use GestaoRubricasAlfabetizacaoFixtures;

    public function test_gestao_publica_duas_rubricas_escola_registra_revisa_e_retrato_preserva_versoes(): void
    {
        try {
            $this->conferirBaseRubricasVazia();
            $dia = $this->tenantRubricas(fn (Connection $db): string => $db->selectOne("SELECT (clock_timestamp() AT TIME ZONE 'America/Sao_Paulo')::date AS dia")->dia);
            $hoje = Carbon::parse($dia, 'America/Sao_Paulo')->setHour(10);
            $this->travelTo($hoje);
            $inicio = $hoje->copy()->subDays(65)->toDateString();
            $fim = $hoje->copy()->addDays(180)->toDateString();
            $fixture = $this->tenantRubricas(function (Connection $db) use ($inicio, $fim): array {
                return $db->transaction(function () use ($db, $inicio, $fim): array {
                    $ano = (string) Str::uuid();
                    $turma = (string) Str::uuid();
                    $db->table('school_years')->insert([
                        'id' => $ano, 'year' => (int) substr($inicio, 0, 4), 'start_date' => $inicio, 'end_date' => $fim, 'status' => 'active',
                    ]);
                    $periodo = $db->table('academic_periods')->where('school_year_id', $ano)
                        ->where('kind', 'bimestre')->where('number', 1)->sole();
                    $data = Carbon::parse($periodo->starts_on)->addDays(1)->toDateString();
                    $this->assertLessThanOrEqual($periodo->ends_on, $data);
                    $db->table('school_classes')->insert([
                        'id' => $turma, 'school_id' => self::ESCOLA_A1, 'school_year_id' => $ano,
                        'name' => '1º Ano Fictício', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                        'shift' => 'Manhã', 'status' => 'active',
                    ]);
                    $vinculos = [];
                    // 20 registros por versão (cinco por partição de domínio)
                    // e 10 elegíveis sem registro. Nenhuma classificação inferida.
                    for ($i = 0; $i < 50; $i++) {
                        $aluno = (string) Str::uuid();
                        $vinculo = (string) Str::uuid();
                        $vinculos[] = $vinculo;
                        $db->table('students')->insert(['id' => $aluno, 'full_name' => 'Estudante Fictício Fluxo '.$aluno]);
                        $db->table('student_enrollments')->insert([
                            'id' => $vinculo, 'student_id' => $aluno, 'school_id' => self::ESCOLA_A1,
                            'school_year_id' => $ano, 'school_class_id' => $turma, 'started_at' => $inicio, 'status' => 'active',
                        ]);
                        $db->table('enrollment_class_allocations')->insert([
                            'id' => (string) Str::uuid(), 'enrollment_id' => $vinculo, 'school_id' => self::ESCOLA_A1,
                            'school_year_id' => $ano, 'school_class_id' => $turma, 'class_type' => 6, 'class_inep_stage_code' => 14,
                            'valid_from' => $inicio, 'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id,
                            'source' => 'ingresso', 'reason' => 'Fixture fictícia',
                        ]);
                    }

                    return ['ano' => $ano, 'periodo' => $periodo->id, 'data' => $data, 'vinculos' => $vinculos];
                });
            });
            $gestor = $this->contaRubricas('municipal_manager');
            $diretor = $this->contaRubricas('school_director', [self::ESCOLA_A1]);
            $this->entrarRubricas($gestor);
            $v1 = $this->criarRascunhoRubricas();
            $this->incluirNiveisRubricas($v1);
            $this->publicarRubricas($v1);

            $this->entrarRubricas($diretor);
            $request = $this->requestEscola($diretor);
            $original = $this->tenantRubricas(function () use ($request, $fixture, $v1): string {
                $service = app(ObservacaoAlfabetizacaoService::class);
                $original = '';
                foreach (array_slice($fixture['vinculos'], 0, 20) as $i => $vinculo) {
                    [$escrita, $leitura] = [[1, 0], [0, 1], [1, 1], [0, 0]][intdiv($i, 5)];
                    $id = $service->registrar($request, $vinculo, $fixture['periodo'], $v1, $fixture['data'], $i === 0 ? 0 : $escrita, $leitura);
                    if ($i === 0) {
                        $original = $id;
                        $service->revisar($request, $id, 1, $fixture['data'], 1, 0);
                    }
                }

                return $original;
            });
            $this->travel(31)->seconds();
            $this->entrarRubricas($gestor);
            $v2 = $this->criarRascunhoRubricas();
            $this->incluirNiveisRubricas($v2);
            $this->publicarRubricas($v2);
            $this->travel(31)->seconds();
            $this->entrarRubricas($diretor);
            $request = $this->requestEscola($diretor);
            $this->tenantRubricas(function (Connection $db) use ($request, $fixture, $v1, $v2, $original): void {
                $service = app(ObservacaoAlfabetizacaoService::class);
                foreach (array_slice($fixture['vinculos'], 20, 20) as $i => $vinculo) {
                    [$escrita, $leitura] = [[1, 0], [0, 1], [1, 1], [0, 0]][intdiv($i, 5)];
                    $service->registrar($request, $vinculo, $fixture['periodo'], $v2, $fixture['data'], $escrita, $leitura);
                }
                $rows = $db->table(ObservacaoAlfabetizacaoService::TABLE)->where('observation_id', $original)->orderBy('revision')->get();
                self::assertCount(2, $rows);
                self::assertSame([$v1, $v1], $rows->pluck('rubric_version_id')->all());
                self::assertSame([0, 1], $rows->pluck('writing_level_code')->map(fn ($n): int => (int) $n)->all());
                self::assertSame(20, $db->table(ObservacaoAlfabetizacaoService::TABLE)->where('rubric_version_id', $v2)->count());
            });
            $corte = $this->tenantRubricas(fn (Connection $db): string => $db->selectOne("SELECT (max(recorded_at) AT TIME ZONE 'America/Sao_Paulo')::date AS dia FROM literacy_observation_versions")->dia);
            $this->travelTo(Carbon::parse($corte, 'America/Sao_Paulo')->setHour(11));
            $this->entrarRubricas($diretor);
            $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alfabetizacao/indicadores';
            $anterior = $hoje->copy()->subDay()->toDateString();
            $antes = $this->get($url.'?'.http_build_query(['ano' => $fixture['ano'], 'corte' => $anterior]))
                ->assertOk()->assertSee('Nenhuma rubrica publicada até a data de referência');
            self::assertSame([], $antes->viewData('consulta')['indicadores']['versionadas']['rubricas']);
            $tela = $this->get($url.'?'.http_build_query(['ano' => $fixture['ano'], 'corte' => $corte]))
                ->assertOk()->assertSee('rubrica (versão 1)')->assertSee('rubrica (versão 2)')->assertDontSee('Estudante Fictício Fluxo');
            $r = $tela->viewData('consulta')['indicadores'];
            self::assertSame('desconhecido', $r['estado_data_observada']);
            $b = $r['versionadas']['escolas'][0]['etapas'][14]['bimestres'][1];
            self::assertSame(50, $b['elegiveis']['valor']);
            self::assertSame(40, $b['registradas']['valor']);
            self::assertSame(20, $b['rubricas'][1]['registradas']['valor']);
            self::assertSame(20, $b['rubricas'][2]['registradas']['valor']);
            self::assertSame(10, $b['rubricas'][1]['escrita'][1]['valor']);
            self::assertSame(10, $b['rubricas'][2]['escrita'][1]['valor']);
            self::assertSame(40.0, $b['cobertura_escrita_pct']['valor']);
            self::assertArrayNotHasKey('rede', $r['versionadas']);
        } finally {
            $this->travelBack();
            $this->limparRubricas();
        }
    }

    // O PR3 empilhado não contém as rotas do PR1 já integrado em main.
    // Exercitar a escrita escolar pelo serviço real, com o estado do desafio
    // TOTP HTTP (não simular verificação ou desativar a autorização).
    private function requestEscola(User $diretor): Request
    {
        $request = Request::create('/teste-fluxo-alfabetizacao', 'POST');
        $request->setUserResolver(fn (): User => $diretor);
        $request->setLaravelSession($this->app['session.store']);
        $request->attributes->set('astuti.municipality', $this->municipioA);

        return $request;
    }
}
