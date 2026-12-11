<?php

namespace App\Students;

use SensitiveParameter;

final class Nis
{
    private const WEIGHTS = [
        3, 2, 9, 8, 7, 6, 5, 4, 3, 2,
    ];

    public static function valid(
        #[SensitiveParameter]
        mixed $value,
    ): bool {
        if (! is_string($value)
            || preg_match('/\A[0-9]{11}\z/D', $value) !== 1) {
            return false;
        }

        // Sequências de dígitos repetidos não representam um NIS válido.
        if (count(array_unique(str_split($value))) === 1) {
            return false;
        }

        $sum = 0;

        foreach (self::WEIGHTS as $index => $weight) {
            $sum += ((int) $value[$index]) * $weight;
        }

        $digit = 11 - ($sum % 11);

        if ($digit >= 10) {
            $digit = 0;
        }

        return $digit === (int) $value[10];
    }
}
