<?php

namespace App\Archive;

use finfo;

final class ValidadorDeOriginal
{
    /** Somente leitura de um temporário local, regular e privado do chamador. */
    public function validar(string $caminho): ResultadoValidacaoOriginal
    {
        if (str_contains($caminho, "\0") || str_contains($caminho, "://") || ! is_file($caminho) || is_link($caminho)) {
            return new ResultadoValidacaoOriginal('ilegivel', null, null, null);
        }
        $arquivo = @fopen($caminho, 'rb');
        if ($arquivo === false) {
            return new ResultadoValidacaoOriginal('ilegivel', null, null, null);
        }
        try {
            $antes = fstat($arquivo);
            if ($antes === false || ($antes['mode'] & 0170000) !== 0100000) {
                return new ResultadoValidacaoOriginal('ilegivel', null, null, null);
            }
            $limite = LimitesDoAcervo::bytes();
            $hash = hash_init('sha256');
            $bytes = 0;
            $dados = '';
            $prefixo = '';
            while (! feof($arquivo)) {
                $bloco = @fread($arquivo, 65536);
                if ($bloco === false || ($bloco === '' && ! feof($arquivo))) {
                    return new ResultadoValidacaoOriginal('ilegivel', null, null, null);
                }
                $bytes += strlen($bloco);
                hash_update($hash, $bloco);
                if (strlen($prefixo) < 65536) {
                    $prefixo .= substr($bloco, 0, 65536 - strlen($prefixo));
                }
                if ($bytes <= $limite) {
                    $dados .= $bloco;
                } else {
                    $dados = '';
                }
            }
            $depois = fstat($arquivo);
            if ($depois === false || $bytes !== $antes['size'] || $bytes !== $depois['size']
                || $antes['mtime'] !== $depois['mtime'] || $antes['ctime'] !== $depois['ctime']) {
                return new ResultadoValidacaoOriginal('ilegivel', null, null, null);
            }
            $sha = hash_final($hash);
            $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($prefixo) ?: null;
            $assinatura = match (true) {
                str_starts_with($prefixo, '%PDF-') => 'application/pdf',
                str_starts_with($prefixo, "\x89PNG\r\n\x1a\n") => 'image/png',
                str_starts_with($prefixo, "\xff\xd8\xff") => 'image/jpeg',
                default => null,
            };
            $motivo = match (true) {
                $bytes === 0 => 'vazio',
                $bytes > $limite => 'grande_demais',
                $assinatura === null => in_array($mime, LimitesDoAcervo::MIMES, true) ? 'assinatura_incoerente' : 'formato_nao_permitido',
                default => $this->inspecionar($dados, $assinatura),
            };
            if ($motivo === null && $mime !== $assinatura) {
                $motivo = 'assinatura_incoerente';
            }

            return new ResultadoValidacaoOriginal($motivo, $mime, $bytes, $sha);
        } finally {
            fclose($arquivo);
        }
    }

    private function inspecionar(string $dados, string $mime): ?string
    {
        if ($mime === 'application/pdf') {
            return (new InspecaoPdfOriginal)->motivo($dados);
        }

        return (new InspecaoImagemOriginal)->motivo($dados, $mime);
    }
}
