<?php

namespace App\Http\Controllers;

use App\Academics\SchoolYearReference;
use App\Audit\AuditTrail;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Reports\MonthlySecretariatReport;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class MonthlySecretariatReportController extends Controller
{
    public function index(Request $request, string $municipio, MonthlySecretariatReport $report): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        Gate::authorize('viewNetworkPanel', [School::class, $municipality]);
        $input = $request->validate(['mes' => ['nullable', 'date_format:Y-m'], 'ano' => ['nullable', 'string', 'max:36'], 'imprimir' => ['nullable', 'boolean']]);
        $month = Carbon::createFromFormat('!Y-m', $input['mes'] ?? today()->format('Y-m'));
        if ($month->gt(today())) {
            throw ValidationException::withMessages(['mes' => 'Selecione o mês atual ou um mês anterior.']);
        }
        // Competência civil e ano letivo são referências diferentes.
        $years = SchoolYear::query()->whereDate('start_date', '<=', $month->copy()->endOfMonth())
            ->whereDate('end_date', '>=', $month)->orderByDesc('year')->get();
        $selected = $input['ano'] ?? null;
        $requiresSelection = $years->count() > 1 || $years->contains(
            fn (SchoolYear $candidate): bool => $candidate->start_date->year !== $candidate->end_date->year
                || (int) $candidate->year !== $month->year
        );
        $year = $selected !== null ? $years->firstWhere('id', $selected)
            : ($requiresSelection ? null : $years->first());
        $reference = SchoolYearReference::forYear($year);
        $selectionWarning = match (true) {
            $years->isEmpty() => 'Nenhum calendário letivo abrange esta competência. Selecione outro mês.',
            $selected !== null && $year === null => 'O ano letivo escolhido não abrange esta competência. Selecione um ano disponível.',
            $year === null => 'Selecione o ano letivo da competência. Os dados de anos diferentes não serão somados.',
            default => null,
        };
        $data = $year === null ? null : $report->forMonth($year, $month);

        app(AuditTrail::class)->record('tenant', 'secretariat.monthly_report.viewed');

        $print = $request->boolean('imprimir') && $data !== null;

        return response()->view($print ? 'reports.secretariat-monthly-print' : 'reports.secretariat-monthly', compact('municipality', 'month', 'year', 'data', 'years', 'selected', 'reference', 'selectionWarning', 'print'))
            ->header('Cache-Control', 'no-store, private');
    }
}
