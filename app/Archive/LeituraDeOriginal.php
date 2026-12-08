<?php

namespace App\Archive;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lê uma única vez, de um descritor local identificado antes e depois de abrir.
 * O buffer devolvido é exatamente o que foi verificado, sem reabrir o caminho
 * nem fazer uma segunda leitura vulnerável a alteração in-place.
 */
final class LeituraDeOriginal
{
    /** @return array{resultado: string, bytes?: string} */
    public function ler(string $municipio, string $chave, int $tamanho, string $sha256): array
    {
        if (! Str::isUuid($municipio) || ! Str::isUuid($chave)
            || config('filesystems.disks.local.driver') !== 'local'
            || $tamanho <= 0 || $tamanho > LimitesDoAcervo::MAX_BYTES
            || preg_match('/\A[0-9a-f]{64}\z/D', $sha256) !== 1) {
            return ['resultado' => 'ilegivel'];
        }

        $raiz = realpath(Storage::disk('local')->path(''));
        if ($raiz === false || ! is_dir($raiz)) {
            return ['resultado' => 'ausente'];
        }
        foreach ([public_path(), (string) config('filesystems.disks.public.root')] as $publico) {
            $base = realpath($publico) ?: rtrim($publico, DIRECTORY_SEPARATOR);
            if ($base !== '' && ($raiz === $base || str_starts_with($raiz, $base.DIRECTORY_SEPARATOR))) {
                return ['resultado' => 'ilegivel'];
            }
        }
        $pasta = $raiz;
        foreach (['acervo', $municipio, 'objetos'] as $parte) {
            $pasta .= DIRECTORY_SEPARATOR.$parte;
            clearstatcache(true, $pasta);
            $stat = @lstat($pasta);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0040000
                || ($stat['mode'] & 0077) !== 0 || realpath($pasta) !== $pasta) {
                return ['resultado' => 'ausente'];
            }
        }
        $caminho = $pasta.DIRECTORY_SEPARATOR.$chave;
        clearstatcache(true, $caminho);
        $antes = @lstat($caminho);
        if ($antes === false || ($antes['mode'] & 0170000) !== 0100000
            || ($antes['mode'] & 0077) !== 0 || realpath($caminho) !== $caminho) {
            return ['resultado' => 'ausente'];
        }
        if ($antes['size'] !== $tamanho) {
            return ['resultado' => 'tamanho_divergente'];
        }
        $handle = @fopen($caminho, 'rb');
        if ($handle === false) {
            return ['resultado' => 'ilegivel'];
        }
        try {
            // PHP não fornece O_NOFOLLOW em fopen. Diretórios privados, lstat e
            // identidade do inode impedem ler um destino trocado ou um symlink.
            if (! @flock($handle, LOCK_SH | LOCK_NB)) {
                return ['resultado' => 'ilegivel'];
            }
            $aberto = fstat($handle);
            if (! $this->mesmo($antes, $aberto) || ! $this->mesmo($aberto, $this->entrada($caminho))) {
                return ['resultado' => 'ilegivel'];
            }
            $bytes = '';
            $hash = hash_init('sha256');
            while (! feof($handle)) {
                $bloco = @fread($handle, min(65536, $tamanho + 1 - strlen($bytes)));
                if ($bloco === false || ($bloco === '' && ! feof($handle))) {
                    return ['resultado' => 'ilegivel'];
                }
                $bytes .= $bloco;
                hash_update($hash, $bloco);
                if (strlen($bytes) > $tamanho) {
                    return ['resultado' => 'tamanho_divergente'];
                }
            }
            if (strlen($bytes) !== $tamanho) {
                return ['resultado' => 'tamanho_divergente'];
            }
            if (! hash_equals($sha256, hash_final($hash))) {
                return ['resultado' => 'hash_divergente'];
            }
            if (! $this->mesmo($aberto, fstat($handle)) || ! $this->mesmo($aberto, $this->entrada($caminho))) {
                return ['resultado' => 'ilegivel'];
            }

            return ['resultado' => 'integro', 'bytes' => $bytes];
        } finally {
            fclose($handle);
        }
    }

    private function entrada(string $caminho): array|false
    {
        clearstatcache(true, $caminho);

        return realpath($caminho) === $caminho ? @lstat($caminho) : false;
    }

    private function mesmo(array|false $a, array|false $b): bool
    {
        if ($a === false || $b === false) {
            return false;
        }
        foreach (['dev', 'ino', 'mode', 'size', 'mtime', 'ctime'] as $campo) {
            if ($a[$campo] !== $b[$campo]) {
                return false;
            }
        }

        return ($b['mode'] & 0170000) === 0100000;
    }
}
