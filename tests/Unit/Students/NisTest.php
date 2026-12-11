<?php

namespace Tests\Unit\Students;

use App\Students\Nis;
use PHPUnit\Framework\TestCase;

final class NisTest extends TestCase
{
    public function test_validacao_do_digito_verificador(): void
    {
        $base = '0000001234';

        $weights = [
            3, 2, 9, 8, 7, 6, 5, 4, 3, 2,
        ];

        $sum = 0;

        foreach ($weights as $index => $weight) {
            $sum += (int) $base[$index] * $weight;
        }

        $digit = 11 - ($sum % 11);

        $digit = $digit >= 10 ? 0 : $digit;

        $valid = $base.$digit;

        $this->assertTrue(Nis::valid($valid));

        $this->assertFalse(
            Nis::valid($base.(($digit + 1) % 10))
        );
    }

    public function test_rejeita_formatos_invalidos(): void
    {
        foreach ([
            null,
            '',
            [],
            12345,
            '12345',
            '000000123456',
            'abcdefghijk',
            '00000-12345',
            str_repeat('0', 11),
            str_repeat('1', 11),
            str_repeat('9', 11),
        ] as $invalid) {
            $this->assertFalse(Nis::valid($invalid));
        }
    }
}
