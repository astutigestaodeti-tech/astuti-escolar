<?php

namespace App\Archive;

use UnexpectedValueException;

/** Inspeção estrutural de PDF, sem renderização ou expansão de conteúdo de página. */
final class InspecaoPdfOriginal
{
    private const ATIVOS = ['JavaScript', 'JS', 'Launch', 'EmbeddedFile', 'EmbeddedFiles', 'XFA', 'AA', 'RichMedia', 'SubmitForm', 'ImportData', 'Rendition', 'GoToR', 'GoToE', 'Sound', 'Movie', '3D', 'FileAttachment', 'Crypt', 'EF'];

    private const MAX_OBJETOS = 10000;

    private const MAX_TOKENS = 50000;

    private const MAX_PROFUNDIDADE = 64;

    private const MAX_REVISOES = 64;

    private int $tokens = 0;

    private int $expandido = 0;

    private array $intervalos = [];

    private array $lidos = [];

    private array $comprimidos = [];

    private array $emLeitura = [];

    public function motivo(string $dados, ?int &$paginas = null): ?string
    {
        $paginas = null;
        $this->tokens = $this->expandido = 0;
        $this->intervalos = $this->lidos = $this->comprimidos = $this->emLeitura = [];
        try {
            $paginas = $this->verificar($dados);

            return null;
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

    private function verificar(string $dados): int
    {
        $this->exigir(preg_match('/\A%PDF-(?:1\.[0-7]|2\.0)[ \t]*(?:\r\n|\r|\n)/D', $dados, $cab) === 1);
        $this->exigir(preg_match('/startxref\s+(\d{1,10})\s+%%EOF[\x00\x09\x0a\x0c\x0d\x20]*\z/D', $dados, $fim, PREG_OFFSET_CAPTURE) === 1, 'arquivo_truncado');
        $xref = (int) $fim[1][0];
        $revisoes = [];
        $visitados = [];
        $primeiroXref = null;
        $limiteLinear = null;
        $p = strlen($cab[0]);
        $this->espacos($dados, $p);
        if (preg_match('/\G\d{1,8}\s+0\s+obj\b/', $dados, $m, 0, $p) === 1) {
            $q = $p + strlen($m[0]);
            $d = $this->valor($dados, $q)['dict'] ?? [];
            if (isset($d['Linearized'])) {
                if ($d['Linearized'] === 1 && is_int($d['L'] ?? null) && $d['L'] <= strlen($dados)) {
                    $this->espacos($dados, $q);
                    $this->exigir(substr($dados, $q, 6) === 'endobj');
                    $q += 6;
                    $this->espacos($dados, $q);
                    $primeiroXref = $q;
                    $limiteLinear = $d['L'];
                }
            }
        }
        while (true) {
            $this->exigir($xref >= strlen($cab[0]) && $xref < $fim[0][1] && ! isset($visitados[$xref]) && count($visitados) < self::MAX_REVISOES, 'ilegivel');
            $visitados[$xref] = true;
            [$entradas, $trailer, $marcador] = $this->xref($dados, $xref);
            $this->exigir($marcador === $xref || ($primeiroXref !== null && ($xref === $primeiroXref && $marcador === 0 || $marcador === $primeiroXref && $xref < $limiteLinear)));
            // Xref híbrido: as entradas comprimidas complementam a tabela clássica.
            if (isset($trailer['XRefStm'])) {
                $h = $trailer['XRefStm'];
                $this->exigir(is_int($h) && $h >= strlen($cab[0]) && $h < $xref && ! isset($visitados[$h]));
                $visitados[$h] = true;
                [$extra, $td] = $this->xref($dados, $h, true);
                $this->exigir(! isset($td['XRefStm']) && (! isset($td['Prev']) || $td['Prev'] === ($trailer['Prev'] ?? null)), 'ilegivel');
                $entradas = array_replace($entradas, $extra);
            }
            $revisoes[] = [$entradas, $trailer];
            $prev = $trailer['Prev'] ?? null;
            if ($prev === null) {
                break;
            }
            $this->exigir(is_int($prev) && ($prev < $xref || ($xref === $primeiroXref && $prev < $limiteLinear)), 'ilegivel');
            $xref = $prev;
        }
        // Processar da revisão antiga para a atual, respeitando entradas livres
        // e gerações. Inspecionar também objetos que foram depois substituídos.
        $mapa = [];
        $raiz = null;
        $objetos = [];
        foreach (array_reverse($revisoes) as [$entradas, $trailer]) {
            $mapa = array_replace($mapa, $entradas);
            $this->exigir(count($mapa) <= self::MAX_OBJETOS, 'ilegivel');
            $raiz = $trailer['Root'] ?? $raiz;
            $objetos = [];
            foreach ($mapa as $id => $entrada) {
                if ($entrada[0] !== 0) {
                    $objetos[$id] = $this->objeto($dados, $mapa, $id);
                }
            }
        }
        $this->exigir(($mapa[0][0] ?? null) === 0);
        // Nada fora dos objetos e seções reconhecidos: não aceitar objetos
        // ocultos, nem offsets apontando para dentro de outro stream.
        ksort($this->intervalos, SORT_NUMERIC);
        $p = strlen($cab[0]);
        foreach ($this->intervalos as $inicio => $fimIntervalo) {
            $this->espacos($dados, $p);
            $this->exigir($p === $inicio && $fimIntervalo > $inicio);
            $p = $fimIntervalo;
        }
        $this->espacos($dados, $p);
        $this->exigir($p === strlen($dados));
        foreach ($objetos as $obj) {
            $this->validarReferencias($obj, $objetos, $mapa);
        }
        $this->validarReferencias($raiz, $objetos, $mapa);
        $catalogo = $objetos[$this->referencia($raiz)]['dict'] ?? [];
        $this->exigir(($catalogo['Type']['name'] ?? null) === 'Catalog');
        $paginas = $this->referencia($catalogo['Pages'] ?? null);
        $this->exigir($paginas !== null);
        $vistos = [];
        $total = $this->contar($objetos, $paginas, null, $vistos, 0);
        $this->exigir($total > 0);

        return $total;
    }

    private function intervalo(int $inicio, int $fim): void
    {
        $this->exigir(! isset($this->intervalos[$inicio]) || $this->intervalos[$inicio] === $fim);
        $this->intervalos[$inicio] = $fim;
    }

    private function xref(string $s, int $inicio, bool $soFluxo = false): array
    {
        $p = $inicio;
        $entradas = [];
        if (! $soFluxo && preg_match('/\Gxref\s+/', $s, $m, 0, $p) === 1) {
            $p += strlen($m[0]);
            while (preg_match('/\G(\d{1,8})[ \t]+(\d{1,8})[ \t]*(?:\r\n|\n|\r)/', $s, $m, 0, $p) === 1) {
                $p += strlen($m[0]);
                [$primeiro, $n] = [(int) $m[1], (int) $m[2]];
                $this->exigir($n > 0 && count($entradas) + $n <= self::MAX_OBJETOS, 'ilegivel');
                for ($id = $primeiro; $id < $primeiro + $n; $id++) {
                    $this->exigir(preg_match('/\G(\d{10}) (\d{5}) ([nf])[ \t]*(?:\r\n|\r|\n)/', $s, $e, 0, $p) === 1 && ! isset($entradas[$id]));
                    $p += strlen($e[0]);
                    $entradas[$id] = [$e[3] === 'n' ? 1 : 0, (int) $e[1], (int) $e[2]];
                }
                $this->espacos($s, $p);
            }
            $this->exigir(substr($s, $p, 7) === 'trailer');
            $p += 7;
            $d = $this->valor($s, $p)['dict'] ?? [];
        } else {
            [$id, $gen, $obj, $fluxo, $p] = $this->lerObjeto($s, $inicio, []);
            $d = $obj['dict'] ?? [];
            $this->exigir(($d['Type']['name'] ?? null) === 'XRef' && $fluxo !== null);
            $w = $d['W']['array'] ?? [];
            $this->exigir(count($w) === 3 && array_filter($w, fn ($v) => ! is_int($v) || $v < 0 || $v > 4) === [] && array_sum($w) > 0, 'ilegivel');
            $size = $d['Size'] ?? null;
            $this->exigir(is_int($size) && $size > 0 && $size <= self::MAX_OBJETOS, 'ilegivel');
            $index = $d['Index']['array'] ?? [0, $size];
            $this->exigir(count($index) % 2 === 0 && count($index) <= 2 * self::MAX_OBJETOS);
            $linhas = 0;
            for ($j = 0; $j < count($index); $j += 2) {
                $this->exigir(is_int($index[$j]) && is_int($index[$j + 1]) && $index[$j] >= 0 && $index[$j + 1] > 0 && $size >= $index[$j] + $index[$j + 1]);
                $linhas += $index[$j + 1];
            }
            $this->exigir($linhas <= $size);
            $bytes = $this->expandir($fluxo, $d, array_sum($w), $linhas);
            $q = 0;
            for ($j = 0; $j < count($index); $j += 2) {
                [$primeiro, $n] = [$index[$j], $index[$j + 1]];
                $this->exigir(is_int($primeiro) && is_int($n) && $primeiro >= 0 && $n > 0 && $primeiro + $n <= $size);
                for ($i = $primeiro; $i < $primeiro + $n; $i++) {
                    $this->exigir(! isset($entradas[$i]) && $q + array_sum($w) <= strlen($bytes));
                    $e = [];
                    foreach ($w as $k => $largura) {
                        $v = $k === 0 && $largura === 0 ? 1 : 0;
                        for ($z = 0; $z < $largura; $z++) {
                            $v = $v * 256 + ord($bytes[$q++]);
                        }
                        $e[] = $v;
                    }
                    $this->exigir(in_array($e[0], [0, 1, 2], true));
                    $entradas[$i] = $e;
                }
            }
            $this->exigir($q === strlen($bytes) && ($entradas[$id] ?? [1, $inicio, $gen]) === [1, $inicio, $gen]);
            $this->lidos[$inicio] = [$id, $gen, $obj, $fluxo, $p];
        }
        $this->exigir(is_int($d['Size'] ?? null) && $d['Size'] > 0 && $d['Size'] <= self::MAX_OBJETOS);
        foreach ($entradas as $i => $e) {
            $this->exigir($i < $d['Size'] && ($e[0] === 2 || $e[2] <= 65535));
        }
        // O marcador de fim faz parte da seção, inclusive na linearização.
        $marcador = null;
        if (! $soFluxo) {
            $this->exigir(preg_match('/\G\s*startxref\s+(\d{1,10})\s+%%EOF(?:\r\n|\r|\n|$)/', $s, $m, 0, $p) === 1, 'arquivo_truncado');
            $marcador = (int) $m[1];
            $p += strlen($m[0]);
        }
        $this->intervalo($inicio, $p);

        return [$entradas, $d, $marcador];
    }

    private function objeto(string $s, array $mapa, int $id): mixed
    {
        $e = $mapa[$id] ?? null;
        $this->exigir($e !== null && $e[0] !== 0 && ! isset($this->emLeitura[$id]) && count($this->emLeitura) < self::MAX_PROFUNDIDADE);
        $this->emLeitura[$id] = true;
        try {
            if ($e[0] === 1) {
                $offset = $e[1];
                [$numero, $gen, $obj, $fluxo, $fim] = $this->lidos[$offset] ?? $this->lerObjeto($s, $offset, $mapa);
                // Um comprimento indireto pode ser alterado em nova revisão.
                if (isset($this->lidos[$offset]) && $this->referencia($obj['dict']['Length'] ?? null) !== null) {
                    $releitura = $this->lerObjeto($s, $offset, $mapa);
                    $this->exigir($releitura[4] === $fim && $releitura[3] === $fluxo);
                }
                $this->exigir($id === $numero && $e[2] === $gen);
                $this->lidos[$offset] = [$numero, $gen, $obj, $fluxo, $fim];
                if (($obj['dict']['Type']['name'] ?? null) !== 'XRef') {
                    $this->intervalo($offset, $fim);
                }
                if (($obj['dict']['Type']['name'] ?? null) === 'ObjStm') {
                    $this->objStream($offset, $obj['dict'], $fluxo);
                }

                return $obj;
            }
            $container = $mapa[$e[1]] ?? null;
            $this->exigir($container !== null && $container[0] === 1 && $container[2] === 0);
            $this->objeto($s, $mapa, $e[1]);
            $item = $this->comprimidos[$container[1]][$e[2]] ?? null;
            $this->exigir($item !== null && $item[0] === $id);

            return $item[1];
        } finally {
            unset($this->emLeitura[$id]);
        }
    }

    private function lerObjeto(string $s, int $inicio, array $mapa): array
    {
        $p = $inicio;
        $this->exigir($p > 0 && $p < strlen($s) && preg_match('/\G(\d{1,8})\s+(\d{1,5})\s+obj\b/', $s, $m, 0, $p) === 1);
        [$id, $gen] = [(int) $m[1], (int) $m[2]];
        $p += strlen($m[0]);
        $obj = $this->valor($s, $p);
        $this->espacos($s, $p);
        $fluxo = null;
        if (preg_match('/\Gstream(?:\r\n|\n)/', $s, $m, 0, $p) === 1) {
            $p += strlen($m[0]);
            $d = $obj['dict'] ?? [];
            $this->exigir(! isset($d['F']) && ! isset($d['FFilter']) && ! isset($d['FDecodeParms']), 'conteudo_ativo');
            $n = $d['Length'] ?? null;
            if (($ref = $this->referencia($n)) !== null) {
                $this->exigir(($mapa[$ref][0] ?? null) === 1 && ($mapa[$ref][2] ?? null) === ($n['gen'] ?? 0), 'ilegivel');
                $n = $this->objeto($s, $mapa, $ref);
            }
            $this->exigir(is_int($n) && $n >= 0 && $n <= strlen($s) - $p, 'arquivo_truncado');
            // Não copiar nem expandir imagens/streams de página.
            if (in_array($d['Type']['name'] ?? null, ['ObjStm', 'XRef'], true)) {
                $fluxo = substr($s, $p, $n);
            }
            $p += $n;
            $this->exigir(preg_match('/\G(?:\r\n|\r|\n)?endstream\b/', $s, $m, 0, $p) === 1, 'arquivo_truncado');
            $p += strlen($m[0]);
            $this->espacos($s, $p);
        }
        $this->exigir(preg_match('/\Gendobj\b/', $s, $m, 0, $p) === 1, 'arquivo_truncado');

        return [$id, $gen, $obj, $fluxo, $p + strlen($m[0])];
    }

    private function objStream(int $offset, array $d, ?string $fluxo): void
    {
        if (isset($this->comprimidos[$offset])) {
            return;
        }
        $n = $d['N'] ?? null;
        $first = $d['First'] ?? null;
        $this->exigir($fluxo !== null && is_int($n) && $n > 0 && $n <= self::MAX_OBJETOS && is_int($first) && $first > 0, 'ilegivel');
        $s = $this->expandir($fluxo, $d);
        $this->exigir($first < strlen($s));
        $p = 0;
        $pares = [];
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $this->espacos($s, $p);
            $this->exigir(preg_match('/\G(\d{1,8})\s+(\d{1,10})(?=\s)/', $s, $m, 0, $p) === 1);
            $p += strlen($m[0]);
            $id = (int) $m[1];
            $pos = (int) $m[2] + $first;
            $this->exigir($id > 0 && ! isset($ids[$id]) && $pos < strlen($s) && ($i === 0 ? $pos === $first : $pos > $pares[$i - 1][1]));
            $ids[$id] = true;
            $pares[] = [$id, $pos];
        }
        $this->espacos($s, $p);
        $this->exigir($p === $first);
        $objetos = [];
        foreach ($pares as $i => [$id, $pos]) {
            $fim = $pares[$i + 1][1] ?? strlen($s);
            $v = $this->valor($s, $pos);
            $this->espacos($s, $pos);
            $this->exigir($pos === $fim && ! in_array($v['dict']['Type']['name'] ?? null, ['ObjStm', 'XRef'], true));
            $objetos[] = [$id, $v];
        }
        $this->comprimidos[$offset] = $objetos;
    }

    private function expandir(string $s, array $d, ?int $colunas = null, ?int $linhas = null): string
    {
        $f = $d['Filter'] ?? null;
        $params = $d['DecodeParms'] ?? null;
        if (isset($f['array'])) {
            $this->exigir(count($f['array']) === 1, 'ilegivel');
            $f = $f['array'][0];
            $params = $params['array'][0] ?? $params;
        }
        $this->exigir($f === null || ($f['name'] ?? null) === 'FlateDecode', 'ilegivel');
        $this->exigir($params === null || isset($params['dict']), 'ilegivel');
        $pred = $params['dict']['Predictor'] ?? 1;
        $esperado = $colunas === null ? null : $linhas * ($colunas + ($pred === 1 ? 0 : 1));
        if ($f !== null) {
            $max = min(LimitesDoAcervo::MAX_PDF_EXPANDIDO - $this->expandido, strlen($s) * LimitesDoAcervo::MAX_PDF_RAZAO);
            $max = $esperado === null ? $max : min($max, $esperado);
            $this->exigir($max > 0, 'ilegivel');
            // Pequenos blocos limitam memória temporária e permitem conferir
            // consumo de todo o stream zlib (sem sufixo ou membro adicional).
            $ctx = @inflate_init(ZLIB_ENCODING_DEFLATE);
            $this->exigir($ctx !== false, 'ilegivel');
            $out = '';
            $n = strlen($s);
            for ($p = 0; $p < $n; $p += 1024) {
                $fim = $p + 1024 >= $n;
                $parte = @inflate_add($ctx, substr($s, $p, 1024), $fim ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
                $this->exigir($parte !== false && strlen($out) + strlen($parte) <= $max, 'ilegivel');
                $out .= $parte;
                $this->exigir($fim || inflate_get_status($ctx) !== ZLIB_STREAM_END, 'ilegivel');
            }
            $this->exigir(inflate_get_status($ctx) === ZLIB_STREAM_END && inflate_get_read_len($ctx) === $n, 'ilegivel');
            $s = $out;
        }
        $this->exigir($esperado === null || strlen($s) === $esperado, 'ilegivel');
        $this->expandido += strlen($s);
        $this->exigir($this->expandido <= LimitesDoAcervo::MAX_PDF_EXPANDIDO, 'ilegivel');
        $p = $params['dict'] ?? [];
        if ($pred === 1) {
            return $s;
        }
        $this->exigir($colunas !== null && in_array($pred, [10, 11, 12, 13, 14, 15], true) && ($p['Columns'] ?? 1) === $colunas && ($p['Colors'] ?? 1) === 1 && ($p['BitsPerComponent'] ?? 8) === 8 && strlen($s) % ($colunas + 1) === 0, 'ilegivel');
        $anterior = array_fill(0, $colunas, 0);
        $out = '';
        for ($i = 0; $i < strlen($s); $i += $colunas + 1) {
            $tipo = ord($s[$i]);
            $this->exigir($tipo <= 4, 'ilegivel');
            $linha = [];
            for ($j = 0; $j < $colunas; $j++) {
                $a = $linha[$j - 1] ?? 0;
                $b = $anterior[$j];
                $c = $anterior[$j - 1] ?? 0;
                $v = $a + $b - $c;
                $paeth = abs($v - $a) <= min(abs($v - $b), abs($v - $c)) ? $a : (abs($v - $b) <= abs($v - $c) ? $b : $c);
                $linha[$j] = (ord($s[$i + 1 + $j]) + match ($tipo) {
                    0 => 0, 1 => $a, 2 => $b, 3 => intdiv($a + $b, 2), 4 => $paeth
                }) & 255;
                $out .= chr($linha[$j]);
            }
            $anterior = $linha;
        }

        return $out;
    }

    private function espacos(string $s, int &$p): void
    {
        while ($p < strlen($s)) {
            $p += strspn($s, "\x00\x09\x0a\x0c\x0d\x20", $p);
            if (($s[$p] ?? '') !== '%') {
                return;
            }
            $p += strcspn($s, "\r\n", $p);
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
                    $this->exigir(! array_key_exists('ObjStm', $dict) && ! array_key_exists('XRef', $dict), 'ilegivel');
                    if (($dict['Type']['name'] ?? null) === 'Action') {
                        $this->exigir(in_array($dict['S']['name'] ?? null, ['GoTo', 'URI', 'Named'], true), 'conteudo_ativo');
                    }

                    return ['dict' => $dict];
                }
                $chave = $this->nome($s, $p);
                $this->exigir(! array_key_exists($chave, $dict));
                $valor = $this->valor($s, $p, $nivel + 1);
                if ($chave === 'OpenAction') {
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
        if ($s[$p] === '<') {
            $p++;
            $p += strspn($s, "0123456789abcdefABCDEF\x00\x09\x0a\x0c\x0d\x20", $p);
            $this->exigir(($s[$p] ?? '') === '>');
            $p++;

            return ['string' => true];
        }
        if (preg_match('/\G(\d{1,8})[\x09\x0a\x0c\x0d\x20]+(\d{1,5})[\x09\x0a\x0c\x0d\x20]+R(?=[\s<>\[\]()\/%]|$)/', $s, $m, 0, $p) === 1) {
            $p += strlen($m[0]);

            return ['ref' => (int) $m[1], 'gen' => (int) $m[2]];
        }
        $this->exigir(preg_match('/\G(true|false|null|[+-]?(?:\d+\.?\d*|\.\d+))(?=[\s<>\[\]()\/%]|$)/', $s, $m, 0, $p) === 1);
        $p += strlen($m[0]);
        $this->exigir(strlen($m[1]) <= 32, 'ilegivel');

        return match ($m[1]) {
            'true' => true,
            'false' => false,
            'null' => null,
            default => str_contains($m[1], '.') ? (float) $m[1] : (int) $m[1],
        };
    }

    private function nome(string $s, int &$p): string
    {
        $this->exigir(preg_match('/\G\/([^\x00\x09\x0a\x0c\x0d\x20<>\[\]()\/%]{1,381})(?=[\x00\x09\x0a\x0c\x0d\x20<>\[\]()\/%]|$)/', $s, $m, 0, $p) === 1);
        $p += strlen($m[0]);
        $this->exigir(preg_match('/#(?![0-9a-fA-F]{2})/', $m[1]) === 0);
        $nome = preg_replace_callback('/#([0-9a-fA-F]{2})/', fn (array $h): string => chr(hexdec($h[1])), $m[1]);
        $this->exigir(strlen($nome) <= 127, 'ilegivel');
        $this->exigir($nome !== 'Encrypt', 'pdf_cifrado');
        $this->exigir(! in_array($nome, self::ATIVOS, true), 'conteudo_ativo');

        return $nome;
    }

    private function validarReferencias(mixed $valor, array $objetos, array $mapa): void
    {
        if (! is_array($valor)) {
            return;
        }
        if (isset($valor['ref'])) {
            $id = $valor['ref'];
            $this->exigir(array_key_exists($id, $objetos) && ($mapa[$id][0] === 2 ? 0 : $mapa[$id][2]) === $valor['gen']);

            return;
        }
        if (isset($valor['dict']['OpenAction']['array'])) {
            $destino = $this->referencia($valor['dict']['OpenAction']['array'][0]);
            $this->exigir(($objetos[$destino]['dict']['Type']['name'] ?? null) === 'Page', 'conteudo_ativo');
        }
        $d = $valor['dict'] ?? [];
        $this->exigir(($d['Subtype']['name'] ?? null) !== 'Widget' || ! array_key_exists('A', $d), 'conteudo_ativo');
        if (isset($d['A']) && (($d['Type']['name'] ?? null) === 'Annot' || in_array($d['Subtype']['name'] ?? null, ['Link', 'Widget'], true) || isset($d['A']['dict']['S']))) {
            $this->validarAcao($d['A'], $objetos);
        }
        if (isset($d['Next']) && (($d['Type']['name'] ?? null) === 'Action' || in_array($d['S']['name'] ?? null, ['GoTo', 'URI', 'Named'], true))) {
            foreach ($d['Next']['array'] ?? [$d['Next']] as $acao) {
                $this->validarAcao($acao, $objetos);
            }
        }
        foreach ($valor['dict'] ?? $valor['array'] ?? [] as $v) {
            $this->validarReferencias($v, $objetos, $mapa);
        }
    }

    private function validarAcao(mixed $valor, array $objetos): void
    {
        $ref = $this->referencia($valor);
        $d = ($ref === null ? $valor : ($objetos[$ref] ?? null))['dict'] ?? [];
        $this->exigir(in_array($d['S']['name'] ?? null, ['GoTo', 'URI', 'Named'], true), 'conteudo_ativo');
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
