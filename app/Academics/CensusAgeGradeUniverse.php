<?php

namespace App\Academics;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentEnrollment;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Retrato reconstruível, não a taxa publicada do Inep nem um snapshot oficial. */
final class CensusAgeGradeUniverse
{
    public const MOTIVOS = [
        'inicio_ausente' => 'Sem data de início',
        'serie_nao_comprovada' => 'Série na data de referência não comprovada',
        'vinculo_ambiguo' => 'Vínculo vigente não comprovado',
        ...DistorcaoIdadeSerie::MOTIVOS,
    ];

    public function __construct(private readonly DistorcaoIdadeSerie $distorcao) {}

    public static function dataReferenciaCenso(int $ano): Carbon
    {
        $date = Carbon::create($ano, 5, 31)->startOfDay();
        while ($date->dayOfWeek !== Carbon::WEDNESDAY) {
            $date->subDay();
        }

        return $date;
    }

    public function forYear(SchoolYear $year, ?School $school = null): array
    {
        $dataReferenciaCenso = self::dataReferenciaCenso($year->year);
        if ($dataReferenciaCenso->gt(now())) {
            return [...$this->emptyCounts(), 'reference' => $dataReferenciaCenso, 'available' => false, 'schools' => []];
        }

        $db = DB::connection('tenant');
        if ($db->transactionLevel() > 0) {
            return $this->collect($year, $school, $dataReferenciaCenso);
        }

        return $db->transaction(function () use ($db, $year, $school, $dataReferenciaCenso): array {
            // Dados e auditoria precisam pertencer ao mesmo retrato de leitura.
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $this->collect($year, $school, $dataReferenciaCenso);
        });
    }

    private function collect(SchoolYear $year, ?School $school, Carbon $dataReferenciaCenso): array
    {
        $total = $this->emptyCounts();
        // Não limitar a turmas/escolas atualmente ativas nem à situação atual do vínculo.
        // Registros excluídos logicamente são correções administrativas, fora desta reconstrução.
        $schools = School::query()->when($school, fn ($q) => $q->whereKey($school->id))->orderBy('name')->get(['id', 'name']);
        $now = now();
        $date = $dataReferenciaCenso->toDateString();
        $entries = StudentEnrollment::query()->where('school_year_id', $year->id)
            ->whereIn('school_id', $schools->pluck('id'))
            ->whereHas('student', fn ($q) => $q->whereNull('deleted_at'))
            ->where(function ($q) use ($date): void {
                $q->whereNull('started_at')->orWhere(function ($window) use ($date): void {
                    $window->where('started_at', '<=', $date)
                        ->where(fn ($end) => $end->whereNull('ended_at')->orWhere('ended_at', '>', $date));
                });
            })
            ->with('student:id,birth_date')
            ->select(['id', 'student_id', 'school_id', 'school_year_id', 'school_class_id', 'inep_stage_code', 'status', 'started_at', 'ended_at', 'created_at'])
            // Só booleano de concorrência, sem trazer identidade ou dados de outra escola.
            ->selectRaw(<<<'SQL'
                CAST(EXISTS (
                    SELECT 1 FROM student_enrollments other
                    JOIN schools os ON os.id = other.school_id AND os.deleted_at IS NULL
                    WHERE other.student_id = student_enrollments.student_id
                      AND other.school_year_id = student_enrollments.school_year_id
                      AND other.id <> student_enrollments.id AND other.deleted_at IS NULL
                      AND (other.started_at IS NULL OR other.started_at <= ?)
                      AND (other.ended_at IS NULL OR other.ended_at > ?)
                ) AS integer) AS conflicting_window
                SQL, [$date, $date])
            ->get();
        $allocations = DB::connection('tenant')->table(EnrollmentAllocationHistory::TABLE)
            ->whereIn('enrollment_id', $entries->pluck('id'))->where('school_year_id', $year->id)
            ->where('valid_from', '<=', $date)->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', $date))
            ->get(['enrollment_id', 'school_id', 'school_class_id', 'inep_stage_code', 'class_inep_stage_code', 'class_type'])
            ->keyBy('enrollment_id');
        $classes = SchoolClass::query()->where('school_year_id', $year->id)->whereIn('school_id', $schools->pluck('id'))
            ->whereIn('id', $entries->pluck('school_class_id')->filter())->get(['id', 'school_id', 'school_year_id'])->keyBy('id');
        $census = SchoolClassCensus::query()->whereIn('school_class_id', $classes->keys())
            ->get(['school_class_id', 'inep_stage_code', 'class_type', 'created_at'])->keyBy('school_class_id');

        $changedEntries = $this->changedAfter($entries->pluck('id'), [StudentEnrollment::class], $dataReferenciaCenso, $now);
        $changedClasses = $this->changedAfter($classes->keys(), [SchoolClass::class, SchoolClassCensus::class], $dataReferenciaCenso, $now);
        $rows = [];
        foreach ($schools as $unit) {
            $counts = $this->emptyCounts();
            foreach ($entries->where('school_id', $unit->id) as $entry) {
                $class = $classes->get($entry->school_class_id);
                $classCensus = $census->get($entry->school_class_id);
                $allocation = $allocations->get($entry->id);
                $reason = match (true) {
                    $entry->started_at === null => 'inicio_ausente',
                    (int) $entry->conflicting_window === 1 || ($entry->status !== 'active' && $entry->ended_at === null) => 'vinculo_ambiguo',
                    $allocation !== null => $allocation->school_id === $entry->school_id && $allocation->school_class_id !== null ? null : 'serie_nao_comprovada',
                    isset($changedEntries[$entry->id]), isset($changedClasses[$entry->school_class_id]) => 'serie_nao_comprovada',
                    ($entry->created_at !== null && $entry->created_at->toDateString() > $date),
                    ($classCensus?->created_at !== null && $classCensus->created_at->toDateString() > $date) => 'serie_nao_comprovada',
                    $class === null || $class->school_id !== $entry->school_id => 'serie_nao_comprovada',
                    default => null,
                };
                if ($reason !== null) {
                    $counts['reasons'][$reason]++;
                    $counts['unclassified']++;
                } else {
                    // Com alocação comprovada não consultar os códigos atuais.
                    $stage = $allocation === null
                        ? $this->distorcao->etapa($class, $classCensus, $entry->inep_stage_code)
                        : $this->distorcao->etapa(new SchoolClass, new SchoolClassCensus([
                            'inep_stage_code' => $allocation->class_inep_stage_code, 'class_type' => $allocation->class_type,
                        ]), $allocation->inep_stage_code);
                    $classification = $this->distorcao->avaliar($entry, $year->start_date, $stage);
                    $counts['eligible'] += $classification['eligible'];
                    $counts['distorted'] += $classification['distorted'];
                    $counts['unclassified'] += $classification['unclassified'];
                    if ($classification['motivo'] !== null) {
                        $counts['reasons'][$classification['motivo']]++;
                    }
                }
                $counts['total']++;
            }
            $rows[] = ['school' => $unit, ...$counts];
            foreach (['total', 'eligible', 'distorted', 'unclassified'] as $key) {
                $total[$key] += $counts[$key];
            }
            foreach ($counts['reasons'] as $key => $count) {
                $total['reasons'][$key] += $count;
            }
        }

        return [...$total, 'reference' => $dataReferenciaCenso, 'available' => true, 'schools' => $rows];
    }

