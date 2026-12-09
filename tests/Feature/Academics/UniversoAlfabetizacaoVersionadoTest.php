<?php

namespace Tests\Feature\Academics;

use App\Alfabetizacao\ObservacaoAlfabetizacaoService;
use App\Alfabetizacao\RubricaAlfabetizacaoService;
use App\Alfabetizacao\SelecaoObservacoesAlfabetizacao;
use App\Alfabetizacao\UniversoAlfabetizacao;
use App\Models\Tenant\SchoolYear;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

final class UniversoAlfabetizacaoVersionadoTest extends TwoMunicipalityTestCase
{
    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, fn () => $callback(DB::connection('tenant')));
    }

    public function test_selecao_sql_respeita_limite_civil_e_revisao_conhecida_antes_da_data_observada(): void
    {
        $this->tenant(function (Connection $db): void {
            // Fonte sintética SQL para testar dias distintos sem adulterar
            // recorded_at nem desativar gatilhos da tabela imutável.
            // a: revisão à meia-noite corrige a data para antes de b;
            // c: revisão invalida a cabeça, não pode ressuscitar o original;
            // d/e: duas cabeças empatadas, a consulta não escolhe o maior código.
            $origem = $db->query()->fromRaw(<<<'SQL'
                (VALUES
                    ('a', 1, 'p', 1, '2026-03-10'::date, '2026-03-10 23:59:59.999999-03'::timestamptz, 1, true),
                    ('a', 2, 'p', 1, '2026-03-03'::date, '2026-03-11 00:00:00-03'::timestamptz, 9, true),
                    ('b', 1, 'p', 1, '2026-03-07'::date, '2026-03-08 11:00:00-03'::timestamptz, 2, true),
                    ('c', 1, 'q', 1, '2026-03-04'::date, '2026-03-05 10:00:00-03'::timestamptz, 4, true),
                    ('c', 2, 'q', 1, '2026-03-05'::date, '2026-03-11 00:01:00-03'::timestamptz, 8, false),
                    ('d', 1, 's', 1, '2026-03-09'::date, '2026-03-10 10:00:00-03'::timestamptz, 1, true),
                    ('e', 1, 's', 1, '2026-03-09'::date, '2026-03-10 11:00:00-03'::timestamptz, 9, true),
                    ('f', 1, 'p', 2, '2026-04-01'::date, '2026-04-02 10:00:00-03'::timestamptz, 1, true)
                ) AS fonte(observation_id, revision, enrollment_id, term, observed_on, recorded_at, writing_level_code, valida)
                SQL);
            $selecionar = function (string $limite) use ($db, $origem) {
                $cabecas = SelecaoObservacoesAlfabetizacao::ultimasRevisoes(clone $origem, $limite);
                $candidatas = $db->query()->fromSub($cabecas, 'o')->select('o.*')
                    ->selectRaw("CASE WHEN NOT valida THEN 'alocacao_da_observacao_nao_comprovada' END AS motivo");

                return SelecaoObservacoesAlfabetizacao::maisRecentes($candidatas)
                    ->orderBy('observation_id')->get()->groupBy('enrollment_id');
            };
            $antes = $selecionar('2026-03-11 00:00:00-03');
            self::assertSame('a', $antes['p']->sole()->observation_id);
            self::assertSame(1, (int) $antes['p']->sole()->revision);
            self::assertSame(1, (int) $antes['p']->sole()->writing_level_code);
            self::assertSame(1, (int) $antes['q']->sole()->revision);
            self::assertNull($antes['q']->sole()->motivo);
            self::assertSame(['d', 'e'], $antes['s']->pluck('observation_id')->all());

            $depois = $selecionar('2026-03-12 00:00:00-03');
            self::assertSame('b', $depois['p']->sole()->observation_id);
            self::assertSame(2, (int) $depois['p']->sole()->writing_level_code);
            self::assertSame(2, (int) $depois['q']->sole()->revision);
            self::assertSame('alocacao_da_observacao_nao_comprovada', $depois['q']->sole()->motivo);
            self::assertSame(['d', 'e'], $depois['s']->pluck('observation_id')->all());

            $outroBimestre = $selecionar('2026-04-03 00:00:00-03');
            self::assertSame(['b', 'f'], $outroBimestre['p']->pluck('observation_id')->all());
        });
    }

    public function test_universo_real_separa_rubricas_legado_dominios_e_transferencia_sem_ids(): void
    {
        $this->tenant(function (Connection $db): void {
            // Datas relativas ao relógio REAL do PostgreSQL: a 000087
            // define recorded_at e published_at no trigger. Não retrodatá-los.
            $dia = Carbon::parse($db->selectOne("SELECT (clock_timestamp() AT TIME ZONE 'America/Sao_Paulo')::date AS dia")->dia, 'America/Sao_Paulo');
            $inicio = $dia->copy()->subDays(65);
            $fim = $dia->copy()->addDays(180);
            $this->travelTo($dia->copy()->setHour(12));
            try {
                $fixture = $db->transaction(function () use ($db, $inicio, $fim): array {
                    foreach ([ObservacaoAlfabetizacaoService::TABLE, RubricaAlfabetizacaoService::LEVELS, RubricaAlfabetizacaoService::VERSIONS] as $table) {
                        self::assertSame(0, $db->table($table)->count());
                    }
                    $ano = (string) Str::uuid();
                    $db->table('school_years')->insert([
                        'id' => $ano, 'year' => (int) $inicio->year, 'start_date' => $inicio->toDateString(),
                        'end_date' => $fim->toDateString(), 'status' => 'active',
                    ]);
                    $periodo = $db->table('academic_periods')->where('school_year_id', $ano)
                        ->where('kind', 'bimestre')->where('number', 1)->sole();
                    $datas = [];
                    foreach ([1, 2, 3, 4, 5, 10] as $d) {
                        $datas[$d] = Carbon::parse($periodo->starts_on)->addDays($d)->toDateString();
                    }
                    self::assertLessThanOrEqual($periodo->ends_on, $datas[10]);
                    $turma = $this->turma($db, $ano, self::ESCOLA_A1);
                    $outra = $this->turma($db, $ano, self::ESCOLA_A2);
                    $entradas = [];
                    foreach (range(1, 5) as $n) {
                        $entradas[] = $this->vinculo($db, $ano, $turma, self::ESCOLA_A1, $inicio->toDateString());
                    }
                    $origem = $this->vinculo($db, $ano, $turma, self::ESCOLA_A1, $inicio->toDateString(), fim: $datas[10]);
                    $destino = $this->vinculo($db, $ano, $outra, self::ESCOLA_A2, $datas[10], $origem['student_id']);
                    $rubrica1 = $this->rubrica($db, 1, [1, 9]);
                    $rubrica2 = $this->rubrica($db, 2, [2, 9]);
                    $rubrica3 = $this->rubrica($db, 3, [3]);
                    $rascunho = $this->rubrica($db, 4, [4], false);
                    [$a, $b, $c, , $e] = $entradas;
                    $id = $this->observacao($db, $a, $periodo->id, $rubrica1, $datas[1], 9, 9);
                    $maisRecente = $this->observacao($db, $a, $periodo->id, $rubrica1, $datas[3], 1, 0);
                    // Gravação posterior com data observada anterior e nível maior.
                    $this->observacao($db, $a, $periodo->id, $rubrica1, $datas[2], 9, 9);
                    $this->observacao($db, $b, $periodo->id, $rubrica1, $datas[1], 9, 9);
                    $this->observacao($db, $b, $periodo->id, $rubrica2, $datas[4], 0, 2);
                    $this->observacao($db, $c, $periodo->id, $rubrica1, $datas[1], 0, 0);
                    $this->observacao($db, $origem, $periodo->id, $rubrica1, $datas[1], 9, 9);
                    $raiz1 = $this->observacao($db, $e, $periodo->id, $rubrica1, $datas[1], 1, 1);
                    $this->observacao($db, $e, $periodo->id, $rubrica1, $datas[2], 9, 9);
                    // O serviço de escrita recusaria a data já utilizada. O
                    // schema permite a colisão em revisão; leitura deve falhar
                    // fechada mesmo diante desse estado criado por DML direto.
                    $this->observacao($db, $e, $periodo->id, $rubrica1, $datas[2], 1, 1, $raiz1);
                    $legacy = (string) Str::uuid();
                    $db->table('literacy_assessments')->insert([
                        'id' => $legacy, 'school_class_id' => $turma, 'student_enrollment_id' => $a['id'],
                        'term' => 1, 'writing' => 'alphabetic', 'reading' => 'words',
                        'recorded_by' => $this->auditFixtureUser->id, 'updated_by' => $this->auditFixtureUser->id,
                        'created_at' => $datas[1].' 10:00:00', 'updated_at' => $datas[1].' 10:00:00',
                    ]);

                    return compact('ano', 'turma', 'outra', 'entradas', 'origem', 'destino', 'rubrica1', 'rubrica2',
                        'rubrica3', 'rascunho', 'id', 'maisRecente', 'legacy', 'periodo', 'datas');
                });

                $ano = SchoolYear::query()->findOrFail($fixture['ano']);
                $leitura = fn (string $corte, array $escolas = [self::ESCOLA_A1, self::ESCOLA_A2]): array => app(UniversoAlfabetizacao::class)->para($escolas, $ano, $corte);
                $antes = $leitura($dia->copy()->subDay()->toDateString());
                self::assertSame([], $antes['versionadas']['rubricas']);
                self::assertSame(0, $antes['versionadas']['rede']['etapas'][14]['bimestres'][1]['registradas']);
                self::assertSame(1, $antes['rede']['etapas'][14]['bimestres'][1]['avaliadas']);
                // A última data real de gravação é a referência, inclusive
                // se a fixture atravessar a meia-noite civil do servidor.
                $corte = $db->selectOne("SELECT (max(recorded_at) AT TIME ZONE 'America/Sao_Paulo')::date AS dia FROM literacy_observation_versions")->dia;
                $this->travelTo(Carbon::parse($corte, 'America/Sao_Paulo')->setHour(12));

                $db->flushQueryLog();
                $db->enableQueryLog();
                try {
                    $r = $leitura($corte);
                    self::assertCount(9, $db->getQueryLog());
                    self::assertSame('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY', $db->getQueryLog()[0]['query']);
                } finally {
                    $db->disableQueryLog();
                    $db->flushQueryLog();
                }
                self::assertSame(0, $db->transactionLevel());
                self::assertSame('desconhecido', $r['estado_data_observada']);
                self::assertSame(1, $r['rede']['etapas'][14]['bimestres'][1]['avaliadas']);
                self::assertSame(1, $r['rede']['etapas'][14]['bimestres'][1]['escrita']['alphabetic']);
                self::assertNull($r['rede']['etapas'][14]['bimestres'][1]['avaliadas_com_data_observada']);
                $v = $r['versionadas'];
                self::assertTrue($v['uso_interno']);
                self::assertTrue($v['exige_projecao_de_divulgacao']);
                self::assertSame('comprovada', $v['estado_data_observada']);
                self::assertStringContainsString('Não equivale ao ICA nem ao Saeb', $v['rotulo']);
                self::assertSame([1, 2, 3], array_keys($v['rubricas']));
                self::assertSame('Não observado', $v['rubricas'][1]['escrita'][0]);
                self::assertSame('Nível fictício 2 versão 2', $v['rubricas'][2]['leitura'][2]);
                $b = $v['rede']['etapas'][14]['bimestres'][1];
                self::assertSame(6, $b['elegiveis']);
                self::assertSame(3, $b['registradas']);
                self::assertSame(2, $b['sem_registro']);
                self::assertSame(1, $b['indeterminadas']);
                self::assertSame(3, $b['nao_registradas']);
                self::assertSame(['observacoes_concorrentes' => 1], $b['pendencias']);
                self::assertSame(['somente_escrita' => 1, 'somente_leitura' => 1, 'ambos' => 0, 'nenhum' => 1], $b['dominios']);
                self::assertSame(1, $b['escrita_observada']);
                self::assertSame(1, $b['leitura_observada']);
                self::assertSame(16.7, $b['cobertura_escrita_pct']);
                self::assertSame(16.7, $b['cobertura_leitura_pct']);
                self::assertSame(2, $b['rubricas'][1]['registradas']);
                self::assertSame([0 => 1, 1 => 1, 9 => 0], $b['rubricas'][1]['escrita']);
                self::assertSame([0 => 2, 1 => 0, 9 => 0], $b['rubricas'][1]['leitura']);
                self::assertSame(50.0, $b['rubricas'][1]['cobertura_escrita_pct']);
                self::assertSame(1, $b['rubricas'][2]['registradas']);
                self::assertSame([0 => 1, 2 => 0, 9 => 0], $b['rubricas'][2]['escrita']);
                self::assertSame(100.0, $b['rubricas'][2]['cobertura_leitura_pct']);
                self::assertSame(0, $b['rubricas'][3]['registradas']);
                self::assertSame([0 => null, 3 => null], $b['rubricas'][3]['escrita']);
                self::assertArrayNotHasKey('escrita_alfabetica_pct', $b);
                self::assertArrayNotHasKey('escrita', $b);
                self::assertSame(1, $v['escolas'][self::ESCOLA_A2]['etapas'][14]['bimestres'][1]['sem_registro']);
                self::assertSame(0, $v['escolas'][self::ESCOLA_A2]['etapas'][14]['bimestres'][1]['registradas']);
                $futuro = $v['rede']['etapas'][14]['bimestres'][4];
                self::assertFalse($futuro['disponivel']);
                self::assertNull($futuro['registradas']);
                self::assertNull($futuro['rubricas'][1]['registradas']);
                self::assertNull($futuro['rubricas'][1]['cobertura_escrita_pct']);
                $restrito = $leitura($corte, [self::ESCOLA_A2]);
                self::assertSame([self::ESCOLA_A2], array_keys($restrito['versionadas']['escolas']));
                self::assertSame(1, $restrito['versionadas']['rede']['pessoas_distintas_elegiveis']);
                $json = json_encode($v, JSON_THROW_ON_ERROR);
                foreach ([$fixture['turma'], $fixture['outra'], $fixture['id'], $fixture['maisRecente'], $fixture['legacy'],
                    $fixture['rubrica1'], $fixture['rubrica2'], $fixture['rubrica3'], $fixture['rascunho'],
                    $fixture['entradas'][0]['id'], $fixture['entradas'][0]['student_id'], $fixture['destino']['id'],
                    $this->auditFixtureUser->id, 'Aluno Fictício', 'enrollment_id', 'observation_id', 'recorded_by', 'observed_on'] as $proibido) {
                    self::assertStringNotContainsString($proibido, $json);
                }
                // Revisão válida conhecida no mesmo dia: a cabeça da data 3
                // substitui os valores anteriores sem recuperar a data 2.
                $db->transaction(fn () => $this->observacao($db, $fixture['entradas'][0], $fixture['periodo']->id,
                    $fixture['rubrica1'], $fixture['datas'][3], 0, 0, $fixture['maisRecente']));
                $novoCorte = $db->selectOne("SELECT (max(recorded_at) AT TIME ZONE 'America/Sao_Paulo')::date AS dia FROM literacy_observation_versions")->dia;
                $this->travelTo(Carbon::parse($novoCorte, 'America/Sao_Paulo')->setHour(12));
                $revisado = $leitura($novoCorte)['versionadas']['rede']['etapas'][14]['bimestres'][1];
                self::assertSame(3, $revisado['registradas']);
                self::assertSame([0 => 2, 1 => 0, 9 => 0], $revisado['rubricas'][1]['escrita']);
                self::assertSame(2, $revisado['dominios']['nenhum']);
                self::assertSame(0.0, $revisado['cobertura_escrita_pct']);
                self::assertSame(1, $leitura($novoCorte)['rede']['etapas'][14]['bimestres'][1]['avaliadas']);
                $invalido = $leitura($fim->copy()->addDay()->toDateString());
                self::assertFalse($invalido['versionadas']['disponivel']);
                self::assertNull($invalido['versionadas']['rede']);
                self::assertSame([], $invalido['versionadas']['rubricas']);
            } finally {
                // Só as bases descartáveis verificadas pelo setUp.
                self::assertMatchesRegularExpression('/_test$/D', $db->getDatabaseName());
                $db->statement('TRUNCATE TABLE literacy_observation_versions, literacy_rubric_levels, literacy_rubric_versions');
                $this->limparBaseTenantDescartavel();
                $this->travelBack();
            }
        });
    }

    private function turma(Connection $db, string $ano, string $escola): string
    {
        $id = (string) Str::uuid();
        $db->table('school_classes')->insert([
            'id' => $id, 'school_id' => $escola, 'school_year_id' => $ano, 'name' => 'Turma Fictícia',
            'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);

        return $id;
    }

    private function vinculo(Connection $db, string $ano, string $turma, string $escola, string $inicio, ?string $aluno = null, ?string $fim = null): array
    {
        if ($aluno === null) {
            $aluno = (string) Str::uuid();
            $db->table('students')->insert(['id' => $aluno, 'full_name' => 'Aluno Fictício']);
        }
        $row = [
            'id' => (string) Str::uuid(), 'student_id' => $aluno, 'school_id' => $escola,
            'school_year_id' => $ano, 'school_class_id' => $turma, 'status' => $fim === null ? 'active' : 'transferred',
            'started_at' => $inicio, 'ended_at' => $fim,
        ];
        $db->table('student_enrollments')->insert($row);
        $db->table('enrollment_class_allocations')->insert([
            'id' => (string) Str::uuid(), 'enrollment_id' => $row['id'], 'school_id' => $escola, 'school_year_id' => $ano,
            'school_class_id' => $turma, 'class_type' => 6, 'class_inep_stage_code' => 14,
            'valid_from' => $inicio, 'valid_until' => $fim, 'recorded_by' => $this->auditFixtureUser->id,
            'recorded_at' => now(), 'source' => 'ingresso', 'reason' => 'Fixture fictícia',
        ]);

        return $row;
    }

    private function rubrica(Connection $db, int $versao, array $codigos, bool $publicar = true): string
    {
        $id = (string) Str::uuid();
        $db->table(RubricaAlfabetizacaoService::VERSIONS)->insert(['id' => $id, 'version' => $versao, 'created_by' => $this->auditFixtureUser->id]);
        foreach ([1, 2] as $dominio) {
            foreach ([0, ...$codigos] as $codigo) {
                $db->table(RubricaAlfabetizacaoService::LEVELS)->insert([
                    'rubric_version_id' => $id, 'domain_code' => $dominio, 'level_code' => $codigo,
                    'label' => $codigo === 0 ? 'Não observado' : "Nível fictício {$codigo} versão {$versao}",
                    'description' => 'Critério fictício',
                ]);
            }
        }
        if ($publicar) {
            $db->table(RubricaAlfabetizacaoService::VERSIONS)->where('id', $id)
                ->update(['status' => 'published', 'published_by' => $this->auditFixtureUser->id]);
        }

        return $id;
    }

    private function observacao(Connection $db, array $vinculo, string $periodo, string $rubrica, string $data, int $escrita, int $leitura, ?string $anterior = null): string
    {
        $id = (string) Str::uuid();
        $db->table(ObservacaoAlfabetizacaoService::TABLE)->insert([
            'id' => $id, 'observation_id' => $anterior ?? $id, 'revision' => $anterior === null ? 1 : 2,
            'previous_version_id' => $anterior, 'enrollment_id' => $vinculo['id'], 'school_id' => $vinculo['school_id'],
            'school_year_id' => $vinculo['school_year_id'], 'school_class_id' => $vinculo['school_class_id'],
            'academic_period_id' => $periodo, 'term' => 1, 'rubric_version_id' => $rubrica, 'observed_on' => $data,
            'writing_level_code' => $escrita, 'reading_level_code' => $leitura, 'recorded_by' => $this->auditFixtureUser->id,
            'revision_reason_code' => $anterior === null ? null : 1,
        ]);

        return $id;
    }
}
