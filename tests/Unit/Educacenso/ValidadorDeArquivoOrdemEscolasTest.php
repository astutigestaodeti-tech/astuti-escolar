<?php

namespace Tests\Unit\Educacenso;

use App\Educacenso\Leiaute;
use App\Educacenso\ValidadorDeArquivo;
use Tests\Support\InfrastructureCensusFixture;
use Tests\TestCase;

class ValidadorDeArquivoOrdemEscolasTest extends TestCase
{
    private const TURMA = 'T0000000000000000001';

    private function registro(string $tipo, string $escola, array $campos): array
    {
        return array_replace(array_fill(1, count(Leiaute::do(2026)->campos($tipo)), ''), [1 => $tipo, 2 => $escola], $campos);
    }

    private function pessoa(string $escola, string $codigo, array $campos = []): array
    {
        return $this->registro('30', $escola, $campos + [
            3 => $codigo, 6 => 'PESSOA FICTICIA', 7 => '01/03/2018', 8 => '0', 11 => '1',
            12 => '0', 14 => '1', 15 => '76', 16 => '3550308', 17 => '0',
        ]);
    }

    /** Uma escola ativa fictícia, com todos os tipos de registro e referências. */
    private function escola(string $codigo = '35000001'): array
    {
        return [
            $this->registro('00', $codigo, [3 => '1', 4 => '02/02/2026', 5 => '18/12/2026', 6 => 'ESCOLA FICTICIA',
                7 => '01000000', 8 => '3550308', 9 => '00', 10 => 'RUA FICTICIA', 19 => '1', 20 => '7',
                21 => '3', 22 => '1', 23 => '0', 24 => '0', 25 => '0', 49 => '1', 50 => '3', 51 => '0']),
            $this->registro('10', $codigo, InfrastructureCensusFixture::valid()),
            $this->registro('20', $codigo, [3 => self::TURMA, 5 => '3º ANO A', 6 => '1', 8 => '07:00-11:00',
                14 => '6', 21 => '0', 22 => '0', 23 => '302', 24 => '16', 28 => '1', 29 => '0', 41 => '1', 66 => '0']),
            $this->pessoa($codigo, 'GESTOR1', [5 => '00000000191', 7 => '01/03/1980', 56 => '6', 110 => 'GESTOR@EXAMPLE.ORG']),
            $this->pessoa($codigo, 'DOCENTE1', [5 => '00000000272', 7 => '01/03/1985', 56 => '6']),
            $this->pessoa($codigo, 'ALUNO1', [29 => '0', 51 => '76', 53 => '3550308', 54 => '1', 55 => '7']),
            $this->registro('40', $codigo, [3 => 'GESTOR1', 5 => '1', 6 => '2', 7 => '1']),
            $this->registro('50', $codigo, [3 => 'DOCENTE1', 5 => self::TURMA, 7 => '1', 8 => '1', 9 => '3']),
            $this->registro('60', $codigo, [3 => 'ALUNO1', 5 => self::TURMA, 21 => '1', 22 => '0']),
        ];
    }

    private function arquivo(array $registros, string $quebra = "\r\n", bool $terminador = true): string
    {
        $linhas = array_map(fn (array $registro): string => mb_convert_encoding(implode('|', $registro), 'ISO-8859-1', 'UTF-8'), $registros);
        if ($terminador) {
            $linhas[] = '99|';
        }

        return implode($quebra, $linhas).$quebra;
    }

    private function conferir(string $conteudo, string $nome = 'CENSO_2026.txt'): array
    {
        return (new ValidadorDeArquivo)->conferir($conteudo, $nome);
    }

    private function recusa(array $resultado, string $regra, ?int $linha = null, ?int $campo = null): void
    {
        $this->assertFalse($resultado['valido']);
        $this->assertTrue(collect($resultado['recusas'])->contains(fn ($p): bool => $p['regra'] === $regra
            && ($linha === null || $p['linha'] === $linha) && ($campo === null || $p['campo'] === $campo)), 'Regra '.$regra);
    }

    private function escolaNaoAtiva(string $codigo, string $situacao, bool $comGestor = false): array
    {
        $registros = $this->escola($codigo);
        $registros[0] = array_replace($registros[0], [3 => $situacao, 4 => '', 5 => '', 49 => '', 51 => '']);

        return $comGestor ? [$registros[0], $registros[3], $registros[6]] : [$registros[0]];
    }

