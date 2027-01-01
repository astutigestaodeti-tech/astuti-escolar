<?php

namespace App\Attendance;

use App\Academics\DiaryCalendar;
use App\Academics\GradeAccess;
use App\Academics\LessonAccess;
use App\Academics\SchoolYearWriteGuard;
use App\Audit\AuditTrail;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentEnrollment;
use App\Security\TwoFactorSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AttendanceRecorder
{
    private const STATUSES = ['present', 'absent', 'justified'];

    public function record(Request $request, string $escola, string $turma, bool $historical, ?int $knownVersion = null, ?array $review = null): array
    {
        [$municipality, $school, $class] = $this->schoolClass($request, $escola, $turma);
        $offline = $knownVersion !== null;
        $access = app(LessonAccess::class);
        $permissions = $access->forClass($request->user(), $municipality, $school, $class);
        abort_unless($permissions['write'] && (! $historical || $permissions['director']), 403);
        if ($offline) {
            abort_unless(app(GradeAccess::class)->isAssignedTeacher($request->user(), $municipality, $school, $class), 403);
        }

        if (is_string($request->input('motivo'))) {
            $request->merge(['motivo' => trim($request->input('motivo'))]);
        }
        $validated = $request->validate([
            'school_year_id' => ['sometimes', 'required', 'uuid'],
            'data' => ['required', 'date_format:Y-m-d'],
            'presencas' => ['required', 'array', 'min:1', 'max:500'],
            'presencas.*.situacao' => ['required', Rule::in(self::STATUSES)],
            'presencas.*.observacao' => $offline ? ['prohibited'] : ['nullable', 'string', 'max:160'],
            'motivo' => $historical ? ['required', 'string', 'min:10', 'max:500'] : ['nullable', 'string', 'max:500'],
        ], [
            'data.required' => 'Informe a data da chamada.',
            'data.date_format' => 'Informe uma data válida.',
            'presencas.required' => 'A turma precisa ter alunos ativos para registrar a chamada.',
            'presencas.min' => 'A turma precisa ter alunos ativos para registrar a chamada.',
            'presencas.max' => 'Esta chamada excede o limite de 500 alunos.',
            'presencas.*.situacao.required' => 'Marque a situação de todos os alunos.',
            'presencas.*.situacao.in' => 'Escolha Presente, Falta ou Falta justificada.',
            'presencas.*.observacao.max' => 'A observação pode ter até 160 caracteres.',
            'motivo.required' => 'Informe por que a chamada anterior precisa ser corrigida.',
            'motivo.min' => 'O motivo precisa ter pelo menos 10 caracteres.',
            'motivo.max' => 'O motivo pode ter até 500 caracteres.',
        ], ['data' => 'Data', 'presencas' => 'Presenças', 'motivo' => 'Motivo']);

        $date = Carbon::parse($validated['data'])->startOfDay();
        $this->assertNotFuture($date);
        abort_unless($access->forClass($request->user(), $municipality, $school, $class, $date)['write'], 403);
        if ($historical && $review === null && ! $date->lt(today())) {
            throw ValidationException::withMessages(['data' => 'Esta opção corrige somente uma chamada de dia anterior.']);
        }
        if (! $offline && ! $historical && ! $date->isSameDay(today())) {
            throw ValidationException::withMessages(['data' => 'A chamada comum só pode ser registrada hoje. Para dias anteriores, use Corrigir chamada.']);
        }

        $counts = DB::connection('tenant')->transaction(function () use ($request, $municipality, $school, $class, $validated, $date, $historical, $access, $offline, $knownVersion, $review): array {
            // A turma serializa chamadas concorrentes e a lista é rechecada no lock.
            $lockedClass = SchoolClass::query()
                ->where('school_id', $school->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->findOrFail($class->id);
            app(SchoolYearWriteGuard::class)->assertSubmittedYear(
                $validated['school_year_id'] ?? null, $lockedClass->school_year_id);
            $class = $lockedClass;
            $permissions = $access->forClass($request->user(), $municipality, $school, $class, $date);
            abort_unless($permissions['write'] && (! $historical || $permissions['director']), 403);
            if ($offline) {
                abort_unless(app(GradeAccess::class)->isAssignedTeacher($request->user(), $municipality, $school, $class, $date), 403);
            }
            $calendar = app(DiaryCalendar::class);
            $state = $calendar->state($class, $date, lock: true);
            $reason = $calendar->authorize($state, ! $offline && $permissions['director'], $historical,
                app(TwoFactorSession::class)->isRecentlyVerified($request, $request->user()), $validated['motivo'] ?? null, 'data', 'chamada');
            if ($reason === null && filled($validated['motivo'] ?? null)) {
                throw ValidationException::withMessages(['motivo' => 'O motivo é permitido somente em correções históricas ou de período fechado.']);
            }
            $enrollments = $offline || $review !== null
                ? app(OfflineClassRoster::class)->enrollmentsOn($class, $date)
                : $this->activeEnrollments($school, $class);
            $activeIds = $enrollments->lockForUpdate()->pluck('student_id')->unique()->values()->all();
            $receivedIds = array_keys($validated['presencas']);
            sort($activeIds);
            sort($receivedIds);
            if (! $offline && $review === null && ($activeIds === [] || $activeIds !== $receivedIds)) {
                throw ValidationException::withMessages([
                    'presencas' => 'A lista de alunos mudou ou contém alguém de outra turma. Abra a chamada novamente.',
                ]);
            }

            $session = AttendanceSession::query()
                ->where('school_class_id', $class->id)
                ->whereDate('attendance_date', $date->toDateString())
                ->lockForUpdate()
                ->first();
            if ($offline && ($activeIds === [] || $activeIds !== $receivedIds)) {
                return ['conflict' => true, 'version' => $session?->version ?? 0, 'code' => 'roster_conflict'];
            }
            if ($offline && ($session?->version ?? 0) !== $knownVersion) {
                return ['conflict' => true, 'version' => $session?->version ?? 0, 'code' => 'version_conflict'];
            }
            if ($historical && $review === null && $session === null) {
                throw ValidationException::withMessages([
                    'data' => 'Não existe chamada registrada nessa data para corrigir.',
                ]);
            }

            if ($review !== null) {
                // Somente marcações selecionadas e pertencentes à matrícula na data.
                // A versão vista na conferência deve ser a que ainda está no servidor.
                if (($session?->version ?? 0) !== $review['version']) {
                    throw ValidationException::withMessages(['version' => 'A chamada mudou. Abra a conferência novamente.']);
                }
                if ($activeIds === [] || array_diff($receivedIds, $activeIds) !== []) {
                    throw ValidationException::withMessages(['presencas' => 'A lista mudou. Selecione apenas alunos matriculados na data.']);
                }
                $current = $session === null ? collect() : AttendanceMark::query()
                    ->where('attendance_session_id', $session->id)->lockForUpdate()->get()->keyBy('student_id');
                foreach (array_diff($activeIds, $receivedIds) as $id) {
                    if (! $current->has($id)) {
                        throw ValidationException::withMessages(['presencas' => 'Há aluno sem marcação atual. Complete a chamada antes de aplicar parcialmente.']);
                    }
                }
            }

            $created = $session === null;
            if ($created) {
                $session = AttendanceSession::query()->create([
                    'id' => (string) Str::uuid(),
                    'school_class_id' => $class->id,
                    'attendance_date' => $date->toDateString(),
                    'recorded_by' => (string) $request->user()->getAuthIdentifier(),
                    'recorded_at' => now(),
                    'version' => 1,
                    'last_corrected_by' => $reason !== null ? $request->user()->id : null,
                    'last_corrected_at' => $reason !== null ? now() : null,
                    'correction_reason' => $reason,
                ]);
            }

            // Não substituir nem apagar marcas existentes: o UUID estável é
            // evidência das revisões de justificativa, inclusive no offline.
            $existing = AttendanceMark::query()
                ->where('attendance_session_id', $session->id)
                ->lockForUpdate()
                ->get()->keyBy('student_id');
            $beforeCounts = $this->counts($existing->all());
            $changed = false;
            $changedStudents = [];
            foreach ($validated['presencas'] as $studentId => $input) {
                $status = $input['situacao'];
                $observation = $status === 'present' ? null : (trim((string) ($input['observacao'] ?? '')) ?: null);
                $mark = $existing->get($studentId);
                // O aparelho não recebe nem modifica observações existentes no servidor.
                if ($offline || $review !== null || ($mark?->observation !== null && ! Gate::allows('manageHealth', [$school, $municipality]))) {
                    $observation = $mark?->observation;
                }
                if ($mark === null) {
                    $mark = AttendanceMark::query()->create([
                        'id' => (string) Str::uuid(),
                        'attendance_session_id' => $session->id,
                        'student_id' => $studentId,
                        'status' => $status,
                        'observation' => $observation,
                    ]);
                    $changed = true;
                    $changedStudents[] = $studentId;
                    app(AuditTrail::class)->record('tenant', 'attendance_mark.created', AttendanceMark::class, $mark->id, null,
                        $mark->only(['id', 'attendance_session_id', 'student_id', 'status']));
                } elseif ($mark->status !== $status || $mark->observation !== $observation) {
                    $before = $mark->only(['id', 'attendance_session_id', 'student_id', 'status']);
                    if ($mark->status !== $status) {
                        $changedStudents[] = $studentId;
                    }
                    $mark->update(['status' => $status, 'observation' => $observation]);
                    $changed = true;
                    app(AuditTrail::class)->record('tenant', 'attendance_mark.updated', AttendanceMark::class, $mark->id, $before,
                        $mark->only(['id', 'attendance_session_id', 'student_id', 'status']));
                }
            }

            $afterCounts = $review === null
                ? $this->counts(array_values($validated['presencas']), validatedInput: true)
                : $this->counts(AttendanceMark::query()->where('attendance_session_id', $session->id)->get()->all());
            if ($created) {
                app(AuditTrail::class)->record('tenant', 'attendance_session.created', AttendanceSession::class, $session->id, null,
                    $this->sessionSnapshot($session, $afterCounts));
            } elseif ($changed || $reason !== null) {
                $before = $this->sessionSnapshot($session, $beforeCounts);
                $session->update([
                    'last_corrected_by' => (string) $request->user()->getAuthIdentifier(),
                    'last_corrected_at' => now(),
                    'correction_reason' => $reason,
                    'version' => $session->version + 1,
                ]);
                app(AuditTrail::class)->record('tenant', 'attendance_session.corrected', AttendanceSession::class,
                    $session->id, $before, $this->sessionSnapshot($session, $afterCounts));
            }

            if ($changedStudents !== []) {
                app(AttendanceReview::class)->changed($class, $date, $changedStudents);
            }

            return ['conflict' => false, 'version' => $session->version, ...$afterCounts];
        });

        return ['date' => $date, ...$counts];
    }

    private function counts(array $marks, bool $validatedInput = false): array
    {
        $counts = ['present_count' => 0, 'absent_count' => 0, 'justified_count' => 0];
        foreach ($marks as $mark) {
            $status = $validatedInput ? $mark['situacao'] : $mark->status;
            $counts[$status.'_count']++;
        }

        return $counts;
    }

    private function sessionSnapshot(AttendanceSession $session, array $counts): array
    {
        return [
            ...$session->only([
                'id', 'school_class_id', 'attendance_date', 'recorded_by', 'recorded_at',
                'last_corrected_by', 'last_corrected_at', 'correction_reason',
            ]),
            ...$counts,
        ];
    }

    public function assertNotFuture(Carbon $date): void
    {
        if ($date->gt(today())) {
            throw ValidationException::withMessages(['data' => 'Não é permitido registrar presença em data futura.']);
        }
    }

    public function activeEnrollments(School $school, SchoolClass $class): Builder
    {
        return StudentEnrollment::query()
            ->whereHas('student', fn (Builder $query) => $query->whereNull('students.deleted_at'))
            ->where('school_id', $school->id)
            ->where('school_year_id', $class->school_year_id)
            ->where('school_class_id', $class->id)
            ->where('status', 'active');
    }

    public function schoolClass(Request $request, string $escola, string $turma): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        Gate::authorize('view', [$school, $municipality]);
        $class = SchoolClass::query()
            ->where('school_id', $school->id)
            ->where('status', 'active')
            ->with('schoolYear')
            ->findOrFail($turma);

        return [$municipality, $school, $class];
    }
}
