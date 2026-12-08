<?php

namespace App\Fundeb;

use InvalidArgumentException;
use JsonException;
use UnexpectedValueException;

/** Referências públicas versionadas; não calcula repasse nem habilitação. */
final class FontesOficiais
{
    public function __construct(private readonly ?string $diretorio = null) {}

    /** Consulta exata de segmento normativo, sem inferência de jornada ou modalidade. */
    public function fatorParaEtapa(int $exercicio, string $etapa): ?array
    {
        return $this->carregar($exercicio)['fatores'][$etapa] ?? null;
    }

    public function valoresFinanceiros(int $exercicio): ?array
    {
        return $this->carregar($exercicio)['financeiro'] ?? null;
    }

    public function condicionalidadesVaar(int $exercicio): ?array
    {
        return $this->carregar($exercicio)['condicionalidades_vaar'] ?? null;
    }

    /** Exercício ausente retorna null; catálogo presente inválido falha fechado. */
    public function carregar(int $exercicio): ?array
    {
        if ($exercicio < 1 || $exercicio > 9999) {
            throw new InvalidArgumentException('Exercício inválido.');
        }
        $arquivo = ($this->diretorio ?? dirname(__DIR__, 2).'/resources/fundeb').'/'.sprintf('%04d', $exercicio).'.json';
        if (! file_exists($arquivo) && ! is_link($arquivo)) {
            return null;
        }
        self::exigir(is_file($arquivo) && ! is_link($arquivo), 'arquivo');
        $json = @file_get_contents($arquivo);
        self::exigir($json !== false, 'leitura');
        try {
            $dados = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
            $this->validar($dados, $exercicio);
        } catch (JsonException $e) {
            throw new UnexpectedValueException('Catálogo Fundeb inválido.', previous: $e);
        }

        return $dados;
    }

    private function validar(mixed $dados, int $exercicio): void
    {
        self::chaves($dados, ['schema', 'exercicio', 'revisao', 'consultado_em', 'fontes', 'fatores', 'financeiro', 'condicionalidades_vaar']);
        self::exigir($dados['schema'] === 1 && $dados['exercicio'] === $exercicio
            && is_int($dados['revisao']) && $dados['revisao'] > 0, 'versão ou exercício');
        self::data($dados['consultado_em']);
        $fontes = $dados['fontes'];
        self::exigir(is_array($fontes) && ! array_is_list($fontes), 'fontes');
        foreach ($fontes as $id => $fonte) {
            self::identificador($id);
            self::chaves($fonte, ['ato', 'url', 'publicado_em', 'consultado_em', 'recorte']);
            foreach (['ato', 'url', 'recorte'] as $campo) {
                self::exigir(is_string($fonte[$campo]) && trim($fonte[$campo]) !== '', 'fonte incompleta');
            }
            $url = parse_url($fonte['url']);
            $host = $url['host'] ?? '';
            self::exigir(is_array($url) && ($url['scheme'] ?? null) === 'https'
                && ! isset($url['user']) && ! isset($url['pass'])
                && ! isset($url['port']) && ($host === 'gov.br' || str_ends_with($host, '.gov.br')), 'URL oficial');
            self::data($fonte['publicado_em']);
            self::data($fonte['consultado_em']);
            self::exigir($fonte['publicado_em'] <= $fonte['consultado_em']
                && $fonte['consultado_em'] <= $dados['consultado_em'], 'datas da fonte');
        }

        self::exigir(is_array($dados['fatores']) && ($dados['fatores'] === [] || ! array_is_list($dados['fatores'])), 'fatores');
        foreach ($dados['fatores'] as $id => $fator) {
            self::identificador($id);
            self::chaves($fator, ['tipo', 'vaaf', 'vaat', 'fontes']);
            self::exigir(in_array($fator['tipo'], ['base', 'multiplicador', 'adicional'], true), 'tipo de fator');
            foreach (['vaaf', 'vaat'] as $campo) {
                $valor = $fator[$campo];
                self::exigir((is_int($valor) || is_float($valor)) && is_finite((float) $valor) && $valor > 0, 'fator positivo');
            }
            self::referencias($fator['fontes'], $fontes);
        }

        self::chaves($dados['financeiro'], ['vaaf_min', 'vaat_min', 'receita_sp_vaaf']);
        foreach ($dados['financeiro'] as $valor) {
            self::chaves($valor, ['estado', 'centavos', 'fontes']);
            if ($valor['estado'] === 'desconhecido') {
                self::exigir($valor['centavos'] === null && $valor['fontes'] === [], 'valor desconhecido');

                continue;
            }
            self::exigir($valor['estado'] === 'oficial' && is_int($valor['centavos'])
                && $valor['centavos'] > 0, 'valor financeiro');
            self::referencias($valor['fontes'], $fontes);
        }

        self::chaves($dados['condicionalidades_vaar'], ['i', 'ii', 'iii', 'iv', 'v']);
        foreach ($dados['condicionalidades_vaar'] as $condicionalidade) {
            self::chaves($condicionalidade, ['descricao', 'fontes']);
            self::exigir(is_string($condicionalidade['descricao']) && trim($condicionalidade['descricao']) !== '', 'condicionalidade');
            self::referencias($condicionalidade['fontes'], $fontes);
        }
    }

    private static function referencias(mixed $refs, array $fontes): void
    {
        self::exigir(is_array($refs) && array_is_list($refs) && $refs !== [], 'referências');
        foreach ($refs as $ref) {
            self::exigir(is_string($ref) && array_key_exists($ref, $fontes), 'referência sem fonte');
        }
        self::exigir(count(array_unique($refs)) === count($refs), 'referência repetida');
    }

    private static function identificador(mixed $id): void
    {
        self::exigir(is_string($id) && preg_match('/\A[a-z][a-z0-9_]*\z/', $id) === 1, 'identificador');
    }

    private static function chaves(mixed $valor, array $esperadas): void
    {
        self::exigir(is_array($valor) && count($valor) === count($esperadas)
            && array_diff($esperadas, array_keys($valor)) === [], 'schema');
    }

    private static function data(mixed $valor): void
    {
        self::exigir(is_string($valor) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $valor) === 1, 'data civil');
        self::exigir(checkdate((int) substr($valor, 5, 2), (int) substr($valor, 8, 2), (int) substr($valor, 0, 4)), 'data civil');
    }

    private static function exigir(bool $condicao, string $campo): void
    {
        if (! $condicao) {
            throw new UnexpectedValueException('Catálogo Fundeb inválido: '.$campo.'.');
        }
    }
}
