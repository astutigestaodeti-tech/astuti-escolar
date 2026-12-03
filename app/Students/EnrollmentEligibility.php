<?php

namespace App\Students;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Catálogo inicial do #257. Consulta apenas, sem autorizar ou gravar matrícula. */
final class EnrollmentEligibility
{
    public const STATES = ['active', 'transferred', 'left_network', 'abandoned', 'completed', 'deceased', 'corrected_death'];

    public const ISSUES = [
        'regular_overlap' => 'Sobreposição de escolarizações regulares',
        'inverted_window' => 'Janela invertida',
        'outside_year' => 'Data fora do ano letivo',
        'active_with_exit' => 'Vínculo ativo com data de saída',
        'missing_transfer_link' => 'Transferência sem elo válido',
        'class_scope' => 'Turma de outra escola ou ano, ou indisponível',
        'missing_class' => 'Sem turma alocada',
        'missing_start_date' => 'Data de início não informada',
        'missing_end_date' => 'Data de saída não informada',
    ];

    /** Null significa rede autorizada; [] não autoriza escola alguma. */
    public function links(?array $schoolIds, ?string $yearId = null): Builder
    {
        return $this->projection(DB::connection('tenant')->table('student_enrollments as e'), $schoolIds, $yearId);
    }

    /** Pessoa selecionada por UUID autorizado, sem fusão por nome/documento. */
    public function forPerson(string $studentId, ?array $schoolIds, ?string $yearId = null): Builder
    {
        return $this->links($schoolIds, $yearId)->where('e.student_id', $studentId);
    }

    /** Antevisão de candidato; futura escrita deverá revalidar sob lock. */
    public function candidate(string $studentId, string $schoolId, string $yearId, ?string $classId,
        ?string $start, ?string $end, string $state = 'active', ?string $existingId = null): ?object
    {
        $input = DB::connection('tenant')->query()->selectRaw(
            'CAST(? AS uuid) AS id, CAST(? AS uuid) AS student_id, CAST(? AS uuid) AS school_id, CAST(? AS uuid) AS school_year_id, CAST(? AS uuid) AS school_class_id, CAST(? AS date) AS started_at, CAST(? AS date) AS ended_at, CAST(? AS text) AS status, CAST(NULL AS timestamp) AS deleted_at',
            [$existingId, $studentId, $schoolId, $yearId, $classId, $start, $end, $state],
        );

        return $this->projection(DB::connection('tenant')->query()->fromSub($input, 'e'), [$schoolId], $yearId)->first();
    }

    private function projection(Builder $query, ?array $schoolIds, ?string $yearId): Builder
    {
        return $query->join('students as person', 'person.id', '=', 'e.student_id')
            ->join('schools as school', 'school.id', '=', 'e.school_id')
            ->join('school_years as year', 'year.id', '=', 'e.school_year_id')
            ->leftJoin('school_classes as c', 'c.id', '=', 'e.school_class_id')
            ->whereNull('e.deleted_at')->whereNull('person.deleted_at')
            ->whereNull('school.deleted_at')->whereNull('year.deleted_at')
            ->when($schoolIds !== null, fn (Builder $q) => $q->whereIn('e.school_id', $schoolIds))
            ->when($yearId !== null, fn (Builder $q) => $q->where('e.school_year_id', $yearId))
            ->select(['e.id as enrollment_id', 'e.student_id', 'e.school_id', 'e.school_year_id', 'person.full_name as student_name',
                'school.name as school_name', 'year.year as school_year', 'e.started_at', 'e.ended_at', 'e.status',
                'school.status as school_status', 'year.status as year_status'])
            // Nunca projetar turma fora do escopo ou dados do vínculo concorrente.
            ->selectRaw('CASE WHEN c.school_id = e.school_id AND c.school_year_id = e.school_year_id AND c.deleted_at IS NULL THEN c.name ELSE NULL END AS class_name')
            // O catálogo atual é regular para todo vínculo, inclusive sem turma ou censo.
            // Uma futura exceção complementar exige classificação explícita e revisão
            // conjunta desta projeção e dos dois lados de overlapSql().
            ->selectRaw("'regular' AS classification")
            ->selectRaw(<<<'SQL'
                COALESCE(e.started_at > e.ended_at, false) AS inverted_window,
                (COALESCE(e.started_at NOT BETWEEN year.start_date AND year.end_date, false)
                    OR COALESCE(e.ended_at NOT BETWEEN year.start_date AND year.end_date, false)) AS outside_year,
                (e.status = 'active' AND e.ended_at IS NOT NULL) AS active_with_exit,
                (e.school_class_id IS NULL) AS missing_class,
                (e.school_class_id IS NOT NULL AND (c.id IS NULL OR c.school_id <> e.school_id OR c.school_year_id <> e.school_year_id OR c.deleted_at IS NOT NULL)) AS class_scope,
                (e.status = 'transferred' AND NOT EXISTS (
                    SELECT 1 FROM enrollment_transfer_links l
                    JOIN student_enrollments d ON d.id = l.destination_enrollment_id
                    WHERE l.source_enrollment_id = e.id AND d.deleted_at IS NULL
                      AND d.student_id = e.student_id AND d.school_year_id = e.school_year_id
                      AND d.school_id <> e.school_id AND e.ended_at = l.transfer_date AND d.started_at = l.transfer_date
                )) AS missing_transfer_link,
                (e.started_at IS NULL) AS missing_start_date,
                (e.status <> 'active' AND e.ended_at IS NULL) AS missing_end_date,
                (e.started_at IS NULL OR (e.status <> 'active' AND e.ended_at IS NULL)) AS incomplete_window
                SQL)
            ->selectRaw($this->overlapSql(), [...self::STATES, ...self::STATES]);
    }

