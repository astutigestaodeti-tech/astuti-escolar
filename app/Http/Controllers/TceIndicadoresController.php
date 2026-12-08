<?php

namespace App\Http\Controllers;

use App\Tce\LeituraProtegidaTce;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class TceIndicadoresController extends Controller
{
    public function index(Request $request, string $municipio, LeituraProtegidaTce $leitura): Response
    {
        $consulta = $leitura->consultar($request);
        $municipality = $request->attributes->get('astuti.municipality');
        $params = ['municipio' => $municipality->slug];
        $url = route('tce.indicators', $params);
        $retorno = route('network.panel.index', $params);
        $view = $consulta['imprimir'] ? 'tce.indicadores-print' : 'tce.indicadores';

        return response()->view($view, compact('municipality', 'consulta', 'url', 'retorno'))
            ->header('Cache-Control', 'private, no-store');
    }
}
