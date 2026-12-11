<?php

namespace App\Http\Controllers;

use App\Models\Tenant\School;
use App\Presenca\RelatorioPresencaPeriodo;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Relatório por período do Sistema Presença para a reunião intersetorial
 * com a Assistência Social. Só leitura: não guarda NIS nem beneficiário.
 */
class RelatorioPresencaController extends Controller
{
    public function __construct(private readonly RelatorioPresencaPeriodo $relatorio) {}

    public function network(Request $request, string $municipio): Response
    {
        return $this->relatorio->response($request, $request->attributes->get('astuti.municipality'));
    }

    public function school(Request $request, string $municipio, string $escola): Response
    {
        return $this->relatorio->response(
            $request,
            $request->attributes->get('astuti.municipality'),
            School::query()->findOrFail($escola),
        );
    }
}
