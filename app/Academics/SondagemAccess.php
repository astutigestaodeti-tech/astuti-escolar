<?php

namespace App\Academics;

use App\Alfabetizacao\RubricaAlfabetizacaoService;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Quem abre a sondagem de alfabetização da turma. Segue as mesmas regras das
 * duas telas (com rubrica publicada e sem ela), para que nenhum link leve a
 * acesso negado (auditoria de 02/01/2027, AU-039).
 */
final class SondagemAccess
{
    public function canOpen(User $user, Municipality $municipality, School $school, SchoolClass $class): bool
    {
        if (Literacy::grade($class) === null) {
            return false;
        }
        if (DB::connection('tenant')->table(RubricaAlfabetizacaoService::VERSIONS)->where('status', 'published')->exists()) {
            return app(PedagogicalAccess::class)->directs($user, $municipality, $school)
                || app(GradeAccess::class)->isAssignedTeacher($user, $municipality, $school, $class);
        }

        return app(GradeAccess::class)->canWrite($user, $municipality, $school, $class);
    }
}
