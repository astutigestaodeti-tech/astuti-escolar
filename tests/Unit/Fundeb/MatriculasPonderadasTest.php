<?php

namespace Tests\Unit\Fundeb;

use App\Fundeb\FontesOficiais;
use App\Fundeb\MatriculasPonderadas;
use InvalidArgumentException;
use OverflowException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class MatriculasPonderadasTest extends TestCase
{
    private const A = '11111111-1111-4111-8111-111111111111';

    private const B = '22222222-2222-4222-8222-222222222222';

    private function grupo(array $bases = [], ?string $territorio = null, int $aee = 0, array $pendencias = []): array
    {
        $segmentos = [];
        foreach ($bases as $id => $n) {
            $segmentos[$id] = ['tipo' => 'base', 'matriculas' => $n, 'alunos_distintos' => $n];
        }
        $base = array_sum($bases);
        if ($territorio !== null) {
            $segmentos[$territorio] = ['tipo' => 'multiplicador', 'matriculas' => $base, 'alunos_distintos' => $base];
        }
        if ($aee > 0) {
            $segmentos['aee'] = ['tipo' => 'adicional', 'matriculas' => $aee, 'alunos_distintos' => $aee];
        }

        return [
            'candidatos' => $base + $aee + array_sum($pendencias),
            'matriculas' => $base + $aee,
            'matriculas_base' => $base,
            'matriculas_adicionais' => $aee,
            'pendentes' => array_sum($pendencias),
            'pendencias' => $pendencias,
            'alunos_distintos' => $base,
            'segmentos' => $segmentos,
        ];
    }

    private function universo(array $escolas, int $ano = 2027, ?int $revisao = 1, bool $disponivel = true): array
    {
        $rede = $this->grupo();
        foreach ($escolas as $escola) {
            foreach (['candidatos', 'matriculas', 'matriculas_base', 'matriculas_adicionais', 'pendentes', 'alunos_distintos'] as $campo) {
                $rede[$campo] += $escola[$campo];
            }
            foreach ($escola['pendencias'] as $id => $n) {
                $rede['pendencias'][$id] = ($rede['pendencias'][$id] ?? 0) + $n;
            }
            foreach ($escola['segmentos'] as $id => $segmento) {
                $rede['segmentos'][$id] ??= ['tipo' => $segmento['tipo'], 'matriculas' => 0, 'alunos_distintos' => 0];
                $rede['segmentos'][$id]['matriculas'] += $segmento['matriculas'];
                $rede['segmentos'][$id]['alunos_distintos'] += $segmento['alunos_distintos'];
            }
        }

        return [
            'ano_letivo' => $ano, 'exercicio_fontes' => $ano, 'revisao_fontes' => $revisao,
            'referencia' => $ano.'-05-26', 'atributos_na_emissao' => $ano.'-06-10',
            'disponivel' => $disponivel, 'uso_interno' => true, 'exige_projecao_de_divulgacao' => true,
            'escolas' => $escolas, 'rede' => $rede,
        ];
    }

    public static function bases(): array
    {
        return [
            'creche integral' => ['creche_integral_publica', '1.550000', '1.900000'],
            'creche parcial' => ['creche_parcial_publica', '1.250000', '1.600000'],
            'pré integral' => ['pre_escola_integral_publica', '1.500000', '1.880000'],
            'pré parcial' => ['pre_escola_parcial_publica', '1.150000', '1.500000'],
            'fundamental integral' => ['fundamental_integral', '1.500000', '1.500000'],
            'anos iniciais' => ['fundamental_parcial_anos_iniciais', '1.000000', '1.000000'],
            'anos finais' => ['fundamental_parcial_anos_finais', '1.100000', '1.100000'],
            'EJA' => ['eja', '1.000000', '1.000000'],
            'especial' => ['educacao_especial', '1.400000', '1.400000'],
        ];
    }

    #[DataProvider('bases')]
    public function test_cada_segmento_municipal_com_fator_do_exercicio(string $id, string $vaaf, string $vaat): void
    {
        $servico = new MatriculasPonderadas(new FontesOficiais);
        foreach ([2026, 2027] as $ano) {
            $r = $servico->para($this->universo([self::A => $this->grupo([$id => 1])], $ano));
            self::assertSame('simulacao_local', $r['estado']);
            self::assertSame($vaaf, $r['rede']['vaaf']);
            self::assertSame($vaat, $r['rede']['vaat']);
            self::assertSame($r['rede'], $r['escolas'][self::A]);
            self::assertSame([
                'segmento' => $id, 'tipo' => 'base', 'multiplicador' => null,
                'matriculas' => 1, 'vaaf' => $vaaf, 'vaat' => $vaat,
            ], $r['rede']['segmentos'][0]);
        }
    }

    public function test_multiplicadores_por_escola_aee_e_pendencias(): void
    {
        $escolas = [
            self::A => $this->grupo(['creche_integral_publica' => 3, 'fundamental_parcial_anos_finais' => 2],
                'educacao_campo', 1, ['sem_jornada' => 2, 'segmento_sem_fator' => 1]),
            self::B => $this->grupo(['pre_escola_integral_publica' => 2], 'educacao_indigena'),
        ];
        $r = (new MatriculasPonderadas(new FontesOficiais))->para($this->universo($escolas));
        self::assertSame('Simulação local de matrículas ponderadas, não é cálculo oficial do FNDE nem previsão de repasse', $r['rotulo']);
        self::assertTrue($r['uso_interno']);
        self::assertTrue($r['exige_projecao_de_divulgacao']);
        self::assertSame('9.277500', $r['escolas'][self::A]['vaaf']);
        self::assertSame('10.485000', $r['escolas'][self::A]['vaat']);
        self::assertSame('4.200000', $r['escolas'][self::B]['vaaf']);
        self::assertSame('5.264000', $r['escolas'][self::B]['vaat']);
        self::assertSame('13.477500', $r['rede']['vaaf']);
        self::assertSame('15.749000', $r['rede']['vaat']);
        self::assertSame(8, $r['rede']['matriculas_incluidas']);
        self::assertSame(3, $r['rede']['matriculas_excluidas']);
        self::assertSame(['segmento_sem_fator' => 1, 'sem_jornada' => 2], $r['rede']['pendencias']);
        self::assertSame([
            'segmento' => 'aee', 'tipo' => 'adicional', 'multiplicador' => null,
            'matriculas' => 1, 'vaaf' => '1.400000', 'vaat' => '1.400000',
        ], $r['rede']['segmentos'][0]);
        self::assertCount(4, $r['rede']['segmentos']);
        $json = json_encode($r, JSON_THROW_ON_ERROR);
        foreach (['alunos_distintos', 'student_id', 'enrollment_id', 'centavos', 'receita_sp_vaaf', 'vaaf_min', 'vaat_min'] as $proibido) {
            self::assertStringNotContainsString($proibido, $json);
        }
    }

    public function test_quilombola_e_rede_com_mesma_base_em_territorios_diferentes(): void
    {
        $r = (new MatriculasPonderadas(new FontesOficiais))->para($this->universo([
            self::A => $this->grupo(['fundamental_parcial_anos_iniciais' => 2], 'educacao_quilombola'),
            self::B => $this->grupo(['fundamental_parcial_anos_iniciais' => 3], 'educacao_campo'),
        ]));
        self::assertSame('6.250000', $r['rede']['vaaf']);
        self::assertSame('6.250000', $r['rede']['vaat']);
        self::assertSame(5, $r['rede']['matriculas_incluidas']);
        self::assertCount(2, $r['rede']['segmentos']);
    }

    public function test_soma_exata_sem_arredondar_produtos(): void
    {
        $r = (new MatriculasPonderadas(new FontesOficiais))->para($this->universo([
            self::A => $this->grupo(['creche_integral_publica' => 100001], 'educacao_campo'),
            self::B => $this->grupo(['creche_integral_publica' => 1], 'educacao_campo'),
        ]));
        self::assertSame('178251.782500', $r['escolas'][self::A]['vaaf']);
        self::assertSame('218502.185000', $r['escolas'][self::A]['vaat']);
        self::assertSame('178253.565000', $r['rede']['vaaf']);
        self::assertSame('218504.370000', $r['rede']['vaat']);
        self::assertSame(100002, $r['rede']['segmentos'][0]['matriculas']);
        self::assertSame($r['rede']['vaaf'], $r['rede']['segmentos'][0]['vaaf']);
    }

    public function test_2027_sem_fatores_em_catalogo_sintetico_nao_herda_2026(): void
    {
        // Os fatores reais de 2027 já foram publicados. Simular ausência,
        // sem editar arquivos versionados nem confundir com valores financeiros.
        $catalogo = (new FontesOficiais)->carregar(2027);
        $catalogo['fatores'] = [];
        $this->comCatalogo($catalogo, function (MatriculasPonderadas $servico): void {
            $r = $servico->para($this->universo([self::A => $this->grupo([], pendencias: ['segmento_sem_fator' => 3])]));
            self::assertSame('desconhecido', $r['estado']);
            self::assertSame('fatores_nao_publicados', $r['rede']['motivo']);
            self::assertNull($r['rede']['vaaf']);
            self::assertNull($r['rede']['vaat']);
            self::assertNull($r['escolas'][self::A]['vaaf']);
            self::assertSame(3, $r['rede']['matriculas_excluidas']);
            self::assertSame(['segmento_sem_fator' => 3], $r['rede']['pendencias']);
        });
    }

    public function test_exercicio_ausente_e_revisao_divergente_sem_soma(): void
    {
        $servico = new MatriculasPonderadas(new FontesOficiais);
        $escolas = [self::A => $this->grupo(['eja' => 2], pendencias: ['sem_etapa' => 1])];
        foreach ([$this->universo($escolas, 2028, null), $this->universo($escolas, 2027, 2)] as $entrada) {
            $r = $servico->para($entrada);
            self::assertSame('desconhecido', $r['estado']);
            self::assertNull($r['rede']['vaaf']);
            self::assertNull($r['rede']['vaat']);
            self::assertSame(0, $r['rede']['matriculas_incluidas']);
            self::assertSame(3, $r['rede']['matriculas_excluidas']);
            self::assertSame(['ponderacao_indisponivel' => 2, 'sem_etapa' => 1], $r['rede']['pendencias']);
        }
    }

    public function test_universo_indisponivel_nao_e_zero_e_universo_vazio_comprovado_e_zero(): void
    {
        $servico = new MatriculasPonderadas(new FontesOficiais);
        $r = $servico->para($this->universo([], disponivel: false));
        self::assertSame('universo_indisponivel', $r['rede']['motivo']);
        self::assertNull($r['rede']['vaaf']);
        $r = $servico->para($this->universo([self::A => $this->grupo()]));
        self::assertSame('simulacao_local', $r['estado']);
        self::assertSame('0.000000', $r['rede']['vaaf']);
        self::assertSame('0.000000', $r['rede']['vaat']);
    }

    public function test_territorio_parcial_nao_permite_inventar_associacao(): void
    {
        $grupo = $this->grupo(['eja' => 2, 'creche_integral_publica' => 1], 'educacao_campo');
        $grupo['segmentos']['educacao_campo']['matriculas'] = 1;
        $r = (new MatriculasPonderadas(new FontesOficiais))->para($this->universo([
            self::A => $grupo, self::B => $this->grupo(['eja' => 1]),
        ]));
        self::assertSame('associacao_territorial_nao_comprovada', $r['escolas'][self::A]['motivo']);
        self::assertNull($r['escolas'][self::A]['vaaf']);
        self::assertSame('1.000000', $r['escolas'][self::B]['vaaf']);
        self::assertNull($r['rede']['vaaf']);
        self::assertNull($r['rede']['vaat']);
        self::assertSame(4, $r['rede']['matriculas_excluidas']);
    }

    public function test_segmento_ausente_do_catalogo_nao_gera_soma_parcial(): void
    {
        $catalogo = (new FontesOficiais)->carregar(2027);
        unset($catalogo['fatores']['eja']);
        $this->comCatalogo($catalogo, function (MatriculasPonderadas $servico): void {
            $r = $servico->para($this->universo([self::A => $this->grupo(['eja' => 2, 'creche_integral_publica' => 1])]));
            self::assertSame('segmento_sem_fator', $r['escolas'][self::A]['motivo']);
            self::assertNull($r['rede']['vaaf']);
            self::assertSame(3, $r['rede']['matriculas_excluidas']);
        });
    }

    public function test_rejeita_rede_inconsistente(): void
    {
        $entrada = $this->universo([self::A => $this->grupo(['eja' => 1])]);
        $entrada['rede']['segmentos']['eja']['matriculas'] = 2;
        $this->expectException(InvalidArgumentException::class);
        (new MatriculasPonderadas(new FontesOficiais))->para($entrada);
    }

    public function test_rejeita_precisao_nao_suportada_sem_arredondar(): void
    {
        $catalogo = (new FontesOficiais)->carregar(2027);
        $catalogo['fatores']['eja']['vaaf'] = 1.1234;
        $this->comCatalogo($catalogo, function (MatriculasPonderadas $servico): void {
            $this->expectException(UnexpectedValueException::class);
            $servico->para($this->universo([self::A => $this->grupo(['eja' => 1])]));
        });
    }

    public function test_estouro_inteiro_falha_sem_converter_para_float(): void
    {
        $this->expectException(OverflowException::class);
        (new MatriculasPonderadas(new FontesOficiais))->para($this->universo([
            self::A => $this->grupo(['eja' => PHP_INT_MAX]),
        ]));
    }

    private function comCatalogo(array $catalogo, callable $teste): void
    {
        $dir = sys_get_temp_dir().'/astuti-ponderacao-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($dir, 0700));
        $arquivo = $dir.'/2027.json';
        try {
            self::assertNotFalse(file_put_contents($arquivo, json_encode($catalogo, JSON_THROW_ON_ERROR)));
            $teste(new MatriculasPonderadas(new FontesOficiais($dir)));
        } finally {
            if (is_file($arquivo)) {
                unlink($arquivo);
            }
            rmdir($dir);
        }
    }
}
