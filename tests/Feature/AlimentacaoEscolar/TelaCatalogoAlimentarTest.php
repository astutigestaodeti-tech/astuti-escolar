<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\AlimentacaoEscolar\CatalogoOrientacaoAlimentarService;
use App\Auth\SchoolAccess;
use App\Http\Middleware\ResolveMunicipality;
use App\Models\Platform\Membership;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\TwoMunicipalityTestCase;

final class TelaCatalogoAlimentarTest extends TwoMunicipalityTestCase
{
    private const PORTAL = '/m/municipio-a/alimentacao/nutricionista';

    private const URL = '/m/municipio-a/alimentacao/catalogo-orientacoes';

    private const ROUTES = [
        'meals.nutritionist.index', 'meals.catalog.index', 'meals.catalog.show',
        'meals.catalog.create', 'meals.catalog.item', 'meals.catalog.publish',
        'meals.confirmation.index', 'meals.confirmation.show', 'meals.confirmation.store',
        // N02: cardápio versionado (mesma lista do ResolveMunicipality).
        'meals.versioned.index', 'meals.versioned.week', 'meals.versioned.genre', 'meals.versioned.recipe',
        'meals.versioned.recipe.save', 'meals.versioned.recipe.publish', 'meals.versioned.menu',
        'meals.versioned.menu.save', 'meals.versioned.menu.publish', 'school.meals.versioned.index',
        'school.meals.versioned.exception', 'school.meals.versioned.confirm', 'meals.execution.index', 'navigation.counts', 'school.navigation.counts',
    ];

    public function test_fluxo_da_rt_preserva_publicadas_e_traduz_recusas(): void
    {
        $rt = $this->account();
        $this->assertEmptyCatalog();
        try {
            $this->assignment($rt);
            $this->loginRecent($rt);
            $this->get('/')->assertRedirect(self::PORTAL);
            $this->get(self::PORTAL)->assertOk()->assertSee('Catálogo de orientações')
                ->assertDontSee('Painel da rede')->assertDontSee('CRN-FICTICIO-RT')->assertDontSee('ART-FICTICIA-RT');
            $this->get(self::URL)->assertOk()->assertSee('Nenhuma versão cadastrada.')
                ->assertHeader('Referrer-Policy', 'no-referrer');
            $this->post(self::URL)->assertStatus(303)->assertRedirect(self::URL.'/1')->assertSessionHasNoErrors();
            $this->post(self::URL.'/1/publicar', ['confirmacao' => '1'])->assertStatus(303)
                ->assertSessionHasErrors(['catalogo' => 'Inclua pelo menos um item antes de publicar.']);
            $this->get(self::URL.'/1')->assertOk()->assertDontSee('catalogo_sem_itens')->assertSee('Inclua pelo menos um item antes de publicar.');
            $this->post(self::URL, ['copiar' => 1])->assertStatus(303)->assertRedirect(self::URL)
                ->assertSessionHasErrors('catalogo');
            $item = ['codigo' => 1, 'acao' => 1, 'rotulo' => 'Item operacional fictício'];
            $this->post(self::URL.'/1/itens', $item)->assertStatus(303)->assertSessionHasNoErrors();
            $this->post(self::URL.'/1/itens', $item)->assertStatus(303)->assertSessionHasNoErrors();
            $this->post(self::URL.'/1/itens', [...$item, 'acao' => 2])->assertStatus(303)
                ->assertSessionHasErrors(['catalogo' => 'Este código já está associado a outro item da versão.']);
            $this->post(self::URL.'/1/publicar', [])->assertStatus(303)->assertSessionHasErrors('catalogo');
            $this->post(self::URL.'/1/publicar', ['confirmacao' => '1'])->assertStatus(303)->assertSessionHasNoErrors();
            $this->get(self::URL.'/1')->assertOk()->assertSee('somente leitura')->assertDontSee('Incluir item')
                ->assertDontSee('Publicar versão')->assertSee('Criar rascunho a partir desta versão');
            $this->post(self::URL.'/1/itens', [...$item, 'codigo' => 2])->assertStatus(303)
                ->assertSessionHasErrors(['catalogo' => 'A versão publicada é somente para consulta.']);
            $this->post(self::URL, ['copiar' => 1])->assertStatus(303)->assertRedirect(self::URL.'/2')->assertSessionHasNoErrors();
            $this->get(self::URL.'/2')->assertOk()->assertSee($item['rotulo']);
            $this->post(self::URL.'/2/itens', [...$item, 'codigo' => 2, 'acao' => 4, 'rotulo' => 'Outro item fictício'])
                ->assertStatus(303)->assertSessionHasNoErrors();
            $this->post(self::URL.'/2/publicar', ['confirmacao' => '1'])->assertStatus(303)->assertSessionHasNoErrors();
            $this->get(self::URL)->assertOk()->assertSee('Versão publicada mais recente: 2');
            $this->get(self::URL.'/1')->assertOk()->assertDontSee('Outro item fictício');
            app(TenantContext::class)->runFor($this->municipioA, function (): void {
                $db = DB::connection('tenant');
                $this->assertSame(2, $db->table(CatalogoOrientacaoAlimentarService::VERSIONS)->where('status', 'published')->count());
                $this->assertSame(1, $db->table(CatalogoOrientacaoAlimentarService::ITEMS)->where('catalog_version', 1)->count());
                $this->assertSame(2, $db->table(CatalogoOrientacaoAlimentarService::ITEMS)->where('catalog_version', 2)->count());
            });
        } finally {
            $this->cleanCatalog();
        }
    }

