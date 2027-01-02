<?php

namespace App\Security;

/**
 * Chave única do segundo fator. Desligado, o login pede só e-mail e senha, e
 * as telas que pediam o código passam direto. O código do aplicativo continua
 * no sistema para a instalação que ligar ASTUTI_SEGUNDO_FATOR=true.
 */
final class SegundoFator
{
    public static function exigido(): bool
    {
        return config('auth.two_factor.required') === true;
    }
}
