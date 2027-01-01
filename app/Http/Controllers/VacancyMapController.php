<?php

namespace App\Http\Controllers;

use App\Academics\SchoolYearReference;
use App\Audit\AuditTrail;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\WaitlistRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Mapa de vagas: capacidade, matriculados e vagas livres de cada turma, por escola, etapa e turno,
 * ao lado de quantas crianças esperam na lista de espera (escola de 1ª opção) para a mesma etapa.
 * Só números e nomes de turmas: nenhum nome de aluno ou responsável.
 */
final class VacancyMapController extends Controller
{
    public function index(Request $request, string $municipio): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        Gate::authorize('viewNetworkPanel', [School::class, $municipality]);
        $years = SchoolYear::query()->orderByDesc('year')->get(['id', 'year', 'start_date', 'end_date', 'status']);
        $schools = School::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']);
        $filters = $request->validate([
            'ano' => ['nullable', 'uuid', Rule::in($years->pluck('id')->all())],
            'escola' => ['nullable', 'uuid', Rule::in($schools->pluck('id')->all())],
            'etapa' => ['nullable', 'string', 'max:120'],
            'turno' => ['nullable', 'string', 'max:40'],
            'situacao' => ['nullable', Rule::in(['com_vaga', 'lotadas', 'sem_capacidade'])],
            'imprimir' => ['nullable', 'boolean'],
        ]);
        $year = isset($filters['ano']) ? $years->firstWhere('id', $filters['ano']) : $this->defaultYear($years);

        $classes = collect();
        $waitlist = collect();
        $stages = [];
        $shifts = [];
        if ($year !== null) {
            $base = DB::connection('tenant')->table('school_classes as c')
                ->join('schools as s', 's.id', '=', 'c.school_id')
                ->where('s.status', 'active')->where('c.school_year_id', $year->id)->whereIn('c.status', ['active', 'planned']);
            $stages = (clone $base)->distinct()->orderBy('c.stage')->pluck('c.stage')->all();
            $shifts = (clone $base)->distinct()->orderBy('c.shift')->pluck('c.shift')->filter()->values()->all();
            $classes = (clone $base)
                ->when(isset($filters['escola']), fn ($q) => $q->where('c.school_id', $filters['escola']))
                ->when(isset($filters['etapa']), fn ($q) => $q->where('c.stage', $filters['etapa']))
                ->when(isset($filters['turno']), fn ($q) => $q->where('c.shift', $filters['turno']))
                ->selectRaw("c.id, c.school_id, s.name AS escola, c.name AS turma, c.stage AS etapa, c.shift AS turno, c.capacity AS capacidade,
                    (SELECT COUNT(DISTINCT e.student_id) FROM student_enrollments e WHERE e.school_class_id = c.id AND e.status = 'active') AS matriculados")
                ->orderBy('s.name')->orderBy('c.stage')->orderBy('c.shift')->orderBy('c.name')
                ->get()
                ->map(function (object $linha): object {
                    $linha->capacidade = $linha->capacidade === null ? null : (int) $linha->capacidade;
                    $linha->matriculados = (int) $linha->matriculados;
                    $linha->livres = $linha->capacidade === null ? null : $linha->capacidade - $linha->matriculados;
                    $linha->ocupacao = $linha->capacidade ? (int) round(100 * $linha->matriculados / $linha->capacidade) : null;
                    $linha->etapa_espera = self::waitlistStage((string) $linha->etapa);

                    return $linha;
                })
                ->filter(fn (object $linha): bool => match ($filters['situacao'] ?? null) {
                    'com_vaga' => $linha->livres !== null && $linha->livres > 0,
                    'lotadas' => $linha->livres !== null && $linha->livres <= 0,
                    'sem_capacidade' => $linha->capacidade === null,
                    default => true,
                })->values();

            // Crianças aguardando vaga, contadas uma vez pela escola de 1ª opção.
            $waitlist = DB::connection('tenant')->table('waitlist_requests as p')
                ->join('waitlist_preferences as pref', function ($join): void {
                    $join->on('pref.waitlist_request_id', '=', 'p.id')->where('pref.preference_order', 1);
                })
                ->join('schools as s', 's.id', '=', 'pref.school_id')
                ->whereNull('p.deleted_at')->where('p.intake_year', $year->year)->where('p.status', 'aguardando')->where('s.status', 'active')
                ->when(isset($filters['escola']), fn ($q) => $q->where('pref.school_id', $filters['escola']))
                ->selectRaw('pref.school_id, s.name AS escola, p.stage AS etapa, COUNT(*) AS aguardando')
                ->groupBy('pref.school_id', 's.name', 'p.stage')->orderBy('s.name')->orderBy('p.stage')->get();
        }

        // Lista de espera x vagas livres da mesma escola e etapa.
        $cruzamento = $waitlist->map(function (object $linha) use ($classes): object {
            $turmas = $classes->where('school_id', $linha->school_id)->where('etapa_espera', $linha->etapa);
            $linha->aguardando = (int) $linha->aguardando;
            $linha->livres = (int) $turmas->sum(fn (object $t): int => max(0, (int) $t->livres));
            $linha->turmas = $turmas->count();
            $linha->pode_chamar = min($linha->aguardando, $linha->livres);

            return $linha;
        })->filter(fn (object $linha): bool => ! isset($filters['etapa']) || $linha->turmas > 0)->values();

        app(AuditTrail::class)->record('tenant', 'reports.vacancies.viewed');

        return response()->view('reports.vacancy-map', [
            'municipality' => $municipality,
            'years' => $years,
            'year' => $year,
            'schools' => $schools,
            'stages' => $stages,
            'shifts' => $shifts,
            'filters' => $filters,
            'classes' => $classes,
            'porEscola' => $classes->groupBy('escola'),
            'cruzamento' => $cruzamento,
            'waitlistStages' => WaitlistRequest::STAGES,
            'imprimir' => (bool) ($filters['imprimir'] ?? false),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function defaultYear($years): ?SchoolYear
    {
        // Para vagas, vale o ano em andamento ou o próximo já aberto para matrícula.
        $reference = SchoolYearReference::select($years);

        return $reference->year ?? SchoolYearReference::forReport($years);
    }

    /** Etapa da lista de espera que corresponde à etapa da turma (ex.: "Maternal I" x "Maternal II"). */
    public static function waitlistStage(string $classStage): ?string
    {
        $texto = ' '.Str::of($classStage)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', ' ')->trim().' ';
        $texto = str_replace([' pre escola ', ' infantil '], [' pre ', ' '], $texto);
        foreach (WaitlistRequest::STAGES as $chave => $rotulo) {
            $alvo = Str::of($rotulo)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', ' ')->trim();
            if (str_contains($texto, ' '.$alvo.' ')) {
                return $chave;
            }
        }

        return null;
    }
}
