<?php

namespace App\Archive;

use UnexpectedValueException;

/** Subconjunto verificável: PDF clássico, uma revisão, sem objetos comprimidos. */
final class InspecaoPdfOriginal
{
    private const ATIVOS = ['JavaScript', 'JS', 'Launch', 'EmbeddedFile', 'EmbeddedFiles', 'XFA', 'AA', 'RichMedia', 'SubmitForm', 'ImportData', 'Rendition', 'GoToR', 'GoToE', 'URI', 'Sound', 'Movie', '3D', 'FileAttachment', 'AcroForm', 'Crypt', 'Named', 'Action', 'Filespec', 'EF'];

    private const MAX_OBJETOS = 10000;

    private const MAX_TOKENS = 50000;

    private const MAX_PROFUNDIDADE = 64;

    private int $tokens = 0;

    public function motivo(string $dados): ?string
    {
        $this->tokens = 0;
        try {
            return $this->verificar($dados);
        } catch (UnexpectedValueException $e) {
            return $e->getMessage();
        }
    }

    private function exigir(bool $ok, string $motivo = 'assinatura_incoerente'): void
    {
        if (! $ok) {
            throw new UnexpectedValueException($motivo);
        }
    }

    private function verificar(string $dados): ?string
    {
        $this->exigir(preg_match('/\A%PDF-1\.[0-7](?:\r\n|\r|\n)/D', $dados, $cab) === 1);
        $this->exigir(preg_match('/startxref\s+(\d{1,10})\s+%%EOF[\x00\x09\x0a\x0c\x0d\x20]*\z/D', $dados, $fim, PREG_OFFSET_CAPTURE) === 1, 'arquivo_truncado');
        $xref = (int) $fim[1][0];
        $this->exigir($xref >= strlen($cab[0]) && $xref < $fim[0][1]);
        $tabela = substr($dados, $xref, $fim[0][1] - $xref);
        $this->exigir(preg_match('/\Axref\s+/', $tabela, $m) === 1, 'ilegivel');
        $pos = strlen($m[0]);
        $offsets = [];
        $livres = [];
        while (preg_match('/\G(\d{1,8})[ \t]+(\d{1,8})[ \t]*(?:\r\n|\n|\r)/', $tabela, $m, 0, $pos) === 1) {
            $pos += strlen($m[0]);
            $inicio = (int) $m[1];
            $n = (int) $m[2];
            $this->exigir($n > 0 && $n <= intdiv(strlen($tabela) - $pos, 18) && count($offsets) + count($livres) + $n <= self::MAX_OBJETOS, 'ilegivel');
            for ($i = $inicio; $i < $inicio + $n; $i++) {
                $this->exigir(preg_match('/\G(\d{10}) (\d{5}) ([nf])(?:[ \t]*)(?:\r\n|\r|\n)/', $tabela, $e, 0, $pos) === 1);
                $pos += strlen($e[0]);
                $this->exigir(! isset($offsets[$i]) && ! isset($livres[$i]));
                if ($e[3] === 'n') {
                    $this->exigir($i > 0 && $e[2] === '00000');
                    $offsets[$i] = (int) $e[1];
                } else {
                    $livres[$i] = true;
                }
            }
            $this->espacos($tabela, $pos);
        }
        $this->exigir(substr($tabela, $pos, 7) === 'trailer');
        $pos += 7;
        $trailer = $this->valor($tabela, $pos);
        $this->espacos($tabela, $pos);
        $this->exigir($pos === strlen($tabela) && is_array($trailer) && isset($trailer['dict']));
        $trailer = $trailer['dict'];
        $this->exigir(! array_key_exists('Encrypt', $trailer), 'pdf_cifrado');
        $this->exigir(! array_key_exists('Prev', $trailer) && ! array_key_exists('XRefStm', $trailer), 'ilegivel');
        $this->exigir(isset($livres[0]) && isset($trailer['Size']) && $trailer['Size'] === count($offsets) + count($livres) && max([...array_keys($offsets), ...array_keys($livres)]) === $trailer['Size'] - 1);
        $raiz = $this->referencia($trailer['Root'] ?? null);
        $this->exigir($raiz !== null && isset($offsets[$raiz]));
        asort($offsets, SORT_NUMERIC);
        $objetos = [];
        $anterior = strlen($cab[0]);
        foreach ($offsets as $id => $offset) {
            $this->exigir($offset >= $anterior && $offset < $xref);
            $this->espacos($dados, $anterior);
            $this->exigir($anterior === $offset);
            $pos = $offset;
            $this->exigir(preg_match('/\G(\d{1,8})\s+0\s+obj\b/', $dados, $m, 0, $pos) === 1 && (int) $m[1] === $id);
            $pos += strlen($m[0]);
            $obj = $this->valor($dados, $pos);
            $this->espacos($dados, $pos);
            if (substr($dados, $pos, 6) === 'stream') {
                $this->exigir(isset($obj['dict']) && is_int($obj['dict']['Length'] ?? null), 'ilegivel');
                $this->exigir(preg_match('/\Gstream(?:\r\n|\n)/', $dados, $m, 0, $pos) === 1);
                $pos += strlen($m[0]);
                $this->exigir(! array_key_exists('F', $obj['dict']) && ! array_key_exists('FFilter', $obj['dict']) && ! array_key_exists('FDecodeParms', $obj['dict']), 'conteudo_ativo');
                $comprimento = $obj['dict']['Length'];
                $this->exigir($comprimento >= 0 && $comprimento <= $xref - $pos, 'arquivo_truncado');
                $pos += $comprimento;
                $this->exigir(preg_match('/\G(?:\r\n|\r|\n)?endstream\b/', $dados, $m, 0, $pos) === 1, 'arquivo_truncado');
                $pos += strlen($m[0]);
                $this->espacos($dados, $pos);
                $this->exigir(! in_array($obj['dict']['Type']['name'] ?? null, ['ObjStm', 'XRef'], true), 'ilegivel');
            }
            $this->exigir(substr($dados, $pos, 6) === 'endobj', 'arquivo_truncado');
            $anterior = $pos + 6;
            $objetos[$id] = $obj;
        }
        $this->espacos($dados, $anterior);
        $this->exigir($anterior === $xref);
        foreach ($objetos as $obj) {
            $this->validarReferencias($obj, $objetos);
        }
        $this->validarReferencias(['dict' => $trailer], $objetos);
        $catalogo = $objetos[$raiz]['dict'] ?? [];
        $this->exigir(($catalogo['Type']['name'] ?? null) === 'Catalog');
        $paginas = $this->referencia($catalogo['Pages'] ?? null);
        $this->exigir($paginas !== null);
        $vistos = [];
        $total = $this->contar($objetos, $paginas, null, $vistos, 0);
        $this->exigir($total > 0);
        foreach ($objetos as $id => $obj) {
            $tipo = $obj['dict']['Type']['name'] ?? null;
            $this->exigir(! in_array($tipo, ['Page', 'Pages'], true) || isset($vistos[$id]));
        }

        return null;
    }

