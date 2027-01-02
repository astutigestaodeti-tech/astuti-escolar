<?php

namespace App\Academics;

use App\Attendance\DailyAttendancePath;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\ReportCardPublication;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class TranscriptAcademicSources
{
    public const BOUNDARY_WARNING_PREFIX = 'Frequência diária pendente na data ';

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
                'concepts', 'attendance_minimum', 'compatible', 'instruments', 'parallel_recovery', 'final_recovery', 'partial_recovery', 'recovery_rule', 'justified_absences',
            ])),
            'input_hash' => $record['input_hash'],
            'descriptive' => $descriptive,
            'external_assessments' => $external,
            'report_card_publications' => $references,
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /** Janelas inclusivas em todas as etapas. A cadeia é ordenada da origem ao destino. */
    /** A falta justificada entra como a política do ano manda (padrão: como falta). */
    public function frequency(Collection $entries, array $policy = []): array
    {
        $daily = [];
        $warnings = [];
        $pendingDays = [];
        // A consulta compartilhada também detecta a outra marca quando a
        // projeção está restrita aos vínculos de uma única escola.
        foreach ($entries->groupBy('school_year_id') as $yearEntries) {
            $year = $yearEntries->first()->schoolYear;
            $conflicts = app(DailyAttendancePath::class)->conflictedTransferMarks(
                $year, $yearEntries->pluck('id'), $year->start_date, $year->end_date->copy()->min(today()),
            );
            $byId = $yearEntries->keyBy('id');
            $byDay = collect(array_keys($conflicts))->groupBy(fn (string $key): string => explode('|', $key, 2)[1]);
            foreach ($byDay as $day => $keys) {
                // A consulta comprova o conflito nas janelas persistidas.
                // Respeitar também as janelas da projeção recebida; se um
                // dos vínculos fornecidos foi recortado, a marca única vale.
                // Em recorte de uma escola, o outro lado não precisa ser fornecido.
                if ($keys->every(function (string $key) use ($byId, $day): bool {
                    [$id] = explode('|', $key, 2);
                    $entry = $byId->get($id);

                    return ($entry->started_at === null || $entry->started_at->toDateString() <= $day)
                        && ($entry->ended_at === null || $entry->ended_at->toDateString() >= $day);
                })) {
                    $pendingDays[$day] = true;
                }
            }
        }
        ksort($pendingDays);
        foreach (array_keys($pendingDays) as $day) {
            $warnings[] = self::BOUNDARY_WARNING_PREFIX.Carbon::parse($day)->format('d/m/Y').': dupla chamada na transferência. A escola precisa corrigir a chamada.';
        }
        foreach ($entries as $entry) {
            $from = max($entry->schoolYear->start_date->toDateString(), $entry->started_at?->toDateString() ?? $entry->schoolYear->start_date->toDateString());
            $to = min($entry->schoolYear->end_date->toDateString(), $entry->ended_at?->toDateString() ?? $entry->schoolYear->end_date->toDateString(), today()->toDateString());
            $marks = DB::connection('tenant')->table('attendance_marks as mark')
                ->join('attendance_sessions as session', 'session.id', '=', 'mark.attendance_session_id')
                ->where('session.school_class_id', $entry->school_class_id)->where('mark.student_id', $entry->student_id)
                ->whereBetween('session.attendance_date', [$from, $to])
                ->select('session.attendance_date', 'mark.status')->get();

            if ($marks->isEmpty()) {
                $warnings[] = 'Frequência diária não informada no período do vínculo: '.$entry->school->name.'.';
            }
            foreach ($marks as $mark) {
                // A fronteira dupla comprovada não contribui para nenhum
                // lado. A marca única continua na sua janela original.
                if (! isset($pendingDays[$mark->attendance_date])) {
                    $daily[$mark->attendance_date] = $mark->status;
                }
            }
        }
        $total = count($daily);
        $present = count(array_filter($daily, fn (string $status): bool => $status === 'present'));
        $justified = count(array_filter($daily, fn (string $status): bool => $status === 'justified'));

        return [
            'source' => 'chamada_diaria',
            'frequency' => $warnings === [] ? AssessmentCalculation::attendance((object) ['total' => $total, 'present' => $present, 'justified' => $justified], $policy) : null,
            'recorded_days' => $total, 'present_days' => $present, 'justified_days' => $justified,
            'warnings' => array_values(array_unique($warnings)),
        ];
    }
}
