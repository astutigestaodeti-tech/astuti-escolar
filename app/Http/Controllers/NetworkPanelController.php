<?php

namespace App\Http\Controllers;

use App\Academics\SchoolYearReference;
use App\Attendance\SchoolAbsenceAlerts;
use App\Audit\AuditTrail;
use App\Auth\WaitlistAccess;
use App\Calendar\SchoolCalendar;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentEnrollment;
use App\Schools\TodayAtSchool;
use App\Students\RegistrationPendencies;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Painel agregado da rede, exclusivo para o gestor municipal.
 *
 * Custo previsível por escola: indicadores existentes e Hoje na escola em
 * lotes; o resumo de cadastro é compartilhado entre os dois. O número de
 * consultas não cresce com a quantidade de alunos ou turmas.
 */
class NetworkPanelController extends Controller
{
    public function index(
        Request $request,
        string $municipio,
        SchoolAbsenceAlerts $alerts,
        RegistrationPendencies $pendencies,
        SchoolCalendar $calendar,
    ): Response {
        $municipality = $request->attributes->get('astuti.municipality');
        Gate::authorize('viewNetworkPanel', [School::class, $municipality]);

        $validated = $request->validate([
            'ordenar' => ['nullable', Rule::in(['alertas', 'nome', 'pendencias'])],
        ]);
        $order = $validated['ordenar'] ?? 'alertas';
        $reference = SchoolYearReference::current();
        $year = $reference->year;
        $todayYear = $year;
        $offering = app(WaitlistAccess::class)->offeringSchoolIds();

        $schools = School::query()->where('status', 'active')->orderBy('name')->get(['id', 'name', 'latitude', 'longitude']);
        $rows = $schools->map(function (School $school) use ($year, $alerts, $pendencies, $calendar, $todayYear, $offering): array {
            $activeStudents = StudentEnrollment::query()
                ->where('school_id', $school->id)->where('status', 'active')
                ->whereHas('student', fn (Builder $query) => $query->whereNull('deleted_at'))
                ->distinct()->count('student_id');

            $classes = SchoolClass::query()->where('school_id', $school->id)
                ->where('status', '!=', 'completed')
                ->when($year !== null, fn (Builder $query) => $query->where('school_year_id', $year->id))
                ->count();

            $transport = StudentEnrollment::query()
                ->where('school_id', $school->id)->where('status', 'active')
                ->where('transport_status', 'active')
                ->whereHas('student', fn (Builder $query) => $query->whereNull('deleted_at'))
                ->selectRaw("count(distinct student_id) as usuarios, count(distinct case when transport_route is null or btrim(transport_route) = '' then student_id end) as sem_rota")
                ->first();

            $pending = $pendencies->summary($pendencies->forSchool($school));
            $plannedDays = $year === null ? null : $calendar->plannedDays($year, $calendar->entries($year->id, $school->id));

            return [
                'school' => $school,
                'today' => app(TodayAtSchool::class)->forSchool($school, $todayYear, today(), null, $pending,
                    in_array($school->id, $offering, true), true),
                'students' => $activeStudents,
                'classes' => $classes,
                'alerts' => $alerts->alertCount($school, $year, today()),
                'pendencies' => $pending['withPendencies'],
                // Urgentes: sem responsável, possível cadastro repetido ou sem turma.
                'urgent' => $pending['byType']['responsavel'] + $pending['byType']['repetido'] + $pending['byType']['turma'],
                'repeated' => $pending['byType']['repetido'],
                'without_guardian' => $pending['byType']['responsavel'],
                'transport' => (int) ($transport?->usuarios ?? 0),
                'without_route' => (int) ($transport?->sem_rota ?? 0),
                'planned_days' => $plannedDays,
                'mapped' => $school->latitude !== null && $school->longitude !== null,
            ];
        });

        $rows = $rows->sort(function (array $a, array $b) use ($order): int {
            $primary = match ($order) {
                'nome' => 0,
                'pendencias' => $b['pendencies'] <=> $a['pendencies'],
                default => $b['alerts'] <=> $a['alerts'],
            };

            return $primary ?: strcmp(
                Str::lower(Str::ascii($a['school']->name)),
                Str::lower(Str::ascii($b['school']->name)),
            );
        })->values();

        $totals = [
            'schools' => $rows->count(),
            'students' => $rows->sum('students'),
            'classes' => $rows->sum('classes'),
            'alerts' => $rows->sum('alerts'),
            'pendencies' => $rows->sum('pendencies'),
            'repeated' => $rows->sum('repeated'),
            'without_guardian' => $rows->sum('without_guardian'),
            'transport' => $rows->sum('transport'),
            'without_route' => $rows->sum('without_route'),
            'calendar_below_minimum' => $rows->filter(fn (array $row): bool => $row['planned_days'] !== null && $row['planned_days'] < 200)->count(),
            'unmapped' => $rows->filter(fn (array $row): bool => ! $row['mapped'])->count(),
        ];

        // A auditoria guarda apenas que houve consulta ao painel, sem dados pessoais.
        app(AuditTrail::class)->record('tenant', 'network.panel.viewed');

        return response()->view('network.panel', [
            'municipality' => $municipality,
            'rows' => $rows,
            'totals' => $totals,
            'year' => $year,
            'reference' => $reference,
            'order' => $order,
        ])->header('Cache-Control', 'private, no-store');
    }
}
