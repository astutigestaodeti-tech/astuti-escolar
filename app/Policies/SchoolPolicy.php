<?php

namespace App\Policies;

use App\AlimentacaoEscolar\CozinhaAccess;
use App\Auth\SchoolAccess;
use App\Auth\WaitlistAccess;
use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use App\Students\SocialBenefitAccess;
use Illuminate\Support\Facades\DB;

class SchoolPolicy
{
    public function __construct(private readonly SchoolAccess $access) {}

    public function exportEducacenso(User $user, School $school, Municipality $municipality): bool
    {
        $ids = $this->access->educacensoExportSchoolIds($user, $municipality);

        return $ids === null || in_array($school->id, $ids, true);
    }

    /** Presença P-D02: unidade de gestão própria, ou rede para gestor municipal. */
    public function operatePresenca(User $user, School|Municipality $escopo, ?Municipality $municipality = null): bool
    {
        if ($escopo instanceof Municipality) {
            return $this->access->managesMunicipality($user, $escopo);
        }

        return $municipality !== null && $escopo->status === 'active'
            && $this->access->mayManageSchool($user, $municipality, $escopo->id);
    }

    /**
     * Cadastro social: gestão escolar com escopo próprio ou
     * gestão municipal especificamente designada.
     */
    public function manageSocialBenefits(
        User $user,
        School|Municipality $scope,
        ?Municipality $municipality = null,
    ): bool {
        $access = app(SocialBenefitAccess::class);

        if ($scope instanceof Municipality) {
            return $access->allows($user, $scope);
        }

        return $municipality !== null
            && $access->allows($user, $municipality, $scope);
    }

    /** N02b: designação administrativa pela Entidade Executora, sem autoridade técnica. */
    public function designatePnaeNutritionist(User $user, Municipality $municipality): bool
    {
        return $this->access->managesMunicipality($user, $municipality);
    }

    /** N02c: requisito de identidade; o serviço verifica a autoridade sob trava. */
    public function confirmPnaeMealOrientation(User $user, Municipality $municipality): bool
    {
        return $user->status === 'active' && $municipality->status === 'active'
            && Membership::query()->where('user_id', $user->id)->where('municipality_id', $municipality->id)
                ->where('status', 'active')->where('role', Membership::PNAE_NUTRITIONIST)->exists();
    }

    /** N02d: identidade profissional; só a RT vigente pode gerir o catálogo no serviço. */
    public function managePnaeMealCatalog(User $user, Municipality $municipality): bool
    {
        return $this->confirmPnaeMealOrientation($user, $municipality);
    }

    /** A03: somente o vínculo ativo de gestão municipal pode gerir a rubrica da rede. */
    public function publishLiteracyRubric(User $user, Municipality $municipality): bool
    {
        return $this->access->managesMunicipality($user, $municipality);
    }

    public function viewNetworkPanel(User $user, Municipality $municipality): bool
    {
        return $this->access->managesMunicipality($user, $municipality);
    }

    /** Fila de educação infantil: município, direção ou secretaria da unidade de preferência. */
    public function viewWaitlist(User $user, Municipality $municipality): bool
    {
        return app(WaitlistAccess::class)->canView($user, $municipality);
    }

    public function viewAny(User $user, Municipality $municipality): bool
    {
        return $this->access->hasMunicipalAccess($user, $municipality);
    }

    /** Equidade escolar: apenas diretor vinculado a esta unidade ou gestão municipal. */
    public function viewEquity(User $user, School $school, Municipality $municipality): bool
    {
        if ($this->access->managesMunicipality($user, $municipality)) {
            return true;
        }
        if ($user->status !== 'active' || $municipality->status !== 'active') {
            return false;
        }

        return DB::connection('platform')->table('memberships as membership')
            ->join('school_scopes as scope', 'scope.membership_id', '=', 'membership.id')
            ->where('membership.user_id', $user->id)
            ->where('membership.municipality_id', $municipality->id)
            ->where('membership.status', 'active')
            ->where('membership.role', 'school_director')
            ->where('scope.school_id', $school->id)->exists();
    }

    public function view(User $user, School $school, Municipality $municipality): bool
    {
        return $this->access->maySeeSchool($user, $municipality, $school->id);
    }

