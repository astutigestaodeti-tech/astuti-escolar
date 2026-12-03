<?php

namespace App\Academics;

use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Support\Collection;

/** Contagens anuais por escola, sem carregar nomes ou cadastros individuais. */
final class AnnualSchoolCounts
{
    public function forSchools(Collection $schoolIds, ?SchoolYear $year): array
    {
        $empty = ['students' => 0, 'enrollments' => 0, 'classes' => 0, 'transport' => 0, 'without_route' => 0];
        $result = $schoolIds->mapWithKeys(fn (string $id): array => [$id => $empty])->all();
        if ($year === null || $schoolIds->isEmpty()) {
            return $result;
        }

        $enrollments = StudentEnrollment::query()->whereIn('school_id', $schoolIds)
            ->where('school_year_id', $year->id)->where('status', 'active')
            ->whereHas('student', fn ($query) => $query->whereNull('deleted_at'))
            ->selectRaw("school_id, count(*) as enrollments, count(distinct student_id) as students,
                count(distinct case when transport_status = 'active' then student_id end) as transport,
                count(distinct case when transport_status = 'active' and (transport_route is null or btrim(transport_route) = '') then student_id end) as without_route")
            ->groupBy('school_id')->get();
        $classes = SchoolClass::query()->whereIn('school_id', $schoolIds)
            ->where('school_year_id', $year->id)->where('status', 'active')
            ->selectRaw('school_id, count(*) as total')->groupBy('school_id')->pluck('total', 'school_id');

        foreach ($enrollments as $row) {
            foreach (['students', 'enrollments', 'transport', 'without_route'] as $key) {
                $result[$row->school_id][$key] = (int) $row->{$key};
            }
        }
        foreach ($classes as $schoolId => $count) {
            $result[$schoolId]['classes'] = (int) $count;
        }

        return $result;
    }
}
