<?php

namespace App\Http\Controllers;

use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Students\EnrollmentEligibility;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class EnrollmentDiagnosticsController extends Controller
{
    public function network(Request $request): Response
    {
        return $this->render($request, null);
    }

    public function school(Request $request, string $municipio, string $escola): Response
    {
        return $this->render($request, $escola);
    }

    private function render(Request $request, ?string $schoolId): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = $schoolId === null ? null : School::query()->findOrFail($schoolId);
        if ($school === null) {
            Gate::authorize('viewNetworkPanel', [School::class, $municipality]);
        } else {
            Gate::authorize('viewEnrollmentDiagnostics', [$school, $municipality]);
        }

        $filters = $request->validate([
            'ano' => ['nullable', 'uuid'],
            'tipo' => ['nullable', Rule::in(array_keys(EnrollmentEligibility::ISSUES))],
        ]);
        $scope = $school === null ? null : [$school->id];
        $years = SchoolYear::query()
            ->when($scope !== null, fn ($query) => $query->whereExists(fn ($sub) => $sub->selectRaw('1')
                ->from('student_enrollments as e')->whereColumn('e.school_year_id', 'school_years.id')
                ->whereIn('e.school_id', $scope)->whereNull('e.deleted_at')))
            ->orderByDesc('year')->get(['id', 'year']);
        $year = $filters['ano'] ?? null;
        abort_if($year !== null && ! $years->contains('id', $year), 404);
        $issue = $filters['tipo'] ?? null;
        $eligibility = app(EnrollmentEligibility::class);
        $rows = $eligibility->diagnostics($scope, $year, $issue)->paginate(25)->withQueryString();
        $counts = $eligibility->issueCounts($scope, $year);

        return response()->view('enrollments.diagnostics', [
            'municipality' => $municipality, 'school' => $school, 'years' => $years, 'year' => $year,
            'issue' => $issue, 'rows' => $rows, 'issues' => EnrollmentEligibility::ISSUES, 'counts' => $counts,
        ])->header('Cache-Control', 'private, no-store');
    }
}
