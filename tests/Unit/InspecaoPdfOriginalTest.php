<?php

namespace Tests\Unit;

use App\Archive\InspecaoPdfOriginal;
use App\Archive\ValidadorDeOriginal;
use PHPUnit\Framework\TestCase;

final class InspecaoPdfOriginalTest extends TestCase
{
    private function fixture(string $nome, int $esperado): void
    {
        $arquivo = __DIR__.'/../Fixtures/acervo/'.$nome.'.pdf';
        $dados = file_get_contents($arquivo);
        $this->assertNotFalse($dados);
        $r = (new ValidadorDeOriginal)->validar($arquivo);
        $this->assertNull($r->motivo, $nome);
        $this->assertTrue($r->aceito);
        $this->assertSame('application/pdf', $r->mime);
        $this->assertSame(strlen($dados), $r->tamanhoBytes);
        $this->assertSame(hash('sha256', $dados), $r->sha256);
        $paginas = null;
        $this->assertNull((new InspecaoPdfOriginal)->motivo($dados, $paginas));
        $this->assertSame($esperado, $paginas);
        $this->assertSame($dados, file_get_contents($arquivo));
    }

    public function test_reportlab(): void
    {
        $this->fixture('reportlab', 2);
    }

    public function test_linearizado(): void
    {
        $this->fixture('linearizado', 2);
    }

    public function test_object_streams(): void
    {
        $this->fixture('object-streams', 2);
    }

    public function test_img2pdf(): void
    {
        $this->fixture('img2pdf', 1);
    }

    public function test_imagemagick(): void
    {
        $this->fixture('imagemagick', 1);
    }

    private function conferir(string $pdf, ?string $motivo, ?int $paginas = null): void
    {
        $contagem = null;
        $this->assertSame($motivo, (new InspecaoPdfOriginal)->motivo($pdf, $contagem));
        $this->assertSame($paginas, $contagem);
    }

    private function classico(string $catalogo = ''): string
    {
        $pdf = "%PDF-1.4\n";
        $xref = "0000000000 65535 f \n";
        foreach ([1 => '<< /Type /Catalog /Pages 2 0 R '.$catalogo.' >>', 2 => '<< /Type /Pages /Count 1 /Kids [3 0 R] >>', 3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 100 100] >>'] as $id => $obj) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= "$id 0 obj\n$obj\nendobj\n";
        }
        $pos = strlen($pdf);

        return $pdf."xref\n0 4\n$xref"."trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n$pos\n%%EOF\n";
    }

    private function revisao(string $pdf, string $catalogo = '', bool $ciclo = false): string
    {
        preg_match('/startxref\s+(\d+)\s+%%EOF\s*\z/', $pdf, $m);
        $offset = strlen($pdf);
        $pdf .= "1 0 obj\n<< /Type /Catalog /Pages 2 0 R $catalogo >>\nendobj\n";
        $pos = strlen($pdf);
        $prev = $ciclo ? $pos : (int) $m[1];

        return $pdf."xref\n1 1\n".sprintf("%010d 00000 n \n", $offset)."trailer\n<< /Size 4 /Root 1 0 R /Prev $prev >>\nstartxref\n$pos\n%%EOF\n";
    }

    private function comprimido(string $catalogo = '', bool $excesso = false): string
    {
        $objs = ['<< /Type /Catalog /Pages 2 0 R '.$catalogo.' >>', '<< /Type /Pages /Count 1 /Kids [3 0 R] >>', '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 100 100] >>'];
        $cab = '';
        $corpo = '';
        foreach ($objs as $i => $obj) {
            $cab .= ($i + 1).' '.strlen($corpo).' ';
            $corpo .= $obj."\n";
        }
        if ($excesso) {
            $corpo .= str_repeat(' ', 200000);
        }
        $fluxo = gzcompress($cab.$corpo);
        $pdf = "%PDF-1.5\n";
        $pos4 = strlen($pdf);
        $pdf .= '4 0 obj'."\n<< /Type /ObjStm /N 3 /First ".strlen($cab).' /Filter /FlateDecode /Length '.strlen($fluxo)." >>\nstream\n".$fluxo."\nendstream\nendobj\n";
        $pos5 = strlen($pdf);
        $xref = pack('CNn', 0, 0, 65535);
        for ($i = 0; $i < 3; $i++) {
            $xref .= pack('CNn', 2, 4, $i);
        }
        $xref .= pack('CNn', 1, $pos4, 0).pack('CNn', 1, $pos5, 0);
        $xref = gzcompress($xref);

        return $pdf."5 0 obj\n<< /Type /XRef /Size 6 /W [1 4 2] /Root 1 0 R /Filter /FlateDecode /Length ".strlen($xref)." >>\nstream\n".$xref."\nendstream\nendobj\nstartxref\n$pos5\n%%EOF\n";
    }

    public function test_objetos_comprimidos_e_seguranca(): void
    {
        $this->conferir($this->comprimido(), null, 1);
        foreach (['/JavaScript true', '/J#53 (teste)', '/Launch true', '/EmbeddedFiles << >>', '/XFA true', '/AA << >>', '/OpenAction << /S /URI /URI (https://example.invalid) >>'] as $ativo) {
            $this->conferir($this->comprimido($ativo), 'conteudo_ativo');
        }
        $this->conferir($this->comprimido('/Encrypt 3 0 R'), 'pdf_cifrado');
        $this->conferir($this->comprimido(excesso: true), 'ilegivel');
    }

    public function test_revisoes_incrementais_e_prev_ciclico(): void
    {
        $this->conferir($this->revisao($this->classico()), null, 1);
        $this->conferir($this->revisao($this->classico('/JavaScript true')), 'conteudo_ativo');
        $this->conferir($this->revisao($this->classico(), '/Encrypt 3 0 R'), 'pdf_cifrado');
        $this->conferir($this->revisao($this->classico(), ciclo: true), 'ilegivel');
    }

    public function test_links_e_formulario_passivos(): void
    {
        $this->conferir($this->classico('/AcroForm << /Fields [] >> /Exemplo << /Type /Annot /Subtype /Link /A << /S /URI /URI (https://example.invalid) >> >>'), null, 1);
        $this->conferir($this->classico('/Exemplo << /Type /Annot /Subtype /Link /A << /Type /Action /S /Named /N /NextPage >> >>'), null, 1);
        $this->conferir($this->classico('/OpenAction [3 0 R /Fit]'), null, 1);
        $this->conferir($this->classico('/OpenAction << /S /Named /N /NextPage >>'), 'conteudo_ativo');
        $this->conferir($this->classico('/AcroForm << /XFA true >>'), 'conteudo_ativo');
    }
}
