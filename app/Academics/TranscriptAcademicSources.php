<?php

namespace App\Academics;

use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\ReportCardPublication;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class TranscriptAcademicSources
{
    public function __construct(private readonly CurriculumMatrices $matrices, private readonly AssessmentProvenance $provenance) {}

    /** Reutiliza médias anuais do fechamento; não recalcula o boletim. */
    public function segment(StudentEnrollment $entry, array $record, Collection $periods, int $code): array
    {
        $policy = $record['policy'];
        $matrix = $this->matrices->current($entry->school_year_id, $code);
        $components = $matrix?->components ?? [];
        $warnings = [];
        if ($matrix === null) {
            $warnings[] = 'Matriz curricular anual não informada para a etapa Inep '.$code.'.';
        }
        $external = $this->provenance->external($entry, $periods)->map(function ($source) use ($policy, &$warnings): array {
            $decision = $source->equivalences->first();
            if ($decision === null || $decision->assessment_policy_id !== $policy['id']) {
                $warnings[] = 'Equivalência de avaliação externa pendente ou incompatível com a política da etapa.';
            }

            return [
                'component_id' => $source->curricular_component_id,
                'component' => $source->component_name,
                'period' => $source->period_label,
                'source_school' => $source->source_school,
                'source_document' => $source->source_document,
                'grade' => $source->source_grade,
                'scale' => $source->source_scale,
                'equivalence' => $decision?->equivalent_grade,
                'equivalence_decided' => $decision !== null && $decision->assessment_policy_id === $policy['id'],
            ];
        })->values()->all();
        $descriptive = AssessmentProvenance::hasOpinion($policy);
        $matrixIds = array_column($components, 'component_id');
        $unmapped = array_keys(array_filter($record['averages'], fn ($grade): bool => $grade !== null));
        foreach (CurricularComponent::query()->whereIn('id', array_diff($unmapped, $matrixIds))->get() as $component) {
            $components[] = ['component_id' => $component->id, 'name' => $component->name, 'hours' => null];
            if ($matrix !== null) {
                $warnings[] = 'Componente com nota fora da matriz: '.$component->name.'.';
            }
        }
        $grades = [];
        $details = [];
        foreach ($components as $component) {
            $id = $component['component_id'];
            $mean = $record['averages'][$id] ?? null;
            $value = AssessmentCalculation::numeric($policy) && $mean !== null
                ? AssessmentCalculation::display($mean, $policy, true) : null;
            if ($value !== null) {
                $grades[$component['name']] = $value;
            }
            $calculated = $record['component_results'][$id] ?? [];
            $details[] = [
                ...$component, 'grade' => $value,
                'form' => $policy['form'],
                'annual_original' => $calculated['annualOriginal'] ?? null,
                'annual_recovery' => $calculated['annualRecovery'] ?? null,
                'periods' => $calculated['details'] ?? [],
            ];
        }
        if ($descriptive) {
            $grades['Avaliação'] = 'Avaliação descritiva';
            if ($this->provenance->descriptive($entry, $periods, $policy)->isEmpty()) {
                $warnings[] = 'Avaliação descritiva não registrada.';
            }
        }
        if ($policy['form'] === 'concept') {
            // A fonte atual não armazena conceitos internos consolidados.
            // Equivalência externa permanece texto e nunca vira média numérica.
            $warnings[] = 'Conceitos internos anuais sem fonte de registro consolidada.';
        }
        if (AssessmentCalculation::numeric($policy)) {
            foreach ($details as $component) {
                if ($component['grade'] === null) {
                    $warnings[] = 'Nota não informada no componente '.$component['name'].'.';
                }
            }
        }
        $references = ReportCardPublication::query()->where('school_class_id', $entry->school_class_id)
            ->whereNotNull('sealed_at')->whereIn('academic_period_id', $periods->pluck('id'))
            ->orderByDesc('version')->get()->unique('academic_period_id')
            ->filter(fn (ReportCardPublication $publication): bool => $publication->snapshots()->where('student_enrollment_id', $entry->id)->exists())
            ->map(fn (ReportCardPublication $publication): array => [
                'publication_id' => $publication->id,
                'academic_period_id' => $publication->academic_period_id,
                'version' => $publication->version,
            ])->values()->all();

        return [
            'grades' => $grades,
            'components' => $details,
            'matrix' => $matrix === null ? null : $this->matrices->capture($matrix),
            'policy' => array_intersect_key($policy, array_flip([
                'id', 'version', 'form', 'maximum', 'decimals', 'minimum', 'formula', 'weights', 'rounding',
                'concepts', 'attendance_minimum', 'compatible', 'instruments', 'parallel_recovery', 'final_recovery', 'recovery_rule',
            ])),
            'input_hash' => $record['input_hash'],
            'descriptive' => $descriptive,
            'external_assessments' => $external,
            'report_card_publications' => $references,
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /** Janelas inclusivas; se ambas as escolas registraram o mesmo dia, prevalece o destino. */
    public function frequency(Collection $entries, array $segments): array
    {
        $daily = [];
        $perComponent = [];
        $warnings = [];
        $sources = [];
        foreach ($entries->values() as $index => $entry) {
            $code = $segments[$index]['inep_stage_code'];
            [$from, $to] = TranscriptAttendanceWindow::forEnrollment($entry);
            if (in_array($code, [14, 15, 16, 17, 18, 69], true)) {
                $sources[] = 'chamada_diaria';
                $marks = DB::connection('tenant')->table('attendance_marks as mark')
                    ->join('attendance_sessions as session', 'session.id', '=', 'mark.attendance_session_id')
                    ->where('session.school_class_id', $entry->school_class_id)->where('mark.student_id', $entry->student_id)
                    ->whereBetween('session.attendance_date', [$from, $to])
                    ->select('session.attendance_date', 'mark.status')->get();
                if ($marks->isEmpty()) {
                    $warnings[] = 'Frequência diária não informada em um segmento.';
                }
                foreach ($marks as $mark) {
                    $daily[$mark->attendance_date] = $mark->status;
                }
            } elseif (TranscriptAttendanceWindow::byComponent($code)) {
                $sources[] = 'faltas_por_componente';
                $periods = AcademicPeriod::query()->where('school_year_id', $entry->school_year_id)
                    ->where('starts_on', '<=', $to)->where('ends_on', '>=', $from)->orderBy('number')->get();
                $grades = GradeEntry::query()->where('student_enrollment_id', $entry->id)
                    ->where('school_class_id', $entry->school_class_id)->whereIn('academic_period_id', $periods->pluck('id'))->get();
                foreach ($segments[$index]['components'] as $component) {
                    $recorded = $grades->where('curricular_component_id', $component['component_id'])->keyBy('academic_period_id');
                    $lessons = 0;
                    $absences = 0;
                    $complete = true;
                    $windows = [];
                    foreach ($periods as $period) {
                        $window = TranscriptAttendanceWindow::forPeriod($entry, $period);
                        if ($window === null) {
                            continue;
                        }
                        $grade = $recorded->get($period->id);
                        $valid = $grade !== null && $grade->attendance_lessons !== null && $grade->absences !== null
                            && $grade->attendance_from?->toDateString() === $window[0]
                            && $grade->attendance_to?->toDateString() === $window[1];
                        if (! $valid) {
                            $complete = false;
                        } else {
                            $lessons += $grade->attendance_lessons;
                            $absences += $grade->absences;
                        }
                        $windows[] = ['period' => $period->number, 'from' => $window[0], 'to' => $window[1],
                            'lessons' => $valid ? $grade->attendance_lessons : null, 'absences' => $grade?->absences];
                    }
                    $complete = $complete && $windows !== [];
                    if (! $complete) {
                        $warnings[] = 'Frequência por componente sem aulas ou faltas comprovadas na janela do vínculo: '.$component['name'].'.';
                    }
                    $perComponent[] = [
                        'component_id' => $component['component_id'],
                        'school' => $entry->school->name, 'component' => $component['name'],
                        'absences' => $complete ? $absences : null,
                        'lessons' => $complete ? $lessons : null,
                        'percentage' => $complete && $lessons > 0 ? round(100 * ($lessons - $absences) / $lessons, 1) : null,
                        'windows' => $windows,
                    ];
                }
            } else {
                $warnings[] = 'Fonte de frequência não definida para a etapa Inep.';
            }
        }
        $sources = array_values(array_unique($sources));
        if (count($sources) > 1) {
            $warnings[] = 'Fontes de frequência distintas no ano; não somar chamada diária e faltas por componente.';
        }
        $totals = [];
        foreach (collect($perComponent)->groupBy('component_id') as $items) {
            $complete = $items->every(fn (array $item): bool => $item['lessons'] !== null && $item['absences'] !== null);
            $lessons = $complete ? $items->sum('lessons') : null;
            $absences = $complete ? $items->sum('absences') : null;
            $percentage = $complete && $lessons > 0 ? round(100 * ($lessons - $absences) / $lessons, 1) : null;
            if ($percentage === null) {
                $warnings[] = 'Percentual anual por componente não informado: '.$items->first()['component'].'.';
            }
            $totals[] = ['component' => $items->first()['component'], 'lessons' => $lessons, 'absences' => $absences, 'percentage' => $percentage];
        }
        $total = count($daily);
        $present = count(array_filter($daily, fn (string $status): bool => $status === 'present'));

        return [
            'source' => count($sources) === 1 ? $sources[0] : null,
            'frequency' => $sources === ['chamada_diaria'] && $total > 0 ? round(100 * $present / $total, 1) : null,
            'recorded_days' => $total, 'present_days' => $present,
            'components' => $perComponent, 'component_totals' => $totals, 'warnings' => array_values(array_unique($warnings)),
        ];
    }
}
