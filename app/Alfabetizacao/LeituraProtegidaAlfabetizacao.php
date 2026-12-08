<?php

namespace App\Alfabetizacao;

use App\Equity\ProtecaoDeDivulgacao;

/**
 * Projeção pura do universo já autorizado. Não é fronteira de acesso web:
 * autorização, 2FA e auditoria da futura consulta serão tratados no PR próprio.
 */
final class LeituraProtegidaAlfabetizacao
{
    public function __construct(private readonly ProtecaoDeDivulgacao $protecao) {}

    public function para(array $universo): array
    {
        return $this->protecao->paraAlfabetizacao($universo);
    }
}
