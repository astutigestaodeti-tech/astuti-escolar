<?php

namespace App\Academics;

use App\Models\Platform\Municipality;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\School;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use Illuminate\Support\Collection;

final class ReportCardContent
{
    /** Somente dados necessários à impressão. Sem modelos serializados, IDs de usuários ou conselho reservado. */
    public function capture(School $school, StudentEnrollment $entry, AcademicPeriod $period, ReportCard $report, ?User $actor = null, ?Municipality $municipality = null): array
    {
        $data = $report->build($school, $entry->schoolYear, $entry, true, $period);
        $body = $this->body($data);
        if ($actor !== null && $municipality !== null) {
            $frequency = app(ComponentAttendance::class)->forDocument($actor, $municipality, $school, $entry, $data['periods'],
                $data['rows']->mapWithKeys(fn (array $row): array => [$row['component']->id => $row['component']->name])->all());
            if ($frequency !== null) {
                $body['component_frequency'] = $frequency;
                foreach ($body['rows'] as $index => &$row) {
                    $row['component_frequency'] = $frequency[$data['rows'][$index]['component']->id] ?? null;
                }
                unset($row);
            }
        }
        $origins = [];
        foreach ($data['internalTransfers'] as $origin) {
            $origins[] = ['school' => $origin['school'], 'class' => $origin['class'], 'date' => $origin['date'],
                'data' => $this->body($origin['data'], false)];
        }

        return [
            'student' => $entry->student->full_name, 'school' => $school->name,
            'class' => $entry->schoolClass->name, 'year' => (int) $entry->schoolYear->year,
            'through' => $period->number.'º '.$period->kind,
            ...$body, 'origins' => $origins,
        ];
    }

    private function body(array $data, bool $opinions = true): array
    {
        $policy = $data['policy'];
        $numeric = AssessmentCalculation::numeric($policy);
        $periods = $data['periods']->map(fn (AcademicPeriod $period): array => [
            'label' => $period->number.'º '.$period->kind, 'closed' => $period->closed_at !== null,
        ])->values()->all();
        $rows = [];
        if ($numeric) {
            foreach ($data['rows'] as $row) {
                $marks = [];
                foreach ($data['periods'] as $period) {
                    $detail = $row['calculation']['details'][$period->number];
                    $marks[] = AssessmentCalculation::display($row['marks'][$period->id], $policy,
                        $detail['instrumentMean'] !== null || $detail['recovery'] !== null);
                }
                $rows[] = ['component' => $row['component']->name, 'marks' => $marks,
                    'mean' => AssessmentCalculation::display($row['mean'], $policy, true),
                    'status' => $row['status'], 'recovery' => $row['calculation']['annualRecovery'] !== null];
            }
        }
        $descriptive = [];
        if ($opinions && AssessmentProvenance::hasOpinion($policy)) {
            foreach ($data['periods'] as $period) {
                $record = $data['descriptive']->get($period->id);
                $descriptive[] = ['period' => $period->number.'º '.$period->kind, 'text' => $record?->opinion,
                    'reviewed' => $record?->reviewed_at !== null, 'date' => $record?->created_at?->format('d/m/Y')];
            }
        }

        return [
            'numeric' => $numeric, 'policy_version' => $policy['version'], 'maximum' => $policy['maximum'],
            'minimum' => AssessmentCalculation::display($data['minimum'], $policy, true),
            'formula' => $policy['formula'], 'periods' => $periods, 'rows' => $rows, 'opinions' => $descriptive,
            'external' => $this->external($data['externalTransfers']),
            'frequency' => $data['frequency'], 'present' => $data['present'], 'sessions' => $data['sessions'],
            'justified' => $data['justified'], 'justified_absences' => $data['policy']['justified_absences'] ?? 'absence',
        ];
    }

    private function external(Collection $records): array
    {
        return $records->map(function ($record): array {
            $decision = $record->equivalences->first();

            return [
                'component' => $record->component_name, 'period' => $record->period_label,
                'school' => $record->source_school, 'document' => $record->source_document,
                'grade' => $record->source_grade, 'scale' => $record->source_scale,
                'decided' => $decision !== null, 'equivalence' => $decision?->equivalent_grade,
            ];
        })->values()->all();
    }
}
