<?php

namespace App\Educacenso;

use InvalidArgumentException;

/** O motor atual foi implementado e validado exclusivamente para a V6. */
final class ModoGeracao
{
    public const EDICAO = 2026;

    public static function para(int $anoLetivo): ?string
    {
        // Não misturar versões: uma nova edição exige também a atualização
        // explícita do motor (montadores, regras condicionais e validador).
        if (Tabelas::anoMaisRecente() !== self::EDICAO
            || ! is_file(resource_path('educacenso/'.self::EDICAO.'/leiaute.json'))) {
            return null;
        }
        if ($anoLetivo === self::EDICAO) {
            return 'normal';
        }
        if (is_file(resource_path("educacenso/{$anoLetivo}/leiaute.json"))) {
            return null;
        }

        return 'ensaio';
    }

    public static function exigir(int $anoLetivo, bool $ensaio): void
    {
        if (self::para($anoLetivo) !== ($ensaio ? 'ensaio' : 'normal')) {
            throw new InvalidArgumentException('Modo de geração incompatível com o ano letivo e o leiaute disponível.');
        }
    }
}
