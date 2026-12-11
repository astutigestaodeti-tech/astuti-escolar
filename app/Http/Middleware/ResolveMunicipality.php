<?php

namespace App\Http\Middleware;

use App\Academics\PedagogicalAccess;
use App\AlimentacaoEscolar\AutoridadeTecnicaPnae;
use App\AlimentacaoEscolar\CozinhaAccess;
use App\Auth\SchoolAccess;
use App\Models\Platform\Municipality;
use App\Models\Tenant\Student;
use App\Multiprofessional\TeamAccess;
use App\PrimeiraInfancia\Access;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class ResolveMunicipality
{
    public function __construct(
        private readonly SchoolAccess $access,
        private readonly TenantContext $context,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $municipality = Municipality::query()
            ->where('slug', $request->route('municipio'))
            ->where('status', 'active')
            ->first();
        // O novo fluxo de exportação não distingue município inexistente de
        // município sem autorização. As outras rotas mantêm o contrato atual.
        $consultaAcervo = $request->routeIs('school.students.archive.index', 'school.students.archive.original');
        if ($consultaAcervo && $municipality === null) {
            return $this->acervoNaoEncontrado();
        }
        abort_if($municipality === null, $request->routeIs('census.export.*') ? 403 : 404);

        $user = $request->user();

        // A coordenação com escopo pode entrar nas rotas pedagógicas específicas,
        // inclusive conselho e ata, sem ganhar acesso geral à ficha ou a outros módulos.
        $schoolId = $request->route('escola');
        $gradeAccess = $user !== null && is_string($schoolId)
            && $request->routeIs('school.navigation.counts', 'school.active-search.index', 'school.active-search.class', 'school.students.justifications.*', 'school.classes.attendance-conference.*', 'school.attendance-conference.*', 'school.classes.lesson-reconciliation.*', 'school.lesson-reconciliation.*', 'school.classes.attendance.index', 'school.classes.lessons.store', 'school.classes.lessons.report', 'school.classes.weekly-schedule.index', 'school.classes.weekly-schedule.store', 'school.classes.grades.index', 'school.classes.grades.store', 'school.classes.grades.correct', 'school.opinions.index', 'school.classes.opinions.index', 'school.classes.opinions.store', 'school.launch-windows.index', 'school.classes.supplemental.index', 'school.classes.supplemental.store', 'school.students.report-card.show', 'school.students.assessment-records.index', 'school.students.assessment-records.store', 'pedagogical.council.index', 'pedagogical.council.save', 'pedagogical.council.transition', 'pedagogical.council.minutes', 'school.literacy.classroom', 'school.literacy.versioned.store', 'school.literacy.versioned.revise')
            && app(PedagogicalAccess::class)->directsSchool($user, $municipality, $schoolId);

        $kitchenAccess = false;
        if ($user !== null && $request->routeIs('school.meals.operational', 'meals.operational.units', 'school.meals.versioned.index', 'school.meals.execution.index', 'school.meals.execution.store', 'school.meals.execution.revise', 'school.navigation.counts')) {
            $ids = app(CozinhaAccess::class)->kitchenSchoolIds($user, $municipality);
            $kitchenAccess = $request->routeIs('meals.operational.units')
                ? $ids !== []
                : is_string($schoolId) && in_array($schoolId, $ids, true);
        }

        $nutritionist = $user !== null && app(AutoridadeTecnicaPnae::class)->hasIdentity($user, $municipality);
        $nutritionAccess = $nutritionist && $request->routeIs('meals.nutritionist.index', 'meals.catalog.index', 'meals.catalog.show', 'meals.catalog.create', 'meals.catalog.item', 'meals.catalog.publish', 'meals.confirmation.index', 'meals.confirmation.show', 'meals.confirmation.store', 'meals.versioned.index', 'meals.versioned.week', 'meals.versioned.genre', 'meals.versioned.recipe', 'meals.versioned.recipe.save', 'meals.versioned.recipe.publish', 'meals.versioned.menu', 'meals.versioned.menu.save', 'meals.versioned.menu.publish', 'school.meals.versioned.index', 'school.meals.versioned.exception', 'school.meals.versioned.confirm', 'meals.execution.index', 'navigation.counts', 'school.navigation.counts');

        $piAccess = $user !== null && $request->routeIs('primeira-infancia.*')
            && app(Access::class)->role($user, $municipality) !== null;
        if ($request->routeIs('primeira-infancia.*')) {
            abort_unless($piAccess, 403);
        }

        // A equipe entra somente nas rotas próprias. Não ganha escopo nas
        // fichas escolares, nos módulos de gestão ou nas demais rotas.
        if ($user === null || (! $this->access->hasMunicipalAccess($user, $municipality)
            && ! $gradeAccess
            && ! $kitchenAccess
            && ! $nutritionAccess
            && ! $piAccess
            && ! ($request->routeIs('team.*') && app(TeamAccess::class)->isTeam($user, $municipality)))) {
            // Para o perfil profissional exclusivo, toda rota municipal
            // fora da lista acima é recusada antes de consultar o tenant.
            abort_if($nutritionist, 403);
            if ($consultaAcervo && ($user === null || ! app(CozinhaAccess::class)->hasKitchenMembership($user, $municipality))) {
                return $this->acervoNaoEncontrado();
            }
            abort(403);
        }

        $request->attributes->set('astuti.municipality', $municipality);

        if ($request->routeIs('students.merges.*')) {
            abort_unless($user !== null && $this->access->managesMunicipality($user, $municipality), 403);
        }

        return $this->context->runFor($municipality, function () use ($request, $next): Response {
            $studentId = $request->route('aluno');
            if (is_string($studentId) && Str::isUuid($studentId) && ! $request->routeIs('school.students.show')) {
                abort_if(Student::query()->withoutGlobalScope('not_merged')->whereKey($studentId)
                    ->whereNotNull('merged_into_id')->exists(), 404);
            }

            return $next($request);
        });
    }

    private function acervoNaoEncontrado(): Response
    {
        return response('Não encontrado.', 404, [
            'Cache-Control' => 'private, no-store, max-age=0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
