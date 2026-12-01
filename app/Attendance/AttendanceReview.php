<?php

namespace App\Attendance;

use App\Audit\AuditTrail;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\ReportCardPublication;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Somente sinalização; nunca altera decisão, publicação selada ou via emitida. */
final class AttendanceReview
{
    public const PUBLICATION = 'academic.report_card.attendance_review_required';

    public const TRANSCRIPT = 'school_transcript.attendance_review_required';

    public const ALLOCATION_PUBLICATION = 'academic.report_card.allocation_review_required';

    public const ALLOCATION_TRANSCRIPT = 'school_transcript.allocation_review_required';

    public const ALLOCATION_RESULT = 'academic.final_result.allocation_review_required';

    /**
     * Chamar na transação que efetivamente gravou P/F/J, sob os locks da
     * chamada/justificativa. Reenvio sem mudança de status não chega aqui.
     */
    public function changed(SchoolClass $class, Carbon $date, array $students): void
    {
        $db = DB::connection('tenant');
        $day = $date->toDateString();
        $entries = app(DailyAttendancePath::class)->academicOwners($class, $date, $students);
        if ($entries->isEmpty()) {
            return;
        }

        $results = StudentFinalResult::query()->whereIn('student_enrollment_id', $entries)->whereNotNull('confirmed_at')->where('assessment_needs_review', false)
            ->lockForUpdate()->get(['id', 'student_enrollment_id', 'school_class_id', 'assessment_needs_review']);
        foreach ($results as $result) {
            $result->forceFill(['assessment_needs_review' => true])->save();
            app(AuditTrail::class)->record('tenant', 'academic.final_result.attendance_review_required', StudentFinalResult::class,
                $result->id, ['assessment_needs_review' => false], ['assessment_needs_review' => true]);
        }

        // Inclui somente destinos por transferências explicitamente provadas,
        // e somente publicações cujo período cumulativo inclui o segmento.
        $publications = $db->select(<<<'SQL'
            WITH RECURSIVE percurso(id, student_id, school_year_id, through_day) AS (
                SELECT e.id, e.student_id, e.school_year_id, CAST(? AS date)
                FROM student_enrollments e
                WHERE e.school_id = ? AND e.school_year_id = ?
                  AND e.id IN (SELECT CAST(value AS uuid) FROM jsonb_array_elements_text(CAST(? AS jsonb)))
                UNION
                SELECT d.id, d.student_id, d.school_year_id, GREATEST(p.through_day, l.transfer_date)
                FROM percurso p
                JOIN enrollment_transfer_links l ON l.source_enrollment_id = p.id
                JOIN student_enrollments o ON o.id = p.id
                JOIN student_enrollments d ON d.id = l.destination_enrollment_id
                WHERE o.status = 'transferred' AND o.ended_at = l.transfer_date AND d.started_at = l.transfer_date
                  AND d.student_id = p.student_id AND d.school_year_id = p.school_year_id
                  AND d.school_id <> o.school_id
            )
            SELECT DISTINCT pub.id
            FROM percurso p
            JOIN report_card_snapshots snap ON snap.student_enrollment_id = p.id
            JOIN report_card_publications pub ON pub.id = snap.report_card_publication_id
            JOIN academic_periods period ON period.id = pub.academic_period_id
            WHERE pub.sealed_at IS NOT NULL AND period.school_year_id = p.school_year_id
              AND period.ends_on >= p.through_day
              AND NOT EXISTS (
                  SELECT 1 FROM report_card_publications newer
                  WHERE newer.school_class_id = pub.school_class_id
                    AND newer.academic_period_id = pub.academic_period_id
                    AND newer.sealed_at IS NOT NULL AND newer.version > pub.version
              )
            SQL, [$day, $class->school_id, $class->school_year_id, $entries->values()->toJson()]);
        $this->flag(ReportCardPublication::class, self::PUBLICATION, collect($publications)->pluck('id'));

        // Vias com anos internos já emitidos. A correção não alcança ano
        // anterior de origem externa nem o documento de outro aluno.
        $historyEntries = $db->table('student_enrollments')->whereIn('id', $entries)->where('school_class_id', $class->id)->pluck('id');
        if ($historyEntries->isEmpty()) {
            return;
        }
        $year = $class->schoolYear->year;
        $documents = IssuedDocument::query()->where('kind', 'school_transcript')->whereIn('student_id', $students)
            ->whereNull('revoked_at')->whereDoesntHave('successor')
            ->whereRaw("EXISTS (SELECT 1 FROM jsonb_array_elements(COALESCE(CAST(transcript_snapshot AS jsonb)->'years', '[]'::jsonb)) AS y WHERE y->>'source' = 'rede' AND y->>'year' = ? AND (NOT jsonb_exists(y, 'segments') OR EXISTS (SELECT 1 FROM jsonb_array_elements(y->'segments') AS segment WHERE segment->>'enrollment_id' IN (SELECT value FROM jsonb_array_elements_text(CAST(? AS jsonb))))))", [(string) $year, $historyEntries->values()->toJson()])
            ->pluck('id');
        $this->flag(IssuedDocument::class, self::TRANSCRIPT, $documents);
    }

