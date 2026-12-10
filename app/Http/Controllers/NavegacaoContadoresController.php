<?php

namespace App\Http\Controllers;

use App\Models\Platform\Municipality;
use App\Models\User;
use App\Navigation\CatalogoNavegacao;
use App\Navigation\ContadoresNavegacao;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class NavegacaoContadoresController extends Controller
{
    public function index(Request $request, CatalogoNavegacao $catalogo, ContadoresNavegacao $contadores): JsonResponse
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $actor = $request->user();
        abort_unless($municipality instanceof Municipality && $actor instanceof User && $actor->status === 'active', 403);

        // O mesmo catálogo autoriza as chaves, sem montar os atalhos
        // de escolha de escola nem aceitar filtros vindos do navegador.
        $nav = $catalogo->para($request, $municipality, somenteContadores: true);
        $schoolId = $request->route('escola');
        abort_if($schoolId !== null && $nav['escola'] === null, 403);
        $keys = collect($nav['menu'])->flatten(1)->pluck('contadorChave')->filter()->unique()->values()->all();
        // O catálogo só inclui marcadores com 2FA recente real. Se não
        // houver chave autorizada, nem sequer executar a agregação.
        $result = $contadores->positivos($keys, DB::connection('tenant'), $municipality, $actor, $schoolId,
            today('America/Sao_Paulo')->toDateString());

        return response()->json((object) $result, 200, [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
