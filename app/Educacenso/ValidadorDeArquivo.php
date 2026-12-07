<?php

namespace App\Educacenso;

/**
 * Validação local, somente leitura, do conteúdo já recebido em memória.
 * Não é homologação do Inep nem executa os montadores de cadastro.
 */
final class ValidadorDeArquivo
{
    public const LIMITE_BYTES = 20 * 1024 * 1024;

    public const LIMITE_DIAGNOSTICOS = 1000;

    private const CONTAGEM = ['00' => '4', '10' => '5', '20' => '6', '30' => '7', '40' => '8', '50' => '9', '60' => '10'];

    private const ORDEM = [
        '00' => ['11', [null, '40', '60']],
        '10' => ['12', ['00']],
        '20' => ['13', ['10', '20']],
        '30' => ['14', ['00', '20', '30']],
        '40' => ['15', ['30', '40']],
        '50' => ['16', ['40', '50']],
        '60' => ['17', ['50', '60']],
    ];

    public function conferir(string $conteudo, string $nome): array
    {
        $leiaute = Leiaute::do(2026);
        $resultado = [
            'ano_leiaute' => $leiaute->ano,
            'valido' => false,
            'linhas' => 0,
            'escolas' => 0,
            'contagens' => array_fill_keys([...array_keys(self::CONTAGEM), 99], 0),
            'recusas' => [],
            'avisos' => [],
            'recusas_total' => 0,
            'avisos_total' => 0,
            'diagnosticos_omitidos' => 0,
            'nao_verificaveis' => $this->processamento($leiaute),
            'escopo' => 'Estrutura, formato dos campos e referências locais solicitadas; não substitui a validação integral das regras condicionais, tabelas auxiliares, vínculos entre escolas ou o processamento do Inep.',
        ];

        // Nome completo, inclusive extensão; não devolver o nome recebido.
        if (strlen($nome) > 20 || preg_match('/\A[A-Za-z0-9_]+\.txt\z/D', $nome) !== 1) {
            $this->pendencia($resultado, null, null, null, '2', 'Nome de arquivo inválido: use até 20 caracteres, extensão .txt, letras sem acento, números ou sublinhado.');
        }
        $bytes = strlen($conteudo);
        if ($bytes > self::LIMITE_BYTES) {
            $this->pendencia($resultado, null, null, null, '2', 'Arquivo ultrapassa o limite de tamanho permitido.');

            return $resultado;
        }

        // Todos os campos V6 têm tamanho conhecido. Não criar substring ou
        // array de campos desproporcional se uma linha malformada for enorme.
        $limiteLinha = 3;
        foreach (array_keys(self::CONTAGEM) as $tipo) {
            $campos = $leiaute->campos(sprintf('%02d', $tipo));
            $limiteLinha = max($limiteLinha, count($campos) + array_sum(array_map(fn (Campo $c): int => $c->tamanho ?? 0, $campos)));
        }

        $escola = null;
        $codigosEscola = [];
        $anterior = null;
        $terminou = false;
        $offset = 0;
        while ($offset < $bytes) {
            $numero = ++$resultado['linhas'];
            $lf = strpos($conteudo, "\n", $offset);
            $fim = $lf === false ? $bytes : $lf;
            $crlf = $lf !== false && $fim > $offset && $conteudo[$fim - 1] === "\r";
            $comprimento = $fim - $offset - (int) $crlf;
            $inicio = $offset;
            $offset = $lf === false ? $bytes : $lf + 1;

            if ($lf !== false && ! $crlf) {
                $this->pendencia($resultado, $numero, null, null, 'CRLF', 'Quebra de linha deve ser CRLF, conforme orientação do Inep.');
            }
            if ($comprimento > $limiteLinha) {
                $this->pendencia($resultado, $numero, null, null, 'tamanho_linha', 'Linha excede o tamanho máximo possível do leiaute.');

                continue;
            }
            $linha = substr($conteudo, $inicio, $comprimento);
            // ISO-8859-1 mapeia todos os bytes. Controles fora de CRLF e
            // sequências não ASCII que formam UTF-8 são recusados; ASCII
            // puro é comum às duas codificações e é aceito.
            if (preg_match('/[\x00-\x1F\x7F-\x9F]/', $linha) === 1
                || (preg_match('/[\x80-\xFF]/', $linha) === 1 && mb_check_encoding($linha, 'UTF-8'))) {
                $this->pendencia($resultado, $numero, null, null, '1', 'Linha contém bytes incompatíveis com o formato ISO-8859-1 exigido.');
                if (str_contains($linha, "\r")) {
                    $this->pendencia($resultado, $numero, null, null, 'CRLF', 'Quebra de linha isolada ou caractere de controle inválido.');
                }

                continue;
            }
            $valores = explode('|', mb_convert_encoding($linha, 'UTF-8', 'ISO-8859-1'));
            $tipo = $valores[0];
            if (! isset(self::CONTAGEM[$tipo]) && $tipo !== '99') {
                $this->pendencia($resultado, $numero, null, null, '3', 'Tipo de registro ausente ou não reconhecido.');

                continue;
            }
            $resultado['contagens'][$tipo]++;
            if ($terminou) {
                $this->pendencia($resultado, $numero, $tipo, null, '22', 'Não pode haver registro depois do terminador único.');

                continue;
            }
            if ($tipo === '99') {
                $this->fecharEscola($escola, $resultado);
                $escola = null;
                $terminou = true;
                if ($linha !== '99|') {
                    $this->pendencia($resultado, $numero, '99', null, '22', 'O terminador deve ser exatamente o registro 99 seguido de um pipe.');
                }

                continue;
            }
            [$regraOrdem, $precedentes] = self::ORDEM[$tipo];
            // Regra 18: uma escola paralisada ou extinta pode ter apenas o
            // registro 00. A situação já foi validada no bloco anterior.
            // Os blocos com 30 e 40 seguem a ordem original; as regras de
            // quantidade e vínculos continuam sendo conferidas no fechamento.
            $fimDeEscolaNaoAtiva = $tipo === '00' && $anterior === '00'
                && in_array($escola['situacao'] ?? null, ['2', '3'], true);
            if (! $fimDeEscolaNaoAtiva && ! in_array($anterior, $precedentes, true)) {
                $this->pendencia($resultado, $numero, $tipo, 1, $regraOrdem, 'Registro fora da ordem definida pelo leiaute.');
            }
            $anterior = $tipo;
            if ($tipo === '00') {
                $this->fecharEscola($escola, $resultado);
                $escola = ['linha' => $numero, 'codigo' => null, 'situacao' => null, 'quantidades' => [], 'pessoas' => [], 'ids_inep' => [], 'turmas' => []];
                $resultado['escolas']++;
                if ($resultado['escolas'] === 101) {
                    $this->pendencia($resultado, $numero, '00', null, '23', 'Arquivo ultrapassa o limite de escolas permitido.');
                }
            } elseif ($escola === null) {
                $this->pendencia($resultado, $numero, $tipo, 2, '11', 'Registro sem abertura de escola pelo registro 00.');
            }
            if ($escola !== null) {
                $escola['quantidades'][$tipo] = ($escola['quantidades'][$tipo] ?? 0) + 1;
                if (in_array($tipo, RegrasDaEscola::registrosProibidos($escola['situacao']), true)) {
                    $this->pendencia($resultado, $numero, $tipo, null, '18', 'Registro não permitido para escola paralisada ou extinta.');
                }
            }

            $campos = $leiaute->campos($tipo);
            $esperados = count($campos);
            // Um campo final vazio exige seu separador. Só descartar pipe
            // quando de fato produzir exatamente um campo a mais.
            if (count($valores) === $esperados + 1 && end($valores) === '') {
                array_pop($valores);
                $this->pendencia($resultado, $numero, $tipo, null, 'pipe_final', 'Pipe final desnecessário ignorado na contagem.', aviso: true);
            }
            if (count($valores) !== $esperados) {
                $this->pendencia($resultado, $numero, $tipo, null, self::CONTAGEM[$tipo], 'Quantidade de campos diferente da definida no leiaute.');

                continue;
            }
            $validos = [];
            foreach ($campos as $campoNumero => $campo) {
                $valor = $valores[$campoNumero - 1];
                $problemas = ValidadorDeCampo::conferir($campo, $valor === '' ? null : $valor);
                if ($problemas !== []) {
                    // O validador genérico pode incluir caracteres recebidos.
                    // Nunca encaminhar suas mensagens ou valores ao resultado.
                    $this->pendencia($resultado, $numero, $tipo, $campoNumero, $tipo.'.'.$campoNumero.'.formato',
                        'Campo não atende à obrigatoriedade, ao tamanho, ao formato ou aos caracteres permitidos pelo leiaute.');
                } else {
                    $validos[$campoNumero] = true;
                }
            }
            if ($escola === null) {
                continue;
            }
            if ($tipo === '00') {
                $escola['situacao'] = isset($validos[3]) ? $valores[2] : null;
                if (isset($validos[2])) {
                    $codigo = $valores[1];
                    if (isset($codigosEscola[$codigo])) {
                        $this->pendencia($resultado, $numero, '00', 2, '20', 'Código de escola repetido em outro bloco do arquivo.');
                    }
                    // Limite de escolas já é recusa; não acumular códigos sem limite.
                    if (count($codigosEscola) < 100) {
                        $codigosEscola[$codigo] = true;
                    }
                    $escola['codigo'] = $codigo;
                }

                continue;
            }
            if ($escola['codigo'] === null || $valores[1] !== $escola['codigo']) {
                $this->pendencia($resultado, $numero, $tipo, 2, $tipo.'.2.1', 'Código de escola não corresponde ao registro 00 do bloco.');

                continue;
            }
            $this->referencias($escola, $resultado, $numero, $tipo, $valores, $validos);
        }

        $this->fecharEscola($escola, $resultado);
        if (! $terminou) {
            $this->pendencia($resultado, null, '99', null, '22', 'Falta o terminador único no fim do arquivo.');
        }
        if ($resultado['escolas'] === 0) {
            $this->pendencia($resultado, null, '00', null, '11', 'Arquivo não contém escola iniciada pelo registro 00.');
        }
        $resultado['valido'] = $resultado['recusas_total'] === 0;

        return $resultado;
    }

