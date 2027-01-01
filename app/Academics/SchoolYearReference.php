<?php

namespace App\Academics;

use App\Models\Tenant\SchoolYear;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final readonly class SchoolYearReference
{
    public const CURRENT = 'vigente';

    public const PREVIOUS = 'anterior_nao_concluido';

    public const PLANNING = 'planejamento';

    public const COMPLETED = 'historico_concluido';

    public const NONE = 'sem_ano';

    public const UNAVAILABLE_MESSAGE = 'Ano letivo não disponível para esta consulta.';

    private function __construct(public ?SchoolYear $year, public string $type) {}

    // A precedência do #219 é mantida exatamente, inclusive entre calendários.
    // A referência é de leitura: não ativa o ano nem autoriza lançamento.
    public static function current(): self
    {
        $today = today()->toDateString();
        $year = SchoolYear::query()
            ->where('status', '!=', 'completed')
            ->orderByRaw('CASE WHEN start_date <= ? AND end_date >= ? THEN 0 WHEN start_date <= ? THEN 1 ELSE 2 END', [$today, $today, $today])
            ->orderByRaw('CASE WHEN start_date > ? THEN year END ASC', [$today])
            ->orderByDesc('year')
            ->first();

        return self::forYear($year);
    }

    /** @param Collection<int, SchoolYear> $years Anos permitidos pelo contexto já autorizado. */
    public static function select(Collection $years, string|int|null $selected = null, ?SchoolYear $fixed = null, bool $byNumber = false): self
    {
        if ($selected !== null) {
            $year = $years->firstWhere($byNumber ? 'year' : 'id', $selected);
            abort_if($year === null || ($fixed !== null && $year->id !== $fixed->id), 404, self::UNAVAILABLE_MESSAGE);

            return self::forYear($year);
        }

        if ($fixed !== null) {
            return self::forYear($fixed);
        }

        $reference = self::current();

        return $years->contains('id', $reference->year?->id) ? $reference : self::forYear(null);
    }

    /**
     * Ano padrão dos relatórios de indicadores (só leitura): o ano vigente, ou, quando ele
     * ainda não começou ou não existe, o último ano que já começou, para o relatório abrir
     * com números em vez de "indisponível".
     *
     * @param  Collection<int, SchoolYear>  $years
     */
    public static function forReport(Collection $years): ?SchoolYear
    {
        $reference = self::select($years);
        if ($reference->year !== null && in_array($reference->type, [self::CURRENT, self::PREVIOUS], true)) {
            return $reference->year;
        }
        $today = today();

        return $years
            ->filter(fn (SchoolYear $year): bool => $year->status !== 'planned' && $year->start_date !== null && $year->start_date->lte($today))
            ->sortByDesc(fn (SchoolYear $year): string => $year->start_date->toDateString())
            ->first() ?? $reference->year ?? $years->first();
    }

    /** Data de referência padrão de um relatório: hoje, ou o último dia do ano quando ele já terminou. */
    public static function reportCutoff(?SchoolYear $year): string
    {
        $today = today()->toDateString();
        $end = $year?->end_date?->toDateString();

        return $end !== null && $end < $today ? $end : $today;
    }

    public static function forYear(?SchoolYear $year, ?Carbon $day = null): self
    {
        $day ??= today();
        $type = match (true) {
            $year === null => self::NONE,
            $year->status === 'completed' => self::COMPLETED,
            $year->status === 'planned', $year->start_date->gt($day) => self::PLANNING,
            $day->betweenIncluded($year->start_date, $year->end_date) => self::CURRENT,
            default => self::PREVIOUS,
        };

        return new self($year, $type);
    }

    public function label(): string
    {
        return match ($this->type) {
            self::CURRENT => 'Ano vigente',
            self::PREVIOUS => 'Ano anterior não concluído',
            self::PLANNING => 'Planejamento (não vigente)',
            self::COMPLETED => 'Ano concluído (consulta histórica)',
            self::NONE => 'Sem ano de referência',
        };
    }
}