    /**
     * Janela inclusiva, mesmo UUID de pessoa e ano. Só o encontro na data
     * de transferência comprovada é exceção. Datas ausentes não são prova
     * de conflito, ficam para conferência. Não retorna o outro vínculo.
     */
    private function overlapSql(): string
    {
        return <<<'SQL'
            COALESCE((e.status IN (?, ?, ?, ?, ?, ?, ?) AND e.started_at IS NOT NULL
                AND (e.status = 'active' OR e.ended_at IS NOT NULL)
                AND e.started_at BETWEEN year.start_date AND year.end_date
                AND COALESCE(e.ended_at, year.end_date) BETWEEN e.started_at AND year.end_date
                AND EXISTS (
                    SELECT 1 FROM student_enrollments other
                    JOIN schools os ON os.id = other.school_id
                    WHERE other.student_id = e.student_id AND other.school_year_id = e.school_year_id
                      AND other.id IS DISTINCT FROM e.id AND other.deleted_at IS NULL
                      AND os.deleted_at IS NULL
                      AND other.status IN (?, ?, ?, ?, ?, ?, ?) AND other.started_at IS NOT NULL
                      AND (other.status = 'active' OR other.ended_at IS NOT NULL)
                      AND other.started_at BETWEEN year.start_date AND year.end_date
                      AND COALESCE(other.ended_at, year.end_date) BETWEEN other.started_at AND year.end_date
                      AND e.started_at <= COALESCE(other.ended_at, year.end_date)
                      AND other.started_at <= COALESCE(e.ended_at, year.end_date)
                      AND NOT EXISTS (
                          SELECT 1 FROM enrollment_transfer_links boundary
                          WHERE e.school_id <> other.school_id AND (
                              (boundary.source_enrollment_id = e.id AND boundary.destination_enrollment_id = other.id
                                  AND e.status = 'transferred' AND e.ended_at = boundary.transfer_date AND other.started_at = boundary.transfer_date)
                              OR (boundary.source_enrollment_id = other.id AND boundary.destination_enrollment_id = e.id
                                  AND other.status = 'transferred' AND other.ended_at = boundary.transfer_date AND e.started_at = boundary.transfer_date)
                          )
                      )
                )), false) AS regular_overlap
            SQL;
    }

    public function assessment(?object $link): string
    {
        if ($link === null || ! in_array($link->status, self::STATES, true)
            || $link->class_scope || $link->inverted_window || $link->outside_year || $link->active_with_exit
            || $link->missing_transfer_link || $link->regular_overlap) {
            return 'conflict';
        }

        if ($link->missing_class || $link->incomplete_window || $link->status !== 'active'
            || $link->school_status !== 'active' || ! in_array($link->year_status, ['active', 'planned'], true)) {
            return 'review';
        }

        return 'eligible';
    }

    /** Uma única agregação no mesmo escopo/ano da lista, antes do filtro por tipo. */
    public function issueCounts(?array $schoolIds, ?string $yearId = null): array
    {
        $columns = array_map(fn (string $key): string => 'COUNT(*) FILTER (WHERE '.$key.') AS '.$key, array_keys(self::ISSUES));
        $counts = DB::connection('tenant')->query()->fromSub($this->links($schoolIds, $yearId), 'links')
            ->selectRaw(implode(', ', $columns))->first();

        return array_map('intval', (array) $counts);
    }

    public function diagnostics(?array $schoolIds, ?string $yearId = null, ?string $issue = null): Builder
    {
        $query = DB::connection('tenant')->query()->fromSub($this->links($schoolIds, $yearId), 'links');

        return $query->where(function (Builder $q) use ($issue): void {
            foreach ($issue === null ? array_keys(self::ISSUES) : [$issue] as $key) {
                if (! array_key_exists($key, self::ISSUES)) {
                    $q->whereRaw('1 = 0');
                } else {
                    $q->orWhere($key, true);
                }
            }
        })->orderByDesc('school_year')->orderBy('school_name')->orderBy('student_name')->orderBy('enrollment_id');
    }
}
