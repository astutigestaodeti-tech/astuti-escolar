<?php

namespace Tests\Unit;

use App\Archive\LimitesDoAcervo;
use App\Archive\ValidadorDeOriginal;
use App\Support\UploadLimit;
use PHPUnit\Framework\TestCase;

final class ValidadorDeOriginalTest extends TestCase
{
    private function pdf(int $paginas = 1, string $catalogo = '', string $trailer = ''): string
    {
        $objetos = [1 => '<< /Type /Catalog /Pages 2 0 R '.$catalogo.' >>'];
        $kids = [];
        for ($i = 0; $i < $paginas; $i++) {
            $id = $i + 3;
            $kids[] = $id.' 0 R';
            $objetos[$id] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 100 100] /Resources << >> >>';
        }
        $objetos[2] = '<< /Type /Pages /Count '.$paginas.' /Kids ['.implode(' ', $kids).'] >>';
        ksort($objetos);
        $pdf = "%PDF-1.4\n";
        $xref = "0000000000 65535 f \n";
        foreach ($objetos as $id => $objeto) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= $id." 0 obj\n".$objeto."\nendobj\n";
        }
        $offset = strlen($pdf);
        $n = count($objetos) + 1;

        return $pdf."xref\n0 $n\n".$xref.'trailer'."\n<< /Size $n /Root 1 0 R $trailer >>\nstartxref\n$offset\n%%EOF\n";
    }

    private function chunk(string $tipo, string $dados): string
    {
        return pack('N', strlen($dados)).$tipo.$dados.hash('crc32b', $tipo.$dados, true);
    }

    private function png(int $largura = 1, int $altura = 1, string $linhas = "\0\x7f"): string
    {
        return "\x89PNG\r\n\x1a\n".$this->chunk('IHDR', pack('NNCCCCC', $largura, $altura, 8, 0, 0, 0, 0))
            .$this->chunk('IDAT', gzcompress($linhas)).$this->chunk('IEND', '');
    }

    private function jpeg(): string
    {
        // JPEG cinza 1 x 1: tabelas mínimas, um bloco DC zero e EOB.
        $segmento = fn (int $marcador, string $dados): string => "\xff".chr($marcador).pack('n', strlen($dados) + 2).$dados;
        $tabela = "\x01".str_repeat("\0", 15)."\0";

        return "\xff\xd8".$segmento(0xDB, "\0".str_repeat("\x01", 64))
            .$segmento(0xC0, pack('CnnCCCC', 8, 1, 1, 1, 1, 0x11, 0))
            .$segmento(0xC4, "\0".$tabela."\x10".$tabela)
            .$segmento(0xDA, "\x01\x01\0\0\x3f\0")."\x3f\xff\xd9";
    }

    private function verificar(string $bytes, ?string $motivo, ?string $mime = null, string $sufixo = ''): void
    {
        $arquivo = tempnam(sys_get_temp_dir(), 'acv-teste-');
        $this->assertNotFalse($arquivo);
        if ($sufixo !== '') {
            $this->assertTrue(rename($arquivo, $arquivo.$sufixo));
            $arquivo .= $sufixo;
        }
        try {
            $this->assertSame(strlen($bytes), file_put_contents($arquivo, $bytes));
            $resultado = (new ValidadorDeOriginal)->validar($arquivo);
            $this->assertSame($motivo, $resultado->motivo);
            $this->assertSame($motivo === null, $resultado->aceito);
            $this->assertSame(strlen($bytes), $resultado->tamanhoBytes);
            $this->assertSame(hash('sha256', $bytes), $resultado->sha256);
            if ($mime !== null) {
                $this->assertSame($mime, $resultado->mime);
            }
            $this->assertSame($bytes, file_get_contents($arquivo));
            $this->assertSame(['aceito', 'motivo', 'mime', 'tamanhoBytes', 'sha256'], array_keys(get_object_vars($resultado)));
        } finally {
            unlink($arquivo);
        }
    }

    public function test_pdf_valido_e_destino_passivo(): void
    {
        $this->verificar($this->pdf(), null, 'application/pdf');
        $this->verificar($this->pdf(1, '/OpenAction [3 0 R /Fit]'), null, 'application/pdf');
        $this->verificar($this->pdf(50), null, 'application/pdf');
    }

    public function test_pdf_cifrado_e_conteudo_ativo_inclusive_nome_escapado(): void
    {
        $this->verificar($this->pdf(1, '', '/Encrypt 3 0 R'), 'pdf_cifrado', 'application/pdf');
        foreach (['/JavaScript true', '/J#53 (teste)', '/OpenAction << /S /GoTo /D [3 0 R /Fit] >>', '/OpenAction 3 0 R', '/Launch true', '/EmbeddedFile true', '/XFA true', '/AA << >>'] as $ativo) {
            $this->verificar($this->pdf(1, $ativo), 'conteudo_ativo', 'application/pdf');
        }
        $this->verificar($this->pdf(1, '/Type /Catalog'), 'assinatura_incoerente', 'application/pdf');
        $this->verificar($this->pdf(1, '/ObjStm true'), 'ilegivel', 'application/pdf');
    }

    public function test_pdf_51_paginas_e_truncado(): void
    {
        $this->verificar($this->pdf(51), 'paginas_demais', 'application/pdf');
        $this->verificar(substr($this->pdf(), 0, -8), 'arquivo_truncado', 'application/pdf');
    }

    public function test_imagens_validas_e_extensao_nao_influencia_mime(): void
    {
        $this->verificar($this->png(), null, 'image/png');
        $this->verificar($this->jpeg(), null, 'image/jpeg');
        $this->verificar($this->png(), null, 'image/png', '.pdf');
    }

    public function test_imagens_truncadas_e_dimensoes_incoerentes(): void
    {
        $this->verificar(substr($this->png(), 0, -12), 'arquivo_truncado', 'image/png');
        $this->verificar(substr($this->jpeg(), 0, -2), 'arquivo_truncado', 'image/jpeg');
        $this->verificar($this->png(2, 2), 'arquivo_truncado', 'image/png');
        $this->verificar($this->png(10000, 4001), 'imagem_grande_demais', 'image/png');
    }

    public function test_vazio_formato_e_limite_efetivo(): void
    {
        $this->assertSame(min(20 * 1024 * 1024, UploadLimit::bytes()), LimitesDoAcervo::bytes());
        $this->verificar('', 'vazio');
        $this->verificar('PK'.str_repeat('x', 32), 'formato_nao_permitido');
        $this->verificar(str_repeat('x', LimitesDoAcervo::bytes() + 1), 'grande_demais');
        $this->verificar(str_repeat('x', LimitesDoAcervo::MAX_BYTES + 1), 'grande_demais');
    }

    public function test_caminho_inexistente_nao_inventa_hash(): void
    {
        $resultado = (new ValidadorDeOriginal)->validar(sys_get_temp_dir().'/acv-inexistente-'.bin2hex(random_bytes(16)));
        $this->assertFalse($resultado->aceito);
        $this->assertSame('ilegivel', $resultado->motivo);
        $this->assertNull($resultado->sha256);
        $this->assertNull($resultado->tamanhoBytes);
    }
}
