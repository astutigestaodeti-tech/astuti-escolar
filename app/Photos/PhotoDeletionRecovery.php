<?php

namespace App\Photos;

use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use Throwable;

/**
 * Registro privado de exclusões que falharam. Nunca varre a pasta de fotos:
 * somente UUIDs conhecidos, descartados pela operação que tentou excluí-los.
 */
final class PhotoDeletionRecovery
{
    private const FOLDERS = ['alunos', 'responsaveis', 'autorizados'];

    public function remember(string $path): void
    {
        $marker = $this->marker($path);
        if ($marker === null) {
            Log::warning('Não foi possível registrar exclusão de foto para recuperação.');

            return;
        }

        try {
            File::ensureDirectoryExists(dirname($marker), 0700, true);
            if (File::put($marker, '', true) === false) {
                Log::warning('Não foi possível registrar exclusão de foto para recuperação.');
            }
        } catch (Throwable) {
            // Não incluir caminho, conteúdo nem exceção com dados identificáveis.
            Log::warning('Não foi possível registrar exclusão de foto para recuperação.');
        }
    }

    /** @return list<string> */
    public function pending(): array
    {
        $slug = $this->slug();
        if ($slug === null) {
            return [];
        }

        $paths = [];
        foreach (self::FOLDERS as $folder) {
            $directory = $this->root().'/'.$slug.'/'.$folder;
            if (! File::isDirectory($directory)) {
                continue;
            }
            foreach (File::files($directory) as $file) {
                if ($file->isLink()) {
                    continue;
                }
                $path = 'fotos/'.$slug.'/'.$folder.'/'.substr($file->getFilename(), 0, -8);
                if (str_ends_with($file->getFilename(), '.pending') && $this->marker($path) === $file->getPathname()) {
                    $paths[] = $path;
                }
            }
        }

        sort($paths);

        return $paths;
    }

    /**
     * A fila contém UUIDs que não serão reutilizados por novas fotos.
     * Ainda assim, verificar todos os vínculos, inclusive alunos arquivados.
     * Nunca executar durante restauração de backup ou intervenção no banco.
     */
    public function retry(string $path): bool
    {
        $marker = $this->marker($path);
        if ($marker === null || ! File::isFile($marker) || is_link($marker)) {
            return false;
        }

        try {
            foreach (['students', 'guardians', 'student_pickup_authorizations'] as $table) {
                if (DB::connection('tenant')->table($table)->where('photo_path', $path)->exists()) {
                    return false;
                }
            }

            // Falha ou indisponibilidade do banco interrompe antes da exclusão.
            if (! Storage::disk(IdentificationPhoto::DISK)->delete($path)) {
                return false;
            }

            return File::delete($marker);
        } catch (FilesystemException) {
            return false;
        } catch (Throwable) {
            Log::warning('Recuperação de exclusão de foto interrompida com segurança.');

            return false;
        }
    }

    private function slug(): ?string
    {
        $slug = app(TenantContext::class)->current()?->slug;

        return is_string($slug) && preg_match('/\A[a-z0-9][a-z0-9-]*\z/', $slug) === 1 ? $slug : null;
    }

    private function root(): string
    {
        return rtrim((string) config('filesystems.photo_cleanup_root', storage_path('app/private/foto-exclusoes-pendentes')), '/');
    }

    private function marker(string $path): ?string
    {
        $slug = $this->slug();
        if ($slug === null || preg_match('/\Afotos\/'.preg_quote($slug, '/').'\/(alunos|responsaveis|autorizados)\/([a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}\.jpg)\z/', $path, $matches) !== 1) {
            return null;
        }

        return $this->root().'/'.$slug.'/'.$matches[1].'/'.$matches[2].'.pending';
    }
}