    private function emptyCounts(): array
    {
        return ['total' => 0, 'eligible' => 0, 'distorted' => 0, 'unclassified' => 0,
            'reasons' => array_fill_keys(array_keys(self::MOTIVOS), 0)];
    }

    private function changedAfter(Collection $ids, array $types, CarbonInterface $reference, CarbonInterface $now): array
    {
        if ($ids->isEmpty()) {
            return [];
        }

        // Somente IDs: não carregar os demais valores dos registros de auditoria.
        // Dia da referência incluído; mudanças nos dias seguintes até o instante da consulta.
        return AuditLog::query()->whereIn('auditable_type', $types)->whereIn('auditable_id', $ids)
            ->where('occurred_at', '>=', $reference->copy()->addDay()->format('Y-m-d H:i:s.u'))
            ->where('occurred_at', '<=', $now->format('Y-m-d H:i:s.u'))
            ->where(function ($query): void {
                $query->where(function ($entry): void {
                    $entry->where('auditable_type', StudentEnrollment::class)->where(function ($changes): void {
                        $changes->whereIn('action', ['created', 'enrollment.inep_stage.changed'])
                            ->orWhereRaw($this->changedFieldSql('school_class_id'))
                            ->orWhereRaw($this->changedFieldSql('inep_stage_code'));
                    });
                })->orWhere(function ($census): void {
                    // Eventos legados não guardavam código/tipo; toda edição
                    // posterior é potencialmente uma alteração de série.
                    $census->where('auditable_type', SchoolClass::class)
                        ->whereIn('action', ['class_census.created', 'class_census.updated']);
                })->orWhere(function ($census): void {
                    $census->where('auditable_type', SchoolClassCensus::class)->where(function ($changes): void {
                        $changes->where('action', 'class_census.created')
                            ->orWhereRaw($this->changedFieldSql('inep_stage_code'))
                            ->orWhereRaw($this->changedFieldSql('class_type'));
                    });
                });
            })
            ->distinct()->pluck('auditable_id')->mapWithKeys(fn ($id) => [$id => true])->all();
    }

    private function changedFieldSql(string $field): string
    {
        // Somente chaves fixas chamadas acima. Comparar valores, não mera
        // presença em um evento de consulta/registro de outro assunto.
        return "(jsonb_exists(CAST(\"before\" AS jsonb), '$field') AND jsonb_exists(CAST(\"after\" AS jsonb), '$field')
            AND \"before\"->>'$field' IS DISTINCT FROM \"after\"->>'$field')";
    }
}
