<?php

namespace App\Http\Controllers;

use App\Academics\PedagogicalAccess;
use App\Attendance\AbsenceJustificationAccess;
use App\Attendance\AttendanceConferenceAccess;
use App\Attendance\DailyAttendancePath;
use App\Attendance\DailyAttendanceReconciliation;
use App\Auth\SchoolAccess;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

class AttendanceConferenceController extends Controller
{
    public function index(Request $request, string $municipio, string $escola, string $turma): Response
    {
        return $this->render($request, $escola, $turma);
    }

    public function school(Request $request, string $municipio, string $escola): Response
    {
        return $this->render($request, $escola, null);
    }

    public function network(Request $request, string $municipio): Response
    {
        return $this->render($request, null, null);
    }

    private function render(Request $request, ?string $schoolId, ?string $classId): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $actor = $request->user();
        $access = app(AttendanceConferenceAccess::class);
        $school = $schoolId === null ? null : School::query()->where('status', 'active')->findOrFail($schoolId);
        abort_if($school !== null && ! app(SchoolAccess::class)->maySeeSchool($actor, $municipality, $school->id)
            && ! app(PedagogicalAccess::class)->directs($actor, $municipality, $school), 403);
        $class = $classId === null ? null : SchoolClass::query()->where('school_id', $schoolId)->where('status', 'active')->with('schoolYear')->findOrFail($classId);
        abort_unless(match (true) {
            $class !== null => $access->classroom($actor, $municipality, $school, $class),
            $school !== null => $access->school($actor, $municipality, $school),
            default => $access->network($actor, $municipality),
        }, 403);
        $nominal = $class !== null && $access->nominal($actor, $municipality, $school, $class);
        $input = $request->validate(['ano' => ['nullable', 'uuid'], 'mes' => ['nullable', 'date_format:Y-m']]);
        $years = $class !== null ? collect([$class->schoolYear]) : SchoolYear::query()->orderByDesc('year')->get();
        $year = isset($input['ano']) ? $years->firstWhere('id', $input['ano']) : ($years->firstWhere('status', 'active') ?? $years->first());
        abort_if(isset($input['ano']) && $year === null, 404);
        $month = null;
        $reports = [];
        $rows = [];
        if ($year !== null && $year->start_date !== null && $year->end_date !== null) {
            $first = $year->start_date->copy()->startOfMonth();
            $last = $year->end_date->copy()->startOfMonth();
            $month = isset($input['mes']) ? Carbon::parse($input['mes'].'-01') : today()->startOfMonth()->max($first)->min($last);
            abort_unless($month->betweenIncluded($first, $last), 422);
            $schools = $school !== null ? collect([$school]) : School::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']);
            $classes = $class !== null ? collect([$class]) : SchoolClass::query()->whereIn('school_id', $schools->pluck('id'))
                ->where('school_year_id', $year->id)->where('status', 'active')->orderBy('name')->get();
            $reports = app(DailyAttendanceReconciliation::class)->forClasses($classes, $year, $month, $month->copy()->endOfMonth(), today(), $nominal);
            if ($school === null) {
                $groups = collect($reports)->groupBy('school_id');
                foreach ($schools as $unit) {
                    $rows[] = ['id' => $unit->id, 'name' => $unit->name, 'totals' => DailyAttendanceReconciliation::aggregate(($groups->get($unit->id) ?? collect())->all())];
                }
            } elseif ($class === null) {
                foreach ($reports as $report) {
                    $rows[] = ['id' => $report['class_id'], 'name' => $report['class_name'], 'totals' => $report['totals']];
                }
            }
        }
        $totals = DailyAttendanceReconciliation::aggregate($reports);
        $detail = $nominal ? ($reports[$classId] ?? null) : null;
        $canViewJustifications = $nominal && app(AbsenceJustificationAccess::class)->view($actor, $municipality, $school);
        if ($detail !== null && $year !== null) {
            $paths = app(DailyAttendancePath::class)->forConference($actor, $municipality, $school, $class, $year, collect(array_keys($detail['links'])));
            $students = $canViewJustifications ? StudentEnrollment::query()->whereIn('id', array_keys($detail['links']))->where('school_id', $school->id)->pluck('student_id', 'id') : collect();
            foreach ($detail['links'] as $id => &$link) {
                $link['student_id'] = $students->get($id);
                $link['annual_path'] = $paths[$id] ?? ['state' => 'pending', 'present' => null, 'marks' => null,
                    'origin_present' => null, 'origin_marks' => null, 'percentage' => null];
            }
            unset($link);
        }
        $canSchool = $school !== null && $access->school($actor, $municipality, $school);
        $params = ['municipio' => $municipality->slug];
        if ($school !== null) {
            $params['escola'] = $school->id;
        }
        if ($class !== null) {
            $params['turma'] = $class->id;
        }
        $indexRoute = match (true) {
            $class !== null => 'school.classes.attendance-conference.index',
            $school !== null => 'school.attendance-conference.index',
            default => 'attendance-conference.network',
        };

        return response()->view('classes.attendance-conference', compact('municipality', 'school', 'class', 'year', 'years', 'month', 'rows', 'totals', 'detail', 'params', 'indexRoute', 'canSchool', 'canViewJustifications'))
            ->header('Cache-Control', 'private, no-store');
    }
}
