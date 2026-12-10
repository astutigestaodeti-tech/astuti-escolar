<?php

namespace App\Http\Controllers\Auth;

use App\Audit\AuditTrail;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Security\Totp;
use App\Security\TotpQrCode;
use App\Security\TwoFactorLockout;
use App\Security\TwoFactorResetSession;
use App\Security\TwoFactorSession;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class TwoFactorController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user()->fresh();
        $qrCode = null;
        if ($user->two_factor_pending_secret && ! $user->two_factor_confirmed_at) {
            $totpQr = app(TotpQrCode::class);
            $qrCode = $totpQr->svg($totpQr->uri($user->email, $user->two_factor_pending_secret));
        }

        return view('auth.two-factor-settings', ['user' => $user, 'qrCode' => $qrCode]);
    }

    public function begin(Request $request, Totp $totp): RedirectResponse
    {
        $data = $request->validate(['password' => ['required', 'string']]);
        $user = $request->user();

        if (! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => 'Senha incorreta. Use a mesma senha com que você entra no sistema (não o código do aplicativo).']);
        }

        DB::connection('platform')->transaction(function () use ($request, $user, $totp): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless(app(TwoFactorResetSession::class)->matches($request, $locked), 403);
            if ($locked->two_factor_confirmed_at !== null) {
                throw ValidationException::withMessages(['password' => 'O segundo fator já está ativado.']);
            }

            $locked->forceFill(['two_factor_pending_secret' => $totp->generateSecret()])->save();
            app(AuditTrail::class)->record('platform', 'auth.two_factor_started', User::class, $user->id);
        });

        app(TwoFactorSession::class)->clear($request);

        return redirect()->route('two-factor.settings');
    }

    public function confirm(Request $request, Totp $totp): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/D']]);
        $user = $request->user();
        $recoveryCodes = [];

        DB::connection('platform')->transaction(function () use ($request, $user, $totp, $data, &$recoveryCodes): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless(app(TwoFactorResetSession::class)->matches($request, $locked), 403);
            $secret = $locked->two_factor_pending_secret;
            if (! is_string($secret) || $locked->two_factor_confirmed_at !== null) {
                throw ValidationException::withMessages(['code' => 'Inicie a configuração novamente.']);
            }

            $step = $totp->matchingStep($secret, $data['code'], now()->getTimestamp());
            if ($step === null) {
                throw ValidationException::withMessages(['code' => 'Código inválido ou expirado.']);
            }

            $recoveryCodes = $this->newRecoveryCodes();

            $locked->forceFill([
                'two_factor_secret' => $secret,
                'two_factor_pending_secret' => null,
                'two_factor_confirmed_at' => now(),
                'two_factor_last_step' => $step,
                'two_factor_recovery_codes' => array_map(
                    fn (string $code): string => hash('sha256', $code),
                    $recoveryCodes,
                ),
            ])->save();
            app(AuditTrail::class)->record('platform', 'auth.two_factor_enabled', User::class, $user->id);
        });

        app(TwoFactorSession::class)->markVerified($request, $user->fresh());

        return redirect()->route('two-factor.settings')->with('two_factor_recovery_codes', $recoveryCodes);
    }

    public function challengePage(Request $request): View|RedirectResponse
    {
        if ($request->user()->fresh()->two_factor_confirmed_at === null) {
            return redirect()->route('two-factor.settings');
        }

        $lockedUntil = app(TwoFactorLockout::class)->lockedUntil($request->user()->fresh());

        return view('auth.two-factor-challenge', [
            'reason' => app(TwoFactorSession::class)->reason($request),
            'lockedMessage' => $lockedUntil === null ? null : TwoFactorLockout::lockedMessage($lockedUntil),
        ]);
    }

    public function challenge(Request $request, Totp $totp): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'regex:/\A(?:[0-9]{6}|[0-9A-Fa-f]{16})\z/D']]);
        $user = $request->user();
        $lockout = app(TwoFactorLockout::class);
        $wrongCode = false;

        try {
            DB::connection('platform')->transaction(function () use ($request, $user, $totp, $data, $lockout, &$wrongCode): void {
                $locked = User::query()->lockForUpdate()->findOrFail($user->id);
                abort_unless(app(TwoFactorResetSession::class)->matches($request, $locked), 403);
                if ($locked->two_factor_confirmed_at === null || ! is_string($locked->two_factor_secret)) {
                    throw ValidationException::withMessages(['code' => 'Configure primeiro o segundo fator.']);
                }

                // Durante o bloqueio nem o codigo correto e aceito; senao o bloqueio nao protege nada.
                $lockout->assertNotLocked($locked);

                $code = strtoupper($data['code']);
                $step = $totp->matchingStep($locked->two_factor_secret, $code, now()->getTimestamp());

                if ($step !== null && ($locked->two_factor_last_step === null || $step > $locked->two_factor_last_step)) {
                    $locked->forceFill(['two_factor_last_step' => $step] + $lockout->resetValues())->save();
                } elseif (strlen($code) === 16) {
                    $hash = hash('sha256', $code);
                    $recovery = $locked->two_factor_recovery_codes ?? [];
                    $index = array_search($hash, $recovery, true);

                    if ($index === false) {
                        $wrongCode = true;
                        throw ValidationException::withMessages(['code' => 'Código inválido, já utilizado ou expirado.']);
                    }

                    unset($recovery[$index]);
                    $locked->forceFill(['two_factor_recovery_codes' => array_values($recovery)] + $lockout->resetValues())->save();
                } else {
                    $wrongCode = true;
                    throw ValidationException::withMessages(['code' => 'Código inválido, já utilizado ou expirado.']);
                }

                app(AuditTrail::class)->record('platform', 'auth.two_factor_verified', User::class, $user->id);
            });
        } catch (ValidationException $exception) {
            if ($wrongCode) {
                throw ValidationException::withMessages(['code' => $lockout->registerFailure($user->id, $user->two_factor_reset_generation)]);
            }

            throw $exception;
        }

        $request->session()->regenerate();
        $twoFactor = app(TwoFactorSession::class);
        $pendingInput = $twoFactor->pullPendingInput($request);
        $twoFactor->markVerified($request, $user->fresh());

        if ($request->expectsJson() && $request->boolean('retomada')) {
            $request->session()->forget('url.intended');

            return response()->json(['csrf' => $request->session()->token()])->header('Cache-Control', 'private, no-store');
        }

        $response = redirect()->intended('/');

        return $pendingInput === [] ? $response : $response->withInput($pendingInput);
    }

    private function newRecoveryCodes(): array
    {
        $codes = [];
        while (count($codes) < 8) {
            $codes[] = strtoupper(bin2hex(random_bytes(8)));
            $codes = array_values(array_unique($codes));
        }

        return $codes;
    }

    public function regenerateRecoveryCodes(Request $request, Totp $totp): RedirectResponse
    {
        $data = $request->validate(['password' => ['required', 'string'], 'code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/D']]);
        $user = $request->user();
        $lockout = app(TwoFactorLockout::class);
        $wrongCode = false;
        try {
            $codes = DB::connection('platform')->transaction(function () use ($request, $user, $totp, $lockout, $data, &$wrongCode): array {
                $locked = User::query()->lockForUpdate()->findOrFail($user->id);
                abort_unless(app(TwoFactorResetSession::class)->matches($request, $locked)
                    && app(TwoFactorSession::class)->isVerifiedWithoutBypass($request, $locked), 403);
                if (! Hash::check($data['password'], $locked->password)) {
                    throw ValidationException::withMessages(['password' => 'Senha incorreta.']);
                }
                $lockout->assertNotLocked($locked);
                $step = $totp->matchingStep($locked->two_factor_secret, $data['code'], now()->getTimestamp());
                if ($step === null || ($locked->two_factor_last_step !== null && $step <= $locked->two_factor_last_step)) {
                    $wrongCode = true;
                    throw ValidationException::withMessages(['code' => 'Código inválido, já utilizado ou expirado.']);
                }
                $codes = $this->newRecoveryCodes();
                $locked->forceFill([
                    'two_factor_recovery_codes' => array_map(fn (string $code): string => hash('sha256', $code), $codes),
                    'two_factor_last_step' => $step,
                ] + $lockout->resetValues())->save();
                app(AuditTrail::class)->record('platform', 'auth.two_factor_recovery_codes_regenerated', User::class, $locked->id);

                return $codes;
            });
        } catch (ValidationException $exception) {
            if ($wrongCode) {
                throw ValidationException::withMessages(['code' => $lockout->registerFailure($user->id, $user->two_factor_reset_generation)]);
            }
            throw $exception;
        }

        app(TwoFactorSession::class)->markVerified($request, $user->fresh());

        return redirect()->route('two-factor.settings')->with('two_factor_recovery_codes', $codes)
            ->with('status', 'Novos códigos gerados. Todos os anteriores foram invalidados.');
    }

    public function disable(Request $request): RedirectResponse
    {
        $data = $request->validate(['password' => ['required', 'string']]);
        $user = $request->user()->fresh();

        if (! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => 'Senha incorreta. Use a mesma senha com que você entra no sistema (não o código do aplicativo).']);
        }

        $twoFactor = app(TwoFactorSession::class);
        if (! $twoFactor->isVerified($request, $user)) {
            abort(403, 'Confirme o segundo fator antes de desativá-lo.');
        }

        if (! $twoFactor->isRecentlyVerified($request, $user)) {
            $twoFactor->rememberDestination($request, 'Para desativar o segundo fator, confirme o código do aplicativo e repita o pedido.');

            return redirect()->route('two-factor.challenge');
        }

        DB::connection('platform')->transaction(function () use ($request, $user, $twoFactor, $data): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless(app(TwoFactorResetSession::class)->matches($request, $locked)
                && $twoFactor->isRecentlyVerified($request, $locked) && Hash::check($data['password'], $locked->password), 403);
            $locked->forceFill([
                'two_factor_pending_secret' => null,
                'two_factor_secret' => null,
                'two_factor_confirmed_at' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_last_step' => null,
            ])->save();
            app(AuditTrail::class)->record('platform', 'auth.two_factor_disabled', User::class, $user->id);
        });

        app(TwoFactorSession::class)->clear($request);

        return redirect()->route('two-factor.settings')->with('status', 'Segundo fator desativado. As alterações escolares permanecerão bloqueadas.');
    }
}
