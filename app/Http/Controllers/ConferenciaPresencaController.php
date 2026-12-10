<?php

namespace App\Http\Controllers;

use App\Academics\SchoolYearReference;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Presenca\LeituraPresenca;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class ConferenciaPresencaController extends Controller
{
    private const PRIVADO = ['Cache-Control' => 'private, no-store, max-age=0'];

    public function index(Request $request, string $municipio, LeituraPresenca $leitura): Response
    {
        // A lista de escolas já exige o Gate e confirmação real do operador.
        $escolas = $leitura->escolas($request);
        $municipality = $request->attributes->get('astuti.municipality');
        $rede = Gate::allows('operatePresenca', [School::class, $municipality]);
        $escola = $request->query('escola');
        abort_unless($escola === null || is_string($escola), 422);
        if ($escola === null) {
            $escola = $rede ? 'rede' : ($escolas[0]['id'] ?? null);
        }
        if ($escola === 'rede') {
            abort_unless($rede, 403);
        } elseif ($escola !== null) {
            abort_unless(in_array($escola, array_column($escolas, 'id'), true), 403);
        }

        // Somente metadados do ano letivo para selecionar a consulta.
        $anos = SchoolYear::query()->orderByDesc('year')->get(['id', 'year', 'status', 'start_date', 'end_date']);
        $exercicio = $request->query('exercicio');
        abort_unless($exercicio === null || (is_string($exercicio) && preg_match('/\A[0-9]{4}\z/D', $exercicio) === 1), 422);
        $referencia = SchoolYearReference::select($anos, $exercicio === null ? null : (int) $exercicio, byNumber: true);
        $ano = $referencia->year?->year;
        $p = $request->query('periodo');
        abort_unless($p === null || (is_string($p) && in_array($p, ['1', '2', '3', '4', '5'], true)), 422);
        // P1 é apenas a seleção inicial da interface; nunca uma data federal.
        $periodo = $p === null ? 1 : (int) $p;
        $imprimir = $request->query('imprimir');
        abort_unless($imprimir === null || $imprimir === '1', 422);

        $dados = $ano === null || $escola === null ? null : $leitura->para($request, $ano, $periodo, $escola === 'rede' ? null : $escola);
        $tituloEscopo = $escola === 'rede' ? 'Rede municipal' : (collect($escolas)->firstWhere('id', $escola)['nome'] ?? 'Nenhuma escola disponível');
        $emissao = now()->format('d/m/Y H:i');
        $parametros = ['municipio' => $municipality->slug, 'exercicio' => $ano, 'periodo' => $periodo, 'escola' => $escola];

        $escolaDocumento = $imprimir === '1' && $escola !== null && $escola !== 'rede'
            ? School::query()->where('status', 'active')->findOrFail($escola) : null;

        return response()->view($imprimir === '1' ? 'presence.conference-print' : 'presence.conference', compact(
            'municipality', 'escolas', 'rede', 'escola', 'anos', 'ano', 'referencia', 'periodo', 'dados', 'tituloEscopo', 'emissao', 'parametros', 'escolaDocumento'
        ), 200, self::PRIVADO);
    }
}