    /** Só índices de chaves necessárias da escola em curso; não guardar linhas ou campos pessoais. */
    private function referencias(array &$escola, array &$resultado, int $linha, string $tipo, array $valores, array $validos): void
    {
        $codigo = $valores[2];
        if ($tipo === '20') {
            if (isset($validos[3])) {
                if (isset($escola['turmas'][$codigo])) {
                    $this->pendencia($resultado, $linha, '20', 3, '20.3.1', 'Código de turma repetido na escola.');
                } else {
                    $escola['turmas'][$codigo] = ['linha' => $linha, '50' => false, '60' => false];
                }
            }

            return;
        }
        if ($tipo === '30') {
            if (isset($validos[3])) {
                if (isset($escola['pessoas'][$codigo])) {
                    $this->pendencia($resultado, $linha, '30', 3, '30.3.1', 'Código próprio de pessoa repetido na escola.');
                } else {
                    // Sinal negativo indica que o código tem vínculo; não
                    // guardar nome, CPF, nascimento, raça ou deficiência.
                    $escola['pessoas'][$codigo] = $linha;
                    if (isset($validos[4]) && $valores[3] !== '') {
                        $escola['ids_inep'][$codigo] = $valores[3];
                    }
                }
            }

            return;
        }
        if (! in_array($tipo, ['40', '50', '60'], true)) {
            return;
        }

        $pessoaExiste = isset($escola['pessoas'][$codigo]);
        if (! $pessoaExiste) {
            $this->pendencia($resultado, $linha, $tipo, 3, $tipo.'.3.1', 'Vínculo sem pessoa correspondente no registro 30 da escola.');
        } else {
            $escola['pessoas'][$codigo] = -abs($escola['pessoas'][$codigo]);
            if ($valores[3] !== ($escola['ids_inep'][$codigo] ?? '')) {
                $this->pendencia($resultado, $linha, $tipo, 4, $tipo.'.4.1', 'Identificação Inep não corresponde à do registro 30 vinculado.');
            }
        }
        if ($tipo !== '40') {
            $turma = $valores[4];
            if (! isset($escola['turmas'][$turma])) {
                $this->pendencia($resultado, $linha, $tipo, 5, $tipo.'.5.1', RegrasDaEscola::TURMA_AUSENTE);
            } elseif ($pessoaExiste) {
                $escola['turmas'][$turma][$tipo] = true;
            }
        }
    }

