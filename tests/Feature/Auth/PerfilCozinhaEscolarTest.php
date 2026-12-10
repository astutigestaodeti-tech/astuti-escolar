<?php

namespace Tests\Feature\Auth;

use App\Auth\SchoolAccess;
use App\Http\Middleware\ResolveMunicipality;
use App\Models\Platform\Membership;
use App\Models\Tenant\School;
use App\Security\DevelopmentAdminAccess;
use App\Security\Totp;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\TwoMunicipalityTestCase;

final class PerfilCozinhaEscolarTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    public function test_papel_exclusivo_tem_apenas_acesso_operacional_da_propria_unidade(): void
    {
        $user = $this->criarUsuario('cozinha-exclusiva@example.invalid');
        $this->vincular($user, $this->municipioA, Membership::SCHOOL_KITCHEN, [self::ESCOLA_A1]);
        $access = app(SchoolAccess::class);
        $this->assertSame([], $access->visibleSchoolIds($user, $this->municipioA));
        $this->assertSame([], $access->manageableSchoolIds($user, $this->municipioA));
        $this->assertFalse($access->hasMunicipalAccess($user, $this->municipioA));
        app(TenantContext::class)->runFor($this->municipioA, function () use ($user): void {
            $school = School::query()->findOrFail(self::ESCOLA_A1);
            $gate = Gate::forUser($user);
            $this->assertTrue($gate->allows('viewMealOrientationOperational', [$school, $this->municipioA]));
            foreach (['view', 'manageStudents', 'manageHealth', 'viewMealAllergyNames'] as $ability) {
                $this->assertFalse($gate->allows($ability, [$school, $this->municipioA]));
            }
        });
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
        $url = route('school.meals.operational', ['municipio' => 'municipio-a', 'escola' => self::ESCOLA_A1]);
        $this->get('/')->assertRedirect($url);
        $this->get($url)->assertOk();
        $this->get(route('school.meals.operational', ['municipio' => 'municipio-a', 'escola' => self::ESCOLA_A2]))->assertForbidden();

        // Inventário completo das rotas municipais, inclusive todos os
        // verbos. Testar a fronteira diretamente sem executar controladores.
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'm/{municipio}/')
                || in_array($route->getName(), ['school.meals.operational', 'meals.operational.units', 'school.meals.versioned.index', 'school.meals.execution.index', 'school.meals.execution.store', 'school.meals.execution.revise', 'school.navigation.counts'], true)) {
                continue;
            }
            $this->assertContains(ResolveMunicipality::class, $route->gatherMiddleware(), $route->uri());
            foreach ($route->methods() as $method) {
                $bound = clone $route;
                $request = Request::create('/m/municipio-a/escolas/'.self::ESCOLA_A1, $method);
                $bound->bind($request);
                $bound->setParameter('municipio', 'municipio-a');
                if (in_array('escola', $bound->parameterNames(), true)) {
                    $bound->setParameter('escola', self::ESCOLA_A1);
                }
                $request->setRouteResolver(fn () => $bound);
                $request->setUserResolver(fn () => $user);
                try {
                    app(ResolveMunicipality::class)->handle($request, fn () => throw new LogicException('Rota fora da cozinha autorizada.'));
                    $this->fail('Rota municipal não recusada: '.$route->uri());
                } catch (HttpExceptionInterface $exception) {
                    $this->assertSame(403, $exception->getStatusCode(), $method.' '.$route->uri());
                }
                $checked++;
            }
        }
        $this->assertGreaterThan(100, $checked);
        foreach ([
            '/m/municipio-a/escolas',
            '/m/municipio-a/escolas/'.self::ESCOLA_A1,
            '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alimentacao',
            '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alimentacao/cozinha',
            '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alimentacao/restricoes',
            '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alimentacao/indicadores',
            '/m/municipio-a/alimentacao/relatorio',
            '/m/municipio-a/diario',
            '/m/municipio-a/anos-letivos',
        ] as $forbidden) {
            $this->get($forbidden)->assertForbidden();
        }
        $this->post('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alimentacao', [])->assertForbidden();
    }

    public function test_selecao_de_unidades_e_2fa_recente_sem_bypass(): void
    {
        $user = $this->criarUsuario('cozinha-multiescola@example.invalid');
        $this->vincular($user, $this->municipioA, Membership::SCHOOL_KITCHEN, [self::ESCOLA_A1, self::ESCOLA_A2]);
        $units = route('meals.operational.units', ['municipio' => 'municipio-a']);
        $url = route('school.meals.operational', ['municipio' => 'municipio-a', 'escola' => self::ESCOLA_A1]);
        $this->actingAs($user)->get('/')->assertRedirect($units);
        $this->get($url)->assertRedirect(route('two-factor.challenge'));
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->get($url)->assertRedirect(route('two-factor.challenge'));
        $this->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
        $this->get($units)->assertOk()->assertSee(self::ESCOLA_A1)->assertSee(self::ESCOLA_A2)->assertDontSee(self::ESCOLA_B1);
        $this->get($url)->assertOk();
        $this->get($url.'?imprimir=1')->assertOk();
        $this->withSession(['astuti.two_factor.verified_at' => now()->subSeconds(901)->getTimestamp()]);
        $this->get($url)->assertRedirect(route('two-factor.challenge'));
        $this->get($url.'?imprimir=1')->assertRedirect(route('two-factor.challenge'));
        $this->get($units)->assertRedirect(route('two-factor.challenge'));
    }

    public function test_sem_escopo_inativo_e_perfis_nao_autorizados(): void
    {
        $url = route('school.meals.operational', ['municipio' => 'municipio-a', 'escola' => self::ESCOLA_A1]);
        foreach ([
            [Membership::SCHOOL_KITCHEN, [], 'active', 'active'],
            [Membership::SCHOOL_KITCHEN, [self::ESCOLA_A1], 'inactive', 'active'],
            [Membership::SCHOOL_KITCHEN, [self::ESCOLA_A1], 'active', 'inactive'],
            ['municipal_manager', [], 'active', 'active'],
            ['teacher', [self::ESCOLA_A1], 'active', 'active'],
            ['pnae_nutritionist', [self::ESCOLA_A1], 'active', 'active'],
            ['school_director', [self::ESCOLA_A2], 'active', 'active'],
            ['school_secretary', [self::ESCOLA_A2], 'active', 'active'],
        ] as $index => [$role, $schools, $membershipStatus, $userStatus]) {
            $user = $this->criarUsuario('cozinha-negada-'.$index.'@example.invalid', $userStatus);
            $this->vincular($user, $this->municipioA, $role, $schools, $membershipStatus);
            $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
            $this->actingAs($user)->withSession([
                'astuti.two_factor' => [
                    'user_id' => $user->id, 'secret_fingerprint' => hash('sha256', self::SECRET), 'verified_at' => now()->getTimestamp(),
                ],
            ])->get($url)->assertForbidden();
        }
    }

    public function test_excecao_de_desenvolvimento_nao_abre_consulta_nem_impressao(): void
    {
        $user = $this->criarUsuario('admin@usuarios.astuti.invalid');
        $this->vincular($user, $this->municipioA, Membership::SCHOOL_KITCHEN, [self::ESCOLA_A1]);
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $environment = app()->environment();
        $configured = config('app.env');
        $previous = config('auth.development_admin');
        try {
            app()->detectEnvironment(fn () => 'local');
            config()->set('app.env', 'local');
            config()->set('auth.development_admin', [
                'enabled' => true, 'ip' => '8.8.4.4', 'expires_at' => (string) now()->addHour()->getTimestamp(),
            ]);
            $request = Request::create('/', 'GET', server: ['HTTPS' => 'on', 'REMOTE_ADDR' => '8.8.4.4']);
            $this->actingAs($user);
            $request->setLaravelSession(app('session.store'));
            app(DevelopmentAdminAccess::class)->start($request, $user);
            $this->assertTrue(app(TwoFactorSession::class)->isRecentlyVerified($request, $user));
            $this->assertFalse(app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $user));
            $state = $request->session()->all();
            $url = route('school.meals.operational', ['municipio' => 'municipio-a', 'escola' => self::ESCOLA_A1]);
            $this->withSession($state)->withServerVariables(['HTTPS' => 'on', 'REMOTE_ADDR' => '8.8.4.4'])
                ->get($url)->assertRedirect(route('two-factor.challenge'));
            $this->get($url.'?imprimir=1')->assertRedirect(route('two-factor.challenge'));
        } finally {
            app()->detectEnvironment(fn () => $environment);
            config()->set('app.env', $configured);
            config()->set('auth.development_admin', $previous);
        }
    }
}
