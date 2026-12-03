<?php

namespace App\Academics;

use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\DescriptiveAssessment;
use App\Models\Tenant\ExternalAssessment;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class AssessmentProvenance
{
    public static function hasOpinion(array $policy): bool
    {
        return in_array($policy['form'], ['opinion', 'numeric_opinion'], true);
    }

    public function descriptive(StudentEnrollment $enrollment, Collection $periods, array $policy, bool $sameLink = false): Collection
    {
        if (! self::hasOpinion($policy)) {
            return collect();
        }

        $query = DescriptiveAssessment::query()->whereIn('academic_period_id', $periods->pluck('id'));

        return ($sameLink ? app(EnrollmentAcademicPath::class)->scope($query, collect([$enrollment->id]))
            : $query->where('student_enrollment_id', $enrollment->id)->where('school_class_id', $enrollment->school_class_id))
            ->orderByDesc('revision')->get()->unique('academic_period_id')->keyBy('academic_period_id');
    }

    public function external(StudentEnrollment $enrollment, Collection $periods, bool $sameLink = false): Collection
    {
        $query = ExternalAssessment::query()->whereIn('academic_period_id', $periods->pluck('id'));
        $records = ($sameLink ? app(EnrollmentAcademicPath::class)->scope($query, collect([$enrollment->id]))
            : $query->where('student_enrollment_id', $enrollment->id)->where('school_class_id', $enrollment->school_class_id))
            ->with(['equivalences' => fn ($query) => $query->orderByDesc('revision')])->orderBy('created_at')->orderBy('id')->get();
        $components = CurricularComponent::query()->whereIn('id', $records->pluck('curricular_component_id'))->pluck('name', 'id');
        $periodMap = $periods->keyBy('id');
        foreach ($records as $record) {
            $record->setAttribute('component_name', $components->get($record->curricular_component_id, 'Componente curricular'));
            $period = $periodMap->get($record->academic_period_id);
            $record->setAttribute('period_label', $period === null ? 'Período de origem' : $period->number.'º '.$period->kind);
        }

        return $records;
    }

    /** Só percorre vínculos explícitos da movimentação, jamais outras matrículas da criança. */
    public function internal(StudentEnrollment $destination, SchoolYear $year, ReportCard $report, ?AcademicPeriod $through = null): Collection
    {
        $history = collect();
        $seen = [$destination->id];
        $current = $destination;
        while (true) {
            $link = DB::connection('tenant')->table('enrollment_transfer_links')->where('destination_enrollment_id', $current->id)->first();
            if ($link === null || in_array($link->source_enrollment_id, $seen, true)
                || ($through !== null && $link->transfer_date > $through->ends_on->toDateString())) {
                break;
            }
            $source = StudentEnrollment::query()->where('student_id', $destination->student_id)
                ->where('school_year_id', $year->id)->where('status', 'transferred')
                ->whereDate('ended_at', $link->transfer_date)->with(['school', 'schoolClass'])->find($link->source_enrollment_id);
            if ($source === null || $source->school_id === $current->school_id
                || $current->started_at?->toDateString() !== $link->transfer_date) {
                break;
            }
            $seen[] = $source->id;
            if ($source->school !== null && $source->schoolClass !== null
                && $source->schoolClass->school_id === $source->school_id && $source->schoolClass->school_year_id === $year->id) {
                $data = $report->build($source->school, $year, $source, false, $through);
                $history->push(['school' => $source->school->name, 'class' => $source->schoolClass->name,
                    'date' => $link->transfer_date, 'data' => $data]);
            }
            $current = $source;
        }

        return $history;
    }
}
