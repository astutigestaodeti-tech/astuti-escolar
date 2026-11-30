<?php

namespace App\Http\Controllers;

use App\Audit\AuditTrail;
use App\Models\Tenant\Guardian;
use App\Models\Tenant\School;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentGuardian;
use App\Models\Tenant\StudentPickupAuthorization;
use App\Security\TwoFactorSession;
use App\Students\PickupRestriction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class StudentPickupRestrictionController extends Controller
{
    public function index(Request $request, string $municipio, string $escola, string $aluno): Response
    {
        [$municipality, $school] = $this->scope($request, $escola);
        $student = $this->student($school, $aluno);
        $restrictions = DB::connection('tenant')->table('student_pickup_restrictions')->where('student_id', $aluno)
            ->orderByRaw('closed_at IS NOT NULL')->orderByDesc('recorded_at')->orderBy('id')->get();
        $candidates = [];
        $service = app(PickupRestriction::class);
        foreach (StudentGuardian::query()->where('student_id', $aluno)->with('guardian')->get() as $link) {
            if ($link->guardian !== null) {
                $candidates[] = ['type' => 'guardian', 'id' => $link->guardian_id, 'name' => $link->guardian->full_name, 'token' => $service->token($aluno, $link), 'expired' => false];
            }
        }
        foreach (StudentPickupAuthorization::query()->where('student_id', $aluno)->orderBy('full_name')->get() as $person) {
            $candidates[] = ['type' => 'authorization', 'id' => $person->id, 'name' => $person->full_name, 'token' => $service->token($aluno, $person), 'expired' => $person->isExpired()];
        }

        return response()->view('pickups.restrictions', compact('municipality', 'school', 'student', 'restrictions', 'candidates'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $municipio, string $escola, string $aluno): RedirectResponse
    {
        [$municipality, $school] = $this->scope($request, $escola, true);
        $data = $request->validate(['target' => ['required', 'string', 'max:120'], 'confirmed' => ['accepted']]);

        DB::connection('tenant')->transaction(function () use ($request, $school, $aluno, $data): void {
            $this->student($school, $aluno, true);
            [$type, $id] = $data['target'] === 'unknown' ? [null, null] : $this->candidate($aluno, $data['target']);
            $restriction = (string) Str::uuid();
            $recorded = now();
            DB::connection('tenant')->table('student_pickup_restrictions')->insert([
                'id' => $restriction, 'student_id' => $aluno, 'blocked_type' => $type, 'blocked_id' => $id,
                'recorded_by' => $request->user()->id, 'recorded_at' => $recorded,
            ]);
            app(AuditTrail::class)->record('tenant', 'pickup_restriction.created', 'student_pickup_restriction', $restriction, null,
                ['student_id' => $aluno, 'blocked_type' => $type, 'blocked_id' => $id, 'recorded_at' => $recorded->toIso8601String(), 'verified_count' => 0]);
        });

        return $this->back($municipality->slug, $escola, $aluno, 'Restrição registrada. Confira separadamente as pessoas que poderão retirar o aluno.');
    }

    public function verifyCandidate(Request $request, string $municipio, string $escola, string $aluno, string $restricao): RedirectResponse
    {
        [$municipality, $school] = $this->scope($request, $escola, true);
        $data = $request->validate(['target' => ['required', 'string', 'max:120'], 'confirmed' => ['accepted']]);
        DB::connection('tenant')->transaction(function () use ($school, $aluno, $restricao, $data): void {
            $this->student($school, $aluno, true);
            [$type, $id, $candidate] = $this->candidate($aluno, $data['target']);
            $record = $this->lockedRestriction($aluno, $restricao);
            if ($record->blocked_type === null || ($record->blocked_type === $type && $record->blocked_id === $id)
                || ($candidate instanceof StudentPickupAuthorization && $candidate->isExpired())) {
                throw ValidationException::withMessages(['target' => 'Esta pessoa não pode ser liberada nesta restrição.']);
            }

            $verified = json_decode($record->verified_candidates, true, flags: JSON_THROW_ON_ERROR);
            $hash = app(PickupRestriction::class)->fingerprint($aluno, $candidate);
            if (! in_array($hash, $verified, true)) {
                $verified[] = $hash;
                DB::connection('tenant')->table('student_pickup_restrictions')->where('id', $record->id)
                    ->update(['verified_candidates' => json_encode($verified, JSON_THROW_ON_ERROR)]);
                app(AuditTrail::class)->record('tenant', 'pickup_restriction.candidate_verified', 'student_pickup_restriction', $record->id,
                    ['student_id' => $aluno, 'verified_count' => count($verified) - 1],
                    ['student_id' => $aluno, 'verified_type' => $type, 'verified_id' => $id, 'verified_count' => count($verified)]);
            }
        });

        return $this->back($municipality->slug, $escola, $aluno, 'Conferência registrada para esta restrição. Outras restrições continuam prevalecendo.');
    }

    public function clearCandidates(Request $request, string $municipio, string $escola, string $aluno, string $restricao): RedirectResponse
    {
        [$municipality, $school] = $this->scope($request, $escola, true);
        $request->validate(['confirmed' => ['accepted']]);
        DB::connection('tenant')->transaction(function () use ($school, $aluno, $restricao): void {
            $this->student($school, $aluno, true);
            $record = $this->lockedRestriction($aluno, $restricao);
            $count = count(json_decode($record->verified_candidates, true, flags: JSON_THROW_ON_ERROR));
            if ($count > 0) {
                DB::connection('tenant')->table('student_pickup_restrictions')->where('id', $record->id)->update(['verified_candidates' => '[]']);
                app(AuditTrail::class)->record('tenant', 'pickup_restriction.candidates_cleared', 'student_pickup_restriction', $record->id,
                    ['student_id' => $aluno, 'verified_count' => $count], ['student_id' => $aluno, 'verified_count' => 0]);
            }
        });

        return $this->back($municipality->slug, $escola, $aluno, 'Conferências canceladas. A restrição permanece vigente.');
    }

    public function close(Request $request, string $municipio, string $escola, string $aluno, string $restricao): RedirectResponse
    {
        [$municipality, $school] = $this->scope($request, $escola, true);
        $request->validate(['confirmed' => ['accepted']]);
        DB::connection('tenant')->transaction(function () use ($request, $school, $aluno, $restricao): void {
            $this->student($school, $aluno, true);
            $record = $this->lockedRestriction($aluno, $restricao);
            $closed = now();
            DB::connection('tenant')->table('student_pickup_restrictions')->where('id', $record->id)
                ->update(['closed_by' => $request->user()->id, 'closed_at' => $closed]);
            app(AuditTrail::class)->record('tenant', 'pickup_restriction.closed', 'student_pickup_restriction', $record->id,
                ['student_id' => $aluno, 'closed_at' => null],
                ['student_id' => $aluno, 'closed_at' => $closed->toIso8601String()]);
        });

        return $this->back($municipality->slug, $escola, $aluno, 'Restrição encerrada após conferência. As demais restrições permanecem vigentes.');
    }

    private function scope(Request $request, string $escola, bool $recent = false): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        Gate::authorize('managePickupRestrictions', [$school, $municipality]);
        $user = $request->user()->fresh();
        $twoFactor = app(TwoFactorSession::class);
        abort_unless($user !== null && ($recent ? $twoFactor->isRecentlyVerifiedWithoutBypass($request, $user) : $twoFactor->isVerifiedWithoutBypass($request, $user)), 403, 'Esta operação exige segundo fator real confirmado.');

        return [$municipality, $school];
    }

    private function student(School $school, string $id, bool $lock = false): Student
    {
        $query = Student::query()->whereHas('enrollments', fn ($enrollments) => $enrollments->where('school_id', $school->id)->where('status', 'active'));

        return ($lock ? $query->lockForUpdate() : $query)->findOrFail($id);
    }

    private function candidate(string $student, string $token): array
    {
        $parts = explode(':', $token);
        if (count($parts) !== 3 || ! in_array($parts[0], ['guardian', 'authorization'], true) || ! Str::isUuid($parts[1])) {
            throw ValidationException::withMessages(['target' => 'Selecione uma pessoa da lista atual.']);
        }
        [$type, $id] = $parts;
        if ($type === 'guardian') {
            $candidate = StudentGuardian::query()->where('student_id', $student)->where('guardian_id', $id)->lockForUpdate()->first();
            if ($candidate !== null) {
                $candidate->setRelation('guardian', Guardian::query()->lockForUpdate()->find($id));
            }
        } else {
            $candidate = StudentPickupAuthorization::query()->where('student_id', $student)->lockForUpdate()->find($id);
        }
        if ($candidate === null || ($candidate instanceof StudentGuardian && $candidate->guardian === null)
            || ! hash_equals(app(PickupRestriction::class)->token($student, $candidate), $token)) {
            throw ValidationException::withMessages(['target' => 'O cadastro mudou ou não pertence a este aluno. Confira a lista novamente.']);
        }

        return [$type, $id, $candidate];
    }

    private function lockedRestriction(string $student, string $id): object
    {
        $record = DB::connection('tenant')->table('student_pickup_restrictions')->where('student_id', $student)
            ->where('id', $id)->whereNull('closed_at')->lockForUpdate()->first();
        abort_unless($record !== null, 404);

        return $record;
    }

    private function back(string $municipio, string $escola, string $aluno, string $message): RedirectResponse
    {
        return redirect()->route('school.students.pickup-restrictions.index', compact('municipio', 'escola', 'aluno'))->with('status', $message);
    }
}
