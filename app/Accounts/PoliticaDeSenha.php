<?php

namespace App\Accounts;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

/**
 * E15: regra de senha das contas. Mínimo de 12 caracteres, sem o nome nem o
 * e-mail da pessoa, fora de uma lista de senhas comuns e com pelo menos
 * cinco caracteres diferentes. Não consulta serviços externos.
 */
final class PoliticaDeSenha implements ValidationRule
{
    private const COMUNS = [
        '123456789012', '1234567890123', 'qwertyuiopas', 'senha1234567', 'senhasenha12', 'password1234',
        'escola123456', 'prefeitura12', 'mudar@123456', 'admin1234567', 'aaaaaaaaaaaa', '000000000000',
        'educacao1234', 'professor123', 'brasil123456', 'abc123456789',
    ];

    public function __construct(private readonly string $nome = '', private readonly string $email = '') {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || mb_strlen($value) < 12) {
            $fail('Use uma senha com pelo menos 12 caracteres.');

            return;
        }
        if (mb_strlen($value) > 128) {
            $fail('Use uma senha com até 128 caracteres.');

            return;
        }
        $normal = self::normalizar($value);
        if (in_array($normal, self::COMUNS, true) || count(array_unique(mb_str_split($value))) < 5) {
            $fail('Essa senha é fácil de adivinhar. Escolha outra, com palavras e números misturados.');

            return;
        }
        $partes = array_filter([
            ...preg_split('/[^a-z0-9]+/', self::normalizar($this->nome)) ?: [],
            ...preg_split('/[^a-z0-9]+/', self::normalizar((string) Str::before($this->email, '@'))) ?: [],
        ], fn (string $parte): bool => strlen($parte) >= 4);
        foreach ($partes as $parte) {
            if (str_contains($normal, $parte)) {
                $fail('A senha não pode conter o seu nome nem o seu e-mail.');

                return;
            }
        }
    }

    private static function normalizar(string $texto): string
    {
        return Str::of($texto)->ascii()->lower()->value();
    }
}
