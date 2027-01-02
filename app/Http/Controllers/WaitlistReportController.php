<?php

namespace App\Http\Controllers;

use App\Audit\AuditTrail;
use App\Auth\WaitlistAccess;
use App\Models\Tenant\School;
use App\Models\Tenant\WaitlistRequest;
use App\Waitlist\StageCalculator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Relatórios da lista de espera: só números agregados, sem nome de criança nem de responsável.
 * Cada pedido conta uma vez, pela escola de 1ª opção (o pedido pode ter até 3 escolas).
 */
final class WaitlistReportController extends Controller
{
    public function index(Request $request, string $municipio, WaitlistAccess $access, StageCalculator $calculator): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        abort_unless($access->canView($request->user(), $municipality), 403);
        $visible = $access->visibleSchoolIds($request->user(), $municipality);
        $filters = $request->validate([
            'ano' => ['nullable', 'integer', 'between:2020,2100'],
            'escola' => ['nullable', 'uuid', Rule::in($visible)],
            'etapa' => ['nullable', Rule::in(array_keys(WaitlistRequest::STAGES))],
            'imprimir' => ['nullable', 'boolean'],
        ]);
        $year = (int) ($filters['ano'] ?? $calculator->cutoff()->year);
        $hoje = now('America/Sao_Paulo')->toDateString();

        // Um pedido, uma linha: a escola de 1ª opção dentro do escopo da conta.
        $base = DB::connection('tenant')->table('waitlist_requests as p')
            ->join('waitlist_preferences as pref', function ($join): void {
                $join->on('pref.waitlist_request_id', '=', 'p.id')->where('pref.preference_order', 1);
            })
            ->join('schools as s', 's.id', '=', 'pref.school_id')
            ->whereNull('p.deleted_at')->where('p.intake_year', $year)->whereIn('pref.school_id', $visible)
            ->when(isset($filters['escola']), fn ($q) => $q->where('pref.school_id', $filters['escola']))
            ->when(isset($filters['etapa']), fn ($q) => $q->where('p.stage', $filters['etapa']));

        $demanda = (clone $base)
            ->selectRaw("s.name AS escola, p.stage AS etapa,
                COUNT(*) FILTER (WHERE p.status = 'aguardando') AS aguardando,
                COUNT(*) FILTER (WHERE p.status = 'convocado') AS convocado,
                COUNT(*) FILTER (WHERE p.status = 'atendido') AS atendido,
                COUNT(*) FILTER (WHERE p.status = 'desistiu') AS desistiu,
                COUNT(*) AS total")
            ->groupBy('s.name', 'p.stage')->orderBy('s.name')->orderBy('p.stage')->get();

        $espera = (clone $base)->where('p.status', 'aguardando')
            // Data de hoje vem da aplicação (fuso de São Paulo), não do relógio do banco.
            ->selectRaw("p.stage AS etapa, COUNT(*) AS quantidade,
                ROUND(AVG(?::date - (p.requested_at AT TIME ZONE 'America/Sao_Paulo')::date)) AS media,
                MAX(?::date - (p.requested_at AT TIME ZONE 'America/Sao_Paulo')::date) AS maior,
                COUNT(*) FILTER (WHERE ?::date - (p.requested_at AT TIME ZONE 'America/Sao_Paulo')::date > 90) AS acima_90", [$hoje, $hoje, $hoje])
            ->groupBy('p.stage')->get()->keyBy('etapa');

        $convocacoes = (clone $base)->where('p.status', 'convocado')
            ->selectRaw('COUNT(*) AS total, COUNT(*) FILTER (WHERE p.call_deadline < ?) AS vencidas, COUNT(*) FILTER (WHERE p.call_deadline >= ?) AS no_prazo, COUNT(*) FILTER (WHERE p.call_deadline IS NULL) AS sem_prazo', [$hoje, $hoje])
            ->first();

        // Motivo da última mudança para "desistiu" de cada pedido desistente.
        $desistencias = (clone $base)->where('p.status', 'desistiu')
            ->joinSub(
                DB::connection('tenant')->table('waitlist_status_changes')
                    ->selectRaw('DISTINCT ON (waitlist_request_id) waitlist_request_id, reason_code')
                    ->where('new_status', 'desistiu')->orderBy('waitlist_request_id')->orderByDesc('changed_at'),
                'ultima', 'ultima.waitlist_request_id', '=', 'p.id')
            ->selectRaw("COALESCE(ultima.reason_code, 'sem_motivo') AS motivo, COUNT(*) AS quantidade")
            ->groupBy('ultima.reason_code')->orderByDesc('quantidade')->get();

        // Levantamento anual da demanda por creche (0 a 3 anos): Lei 14.851/2024, art. 2º.
        $creche = ['bercario', 'maternal_1', 'maternal_2'];
        $levantamento = (clone $base)->whereIn('p.stage', $creche)
            ->selectRaw("p.stage AS etapa, COUNT(*) AS manifestada,
                COUNT(*) FILTER (WHERE p.status IN ('aguardando', 'convocado')) AS nao_atendida,
                COUNT(*) FILTER (WHERE p.status = 'atendido') AS atendida")
            ->groupBy('p.stage')->get()->keyBy('etapa');

        // Para responder à Câmara e planejar vagas: quem ainda espera, por idade e por bairro.
        $abertos = (clone $base)->whereIn('p.status', ['aguardando', 'convocado']);
        $porIdade = (clone $abertos)
            ->selectRaw('LEAST(GREATEST(EXTRACT(YEAR FROM AGE(COALESCE(p.cutoff_date, CURRENT_DATE), p.birth_date))::int, 0), 6) AS idade, COUNT(*) AS quantidade')
            ->groupByRaw('1')->orderBy('idade')->get();
        $porBairro = (clone $abertos)
            ->selectRaw("COALESCE(NULLIF(BTRIM(p.address_district), ''), 'Bairro não informado') AS bairro, COUNT(*) AS quantidade")
            ->groupByRaw('1')->orderByDesc('quantidade')->orderBy('bairro')->get();

        app(AuditTrail::class)->record('tenant', 'waitlist.reports.viewed');
        $imprimir = (bool) ($filters['imprimir'] ?? false);

        return response()->view('waitlist.reports', [
            'municipality' => $municipality,
            'year' => $year,
            'filters' => $filters,
            'imprimir' => $imprimir,
            'schools' => School::query()->whereIn('id', $visible)->where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'stages' => WaitlistRequest::STAGES,
            'demanda' => $demanda,
            'espera' => $espera,
            'convocacoes' => $convocacoes,
            'desistencias' => $desistencias,
            'levantamento' => $levantamento,
            'porIdade' => $porIdade,
            'porBairro' => $porBairro,
            'creche' => $creche,
            'withdrawalReasons' => WaitlistRequest::WITHDRAWAL_REASONS,
        ])->header('Cache-Control', 'private, no-store');
    }
}
