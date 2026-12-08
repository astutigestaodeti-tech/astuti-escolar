<?php

namespace App\Archive;

/** Inspeção de estrutura, sem renderização e sem recodificar o original. */
final class InspecaoImagemOriginal
{
    public function motivo(string $dados, string $mime): ?string
    {
        if ($mime === 'image/png') {
            return $this->png($dados);
        }

        return $this->jpeg($dados);
    }

    private function dimensoes(int $largura, int $altura): ?string
    {
        if ($largura <= 0 || $altura <= 0) {
            return 'assinatura_incoerente';
        }

        return $largura > intdiv(LimitesDoAcervo::MAX_PIXELS, $altura) ? 'imagem_grande_demais' : null;
    }

    private function coerente(string $dados, int $largura, int $altura, int $tipo): bool
    {
        $info = @getimagesizefromstring($dados);

        return $info !== false && $info[0] === $largura && $info[1] === $altura && $info[2] === $tipo;
    }

    private function png(string $dados): ?string
    {
        $n = strlen($dados);
        if ($n < 33) {
            return 'arquivo_truncado';
        }
        if (substr($dados, 8, 8) !== "\0\0\0\x0dIHDR") {
            return 'assinatura_incoerente';
        }
        $cab = unpack('Nlargura/Naltura/Cbits/Ccor/Ccompressao/Cfiltro/Cinterlace', substr($dados, 16, 13));
        $motivo = $this->dimensoes($cab['largura'], $cab['altura']);
        if ($motivo !== null) {
            return $motivo;
        }
        $bits = match ($cab['cor']) {
            0 => [1, 2, 4, 8, 16],
            2, 4, 6 => [8, 16],
            3 => [1, 2, 4, 8],
            default => [],
        };
        if (! in_array($cab['bits'], $bits, true) || $cab['compressao'] !== 0 || $cab['filtro'] !== 0 || $cab['interlace'] !== 0) {
            // Adam7 não é inspecionado por esta versão.
            return 'ilegivel';
        }
        $canais = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4][$cab['cor']];
        $linha = 1 + intdiv($cab['largura'] * $canais * $cab['bits'] + 7, 8);
        $esperado = $linha * $cab['altura'];
        $lido = 0;
        $entrada = 0;
        $inflador = inflate_init(ZLIB_ENCODING_DEFLATE);
        if ($inflador === false) {
            return 'ilegivel';
        }
        $idat = false;
        $fechouIdat = false;
        $paleta = false;
        $p = 8;
        while ($p < $n) {
            if ($n - $p < 12) {
                return 'arquivo_truncado';
            }
            $tam = unpack('N', substr($dados, $p, 4))[1];
            $tipo = substr($dados, $p + 4, 4);
            if ($tam > $n - $p - 12) {
                return 'arquivo_truncado';
            }
            $corpo = substr($dados, $p + 8, $tam);
            if (! hash_equals(hash('crc32b', $tipo.$corpo, true), substr($dados, $p + 8 + $tam, 4))) {
                return 'assinatura_incoerente';
            }
            $p += $tam + 12;
            if ($tipo === 'IHDR') {
                if ($p !== 33) {
                    return 'assinatura_incoerente';
                }
            } elseif ($tipo === 'PLTE') {
                if ($paleta || $idat || $tam === 0 || $tam > 768 || $tam % 3 !== 0 || in_array($cab['cor'], [0, 4], true)
                    || ($cab['cor'] === 3 && intdiv($tam, 3) > 2 ** $cab['bits'])) {
                    return 'assinatura_incoerente';
                }
                $paleta = true;
            } elseif ($tipo === 'IDAT') {
                if ($fechouIdat || ($cab['cor'] === 3 && ! $paleta)) {
                    return 'assinatura_incoerente';
                }
                $idat = true;
                // Entradas pequenas limitam memória da expansão. Conferir
                // cada byte de filtro de linha sem guardar a imagem expandida.
                for ($i = 0; $i < $tam; $i += 256) {
                    if (inflate_get_status($inflador) === ZLIB_STREAM_END) {
                        return 'assinatura_incoerente';
                    }
                    $parte = substr($corpo, $i, 256);
                    $entrada += strlen($parte);
                    $saida = @inflate_add($inflador, $parte, ZLIB_SYNC_FLUSH);
                    if ($saida === false) {
                        return 'assinatura_incoerente';
                    }
                    $t = strlen($saida);
                    if ($t > $esperado - $lido) {
                        return 'assinatura_incoerente';
                    }
                    for ($j = ($linha - $lido % $linha) % $linha; $j < $t; $j += $linha) {
                        if (ord($saida[$j]) > 4) {
                            return 'assinatura_incoerente';
                        }
                    }
                    $lido += $t;
                }
            } elseif ($tipo === 'IEND') {
                if ($tam !== 0 || ! $idat || $p !== $n) {
                    return 'assinatura_incoerente';
                }
                if (inflate_get_status($inflador) !== ZLIB_STREAM_END || $lido !== $esperado || inflate_get_read_len($inflador) !== $entrada) {
                    return 'arquivo_truncado';
                }

                return $this->coerente($dados, $cab['largura'], $cab['altura'], IMAGETYPE_PNG) ? null : 'assinatura_incoerente';
            } else {
                // Sem APNG, chunks críticos desconhecidos ou metadados comprimidos.
                if (! in_array($tipo, ['tRNS', 'gAMA', 'cHRM', 'sRGB', 'pHYs', 'tIME', 'tEXt', 'bKGD', 'sBIT', 'hIST'], true)) {
                    return 'ilegivel';
                }
                $fechouIdat = $idat;
            }
        }