    public function test_nutricionista_exclusiva_nao_entra_em_qualquer_outra_rota_municipal(): void
    {
        $rt = $this->account();
        $qt = $this->account();
        $this->assertEmptyCatalog();
        try {
            $this->assignment($rt);
            $this->assignment($qt, 2);
            foreach ([$rt, $qt] as $user) {
                $this->assertFalse(app(SchoolAccess::class)->hasMunicipalAccess($user, $this->municipioA));
                $this->loginRecent($user);
                $this->get('/')->assertRedirect(self::PORTAL);
                $this->get(self::PORTAL)->assertOk()->assertDontSee('Painel da rede');
                $checked = 0;
                foreach (Route::getRoutes() as $route) {
                    if (! str_starts_with($route->uri(), 'm/{municipio}/') || in_array($route->getName(), self::ROUTES, true)) {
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
                            app(ResolveMunicipality::class)->handle($request, fn () => throw new LogicException('Rota fora da nutrição autorizada.'));
                            $this->fail('Rota municipal não recusada: '.$route->uri());
                        } catch (HttpExceptionInterface $exception) {
                            $this->assertSame(403, $exception->getStatusCode(), $method.' '.$route->uri());
                        }
                        $checked++;
                    }
                }
                $this->assertGreaterThan(100, $checked);
                $this->get('/m/municipio-b/alimentacao/nutricionista')->assertForbidden();
                $this->get('/m/municipio-b/alimentacao/catalogo-orientacoes')->assertForbidden();
                $this->get('/m/municipio-a/escolas')->assertForbidden();
            }
            $this->get(self::URL)->assertForbidden();
            $this->get(self::URL.'/1')->assertForbidden();
            $this->post(self::URL)->assertForbidden();
            $this->post(self::URL.'/1/itens')->assertForbidden();
            $this->post(self::URL.'/1/publicar')->assertForbidden();
            foreach (['municipal_manager', 'school_director', 'school_secretary', 'teacher', Membership::SCHOOL_KITCHEN] as $role) {
                $this->loginRecent($this->account($role));
                $this->get(self::PORTAL)->assertForbidden();
                $this->get(self::URL)->assertForbidden();
                $this->post(self::URL)->assertForbidden();
            }
            $this->loginRecent($rt);
            app(TenantContext::class)->runFor($this->municipioA, fn () => DB::connection('tenant')
                ->table(AtribuicaoNutricionistaService::TABLE)->where('user_id', $rt->id)->update(['valid_until' => today()->toDateString()]));
            $this->get(self::PORTAL)->assertOk()->assertSee('O catálogo é restrito');
            $this->get(self::URL)->assertForbidden();
            $this->post(self::URL)->assertForbidden();
        } finally {
            $this->cleanCatalog();
        }
    }

    public function test_desafios_e_validacao_nao_guardam_entrada_e_query_fechada(): void
    {
        $rt = $this->account();
        $this->assertEmptyCatalog();
        try {
            $this->assignment($rt);
            $payload = ['crn' => 'CRN-FICTICIO-ENVIO', 'art' => 'ART-FICTICIA-ENVIO', 'dqt' => 'DQT-FICTICIA-ENVIO', 'rotulo' => 'Item fictício interrompido'];
            $this->actingAs($rt)->withSession([
                'astuti.two_factor.pending_input' => ['anterior' => 'descartar'],
                '_old_input' => ['anterior' => 'descartar'],
            ])->post(self::URL, $payload)->assertRedirect(route('two-factor.challenge'))
                ->assertSessionMissing('astuti.two_factor.pending_input')->assertSessionMissing('_old_input')
                ->assertSessionHas('url.intended', self::PORTAL);
            $this->loginRecent($rt, 901);
            $this->post(self::URL.'/1/itens', $payload)->assertRedirect(route('two-factor.challenge'))
                ->assertSessionMissing('astuti.two_factor.pending_input')->assertSessionMissing('_old_input')
                ->assertSessionHas('url.intended', self::PORTAL);
            $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($rt->two_factor_secret, now()->getTimestamp())])
                ->assertRedirect(self::PORTAL)->assertSessionMissing('_old_input');
            $this->get(self::PORTAL)->assertOk();
            $this->post(self::URL.'/1/itens', $payload)->assertStatus(303)->assertSessionHasErrors('catalogo');
            foreach ($payload as $value) {
                $this->assertStringNotContainsString($value, serialize(session()->all()));
            }
            foreach (['?page=0', '?page[]=1', '?imprimir=1', '?escola=1'] as $query) {
                $this->get(self::URL.$query)->assertStatus(422);
            }
            $this->get(self::PORTAL.'?page=1')->assertStatus(422);
            $this->get(self::URL.'/1?page=1')->assertStatus(422);
            $this->post(self::URL.'?page=1')->assertStatus(422);
            $this->post(self::URL.'/1/itens?page=1')->assertStatus(422);
            $this->post(self::URL.'/1/publicar?page=1')->assertStatus(422);
            $this->get(self::URL.'/2147483648')->assertNotFound();
            $this->get(self::URL.'/1')->assertNotFound();
            $this->get(self::URL)->assertOk()->assertSee('Nenhuma versão cadastrada.');
        } finally {
            $this->cleanCatalog();
        }
    }

    private function account(string $role = Membership::PNAE_NUTRITIONIST): User
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $schools = in_array($role, ['school_director', 'school_secretary', 'teacher', Membership::SCHOOL_KITCHEN], true) ? [self::ESCOLA_A1] : [];
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => app(Totp::class)->generateSecret(), 'two_factor_confirmed_at' => now()])->save();

        return $user;
    }

    private function loginRecent(User $user, int $age = 0): void
    {
        $this->actingAs($user)->withSession([
            'astuti.two_factor' => [
                'user_id' => $user->id, 'secret_fingerprint' => hash('sha256', $user->two_factor_secret),
                'verified_at' => now()->subSeconds($age)->getTimestamp(),
            ],
        ]);
    }

    private function assignment(User $user, int $type = 1): void
    {
        app(TenantContext::class)->runFor($this->municipioA, fn () => DB::connection('tenant')->table(AtribuicaoNutricionistaService::TABLE)->insert([
            'id' => (string) Str::uuid(), 'user_id' => $user->id, 'assignment_type' => $type,
            'crn_region' => 8, 'crn_number' => 'CRN-FICTICIO-RT', 'credential_number' => 'ART-FICTICIA-RT',
            'credential_valid_until' => today()->addYear()->toDateString(), 'designation_reference' => 'Ato fictício',
            'direct_individual_employment' => $type === 1, 'valid_from' => today()->toDateString(), 'recorded_by' => $this->auditFixtureUser->id,
        ]));
    }

    private function assertEmptyCatalog(): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            foreach ([AtribuicaoNutricionistaService::TABLE, CatalogoOrientacaoAlimentarService::VERSIONS, 'student_meal_orientation_items'] as $table) {
                $this->assertSame(0, DB::connection('tenant')->table($table)->count());
            }
        });
    }

    private function cleanCatalog(): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            // Bases descartáveis *_test verificadas pelo TwoMunicipalityTestCase.
            DB::connection('tenant')->statement('TRUNCATE TABLE student_meal_orientation_items, meal_orientation_catalog, meal_orientation_catalog_versions, pnae_nutritionist_assignment_schools, pnae_nutritionist_assignments');
        });
    }
}
