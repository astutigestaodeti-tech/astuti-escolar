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