        return 'arquivo_truncado';
    }

    private function jpeg(string $dados): ?string
    {
        $n = strlen($dados);
        $p = 2;
        $largura = null;
        $altura = null;
        $componentes = [];
        $quantizacao = [];
        $huffman = [];
        $cobertos = [];
        $quadro = null;
        $scan = false;
        while ($p < $n) {
            if ($dados[$p++] !== "\xff") {
                return 'assinatura_incoerente';
            }
            while ($p < $n && $dados[$p] === "\xff") {
                $p++;
            }
            if ($p >= $n) {
                return 'arquivo_truncado';
            }
            $marcador = ord($dados[$p++]);
            if ($marcador === 0xD9) {
                if ($p !== $n || ! $scan || $largura === null || count($cobertos) !== count($componentes)) {
                    return 'assinatura_incoerente';
                }

                return $this->coerente($dados, $largura, $altura, IMAGETYPE_JPEG) ? null : 'assinatura_incoerente';
            }
            if ($n - $p < 2) {
                return 'arquivo_truncado';
            }
            $tam = unpack('n', substr($dados, $p, 2))[1];
            if ($tam < 2) {
                return 'assinatura_incoerente';
            }
            if ($tam > $n - $p) {
                return 'arquivo_truncado';
            }
            $s = substr($dados, $p + 2, $tam - 2);
            $p += $tam;
            if (in_array($marcador, [0xC0, 0xC1, 0xC2], true)) {
                if ($largura !== null || strlen($s) < 6) {
                    return 'assinatura_incoerente';
                }
                $quadro = $marcador;
                $cab = unpack('Cbits/naltura/nlargura/Cn', substr($s, 0, 6));
                $largura = $cab['largura'];
                $altura = $cab['altura'];
                $motivo = $this->dimensoes($largura, $altura);
                if ($motivo !== null) {
                    return $motivo;
                }
                if ($cab['bits'] !== 8 || ! in_array($cab['n'], [1, 3, 4], true) || strlen($s) !== 6 + 3 * $cab['n']) {
                    return 'ilegivel';
                }
                for ($i = 6; $i < strlen($s); $i += 3) {
                    $id = ord($s[$i]);
                    $amostra = ord($s[$i + 1]);
                    if (isset($componentes[$id]) || ($amostra >> 4) < 1 || ($amostra >> 4) > 4 || ($amostra & 15) < 1 || ($amostra & 15) > 4 || ord($s[$i + 2]) > 3) {
                        return 'assinatura_incoerente';
                    }
                    $componentes[$id] = ord($s[$i + 2]);
                }
            } elseif ($marcador === 0xDB) {
                for ($i = 0; $i < strlen($s);) {
                    $info = ord($s[$i++]);
                    $precisao = $info >> 4;
                    $q = $info & 15;
                    $bytes = 64 * (1 + $precisao);
                    if ($precisao > 1 || $q > 3 || $bytes > strlen($s) - $i) {
                        return 'assinatura_incoerente';
                    }
                    for ($j = 0; $j < $bytes; $j += $precisao + 1) {
                        $valor = $precisao === 0 ? ord($s[$i + $j]) : unpack('n', substr($s, $i + $j, 2))[1];
                        if ($valor === 0) {
                            return 'assinatura_incoerente';
                        }
                    }
                    $quantizacao[$q] = true;
                    $i += $bytes;
                }
            } elseif ($marcador === 0xC4) {
                for ($i = 0; $i < strlen($s);) {
                    if (strlen($s) - $i < 17) {
                        return 'assinatura_incoerente';
                    }
                    $info = ord($s[$i++]);
                    if (($info >> 4) > 1 || ($info & 15) > 3) {
                        return 'assinatura_incoerente';
                    }
                    $nCodigos = 0;
                    $espaco = 1;
                    for ($j = 0; $j < 16; $j++) {
                        $q = ord($s[$i++]);
                        $espaco = 2 * $espaco - $q;
                        $nCodigos += $q;
                        if ($espaco < 0) {
                            return 'assinatura_incoerente';
                        }
                    }
                    if ($nCodigos < 1 || $nCodigos > 256 || $espaco === 0 || $nCodigos > strlen($s) - $i) {
                        return 'assinatura_incoerente';
                    }
                    $i += $nCodigos;
                    $huffman[$info] = true;
                }
            } elseif ($marcador === 0xDA) {
                if ($largura === null || strlen($s) < 6 || strlen($s) !== 4 + 2 * ord($s[0]) || ord($s[0]) < 1 || ord($s[0]) > count($componentes)) {
                    return 'assinatura_incoerente';
                }
                $ss = ord($s[strlen($s) - 3]);
                $se = ord($s[strlen($s) - 2]);
                $ahAl = ord($s[strlen($s) - 1]);
                if ($quadro !== 0xC2 && ($ss !== 0 || $se !== 63 || $ahAl !== 0)) {
                    return 'assinatura_incoerente';
                }
                if ($quadro === 0xC2 && ($ss > $se || $se > 63 || ($ss === 0 && $se !== 0) || ($ss > 0 && ord($s[0]) !== 1) || ($ahAl >> 4) > 13 || ($ahAl & 15) > 13)) {
                    return 'assinatura_incoerente';
                }
                $selecionados = [];
                for ($i = 1; $i < strlen($s) - 3; $i += 2) {
                    $id = ord($s[$i]);
                    if (! isset($componentes[$id]) || isset($selecionados[$id])) {
                        return 'assinatura_incoerente';
                    }
                    $tab = ord($s[$i + 1]);
                    if (! isset($quantizacao[$componentes[$id]]) || (($quadro !== 0xC2 || ($ss === 0 && ($ahAl >> 4) === 0)) && ! isset($huffman[$tab >> 4]))
                        || (($quadro !== 0xC2 || $ss > 0) && ! isset($huffman[0x10 | ($tab & 15)]))) {
                        return 'assinatura_incoerente';
                    }
                    $selecionados[$id] = true;
                    if ($ss === 0) {
                        $cobertos[$id] = true;
                    }
                }
                $inicio = $p;
                while (($ff = strpos($dados, "\xff", $p)) !== false) {
                    $p = $ff + 1;
                    while ($p < $n && $dados[$p] === "\xff") {
                        $p++;
                    }
                    if ($p >= $n) {
                        return 'arquivo_truncado';
                    }
                    $m = ord($dados[$p]);
                    if ($m === 0 || ($m >= 0xD0 && $m <= 0xD7)) {
                        $p++;

                        continue;
                    }
                    $p = $ff;
                    break;
                }
                if ($ff === false || $p === $inicio) {
                    return 'arquivo_truncado';
                }
                $scan = true;
            } elseif (! in_array($marcador, [0xDD, 0xFE], true) && ($marcador < 0xE0 || $marcador > 0xEF)) {
                return 'ilegivel';
            }
        }

        return 'arquivo_truncado';
    }
}
