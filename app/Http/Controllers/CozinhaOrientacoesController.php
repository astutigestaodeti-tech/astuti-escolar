<?php

namespace App\Http\Controllers;

use App\AlimentacaoEscolar\CozinhaAccess;
use App\AlimentacaoEscolar\LeituraOperacionalCozinha;
use App\Models\Tenant\School;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class CozinhaOrientacoesController extends Controller
{
    public function school(Request $request, string $municipio, string $escola, LeituraOperacionalCozinha $leitura): Response
    {
        // Não aceitar data, ano, escola ou filtros de aluno pela query.
        abort_unless(array_diff(array_keys($request->query()), ['imprimir']) === [], 422);
        abort_if($request->query->has('imprimir') && $request->query('imprimir') !== '1', 422);
        $consulta = $leitura->consultar($request, $escola);
        $url = route('school.meals.operational', ['municipio' => $municipio, 'escola' => $escola]);
        $seconds = $leitura->remainingSeconds($request);
        $imprimir = $request->query('imprimir') === '1';

        $municipality = $request->attributes->get('astuti.municipality');
        $escolaDocumento = $imprimir ? School::query()->where('status', 'active')->findOrFail($escola) : null;

        return $this->protectedResponse(response()->view($imprimir ? 'alimentacao.cozinha-operacional-print' : 'alimentacao.cozinha-operacional',
            compact('consulta', 'url', 'seconds', 'imprimir', 'municipality', 'escolaDocumento')));
    }

    public function units(Request $request, string $municipio, CozinhaAccess $access): Response
    {
        $context = app(TenantContext::class)->current();
        $municipality = $context?->fresh();
        $actor = $request->user()?->fresh();
        abort_unless($municipality !== null && $municipality->status === 'active' && $municipality->db_key === $context->db_key
            && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $actor !== null && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);
        abort_unless($request->query() === [], 422);
        $ids = $access->kitchenSchoolIds($actor, $municipality);
        abort_if($ids === [], 403);
        $schools = School::query()->whereIn('id', $ids)->where('status', 'active')->orderBy('name')->orderBy('id')->get(['id', 'name']);
        $actor = $actor->fresh();
        $municipality = $municipality->fresh();
        abort_unless($actor !== null && $municipality !== null && $municipality->db_key === $context->db_key
            && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor)
            && $access->kitchenSchoolIds($actor, $municipality) === $ids, 403);

        return $this->protectedResponse(response()->view('alimentacao.cozinha-unidades', compact('municipio', 'schools', 'municipality')));
    }

    private function protectedResponse(Response $response): Response
    {
        return $response->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Pragma', 'no-cache')->header('Referrer-Policy', 'no-referrer')
            ->header('X-Content-Type-Options', 'nosniff');
    }
}
