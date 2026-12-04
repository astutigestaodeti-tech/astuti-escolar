<?php

namespace App\Http\Controllers;

use App\Academics\AgeGradePanelDisclosure;
use App\Academics\PedagogicalAccess;
use App\Academics\PedagogicalPanel;
use App\Academics\SchoolYearReference;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class PedagogicalPanelController extends Controller
{
    public function network(Request $request, string $municipio, PedagogicalPanel $panel): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        Gate::authorize('viewNetworkPanel', [School::class, $municipality]);

        return $this->render($request, $municipality, $panel, null, false);
    }

    public function school(Request $request, string $municipio, string $escola, PedagogicalPanel $panel, PedagogicalAccess $access): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        $manager = Gate::allows('viewNetworkPanel', [School::class, $municipality]);
        abort_unless($manager || $access->directs($request->user(), $municipality, $school), 403);

        $nominal = $request->boolean('nominal');
        abort_if($nominal && ! Gate::allows('viewEquity', [$school, $municipality]), 403);

        return $this->render($request, $municipality, $panel, $school, $nominal);
    }

    private function render(Request $request, $municipality, PedagogicalPanel $panel, ?School $school, bool $nominal): Response
    {
        $years = SchoolYear::query()->orderByDesc('year')->get();
        $input = $request->validate(['ano' => ['nullable', 'uuid']]);
        $reference = SchoolYearReference::select($years, $input['ano'] ?? null);
        $year = $reference->year;
        $data = $year === null ? null : app(AgeGradePanelDisclosure::class)->forView($panel->forYear($year, $school, $nominal), $school === null);
        $municipal = Gate::allows('viewNetworkPanel', [School::class, $municipality]);

        return response()->view('pedagogical.panel', compact('municipality', 'school', 'years', 'year', 'reference', 'data', 'nominal', 'municipal'))
            ->header('Cache-Control', 'private, no-store');
    }
}
