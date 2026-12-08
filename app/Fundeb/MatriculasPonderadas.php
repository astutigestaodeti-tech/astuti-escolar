<?php

namespace App\Fundeb;

use InvalidArgumentException;
use OverflowException;
use UnexpectedValueException;

/** Simulação exclusivamente interna sobre contagens do UniversoFundeb. */
final class MatriculasPonderadas
{
    public const ROTULO = 'Simulação local de matrículas ponderadas, não é cálculo oficial do FNDE nem previsão de repasse';

    private const ESCALA = 1000;

    private const PENDENCIAS = [
        'alocacao_nao_comprovada', 'sem_etapa', 'etapa_divergente', 'sem_jornada',
        'dependencia_nao_comprovada', 'fora_escopo_municipal', 'tipo_fora_escopo',
        'segmento_sem_fator', 'vinculo_ambiguo', 'aee_sem_escolarizacao_comprovada', 'aee_multiplo',
    ];

    public function __construct(private readonly FontesOficiais $fontes) {}

    /**
     * Não reclassifica matrículas nem consulta o banco. Somente a escola
     * preserva a associação entre o multiplicador territorial e a base.
     * A rede é sempre a soma das contribuições calculadas nas escolas.
     */
    public function para(array $universo): array
    {
        $ano = $universo['ano_letivo'] ?? null;
        $revisao = $universo['revisao_fontes'] ?? null;
        self::exigir(is_int($ano) && $ano >= 1 && $ano <= 9999
            && ($universo['exercicio_fontes'] ?? null) === $ano
            && ($revisao === null || is_int($revisao) && $revisao > 0)
            && is_bool($universo['disponivel'] ?? null)
            && ($universo['uso_interno'] ?? null) === true
            && ($universo['exige_projecao_de_divulgacao'] ?? null) === true
            && is_array($universo['escolas'] ?? null)
            && is_array($universo['rede'] ?? null));
        $catalogo = $this->fontes->carregar($ano);
        $fatores = $catalogo['fatores'] ?? [];
        $motivoGeral = match (true) {
            ! $universo['disponivel'] => 'universo_indisponivel',
            $fatores === [] => 'fatores_nao_publicados',
            $catalogo['revisao'] !== $revisao => 'revisao_divergente',
            default => null,
        };
        $rede = $this->contagens($universo['rede']);
        $reconciliacao = [
            'candidatos' => 0, 'matriculas' => 0, 'matriculas_base' => 0,
            'matriculas_adicionais' => 0, 'pendentes' => 0, 'pendencias' => [], 'segmentos' => [],
        ];
        $escolas = $detalhesRede = [];
        $motivoRede = $motivoGeral;
        foreach ($universo['escolas'] as $id => $entrada) {
            // O contrato contém apenas UUIDs das escolas, nunca IDs de alunos.
            self::exigir(is_string($id) && preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $id) === 1);
            $contagens = $this->contagens($entrada);
            $this->reconciliar($reconciliacao, $contagens);
            $motivo = $motivoGeral;
            $detalhes = [];
            if ($motivo === null) {
                [$motivo, $detalhes] = $this->calcularEscola($contagens, $fatores);
            }
            if ($motivo !== null) {
                $motivoRede ??= 'escola_com_ponderacao_indisponivel';
            } else {
                foreach ($detalhes as $chave => $linha) {
                    $this->acumular($detalhesRede, $chave, $linha);
                }
            }
            $escolas[$id] = $this->saida($contagens, $motivo, $detalhes);
        }
        // Nunca aceitar totais de rede sem correspondência com as escolas.
        foreach (['candidatos', 'matriculas', 'matriculas_base', 'matriculas_adicionais', 'pendentes'] as $campo) {
            self::exigir($rede[$campo] === $reconciliacao[$campo]);
        }
        foreach (['pendencias', 'segmentos'] as $campo) {
            $esperado = $rede[$campo];
            $apurado = $reconciliacao[$campo];
            ksort($esperado);
            ksort($apurado);
            self::exigir($esperado === $apurado);
        }
        ksort($escolas);

