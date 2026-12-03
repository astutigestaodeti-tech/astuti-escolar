<?php

namespace App\Http\Controllers;

use App\Academics\GradeAccess;
use App\Academics\ReportCard;
use App\Academics\ReportCardContent;
use App\Academics\SchoolYearWriteGuard;
use App\Attendance\AttendanceReview;
use App\Audit\AuditTrail;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\ReportCardPublication;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentEnrollment;
use App\Security\TwoFactorSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ReportCardPublicationController extends Controller
{
    private function scope(Request $request, string $escola, string $turma): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        abort_unless(app(GradeAccess::class)->isSchoolDirector($request->user(), $municipality, $school), 403);
        $class = SchoolClass::query()->where('school_id', $school->id)->where('status', 'active')
            ->with('schoolYear')->findOrFail($turma);

        return [$municipality, $school, $class];
    }

    public function index(Request $request, string $municipio, string $escola, string $turma): Response
    {
        [$municipality, $school, $class] = $this->scope($request, $escola, $turma);
        $periods = AcademicPeriod::query()->where('school_year_id', $class->school_year_id)->orderBy('number')->get();
        $publications = ReportCardPublication::query()->where('school_class_id', $class->id)->whereNotNull('sealed_at')
            ->withCount('snapshots')->orderByDesc('version')->get()->groupBy('academic_period_id');

        $attendanceReview = app(AttendanceReview::class)->flagged(ReportCardPublication::class, AttendanceReview::PUBLICATION, $publications->flatten(1)->pluck('id'));

        $allocationReview = app(AttendanceReview::class)->flagged(ReportCardPublication::class, AttendanceReview::ALLOCATION_PUBLICATION, $publications->flatten(1)->pluck('id'));

        return response()->view('academics.report-publications', compact('municipality', 'school', 'class', 'periods', 'publications', 'attendanceReview', 'allocationReview'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $municipio, string $escola, string $turma, ReportCard $report, ReportCardContent $content, GradeAccess $access): RedirectResponse
    {
        [$municipality, $school, $class] = $this->scope($request, $escola, $turma);
        $data = $request->validate([
            'school_year_id' => ['sometimes', 'required', 'uuid'],
            'periodo' => ['required', 'uuid'], 'version' => ['required', 'integer', 'min:0'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        DB::connection('tenant')->transaction(function () use ($request, $escola, $turma, $report, $content, $access, $data): void {
            [$municipality, $school, $class] = $this->scope($request, $escola, $turma);
            // Mesmo ordenamento dos lançamentos. Lock exclusivo do ano
            // também estabiliza notas de outras turmas da cadeia de origem.
            $lockedClass = SchoolClass::query()->lockForUpdate()->findOrFail($class->id);
            app(SchoolYearWriteGuard::class)->assertSubmittedYear($data['school_year_id'] ?? null, $lockedClass->school_year_id);
            $class = $lockedClass;
            app(SchoolYearWriteGuard::class)->lock($class->school_year_id, field: 'periodo');
            abort_unless(app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $request->user()), 403);
            $period = AcademicPeriod::query()->where('school_year_id', $class->school_year_id)->lockForUpdate()->findOrFail($data['periodo']);
            if ($period->closed_at === null) {
                throw ValidationException::withMessages(['periodo' => 'Feche o período antes de publicar o boletim.']);
            }
            $latest = ReportCardPublication::query()->where('school_class_id', $class->id)->where('academic_period_id', $period->id)
                ->orderByDesc('version')->first();
            if ((int) $data['version'] !== ($latest?->version ?? 0)) {
                throw ValidationException::withMessages(['version' => 'A publicação mudou. Atualize a página.']);
            }
            $reason = trim((string) ($data['reason'] ?? ''));
            if ($latest !== null && mb_strlen($reason) < 10) {
                throw ValidationException::withMessages(['reason' => 'Informe o motivo da nova versão, com pelo menos 10 caracteres.']);
            }

            $entries = StudentEnrollment::query()->where('school_id', $school->id)->where('school_class_id', $class->id)
                ->where('school_year_id', $class->school_year_id)->where('status', 'active')
                ->where(fn ($query) => $query->whereNull('started_at')->orWhereDate('started_at', '<=', $period->ends_on->toDateString()))
                ->whereHas('student', fn ($query) => $query->whereNull('deleted_at'))
                ->orderBy('id')->lockForUpdate()->get()->load(['schoolClass', 'schoolYear', 'student'])
                ->filter(fn (StudentEnrollment $entry): bool => $access->supportsReport($entry));
            if ($entries->isEmpty()) {
                throw ValidationException::withMessages(['periodo' => 'Não há matrículas ativas elegíveis neste período.']);
            }
            $publication = ReportCardPublication::query()->create([
                'id' => Str::uuid()->toString(), 'school_class_id' => $class->id, 'academic_period_id' => $period->id,
                'version' => ($latest?->version ?? 0) + 1, 'published_by' => $request->user()->id, 'published_at' => now(),
                'reason' => $latest === null ? null : $reason,
            ]);
            foreach ($entries as $entry) {
                $publication->snapshots()->create(['id' => Str::uuid()->toString(), 'student_enrollment_id' => $entry->id,
                    'content' => $content->capture($school, $entry, $period, $report, $request->user(), $municipality)]);
            }
            $publication->forceFill(['sealed_at' => now()])->save();
            app(AuditTrail::class)->record('tenant', 'academic.report_card.published', ReportCardPublication::class,
                $publication->id, $latest?->toArray(), [...$publication->toArray(), 'reason_changed' => $latest !== null, 'snapshot_count' => $entries->count()]);
        }, 3);

        return redirect()->route('school.classes.report-publications.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id])
            ->with('status', 'Boletins publicados. Versões anteriores continuam preservadas.');
    }
}
