<?php

namespace App\Http\Middleware;

use App\Security\RetomadaFormulario;
use App\Security\RotasFormularioProtegido;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:{TILES}; font-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'; object-src 'none'";

    /** Só o servidor de mapas configurado pode entregar imagens além do próprio sistema. */
    private static function csp(): string
    {
        $host = parse_url((string) config('geo.tiles_url'), PHP_URL_HOST);
        $scheme = parse_url((string) config('geo.tiles_url'), PHP_URL_SCHEME);

        return str_replace('{TILES}', is_string($host) && $host !== '' && in_array($scheme, ['https', 'http'], true) ? ' '.$scheme.'://'.$host : '', self::CSP);
    }

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $acervo = $request->routeIs('school.students.archive.original');
        $protegida = RotasFormularioProtegido::protegida($request);
        $retomada = $request->attributes->get(RetomadaFormulario::FLASH) === true
            || ($request->hasSession() && $request->session()->has(RetomadaFormulario::FLASH));
        $segurancaConta = $request->routeIs('two-factor.*');
        if ($protegida || $retomada || $segurancaConta) {
            $response->headers->set('Pragma', 'no-cache');
        }
        if ($acervo || $protegida || $retomada || $segurancaConta || $request->routeIs('school.students.archive.index')) {
            $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        }
        $response->headers->set('Content-Security-Policy', $acervo
            ? "sandbox allow-downloads; default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'; object-src 'none'"
            : self::csp());
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', ($acervo || $protegida || $retomada || $segurancaConta) ? 'no-referrer' : 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        // HTTPS fora do próprio computador: produção e também a VPS de desenvolvimento publicada.
        $publicHost = ! in_array($request->getHost(), ['localhost', '127.0.0.1', '::1', '[::1]'], true)
            && ! str_ends_with($request->getHost(), '.localhost') && ! str_ends_with($request->getHost(), '.test');
        if ($request->isSecure() && (app()->environment('production') || $publicHost)) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        } else {
            $response->headers->remove('Strict-Transport-Security');
        }

        return $response;
    }
}
