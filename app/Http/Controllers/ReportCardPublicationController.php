<?php

namespace App\Http\Controllers;

use App\Academics\AssessmentCalculation;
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

    /** Matrículas que entram na publicação do período; a mesma regra da gravação. */
    private function eligible(School $school, SchoolClass $class, AcademicPeriod $period, GradeAccess $access, bool $lock = false)
    {
        $query = StudentEnrollment::query()->where('school_id', $school->id)->where('school_class_id', $class->id)
            ->where('school_year_id', $class->school_year_id)->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('started_at')->orWhereDate('started_at', '<=', $period->ends_on->toDateString()))
            ->whereHas('student', fn ($query) => $query->whereNull('deleted_at'))
            ->orderBy('id');

        return ($lock ? $query->lockForUpdate() : $query)->get()->load(['schoolClass', 'schoolYear', 'student'])
            ->filter(fn (StudentEnrollment $entry): bool => $access->supportsReport($entry));
    }

    /**
     * Conferência antes de publicar: o que cada boletim mostraria hoje, sem
     * gravar nada. Aponta componente sem nota, nota abaixo da média e falta de
     * chamada, para a direção corrigir antes.
     */
    public function review(Request $request, string $municipio, string $escola, string $turma, ReportCard $report, GradeAccess $access): Response
    {
        [$municipality, $school, $class] = $this->scope($request, $escola, $turma);
        $data = $request->validate(['periodo' => ['required', 'uuid']]);
        $period = AcademicPeriod::query()->where('school_year_id', $class->school_year_id)->findOrFail($data['periodo']);
        $rows = $this->eligible($school, $class, $period, $access)->map(function (StudentEnrollment $entry) use ($school, $period, $report): array {
            $card = $report->build($school, $entry->schoolYear, $entry, true, $period);
            $numeric = AssessmentCalculation::numeric($card['policy']);
            $components = $card['rows']->filter(fn (array $row): bool => $row['component']->active && ! $row['component']->is_optional);
            $missing = $numeric ? $components->filter(fn (array $row): bool => $row['marks'][$period->id] === null)->map(fn (array $row): string => $row['component']->name)->values() : collect();
            $below = $numeric ? $card['rows']->filter(fn (array $row): bool => $row['below'])->map(fn (array $row): string => $row['component']->name)->values() : collect();

            return ['name' => $entry->student->full_name, 'missing' => $missing, 'below' => $below,
                'frequency' => $card['frequency'], 'numeric' => $numeric];
        })->sortBy(fn (array $row): string => mb_strtolower(Str::ascii($row['name'])))->values();

        return response()->view('academics.report-publications-review', compact('municipality', 'school', 'class', 'period', 'rows'))
            ->header('Cache-Control', 'private, no-store');
    }

    /** Todos os boletins de uma versão publicada, um por folha A4, em ordem alfabética. */
    public function print(Request $request, string $municipio, string $escola, string $turma, string $publicacao): Response
    {
        [$municipality, $school, $class] = $this->scope($request, $escola, $turma);
        $publication = ReportCardPublication::query()->where('school_class_id', $class->id)->whereNotNull('sealed_at')
            ->findOrFail($publicacao);
        $period = AcademicPeriod::query()->findOrFail($publication->academic_period_id);
        $snapshots = $publication->snapshots()->get()
            ->sortBy(fn ($snapshot): string => mb_strtolower(Str::ascii((string) ($snapshot->content['student'] ?? ''))))->values();
        $superseded = ReportCardPublication::query()->where('school_class_id', $class->id)
            ->where('academic_period_id', $publication->academic_period_id)->whereNotNull('sealed_at')
            ->where('version', '>', $publication->version)->exists();
        app(AuditTrail::class)->record('tenant', 'academic.report_card.batch_printed', ReportCardPublication::class,
            $publication->id, null, ['snapshot_count' => $snapshots->count(), 'version' => $publication->version]);

        return response()->view('academics.report-card-batch', compact('municipality', 'school', 'class', 'publication', 'period', 'snapshots', 'superseded'))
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

            $entries = $this->eligible($school, $class, $period, $access, true);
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
