<?php

namespace App\Academics;

use App\Models\Tenant\SchoolYear;
use Illuminate\Support\Carbon;

/**
 * Quando a data consultada não cai em nenhum ano letivo (férias, antes do
 * início das aulas), indica o ano em preparação para a tela oferecer o
 * atalho (auditoria de 02/01/2027, AU-041).
 */
final class DiaForaDoAnoLetivo
{
    /** @return array{ano: int, inicio: Carbon}|null */
    public function proximoAno(string $day): ?array
    {
        $years = SchoolYear::query()->whereNull('deleted_at')->whereNotNull('start_date')->whereNotNull('end_date');
        if ((clone $years)->where('start_date', '<=', $day)->where('end_date', '>=', $day)->exists()) {
            return null;
        }
        $next = (clone $years)->where('start_date', '>', $day)->orderBy('start_date')->first(['year', 'start_date']);

        return $next === null ? null : ['ano' => (int) $next->year, 'inicio' => Carbon::parse($next->start_date)];
    }
}
