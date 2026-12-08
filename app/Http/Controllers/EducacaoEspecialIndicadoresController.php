<?php

namespace App\Http\Controllers;

use App\EducacaoEspecial\LeituraProtegidaEducacaoEspecial;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class EducacaoEspecialIndicadoresController extends Controller
{
    public function network(Request $request, string $municipio, LeituraProtegidaEducacaoEspecial $leitura): Response
    {
        return $this->indicadores($request, $leitura, null);
    }

    public function school(Request $request, string $municipio, string $escola, LeituraProtegidaEducacaoEspecial $leitura): Response
    {
        return $this->indicadores($request, $leitura, $escola);
    }

    private function indicadores(Request $request, LeituraProtegidaEducacaoEspecial $leitura, ?string $escola): Response
    {
        $consulta = $leitura->consultar($request, $escola);
        $municipality = $request->attributes->get('astuti.municipality');
        $params = ['municipio' => $municipality->slug];
        if ($escola !== null) {
            $params['escola'] = $escola;
        }
        $url = route($escola === null ? 'special-education.indicators' : 'school.special-education.indicators', $params);
        $retorno = route($escola === null ? 'schools.index' : 'schools.show', $params);
        $view = $consulta['imprimir'] ? 'educacao-especial.indicadores-print' : 'educacao-especial.indicadores';

        return response()->view($view, compact('municipality', 'consulta', 'url', 'retorno'))
            ->header('Cache-Control', 'private, no-store');
    }
}
