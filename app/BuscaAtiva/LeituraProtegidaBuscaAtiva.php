<?php

namespace App\BuscaAtiva;

use App\Equity\ProtecaoDeDivulgacao;

/** Projeção pura da fotografia previamente autorizada; não é fronteira web. */
final class LeituraProtegidaBuscaAtiva
{
    public function __construct(private readonly ProtecaoDeDivulgacao $protecao) {}

    public function para(array $diagnostico): array
    {
        return $this->protecao->paraBuscaAtiva($diagnostico);
    }
}
