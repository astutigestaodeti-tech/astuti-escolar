<?php

namespace App\Http\Controllers;

use App\Academics\GradeAccess;
use App\Attendance\AttendanceRecorder;
use App\Attendance\OfflineClassRoster;
use App\Audit\AuditTrail;
use App\Auth\SchoolAccess;
use App\Models\Platform\Municipality;
use App\Models\Platform\TeacherDevice;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceOperation;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\User;
use App\Security\TwoFactorSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class OfflineDiaryManagementController extends Controller
{
    public function index(Request $request, string $municipio): Response
    {
        $municipality = $this->municipality($request);
        $manager = app(SchoolAccess::class)->managesMunicipality($request->user(), $municipality);
        $ids = $this->directorSchoolIds($request);
        abort_unless($manager || $ids !== [], 403);
        $schools = School::query()->where('status', 'active')->whereIn('id', $ids)->orderBy('name')->get(['id', 'name']);
        $school = null;
        $devices = $manager ? $this->devices($municipality)->orderByDesc('created_at')->paginate(30) : null;
        $names = $devices === null ? collect() : User::query()->whereIn('id', $devices->pluck('user_id'))->pluck('name', 'id');
        $operations = null;

        return response()->view('diary.management', compact('municipality', 'manager', 'schools', 'school', 'devices', 'names', 'operations'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function school(Request $request, string $municipio, string $escola): Response
    {
        $municipality = $this->municipality($request);
        $school = $this->direction($request, $escola);
        $manager = false;
        $schools = collect();
        $teachers = $this->teacherIds($municipality, $school);
        $devices = $this->devices($municipality)->whereIn('user_id', $teachers)->orderByDesc('created_at')->paginate(30, pageName: 'aparelhos');
        $operations = $this->operations($school)->orderByDesc('received_at')->paginate(30, pageName: 'operacoes');
        $names = User::query()->whereIn('id', $devices->pluck('user_id')->merge($operations->pluck('user_id'))->merge($operations->pluck('resolved_by')->filter())->unique())->pluck('name', 'id');
        $classes = SchoolClass::query()->where('school_id', $school->id)->whereIn('id', $operations->pluck('school_class_id'))->pluck('name', 'id');

        return response()->view('diary.management', compact('municipality', 'manager', 'schools', 'school', 'devices', 'names', 'operations', 'classes'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function revokeNetwork(Request $request, string $municipio, string $aparelho): RedirectResponse
    {
        return $this->revoke($request, $aparelho, null);
    }

    public function revokeSchool(Request $request, string $municipio, string $escola, string $aparelho): RedirectResponse
    {
        return $this->revoke($request, $aparelho, $escola);
    }

    private function revoke(Request $request, string $id, ?string $schoolId): RedirectResponse
    {
        $municipality = $this->municipality($request);
        $this->authorizeDeviceScope($request, $schoolId);
        $data = $this->reason($request);
        DB::connection('platform')->transaction(function () use ($request, $municipality, $id, $schoolId, $data): void {
            $actor = User::query()->sharedLock()->findOrFail($request->user()->id);
            $this->recent($request, $actor);
            $school = $this->authorizeDeviceScope($request, $schoolId);
            $device = $this->devices($municipality)->lockForUpdate()->findOrFail($id);
            if ($school !== null) {
                abort_unless(in_array($device->user_id, $this->teacherIds($municipality, $school), true), 404);
            }
            if ($device->revoked_at !== null) {
                return;
            }
            $device->forceFill([
                'revoked_at' => now(), 'revoked_by' => $actor->id,
                'revoke_reason' => 'management', 'revoke_detail' => $data['motivo'],
            ])->save();
            app(AuditTrail::class)->record('platform', 'teacher_device.revoked', 'teacher_device', $device->id,
                ['revoked_at' => null], $device->only(['id', 'user_id', 'municipality_id', 'revoked_at', 'revoked_by', 'revoke_reason', 'revoke_detail']),
                role: $school === null ? 'municipal_manager' : 'school_director');
        });

        return redirect()->route($schoolId === null ? 'diary.management.index' : 'diary.management.school',
            $schoolId === null ? ['municipio' => $municipality->slug] : ['municipio' => $municipality->slug, 'escola' => $schoolId])
            ->with('status', 'Aparelho revogado. A revogação chega ao aparelho quando ele se conectar.');
    }

    public function policy(Request $request, string $municipio): RedirectResponse
    {
        $municipality = $this->municipality($request);
        abort_unless(app(SchoolAccess::class)->managesMunicipality($request->user(), $municipality), 403);
        $data = $request->validate(['hours' => ['required', 'integer', 'min:24', 'max:168']]);
        DB::connection('platform')->transaction(function () use ($request, $municipality, $data): void {
            $actor = User::query()->sharedLock()->findOrFail($request->user()->id);
            $this->recent($request, $actor);
            abort_unless(app(SchoolAccess::class)->managesMunicipality($actor, $municipality), 403);
            $locked = Municipality::query()->lockForUpdate()->findOrFail($municipality->id);
            $before = $locked->diary_offline_hours;
            $hours = (int) $data['hours'];
            if ($before !== $hours) {
                $locked->forceFill(['diary_offline_hours' => $hours])->save();
                app(AuditTrail::class)->record('platform', 'municipality.diary_offline_policy', Municipality::class, $locked->id,
                    ['diary_offline_hours' => $before], ['diary_offline_hours' => $hours], role: 'municipal_manager');
            }
        });

        return redirect()->route('diary.management.index', ['municipio' => $municipio])->with('status', 'Validade atualizada para novas habilitações.');
    }

    public function review(Request $request, string $municipio, string $escola, string $operacao): Response
    {
        $municipality = $this->municipality($request);
        $school = $this->direction($request, $escola);
        $operation = $this->operations($school)->where('status', 'review')->findOrFail($operacao);
        $class = SchoolClass::query()->where('school_id', $school->id)->findOrFail($operation->school_class_id);
        $session = AttendanceSession::query()->where('school_class_id', $class->id)->whereDate('attendance_date', $operation->attendance_date)->first();
        $current = $session === null ? collect() : AttendanceMark::query()->where('attendance_session_id', $session->id)->pluck('status', 'student_id');
        $names = app(OfflineClassRoster::class)->enrollmentsOn($class, $operation->attendance_date)
            ->with('student:id,full_name')->get(['student_id'])->mapWithKeys(fn ($link): array => [$link->student_id => $link->student->full_name]);
        $marks = collect($operation->review_marks ?? [])->pluck('status', 'student_id');
        // Uma lista divergente pode conter UUID de outra escola. Nunca resolva
        // nomes desses UUIDs: só a matrícula validada na data autoriza a consulta.
        $rows = $names->keys()->merge($marks->keys())->merge($current->keys())->unique()->map(fn ($id): array => [
            'id' => $id, 'name' => $names->get($id, 'Aluno fora da lista válida'),
            'current' => $current->get($id), 'offline' => $marks->get($id),
            'selectable' => $names->has($id) && $marks->has($id),
        ]);
        $teacher = User::query()->whereKey($operation->user_id)->value('name');

        return response()->view('diary.review', compact('municipality', 'school', 'operation', 'class', 'session', 'rows', 'teacher'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function resolve(Request $request, string $municipio, string $escola, string $operacao): RedirectResponse
    {
        $this->direction($request, $escola);
        $data = $this->reason($request, [
            'decision' => ['required', Rule::in(['all', 'partial', 'discard'])],
            'version' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'students' => ['nullable', 'array', 'max:500'],
            'students.*' => ['required', 'uuid', 'distinct'],
        ]);
        DB::connection('tenant')->transaction(function () use ($request, $escola, $operacao, $data): void {
            $this->recent($request, $request->user()->fresh());
            $school = $this->direction($request, $escola);
            DB::connection('tenant')->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [strtolower($operacao)]);
            $operation = $this->operations($school)->lockForUpdate()->findOrFail($operacao);
            abort_unless($operation->status === 'review', 409, 'Esta operação já foi resolvida.');
            $before = $operation->getAttributesWithoutReviewMarks();
            $applied = $data['decision'] !== 'discard';
            if ($applied) {
                $stored = collect($operation->review_marks ?? [])->pluck('status', 'student_id');
                $selected = $data['decision'] === 'all' ? $stored->keys()->all() : ($data['students'] ?? []);
                if ($selected === [] || array_diff($selected, $stored->keys()->all()) !== []) {
                    throw ValidationException::withMessages(['students' => 'Selecione marcações recebidas nesta operação.']);
                }
                $marks = $stored->only($selected)->map(fn ($status): array => ['situacao' => $status])->all();
                // O conteúdo vem exclusivamente do registro bloqueado no servidor.
                $request->merge(['data' => $operation->attendance_date->toDateString(), 'presencas' => $marks, 'motivo' => $data['motivo']]);
                app(AttendanceRecorder::class)->record($request, $escola, $operation->school_class_id,
                    historical: true, review: ['version' => (int) $data['version']]);
            }
            $operation->update([
                'status' => $applied ? 'resolved_applied' : 'resolved_discarded',
                'resolved_by' => $request->user()->id, 'resolved_at' => now(),
                'resolution_reason' => $data['motivo'], 'review_marks' => null,
            ]);
            app(AuditTrail::class)->record('tenant', 'attendance_operation.'.$operation->status, 'attendance_operation',
                $operation->operation_id, $before, $operation->getAttributesWithoutReviewMarks(), role: 'school_director');
        });

        return redirect()->route('diary.management.school', ['municipio' => $municipio, 'escola' => $escola])
            ->with('status', $data['decision'] === 'discard' ? 'Operação resolvida: descartada.' : 'Operação resolvida: aplicada.');
    }

    private function municipality(Request $request): Municipality
    {
        return $request->attributes->get('astuti.municipality');
    }

    private function directorSchoolIds(Request $request): array
    {
        $municipality = $this->municipality($request);
        $user = $request->user();
        abort_unless($user->status === 'active' && $municipality->status === 'active', 403);

        return DB::connection('platform')->table('memberships as membership')
            ->join('school_scopes as scope', 'scope.membership_id', '=', 'membership.id')
            ->where('membership.user_id', $user->id)->where('membership.municipality_id', $municipality->id)
            ->where('membership.status', 'active')->where('membership.role', 'school_director')
            ->distinct()->pluck('scope.school_id')->all();
    }

    private function direction(Request $request, string $schoolId): School
    {
        abort_unless(in_array($schoolId, $this->directorSchoolIds($request), true), 403);

        return School::query()->where('status', 'active')->findOrFail($schoolId);
    }

    private function authorizeDeviceScope(Request $request, ?string $schoolId): ?School
    {
        if ($schoolId !== null) {
            return $this->direction($request, $schoolId);
        }
        abort_unless(app(SchoolAccess::class)->managesMunicipality($request->user(), $this->municipality($request)), 403);

        return null;
    }

    private function teacherIds(Municipality $municipality, School $school): array
    {
        $candidates = DB::connection('platform')->table('memberships as membership')
            ->join('school_scopes as scope', 'scope.membership_id', '=', 'membership.id')
            ->where('membership.municipality_id', $municipality->id)->where('membership.status', 'active')
            ->where('membership.role', 'teacher')->where('scope.school_id', $school->id)
            ->distinct()->pluck('membership.user_id');
        $active = SchoolClass::query()->where('school_id', $school->id)->where('status', 'active')->pluck('id')->all();

        return User::query()->whereIn('id', $candidates)->where('status', 'active')->get()
            ->filter(fn (User $user): bool => array_intersect($active, app(GradeAccess::class)->assignedClassIds($user, $municipality, $school)) !== [])
            ->pluck('id')->all();
    }

    private function devices(Municipality $municipality): Builder
    {
        return TeacherDevice::query()->where('municipality_id', $municipality->id);
    }

    private function operations(School $school): Builder
    {
        return AttendanceOperation::query()->whereIn('school_class_id', SchoolClass::query()->where('school_id', $school->id)->select('id'))
            ->whereIn('status', ['review', 'resolved_applied', 'resolved_discarded']);
    }

    private function reason(Request $request, array $rules = []): array
    {
        if (is_string($request->input('motivo'))) {
            $request->merge(['motivo' => trim($request->input('motivo'))]);
        }

        return $request->validate(['motivo' => ['required', 'string', 'min:10', 'max:500'], ...$rules]);
    }

    private function recent(Request $request, ?User $user): void
    {
        abort_unless($user !== null && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $user), 403);
    }
}