    /** Após save auditado e somente em alteração real da turma. */
    public function allocationChanged(StudentEnrollment $entry): void
    {
        $db = DB::connection('tenant');
        $results = StudentFinalResult::query()->where('student_enrollment_id', $entry->id)->whereNotNull('confirmed_at')
            ->lockForUpdate()->get();
        foreach ($results as $result) {
            if (! $result->assessment_needs_review
                && ! ClassYearClosure::query()->whereKey($result->school_class_id)->whereNotNull('closed_at')->exists()) {
                $result->forceFill(['assessment_needs_review' => true])->save();
            }
            // Uma origem fechada pode impedir UPDATE por trigger; o evento
            // imutável ainda é prova de revisão, sem violar o fechamento.
            app(AuditTrail::class)->record('tenant', self::ALLOCATION_RESULT, StudentFinalResult::class, $result->id,
                null, ['id' => $result->id, 'student_enrollment_id' => $entry->id]);
        }
        $publications = $db->table('report_card_publications as pub')
            ->join('report_card_snapshots as snap', 'snap.report_card_publication_id', '=', 'pub.id')
            ->join('academic_periods as period', 'period.id', '=', 'pub.academic_period_id')
            ->join('school_classes as c', 'c.id', '=', 'pub.school_class_id')
            ->where('snap.student_enrollment_id', $entry->id)->where('c.school_id', $entry->school_id)
            ->where('period.school_year_id', $entry->school_year_id)->whereNotNull('pub.sealed_at')
            ->whereNotExists(function ($newer): void {
                $newer->selectRaw('1')->from('report_card_publications as newer')
                    ->whereColumn('newer.school_class_id', 'pub.school_class_id')->whereColumn('newer.academic_period_id', 'pub.academic_period_id')
                    ->whereNotNull('newer.sealed_at')->whereColumn('newer.version', '>', 'pub.version');
            })->distinct()->pluck('pub.id');
        $this->flag(ReportCardPublication::class, self::ALLOCATION_PUBLICATION, $publications);
        $documents = IssuedDocument::query()->where('kind', 'school_transcript')->where('student_id', $entry->student_id)
            ->whereNull('revoked_at')->whereDoesntHave('successor')
            ->whereRaw("EXISTS (SELECT 1 FROM jsonb_array_elements(COALESCE(CAST(transcript_snapshot AS jsonb)->'years', '[]'::jsonb)) AS y WHERE y->>'source' = 'rede' AND y->>'year' = ? AND (NOT jsonb_exists(y, 'segments') OR EXISTS (SELECT 1 FROM jsonb_array_elements(y->'segments') AS segment WHERE segment->>'enrollment_id' = ?)))", [(string) $entry->schoolYear->year, $entry->id])
            ->pluck('id');
        $this->flag(IssuedDocument::class, self::ALLOCATION_TRANSCRIPT, $documents);
    }

    private function flag(string $type, string $action, Collection $ids): void
    {
        if ($ids->isEmpty()) {
            return;
        }
        $already = $this->flagged($type, $action, $ids);
        foreach ($ids->diff($already) as $id) {
            app(AuditTrail::class)->record('tenant', $action, $type, $id, null, ['id' => $id]);
        }
    }

    public function flagged(string $type, string $action, Collection $ids): Collection
    {
        return AuditLog::query()->where('auditable_type', $type)->where('action', $action)
            ->whereIn('auditable_id', $ids)->distinct()->pluck('auditable_id');
    }
}
