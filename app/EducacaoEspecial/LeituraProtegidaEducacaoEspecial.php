<?php

namespace App\EducacaoEspecial;

use App\Equity\ProtecaoDeDivulgacao;

/** Projeção pura da fotografia previamente autorizada; não é fronteira web. */
final class LeituraProtegidaEducacaoEspecial
{
    public function __construct(private readonly ProtecaoDeDivulgacao $protecao) {}

    public function para(array $diagnostico): array
    {
        return $this->protecao->paraEducacaoEspecial($diagnostico);
    }
}
