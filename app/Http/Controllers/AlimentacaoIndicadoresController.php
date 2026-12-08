<?php

namespace App\Http\Controllers;

use App\AlimentacaoEscolar\LeituraProtegidaAlimentacao;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class AlimentacaoIndicadoresController extends Controller
{
    public function network(Request $request, string $municipio, LeituraProtegidaAlimentacao $leitura): Response
    {
        return $this->indicadores($request, $leitura, null);
    }

    public function school(Request $request, string $municipio, string $escola, LeituraProtegidaAlimentacao $leitura): Response
    {
        return $this->indicadores($request, $leitura, $escola);
    }

    private function indicadores(Request $request, LeituraProtegidaAlimentacao $leitura, ?string $escola): Response
    {
        $consulta = $leitura->consultar($request, $escola);
        $municipality = $request->attributes->get('astuti.municipality');
        $params = ['municipio' => $municipality->slug];
        if ($escola !== null) {
            $params['escola'] = $escola;
        }
        $url = route($escola === null ? 'meals.indicators' : 'school.meals.indicators', $params);
        $retorno = route($escola === null ? 'meals.report' : 'school.meals.report', [
            ...$params, 'mes' => substr($consulta['corte'], 0, 7),
        ]);
        $view = $consulta['imprimir'] ? 'alimentacao.indicadores-print' : 'alimentacao.indicadores';

        return response()->view($view, compact('municipality', 'consulta', 'url', 'retorno'))
            ->header('Cache-Control', 'private, no-store');
    }
}
