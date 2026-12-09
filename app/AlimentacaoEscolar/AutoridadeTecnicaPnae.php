<?php

namespace App\AlimentacaoEscolar;

use App\Academics\EnrollmentAllocationHistory;
use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class AutoridadeTecnicaPnae
{
    // Identidade profissional não concede autoridade técnica nem escopo escolar.
    public function hasIdentity(User $actor, Municipality $municipality): bool
    {
        return Gate::forUser($actor)->allows('confirmPnaeMealOrientation', [School::class, $municipality]);
    }

    // O chamador revalida identidade/contexto/2FA. Serviços de escrita
    // conservam as travas originais; este componente não abre transações.
    public function canManageCatalog(Connection $db, User $actor, string $today): bool
    {
        $rt = $db->table(AtribuicaoNutricionistaService::TABLE)->where('assignment_type', 1)
            ->where('direct_individual_employment', true)->where('valid_from', '<=', $today)
            ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>', $today))
            ->where('credential_valid_until', '>=', $today)->get(['user_id']);

        return $rt->count() === 1 && $rt->first()->user_id === $actor->id;
    }

    public function canConfirm(Connection $db, Municipality $municipality, User $actor, string $today, ?object $entry = null): bool
    {
        $assignments = $this->confirmationAssignments($db, $municipality, $actor, $today);
        foreach ($assignments as $assignment) {
            $type = (int) $assignment->assignment_type;
            if ($type === 1) {
                return true;
            }
            if (! in_array($type, [2, 3], true)) {
                continue;
            }
            if ($entry === null) {
                return true;
            }
            $schools = $db->table(AtribuicaoNutricionistaService::SCHOOLS)->where('assignment_id', $assignment->id);
            if ((clone $schools)->exists() && ! $schools->where('school_id', $entry->school_id)->exists()) {
                continue;
            }
            if ($type === 2 || $this->infantStage($db, $entry, $today)) {
                return true;
            }
        }

        return false;
    }

    /** Escopo técnico de porções coletivas, sem consultar vínculos nominais. */
    public function escopoExecucao(Connection $db, Municipality $municipality, User $actor, string $today): array
    {
        if (! $this->hasIdentity($actor, $municipality)) {
            return [];
        }
        $assignments = $this->confirmationAssignments($db, $municipality, $actor, $today);
        $scope = [];
        foreach ($assignments as $assignment) {
            $type = (int) $assignment->assignment_type;
            if (! in_array($type, [1, 2, 3], true)) {
                continue;
            }
            $schools = $db->table(AtribuicaoNutricionistaService::SCHOOLS)->where('assignment_id', $assignment->id)->pluck('school_id')->all();
            $active = School::query()->where('status', 'active')
                ->when($type !== 1 && $schools !== [], fn ($query) => $query->whereIn('id', $schools))
                ->orderBy('id')->pluck('id')->all();
            $categories = $type === 3 ? [1, 2] : array_keys(CardapioVersionadoService::CATEGORIAS);
            foreach ($active as $id) {
                $scope[$id] = array_values(array_unique([...($scope[$id] ?? []), ...$categories]));
                sort($scope[$id]);
            }
        }
        ksort($scope);

        return $scope;
    }

    private function confirmationAssignments(Connection $db, Municipality $municipality, User $actor, string $today): Collection
    {
        $assignments = $db->table(AtribuicaoNutricionistaService::TABLE)
            ->where(fn ($query) => $query->where('assignment_type', 1)->orWhere('user_id', $actor->id))
            ->where('valid_from', '<=', $today)
            ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>', $today))
            ->where('credential_valid_until', '>=', $today)
            ->orderBy('id')->get(['id', 'user_id', 'assignment_type', 'direct_individual_employment']);
        $rt = $assignments->filter(fn (object $row): bool => (int) $row->assignment_type === 1 && (bool) $row->direct_individual_employment);
        // A RT também precisa de usuário e papel ativos, não só uma linha
        // histórica no tenant. Não carregar números de documentos.
        if ($rt->count() !== 1 || ! $this->activeProfessional($municipality, $rt->first()->user_id)
            || ! $this->activeProfessional($municipality, $actor->id)) {
            return collect();
        }

        return $assignments->where('user_id', $actor->id)->filter(fn (object $row): bool => (int) $row->assignment_type !== 1 || $row->id === $rt->first()->id);
    }

    /**
     * Aplica a mesma autoridade da confirmação antes de projetar nomes.
     * A consulta externa usa o alias e para student_enrollments.
     * O chamador mantém a trava PNAE e revalida o escopo antes da resposta.
     */
    public function restrictConfirmationEntries(Builder $query, Connection $db, Municipality $municipality, User $actor, string $today): Builder
    {
        $assignments = $this->confirmationAssignments($db, $municipality, $actor, $today);
        if ($assignments->contains(fn (object $row): bool => (int) $row->assignment_type === 1)) {
            return $query;
        }
        $technical = $assignments->filter(fn (object $row): bool => in_array((int) $row->assignment_type, [2, 3], true));
        if ($technical->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $allowed) use ($db, $technical, $today): void {
            foreach ($technical as $assignment) {
                $allowed->orWhere(function (Builder $scope) use ($db, $assignment, $today): void {
                    $schools = $db->table(AtribuicaoNutricionistaService::SCHOOLS)->where('assignment_id', $assignment->id);
                    $scope->where(function (Builder $school) use ($schools): void {
                        $school->whereNotExists(clone $schools)->orWhereExists((clone $schools)->whereColumn('school_id', 'e.school_id'));
                    });
                    if ((int) $assignment->assignment_type === 3) {
                        $scope->whereExists($this->infantAllocations($db, $today)
                            ->whereColumn('a.enrollment_id', 'e.id')->whereColumn('a.school_id', 'e.school_id')
                            ->whereColumn('a.school_year_id', 'e.school_year_id'));
                    }
                });
            }
        });
    }

    private function activeProfessional(Municipality $municipality, string $userId): bool
    {
        return DB::connection('platform')->table('memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.municipality_id', $municipality->id)->where('m.user_id', $userId)
            ->where('m.role', Membership::PNAE_NUTRITIONIST)->where('m.status', 'active')->where('u.status', 'active')->exists();
    }

    private function infantStage(Connection $db, object $entry, string $today): bool
    {
        return $this->infantAllocations($db, $today)->where('a.enrollment_id', $entry->id)
            ->where('a.school_id', $entry->school_id)->where('a.school_year_id', $entry->school_year_id)->exists();
    }

    // Mesmo predicado para a confirmação sob lock e a fila sem nomes.
    // Não adquire lock de turma (ordem original dos serviços).
    private function infantAllocations(Connection $db, string $today): Builder
    {
        return $db->query()->fromSub(EnrollmentAllocationHistory::atDate($today), 'a')
            ->join('school_classes as c', function ($join): void {
                $join->on('c.id', '=', 'a.school_class_id')->on('c.school_id', '=', 'a.school_id')
                    ->on('c.school_year_id', '=', 'a.school_year_id');
            })->where('c.status', 'active')->whereNull('c.deleted_at')->whereIn('a.class_type', [6, 9])
            ->where(function (Builder $stage): void {
                $stage->where(fn (Builder $q) => $q->where('a.class_inep_stage_code', 1)
                    ->where(fn (Builder $i) => $i->whereNull('a.inep_stage_code')->orWhere('a.inep_stage_code', 1)))
                    ->orWhere(fn (Builder $q) => $q->where('a.class_inep_stage_code', 2)
                        ->where(fn (Builder $i) => $i->whereNull('a.inep_stage_code')->orWhere('a.inep_stage_code', 2)))
                    ->orWhere(fn (Builder $q) => $q->whereIn('a.class_inep_stage_code', [3, 56])->whereIn('a.inep_stage_code', [1, 2]));
            });
    }
}
