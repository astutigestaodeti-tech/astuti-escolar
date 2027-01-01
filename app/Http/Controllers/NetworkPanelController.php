<?php

namespace App\Http\Controllers;

use App\Academics\AnnualSchoolCounts;
use App\Academics\SchoolYearReference;
use App\Attendance\SchoolAbsenceAlerts;
use App\Audit\AuditTrail;
use App\Auth\WaitlistAccess;
use App\Calendar\SchoolCalendar;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Schools\TodayAtSchool;
use App\Students\RegistrationPendencies;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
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
            'ano' => ['nullable', 'uuid'],
            'ordenar' => ['nullable', Rule::in(['alertas', 'nome', 'pendencias'])],
            'imprimir' => ['nullable', 'boolean'],
        ]);
        $order = $validated['ordenar'] ?? 'alertas';
        $years = SchoolYear::query()->orderByDesc('year')->get();
        $todayReference = SchoolYearReference::current();
        $reference = isset($validated['ano']) ? SchoolYearReference::select($years, $validated['ano']) : $todayReference;
        $year = $reference->year;
        $todayYear = $todayReference->year;
        $offering = app(WaitlistAccess::class)->offeringSchoolIds();

        $schools = School::query()->where('status', 'active')->orderBy('name')->get(['id', 'name', 'latitude', 'longitude']);
        $annual = app(AnnualSchoolCounts::class)->forSchools($schools->pluck('id'), $year);
        $rows = $schools->map(function (School $school) use ($year, $alerts, $pendencies, $calendar, $todayYear, $offering, $annual): array {
            $counts = $annual[$school->id];

            $pending = $pendencies->summary($pendencies->forSchool($school));
            $plannedDays = $year === null ? null : $calendar->plannedDays($year, $calendar->entries($year->id, $school->id));

            return [
                'school' => $school,
                'today' => app(TodayAtSchool::class)->forSchool($school, $todayYear, today(), null, $pending,
                    in_array($school->id, $offering, true), true),
                ...$counts,
                'alerts' => $alerts->alertCount($school, $year, today()),
                'pendencies' => $pending['withPendencies'],
                // Urgentes: sem responsável, possível cadastro repetido ou sem turma.
                'urgent' => $pending['byType']['responsavel'] + $pending['byType']['repetido'] + $pending['byType']['turma'],
                'repeated' => $pending['byType']['repetido'],
                'without_guardian' => $pending['byType']['responsavel'],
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
            'enrollments' => $rows->sum('enrollments'),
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

        $attention = $this->attention($rows, $municipality->slug, $year);

        // A auditoria guarda apenas que houve consulta ao painel, sem dados pessoais.
        app(AuditTrail::class)->record('tenant', 'network.panel.viewed');

        return response()->view($request->boolean('imprimir') ? 'network.panel-print' : 'network.panel', [
            'municipality' => $municipality,
            'rows' => $rows,
            'totals' => $totals,
            'year' => $year,
            'reference' => $reference,
            'years' => $years,
            'todayReference' => $todayReference,
            'order' => $order,
            'attention' => $attention,
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * "Precisa de atenção": até 5 pendências da rede, da mais urgente para a menos urgente.
     * Quando só uma escola tem a pendência, o atalho abre a lista daquela escola; quando
     * são várias, abre a tabela das escolas já ordenada pela pendência.
     *
     * @return list<array{rotulo: string, total: int, tom: string, detalhe: string, url: string}>
     */
    private function attention(Collection $rows, string $slug, ?SchoolYear $year): array
    {
        $tipos = [
            ['alerts', 'Alertas de faltas', 'vermelho', 'alertas', 'school.absences.index', true],
            ['without_guardian', 'Alunos sem responsável', 'vermelho', 'pendencias', 'school.pendencies.index', false],
            ['repeated', 'Possíveis cadastros repetidos', 'ouro', 'pendencias', 'school.pendencies.index', false],
            ['without_route', 'Transporte sem rota', 'ouro', 'alertas', 'school.transport.routes.index', false],
            ['calendar', 'Calendário abaixo de 200 dias', 'ouro', 'alertas', 'school.calendar.index', true],
            ['pendencies', 'Cadastros com pendência', 'ouro', 'pendencias', 'school.pendencies.index', false],
            ['unmapped', 'Escola sem localização no mapa', 'neutro', 'nome', 'schools.geo.edit', false],
        ];
        $itens = [];
        foreach ($tipos as [$chave, $rotulo, $tom, $ordem, $rota, $comAno]) {
            $valor = fn (array $row): int => match ($chave) {
                'calendar' => $row['planned_days'] !== null && $row['planned_days'] < 200 ? 1 : 0,
                'unmapped' => $row['mapped'] ? 0 : 1,
                default => (int) $row[$chave],
            };
            $escolas = $rows->filter(fn (array $row): bool => $valor($row) > 0)->values();
            if ($escolas->isEmpty()) {
                continue;
            }
            $total = $escolas->sum($valor);
            if ($escolas->count() === 1) {
                $params = ['municipio' => $slug, 'escola' => $escolas[0]['school']->id];
                if ($comAno && $year !== null) {
                    $params['ano'] = $year->id;
                }
                $url = route($rota, $params);
                $detalhe = $escolas[0]['school']->name;
            } else {
                $url = route('network.panel.index', array_filter(['municipio' => $slug, 'ano' => $year?->id, 'ordenar' => $ordem])).'#escolas-da-rede';
                $detalhe = 'Em '.$escolas->count().' escolas';
            }
            $itens[] = ['rotulo' => $rotulo, 'total' => $total, 'tom' => $tom, 'detalhe' => $detalhe, 'url' => $url];
        }

        return array_slice($itens, 0, 5);
    }
}
