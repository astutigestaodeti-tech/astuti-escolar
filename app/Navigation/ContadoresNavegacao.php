<?php

namespace App\Navigation;

use App\AlimentacaoEscolar\AutoridadeTecnicaPnae;
use App\AlimentacaoEscolar\CardapioVersionadoService;
use App\AlimentacaoEscolar\ExecucaoRefeicoesService;
use App\AlimentacaoEscolar\OrientacaoAlimentarService;
use App\BuscaAtiva\EpisodiosBuscaAtivaService;
use App\EducacaoEspecial\SessoesAeeService;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Gate;

/** Contagens agregadas, chamadas somente após a condição do item e 2FA recente. */
final class ContadoresNavegacao
{
    public const ROTULOS = [
        'episodios' => 'Prazos vencidos de episódios da busca ativa',
        'aee' => 'Sessões AEE de hoje sem registro',
        'orientacoes' => 'Orientações alimentares a confirmar',
        'refeicoes' => 'Ofertas centrais de hoje sem registro de execução',
    ];

    /**
     * Uma instrução de agregação, com subconsultas escalares apenas para
     * as chaves autorizadas pelo catálogo. Nenhuma hidratação nominal.
     */
    public function positivos(array $keys, Connection $db, Municipality $municipality, User $actor, ?string $schoolId, string $dia): array
    {
        $query = $db->query();
        $selected = [];
        foreach (array_unique($keys) as $key) {
            $count = match ($key) {
                'episodios' => $schoolId !== null || Gate::forUser($actor)->allows('viewNetworkPanel', [School::class, $municipality])
                    ? $this->episodios($db, $schoolId, $dia) : null,
                'aee' => $schoolId !== null || Gate::forUser($actor)->allows('viewNetworkPanel', [School::class, $municipality])
                    ? $this->aee($db, $schoolId, $dia) : null,
                'orientacoes' => $this->orientacoes($db, $municipality, $actor, $dia),
                'refeicoes' => $this->refeicoes($db, $municipality, $actor, $schoolId, $dia),
                'refeicoes_rede' => $schoolId === null ? null : $this->refeicoes($db, $municipality, $actor, null, $dia),
                default => null,
            };
            if ($count !== null) {
                $query->selectSub($count, $key);
                $selected[] = $key;
            }
        }
        if ($selected === []) {
            return [];
        }

        $row = $query->first();
        $result = [];
        foreach ($selected as $key) {
            $n = (int) $row->{$key};
            if ($n > 0) {
                $result[$key] = $n;
            }
        }

        return $result;
    }

    private function episodios(Connection $db, ?string $school, string $dia): Builder
    {
        $heads = $db->table(EpisodiosBuscaAtivaService::TABLE)->when($school !== null, fn ($q) => $q->where('school_id', $school))
            ->selectRaw('DISTINCT ON (episode_id) enrollment_id, school_id, school_year_id, event_code, due_on')
            ->orderBy('episode_id')->orderByDesc('revision');

        return $db->query()->fromSub($heads, 'h')->join('student_enrollments as e', 'e.id', '=', 'h.enrollment_id')
            ->join('students as p', 'p.id', '=', 'e.student_id')->join('school_years as y', 'y.id', '=', 'h.school_year_id')
            ->join('schools as s', 's.id', '=', 'h.school_id')->where('s.status', 'active')->whereNull('s.deleted_at')
            ->whereColumn('e.school_id', 'h.school_id')->whereColumn('e.school_year_id', 'h.school_year_id')
            ->whereNull('e.deleted_at')->whereNull('p.deleted_at')->whereNull('y.deleted_at')
            ->where('h.event_code', '<>', EpisodiosBuscaAtivaService::ENCERRAMENTO)->where('h.due_on', '<', $dia)->selectRaw('count(*)');
    }

