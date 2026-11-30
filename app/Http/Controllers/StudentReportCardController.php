<?php

namespace App\Http\Controllers;

use App\Academics\GradeAccess;
use App\Academics\LessonAccess;
use App\Academics\PedagogicalAccess;
use App\Academics\ReportCard;
use App\Models\Tenant\School;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class StudentReportCardController extends Controller
{
    public function show(
        Request $request,
        string $municipio,
        string $escola,
        string $aluno,
        ReportCard $report,
        GradeAccess $access,
    ): Response {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        abort_unless(Gate::allows('view', [$school, $municipality])
            || app(PedagogicalAccess::class)->directs($request->user(), $municipality, $school), 403);

        // O vínculo deve ser da escola consultada; a turma exige escopo nominal próprio.
        $student = Student::query()->whereHas('enrollments', function ($query) use ($school): void {
            $query->where('school_id', $school->id)->where('status', 'active');
        })->findOrFail($aluno);

        $enrollments = StudentEnrollment::query()
            ->where('student_id', $student->id)
            ->where('school_id', $school->id)
            ->where('status', 'active')
            ->with(['schoolYear', 'schoolClass'])
            ->get();
        $enrollment = $access->reportEnrollment($enrollments, $school);
        abort_if($enrollment === null, 404);
        abort_unless(app(LessonAccess::class)->canViewGrades($request->user(), $municipality, $school, $enrollment->schoolClass), 403);

        $data = $report->build($school, $enrollment->schoolYear, $enrollment);

        return response()->view('academics.report-card', [
            'municipality' => $municipality,
            'school' => $school,
            'student' => $student,
            'enrollment' => $enrollment,
            'data' => $data,
        ])->header('Cache-Control', 'private, no-store');
    }
}