    public function test_paralisada_com_apenas_00_seguida_de_escola_ativa(): void
    {
        $registros = [...$this->escolaNaoAtiva('35000001', '2'), ...$this->escola('35000002')];
        $resultado = $this->conferir($this->arquivo($registros));
        $this->assertTrue($resultado['valido'], json_encode($resultado['recusas']));
        $this->assertSame(2, $resultado['escolas']);
        $this->assertSame(2, $resultado['contagens']['00']);
        $this->assertSame(1, $resultado['contagens']['60']);
    }

    public function test_extinta_com_gestor_pode_encerrar_arquivo_ou_preceder_outra_escola(): void
    {
        $extinta = $this->escolaNaoAtiva('35000001', '3', comGestor: true);
        foreach ([$extinta, [...$extinta, ...$this->escola('35000002')]] as $registros) {
            $resultado = $this->conferir($this->arquivo($registros));
            $this->assertTrue($resultado['valido'], json_encode($resultado['recusas']));
            $this->assertSame([], $resultado['recusas']);
        }
    }

    public function test_00_isolado_nao_ativo_pode_terminar_arquivo_ou_preceder_outra_escola_nao_ativa(): void
    {
        foreach (['2', '3'] as $situacao) {
            $isolada = $this->escolaNaoAtiva('35000001', $situacao);
            $resultado = $this->conferir($this->arquivo($isolada));
            $this->assertTrue($resultado['valido'], json_encode($resultado['recusas']));
            $resultado = $this->conferir($this->arquivo([...$isolada, ...$this->escolaNaoAtiva('35000002', '3')]));
            $this->assertTrue($resultado['valido'], json_encode($resultado['recusas']));
            $this->assertSame(2, $resultado['escolas']);
        }
    }

    public function test_ativa_sem_60_continua_recusada_no_fim_e_antes_de_outra_escola(): void
    {
        $ativa = $this->escola();
        array_pop($ativa);
        foreach ([$ativa, [...$ativa, ...$this->escola('35000002')]] as $registros) {
            $resultado = $this->conferir($this->arquivo($registros));
            $this->recusa($resultado, '19', 1);
            $this->recusa($resultado, '26', 3);
        }
        $resultado = $this->conferir($this->arquivo([$ativa[0], ...$this->escola('35000002')]));
        $this->recusa($resultado, '11', 2, 1);
        $this->recusa($resultado, '19', 1);
    }

    public function test_ordem_interna_da_ativa_continua_recusada_apos_escola_paralisada(): void
    {
        $ativa = $this->escola('35000002');
        [$ativa[1], $ativa[2]] = [$ativa[2], $ativa[1]];
        $resultado = $this->conferir($this->arquivo([...$this->escolaNaoAtiva('35000001', '2'), ...$ativa]));
        $this->recusa($resultado, '13', 3, 1);
    }

    public function test_situacao_invalida_nao_autoriza_transicao_e_30_sem_vinculo_continua_recusado(): void
    {
        foreach (['', '4', '02'] as $situacao) {
            $resultado = $this->conferir($this->arquivo([...$this->escolaNaoAtiva('35000001', $situacao), ...$this->escola('35000002')]));
            $this->recusa($resultado, '00.3.formato', 1, 3);
            $this->recusa($resultado, '11', 2, 1);
        }
        $extinta = $this->escolaNaoAtiva('35000001', '3', comGestor: true);
        array_pop($extinta);
        $resultado = $this->conferir($this->arquivo([...$extinta, ...$this->escola('35000002')]));
        $this->recusa($resultado, '30.3.2', 2, 3);
        $this->recusa($resultado, '11', 3, 1);
    }

    public function test_registros_proibidos_nao_ativos_continuam_recusados(): void
    {
        $registros = $this->escola();
        $registros[0][3] = '2';
        $resultado = $this->conferir($this->arquivo($registros));
        $this->recusa($resultado, '18', 2);
        $this->recusa($resultado, '18', 3);
        $this->recusa($resultado, '18', 8);
        $this->recusa($resultado, '18', 9);
    }
}
