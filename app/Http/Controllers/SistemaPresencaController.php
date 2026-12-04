<?php

namespace App\Http\Controllers;

use App\Academics\SchoolYearReference;
use App\Attendance\SistemaPresenca;
use App\Audit\AuditTrail;
use App\Models\Tenant\PresenceRegistration;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Frequência para o Sistema Presença (Bolsa Família). Lista de todos os
 * alunos de 4 a 17 anos com a frequência de cada mês do período; o operador
 * cruza com a lista de beneficiários do próprio Presença, registra lá o
 * motivo e marca aqui o que já lançou.
 */
class SistemaPresencaController extends Controller
{
    public function __construct(private readonly SistemaPresenca $presenca) {}

    public function network(Request $request, string $municipio): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        Gate::authorize('viewNetworkPanel', [School::class, $municipality]);
        $years = SchoolYear::query()->orderByDesc('year')->get();
        $selected = $request->validate(['ano' => ['nullable', 'uuid']])['ano'] ?? null;
        $reference = SchoolYearReference::select($years, $selected);
        $ano = $reference->year;
        $periodo = $this->periodo($request, $ano);
        $escolas = School::query()->where('status', 'active')->orderBy('name')->get();
        $linhas = $ano === null ? collect() : $this->presenca->para($escolas->pluck('id')->all(), $ano, $periodo);

        $resumo = $escolas->map(function (School $escola) use ($linhas): array {
            $lista = collect($linhas->get($escola->id, []));

            return [
                'escola' => $escola,
                'total' => $lista->count(),
                'abaixo' => $lista->where('situacao', SistemaPresenca::ABAIXO)->count(),
                'sem' => $lista->where('situacao', SistemaPresenca::SEM_CHAMADA)->count(),
                'pendentes' => $lista->where('situacao', SistemaPresenca::PENDENTE)->count(),
                'revisar' => $lista->where('revisar', true)->count(),
                'lancados' => $lista->whereNotNull('lancado')->where('revisar', false)->count(),
            ];
        });

        $alunosUnicos = $linhas->flatten(1)->pluck('aluno')->unique()->count();
        $registros = $linhas->flatten(1);
        $totaisMes = [];
        foreach (SistemaPresenca::PERIODOS[$periodo] as $mes) {
            $totaisMes[$mes] = ['presencas' => $registros->sum(fn ($linha) => $linha['meses'][$mes]['presencas']),
                'marcas' => $registros->sum(fn ($linha) => $linha['meses'][$mes]['aulas'])];
        }

