<?php

namespace App\Http\Controllers;

use App\Academics\SchoolYearReference;
use App\Audit\AuditTrail;
use App\Educacenso\Leiaute;
use App\Educacenso\OpcoesDeCampo;
use App\Educacenso\Tabelas;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Quadro de servidores e lotação: servidores ativos por escola e cargo, turmas de cada
 * professor no ano, turmas sem professor e professores sem turma.
 */
final class StaffAllocationReportController extends Controller
{
    public function network(Request $request, string $municipio): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        Gate::authorize('viewNetworkPanel', [School::class, $municipality]);

        return $this->report($request, $municipality, School::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']), null);
    }

    public function school(Request $request, string $municipio, string $escola): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        Gate::authorize('manageStudents', [$school, $municipality]);

        return $this->report($request, $municipality, collect([$school]), $school);
    }

    private function report(Request $request, mixed $municipality, Collection $schools, ?School $school): Response
    {
        $years = SchoolYear::query()->orderByDesc('year')->get(['id', 'year', 'start_date', 'end_date', 'status']);
        $filters = $request->validate([
            'ano' => ['nullable', 'uuid', Rule::in($years->pluck('id')->all())],
            'escola' => ['nullable', 'uuid', Rule::in($schools->pluck('id')->all())],
            'cargo' => ['nullable', Rule::in(array_keys(SchoolStaffController::ROLES))],
            'busca' => ['nullable', 'string', 'max:120'],
            'imprimir' => ['nullable', 'boolean'],
        ]);
        $year = isset($filters['ano']) ? $years->firstWhere('id', $filters['ano']) : (SchoolYearReference::select($years)->year ?? SchoolYearReference::forReport($years));
        $schoolIds = $school !== null ? [$school->id] : (isset($filters['escola']) ? [$filters['escola']] : $schools->pluck('id')->all());
        $db = DB::connection('tenant');
        $employment = self::employmentLabels();

        // AU-020: a situação é a de hoje, limitada ao calendário do ano escolhido
        // (ano terminado usa o último dia; ano em preparação, o primeiro).
        $hoje = today()->toDateString();
        if ($year !== null && $year->end_date !== null && $hoje > (string) $year->end_date) {
            $hoje = Carbon::parse($year->end_date)->toDateString();
        } elseif ($year !== null && $year->start_date !== null && $hoje < (string) $year->start_date) {
            $hoje = Carbon::parse($year->start_date)->toDateString();
        }
        $assignments = $year === null ? collect() : $db->table('class_teacher_assignments as t')
            ->join('school_classes as c', 'c.id', '=', 't.school_class_id')
            ->leftJoin('curricular_components as cc', 'cc.id', '=', 't.curricular_component_id')
            ->leftJoin('class_teacher_assignment_census as tc', 'tc.assignment_id', '=', 't.id')
            ->where('c.school_year_id', $year->id)->whereIn('c.status', ['active', 'planned'])->whereIn('c.school_id', $schoolIds)
            ->where(fn ($q) => $q->whereNull('t.ends_on')->orWhere('t.ends_on', '>=', $hoje))
            ->select('t.staff_member_id', 't.school_class_id', 'c.name as turma', 't.is_main', 'tc.employment_status')
            ->selectRaw('COALESCE(cc.name, t.subject) AS componente')
            ->orderBy('c.name')->get();

        $busca = isset($filters['busca']) ? Str::of($filters['busca'])->ascii()->lower()->squish()->value() : '';
        $staff = $db->table('staff_members as m')->join('schools as s', 's.id', '=', 'm.school_id')
            ->whereNull('m.deleted_at')->where('m.status', 'active')->whereIn('m.school_id', $schoolIds)
            ->when(isset($filters['cargo']), fn ($q) => $q->where('m.role', $filters['cargo']))
            ->orderBy('s.name')->orderBy('m.full_name')
            ->get(['m.id', 'm.full_name', 'm.registration_number', 'm.role', 's.id as school_id', 's.name as escola'])
            ->filter(fn (object $m): bool => $busca === '' || str_contains(Str::of($m->full_name)->ascii()->lower()->value(), $busca))
            ->map(function (object $m) use ($assignments, $employment): object {
                $mine = $assignments->where('staff_member_id', $m->id);
                $m->turmas = $mine->map(fn (object $a): string => $a->turma.($a->componente ? ' ('.$a->componente.')' : ''))->unique()->values()->all();
                $m->quantidade_turmas = $mine->pluck('school_class_id')->unique()->count();
                $vinculo = $mine->pluck('employment_status')->filter()->first();
                $m->vinculo = $vinculo !== null ? ($employment[(int) $vinculo] ?? null) : null;

                return $m;
            })->values();

        $classesWithoutTeacher = $year === null ? collect() : $db->table('school_classes as c')->join('schools as s', 's.id', '=', 'c.school_id')
            ->where('c.school_year_id', $year->id)->whereIn('c.status', ['active', 'planned'])->whereIn('c.school_id', $schoolIds)
            ->whereNotIn('c.id', $assignments->pluck('school_class_id')->unique()->values()->all() ?: ['00000000-0000-0000-0000-000000000000'])
            ->selectRaw('EXISTS (SELECT 1 FROM class_teacher_assignments e WHERE e.school_class_id = c.id) AS encerrada')
            ->addSelect(['s.name as escola', 'c.name as turma', 'c.stage as etapa', 'c.shift as turno'])
            ->orderBy('s.name')->orderBy('c.name')->get();
        // Turma que já teve professor e cuja atribuição terminou não é turma sem professor.
        $classesEnded = $classesWithoutTeacher->filter(fn (object $c): bool => (bool) $c->encerrada)->values();
        $classesWithoutTeacher = $classesWithoutTeacher->reject(fn (object $c): bool => (bool) $c->encerrada)->values();

        $resumo = $staff->groupBy('escola')->map(fn (Collection $g): array => $g->countBy('role')->all() + ['total' => $g->count()]);

        app(AuditTrail::class)->record('tenant', 'reports.staff.viewed', School::class, $school?->id, null, [
            'ano' => $year?->year, 'quantidade' => $staff->count(),
        ], userId: $request->user()->id);

        return response()->view('reports.staff-allocation', [
            'municipality' => $municipality,
            'school' => $school,
            'schools' => $schools,
            'years' => $years,
            'year' => $year,
            'filters' => $filters,
            'staff' => $staff,
            'resumo' => $resumo,
            'classesWithoutTeacher' => $classesWithoutTeacher,
            'classesEnded' => $classesEnded,
            'referenceDate' => $year === null ? null : Carbon::parse($hoje),
            'roles' => SchoolStaffController::ROLES,
            'imprimir' => (bool) ($filters['imprimir'] ?? false),
        ])->header('Cache-Control', 'no-store, private');
    }

    /** @return array<int, string> Situação funcional do Educacenso (registro 50, campo 8). */
    private static function employmentLabels(): array
    {
        try {
            return OpcoesDeCampo::de(Leiaute::do(Tabelas::anoMaisRecente())->campo('50', 8));
        } catch (Throwable) {
            return [];
        }
    }
}