    private function aee(Connection $db, ?string $school, string $dia): Builder
    {
        $heads = $db->table(SessoesAeeService::OFFERS)->when($school !== null, fn ($q) => $q->where('school_id', $school))->where('valid_from', '<=', $dia)
            ->selectRaw('DISTINCT ON (offer_id) offer_id, enrollment_id, school_id, school_year_id, active, valid_until, weekday')
            ->orderBy('offer_id')->orderByDesc('revision');

        return $db->query()->fromSub($heads, 'o')->join('student_enrollments as e', 'e.id', '=', 'o.enrollment_id')
            ->join('students as p', 'p.id', '=', 'e.student_id')->join('school_years as y', 'y.id', '=', 'o.school_year_id')
            ->join('schools as school', 'school.id', '=', 'o.school_id')->where('school.status', 'active')->whereNull('school.deleted_at')
            ->whereColumn('e.school_id', 'o.school_id')->whereColumn('e.school_year_id', 'o.school_year_id')
            ->whereNull('e.deleted_at')->whereNull('p.deleted_at')->whereNull('y.deleted_at')
            ->where('e.started_at', '<=', $dia)->where('y.start_date', '<=', $dia)->where('y.end_date', '>=', $dia)
            ->where(fn (Builder $q) => $q->whereNull('e.ended_at')->orWhere('e.ended_at', '>', $dia))
            ->where(fn (Builder $q) => $q->where('e.status', 'active')->orWhereNotNull('e.ended_at'))
            ->where(fn (Builder $q) => $q->whereNotNull('e.ended_at')->orWhereNotExists(fn (Builder $t) => $t->selectRaw('1')
                ->from('enrollment_transfer_links as t')->whereColumn('t.source_enrollment_id', 'e.id')))
            ->where('o.active', true)->where('o.valid_until', '>', $dia)->where('o.weekday', (int) date('N', strtotime($dia)))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from(SessoesAeeService::SESSIONS.' as s')
                ->whereColumn('s.offer_id', 'o.offer_id')->where('s.session_on', $dia))->selectRaw('count(*)');
    }

    private function orientacoes(Connection $db, Municipality $municipality, User $actor, string $dia): Builder
    {
        $query = $db->table(OrientacaoAlimentarService::ORIENTATIONS.' as o')
            ->join('student_enrollments as e', function ($join): void {
                $join->on('e.id', '=', 'o.enrollment_id')->on('e.school_id', '=', 'o.school_id')
                    ->on('e.school_year_id', '=', 'o.school_year_id');
            })->join('school_years as year', 'year.id', '=', 'e.school_year_id')
            ->where('o.status', 'pending')->whereNull('o.valid_until')
            ->where('e.status', 'active')->whereNull('e.deleted_at')->whereNull('e.ended_at')->where('e.started_at', '<=', $dia)
            ->where('year.status', 'active')->whereNull('year.deleted_at')->where('year.start_date', '<=', $dia)->where('year.end_date', '>=', $dia)
            ->whereColumn('o.valid_from', '>=', 'e.started_at')->whereColumn('o.valid_from', '>=', 'year.start_date')->whereColumn('o.valid_from', '<=', 'year.end_date')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('schools as school')->whereColumn('school.id', 'e.school_id')
                ->where('school.status', 'active')->whereNull('school.deleted_at'))
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('students as person')->whereColumn('person.id', 'e.student_id')->whereNull('person.deleted_at'))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('enrollment_transfer_links as transfer')->whereColumn('transfer.source_enrollment_id', 'e.id'))
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from(OrientacaoAlimentarService::ITEMS.' as item')
                ->whereColumn('item.orientation_id', 'o.id')->whereColumn('item.school_id', 'o.school_id')
                ->whereColumn('item.enrollment_id', 'o.enrollment_id')->whereColumn('item.school_year_id', 'o.school_year_id'));

        return app(AutoridadeTecnicaPnae::class)->restrictConfirmationEntries($query, $db, $municipality, $actor, $dia)->selectRaw('count(*)');
    }

    private function refeicoes(Connection $db, Municipality $municipality, User $actor, ?string $schoolId, string $dia): Builder
    {
        $scope = $schoolId === null ? app(AutoridadeTecnicaPnae::class)->escopoExecucao($db, $municipality, $actor, $dia)
            : [$schoolId => array_keys(CardapioVersionadoService::CATEGORIAS)];
        $pairs = [];
        foreach ($scope as $id => $categories) {
            foreach ($categories as $code) {
                $pairs[] = ['school_id' => $id, 'category_code' => $code];
            }
        }
        $menus = CardapioVersionadoService::MENUS;
        $executions = ExecucaoRefeicoesService::TABLE;

        // A oferta central não prova demanda da unidade. Contar slots
        // vigentes sem fato de execução, sem multiplicar por alunos.
        return $db->query()->fromRaw("(
            WITH scope AS (
                SELECT * FROM jsonb_to_recordset(CAST(? AS jsonb)) AS x(school_id uuid, category_code integer)
            ), menus AS (
                SELECT DISTINCT ON (m.school_year_id, m.category_code) m.id, m.category_code, m.slots
                FROM {$menus} m JOIN school_years y ON y.id = m.school_year_id
                WHERE m.status = 'published' AND m.valid_from <= ? AND m.valid_until > ?
                  AND y.status = 'active' AND y.deleted_at IS NULL AND y.start_date <= ? AND y.end_date >= ?
                ORDER BY m.school_year_id, m.category_code, m.valid_from DESC, m.revision DESC
            )
            SELECT count(*) AS total FROM scope s JOIN menus m ON m.category_code = s.category_code
            CROSS JOIN LATERAL jsonb_array_elements(m.slots::jsonb) AS j(slot)
            WHERE j.slot->>'day' = ?
              AND NOT EXISTS (SELECT 1 FROM {$executions} e WHERE e.school_id = s.school_id
                AND e.menu_version_id = m.id AND e.service_on = CAST(? AS date) AND e.meal_code = CAST(j.slot->>'meal' AS integer))
            ) as refeicoes_pendentes", [json_encode($pairs, JSON_THROW_ON_ERROR), $dia, $dia, $dia, $dia, $dia, $dia])->select('total');
    }
}
