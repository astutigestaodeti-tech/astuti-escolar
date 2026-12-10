<?php

namespace App\Http\Middleware;

use App\Security\RetomadaFormulario;
use App\Security\TwoFactorSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exige o segundo fator confirmado para gravar.
 *
 * Sem parâmetro, basta a verificação feita na entrada do sistema.
 * Com o parâmetro "recente" (ações delicadas), o código precisa ter sido
 * digitado nos últimos 15 minutos; se não foi, o usuário vai para a tela do
 * código e depois volta ao formulário com os campos preenchidos.
 */
class RequireConfirmedTwoFactor
{
    public const RECENT = 'recente';

    public const WITHOUT_BYPASS = 'sem-bypass';

    public function handle(Request $request, Closure $next, ?string $level = null, ?string $mode = null): Response
    {
        $user = $request->user()?->fresh();
        $twoFactor = app(TwoFactorSession::class);

        // A confirmação real é uma opção explícita da rota, sem alterar
        // a política de desenvolvimento das demais operações existentes.
        $strict = $mode === self::WITHOUT_BYPASS;
        $verified = $user !== null && ($strict
            ? $twoFactor->isVerifiedWithoutBypass($request, $user)
            : $twoFactor->isVerified($request, $user));
        if ($user !== null && $request->isMethod('GET') && ! $verified) {
            $twoFactor->rememberDestination($request);

            return redirect()->route('two-factor.challenge');
        }

        // A sessão de entrada pode usar a exceção de desenvolvimento,
        // mas uma escrita sem bypass continua exigindo código real.
        if (! $verified && $level === self::RECENT && $request->isMethod('POST') && ! $request->expectsJson()
            && $user !== null && $user->two_factor_confirmed_at !== null && $twoFactor->isVerified($request, $user)
            && ($retorno = app(RetomadaFormulario::class)->recusar($request)) !== null) {
            return $retorno;
        }

        if (! $verified) {
            abort(403, 'Confirme o segundo fator de autenticação antes de alterar registros escolares.');
        }

        if ($level === self::RECENT && ! ($strict
            ? $twoFactor->isRecentlyVerifiedWithoutBypass($request, $user)
            : $twoFactor->isRecentlyVerified($request, $user))) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Esta ação exige confirmar o segundo fator novamente.'], 403);
            }

            if ($request->isMethod('POST') && RetomadaFormulario::autorizada($request)
                && ($retorno = app(RetomadaFormulario::class)->recusar($request)) !== null) {
                return $retorno;
            }

            $twoFactor->rememberDestination(
                $request,
                'Esta ação pede uma nova confirmação. Digite o código do aplicativo para continuar.',
            );

            return redirect()->route('two-factor.challenge');
        }

        return $next($request);
    }
}