    private function espacos(string $s, int &$p): void
    {
        if (preg_match('/\G(?:[\x00\x09\x0a\x0c\x0d\x20]+|%[^\r\n]*)*/', $s, $m, 0, $p) === 1) {
            $p += strlen($m[0]);
        }
    }

    private function valor(string $s, int &$p, int $nivel = 0): mixed
    {
        $this->exigir($nivel < self::MAX_PROFUNDIDADE && ++$this->tokens <= self::MAX_TOKENS, 'ilegivel');
        $this->espacos($s, $p);
        $this->exigir($p < strlen($s), 'arquivo_truncado');
        if (substr($s, $p, 2) === '<<') {
            $p += 2;
            $dict = [];
            while (true) {
                $this->espacos($s, $p);
                if (substr($s, $p, 2) === '>>') {
                    $p += 2;

                    return ['dict' => $dict];
                }
                $chave = $this->nome($s, $p);
                $this->exigir(! array_key_exists($chave, $dict));
                $this->exigir($chave !== 'Encrypt', 'pdf_cifrado');
                $this->exigir(! in_array($chave, ['A', 'Next'], true), 'conteudo_ativo');
                $valor = $this->valor($s, $p, $nivel + 1);
                if ($chave === 'OpenAction') {
                    // Somente destino direto passivo, nunca ação ou referência a ação.
                    $a = $valor['array'] ?? [];
                    $this->exigir(count($a) >= 2 && $this->referencia($a[0]) !== null
                        && in_array($a[1]['name'] ?? null, ['XYZ', 'Fit', 'FitH', 'FitV', 'FitR', 'FitB', 'FitBH', 'FitBV'], true)
                        && array_filter(array_slice($a, 2), fn ($v) => $v !== null && ! is_int($v) && ! is_float($v)) === [], 'conteudo_ativo');
                }
                $dict[$chave] = $valor;
            }
        }
        if ($s[$p] === '[') {
            $p++;
            $a = [];
            while (true) {
                $this->espacos($s, $p);
                if (($s[$p] ?? '') === ']') {
                    $p++;

                    return ['array' => $a];
                }
                $a[] = $this->valor($s, $p, $nivel + 1);
            }
        }
        if ($s[$p] === '/') {
            return ['name' => $this->nome($s, $p)];
        }
        if ($s[$p] === '(') {
            $p++;
            $prof = 1;
            while ($p < strlen($s) && $prof > 0) {
                $c = $s[$p++];
                if ($c === '\\') {
                    $p++;
                } elseif ($c === '(') {
                    $prof++;
                } elseif ($c === ')') {
                    $prof--;
                }
            }
            $this->exigir($prof === 0, 'arquivo_truncado');

            return ['string' => true];
        }
        if (preg_match('/\G<[0-9a-fA-F\x00\x09\x0a\x0c\x0d\x20]*>/', $s, $m, 0, $p) === 1) {
            $p += strlen($m[0]);

            return ['string' => true];
        }
        if (preg_match('/\G(\d{1,8})[\x09\x0a\x0c\x0d\x20]+0[\x09\x0a\x0c\x0d\x20]+R(?=[\s<>\[\]()\/%]|$)/', $s, $m, 0, $p) === 1) {
            $p += strlen($m[0]);

            return ['ref' => (int) $m[1]];
        }
        $this->exigir(preg_match('/\G(true|false|null|[+-]?(?:\d+\.?\d*|\.\d+))(?=[\s<>\[\]()\/%]|$)/', $s, $m, 0, $p) === 1);
        $p += strlen($m[0]);

        return match ($m[1]) {
            'true' => true,
            'false' => false,
            'null' => null,
            default => str_contains($m[1], '.') ? (float) $m[1] : (int) $m[1],
        };
    }