    /** Acervo: decisão 7420715447, sem ampliar a escrita do histórico acadêmico. */
    public function viewArchive(User $user, School $school, Municipality $municipality): bool
    {
        return $this->access->mayManageSchool($user, $municipality, $school->id);
    }

    public function receiveArchive(User $user, School $school, Municipality $municipality): bool
    {
        return $this->access->mayManageSchool($user, $municipality, $school->id);
    }

    public function manageStudents(User $user, School $school, Municipality $municipality): bool
    {
        return $this->access->mayManageSchool($user, $municipality, $school->id);
    }

    /**
     * Ficha de saúde completa (tipo sanguíneo e alertas de atenção) e edição.
     * Secretaria e direção da escola, e a gestão municipal: decisão de Jefferson
     * em 23/11/2026 (docs/arquitetura/lgpd-by-design.md, seção 7).
     * Quem só consulta a escola vê apenas os alertas graves.
     */
    public function manageHealth(User $user, School $school, Municipality $municipality): bool
    {
        return $this->access->mayManageSchool($user, $municipality, $school->id);
    }

    /**
     * Lista nominal de alergias: apenas direção e secretaria escolar com escopo
     * nesta unidade. Gestão municipal pode ver apenas as contagens do quadro.
     */
    public function viewMealAllergyNames(User $user, School $school, Municipality $municipality): bool
    {
        if ($user->status !== 'active' || $municipality->status !== 'active') {
            return false;
        }

        return DB::connection('platform')->table('memberships as membership')
            ->join('school_scopes as scope', 'scope.membership_id', '=', 'membership.id')
            ->where('membership.user_id', $user->id)
            ->where('membership.municipality_id', $municipality->id)
            ->where('membership.status', 'active')
            ->whereIn('membership.role', ['school_director', 'school_secretary'])
            ->where('scope.school_id', $school->id)->exists();
    }

    /** N02e: acesso próprio da unidade; não concede acesso à ficha de saúde. */
    public function viewMealOrientationOperational(User $user, School $school, Municipality $municipality): bool
    {
        return app(CozinhaAccess::class)->mayRead($user, $municipality, $school->id);
    }

    /** A lista nominal de reforço fica na unidade, não no painel municipal. */
    public function viewLiteracySupportNames(User $user, School $school, Municipality $municipality): bool
    {
        if ($user->status !== 'active' || $municipality->status !== 'active') {
            return false;
        }

        return DB::connection('platform')->table('memberships as membership')
            ->join('school_scopes as scope', 'scope.membership_id', '=', 'membership.id')
            ->where('membership.user_id', $user->id)
            ->where('membership.municipality_id', $municipality->id)
            ->where('membership.status', 'active')
            ->whereIn('membership.role', ['school_director', 'school_secretary'])
            ->where('scope.school_id', $school->id)->exists();
    }

    /** Impedimentos de retirada: mesma abrangência restrita à direção e gestão municipal. */
    public function managePickupRestrictions(User $user, School $school, Municipality $municipality): bool
    {
        return $this->access->mayDeleteEnrollment($user, $municipality, $school->id);
    }

    public function viewEnrollmentDiagnostics(User $user, School $school, Municipality $municipality): bool
    {
        return $this->access->mayDeleteEnrollment($user, $municipality, $school->id);
    }

    /** Óbito lançado por erro: somente direção com vínculo explícito nesta escola. */
    public function correctDeathEnrollment(User $user, School $school, Municipality $municipality): bool
    {
        if ($user->status !== 'active' || $municipality->status !== 'active') {
            return false;
        }

        return DB::connection('platform')->table('memberships as membership')
            ->join('school_scopes as scope', 'scope.membership_id', '=', 'membership.id')
            ->where('membership.user_id', $user->id)
            ->where('membership.municipality_id', $municipality->id)
            ->where('membership.status', 'active')
            ->where('membership.role', 'school_director')
            ->where('scope.school_id', $school->id)->exists();
    }

    public function deleteEnrollment(User $user, School $school, Municipality $municipality): bool
    {
        return $this->access->mayDeleteEnrollment($user, $municipality, $school->id);
    }

    // A criacao so sera liberada apos 2FA e implementacao auditada da tarefa 4.
    public function create(User $user, Municipality $municipality): bool
    {
        return false;
    }
}
