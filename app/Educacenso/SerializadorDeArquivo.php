<?php

namespace App\Educacenso;

use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use InvalidArgumentException;

/**
 * Serialização local de escolas completas. Os bytes são sensíveis e ficam
 * exclusivamente em memória; autorização, auditoria e download são externos.
 */
final class SerializadorDeArquivo
{
    private const EDICAO = ModoGeracao::EDICAO;

    private const REGISTROS = ['00', '10', '20', '30', '40', '50', '60'];

    private const TERMINADOR = "99|\r\n";

    private const LIMITE_ESCOLAS = 100;

    public function __construct(
        private readonly FonteMontagemDaEscola $montagem,
        private readonly ValidadorDeArquivo $validador,
    ) {}

    /**
     * @param  iterable<School>  $escolas  já selecionadas pelo chamador autorizado
     * @return array{lotes: list<array{nome: string, conteudo: string}>, resumo: array}
     */
    public function para(iterable $escolas, SchoolYear $ano, string $dataReferencia, bool $ensaio = false): array
    {
        ModoGeracao::exigir($ano->year, $ensaio);
        $leiaute = Leiaute::do(self::EDICAO);
        $resultado = ['lotes' => [], 'resumo' => [
            'ano_letivo' => $ano->year,
            'ano_leiaute' => $leiaute->ano,
            'ensaio' => $ensaio,
            'data_referencia' => $dataReferencia,
            'escolas' => [],
            'lotes' => [],
            'total_escolas' => 0,
            'total_incluidas' => 0,
            'total_excluidas' => 0,
            'total_lotes' => 0,
        ]];

        // Ordem estável, inclusive quando a consulta do chamador não ordenou.
        $lista = [];
        foreach ($escolas as $escola) {
            $lista[(string) $escola->id] = $escola;
        }
        $lista = array_values($lista);
        usort($lista, fn (School $a, School $b): int => strcmp((string) $a->inep_code, (string) $b->inep_code)
            ?: strcmp((string) $a->id, (string) $b->id));

        $conteudo = '';
        $indices = [];
        $sequencia = 0;
        foreach ($lista as $escola) {
            $montagem = $ensaio
                ? $this->montagem->para($escola, $ano, $dataReferencia, true)
                : $this->montagem->para($escola, $ano, $dataReferencia);
            $porRegra = [];
            $recusas = array_fill_keys(self::REGISTROS, 0);
            foreach ($montagem['pendencias'] as $item) {
                $p = $item['pendencia'];
                if ($p->recusa()) {
                    $tipo = in_array($p->registro, self::REGISTROS, true) ? $p->registro : 'outro';
                    $recusas[$tipo] = ($recusas[$tipo] ?? 0) + 1;
                    $regra = $p->regra ?? $item['regra'] ?? null;
                    if ($regra !== null) {
                        $porRegra[$regra] = ($porRegra[$regra] ?? 0) + 1;
                    }
                }
            }
            $indice = count($resultado['resumo']['escolas']);
            $resultado['resumo']['escolas'][] = [
                'escola_id' => $escola->id,
                'situacao' => 'excluida',
                'motivo' => 'montagem',
                'recusas_por_registro' => $recusas,
                'recusas_por_regra' => $porRegra,
                'lote' => null,
            ];
            // Nunca confiar só no sinalizador: qualquer recusa exclui tudo.
            if (! $montagem['pronta'] || $montagem['recusas'] !== 0 || array_sum($recusas) !== 0) {
                continue;
            }

            $bloco = $this->bloco($montagem['registros'], $leiaute);
            unset($montagem);
            if ($bloco['recusas'] !== []) {
                $resultado['resumo']['escolas'][$indice]['motivo'] = 'serializacao';
                foreach ($bloco['recusas'] as $tipo => $quantidade) {
                    $resultado['resumo']['escolas'][$indice]['recusas_por_registro'][$tipo] =
                        ($recusas[$tipo] ?? 0) + $quantidade;
                }

                continue;
            }
            // Também respeitar os 20 MiB do validador sem dividir uma escola.
            if (strlen($bloco['conteudo']) + strlen(self::TERMINADOR) > ValidadorDeArquivo::LIMITE_BYTES) {
                $resultado['resumo']['escolas'][$indice]['motivo'] = 'limite_tamanho';
                $resultado['resumo']['escolas'][$indice]['regra'] = '2';

                continue;
            }
            if (count($indices) === self::LIMITE_ESCOLAS
                || ($indices !== [] && strlen($conteudo) + strlen($bloco['conteudo']) + strlen(self::TERMINADOR) > ValidadorDeArquivo::LIMITE_BYTES)) {
                $this->fecharLote($resultado, $conteudo, $indices, ++$sequencia, $ano->year, $ensaio);
                $conteudo = '';
                $indices = [];
            }
            $conteudo .= $bloco['conteudo'];
            $indices[] = $indice;
        }
        if ($indices !== []) {
            $this->fecharLote($resultado, $conteudo, $indices, ++$sequencia, $ano->year, $ensaio);
        }
        $resultado['resumo']['total_escolas'] = count($resultado['resumo']['escolas']);
        $resultado['resumo']['total_incluidas'] = count(array_filter($resultado['resumo']['escolas'], fn (array $e): bool => $e['situacao'] === 'incluida'));
        $resultado['resumo']['total_excluidas'] = $resultado['resumo']['total_escolas'] - $resultado['resumo']['total_incluidas'];
        $resultado['resumo']['total_lotes'] = count($resultado['lotes']);

        return $resultado;
    }

