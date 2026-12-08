<?php

namespace Tests\Unit;

use App\Presenca\RegrasOficiais;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class RegrasOficiaisPresencaTest extends TestCase
{
    public function test_fronteiras_etarias_e_condicao_de_conclusao(): void
    {
        $regras = new RegrasOficiais;
        foreach ([3 => null, 4 => 60, 5 => 60, 6 => 75, 15 => 75, 16 => 75, 17 => 75, 18 => null, 19 => null] as $idade => $minimo) {
            $faixa = $regras->faixaParaIdade($idade, '2026-03-10');
            $this->assertSame($minimo, $faixa['percentual_minimo'] ?? null);
        }
        $this->assertFalse($regras->faixaParaIdade(4, '2026-03-10')['exige_educacao_basica_nao_concluida']);
        $this->assertTrue($regras->faixaParaIdade(6, '2026-03-10')['exige_educacao_basica_nao_concluida']);
    }

    public function test_aniversarios_no_meio_do_periodo_nao_inventam_corte_federal(): void
    {
        $regras = new RegrasOficiais;
        $this->assertNull($regras->faixaEm('2022-03-15', '2026-03-14'));
        $this->assertSame(60, $regras->faixaEm('2022-03-15', '2026-03-15')['percentual_minimo']);
        $antes = $regras->faixaEm('2020-03-15', '2026-03-14');
        $depois = $regras->faixaEm('2020-03-15', '2026-03-15');
        $this->assertSame(60, $antes['percentual_minimo']);
        $this->assertSame(75, $depois['percentual_minimo']);
        $this->assertSame('P1', $regras->periodoEm('2026-03-14')['id']);
        $this->assertSame('P1', $regras->periodoEm('2026-03-15')['id']);
        $this->assertSame('2026-03-15', $depois['data_consulta_idade']);
        $this->assertSame('desconhecido', $depois['referencia_idade']['estado']);
        $this->assertNull($depois['referencia_idade']['data']);
        $this->assertSame(75, $regras->faixaEm('2008-03-15', '2026-03-14')['percentual_minimo']);
        $this->assertNull($regras->faixaEm('2008-03-15', '2026-03-15'));
    }

    public function test_calendario_oficial_e_limites_inclusivos_dos_periodos(): void
    {
        $regras = new RegrasOficiais;
        $this->assertSame('oficial', $regras->estadoCalendario(2026));
        $esperados = [
            ['P1', '2026-02-01', '2026-03-31', '2026-03-16', '2026-03-31', '2026-04-23'],
            ['P2', '2026-04-01', '2026-05-31', '2026-05-18', '2026-05-29', '2026-06-25'],
            ['P3', '2026-06-01', '2026-07-31', '2026-07-15', '2026-07-31', '2026-08-27'],
            ['P4', '2026-08-01', '2026-09-30', '2026-09-14', '2026-09-30', '2026-10-29'],
            ['P5', '2026-10-01', '2026-11-30', '2026-11-16', '2026-11-30', '2026-12-18'],
        ];
        foreach ($esperados as [$id, $inicio, $fim, $impressao, $registro, $encerramento]) {
            $periodo = $regras->periodoEm($inicio);
            $this->assertSame($id, $periodo['id']);
            $this->assertSame($fim, $periodo['fim']);
            $this->assertSame($impressao, $periodo['impressao']);
            $this->assertSame($registro, $periodo['registro']);
            $this->assertSame($encerramento, $periodo['encerramento']);
            $this->assertSame($periodo, $regras->periodoEm($fim));
        }
        $this->assertNull($regras->periodoEm('2026-01-31'));
        $this->assertNull($regras->periodoEm('2026-12-18'));
    }

    public function test_calendario_desconhecido_e_exercicio_ausente_nao_herdam_datas(): void
    {
        $regras = new RegrasOficiais;
        $this->assertSame('desconhecido', $regras->estadoCalendario(2027));
        $this->assertNull($regras->periodoEm('2027-03-01'));
        $faixa = $regras->faixaParaIdade(6, '2027-03-01');
        $this->assertSame('provisorio', $faixa['estado_regras']);
        $this->assertSame(75, $faixa['percentual_minimo']);
        $this->assertSame('desconhecido', $regras->estadoCalendario(2099));
        $this->assertNull($regras->periodoEm('2099-03-01'));
        $this->assertNull($regras->faixaParaIdade(6, '2099-03-01'));
    }

    public function test_data_invalida_e_nascimento_futuro_sao_erros_de_argumento(): void
    {
        $regras = new RegrasOficiais;
        foreach (['2026-02-30', '2026-2-01', '2026-01-01T00:00:00', '0000-01-01'] as $data) {
            try {
                $regras->periodoEm($data);
                $this->fail('Data inválida foi aceita.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $regras->faixaEm('2026-04-01', '2026-03-01');
    }

    public function test_recusa_arquivos_invalidos_sem_fallback(): void
    {
        $base = (new RegrasOficiais)->carregar(2026);
        $diretorio = sys_get_temp_dir().'/presenca-regras-'.bin2hex(random_bytes(12));
        $this->assertTrue(mkdir($diretorio, 0700));
        $arquivo = $diretorio.'/2026.json';
        try {
            $casos = [];
            $d = $base;
            $d['schema'] = 2;
            $casos[] = $d;
            $d = $base;
            $d['exercicio'] = 2027;
            $casos[] = $d;
            $d = $base;
            $d['faixas'][0]['percentual_minimo'] = 101;
            $casos[] = $d;
            $d = $base;
            $d['faixas'][0]['percentual_minimo'] = -1;
            $casos[] = $d;
            $d = $base;
            $d['faixas'][1]['idade_minima'] = 5;
            $casos[] = $d;
            $d = $base;
            $d['calendario']['periodos'][1]['inicio'] = '2026-03-31';
            $casos[] = $d;
            $d = $base;
            $d['calendario']['periodos'][0]['fim'] = '2026-02-30';
            $casos[] = $d;
            $d = $base;
            $d['calendario']['periodos'][0]['encerramento'] = '2026-03-01';
            $casos[] = $d;
            $d = $base;
            $d['calendario']['estado'] = 'desconhecido';
            $casos[] = $d;
            $d = $base;
            $d['faixas'][0]['fontes'] = ['nao_existe'];
            $casos[] = $d;
            $d = $base;
            $d['referencia_idade']['data'] = '2026-02-01';
            $casos[] = $d;
            $d = $base;
            unset($d['calendario']);
            $casos[] = $d;
            $d = $base;
            array_pop($d['calendario']['periodos']);
            $casos[] = $d;
            $d = $base;
            $d['calendario']['periodos'][4]['id'] = 'P6';
            $casos[] = $d;

            $regras = new RegrasOficiais($diretorio);
            foreach ($casos as $caso) {
                file_put_contents($arquivo, json_encode($caso, JSON_THROW_ON_ERROR));
                try {
                    $regras->estadoCalendario(2026);
                    $this->fail('Catálogo inválido foi aceito.');
                } catch (UnexpectedValueException) {
                    $this->addToAssertionCount(1);
                }
            }
            file_put_contents($arquivo, '{');
            $this->expectException(UnexpectedValueException::class);
            $regras->carregar(2026);
        } finally {
            if (is_file($arquivo)) {
                unlink($arquivo);
            }
            rmdir($diretorio);
        }
    }

    public function test_estado_provisorio_e_fontes_sao_expostos_sem_alterar_catalogo(): void
    {
        $base = (new RegrasOficiais)->carregar(2026);
        $diretorio = sys_get_temp_dir().'/presenca-provisorio-'.bin2hex(random_bytes(12));
        $this->assertTrue(mkdir($diretorio, 0700));
        $arquivo = $diretorio.'/2026.json';
        try {
            $base['calendario']['estado'] = 'provisorio';
            $bytes = json_encode($base, JSON_THROW_ON_ERROR);
            file_put_contents($arquivo, $bytes);
            $regras = new RegrasOficiais($diretorio);
            $this->assertSame('provisorio', $regras->estadoCalendario(2026));
            $this->assertSame('provisorio', $regras->periodoEm('2026-03-01')['estado_calendario']);
            $this->assertSame($base['fontes'], $regras->carregar(2026)['fontes']);
            $this->assertSame($bytes, file_get_contents($arquivo));
        } finally {
            if (is_file($arquivo)) {
                unlink($arquivo);
            }
            rmdir($diretorio);
        }
    }
}
