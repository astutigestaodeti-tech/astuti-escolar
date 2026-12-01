<?php

namespace App\Attendance;

use App\Audit\AuditTrail;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\ReportCardPublication;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentFinalResult;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Somente sinalização; nunca altera decisão, publicação selada ou via emitida. */
final class AttendanceReview
{
    public const PUBLICATION = 'academic.report_card.attendance_review_required';

    public const TRANSCRIPT = 'school_transcript.attendance_review_required';

    /**
     * Chamar na transação que efetivamente gravou P/F/J, sob os locks da
     * chamada/justificativa. Reenvio sem mudança de status não chega aqui.
     */
    public function changed(SchoolClass $class, Carbon $date, array $students): void
    {
        $db = DB::connection('tenant');
        $day = $date->toDateString();
        $entries = $db->table('student_enrollments')->where('school_class_id', $class->id)
            ->where('school_id', $class->school_id)->where('school_year_id', $class->school_year_id)
            ->whereIn('student_id', $students)->whereIn('status', DailyAttendancePath::STATUSES)
            ->where(fn ($query) => $query->whereNull('started_at')->orWhereDate('started_at', '<=', $day))
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhereDate('ended_at', '>=', $day))
            ->pluck('id');
        if ($entries->isEmpty()) {
            return;
        }

        $results = StudentFinalResult::query()->where('school_class_id', $class->id)
            ->whereIn('student_enrollment_id', $entries)->whereNotNull('confirmed_at')->where('assessment_needs_review', false)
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
                WHERE e.school_class_id = ? AND e.school_id = ? AND e.school_year_id = ?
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
            SQL, [$day, $class->id, $class->school_id, $class->school_year_id, $entries->values()->toJson()]);
        $this->flag(ReportCardPublication::class, self::PUBLICATION, collect($publications)->pluck('id'));

        // Vias com anos internos já emitidos. A correção não alcança ano
        // anterior de origem externa nem o documento de outro aluno.
        $year = $class->schoolYear->year;
        $documents = IssuedDocument::query()->where('kind', 'school_transcript')->whereIn('student_id', $students)
            ->whereNull('revoked_at')->whereDoesntHave('successor')
            ->whereRaw("EXISTS (SELECT 1 FROM jsonb_array_elements(COALESCE(CAST(transcript_snapshot AS jsonb)->'years', '[]'::jsonb)) AS y WHERE y->>'source' = 'rede' AND y->>'year' = ? AND (NOT jsonb_exists(y, 'segments') OR EXISTS (SELECT 1 FROM jsonb_array_elements(y->'segments') AS segment WHERE segment->>'enrollment_id' IN (SELECT value FROM jsonb_array_elements_text(CAST(? AS jsonb))))))", [(string) $year, $entries->values()->toJson()])
            ->pluck('id');
        $this->flag(IssuedDocument::class, self::TRANSCRIPT, $documents);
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
