<?php

namespace App\Http\Controllers;

use App\BuscaAtiva\LeituraProtegidaBuscaAtiva;
use App\Models\Tenant\School;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class BuscaAtivaIndicadoresController extends Controller
{
    public function network(Request $request, string $municipio, LeituraProtegidaBuscaAtiva $leitura): Response
    {
        return $this->indicadores($request, $leitura, null);
    }

    public function school(Request $request, string $municipio, string $escola, LeituraProtegidaBuscaAtiva $leitura): Response
    {
        return $this->indicadores($request, $leitura, $escola);
    }

    private function indicadores(Request $request, LeituraProtegidaBuscaAtiva $leitura, ?string $escola): Response
    {
        $consulta = $leitura->consultar($request, $escola);
        $municipality = $request->attributes->get('astuti.municipality');
        $params = ['municipio' => $municipality->slug];
        if ($escola !== null) {
            $params['escola'] = $escola;
        }
        $url = route($escola === null ? 'active-search.indicators' : 'school.active-search.indicators', $params);
        $retorno = route($escola === null ? 'active-search.network' : 'school.active-search.index', [
            ...$params, 'ano' => $consulta['ano'],
        ]);
        $view = $consulta['imprimir'] ? 'busca-ativa.indicadores-print' : 'busca-ativa.indicadores';

        $escolaDocumento = $consulta['imprimir'] && $escola !== null ? School::query()->where('status', 'active')->findOrFail($escola) : null;

        return response()->view($view, compact('municipality', 'consulta', 'url', 'retorno', 'escolaDocumento'))
            ->header('Cache-Control', 'private, no-store');
    }
}
