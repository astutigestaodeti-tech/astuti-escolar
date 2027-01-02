<?php

namespace App\Support;

/**
 * Quantidade com a palavra no singular ou no plural, sem o "(s)" das telas:
 * Plural::de(1, 'aluno', 'alunos') = "1 aluno"; Plural::de(3, ...) = "3 alunos".
 */
final class Plural
{
    public static function de(int|float|null $quantidade, string $singular, string $plural): string
    {
        $n = (int) ($quantidade ?? 0);

        return number_format($n, 0, ',', '.').' '.($n === 1 ? $singular : $plural);
    }

    /** Só a palavra, para quando o número já aparece antes. */
    public static function palavra(int|float|null $quantidade, string $singular, string $plural): string
    {
        return (int) ($quantidade ?? 0) === 1 ? $singular : $plural;
    }
}
