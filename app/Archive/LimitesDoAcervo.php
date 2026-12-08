<?php

namespace App\Archive;

use App\Support\UploadLimit;

final class LimitesDoAcervo
{
    public const MAX_BYTES = 20 * 1024 * 1024;

    public const MAX_PAGINAS = 50;

    public const MAX_PDF_EXPANDIDO = 64 * 1024 * 1024;

    public const MAX_PDF_RAZAO = 100;

    public const MAX_PIXELS = 40_000_000;

    public const MAX_ARQUIVOS = 1;

    public const MIMES = ['application/pdf', 'image/jpeg', 'image/png'];

    public static function bytes(): int
    {
        return min(self::MAX_BYTES, UploadLimit::bytes());
    }
}
