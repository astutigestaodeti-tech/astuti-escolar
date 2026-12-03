<?php

namespace App\Attendance;

use App\Academics\DiaryCalendar;
use App\Academics\SchoolYearWriteGuard;
use App\Audit\AuditTrail;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentEnrollment;
use App\Security\TwoFactorSession;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AbsenceJustifications
{
    public const TYPES = ['certificate' => 'Atestado', 'declaration' => 'Declaração', 'family_notice' => 'Comunicado da família', 'other' => 'Outro'];

    public const STATES = ['received' => 'Recebida', 'confirmed' => 'Conferida', 'refused' => 'Recusada / revogada'];

    public const REFUSALS = ['invalid' => 'Documento inválido', 'out_of_window' => 'Fora do intervalo', 'duplicate' => 'Duplicidade', 'withdrawn' => 'Revogação da conferência', 'other' => 'Outro motivo administrativo'];

    public const CLOSED = ['document_review' => 'Conferência de documento', 'administrative_review' => 'Revisão administrativa'];

    public function register(StudentEnrollment $entry, array $data, string $actor): void
    {
        $db = DB::connection('tenant');
        $db->transaction(function () use ($db, $entry, $data, $actor): void {
            $class = SchoolClass::query()->where('school_id', $entry->school_id)->lockForUpdate()->findOrFail($entry->school_class_id);
            $year = app(SchoolYearWriteGuard::class)->lock($class->school_year_id, field: 'starts_on');
            $entry = StudentEnrollment::query()->where('school_id', $class->school_id)->where('school_class_id', $class->id)
                ->with('schoolYear')->lockForUpdate()->findOrFail($entry->id);
            if ($entry->school_year_id !== $class->school_year_id) {
                throw ValidationException::withMessages(['enrollment' => 'A página está desatualizada. Confira o vínculo e tente novamente.']);
            }
            $db->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['absence-protocol:'.$entry->school_id.':'.$data['protocol']]);
            if ($year === null || $year->start_date === null || $year->end_date === null || $entry->started_at === null || $data['starts_on'] < $entry->started_at->toDateString()
                || $data['starts_on'] < $year->start_date->toDateString()
                || $data['ends_on'] > ($entry->ended_at ?? $year->end_date)->toDateString()
                || $data['ends_on'] > $year->end_date->toDateString()) {
                throw ValidationException::withMessages(['starts_on' => 'Informe intervalo comprovado dentro do vínculo e do ano letivo.']);
            }
            if ($db->table('absence_justifications')->where('school_id', $entry->school_id)->where('protocol', $data['protocol'])->exists()) {
                throw ValidationException::withMessages(['protocol' => 'Protocolo já cadastrado nesta escola.']);
            }
            $id = (string) Str::uuid();
            $db->table('absence_justifications')->insert([
                'id' => $id, 'student_id' => $entry->student_id, 'student_enrollment_id' => $entry->id,
                'school_id' => $entry->school_id, 'school_class_id' => $entry->school_class_id,
                ...$data, 'received_by' => $actor, 'created_at' => now(),
            ]);
            $this->revision($id, 1, 'received', $actor, null, null);
        }, 3);
    }

    public function decide(Request $request, object $item, array $data, array $roles): void
    {
        $db = DB::connection('tenant');
        $db->transaction(function () use ($db, $request, $item, $data, $roles): void {
            $class = SchoolClass::query()->where('school_id', $item->school_id)->lockForUpdate()->findOrFail($item->school_class_id);
            app(SchoolYearWriteGuard::class)->lock($class->school_year_id, field: 'version');
            $current = $db->table('absence_justification_revisions')->where('absence_justification_id', $item->id)->orderByDesc('version')->first();
            if ((int) $data['version'] !== (int) $current->version || $current->status === 'refused' || $current->status === $data['status']) {
                throw ValidationException::withMessages(['version' => 'Justificativa alterada ou decisão já registrada. Atualize a página.']);
            }
            $calendar = app(DiaryCalendar::class);
            $state = $calendar->state($class, Carbon::parse($item->starts_on), lock: true);
            $end = $calendar->state($class, Carbon::parse($item->ends_on), lock: true);
            $closed = $state['periodClosed'] || $end['periodClosed'] || AcademicPeriod::query()->where('school_year_id', $class->school_year_id)
                ->whereDate('starts_on', '<=', $item->ends_on)->whereDate('ends_on', '>=', $item->starts_on)->whereNotNull('closed_at')->exists();
            $entry = StudentEnrollment::query()->where('school_id', $item->school_id)->where('student_id', $item->student_id)
                ->where('school_class_id', $class->id)->lockForUpdate()->findOrFail($item->student_enrollment_id);
            if ($entry->school_year_id !== $class->school_year_id) {
                throw ValidationException::withMessages(['version' => 'A página está desatualizada. Confira o vínculo e tente novamente.']);
            }
            $director = count(array_intersect($roles, ['school_director', 'school_coordinator'])) > 0;
            abort_unless($closed ? $director : count(array_intersect($roles, ['school_director', 'school_secretary'])) > 0, 403);
            if ($state['yearClosed'] || ! $state['dateAllowed'] || ! $end['dateAllowed']
                || $entry->started_at === null || $item->starts_on < $entry->started_at->toDateString()
                || ($entry->ended_at !== null && $item->ends_on > $entry->ended_at->toDateString())) {
                throw ValidationException::withMessages(['version' => 'Ano encerrado ou intervalo fora do vínculo atual. Confira antes de decidir.']);
            }
            if ($closed) {
                abort_unless(app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $request->user()), 403);
                if (! isset($data['closed_reason'])) {
                    throw ValidationException::withMessages(['closed_reason' => 'Escolha o motivo administrativo da correção.']);
                }
            }
            if ($data['status'] === 'confirmed') {
                $overlap = $db->table('absence_justifications as j')->where('student_enrollment_id', $entry->id)
                    ->where('j.id', '<>', $item->id)->where('starts_on', '<=', $item->ends_on)->where('ends_on', '>=', $item->starts_on)
                    ->whereRaw("(SELECT status FROM absence_justification_revisions WHERE absence_justification_id = j.id ORDER BY version DESC LIMIT 1) = 'confirmed'")->exists();
                if ($overlap) {
                    throw ValidationException::withMessages(['version' => 'Já existe justificativa conferida neste intervalo.']);
                }
            }
            $actor = (string) $request->user()->id;
            $revision = $this->revision($item->id, (int) $current->version + 1, $data['status'], $actor,
                $data['refusal_reason'] ?? null, $closed ? $data['closed_reason'] : null);
            $confirm = $data['status'] === 'confirmed';
            $sessions = AttendanceSession::query()->where('school_class_id', $class->id)
                ->whereBetween('attendance_date', [$item->starts_on, $item->ends_on])->orderBy('attendance_date')->lockForUpdate()->get();
            $marks = AttendanceMark::query()->whereIn('attendance_session_id', $sessions->pluck('id'))->where('student_id', $entry->student_id)
                ->where('status', $confirm ? 'absent' : 'justified')
                ->when(! $confirm, fn ($q) => $q->whereIn('absence_justification_revision_id',
                    $db->table('absence_justification_revisions')->where('absence_justification_id', $item->id)->where('status', 'confirmed')->select('id')))
                ->lockForUpdate()->get();
            foreach ($marks as $mark) {
                $before = $mark->only(['id', 'attendance_session_id', 'student_id', 'status']);
                $mark->forceFill(['status' => $confirm ? 'justified' : 'absent',
                    'absence_justification_revision_id' => $confirm ? $revision : null])->save();
                $db->table('absence_justification_effects')->insert([
                    'id' => (string) Str::uuid(), 'revision_id' => $revision, 'attendance_mark_id' => $mark->id,
                    'before_status' => $before['status'], 'after_status' => $mark->status,
                ]);
                app(AuditTrail::class)->record('tenant', 'attendance_mark.justification_changed', AttendanceMark::class, $mark->id, $before,
                    $mark->only(['id', 'attendance_session_id', 'student_id', 'status']));
            }
            foreach ($sessions->whereIn('id', $marks->pluck('attendance_session_id')) as $session) {
                $beforeSession = $session->only(['id', 'school_class_id', 'attendance_date', 'last_corrected_at', 'last_corrected_by']);
                $session->update(['version' => $session->version + 1, 'last_corrected_at' => now(), 'last_corrected_by' => $actor]);
                app(AuditTrail::class)->record('tenant', 'attendance_session.justification_changed', AttendanceSession::class, $session->id, $beforeSession,
                    $session->only(['id', 'school_class_id', 'attendance_date', 'last_corrected_at', 'last_corrected_by']));
            }
            if ($marks->isNotEmpty()) {
                foreach ($sessions->whereIn('id', $marks->pluck('attendance_session_id')) as $session) {
                    app(AttendanceReview::class)->changed($class, $session->attendance_date, [$entry->student_id]);
                }
            }
        }, 3);
    }

    private function revision(string $id, int $version, string $status, string $actor, ?string $refusal, ?string $closed): string
    {
        $revision = (string) Str::uuid();
        DB::connection('tenant')->table('absence_justification_revisions')->insert([
            'id' => $revision, 'absence_justification_id' => $id, 'version' => $version, 'status' => $status,
            'author_id' => $actor, 'created_at' => now(), 'reviewed_by' => $status === 'received' ? null : $actor,
            'reviewed_at' => $status === 'received' ? null : now(), 'refusal_reason' => $refusal, 'closed_reason' => $closed,
        ]);
        app(AuditTrail::class)->record('tenant', 'absence_justification.revised', 'absence_justification', $id, null,
            ['revision_id' => $revision, 'version' => $version, 'status' => $status, 'author_id' => $actor, 'refusal_reason' => $refusal, 'closed_reason' => $closed]);

        return $revision;
    }
}
