<?php

namespace App\Presenca;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;
use UnexpectedValueException;

/** Catálogo local versionado; não identifica beneficiários nem apura frequência. */
final class RegrasOficiais
{
    private const ESTADOS = ['oficial', 'provisorio', 'desconhecido'];

    public function __construct(private readonly ?string $diretorio = null) {}

    public function estadoCalendario(int $exercicio): string
    {
        return $this->carregar($exercicio)['calendario']['estado'] ?? 'desconhecido';
    }

    public function referenciaIdade(int $exercicio): ?array
    {
        return $this->carregar($exercicio)['referencia_idade'] ?? null;
    }

    /** Idade já calculada em anos completos na data informada. */
    public function faixaParaIdade(int $idade, string $data): ?array
    {
        $referencia = self::data($data);
        if ($idade < 0) {
            throw new InvalidArgumentException('Idade negativa.');
        }
        $catalogo = $this->carregar((int) $referencia->format('Y'));
        if ($catalogo === null) {
            return null;
        }
        foreach ($catalogo['faixas'] as $faixa) {
            if ($idade >= $faixa['idade_minima'] && $idade < $faixa['idade_limite_exclusiva']) {
                return [
                    ...$faixa,
                    'idade' => $idade,
                    'data_consulta_idade' => $data,
                    'exercicio' => $catalogo['exercicio'],
                    'revisao' => $catalogo['revisao'],
                    'estado_regras' => $catalogo['estado_regras'],
                    'referencia_idade' => $catalogo['referencia_idade'],
                ];
            }
        }

        return null;
    }

    /** Idade civil na data solicitada, não data de corte federal presumida. */
    public function faixaEm(string $nascimento, string $data): ?array
    {
        $nascido = self::data($nascimento);
        $referencia = self::data($data);
        if ($nascido > $referencia) {
            throw new InvalidArgumentException('Nascimento posterior à referência.');
        }

        return $this->faixaParaIdade($nascido->diff($referencia)->y, $data);
    }

    public function periodoEm(string $data): ?array
    {
        $referencia = self::data($data);
        $catalogo = $this->carregar((int) $referencia->format('Y'));
        if ($catalogo === null) {
            return null;
        }
        foreach ($catalogo['calendario']['periodos'] as $periodo) {
            if ($data >= $periodo['inicio'] && $data <= $periodo['fim']) {
                return [
                    ...$periodo,
                    'exercicio' => $catalogo['exercicio'],
                    'revisao' => $catalogo['revisao'],
                    'estado_calendario' => $catalogo['calendario']['estado'],
                ];
            }
        }

        return null;
    }

    /** Ausência de exercício é desconhecido; arquivo presente inválido falha fechado. */
    public function carregar(int $exercicio): ?array
    {
        if ($exercicio < 1 || $exercicio > 9999) {
            throw new InvalidArgumentException('Exercício inválido.');
        }
        $arquivo = ($this->diretorio ?? dirname(__DIR__, 2).'/resources/presenca').'/'.sprintf('%04d', $exercicio).'.json';
        if (! file_exists($arquivo) && ! is_link($arquivo)) {
            return null;
        }
        self::exigir(is_file($arquivo) && ! is_link($arquivo), 'arquivo');
        $json = @file_get_contents($arquivo);
        self::exigir($json !== false, 'leitura');
        try {
            $dados = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
            $this->validar($dados, $exercicio);
        } catch (JsonException|InvalidArgumentException $e) {
            throw new UnexpectedValueException('Catálogo Presença inválido.', previous: $e);
        }

        return $dados;
    }

