<?php

namespace App\Attendance;

use App\Academics\AulasDoPeriodo;
use App\Academics\GradeAccess;
use App\Calendar\SchoolCalendar;
use App\Models\Platform\Municipality;
use App\Models\Platform\TeacherDevice;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

final class OfflineClassRoster
{
    /** Intervalo inclusivo, como no relatório mensal. Cancelamento não é matrícula histórica. */
    public function enrollmentsOn(SchoolClass $class, Carbon $date): Builder
    {
        $day = $date->toDateString();

        return StudentEnrollment::query()->where('school_id', $class->school_id)
            ->where('school_year_id', $class->school_year_id)
            ->where('school_class_id', $class->id)
            ->whereIn('status', ['active', 'transferred', 'left_network', 'abandoned', 'completed', 'deceased'])
            ->where(fn (Builder $query) => $query->whereNull('started_at')->orWhereDate('started_at', '<=', $day))
            ->where(fn (Builder $query) => $query->whereNull('ended_at')->orWhereDate('ended_at', '>=', $day))
            ->whereHas('student', fn (Builder $query) => $query->whereNull('students.deleted_at'));
    }

    /** DTO explícito: sem serializar modelos completos nem dados escolares adicionais. */
    public function snapshot(User $user, Municipality $municipality, School $school, SchoolClass $class, TeacherDevice $device): array
    {
        $timezone = config('app.timezone');
        $start = $device->created_at->copy()->setTimezone($timezone)->startOfDay();
        $end = $device->offline_valid_until->copy()->setTimezone($timezone)->subMicrosecond()->startOfDay();
        $year = $class->schoolYear;
        $days = [];

        if ($year->start_date !== null && $year->end_date !== null) {
            $start = $start->max($year->start_date);
            $end = $end->min($year->end_date);
            $period = new AcademicPeriod(['starts_on' => $start, 'ends_on' => $end]);
            $planned = app(AulasDoPeriodo::class)->datas($year, $period,
                app(SchoolCalendar::class)->entries($year->id, $school->id),
                SchoolClassCensus::query()->find($class->id));
            $versions = AttendanceSession::query()->where('school_class_id', $class->id)
                ->whereBetween('attendance_date', [$start->toDateString(), $end->toDateString()])
                ->get(['attendance_date', 'version'])->keyBy(fn (AttendanceSession $session): string => $session->attendance_date->toDateString());
            $periods = AcademicPeriod::query()->where('school_year_id', $year->id)
                ->whereNotNull('closed_at')->get(['starts_on', 'ends_on']);
            $yearClosed = ClassYearClosure::query()->findOrFail($class->id)->closed_at !== null;

            // Janela de até 168h: no máximo oito datas civis. Inclui somente as
            // datas cobertas pela atribuição vigente hoje e naquele dia.
            for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
                if (! app(GradeAccess::class)->isAssignedTeacher($user, $municipality, $school, $class, $date)) {
                    continue;
                }
                $day = $date->toDateString();
                $closed = $yearClosed || $periods->contains(fn (AcademicPeriod $period): bool => $date->betweenIncluded($period->starts_on, $period->ends_on));
                $students = $closed ? [] : $this->enrollmentsOn($class, $date)
                    ->with('student:id,full_name')->get(['student_id'])
                    ->map(fn (StudentEnrollment $link): array => ['id' => $link->student_id, 'name' => $link->student->full_name])
                    ->unique('id')->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
                $days[] = [
                    'date' => $day,
                    'school_day' => in_array($day, $planned, true),
                    'closed' => $closed,
                    'version' => $versions->get($day)?->version ?? 0,
                    'students' => $students,
                ];
            }
        }

        return [
            'school' => ['id' => $school->id, 'name' => $school->name],
            'class' => ['id' => $class->id, 'name' => $class->name],
            'timezone' => $timezone,
            'valid_until' => $device->offline_valid_until->toIso8601String(),
            'days' => $days,
        ];
    }
}
