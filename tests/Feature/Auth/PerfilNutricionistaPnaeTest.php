<?php

namespace Tests\Feature\Auth;

use App\Auth\SchoolAccess;
use App\Models\Platform\Membership;
use App\Models\Tenant\School;
use App\Multiprofessional\TeamAccess;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Gate;
use Tests\Support\TwoMunicipalityTestCase;

final class PerfilNutricionistaPnaeTest extends TwoMunicipalityTestCase
{
    public function test_papel_isolado_nao_concede_acesso_a_modulos_existentes(): void
    {
        $user = $this->criarUsuario('nutricionista-ficticia@example.invalid');
        $membership = $this->vincular($user, $this->municipioA, Membership::PNAE_NUTRITIONIST, [self::ESCOLA_A1]);
        $this->assertSame('pnae_nutritionist', $membership->fresh()->role);
        $access = app(SchoolAccess::class);
        $this->assertSame([], $access->visibleSchoolIds($user, $this->municipioA));
        $this->assertSame([], $access->manageableSchoolIds($user, $this->municipioA));
        $this->assertFalse($access->hasMunicipalAccess($user, $this->municipioA));
        $this->assertFalse($access->managesMunicipality($user, $this->municipioA));
        $this->assertFalse(app(TeamAccess::class)->isTeam($user, $this->municipioA));
        app(TenantContext::class)->runFor($this->municipioA, function () use ($user): void {
            $school = School::query()->findOrFail(self::ESCOLA_A1);
            foreach (['view', 'manageStudents', 'manageHealth', 'viewMealAllergyNames'] as $ability) {
                $this->assertFalse(Gate::forUser($user)->allows($ability, [$school, $this->municipioA]));
            }
        });
        $this->actingAs($user)->get('/m/municipio-a/escolas')->assertForbidden();
    }
}
