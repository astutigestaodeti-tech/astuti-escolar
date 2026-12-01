<?php

namespace App\Photos;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use League\Flysystem\FilesystemException;

/**
 * Foto de identificação: preserva a imagem integral em 360 × 480 px e grava de
 * novo como JPEG. Regravar descarta metadados escondidos (como GPS) e
 * qualquer conteúdo que não seja imagem. O arquivo fica no disco privado.
 */
final class IdentificationPhoto
{
    public const WIDTH = 360;

    public const HEIGHT = 480;

    public const SIZE = self::HEIGHT;

    public const DISK = 'local';

    private const MAX_PIXELS = 24_000_000;

    public function store(UploadedFile $file, string $folder): string
    {
        return $this->storeContents((string) file_get_contents($file->getRealPath()), $folder);
    }

    /** Mesmo tratamento de store(), a partir dos bytes da imagem (ex.: lidos de um .zip). */
    public function storeContents(string $contents, string $folder): string
    {
        if (! function_exists('imagecreatefromstring')) {
            throw ValidationException::withMessages(['foto' => 'O servidor ainda não está preparado para fotos (falta a extensão GD do PHP). Avise o suporte.']);
        }

        // Verifique os cabeçalhos antes de alocar a imagem descomprimida no GD.
        $dimensions = @getimagesizefromstring($contents);
        if ($dimensions === false || ! in_array($dimensions[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw ValidationException::withMessages(['foto' => 'Não consegui abrir esta imagem. Envie uma foto JPG, PNG ou WebP.']);
        }
        [$sourceWidth, $sourceHeight] = $dimensions;
        if ($sourceWidth < 1 || $sourceHeight < 1 || $sourceWidth > intdiv(self::MAX_PIXELS, $sourceHeight)) {
            throw ValidationException::withMessages(['foto' => 'A resolução da foto é muito alta. Reduza a imagem para até 24 megapixels e tente novamente.']);
        }

        $image = @imagecreatefromstring($contents);
        if ($image === false) {
            throw ValidationException::withMessages(['foto' => 'Não consegui abrir esta imagem. Envie uma foto JPG, PNG ou WebP.']);
        }

        $image = $this->upright($image, $contents);
        $width = imagesx($image);
        $height = imagesy($image);
        if (min($width, $height) < 120) {
            imagedestroy($image);
            throw ValidationException::withMessages(['foto' => 'A foto está muito pequena. Use uma imagem com pelo menos 120 pixels de largura e altura.']);
        }

        // Encaixe proporcional: nenhum pixel de origem é eliminado por recorte.
        // Formato 3:4 vertical, com preenchimento branco sem cortar a origem.
        $scale = min(self::WIDTH / $width, self::HEIGHT / $height);
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, intdiv(self::WIDTH - $targetWidth, 2), intdiv(self::HEIGHT - $targetHeight, 2), 0, 0, $targetWidth, $targetHeight, $width, $height);
        imagedestroy($image);

        ob_start();
        imagejpeg($canvas, null, 82);
        $jpeg = (string) ob_get_clean();
        imagedestroy($canvas);

        $message = 'Não foi possível armazenar a foto. A foto anterior foi preservada. Tente novamente.';
        if ($jpeg === '') {
            throw ValidationException::withMessages(['foto' => $message]);
        }

        $path = 'fotos/'.$folder.'/'.Str::uuid().'.jpg';
        $disk = Storage::disk(self::DISK);
        try {
            $stored = $disk->put($path, $jpeg);
        } catch (FilesystemException) {
            $stored = false;
        }
        if (! $stored) {
            // O disco pode ter criado um arquivo incompleto antes de falhar.
            // Limpar apenas o novo UUID, nunca a foto anterior.
            try {
                $removed = $disk->delete($path);
            } catch (FilesystemException) {
                $removed = false;
            }
            if (! $removed) {
                Log::warning('Falha na limpeza de foto de identificação após escrita incompleta.');
                app(PhotoDeletionRecovery::class)->remember($path);
            }

            throw ValidationException::withMessages(['foto' => $message]);
        }

        return $path;
    }

    public function delete(?string $path): void
    {
        if ($path === null || ! str_starts_with($path, 'fotos/')) {
            return;
        }

        // A referência já foi retirada no banco (ou a gravação foi revertida).
        // Uma falha transitória de exclusão não deve deixar um arquivo órfão
        // nem esconder o resultado da transação. Repetir apenas o mesmo caminho.
        $disk = Storage::disk(self::DISK);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                if ($disk->delete($path)) {
                    return;
                }
            } catch (FilesystemException) {
                // A exclusão é idempotente; tentar novamente uma única vez.
            }
        }

        // Não registrar caminho, identificador ou bytes da foto no log.
        Log::warning('Falha persistente na exclusão de foto de identificação.');
        app(PhotoDeletionRecovery::class)->remember($path);
    }

    /** Fotos de celular vêm deitadas com a orientação só no EXIF; aqui ficam em pé. */
    private function upright(\GdImage $image, string $contents): \GdImage
    {
        if (! function_exists('exif_read_data') || ! str_starts_with($contents, "\xFF\xD8")) {
            return $image;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($contents));
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);
        if ($rotated === false) {
            return $image;
        }
        imagedestroy($image);

        return $rotated;
    }
}
