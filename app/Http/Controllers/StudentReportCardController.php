<?php

namespace App\Http\Controllers;

use App\Academics\ComponentAttendance;
use App\Academics\GradeAccess;
use App\Academics\LessonAccess;
use App\Academics\PedagogicalAccess;
use App\Academics\ReportCard;
use App\Academics\SchoolYearReference;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\ReportCardPublication;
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
        $eligibleEnrollments = $access->reportEnrollments($enrollments, $school);
        abort_if($eligibleEnrollments->isEmpty(), 404);
        $lessonAccess = app(LessonAccess::class);
        $reportEnrollments = $eligibleEnrollments
            ->filter(fn (StudentEnrollment $item): bool => $lessonAccess->canViewReport($request->user(), $municipality, $school, $item))
            ->values();
        abort_if($reportEnrollments->isEmpty(), 403);

        $selection = $request->validate([
            'matricula' => ['nullable', 'uuid'],
            'periodo' => ['nullable', 'uuid'],
            'versao' => ['nullable', 'integer', 'min:1'],
            'previa' => ['nullable', 'boolean'],
        ]);
        $enrollment = $access->reportEnrollment($reportEnrollments, $school, $selection['matricula'] ?? null);
        abort_if(isset($selection['matricula']) && $enrollment === null, 404);
        if ($enrollment === null) {
            $reference = SchoolYearReference::current();

            return response()->view('academics.report-card-selection', [
                'municipality' => $municipality,
                'school' => $school,
                'student' => $student,
                'reportEnrollments' => $reportEnrollments,
                'reference' => $reference,
            ])->header('Cache-Control', 'private, no-store');
        }

        $periods = AcademicPeriod::query()->where('school_year_id', $enrollment->school_year_id)->orderBy('number')->get();
        $period = isset($selection['periodo']) ? $periods->firstWhere('id', $selection['periodo']) : null;
        abort_if(isset($selection['periodo']) && $period === null, 404);
        abort_if(isset($selection['versao']) && ($period === null || ($selection['previa'] ?? false)), 404);
        $publications = ReportCardPublication::query()->where('school_class_id', $enrollment->school_class_id)->whereNotNull('sealed_at')
            ->whereHas('snapshots', fn ($query) => $query->where('student_enrollment_id', $enrollment->id))
            ->orderByDesc('version')->get()->groupBy('academic_period_id');
        if (! ($selection['previa'] ?? false)) {
            $period ??= $periods->reverse()->first(fn (AcademicPeriod $item): bool => $publications->has($item->id));
            $versions = $publications->get($period?->id, collect());
            $publication = isset($selection['versao']) ? $versions->firstWhere('version', (int) $selection['versao']) : $versions->first();
            abort_if(isset($selection['versao']) && $publication === null, 404);
            if ($publication !== null) {
                $snapshot = $publication->snapshots()->where('student_enrollment_id', $enrollment->id)->sole();
                $superseded = ReportCardPublication::query()->where('school_class_id', $enrollment->school_class_id)
                    ->where('academic_period_id', $period->id)->whereNotNull('sealed_at')->where('version', '>', $publication->version)->exists();

                return response()->view('academics.report-card-published', [
                    'municipality' => $municipality, 'school' => $school, 'student' => $student, 'enrollment' => $enrollment,
                    'content' => $snapshot->content, 'publication' => $publication, 'superseded' => $superseded,
                    'periods' => $periods, 'period' => $period, 'publications' => $publications,
                    'reportEnrollments' => $reportEnrollments, 'reference' => SchoolYearReference::current(),
                ])->header('Cache-Control', 'private, no-store');
            }
        }
        $data = $report->build($school, $enrollment->schoolYear, $enrollment, true, $period);
        $frequency = app(ComponentAttendance::class)->forDocument($request->user(), $municipality, $school, $enrollment, $data['periods'],
            $data['rows']->mapWithKeys(fn (array $row): array => [$row['component']->id => $row['component']->name])->all());
        if ($frequency !== null) {
            $data['component_frequency'] = $frequency;
        }

        return response()->view('academics.report-card', [
            'municipality' => $municipality,
            'school' => $school,
            'student' => $student,
            'enrollment' => $enrollment,
            'data' => $data, 'periods' => $periods, 'period' => $period, 'publications' => $publications,
            'reportEnrollments' => $reportEnrollments, 'reference' => SchoolYearReference::current(),
        ])->header('Cache-Control', 'private, no-store');
    }
}
