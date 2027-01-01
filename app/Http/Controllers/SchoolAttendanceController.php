<?php

namespace App\Http\Controllers;

use App\Academics\DiaryCalendar;
use App\Academics\GradeAccess;
use App\Academics\LessonAccess;
use App\Academics\LessonConfirmations;
use App\Academics\LessonDiary;
use App\Academics\PedagogicalAccess;
use App\Attendance\AttendanceRecorder;
use App\Auth\SchoolAccess;
use App\Calendar\SchoolCalendar;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\LessonConfirmation;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentHealthAlert;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class SchoolAttendanceController extends Controller
{
    public function index(Request $request, string $municipio, string $escola, string $turma): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $contentOnly = ! app(SchoolAccess::class)->maySeeSchool($request->user(), $municipality, $escola)
            && app(PedagogicalAccess::class)->directsSchool($request->user(), $municipality, $escola);
        if ($contentOnly) {
            $school = School::query()->where('status', 'active')->findOrFail($escola);
            $class = SchoolClass::query()->where('school_id', $school->id)->where('status', 'active')->with('schoolYear')->findOrFail($turma);
        } else {
            [$municipality, $school, $class] = app(AttendanceRecorder::class)->schoolClass($request, $escola, $turma);
        }
        $validated = $request->validate(['data' => ['nullable', 'date_format:Y-m-d']], [
            'data.date_format' => 'Informe uma data válida no formato dia, mês e ano.',
        ]);
        $date = Carbon::parse($validated['data'] ?? today()->toDateString())->startOfDay();
        app(AttendanceRecorder::class)->assertNotFuture($date);

        $enrollments = $contentOnly ? collect() : app(AttendanceRecorder::class)->activeEnrollments($school, $class)
            ->with('student')
            ->get()
            ->sortBy(fn (StudentEnrollment $enrollment): string => Str::lower(Str::ascii((string) $enrollment->student?->full_name)).'|'.$enrollment->id)
            ->values();
        $students = $enrollments->pluck('student')->filter()->unique('id')->values();

        $session = $contentOnly ? null : AttendanceSession::query()
            ->where('school_class_id', $class->id)
            ->whereDate('attendance_date', $date->toDateString())
            ->with('marks')
            ->first();
        $canViewAttendanceObservation = Gate::allows('manageHealth', [$school, $municipality]);
        $marks = $session !== null ? $session->marks->keyBy('student_id') : collect();
        $historical = $date->lt(today());
        $lessonPermissions = app(LessonAccess::class)->forClass($request->user(), $municipality, $school, $class, $date);
        $canManage = $lessonPermissions['director'];
        $calendar = app(DiaryCalendar::class)->state($class, $date);
        $periodClosed = $calendar['periodClosed'];
        $lessonClosed = $calendar['yearClosed'];
        $lessonDateAllowed = $calendar['dateAllowed'];
        $attendanceLate = $calendar['attendanceLate'];
        $canWriteDay = app(DiaryCalendar::class)->allowsWrite([...$calendar, 'late' => $attendanceLate], $lessonPermissions);
        $canSubmit = $canWriteDay && (! $historical || ($canManage && $session !== null));
        $plannedYear = $class->schoolYear?->status === 'planned';
        $attendanceNeedsReason = $historical || $periodClosed || $attendanceLate;
        $calendarNotice = app(SchoolCalendar::class)->nonSchoolNotice($class->school_year_id, $school->id, $date);
        $present = $marks->where('status', 'present')->count();
        $justified = $marks->where('status', 'justified')->count();
        $absent = $marks->where('status', 'absent')->count() + $justified;

        // Só alertas graves de saúde, em uma consulta, para o professor saber o que fazer.
        $healthAlerts = $contentOnly ? collect() : StudentHealthAlert::query()->whereIn('student_id', $students->pluck('id'))
            ->where('severity', 'critical')->orderBy('created_at')->get()->groupBy('student_id');

        $lessonRecords = collect();
        $lessonComponents = collect();
        $lessonPolivalent = $lessonCanEdit = false;
        $lessonComponent = $lessonSelected = $lessonConfirmation = $lessonPlanned = null;
        $lessonRequiresConfirmation = false;
        $lessonAssignments = collect();
        if ($lessonPermissions['view']) {
            $diary = app(LessonDiary::class);
            $lessonRecords = $diary->day($class, $date);
            $confirmedComponents = LessonConfirmation::query()->where('school_class_id', $class->id)->whereDate('lesson_date', $date->toDateString())->distinct()->pluck('curricular_component_id');
            $lessonComponents = CurricularComponent::query()
                ->where(fn ($q) => $q->where('active', true)->orWhereIn('id', $lessonRecords->pluck('curricular_component_id')->filter()->merge($confirmedComponents)->unique()))
                ->orderBy('display_order')->orderBy('name')->get();
            $lessonPolivalent = $diary->polivalent($class) || $lessonRecords->contains(fn ($r) => $r->curricular_component_id === null);
            $requested = $request->query('componente_aula');
            if (is_string($requested) && $lessonComponents->contains('id', $requested)) {
                $lessonComponent = $requested;
            } elseif (! $lessonPolivalent) {
                $lessonComponent = $lessonComponents->first()?->id;
            }
            $lessonSelected = $lessonRecords->first(fn ($r) => $r->curricular_component_id === $lessonComponent);
            $canWriteContent = app(DiaryCalendar::class)->allowsWrite([...$calendar, 'late' => $calendar['contentLate']], $lessonPermissions);
            $lessonCanEdit = $canWriteContent && ($lessonPolivalent || $lessonComponent !== null);
            $confirmations = app(LessonConfirmations::class);
            $lessonRequiresConfirmation = $confirmations->applies($class, $lessonComponent);
            if ($lessonRequiresConfirmation) {
                $lessonConfirmation = $confirmations->current($class, $date, $lessonComponent);
                $lessonPlanned = $lessonDateAllowed ? $confirmations->planned($class, $date, $lessonComponent) : null;
                $lessonAssignments = $lessonPermissions['director'] ? $confirmations->assignments($class, $date, $lessonComponent) : collect();
                $lessonCanEdit = $lessonCanEdit && ! app(GradeAccess::class)->isMunicipalManager($request->user(), $municipality)
                    && ($lessonPermissions['director'] || $confirmations->actorAssignment($class, $date, $lessonComponent, $request->user()) !== null);
            }
        }

        return response()->view('classes.attendance', compact(
            'municipality', 'school', 'class', 'date', 'students',
            'session', 'marks', 'historical', 'canManage', 'canSubmit', 'plannedYear',
            'present', 'absent', 'justified', 'healthAlerts', 'calendarNotice',
            'lessonPermissions', 'lessonRecords', 'lessonComponents', 'lessonPolivalent', 'lessonComponent',
            'lessonSelected', 'lessonClosed', 'lessonDateAllowed', 'lessonCanEdit', 'periodClosed', 'attendanceLate', 'attendanceNeedsReason',
            'canViewAttendanceObservation', 'contentOnly', 'lessonRequiresConfirmation', 'lessonConfirmation', 'lessonPlanned', 'lessonAssignments',
        ))->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $municipio, string $escola, string $turma): RedirectResponse
    {
        return $this->save($request, $escola, $turma, historical: false);
    }

    public function correct(Request $request, string $municipio, string $escola, string $turma): RedirectResponse
    {
        return $this->save($request, $escola, $turma, historical: true);
    }

    private function save(Request $request, string $escola, string $turma, bool $historical): RedirectResponse
    {
        $counts = app(AttendanceRecorder::class)->record($request, $escola, $turma, $historical);
        $date = $counts['date'];

        $present = $counts['present_count'];
        $absent = $counts['absent_count'] + $counts['justified_count'];
        $justified = $counts['justified_count'];
        $summary = $present.' '.($present === 1 ? 'presente' : 'presentes').', '
            .$absent.' '.($absent === 1 ? 'falta' : 'faltas');
        if ($justified > 0) {
            $summary .= ' ('.$justified.' '.($justified === 1 ? 'justificada' : 'justificadas').')';
        }

        return redirect()->route('school.classes.attendance.index', [
            'municipio' => $request->attributes->get('astuti.municipality')->slug, 'escola' => $escola, 'turma' => $turma,
            'data' => $date->toDateString(),
        ])->with('status', 'Chamada salva: '.$summary.'.');
    }
}