    private function fecharEscola(?array $escola, array &$resultado): void
    {
        if ($escola === null) {
            return;
        }
        foreach (RegrasDaEscola::regrasDeQuantidade($escola['situacao'], $escola['quantidades']) as $problema) {
            $this->pendencia($resultado, $escola['linha'], '00', null, $problema['regra'], $problema['mensagem']);
        }
        foreach ($escola['turmas'] as $turma) {
            foreach (RegrasDaEscola::regrasDeVinculosDaTurma($turma['60'], $turma['50']) as $regra => $mensagem) {
                $this->pendencia($resultado, $turma['linha'], '20', null, (string) $regra, $mensagem);
            }
        }
        foreach ($escola['pessoas'] as $linha) {
            if ($linha > 0) {
                $this->pendencia($resultado, $linha, '30', 3, '30.3.2', 'Pessoa sem vínculo correspondente nesta escola.');
            }
        }
    }

    private function pendencia(array &$resultado, ?int $linha, ?string $registro, ?int $campo, string $regra, string $mensagem, bool $aviso = false): void
    {
        $chave = $aviso ? 'avisos' : 'recusas';
        $resultado[$chave.'_total']++;
        if (count($resultado[$chave]) >= self::LIMITE_DIAGNOSTICOS) {
            $resultado['diagnosticos_omitidos']++;

            return;
        }
        $resultado[$chave][] = ['linha' => $linha, 'registro' => $registro, 'campo' => $campo, 'regra' => $regra, 'mensagem' => $mensagem];
    }

    /** Catálogo fixo da parte de processamento que a leitura local não simula. */
    private function processamento(Leiaute $leiaute): array
    {
        $saida = [];
        foreach ($leiaute->regrasGerais() as $regra) {
            if (str_contains($regra['momento'] ?? '', 'Processamento')) {
                $saida[] = ['registro' => null, 'campo' => null, 'regra' => (string) $regra['n'], 'mensagem' => 'Parte de processamento pelo Inep não verificada localmente.'];
            }
        }
        foreach ($leiaute->registros() as $tipo) {
            $tipo = sprintf('%02d', $tipo);
            foreach ($leiaute->campos($tipo) as $campo) {
                foreach ($campo->regras as $indice => $regra) {
                    if (str_contains($regra['momento'] ?? '', 'Processamento')) {
                        $codigo = $regra['n'] ?? (string) ($indice + 1);
                        $saida[] = ['registro' => $tipo, 'campo' => $campo->numero, 'regra' => $tipo.'.'.$campo->numero.'.'.$codigo,
                            'mensagem' => 'Parte de processamento pelo Inep não verificada localmente.'];
                    }
                }
            }
        }

        return $saida;
    }
}
