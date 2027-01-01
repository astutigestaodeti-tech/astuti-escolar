<?php

namespace App\Http\Controllers;

use App\Academics\SchoolYearReference;
use App\Audit\AuditTrail;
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

/**
 * Movimentação de alunos por período: matrículas novas, transferências recebidas e expedidas
 * dentro da rede, saídas da rede, abandono, óbito e conclusão. Serve ao fechamento do mês
 * e à situação do aluno no Censo Escolar.
 */
final class StudentMovementReportController extends Controller
{
    public const TYPES = [
        'nova' => 'Matrícula nova',
        'recebida' => 'Transferência recebida da rede',
        'expedida' => 'Transferência para outra escola da rede',
        'saiu' => 'Transferência para fora da rede',
        'abandono' => 'Abandono',
        'obito' => 'Óbito',
        'conclusao' => 'Conclusão',
    ];

    private const END_STATUS = [
        'transferred' => 'expedida',
        'left_network' => 'saiu',
        'abandoned' => 'abandono',
        'deceased' => 'obito',
        'completed' => 'conclusao',
    ];

    public function network(Request $request, string $municipio): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        Gate::authorize('viewNetworkPanel', [School::class, $municipality]);
        $schools = School::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']);

        return $this->report($request, $municipality, $schools, null);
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
            'de' => ['nullable', 'date_format:Y-m-d'],
            'ate' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:de'],
            'escola' => ['nullable', 'uuid', Rule::in($schools->pluck('id')->all())],
            'tipo' => ['nullable', Rule::in(array_keys(self::TYPES))],
            'busca' => ['nullable', 'string', 'max:120'],
            'imprimir' => ['nullable', 'boolean'],
        ], ['ate.after_or_equal' => 'A data final precisa ser igual ou depois da inicial.']);
        $year = isset($filters['ano']) ? $years->firstWhere('id', $filters['ano']) : SchoolYearReference::forReport($years);
        $from = $filters['de'] ?? $year?->start_date?->toDateString();
        $to = $filters['ate'] ?? SchoolYearReference::reportCutoff($year);
        $schoolIds = $school !== null ? [$school->id] : (isset($filters['escola']) ? [$filters['escola']] : $schools->pluck('id')->all());

        $rows = collect();
        if ($year !== null && $from !== null) {
            $base = fn () => DB::connection('tenant')->table('student_enrollments as e')
                ->join('students as a', 'a.id', '=', 'e.student_id')
                ->join('schools as s', 's.id', '=', 'e.school_id')
                ->leftJoin('school_classes as c', 'c.id', '=', 'e.school_class_id')
                ->where('e.school_year_id', $year->id)->whereIn('e.school_id', $schoolIds)
                ->whereNull('a.deleted_at')->whereNull('e.deleted_at');

            // Entradas: a matrícula começou no período. Vira "recebida" quando o aluno
            // saiu de outra escola da rede por transferência no mesmo ano.
            $entries = $base()->whereBetween('e.started_at', [$from, $to])
                ->selectRaw("e.started_at AS data, a.full_name AS aluno, s.name AS escola, c.name AS turma, c.stage AS etapa,
                    (SELECT s2.name FROM student_enrollments o JOIN schools s2 ON s2.id = o.school_id
                       WHERE o.student_id = e.student_id AND o.school_year_id = e.school_year_id AND o.id <> e.id
                         AND o.deleted_at IS NULL AND o.status = 'transferred' AND o.ended_at <= e.started_at
                       ORDER BY o.ended_at DESC LIMIT 1) AS origem")
                ->get()->map(fn (object $r): array => [
                    'data' => (string) $r->data, 'aluno' => $r->aluno, 'escola' => $r->escola, 'turma' => $r->turma, 'etapa' => $r->etapa,
                    'tipo' => $r->origem !== null ? 'recebida' : 'nova', 'detalhe' => $r->origem !== null ? 'Veio de '.$r->origem : null,
                ]);

            $exits = $base()->whereIn('e.status', array_keys(self::END_STATUS))->whereBetween('e.ended_at', [$from, $to])
                ->leftJoin('student_enrollment_destinations as d', 'd.enrollment_id', '=', 'e.id')
                ->selectRaw('e.ended_at AS data, e.status, a.full_name AS aluno, s.name AS escola, c.name AS turma, c.stage AS etapa, d.destination_name AS destino_externo,
                    (SELECT s2.name FROM student_enrollments n JOIN schools s2 ON s2.id = n.school_id
                       WHERE n.student_id = e.student_id AND n.school_year_id = e.school_year_id AND n.id <> e.id
                         AND n.deleted_at IS NULL AND n.started_at >= e.ended_at ORDER BY n.started_at LIMIT 1) AS destino_rede')
                ->get()->map(fn (object $r): array => [
                    'data' => (string) $r->data, 'aluno' => $r->aluno, 'escola' => $r->escola, 'turma' => $r->turma, 'etapa' => $r->etapa,
                    'tipo' => self::END_STATUS[$r->status],
                    'detalhe' => match ($r->status) {
                        'transferred' => $r->destino_rede !== null ? 'Foi para '.$r->destino_rede : null,
                        'left_network' => $r->destino_externo !== null ? 'Destino: '.$r->destino_externo : 'Destino não informado',
                        default => null,
                    },
                ]);

            $busca = isset($filters['busca']) ? Str::of($filters['busca'])->ascii()->lower()->squish()->value() : '';
            $rows = $entries->concat($exits)
                ->when(isset($filters['tipo']), fn ($c) => $c->where('tipo', $filters['tipo']))
                ->when($busca !== '', fn ($c) => $c->filter(fn (array $r): bool => str_contains(Str::of($r['aluno'])->ascii()->lower()->value(), $busca)))
                ->sortBy([['data', 'asc'], [fn (array $a, array $b): int => strcmp(Str::ascii($a['aluno']), Str::ascii($b['aluno']))]])
                ->values();
        }

        app(AuditTrail::class)->record('tenant', 'reports.movements.viewed', School::class, $school?->id, null, [
            'ano' => $year?->year, 'de' => $from, 'ate' => $to, 'quantidade' => $rows->count(),
        ], userId: $request->user()->id);

        return response()->view('reports.movements', [
            'municipality' => $municipality,
            'school' => $school,
            'schools' => $schools,
            'years' => $years,
            'year' => $year,
            'from' => $from,
            'to' => $to,
            'filters' => $filters,
            'rows' => $rows,
            'types' => self::TYPES,
            'imprimir' => (bool) ($filters['imprimir'] ?? false),
        ])->header('Cache-Control', 'no-store, private');
    }

    public static function formatDate(?string $date): string
    {
        return $date === null ? '-' : Carbon::parse($date)->format('d/m/Y');
    }
}
