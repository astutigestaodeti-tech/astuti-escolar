<?php

namespace Tests\Unit\Educacenso;

use App\Educacenso\FonteMontagemDaEscola;
use App\Educacenso\Leiaute;
use App\Educacenso\MontagemDaEscola;
use App\Educacenso\Pendencia;
use App\Educacenso\SerializadorDeArquivo;
use App\Educacenso\ValidadorDeArquivo;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use Tests\Support\InfrastructureCensusFixture;
use Tests\TestCase;

class SerializadorDeArquivoTest extends TestCase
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
    private function registros(string $codigo = '35000001'): array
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


    private function escola(int $i): School
    {
        return new School(['id' => sprintf('00000000-0000-4000-8000-%012d', $i),
            'inep_code' => sprintf('35%06d', $i), 'name' => 'Escola Fictícia '.$i]);
    }

    private function ano(): SchoolYear
    {
        return new SchoolYear(['year' => 2026]);
    }

    private function montagem(School $escola, array $alteracoes = [], array $pendencias = []): array
    {
        $linhas = $this->registros($escola->inep_code);
        foreach ($alteracoes as $indice => $campos) {
            $linhas[$indice] = array_replace($linhas[$indice], $campos);
        }

        $recusas = count(array_filter($pendencias, fn (Pendencia $p): bool => $p->recusa()));

        return [
            'registros' => array_map(fn (array $v): array => [
                'registro' => $v[1], 'valores' => $v, 'pendencias' => [], 'origem' => ['nome' => 'ORIGEMSECRETA FICTICIA'],
            ], $linhas),
            'pendencias' => array_map(fn (Pendencia $p): array => ['pendencia' => $p, 'origem' => ['nome' => 'ORIGEMSECRETA FICTICIA'], 'regra' => null], $pendencias),
            'recusas' => $recusas,
            'pronta' => $recusas === 0,
        ];
    }

    private function gerar(array $escolas, array $montagens = [], bool $inverter = false): array
    {
        $ano = $this->ano();
        $fonte = $this->createMock(FonteMontagemDaEscola::class);
        $fonte->expects($this->exactly(count($escolas)))->method('para')
            ->willReturnCallback(function (School $escola, SchoolYear $recebido, string $data) use ($ano, $montagens, $inverter): array {
                $this->assertSame($ano, $recebido);
                $this->assertSame('2026-05-27', $data);
                $montagem = $montagens[$escola->id] ?? $this->montagem($escola);
                if ($inverter) {
                    $montagem['registros'] = array_reverse($montagem['registros']);
                }

                return $montagem;
            });

        return (new SerializadorDeArquivo($fonte, new ValidadorDeArquivo))->para($escolas, $ano, '2026-05-27');
    }

    public function test_container_usa_montagem_real(): void
    {
        $this->assertInstanceOf(MontagemDaEscola::class, app(FonteMontagemDaEscola::class));
        $this->assertInstanceOf(SerializadorDeArquivo::class, app(SerializadorDeArquivo::class));
    }

    public function test_round_trip_e_formato_byte_a_byte(): void
    {
        $escola = $this->escola(1);
        $montagem = $this->montagem($escola, [0 => [6 => 'Escola Fictícia'], 2 => [5 => '3º Ano Árvore']]);
        $resultado = $this->gerar([$escola], [$escola->id => $montagem]);
        $this->assertCount(1, $resultado['lotes'], json_encode($resultado['resumo']));
        $lote = $resultado['lotes'][0];
        $bytes = $lote['conteudo'];
        $this->assertStringEndsWith("99|\r\n", $bytes);
        $this->assertDoesNotMatchRegularExpression('/(?<!\r)\n|\r(?!\n)/', $bytes);
        $this->assertStringContainsString("3\xBA ANO ARVORE", $bytes);
        $this->assertStringContainsString('|ESCOLA FICTICIA|', $bytes);
        $this->assertStringNotContainsString('3º', $bytes);
        $this->assertStringContainsString('||', $bytes);
        $linhas = explode("\r\n", substr($bytes, 0, -2));
        $this->assertSame('99|', array_pop($linhas));
        $this->assertSame(['00', '10', '20', '30', '30', '30', '40', '50', '60'], array_map(fn ($l) => substr($l, 0, 2), $linhas));
        foreach ($linhas as $linha) {
            $tipo = substr($linha, 0, 2);
            $this->assertSame(count(Leiaute::do(2026)->campos($tipo)) - 1, substr_count($linha, '|'));
            $this->assertCount(count(Leiaute::do(2026)->campos($tipo)), explode('|', $linha));
        }
        $this->assertFalse(str_ends_with($linhas[2], '|'), 'Último campo preenchido: sem pipe extra.');
        $this->assertStringEndsWith('|', $linhas[0], 'Campo final vazio conserva o separador necessário.');
        $validacao = (new ValidadorDeArquivo)->conferir($bytes, $lote['nome']);
        $this->assertTrue($validacao['valido'], json_encode($validacao['recusas']));
        $this->assertSame([], $validacao['avisos']);
        $this->assertSame(hash('sha256', $bytes), $resultado['resumo']['lotes'][0]['sha256']);
        $this->assertSame(strlen($bytes), $resultado['resumo']['lotes'][0]['bytes']);
        $this->assertSame(1, $resultado['resumo']['total_incluidas']);
        $this->assertSame(0, $resultado['resumo']['total_excluidas']);
    }

    public function test_escola_com_recusa_fica_fora_sem_prejudicar_outra_e_sem_expor_dados(): void
    {
        $a = $this->escola(1);
        $b = $this->escola(2);
        $pendencias = [
            new Pendencia('30', 5, 'CPFSECRETO FICTICIO'),
            new Pendencia('30', 6, 'NOMESECRETO FICTICIO'),
            new Pendencia('60', 5, 'VINCULOSECRETO FICTICIO'),
            new Pendencia('00', 2, 'AVISOSECRETO FICTICIO', Pendencia::AVISO),
        ];
        $resultado = $this->gerar([$a, $b], [$a->id => $this->montagem($a, [], $pendencias)]);
        $this->assertCount(1, $resultado['lotes']);
        $this->assertStringNotContainsString($a->inep_code, $resultado['lotes'][0]['conteudo']);
        $this->assertStringContainsString($b->inep_code, $resultado['lotes'][0]['conteudo']);
        $resumo = $resultado['resumo'];
        $this->assertSame(1, $resumo['total_incluidas']);
        $this->assertSame(1, $resumo['total_excluidas']);
        $this->assertSame('montagem', $resumo['escolas'][0]['motivo']);
        $this->assertSame(2, $resumo['escolas'][0]['recusas_por_registro']['30']);
        $this->assertSame(1, $resumo['escolas'][0]['recusas_por_registro']['60']);
        $this->assertSame(0, $resumo['escolas'][0]['recusas_por_registro']['00']);
        $this->assertStringNotContainsString('SECRETO', json_encode($resumo));
        $this->assertStringNotContainsString('PESSOA FICTICIA', json_encode($resumo));
    }

    public function test_nenhuma_escola_pronta_e_lista_vazia_nao_criam_lote(): void
    {
        $a = $this->escola(1);
        $resultado = $this->gerar([$a], [$a->id => $this->montagem($a, [], [new Pendencia('00', 22, 'Cadastro pendente')])]);
        $this->assertSame([], $resultado['lotes']);
        $this->assertSame([], $resultado['resumo']['lotes']);
        $this->assertSame(1, $resultado['resumo']['total_excluidas']);
        $this->assertSame([], $this->gerar([])['lotes']);
    }

    public function test_101_escolas_geram_dois_lotes_validos_e_nomes_distintos(): void
    {
        $escolas = array_map(fn (int $i): School => $this->escola($i), range(1, 101));
        $resultado = $this->gerar(array_reverse($escolas));
        $this->assertCount(2, $resultado['lotes']);
        $this->assertSame(101, $resultado['resumo']['total_incluidas']);
        $this->assertSame([100, 1], array_column($resultado['resumo']['lotes'], 'escolas'));
        $this->assertSame(['CENSO_2026_001.txt', 'CENSO_2026_002.txt'], array_column($resultado['lotes'], 'nome'));
        foreach ($resultado['lotes'] as $i => $lote) {
            $this->assertLessThanOrEqual(20, strlen($lote['nome']));
            $this->assertSame(1, substr_count($lote['conteudo'], "\r\n99|\r\n"));
            $validacao = (new ValidadorDeArquivo)->conferir($lote['conteudo'], $lote['nome']);
            $this->assertTrue($validacao['valido'], json_encode($validacao['recusas']));
            $this->assertSame($i === 0 ? 100 : 1, $validacao['escolas']);
        }
    }

    public function test_mesmos_dados_geram_mesmos_bytes_e_hash_independentemente_da_ordem(): void
    {
        $a = $this->escola(1);
        $b = $this->escola(2);
        $primeiro = $this->gerar([$a, $b]);
        $segundo = $this->gerar([$b, $a], inverter: true);
        $this->assertSame($primeiro, $segundo);
        $this->assertSame(hash('sha256', $primeiro['lotes'][0]['conteudo']), $primeiro['resumo']['lotes'][0]['sha256']);
    }

    public function test_recusa_do_validador_retem_lote_inteiro_e_resumo_so_por_regra(): void
    {
        $a = $this->escola(1);
        $b = $this->escola(2);
        $montagem = $this->montagem($a, [8 => [3 => 'PESSOASECRETA']]);
        $resultado = $this->gerar([$a, $b], [$a->id => $montagem]);
        $this->assertSame([], $resultado['lotes']);
        $this->assertSame(2, $resultado['resumo']['total_excluidas']);
        $this->assertSame('recusado', $resultado['resumo']['lotes'][0]['situacao']);
        $this->assertArrayHasKey('60.3.1', $resultado['resumo']['lotes'][0]['recusas_por_regra']);
        $this->assertSame(['validacao_lote', 'validacao_lote'], array_column($resultado['resumo']['escolas'], 'motivo'));
        $this->assertStringNotContainsString('PESSOASECRETA', json_encode($resultado));
    }

    public function test_nao_trunca_nem_remove_separadores_ou_bytes_invalidos(): void
    {
        $a = $this->escola(1);
        foreach ([str_repeat('A', 101), 'ESCOLA|FICTICIA', "ESCOLA\nFICTICIA", 'ESCOLA 😀', "\xFF"] as $valor) {
            $resultado = $this->gerar([$a], [$a->id => $this->montagem($a, [0 => [6 => $valor]])]);
            $this->assertSame([], $resultado['lotes']);
            $this->assertSame('serializacao', $resultado['resumo']['escolas'][0]['motivo']);
            $this->assertSame(1, $resultado['resumo']['escolas'][0]['recusas_por_registro']['00']);
        }
    }
}