    /**
     * Não modificar os registros de origem. Ordenar os bytes por registro e
     * pelo conteúdo dentro do tipo, sem depender da ordem retornada pelo banco.
     *
     * @return array{conteudo: string, recusas: array}
     */
    private function bloco(array $registros, Leiaute $leiaute): array
    {
        $linhas = [];
        $recusas = [];
        foreach ($registros as $registro) {
            $tipo = $registro['registro'];
            if (! in_array($tipo, self::REGISTROS, true)) {
                $recusas['outro'] = ($recusas['outro'] ?? 0) + 1;

                continue;
            }
            $campos = $leiaute->campos($tipo);
            $valores = $registro['valores'];
            if (count($valores) !== count($campos) || array_diff_key($campos, $valores) !== []
                || ($valores[1] ?? null) !== $tipo) {
                $recusas[$tipo] = ($recusas[$tipo] ?? 0) + 1;

                continue;
            }
            $partes = [];
            $invalida = false;
            foreach ($campos as $numero => $campo) {
                $valor = $valores[$numero];
                // Separadores e controles jamais podem desaparecer na
                // normalização de texto ou criar campos/linhas adicionais.
                if ($valor !== null && (! is_string($valor) || ! mb_check_encoding($valor, 'UTF-8')
                    || preg_match('/[|\x00-\x1F\x7F-\x9F]/u', $valor) === 1)) {
                    $invalida = true;
                    $recusas[$tipo] = ($recusas[$tipo] ?? 0) + 1;

                    continue;
                }
                $normalizado = in_array($campo->tipo, ['alfa', 'email'], true) ? Texto::normalizar($valor) : $valor;
                if (ValidadorDeCampo::conferir($campo, $normalizado) !== []) {
                    $invalida = true;
                    $recusas[$tipo] = ($recusas[$tipo] ?? 0) + 1;

                    continue;
                }
                try {
                    $partes[] = Texto::iso88591($normalizado ?? '');
                } catch (InvalidArgumentException) {
                    $invalida = true;
                    $recusas[$tipo] = ($recusas[$tipo] ?? 0) + 1;
                }
            }
            if (! $invalida) {
                // Se o último campo for vazio, o separador dele é necessário.
                // Não acrescentar nenhum pipe além dos N-1 separadores.
                $linhas[] = implode('|', $partes);
            }
        }
        if ($recusas !== []) {
            return ['conteudo' => '', 'recusas' => $recusas];
        }
        sort($linhas, SORT_STRING);

        return ['conteudo' => $linhas === [] ? '' : implode("\r\n", $linhas)."\r\n", 'recusas' => []];
    }

    private function fecharLote(array &$resultado, string $conteudo, array $indices, int $sequencia, int $anoLetivo, bool $ensaio): void
    {
        $nome = sprintf('%s_%d_%03d.txt', $ensaio ? 'ENSAIO' : 'CENSO', $anoLetivo, $sequencia);
        $conteudo .= self::TERMINADOR;
        $validacao = $this->validador->conferir($conteudo, $nome);
        $resumo = [
            'nome' => $nome,
            'escolas' => count($indices),
            'bytes' => strlen($conteudo),
            'sha256' => hash('sha256', $conteudo),
            'situacao' => $validacao['valido'] ? 'aceito_localmente' : 'recusado',
            'recusas_total' => $validacao['recusas_total'],
            'avisos_total' => $validacao['avisos_total'],
            'diagnosticos_omitidos' => $validacao['diagnosticos_omitidos'],
            'recusas_por_regra' => $this->porRegra($validacao['recusas']),
            'avisos_por_regra' => $this->porRegra($validacao['avisos']),
        ];
        $resultado['resumo']['lotes'][] = $resumo;
        if ($validacao['valido']) {
            $resultado['lotes'][] = ['nome' => $nome, 'conteudo' => $conteudo];
        }
        foreach ($indices as $indice) {
            $resultado['resumo']['escolas'][$indice]['lote'] = $nome;
            $resultado['resumo']['escolas'][$indice]['situacao'] = $validacao['valido'] ? 'incluida' : 'excluida';
            $resultado['resumo']['escolas'][$indice]['motivo'] = $validacao['valido'] ? null : 'validacao_lote';
        }
    }

    /** Só código de regra e quantidade, nunca mensagens ou dados de origem. */
    private function porRegra(array $diagnosticos): array
    {
        $contagens = [];
        foreach ($diagnosticos as $p) {
            $regra = $p['regra'];
            $contagens[$regra] = ($contagens[$regra] ?? 0) + 1;
        }
        ksort($contagens, SORT_STRING);

        return $contagens;
    }
}
