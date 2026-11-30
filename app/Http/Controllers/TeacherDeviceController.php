<?php

namespace App\Http\Controllers;

use App\Audit\AuditTrail;
use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\Platform\TeacherDevice;
use App\Models\User;
use App\Security\TwoFactorSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TeacherDeviceController extends Controller
{
    public function index(Request $request, string $municipio): JsonResponse
    {
        $this->teacher($request);

        return response()->json(['devices' => $this->own($request)->orderByDesc('created_at')->get()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $municipio): JsonResponse
    {
        $this->teacher($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:80']]);
        $key = bin2hex(random_bytes(32));
        $device = DB::connection('platform')->transaction(function () use ($request, $data, $key): TeacherDevice {
            $user = User::query()->sharedLock()->findOrFail($request->user()->id);
            abort_unless(app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $user), 403);
            $this->teacher($request);
            $municipality = Municipality::query()->sharedLock()->findOrFail($request->attributes->get('astuti.municipality')->id);
            $device = TeacherDevice::query()->create([
                'id' => (string) Str::uuid(), 'user_id' => $user->id,
                'municipality_id' => $request->attributes->get('astuti.municipality')->id,
                'name' => $data['name'], 'key_hash' => hash('sha256', $key),
                'created_at' => now(), 'offline_valid_until' => now()->addHours($municipality->diary_offline_hours),
            ]);
            app(AuditTrail::class)->record('platform', 'teacher_device.enabled', 'teacher_device', $device->id, null,
                $device->only(['id', 'user_id', 'municipality_id', 'offline_valid_until']), role: 'teacher');

            return $device;
        });

        return response()->json(['device' => $device, 'device_key' => $key], 201)->header('Cache-Control', 'private, no-store');
    }

    public function revoke(Request $request, string $municipio, string $aparelho): JsonResponse
    {
        $this->teacher($request);
        $device = DB::connection('platform')->transaction(function () use ($request, $aparelho): TeacherDevice {
            User::query()->sharedLock()->findOrFail($request->user()->id);
            $device = $this->own($request)->lockForUpdate()->findOrFail($aparelho);
            if ($device->revoked_at === null) {
                $device->update(['revoked_at' => now(), 'revoked_by' => $request->user()->id, 'revoke_reason' => 'self']);
                app(AuditTrail::class)->record('platform', 'teacher_device.revoked', 'teacher_device', $device->id,
                    ['revoked_at' => null], $device->only(['id', 'user_id', 'municipality_id', 'revoked_at', 'revoked_by', 'revoke_reason']), role: 'teacher');
            }

            return $device;
        });

        return response()->json(['device' => $device])->header('Cache-Control', 'private, no-store');
    }

    private function teacher(Request $request): void
    {
        abort_unless($request->user()->status === 'active' && Membership::query()
            ->where('user_id', $request->user()->id)->where('municipality_id', $request->attributes->get('astuti.municipality')->id)
            ->where('status', 'active')->where('role', 'teacher')->exists(), 403);
    }

    private function own(Request $request): Builder
    {
        return TeacherDevice::query()->where('user_id', $request->user()->id)
            ->where('municipality_id', $request->attributes->get('astuti.municipality')->id);
    }
}