        return [
            'rotulo' => self::ROTULO,
            'ano_letivo' => $ano,
            'exercicio_fontes' => $ano,
            'revisao_fontes' => $catalogo['revisao'] ?? null,
            'revisao_universo' => $revisao,
            'referencia' => $this->data($universo['referencia'] ?? null),
            'atributos_na_emissao' => $this->data($universo['atributos_na_emissao'] ?? null),
            'uso_interno' => true,
            'exige_projecao_de_divulgacao' => true,
            'estado' => $motivoRede === null ? 'simulacao_local' : 'desconhecido',
            'escolas' => $escolas,
            'rede' => $this->saida($rede, $motivoRede, $detalhesRede),
        ];
    }

    /** Só os campos agregados necessários; pendências têm vocabulário fechado. */
    private function contagens(mixed $entrada): array
    {
        self::exigir(is_array($entrada));
        $dados = [];
        foreach (['candidatos', 'matriculas', 'matriculas_base', 'matriculas_adicionais', 'pendentes'] as $campo) {
            $dados[$campo] = self::contagem($entrada[$campo] ?? null);
        }
        self::exigir(self::somar($dados['matriculas_base'], $dados['matriculas_adicionais']) === $dados['matriculas']
            && self::somar($dados['matriculas'], $dados['pendentes']) === $dados['candidatos']);
        self::exigir(is_array($entrada['pendencias'] ?? null) && is_array($entrada['segmentos'] ?? null));
        $dados['pendencias'] = [];
        $n = 0;
        foreach ($entrada['pendencias'] as $motivo => $quantidade) {
            self::exigir(in_array($motivo, self::PENDENCIAS, true));
            $quantidade = self::contagem($quantidade);
            $n = self::somar($n, $quantidade);
            if ($quantidade > 0) {
                $dados['pendencias'][$motivo] = $quantidade;
            }
        }
        self::exigir($n === $dados['pendentes']);
        $dados['segmentos'] = [];
        $tipos = ['base' => 0, 'adicional' => 0, 'multiplicador' => 0];
        foreach ($entrada['segmentos'] as $id => $segmento) {
            self::exigir(is_string($id) && preg_match('/\A[a-z][a-z0-9_]*\z/', $id) === 1
                && is_array($segmento) && in_array($segmento['tipo'] ?? null, ['base', 'adicional', 'multiplicador'], true));
            $tipo = $segmento['tipo'];
            $quantidade = self::contagem($segmento['matriculas'] ?? null);
            $tipos[$tipo] = self::somar($tipos[$tipo], $quantidade);
            if ($quantidade > 0) {
                $dados['segmentos'][$id] = ['tipo' => $tipo, 'matriculas' => $quantidade];
            }
        }
        self::exigir($tipos['base'] === $dados['matriculas_base']
            && $tipos['adicional'] === $dados['matriculas_adicionais']
            && $tipos['multiplicador'] <= $dados['matriculas_base']);

        return $dados;
    }

    private function reconciliar(array &$rede, array $escola): void
    {
        foreach (['candidatos', 'matriculas', 'matriculas_base', 'matriculas_adicionais', 'pendentes'] as $campo) {
            $rede[$campo] = self::somar($rede[$campo], $escola[$campo]);
        }
        foreach ($escola['pendencias'] as $motivo => $quantidade) {
            $rede['pendencias'][$motivo] = self::somar($rede['pendencias'][$motivo] ?? 0, $quantidade);
        }
        foreach ($escola['segmentos'] as $id => $segmento) {
            $rede['segmentos'][$id] ??= ['tipo' => $segmento['tipo'], 'matriculas' => 0];
            self::exigir($rede['segmentos'][$id]['tipo'] === $segmento['tipo']);
            $rede['segmentos'][$id]['matriculas'] = self::somar($rede['segmentos'][$id]['matriculas'], $segmento['matriculas']);
        }
    }

    private function calcularEscola(array $dados, array $fatores): array
    {
        $multiplicador = null;
        foreach ($dados['segmentos'] as $id => $segmento) {
            if (($fatores[$id]['tipo'] ?? null) !== $segmento['tipo']) {
                return ['segmento_sem_fator', []];
            }
            if ($segmento['tipo'] === 'multiplicador') {
                // UniversoFundeb aplica o mesmo território a toda a base
                // da escola. Marginais parciais não permitem reconstruir
                // combinações de etapa e território; não distribuir por estimativa.
                if ($multiplicador !== null || $segmento['matriculas'] !== $dados['matriculas_base']) {
                    return ['associacao_territorial_nao_comprovada', []];
                }
                $multiplicador = $id;
            }
        }
        $detalhes = [];
        foreach ($dados['segmentos'] as $id => $segmento) {
            if ($segmento['tipo'] === 'multiplicador') {
                continue;
            }
            $territorio = $segmento['tipo'] === 'base' ? $multiplicador : null;
            $linha = [
                'segmento' => $id,
                'tipo' => $segmento['tipo'],
                'multiplicador' => $territorio,
                'matriculas' => $segmento['matriculas'],
            ];
            foreach (['vaaf', 'vaat'] as $campo) {
                $base = self::milesimos($fatores[$id][$campo]);
                $mult = $territorio === null ? self::ESCALA : self::milesimos($fatores[$territorio][$campo]);
                // Dois fatores com até três casas podem produzir seis casas.
                $linha[$campo] = self::multiplicar(self::multiplicar($segmento['matriculas'], $base), $mult);
            }
            $chave = $id.'|'.($territorio ?? '');
            $detalhes[$chave] = $linha;
        }

        return [null, $detalhes];
    }

    private function acumular(array &$total, string $chave, array $linha): void
    {
        if (! isset($total[$chave])) {
            $total[$chave] = $linha;

            return;
        }
        foreach (['matriculas', 'vaaf', 'vaat'] as $campo) {
            $total[$chave][$campo] = self::somar($total[$chave][$campo], $linha[$campo]);
        }
    }

    private function saida(array $dados, ?string $motivo, array $detalhes): array
    {
        $pendencias = $dados['pendencias'];
        $incluidas = $motivo === null ? $dados['matriculas'] : 0;
        if ($motivo !== null && $dados['matriculas'] > 0) {
            // Não duplicar a contagem de pendências oriundas do universo.
            $pendencias['ponderacao_indisponivel'] = $dados['matriculas'];
        }
        ksort($pendencias);
        $somas = ['vaaf' => 0, 'vaat' => 0];
        $linhas = [];
        if ($motivo === null) {
            ksort($detalhes);
            foreach ($detalhes as $linha) {
                foreach (['vaaf', 'vaat'] as $campo) {
                    $somas[$campo] = self::somar($somas[$campo], $linha[$campo]);
                    $linha[$campo] = self::decimal($linha[$campo]);
                }
                $linhas[] = $linha;
            }
        }

        return [
            'estado' => $motivo === null ? 'simulacao_local' : 'desconhecido',
            'motivo' => $motivo,
            'candidatos' => $dados['candidatos'],
            'matriculas_incluidas' => $incluidas,
            'matriculas_excluidas' => $dados['candidatos'] - $incluidas,
            'pendencias' => $pendencias,
            'vaaf' => $motivo === null ? self::decimal($somas['vaaf']) : null,
            'vaat' => $motivo === null ? self::decimal($somas['vaat']) : null,
            'segmentos' => $linhas,
        ];
    }

    /** O catálogo atual usa números JSON de até duas casas; aceitar até três. */
    private static function milesimos(int|float $valor): int
    {
        // Converter uma única vez a representação decimal do fator.
        // Não multiplicar floats, não arredondar precisão não suportada.
        $literal = json_encode($valor, JSON_THROW_ON_ERROR);
        if (preg_match('/\A([0-9]{1,6})(?:\.([0-9]{1,3}))?\z/', $literal, $partes) !== 1) {
            throw new UnexpectedValueException('Precisão de fator não suportada pelo catálogo de ponderação.');
        }
        $inteiro = (int) $partes[1] * self::ESCALA + (int) str_pad($partes[2] ?? '', 3, '0');
        if ($inteiro <= 0) {
            throw new UnexpectedValueException('Fator de ponderação inválido.');
        }

        return $inteiro;
    }

    private static function decimal(int $valor): string
    {
        $escala = self::ESCALA * self::ESCALA;

        return intdiv($valor, $escala).'.'.str_pad((string) ($valor % $escala), 6, '0', STR_PAD_LEFT);
    }

    private static function contagem(mixed $valor): int
    {
        self::exigir(is_int($valor) && $valor >= 0);

        return $valor;
    }

    private static function somar(int $a, int $b): int
    {
        if ($a > PHP_INT_MAX - $b) {
            throw new OverflowException('Contagem ponderada excede o limite inteiro.');
        }

        return $a + $b;
    }

    private static function multiplicar(int $a, int $b): int
    {
        if ($b !== 0 && $a > intdiv(PHP_INT_MAX, $b)) {
            throw new OverflowException('Contagem ponderada excede o limite inteiro.');
        }

        return $a * $b;
    }

    private function data(mixed $valor): string
    {
        self::exigir(is_string($valor) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $valor) === 1);
        self::exigir(checkdate((int) substr($valor, 5, 2), (int) substr($valor, 8, 2), (int) substr($valor, 0, 4)));

        return $valor;
    }

    private static function exigir(bool $condicao): void
    {
        if (! $condicao) {
            throw new InvalidArgumentException('Contagens do universo Fundeb inconsistentes.');
        }
    }
}