        return response()->view('presence.network', compact('municipality', 'ano', 'years', 'reference', 'periodo', 'resumo', 'alunosUnicos', 'totaisMes'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function school(Request $request, string $municipio, string $escola): Response
    {
        [$municipality, $school] = $this->authorizedSchool($request, $escola);
        $years = SchoolYear::query()->orderByDesc('year')->get();
        $selected = $request->validate(['ano' => ['nullable', 'uuid']])['ano'] ?? null;
        $reference = SchoolYearReference::select($years, $selected);
        $ano = $reference->year;
        $periodo = $this->periodo($request, $ano);
        $canMark = $reference->type === SchoolYearReference::CURRENT
            && $ano?->id === SchoolYearReference::current()->year?->id;
        $filtro = $request->validate(['situacao' => ['nullable', Rule::in(array_keys(SistemaPresenca::SITUACOES))]])['situacao'] ?? null;
        $busca = mb_substr(trim((string) $request->query('busca', '')), 0, 120);
        $todas = $ano === null ? [] : ($this->presenca->para([$school->id], $ano, $periodo)->get($school->id) ?? []);
        $linhas = collect($todas)
            ->when($filtro, fn ($c) => $c->where('situacao', $filtro))
            ->when($busca !== '', fn ($c) => $c->filter(fn (array $l): bool => Str::contains(Str::lower(Str::ascii($l['nome'])), Str::lower(Str::ascii($busca)))))
            ->values();

        return response()->view('presence.school', [
            'municipality' => $municipality, 'school' => $school, 'ano' => $ano, 'periodo' => $periodo,
            'linhas' => $linhas, 'filtro' => $filtro, 'busca' => $busca,
            'years' => $years, 'reference' => $reference, 'canMark' => $canMark,
            'contagem' => collect($todas)->countBy('situacao'), 'total' => count($todas),
            'lancados' => collect($todas)->whereNotNull('lancado')->where('revisar', false)->count(),
            'revisar' => collect($todas)->where('revisar', true)->count(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function mark(Request $request, string $municipio, string $escola): RedirectResponse
    {
        [$municipality, $school] = $this->authorizedSchool($request, $escola);
        $avisoAno = 'A página está desatualizada. Confira o ano letivo exibido e tente novamente.';
        $data = $request->validate([
            'aluno' => ['required', 'uuid'],
            'ano_letivo' => ['bail', 'required', 'uuid'],
            'periodo' => ['required', 'integer', Rule::in(array_keys(SistemaPresenca::PERIODOS))],
            'lancado' => ['required', Rule::in(['0', '1'])],
            'source_hash' => ['nullable', 'string', 'size:64', 'regex:/\A[0-9a-f]{64}\z/'],
        ], [
            'ano_letivo.required' => $avisoAno,
            'ano_letivo.uuid' => $avisoAno,
            'ano_letivo.in' => $avisoAno,
        ]);
        DB::connection('tenant')->transaction(function () use ($school, $data, $request, $avisoAno): void {
            $year = SchoolYear::query()->sharedLock()->findOrFail($data['ano_letivo']);
            if ($year->status !== 'active') {
                throw ValidationException::withMessages([
                    'ano_letivo' => 'Não há ano letivo disponível para registrar o lançamento.',
                ]);
            }
            if ($year->start_date === null || $year->end_date === null
                || ! today()->betweenIncluded($year->start_date, $year->end_date)
                || SchoolYearReference::current()->year?->id !== $year->id) {
                throw ValidationException::withMessages(['ano_letivo' => $avisoAno]);
            }
            // Serializa marcações concorrentes mesmo quando ainda não há
            // linha de PresenceRegistration (a constraint continua valendo).
            Student::query()->whereHas('enrollments', fn ($q) => $q->where('school_id', $school->id)->where('school_year_id', $year->id))
                ->lockForUpdate()->findOrFail($data['aluno'], ['id']);
            $linha = collect($this->presenca->para([$school->id], $year, (int) $data['periodo'], $data['aluno'])->get($school->id, []))->first();
            abort_if($linha === null, 404);
            if ($data['lancado'] === '1' && isset($data['source_hash']) && ! hash_equals($linha['source_hash'], $data['source_hash'])) {
                throw ValidationException::withMessages(['source_hash' => 'A frequência mudou. Confira novamente os dados antes de confirmar o lançamento.']);
            }
            $registro = PresenceRegistration::query()->where('school_id', $school->id)->where('school_year_id', $year->id)
                ->where('student_id', $data['aluno'])->where('period', (int) $data['periodo'])->lockForUpdate()->first();
            $auditoria = app(AuditTrail::class);
            $fields = ['id', 'school_id', 'school_year_id', 'student_id', 'period'];
            if ($data['lancado'] === '1' && $registro === null) {
                $registro = PresenceRegistration::query()->create([
                    'id' => (string) Str::uuid(), 'school_id' => $school->id, 'school_year_id' => $year->id,
                    'student_id' => $data['aluno'], 'period' => (int) $data['periodo'],
                    'registered_by' => (string) $request->user()->getAuthIdentifier(), 'registered_at' => now(),
                ]);
                $auditoria->record('tenant', 'presence_registration.marked', PresenceRegistration::class, $registro->id, null,
                    [...$registro->only($fields), 'source_hash' => $linha['source_hash']]);
            } elseif ($data['lancado'] === '1' && $registro !== null && $linha['revisar']) {
                $registro->update(['registered_by' => (string) $request->user()->getAuthIdentifier(), 'registered_at' => now()]);
                $auditoria->record('tenant', 'presence_registration.remarked', PresenceRegistration::class, $registro->id, null,
                    [...$registro->only($fields), 'source_hash' => $linha['source_hash']]);
            } elseif ($data['lancado'] === '0' && $registro !== null) {
                $antes = $registro->only($fields);
                $registro->delete();
                $auditoria->record('tenant', 'presence_registration.unmarked', PresenceRegistration::class, $antes['id'], $antes, null);
            }
        }, 3);

        return redirect()->to(route('school.presence.index', [
            'municipio' => $municipality->slug, 'escola' => $school->id, 'periodo' => $data['periodo'],
            'situacao' => $request->input('situacao') ?: null,
            'busca' => mb_substr(trim((string) $request->input('busca', '')), 0, 120) ?: null,
            'ano' => $data['ano_letivo'],
        ]).'#aluno-'.$data['aluno']);
    }

    private function periodo(Request $request, ?SchoolYear $ano): int
    {
        $periodo = (int) $request->query('periodo', 0);
        if (isset(SistemaPresenca::PERIODOS[$periodo])) {
            return $periodo;
        }
        $hoje = CarbonImmutable::today();

        return $ano !== null && $hoje->year > $ano->year ? 5 : SistemaPresenca::periodoDe($hoje);
    }

    /** @return array{0: mixed, 1: School} */
    private function authorizedSchool(Request $request, string $escola): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        Gate::authorize('manageStudents', [$school, $municipality]);

        return [$municipality, $school];
    }
}
