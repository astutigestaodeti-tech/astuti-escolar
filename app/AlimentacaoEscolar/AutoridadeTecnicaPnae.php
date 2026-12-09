<?php

namespace App\AlimentacaoEscolar;

use App\Academics\EnrollmentAllocationHistory;
use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use Illuminate\Database\Connection;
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
            return false;
        }
        foreach ($assignments->where('user_id', $actor->id) as $assignment) {
            $type = (int) $assignment->assignment_type;
            if ($type === 1 && $assignment->id === $rt->first()->id) {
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

    private function activeProfessional(Municipality $municipality, string $userId): bool
    {
        return DB::connection('platform')->table('memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.municipality_id', $municipality->id)->where('m.user_id', $userId)
            ->where('m.role', Membership::PNAE_NUTRITIONIST)->where('m.status', 'active')->where('u.status', 'active')->exists();
    }

    private function infantStage(Connection $db, object $entry, string $today): bool
    {
        // Leitura após FOR UPDATE do vínculo. Trocas de turma/etapa e
        // censusChanged gravam o histórico com esse mesmo vínculo travado.
        // Não volta à turma para adquirir lock, evitando inversão.
        $allocation = EnrollmentAllocationHistory::atDate($today)
            ->where('enrollment_id', $entry->id)->where('school_id', $entry->school_id)
            ->where('school_year_id', $entry->school_year_id)
            ->first(['school_class_id', 'inep_stage_code', 'class_inep_stage_code', 'class_type']);
        if ($allocation === null || $allocation->school_class_id === null
            || ! in_array((int) $allocation->class_type, [6, 9], true)
            || ! $db->table('school_classes')->where('id', $allocation->school_class_id)
                ->where('school_id', $entry->school_id)->where('school_year_id', $entry->school_year_id)
                ->where('status', 'active')->whereNull('deleted_at')->exists()) {
            return false;
        }
        $individual = $allocation->inep_stage_code === null ? null : (int) $allocation->inep_stage_code;

        return match ((int) $allocation->class_inep_stage_code) {
            1 => $individual === null || $individual === 1,
            2 => $individual === null || $individual === 2,
            3, 56 => in_array($individual, [1, 2], true),
            default => false,
        };
    }
}
