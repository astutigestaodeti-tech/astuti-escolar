<?php

namespace App\Http\Controllers;

use App\Academics\GradeAccess;
use App\Models\Tenant\SchoolYear;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class AcademicYearNavigationController extends Controller
{
    public function periods(Request $request): Response|RedirectResponse
    {
        return $this->choose($request, 'academic.periods.index', 'Períodos avaliativos');
    }

    public function policy(Request $request): Response|RedirectResponse
    {
        return $this->choose($request, 'academic.assessment-policy.index', 'Política de avaliação');
    }

    public function matrix(Request $request): Response|RedirectResponse
    {
        return $this->choose($request, 'academic.curriculum-matrix.index', 'Matriz curricular');
    }

    private function choose(Request $request, string $destination, string $title): Response|RedirectResponse
    {
        $municipality = $request->attributes->get('astuti.municipality');
        abort_unless(app(GradeAccess::class)->isMunicipalManager($request->user(), $municipality), 403);
        $years = SchoolYear::query()->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'planned' THEN 1 ELSE 2 END")
            ->orderByDesc('year')->get();
        $active = $years->where('status', 'active');
        if ($active->count() === 1) {
            return redirect()->route($destination, ['municipio' => $municipality->slug, 'ano' => $active->first()->id]);
        }

        return response()->view('academics.year-navigation', compact('municipality', 'years', 'destination', 'title'))
            ->header('Cache-Control', 'private, no-store');
    }
}
