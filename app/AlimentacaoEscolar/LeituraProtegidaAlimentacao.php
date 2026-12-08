<?php

namespace App\AlimentacaoEscolar;

use App\Equity\ProtecaoDeDivulgacao;

/** Projeção pura da fotografia previamente autorizada; não é fronteira web. */
final class LeituraProtegidaAlimentacao
{
    public function __construct(private readonly ProtecaoDeDivulgacao $protecao) {}

    public function para(array $diagnostico): array
    {
        return $this->protecao->paraAlimentacao($diagnostico);
    }
}
