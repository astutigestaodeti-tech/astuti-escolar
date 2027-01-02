<?php

namespace App\Http\Middleware;

use App\Security\SegundoFator;
use App\Security\TwoFactorResetSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class EnforceTwoFactorResetSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        // O guard carrega o usuário da plataforma a cada requisição web.
        if ($user !== null && $user->two_factor_reset_generation !== null) {
            // Só contas já redefinidas pagam esta leitura: a situação do
            // segundo fator precisa ser a do banco, não a do objeto em memória.
            $user = $user->fresh() ?? $user;
            if (! app(TwoFactorResetSession::class)->matches($request, $user)) {
                Auth::guard('web')->logoutCurrentDevice();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return $request->expectsJson()
                    ? response()->json(['message' => 'Sessão encerrada. Entre novamente.'], 401)
                    : redirect()->route('login');
            }
            if (SegundoFator::exigido() && $user->two_factor_confirmed_at === null
                && ! $request->routeIs('two-factor.settings', 'two-factor.begin', 'two-factor.confirm', 'two-factor.challenge', 'logout')) {
                return $request->expectsJson()
                    ? response()->json(['message' => 'Configure novamente o segundo fator.'], 403)
                    : redirect()->route('two-factor.settings');
            }
        }

        return $next($request);
    }
}
