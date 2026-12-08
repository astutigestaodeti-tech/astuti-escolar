<?php

namespace App\Archive;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Armazenamento exclusivo em disco local privado. A quarentena é uma entrada
 * separada para o mesmo inode; a disponibilidade depende sempre do catálogo.
 * Não limpar objetos órfãos nem tentar compensar uma confirmação ambígua do banco.
 */
final class DepositoPrivadoAcervo
{
    public function temporarioPrivado(string $caminho): bool
    {
        $real = realpath($caminho);

        return $real !== false && is_file($real) && ! is_link($caminho) && $this->foraDoPublico($real);
    }

    private function foraDoPublico(string $real): bool
    {
        foreach ([public_path(), (string) config('filesystems.disks.public.root')] as $publico) {
            $raiz = realpath($publico) ?: rtrim($publico, DIRECTORY_SEPARATOR);
            if ($raiz !== '' && ($real === $raiz || str_starts_with($real, $raiz.DIRECTORY_SEPARATOR))) {
                return false;
            }
        }

        return true;
    }

    private function pasta(string $municipio, string $tipo): string
    {
        if (! Str::isUuid($municipio) || config('filesystems.disks.local.driver') !== 'local') {
            throw new FalhaDeRecebimento('armazenamento');
        }
        $raiz = realpath(Storage::disk('local')->path(''));
        if ($raiz === false || ! is_dir($raiz) || ! $this->foraDoPublico($raiz)) {
            throw new FalhaDeRecebimento('armazenamento');
        }
        $pasta = $raiz;
        foreach (['acervo', $municipio, $tipo] as $parte) {
            $pai = $pasta;
            $pasta .= DIRECTORY_SEPARATOR.$parte;
            if (is_link($pasta) || (! is_dir($pasta) && ! @mkdir($pasta, 0700) && ! is_dir($pasta))
                || is_link($pasta) || realpath($pasta) !== $pasta) {
                throw new FalhaDeRecebimento('armazenamento');
            }
            $modo = @fileperms($pasta);
            if ($modo === false || ($modo & 0077) !== 0) {
                throw new FalhaDeRecebimento('armazenamento');
            }
            $this->sincronizarPasta($pai);
        }

        return $pasta;
    }

    private function sincronizarPasta(string $pasta): void
    {
        // No disco local Linux, sincronizar também as entradas de diretório
        // antes de permitir que o catálogo anuncie o objeto como disponível.
        $handle = @fopen($pasta, 'rb');
        if ($handle === false) {
            throw new FalhaDeRecebimento('armazenamento');
        }
        try {
            if (! @fsync($handle)) {
                throw new FalhaDeRecebimento('armazenamento');
            }
        } finally {
            fclose($handle);
        }
    }

    /** @return array{quarentena: string, objeto: string} Somente para uso interno. */
    public function gravar(string $municipio, string $chave, string $temporario, ResultadoValidacaoOriginal $validacao): array
    {
        if (! Str::isUuid($chave) || ! $validacao->aceito || $validacao->tamanhoBytes === null || $validacao->sha256 === null
            || ! $this->temporarioPrivado($temporario)) {
            throw new FalhaDeRecebimento('integridade');
        }
        $quarentena = $this->pasta($municipio, 'quarentena').DIRECTORY_SEPARATOR.$chave;
        $objeto = $this->pasta($municipio, 'objetos').DIRECTORY_SEPARATOR.$chave;
        $entrada = @fopen($temporario, 'rb');
        if ($entrada === false) {
            throw new FalhaDeRecebimento('ilegivel');
        }
        try {
            $saida = @fopen($quarentena, 'x+b');
            if ($saida === false) {
                throw new FalhaDeRecebimento('armazenamento');
            }
            try {
                if (! @chmod($quarentena, 0600)) {
                    throw new FalhaDeRecebimento('armazenamento');
                }
                $copiados = @stream_copy_to_stream($entrada, $saida, $validacao->tamanhoBytes + 1);
                if ($copiados !== $validacao->tamanhoBytes || ! feof($entrada)) {
                    throw new FalhaDeRecebimento('integridade');
                }
                if (! @fflush($saida) || ! @fsync($saida) || ! @rewind($saida)) {
                    throw new FalhaDeRecebimento('armazenamento');
                }
                $stat = fstat($saida);
                $hash = hash_init('sha256');
                $lidos = @hash_update_stream($hash, $saida);
                if ($stat === false || $stat['size'] !== $validacao->tamanhoBytes || $lidos !== $validacao->tamanhoBytes
                    || ! hash_equals($validacao->sha256, hash_final($hash))) {
                    throw new FalhaDeRecebimento('integridade');
                }
                // link é exclusivo: nunca substitui um objeto preexistente.
                // Mantém a entrada de quarentena até a confirmação do banco.
                if (! @link($quarentena, $objeto)) {
                    throw new FalhaDeRecebimento('armazenamento');
                }
                clearstatcache(true, $objeto);
                $gravado = @stat($objeto);
                if ($gravado === false || $gravado['ino'] !== $stat['ino'] || $gravado['dev'] !== $stat['dev']
                    || $gravado['size'] !== $validacao->tamanhoBytes || is_link($objeto)) {
                    throw new FalhaDeRecebimento('integridade');
                }
                $this->sincronizarPasta(dirname($quarentena));
                $this->sincronizarPasta(dirname($objeto));
            } finally {
                fclose($saida);
            }
        } finally {
            fclose($entrada);
        }

        return compact('quarentena', 'objeto');
    }

    /** Retira somente a entrada auxiliar, nunca os bytes do original confirmado. */
    public function confirmar(array $locais): void
    {
        $q = @lstat($locais['quarentena']);
        $o = @lstat($locais['objeto']);
        if ($q !== false && $o !== false && ! is_link($locais['quarentena']) && ! is_link($locais['objeto'])
            && $q['dev'] === $o['dev'] && $q['ino'] === $o['ino'] && $q['nlink'] >= 2) {
            @unlink($locais['quarentena']);
        }
    }
}