    private function validar(mixed $dados, int $exercicio): void
    {
        self::chaves($dados, ['schema', 'exercicio', 'revisao', 'consultado_em', 'fontes', 'estado_regras', 'referencia_idade', 'faixas', 'calendario']);
        self::exigir($dados['schema'] === 1 && $dados['exercicio'] === $exercicio
            && is_int($dados['revisao']) && $dados['revisao'] > 0, 'versão');
        self::data($dados['consultado_em']);
        self::exigir(in_array($dados['estado_regras'], self::ESTADOS, true), 'estado das regras');
        $fontes = $dados['fontes'];
        self::exigir(is_array($fontes) && ! array_is_list($fontes) && $fontes !== [], 'fontes');
        foreach ($fontes as $id => $fonte) {
            self::exigir(is_string($id) && preg_match('/\A[a-z][a-z0-9_]*\z/', $id) === 1, 'identificador da fonte');
            self::chaves($fonte, ['ato', 'url', 'recorte', 'consultado_em']);
            foreach (['ato', 'url', 'recorte'] as $campo) {
                self::exigir(is_string($fonte[$campo]) && trim($fonte[$campo]) !== '', 'fonte incompleta');
            }
            $url = parse_url($fonte['url']);
            $host = $url['host'] ?? '';
            self::exigir(is_array($url) && ($url['scheme'] ?? null) === 'https'
                && ! isset($url['user']) && ! isset($url['pass']) && ($host === 'gov.br' || str_ends_with($host, '.gov.br')), 'URL oficial');
            self::data($fonte['consultado_em']);
            self::exigir($fonte['consultado_em'] <= $dados['consultado_em'], 'consulta da fonte');
        }
        $idade = $dados['referencia_idade'];
        self::chaves($idade, ['estado', 'data', 'criterio', 'fontes', 'nota']);
        self::exigir(in_array($idade['estado'], self::ESTADOS, true)
            && is_string($idade['nota']) && trim($idade['nota']) !== '', 'referência da idade');
        self::referencias($idade['fontes'], $fontes);
        // Schema 1 não define algoritmo federal de corte ainda não confirmado.
        // Uma regra oficial diferente requer evolução explícita do schema/leitor.
        self::exigir($idade['estado'] === 'desconhecido' && $idade['data'] === null && $idade['criterio'] === null, 'corte etário não implementado');

        self::exigir(is_array($dados['faixas']) && array_is_list($dados['faixas']), 'faixas');
        self::exigir(($dados['estado_regras'] === 'desconhecido') === ($dados['faixas'] === []), 'estado das faixas');
        $limiteAnterior = null;
        foreach ($dados['faixas'] as $faixa) {
            self::chaves($faixa, ['idade_minima', 'idade_limite_exclusiva', 'percentual_minimo', 'exige_educacao_basica_nao_concluida', 'fontes']);
            self::exigir(is_int($faixa['idade_minima']) && is_int($faixa['idade_limite_exclusiva'])
                && $faixa['idade_minima'] >= 0 && $faixa['idade_minima'] < $faixa['idade_limite_exclusiva']
                && ($limiteAnterior === null || $faixa['idade_minima'] >= $limiteAnterior), 'faixas sobrepostas ou inválidas');
            self::exigir(is_int($faixa['percentual_minimo']) && $faixa['percentual_minimo'] >= 0 && $faixa['percentual_minimo'] <= 100
                && is_bool($faixa['exige_educacao_basica_nao_concluida']), 'percentual ou condição de conclusão');
            self::referencias($faixa['fontes'], $fontes);
            $limiteAnterior = $faixa['idade_limite_exclusiva'];
        }
        $calendario = $dados['calendario'];
        self::chaves($calendario, ['estado', 'fontes', 'periodos']);
        self::referencias($calendario['fontes'], $fontes);
        self::exigir(in_array($calendario['estado'], self::ESTADOS, true)
            && is_array($calendario['periodos']) && array_is_list($calendario['periodos']), 'calendário');
        self::exigir($calendario['estado'] !== 'desconhecido' || $calendario['periodos'] === [], 'datas em calendário desconhecido');
        self::exigir($calendario['estado'] !== 'oficial' || count($calendario['periodos']) === 5, 'calendário oficial incompleto');
        $fimAnterior = null;
        $ids = [];
        foreach ($calendario['periodos'] as $periodo) {
            self::chaves($periodo, ['id', 'inicio', 'fim', 'impressao', 'registro', 'encerramento', 'fontes']);
            self::exigir(is_string($periodo['id']) && preg_match('/\AP[1-9][0-9]*\z/', $periodo['id']) === 1
                && ! isset($ids[$periodo['id']]), 'identificador do período');
            $ids[$periodo['id']] = true;
            self::referencias($periodo['fontes'], $fontes);
            foreach (['inicio', 'fim', 'impressao', 'registro', 'encerramento'] as $campo) {
                self::data($periodo[$campo]);
            }
            self::exigir((int) substr($periodo['inicio'], 0, 4) === $exercicio
                && (int) substr($periodo['fim'], 0, 4) === $exercicio
                && $periodo['inicio'] <= $periodo['fim']
                && ($fimAnterior === null || $periodo['inicio'] > $fimAnterior), 'períodos sobrepostos ou fora do exercício');
            self::exigir($periodo['impressao'] >= $periodo['inicio']
                && $periodo['registro'] >= $periodo['impressao']
                && $periodo['encerramento'] >= $periodo['registro']
                && $periodo['encerramento'] >= $periodo['fim'], 'janela de coleta incoerente');
            $fimAnterior = $periodo['fim'];
        }
        self::exigir($calendario['estado'] !== 'oficial' || array_keys($ids) === ['P1', 'P2', 'P3', 'P4', 'P5'], 'sequência oficial de períodos');
    }

    private static function referencias(mixed $refs, array $fontes): void
    {
        self::exigir(is_array($refs) && array_is_list($refs) && $refs !== [], 'referências');
        foreach ($refs as $ref) {
            self::exigir(is_string($ref) && array_key_exists($ref, $fontes), 'referência sem fonte');
        }
        self::exigir(count(array_unique($refs)) === count($refs), 'referência repetida');
    }

    private static function chaves(mixed $valor, array $esperadas): void
    {
        self::exigir(is_array($valor) && count($valor) === count($esperadas)
            && array_diff($esperadas, array_keys($valor)) === [], 'schema');
    }

    private static function data(mixed $valor): DateTimeImmutable
    {
        if (! is_string($valor) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $valor) !== 1
            || substr($valor, 0, 4) === '0000') {
            throw new InvalidArgumentException('Data civil inválida.');
        }
        $data = DateTimeImmutable::createFromFormat('!Y-m-d', $valor, new DateTimeZone('UTC'));
        if ($data === false || $data->format('Y-m-d') !== $valor) {
            throw new InvalidArgumentException('Data civil inválida.');
        }

        return $data;
    }

    private static function exigir(bool $condicao, string $campo): void
    {
        if (! $condicao) {
            throw new UnexpectedValueException('Catálogo Presença inválido: '.$campo.'.');
        }
    }
}
