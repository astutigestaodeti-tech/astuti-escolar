<?php

namespace App\Waitlist;

use App\Models\Tenant\WaitlistRequest;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Fila da lista de espera para publicação: por escola e etapa, na ordem de colocação,
 * com o turno desejado e o total de vagas da unidade (Lei 2.937/2019 de Santa Isabel,
 * art. 3º). Nunca traz nome nem nascimento da criança.
 */
final class WaitlistPublication
{
    public const OPEN_STATUSES = ['aguardando', 'convocado'];

    public const SHIFTS = ['manha' => 'Manhã', 'tarde' => 'Tarde', 'integral' => 'Integral'];

    /** Mesma ordem da fila interna: mais critérios comprovados, depois o pedido mais antigo. */
    public static function rankedQuery(array $visible): Builder
    {
        return DB::connection('tenant')->table('waitlist_requests as pedido')
            ->join('waitlist_preferences as pref', 'pref.waitlist_request_id', '=', 'pedido.id')
            ->join('schools as escola', 'escola.id', '=', 'pref.school_id')
            ->whereIn('pref.school_id', $visible)
            ->where('escola.status', 'active')
            ->whereNull('pedido.deleted_at')
            ->select([
                'pedido.id', 'pedido.protocol', 'pedido.child_name', 'pedido.guardian_name',
                'pedido.stage', 'pedido.intake_year', 'pedido.status', 'pedido.desired_shift',
                'pedido.priority_count', 'pedido.requested_at', 'pedido.call_deadline',
                'pref.school_id', 'pref.preference_order', 'escola.name as school_name',
            ])
            ->selectRaw("CASE WHEN pedido.status IN ('aguardando', 'convocado')
                THEN ROW_NUMBER() OVER (
                    PARTITION BY pref.school_id, pedido.intake_year, pedido.stage,
                        (pedido.status IN ('aguardando', 'convocado'))
                    ORDER BY pedido.priority_count DESC, pedido.requested_at, pedido.id
                ) ELSE NULL END AS queue_position");
    }

    /** @return array{groups: Collection, vacancies: array<string, int|null>} */
    public function forYear(array $visible, int $year, ?string $school = null, ?string $stage = null): array
    {
        $rows = DB::connection('tenant')->query()->fromSub(self::rankedQuery($visible), 'fila')
            ->where('fila.intake_year', $year)
            ->whereIn('fila.status', self::OPEN_STATUSES)
            ->when($school !== null, fn ($q) => $q->where('fila.school_id', $school))
            ->when($stage !== null, fn ($q) => $q->where('fila.stage', $stage))
            ->orderBy('fila.school_name')->orderBy('fila.stage')->orderBy('fila.queue_position')
            ->limit(5000)
            ->get(['fila.school_id', 'fila.school_name', 'fila.stage', 'fila.queue_position', 'fila.protocol',
                'fila.guardian_name', 'fila.requested_at', 'fila.status', 'fila.desired_shift']);

        return [
            'groups' => $rows->groupBy(fn ($row): string => $row->school_id.'|'.$row->stage),
            'vacancies' => $this->vacancies($rows->pluck('school_id')->unique()->values()->all(), $year),
        ];
    }

    /**
     * Total de vagas da unidade no ano de ingresso: soma da capacidade das turmas ativas.
     * Nulo quando a escola não tem turma com capacidade informada nesse ano.
     *
     * @return array<string, int|null>
     */
    public function vacancies(array $schoolIds, int $year): array
    {
        if ($schoolIds === []) {
            return [];
        }
        $totals = DB::connection('tenant')->table('school_classes as turma')
            ->join('school_years as ano', 'ano.id', '=', 'turma.school_year_id')
            ->whereIn('turma.school_id', $schoolIds)->where('turma.status', 'active')->where('ano.year', $year)
            ->whereNotNull('turma.capacity')
            ->groupBy('turma.school_id')
            ->selectRaw('turma.school_id, SUM(turma.capacity) AS total')
            ->pluck('total', 'turma.school_id');

        return collect($schoolIds)->mapWithKeys(fn (string $id): array => [$id => isset($totals[$id]) ? (int) $totals[$id] : null])->all();
    }

    public static function stageLabel(string $stage): string
    {
        return WaitlistRequest::STAGES[$stage] ?? $stage;
    }
}
