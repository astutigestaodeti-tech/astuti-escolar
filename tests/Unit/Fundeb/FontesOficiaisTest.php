<?php

namespace Tests\Unit\Fundeb;

use App\Fundeb\FontesOficiais;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class FontesOficiaisTest extends TestCase
{
    public function test_catalogos_versionados_e_exercicios_independentes(): void
    {
        $fontes = new FontesOficiais;
        foreach ([2026, 2027] as $ano) {
            $catalogo = $fontes->carregar($ano);
            self::assertSame($ano, $catalogo['exercicio']);
            self::assertCount(20, $catalogo['fatores']);
            self::assertCount(5, $fontes->condicionalidadesVaar($ano));
            self::assertEquals(1.27, $fontes->fatorParaEtapa($ano, 'creche_parcial_conveniada')['vaat']);
            self::assertEquals(1.16, $fontes->fatorParaEtapa($ano, 'pre_escola_parcial_conveniada')['vaat']);
            self::assertSame('adicional', $fontes->fatorParaEtapa($ano, 'aee')['tipo']);
            self::assertSame('multiplicador', $fontes->fatorParaEtapa($ano, 'educacao_campo')['tipo']);
        }
        self::assertContains('cif26', $fontes->fatorParaEtapa(2027, 'fundamental_integral')['fontes']);
        $financeiro = $fontes->valoresFinanceiros(2026);
        self::assertSame(603044, $financeiro['vaaf_min']['centavos']);
        self::assertSame(1019238, $financeiro['vaat_min']['centavos']);
        self::assertSame(6602354461106, $financeiro['receita_sp_vaaf']['centavos']);
        foreach ($fontes->valoresFinanceiros(2027) as $valor) {
            self::assertSame(['estado' => 'desconhecido', 'centavos' => null, 'fontes' => []], $valor);
        }
    }

    public function test_ausencia_nao_herda_outro_exercicio_nem_etapa(): void
    {
        $fontes = new FontesOficiais;
        self::assertNull($fontes->carregar(2028));
        self::assertNull($fontes->valoresFinanceiros(2028));
        self::assertNull($fontes->condicionalidadesVaar(2028));
        self::assertNull($fontes->fatorParaEtapa(2028, 'eja'));
        self::assertNull($fontes->fatorParaEtapa(2026, 'etapa_sem_fator'));
        self::assertNull($fontes->fatorParaEtapa(2027, 'fundamental'));
    }

    public function test_exercicio_invalido(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new FontesOficiais)->carregar(0);
    }

    public static function dadosInvalidos(): array
    {
        return [
            'schema' => ['schema', 2],
            'exercício divergente' => ['exercicio', 2027],
            'fator zero' => ['fator', 0],
            'fator negativo' => ['fator', -1],
            'fator textual' => ['fator', '1.5'],
            'fonte ausente' => ['refs', []],
            'referência inexistente' => ['refs', ['nao_existe']],
            'referência repetida' => ['refs', ['cif5', 'cif5']],
            'publicação inválida' => ['data', '2025-02-30'],
            'URL não oficial' => ['url', 'https://example.invalid/'],
            'valor desconhecido preenchido' => ['financeiro', ['estado' => 'desconhecido', 'centavos' => 100, 'fontes' => []]],
            'valor oficial sem fonte' => ['financeiro', ['estado' => 'oficial', 'centavos' => 100, 'fontes' => []]],
            'valor financeiro fracionário' => ['financeiro', ['estado' => 'oficial', 'centavos' => 1.25, 'fontes' => ['port11']]],
            'condicionalidade sem fonte' => ['condicionalidade', []],
        ];
    }

    #[DataProvider('dadosInvalidos')]
    public function test_rejeita_catalogo_invalido(string $campo, mixed $valor): void
    {
        $dados = (new FontesOficiais)->carregar(2026);
        switch ($campo) {
            case 'schema':
            case 'exercicio':
                $dados[$campo] = $valor;
                break;
            case 'fator':
                $dados['fatores']['eja']['vaaf'] = $valor;
                break;
            case 'refs':
                $dados['fatores']['eja']['fontes'] = $valor;
                break;
            case 'data':
                $dados['fontes']['cif5']['publicado_em'] = $valor;
                break;
            case 'url':
                $dados['fontes']['cif5']['url'] = $valor;
                break;
            case 'financeiro':
                $dados['financeiro']['vaaf_min'] = $valor;
                break;
            case 'condicionalidade':
                $dados['condicionalidades_vaar']['i']['fontes'] = $valor;
                break;
        }

        $this->rejeitarJson(json_encode($dados, JSON_THROW_ON_ERROR));
    }

    public function test_rejeita_json_corrompido(): void
    {
        $this->rejeitarJson('{');
    }

    private function rejeitarJson(string $json): void
    {
        $diretorio = sys_get_temp_dir().'/astuti-fundeb-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($diretorio, 0700));
        $arquivo = $diretorio.'/2026.json';
        try {
            self::assertNotFalse(file_put_contents($arquivo, $json));
            $this->expectException(UnexpectedValueException::class);
            (new FontesOficiais($diretorio))->carregar(2026);
        } finally {
            if (is_file($arquivo)) {
                unlink($arquivo);
            }
            rmdir($diretorio);
        }
    }
}
