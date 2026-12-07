<?php

namespace Tests\Unit\Educacenso;

use App\Educacenso\Leiaute;
use App\Educacenso\ValidadorDeArquivo;
use Tests\Support\InfrastructureCensusFixture;
use Tests\TestCase;

class ValidadorDeArquivoTest extends TestCase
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

    public function test_arquivo_minimo_valido_em_iso_8859_1_e_crlf(): void
    {
        $arquivo = $this->arquivo($this->escola());
        $this->assertStringContainsString("3\xBA ANO", $arquivo);
        $resultado = $this->conferir($arquivo);
        $this->assertTrue($resultado['valido'], json_encode($resultado['recusas'], JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $resultado['recusas']);
        $this->assertSame([], $resultado['avisos'], 'Último campo vazio não é pipe extra.');
        $this->assertSame(1, $resultado['escolas']);
        $this->assertSame(10, $resultado['linhas']);
        $this->assertSame(3, $resultado['contagens']['30']);
        $this->assertSame(1, $resultado['contagens']['99']);
        $this->assertContains('29', array_column($resultado['nao_verificaveis'], 'regra'));
        $this->assertContains('00.2.3', array_column($resultado['nao_verificaveis'], 'regra'));
        $this->assertTrue($this->conferir(substr($arquivo, 0, -2))['valido'], 'EOF após terminador não é quebra LF.');
    }

    public function test_lf_isolado_e_cr_isolado_sao_recusados(): void
    {
        $this->recusa($this->conferir($this->arquivo($this->escola(), "\n")), 'CRLF', 1);
        $arquivo = $this->arquivo($this->escola());
        $this->recusa($this->conferir(str_replace('RUA FICTICIA', "RUA\rFICTICIA", $arquivo)), 'CRLF', 1);
    }

    public function test_utf8_com_acento_e_bytes_de_controle_sao_recusados(): void
    {
        $arquivo = $this->arquivo($this->escola());
        $this->recusa($this->conferir(str_replace('ESCOLA FICTICIA', 'ESCOLA ÁRVORE', $arquivo)), '1', 1);
        $this->recusa($this->conferir("\xEF\xBB\xBF".$arquivo), '1', 1);
        foreach (["\x00", "\x81", "\x9F", "\x7F"] as $byte) {
            $this->recusa($this->conferir(str_replace('ESCOLA FICTICIA', 'ESCOLA'.$byte.'FICTICIA', $arquivo)), '1', 1);
        }
        $this->recusa($this->conferir(str_replace('ESCOLA FICTICIA', "ESCOLA \xC1RVORE", $arquivo)), '00.6.formato', 1, 6);
    }

    public function test_um_pipe_final_extra_e_aviso_sem_alterar_a_contagem(): void
    {
        $registros = $this->escola();
        $registros[2][] = '';
        $resultado = $this->conferir($this->arquivo($registros));
        $this->assertTrue($resultado['valido']);
        $this->assertSame([], $resultado['recusas']);
        $this->assertCount(1, $resultado['avisos']);
        $this->assertSame('pipe_final', $resultado['avisos'][0]['regra']);
        $this->assertSame(3, $resultado['avisos'][0]['linha']);
        $registros[2][] = '';
        $this->recusa($this->conferir($this->arquivo($registros)), '6', 3);
    }

    public function test_ordem_escola_sem_abertura_e_escola_incompleta(): void
    {
        $registros = $this->escola();
        [$registros[1], $registros[2]] = [$registros[2], $registros[1]];
        $this->recusa($this->conferir($this->arquivo($registros)), '13', 2, 1);

        $registros = $this->escola();
        array_shift($registros);
        $this->recusa($this->conferir($this->arquivo($registros)), '11', 1, 2);

        $registros = $this->escola();
        array_pop($registros);
        $resultado = $this->conferir($this->arquivo($registros));
        $this->recusa($resultado, '19', 1);
        $this->recusa($resultado, '26', 3);
    }

    public function test_terminador_ausente_duplicado_incorreto_ou_seguido_de_registro(): void
    {
        $this->recusa($this->conferir($this->arquivo($this->escola(), terminador: false)), '22');
        $arquivo = $this->arquivo($this->escola());
        $this->recusa($this->conferir($arquivo."99|\r\n"), '22', 11);
        $this->recusa($this->conferir(str_replace("99|\r\n", "99\r\n", $arquivo)), '22', 10);
        $this->recusa($this->conferir($arquivo.$this->arquivo($this->escola('35000002'))), '22', 11);
        $this->recusa($this->conferir("99|\r\n"), '11');
    }

    public function test_quantidade_exata_de_campos_em_todos_os_registros(): void
    {
        foreach ([0 => '4', 1 => '5', 2 => '6', 3 => '7', 6 => '8', 7 => '9', 8 => '10'] as $indice => $regra) {
            $registros = $this->escola();
            array_pop($registros[$indice]);
            $this->recusa($this->conferir($this->arquivo($registros)), $regra, $indice + 1);
        }
    }

    public function test_campo_invalido_sem_refletir_valor_ou_caracteres_pessoais(): void
    {
        $registros = $this->escola();
        $valores = [5 => 'CPFSECRETO', 6 => "NOMESECRETO'@#", 7 => '99/99/9876', 12 => 'CORSECRETA', 17 => 'DEFICIENCIASECRETA'];
        foreach ($valores as $campo => $valor) {
            $registros[5][$campo] = $valor;
        }
        $resultado = $this->conferir($this->arquivo($registros));
        foreach ($valores as $campo => $valor) {
            $this->recusa($resultado, '30.'.$campo.'.formato', 6, $campo);
            $this->assertStringNotContainsString($valor, json_encode($resultado, JSON_UNESCAPED_UNICODE));
        }
        $mensagens = implode(' ', array_column($resultado['recusas'], 'mensagem'));
        foreach (["'", '@', '#', '«', '»', 'SECRETO', 'SECRETA'] as $trecho) {
            $this->assertStringNotContainsString($trecho, $mensagens);
        }
    }

    public function test_referencias_de_turma_pessoa_e_escola_nao_cruzam_blocos(): void
    {
        $registros = $this->escola();
        $registros[6][3] = 'GESTOR_INEXISTENTE';
        $registros[7][3] = 'DOCENTEINEXISTENTE';
        $registros[7][5] = 'X0000000000000000001';
        $registros[8][3] = 'ALUNOINEXISTENTE';
        $registros[8][5] = 'X0000000000000000001';
        $resultado = $this->conferir($this->arquivo($registros));
        foreach (['40' => 7, '50' => 8, '60' => 9] as $tipo => $linha) {
            $this->recusa($resultado, $tipo.'.3.1', $linha, 3);
        }
        $this->recusa($resultado, '50.5.1', 8, 5);
        $this->recusa($resultado, '60.5.1', 9, 5);
        $registros = $this->escola();
        $registros[7][2] = '35000002';
        $this->recusa($this->conferir($this->arquivo($registros)), '50.2.1', 8, 2);

        $outra = $this->escola('35000002');
        $outra[2][3] = 'Z0000000000000000001';
        $outra[5][3] = 'OUTROALUNO';
        $resultado = $this->conferir($this->arquivo([...$this->escola(), ...$outra]));
        $this->recusa($resultado, '60.3.1', 18, 3);
        $this->recusa($resultado, '60.5.1', 18, 5);
    }

    public function test_identificacao_inep_deve_corresponder_e_codigos_repetidos_sao_recusados(): void
    {
        $registros = $this->escola();
        $registros[3][4] = '000000000001';
        $this->recusa($this->conferir($this->arquivo($registros)), '40.4.1', 7, 4);
        $registros[6][4] = '000000000001';
        $this->assertTrue($this->conferir($this->arquivo($registros))['valido']);

        $registros[4][3] = 'GESTOR1';
        $this->recusa($this->conferir($this->arquivo($registros)), '30.3.1', 5, 3);
        $this->recusa($this->conferir($this->arquivo([...$this->escola(), ...$this->escola()])), '20', 10, 2);
    }

    public function test_limite_de_escolas_e_nome_e_tamanho_do_arquivo(): void
    {
        $arquivo = '';
        for ($i = 1; $i <= 100; $i++) {
            $arquivo .= $this->arquivo($this->escola(sprintf('35%06d', $i)), terminador: false);
        }
        $this->assertTrue($this->conferir($arquivo."99|\r\n")['valido']);
        $arquivo .= $this->arquivo($this->escola('35000101'));
        $this->recusa($this->conferir($arquivo), '23', 901);
        $valido = $this->arquivo($this->escola());
        $this->assertTrue($this->conferir($valido, 'ABCDEFGHIJKLMNOP.txt')['valido']);
        foreach (['arquivo longo.txt', 'CENSO-2026.txt', 'CÉNSO.txt', 'CENSO.csv', '../CENSO.txt', 'ABCDEFGHIJKLMNOPQ.txt', '.txt'] as $nome) {
            $this->recusa($this->conferir($valido, $nome), '2');
        }
        $grande = str_repeat('X', ValidadorDeArquivo::LIMITE_BYTES + 1);
        $resultado = $this->conferir($grande);
        $this->recusa($resultado, '2');
        $this->assertSame(0, $resultado['linhas']);
    }

    public function test_diagnosticos_e_linha_enorme_tem_memoria_limitada(): void
    {
        $resultado = $this->conferir(str_repeat("X\r\n", ValidadorDeArquivo::LIMITE_DIAGNOSTICOS + 5)."99|\r\n");
        $this->assertFalse($resultado['valido']);
        $this->assertCount(ValidadorDeArquivo::LIMITE_DIAGNOSTICOS, $resultado['recusas']);
        $this->assertGreaterThan(0, $resultado['diagnosticos_omitidos']);
        $this->assertGreaterThan(count($resultado['recusas']), $resultado['recusas_total']);
        $this->recusa($this->conferir(str_repeat('X', 1000000)."\r\n99|\r\n"), 'tamanho_linha', 1);
    }
}