    private function nome(string $s, int &$p): string
    {
        $this->exigir(preg_match('/\G\/([^\x00\x09\x0a\x0c\x0d\x20<>\[\]()\/%]+)/', $s, $m, 0, $p) === 1);
        $p += strlen($m[0]);
        $this->exigir(preg_match('/#(?![0-9a-fA-F]{2})/', $m[1]) === 0);
        $nome = preg_replace_callback('/#([0-9a-fA-F]{2})/', fn (array $h): string => chr(hexdec($h[1])), $m[1]);
        $this->exigir(strlen($nome) <= 127, 'ilegivel');
        $this->exigir(! in_array($nome, self::ATIVOS, true), 'conteudo_ativo');
        $this->exigir(! in_array($nome, ['ObjStm', 'XRef'], true), 'ilegivel');

        return $nome;
    }

    private function validarReferencias(mixed $valor, array $objetos): void
    {
        if (! is_array($valor)) {
            return;
        }
        if (isset($valor['ref'])) {
            $this->exigir(isset($objetos[$valor['ref']]));

            return;
        }
        if (isset($valor['dict']['OpenAction']['array'])) {
            $destino = $this->referencia($valor['dict']['OpenAction']['array'][0]);
            $this->exigir(($objetos[$destino]['dict']['Type']['name'] ?? null) === 'Page', 'conteudo_ativo');
        }
        foreach ($valor['dict'] ?? $valor['array'] ?? [] as $v) {
            $this->validarReferencias($v, $objetos);
        }
    }

    private function referencia(mixed $v): ?int
    {
        return is_array($v) ? ($v['ref'] ?? null) : null;
    }

    private function contar(array $objetos, int $id, ?int $pai, array &$vistos, int $nivel): int
    {
        $this->exigir($nivel < self::MAX_PROFUNDIDADE && ! isset($vistos[$id]) && isset($objetos[$id]['dict']));
        $vistos[$id] = true;
        $d = $objetos[$id]['dict'];
        $this->exigir($this->referencia($d['Parent'] ?? null) === $pai);
        if (($d['Type']['name'] ?? null) === 'Page') {
            return 1;
        }
        $this->exigir(($d['Type']['name'] ?? null) === 'Pages' && isset($d['Kids']['array']) && is_int($d['Count'] ?? null));
        $this->exigir($d['Count'] <= LimitesDoAcervo::MAX_PAGINAS, 'paginas_demais');
        $total = 0;
        foreach ($d['Kids']['array'] as $filho) {
            $ref = $this->referencia($filho);
            $this->exigir($ref !== null);
            $total += $this->contar($objetos, $ref, $id, $vistos, $nivel + 1);
            $this->exigir($total <= LimitesDoAcervo::MAX_PAGINAS, 'paginas_demais');
        }
        $this->exigir($total === $d['Count']);

        return $total;
    }
}
