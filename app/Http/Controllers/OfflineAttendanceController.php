<?php

namespace App\Http\Controllers;

use App\Academics\GradeAccess;
use App\Attendance\AttendanceRecorder;
use App\Attendance\OfflineClassRoster;
use App\Audit\AuditTrail;
use App\Models\Platform\TeacherDevice;
use App\Models\Tenant\AttendanceOperation;
use App\Models\User;
use App\Security\TwoFactorSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class OfflineAttendanceController extends Controller
{
    public function roster(Request $request, string $municipio, string $escola, string $turma, AttendanceRecorder $recorder, OfflineClassRoster $roster): JsonResponse
    {
        $data = $request->validate(['device_id' => ['required', 'uuid']]);
        $payload = DB::connection('platform')->transaction(function () use ($request, $escola, $turma, $recorder, $roster, $data): array {
            $device = $this->authorizedDevice($request, $data['device_id']);
            [$municipality, $school, $class] = $recorder->schoolClass($request, $escola, $turma);
            abort_unless(app(GradeAccess::class)->isAssignedTeacher($request->user(), $municipality, $school, $class), 403);

            return DB::connection('tenant')->transaction(function () use ($request, $municipality, $school, $class, $device, $roster): array {
                // Mesma ordem de locks da gravação. O servidor revalida o
                // escopo, a atribuição e a lista de matrículas no envio.
                $class = $class->newQuery()->where('school_id', $school->id)->where('status', 'active')
                    ->with('schoolYear')->lockForUpdate()->findOrFail($class->id);
                abort_unless(app(GradeAccess::class)->isAssignedTeacher($request->user(), $municipality, $school, $class), 403);

                return $roster->snapshot($request->user(), $municipality, $school, $class, $device);
            });
        });

        return response()->json($payload)->header('Cache-Control', 'private, no-store');
    }

    public function sync(Request $request, string $municipio, string $escola, string $turma, AttendanceRecorder $recorder): JsonResponse
    {
        abort_unless($request->isJson() && $request->expectsJson(), 415);
        $data = $request->validate([
            'operation_id' => ['required', 'uuid'],
            'device_id' => ['required', 'uuid'],
            'known_version' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'declared_at' => ['required', 'string', 'max:35', 'date', 'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/'],
            'data' => ['required', 'date_format:Y-m-d'],
            'presencas' => ['required', 'array', 'min:1', 'max:500'],
            'presencas.*' => ['required', 'array:situacao'],
            'presencas.*.situacao' => ['required', Rule::in(['present', 'absent', 'justified'])],
            'motivo' => ['prohibited'],
        ]);
        foreach (array_keys($data['presencas']) as $studentId) {
            if (! is_string($studentId) || ! Str::isUuid($studentId)) {
                throw ValidationException::withMessages(['presencas' => 'Identificador de aluno inválido.']);
            }
        }
        $received = now();
        $declared = Carbon::parse($data['declared_at'])->setTimezone(config('app.timezone'));
        $operation = DB::connection('platform')->transaction(function () use ($request, $escola, $turma, $recorder, $data, $received, $declared): AttendanceOperation {
            // Ordem de locks: usuário, aparelho, operação municipal, turma.
            // Desativar a conta e revogar o aparelho serializam com a sincronização.
            $device = $this->authorizedDevice($request, $data['device_id']);
            [, , $class] = $recorder->schoolClass($request, $escola, $turma);
            $operation = DB::connection('tenant')->transaction(function () use ($request, $escola, $turma, $recorder, $data, $device, $received, $declared, $class): AttendanceOperation {
                // Serializa inclusive colisões do UUID em turmas/aparelhos diferentes.
                DB::connection('tenant')->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [strtolower($data['operation_id'])]);
                $previous = AttendanceOperation::query()->find($data['operation_id']);
                if ($previous !== null) {
                    abort_unless($previous->device_id === $device->id && $previous->user_id === $device->user_id
                        && $previous->school_class_id === $class->id && $previous->attendance_date->toDateString() === $data['data'], 409);

                    return $previous;
                }

                $status = 'refused';
                $code = 'invalid_capture';
                $http = 422;
                $version = null;
                if ($declared->gte($device->created_at) && $declared->lte($received)
                    && $declared->lt($device->offline_valid_until)
                    && $declared->toDateString() === $data['data']) {
                    try {
                        $result = $recorder->record($request, $escola, $turma, historical: false, knownVersion: (int) $data['known_version']);
                        $status = $result['conflict'] ? 'review' : 'applied';
                        $http = $result['conflict'] ? 409 : 200;
                        $code = $result['conflict'] ? $result['code'] : 'recorded';
                        $version = $result['version'];
                    } catch (ValidationException) {
                        $code = 'attendance_invalid';
                    } catch (HttpExceptionInterface $exception) {
                        if (! in_array($exception->getStatusCode(), [403, 404], true)) {
                            throw $exception;
                        }
                        $code = 'access_denied';
                        $http = $exception->getStatusCode();
                    }
                }
                $operation = AttendanceOperation::query()->create([
                    'operation_id' => $data['operation_id'], 'device_id' => $device->id, 'school_class_id' => $class->id,
                    'attendance_date' => $data['data'], 'user_id' => $device->user_id, 'status' => $status,
                    'known_version' => (int) $data['known_version'], 'declared_at' => $declared, 'received_at' => $received,
                    'result_version' => $version, 'result_code' => $code, 'http_status' => $http,
                    'review_marks' => $status === 'review' ? collect($data['presencas'])
                        ->map(fn (array $mark, string $id): array => ['student_id' => $id, 'status' => $mark['situacao']])->values()->all() : null,
                ]);
                app(AuditTrail::class)->record('tenant', 'attendance_operation.'.$status, 'attendance_operation',
                    $operation->operation_id, null, $operation->getAttributesWithoutReviewMarks(), role: 'teacher');

                return $operation;
            });
            $device->update(['last_synced_at' => $received]);

            return $operation;
        });

        return response()->json($operation->result(), $operation->http_status)->header('Cache-Control', 'private, no-store');
    }

    private function authorizedDevice(Request $request, string $deviceId): TeacherDevice
    {
        $key = $request->header('X-Astuti-Device-Key');
        abort_unless(is_string($key) && preg_match('/\A[0-9a-f]{64}\z/', $key) === 1, 403);
        $user = User::query()->sharedLock()->findOrFail($request->user()->id);
        abort_unless($user->status === 'active' && app(TwoFactorSession::class)->isVerifiedWithoutBypass($request, $user), 403);
        $request->setUserResolver(fn () => $user);
        $device = TeacherDevice::query()->where('user_id', $user->id)
            ->where('municipality_id', $request->attributes->get('astuti.municipality')->id)
            ->lockForUpdate()->find($deviceId);
        abort_unless($device !== null && hash_equals($device->key_hash, hash('sha256', $key))
            && $device->revoked_at === null && now()->lt($device->offline_valid_until), 403);

        return $device;
    }
}
