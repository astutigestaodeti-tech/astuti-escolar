<?php

namespace App\Educacenso;

use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use Illuminate\Container\Attributes\Bind;

/** Fonte de montagem lógica; em produção sempre usa MontagemDaEscola. */
#[Bind(MontagemDaEscola::class)]
interface FonteMontagemDaEscola
{
    public function para(School $escola, ?SchoolYear $ano, string $dataReferencia, bool $ensaio = false): array;
}
