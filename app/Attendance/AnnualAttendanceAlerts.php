<?php

namespace App\Attendance;

use App\Academics\AssessmentCalculation;
use App\Academics\AssessmentStage;
use App\Academics\AulasDoPeriodo;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\SchoolCalendarDay;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class AnnualAttendanceAlerts
{
    public function __construct(private readonly DailyAttendancePath $path) {}

    public function summarize(SchoolYear $year, Collection $targets, Carbon $day, Collection $versions): array
    {
        if ($targets->isEmpty() || $year->start_date === null || $year->end_date === null) {
            return [];
        }
        $source = $this->path->evidence($year, $targets->pluck('student_id')->unique(), $year->start_date, $year->end_date);
        $chains = $this->path->alertChains($targets, $source, $year);
        $entries = $source['entries']->flatten(1)->keyBy('id');
        $censuses = SchoolClassCensus::query()->whereIn('school_class_id', $entries->pluck('school_class_id')->unique())->get()->keyBy('school_class_id');
        $calendar = SchoolCalendarDay::query()->where('school_year_id', $year->id)
            ->where(fn ($q) => $q->whereNull('school_id')->orWhereIn('school_id', $entries->pluck('school_id')->unique()))
            ->get(['school_id', 'date', 'kind'])->groupBy(fn ($row) => $row->school_id ?? 'network');
        $period = new AcademicPeriod(['starts_on' => $year->start_date, 'ends_on' => $year->end_date]);
        $planned = [];
        foreach ($entries->unique('school_class_id') as $entry) {
            $planned[$entry->school_class_id] = app(AulasDoPeriodo::class)->datas($year, $period,
                ($calendar->get('network') ?? collect())->concat($calendar->get($entry->school_id) ?? collect()), $censuses->get($entry->school_class_id));
        }
        $policies = app(AssessmentCalculation::class)->policies($year->id);
        $cutoff = min($day->toDateString(), $year->end_date->toDateString(), today()->toDateString());
        $results = [];
        foreach ($targets as $target) {
            $local = $entries->get($target->id);
            if ($local === null) {
                continue;
            }
            $code = AssessmentStage::enrollmentCode($censuses->get($local->school_class_id)?->inep_stage_code, $local);
            $modality = AttendanceAlertPolicy::modality($code);
            $group = AssessmentStage::group($code);
            $settings = $versions->get($modality);
            $assessment = app(AssessmentCalculation::class)->forGroup($policies, $group);
            $minimum = match ($modality) {
                'fundamental' => max(75.0, (float) $assessment['attendance_minimum']),
                'pre_school' => 60.0,
                'eja' => $settings['eja_minimum'] !== null ? max((float) $settings['eja_minimum'], $policies->has('eja') ? (float) $assessment['attendance_minimum'] : 0.0)
                    : ($policies->has('eja') ? (float) $assessment['attendance_minimum'] : null),
                default => null,
            };
            $chain = $chains[$target->id] ?? null;
            $pending = $chain === null;
            $chain ??= collect([$local]);
            $dates = [];
            $recorded = [];
            $sessions = $source['marks']->get($target->student_id, collect());
            foreach ($chain as $entry) {
                if (! $this->path->validWindow($entry) || $source['changed']->contains($entry->id)) {
                    $pending = true;

                    continue;
                }
                $entryCode = AssessmentStage::enrollmentCode($censuses->get($entry->school_class_id)?->inep_stage_code, $entry);
                if (AttendanceAlertPolicy::modality($entryCode) !== $modality) {
                    $pending = true;
                }
                $start = $entry->started_at->toDateString();
                $end = $entry->ended_at?->toDateString() ?? $year->end_date->toDateString();
                $days = array_fill_keys(array_filter($planned[$entry->school_class_id] ?? [],
                    fn (string $date): bool => $date >= $start && $date <= $end), true);
                $dates += $days;
                foreach ($sessions as $mark) {
                    if ($mark->day > $cutoff || ! isset($days[$mark->day]) || ! $this->path->belongs($entry, $mark)) {
                        continue;
                    }
                    if (array_key_exists($mark->day, $recorded)) {
                        // Fronteira de transferência ambígua: não escolher nem somar duas marcas.
                        $pending = true;
                        $recorded[$mark->day] = null;

                        continue;
                    }
                    if (in_array($mark->status, ['present', 'absent', 'justified'], true)) {
                        $recorded[$mark->day] = $mark->status;
                    }
                }
            }
            if ($sessions->contains(fn ($mark): bool => ! $chain->contains('school_class_id', $mark->school_class_id))) {
                $pending = true;
            }
            $count = array_count_values(array_filter($recorded));
            $expected = count(array_filter(array_keys($dates), fn (string $date): bool => $date <= $cutoff));
            $remaining = count(array_filter(array_keys($dates), fn (string $date): bool => $date > $cutoff));
            // Se a origem não é provada, o calendário anual inteiro do destino
            // é apenas a referência conservadora; jamais diminuir o limite pelo ingresso tardio.
            $annualDays = $pending ? count($planned[$local->school_class_id] ?? []) : count($dates);
            $totals = AttendanceAlertLayers::calculate([
                'present' => $count['present'] ?? 0, 'absent' => $count['absent'] ?? 0, 'justified' => $count['justified'] ?? 0,
                'expected' => $expected, 'remaining' => $remaining, 'planned' => $annualDays,
            ], $minimum, $settings['legal_percentage'], $pending, $group === 'infant');
            if ($modality === 'nursery' && ! $pending && $annualDays > 0) {
                $totals['pending'] = false;
            }
            $results[$target->id] = [...$totals, 'modality' => $modality, 'policy_version' => $settings['version'], 'settings' => $settings];
        }

        return $results;
    }
}
