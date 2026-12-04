<?php

namespace App\Academics;

use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\ClassCouncil;
use App\Models\Tenant\ClassCouncilStudent;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\LiteracyAssessment;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Database\Eloquent\Builder;

final class CouncilRoster
{
    public function enrollments(SchoolClass $class, AcademicPeriod $period): Builder
    {
        return StudentEnrollment::query()->where('school_class_id', $class->id)
            ->where('school_year_id', $class->school_year_id)->where('school_id', $class->school_id)
            ->whereHas('student', fn ($q) => $q->whereNull('deleted_at'))
            ->where(fn ($q) => $q->whereNull('started_at')->orWhere('started_at', '<=', $period->ends_on->toDateString()))
            ->where(fn ($q) => $q->where('status', 'active')->orWhere('ended_at', '>=', $period->starts_on->toDateString()));
    }

    /** A ata não precisa de notas, frequência nem dados cadastrais sensíveis. */
    public function minutesRows(SchoolClass $class, AcademicPeriod $period, ?ClassCouncil $council, bool $director): array
    {
        $enrollments = $this->enrollments($class, $period)->with('student:id,full_name')
            ->get(['id', 'student_id'])->sortBy('student.full_name')->values();
        $columns = ['student_enrollment_id', 'opinion', 'referral'];
        if ($director) {
            $columns[] = 'observation';
        }
        $records = $council === null ? collect() : ClassCouncilStudent::query()->where('class_council_id', $council->id)
            ->whereIn('student_enrollment_id', $enrollments->pluck('id'))->get($columns)->keyBy('student_enrollment_id');

        return $enrollments->map(function (StudentEnrollment $enrollment) use ($records, $director): array {
            $record = $records->get($enrollment->id);

            return [
                'name' => $enrollment->student?->full_name,
                'opinion' => $record?->opinion,
                'referral' => ClassCouncilStudent::REFERRALS[$record?->referral] ?? null,
                ...($director ? ['observation' => $record?->observation] : []),
            ];
        })->all();
    }

    public function forPeriod(SchoolClass $class, AcademicPeriod $period, ?ClassCouncil $council): array
    {
        $enrollments = $this->enrollments($class, $period)->with('student:id,full_name')->get()->sortBy('student.full_name')->values();
        $ids = $enrollments->pluck('id');
        $entries = GradeEntry::query()->where('school_class_id', $class->id)->where('academic_period_id', $period->id)
            ->whereIn('student_enrollment_id', $ids)->get();
        $calculation = app(AssessmentCalculation::class);
        $supplemental = $calculation->supplemental($class->id, $ids, collect([$period]));
        $used = $entries->pluck('curricular_component_id')->merge($supplemental['attempts']->flatten(1)->pluck('curricular_component_id'));
        $components = CurricularComponent::query()->where(fn ($q) => $q->where('active', true)->orWhereIn('id', $used))
            ->orderBy('display_order')->orderBy('name')->get()->keyBy('id');
        $grades = $entries->groupBy('student_enrollment_id');
        $sessions = AttendanceSession::query()->where('school_class_id', $class->id)
            ->whereBetween('attendance_date', [$period->starts_on->toDateString(), $period->ends_on->toDateString()])
            ->where('attendance_date', '<=', today()->toDateString())->get(['id', 'attendance_date'])->keyBy('id');
        $marks = AttendanceMark::query()->whereIn('attendance_session_id', $sessions->keys())
            ->whereIn('student_id', $enrollments->pluck('student_id'))->whereIn('status', ['absent', 'justified'])
            ->get(['attendance_session_id', 'student_id'])->groupBy('student_id');
        $literacy = $period->kind !== 'bimestre' ? collect() : LiteracyAssessment::query()->where('school_class_id', $class->id)
            ->where('term', $period->number)->whereIn('student_enrollment_id', $ids)->get()->keyBy('student_enrollment_id');
        $records = $council === null ? collect() : ClassCouncilStudent::query()->where('class_council_id', $council->id)->get()->keyBy('student_enrollment_id');

        $policies = $calculation->policies($class->school_year_id);
        $classCode = AssessmentStage::classCode($class);

        return $enrollments->map(function (StudentEnrollment $e) use ($grades, $components, $marks, $sessions, $literacy, $records, $calculation, $policies, $classCode, $period, $supplemental): array {
            $absences = $marks->get($e->student_id, collect())->filter(function ($mark) use ($sessions, $e): bool {
                $date = $sessions[$mark->attendance_session_id]->attendance_date;

                return ($e->started_at === null || $date->gte($e->started_at))
                    && ($e->ended_at === null || $date->lte($e->ended_at));
            })->count();

            $policy = $calculation->forEnrollment($policies, $classCode, $e);
            $entries = $grades->get($e->id, collect())->keyBy('curricular_component_id');
            $periodGrades = [];
            $attempts = $supplemental['attempts']->get($e->id, collect());
            foreach ($components as $componentId => $component) {
                $entry = $entries->get($componentId);
                $computed = $calculation->componentResult($entry === null ? collect() : collect([$entry]), collect([$period]), $policy,
                    $supplemental['instruments']->where('curricular_component_id', $componentId),
                    $attempts->where('curricular_component_id', $componentId), false);
                $mark = $computed['marks'][$period->number];
                $periodGrades[$componentId] = $mark === null ? null : ($policy['compatible'] ? $entry?->grade
                    : AssessmentCalculation::display($mark, $policy, $computed['details'][$period->number]['instrumentMean'] !== null || $computed['details'][$period->number]['recovery'] !== null));
            }

            return ['enrollment' => $e, 'grades' => $entries, 'periodGrades' => $periodGrades, 'policy' => $policy,
                'components' => $components, 'absences' => $absences, 'literacy' => $literacy->get($e->id), 'record' => $records->get($e->id)];
        })->all();
    }
}
