<?php

namespace App\Http\Controllers;

use App\Audit\AuditTrail;
use App\Developer\AgentAccess;
use App\Developer\UpdateLog;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Support\SystemInfo;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class DeveloperAgentController extends Controller
{
    public function index(Request $request): Response
    {
        if ($denied = $this->authorizeRead($request, false)) {
            return $denied;
        }

        return $this->privateResponse(response()->view('developer.agent', $this->data($request)));
    }

    public function snapshot(Request $request): Response
    {
        if ($denied = $this->authorizeRead($request, true)) {
            return $denied;
        }

        $data = $this->data($request);

        return $this->privateResponse(response()->json([
            'html' => view('developer.partials.agent-history', $data)->render(),
            'available' => $data['versao']['commit'] !== null,
            'stale' => false,
        ]));
    }

    private function authorizeRead(Request $request, bool $json): ?Response
    {
        $user = $request->user()?->fresh();
        if (! app(AgentAccess::class)->allows($user)) {
            return $this->privateResponse(response('Acesso não autorizado.', 403));
        }

        $twoFactor = app(TwoFactorSession::class);
        if (! $twoFactor->isVerifiedWithoutBypass($request, $user)) {
            if ($json) {
                return $this->privateResponse(response()->json(['message' => 'Confirme o segundo fator novamente.'], 403));
            }

            $twoFactor->rememberDestination($request, 'A aba Agente exige confirmação real do segundo fator.');

            return $this->privateResponse(redirect()->route('two-factor.challenge'));
        }

        try {
            app(AuditTrail::class)->record(
                'platform',
                $json ? 'developer.agent.snapshot' : 'developer.agent.view',
                User::class,
                (string) $user->getKey(),
            );
        } catch (Throwable $exception) {
            report($exception);

            return $this->privateResponse(response('Auditoria temporariamente indisponível.', 503));
        }

        return null;
    }

    private function data(Request $request): array
    {
        // AU-036 e AU-037: a implantação automática foi desligada; o console
        // mostra a versão instalada e as atualizações feitas pelo script atual.
        $entries = app(UpdateLog::class)->read();
        $result = $request->query('resultado');
        $result = is_string($result) && in_array($result, ['ok', 'falha'], true) ? $result : '';
        if ($result !== '') {
            $entries = array_values(array_filter($entries, static fn (array $entry): bool => $entry['result'] === $result));
        }
        $total = count($entries);
        $pages = max(1, (int) ceil($total / 20));
        $requested = $request->query('page');
        $page = is_string($requested) && ctype_digit($requested) ? min($pages, max(1, (int) $requested)) : 1;

        return [
            'municipality' => $request->attributes->get('astuti.municipality'),
            'versao' => SystemInfo::version(),
            'entries' => array_slice($entries, ($page - 1) * 20, 20),
            'resultado' => $result,
            'total' => $total,
            'pages' => $pages,
            'page' => $page,
        ];
    }

    private function privateResponse(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
