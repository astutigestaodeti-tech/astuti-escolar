<?php

namespace Tests\Feature\Demo;

use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\Audit\AuditTrail;
use App\Console\Commands\PrepareMonteSerenoDemo;
use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\Tenant\SchoolYear;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\LimpaAtribuicoesDemoDescartaveis;
use Tests\Support\TwoMunicipalityTestCase;

final class PrepareMonteSerenoDemoAccountsTest extends TwoMunicipalityTestCase
{
    use LimpaAtribuicoesDemoDescartaveis;

    private const MANAGER = 'demo.monte-sereno@astuti.invalid';

    private const KITCHEN = 'cozinha.monte-sereno@astuti.invalid';

    private const RT = 'nutricionista.rt@astuti.invalid';

    private const QT = 'nutricionista.qt@astuti.invalid';

    private const DIRECTOR = 'direcao.monte-sereno@astuti.invalid';

    private const COORDINATOR = 'coordenacao.monte-sereno@astuti.invalid';

    private const SCHOOL = PrepareMonteSerenoDemo::KIT_SCHOOLS['E02']['id'];

    private const ROLES = [
        self::MANAGER => ['municipal_manager', []],
        self::KITCHEN => [Membership::SCHOOL_KITCHEN, [self::SCHOOL]],
        self::RT => [Membership::PNAE_NUTRITIONIST, []],
        self::QT => [Membership::PNAE_NUTRITIONIST, []],
        self::DIRECTOR => ['school_director', [self::SCHOOL]],
        self::COORDINATOR => ['school_coordinator', [self::SCHOOL]],
    ];

    private string $lastOutput = '';

    protected function setUp(): void
    {
        parent::setUp();
        $settings = config('tenancy.connections.municipio_b');
        $this->rememberDemoCleanupSettings($settings);
        app(TenantContext::class)->runFor($this->municipioB, function (): void {
            DB::connection('tenant')->table('schools')->where('id', self::ESCOLA_B1)->delete();
        });
        Municipality::query()->where('slug', 'monte-sereno')->delete();
        config()->set('tenancy.connections', ['monte_sereno' => $settings]);
        $this->travelTo(now()->setDate(2027, 3, 1)->setTime(10, 0));
    }

    protected function tearDown(): void
    {
        try {
            $this->limparAtribuicoesDemoDescartaveis();
        } finally {
            $this->travelBack();
            parent::tearDown();
        }
    }

    public function test_seis_contas_escopos_atribuicoes_e_idempotencia(): void
    {
        $this->assertSame(0, $this->runDemo());
        $passwords = $this->passwords();
        $this->assertSame(array_keys(self::ROLES), array_keys($passwords));
        $this->assertCount(6, array_unique($passwords));
        $municipality = $this->demo();
        $hashes = [];
        $ids = [];
        foreach (self::ROLES as $email => [$role, $schools]) {
            $account = User::query()->where('email', $email)->sole();
            $ids[$email] = $account->id;
            $hashes[$email] = $account->password;
            $this->assertStringContainsString('Fictíci', $account->name);
            $this->assertTrue(Hash::check($passwords[$email], $account->password));
            $this->assertNull($account->two_factor_secret);
            $this->assertNull($account->two_factor_confirmed_at);
            $membership = Membership::query()->where('user_id', $account->id)->sole();
            $this->assertSame($municipality->id, $membership->municipality_id);
            $this->assertSame($role, $membership->role);
            $this->assertSame('active', $membership->status);
            $this->assertSame($schools, DB::connection('platform')->table('school_scopes')
                ->where('membership_id', $membership->id)->orderBy('school_id')->pluck('school_id')->all());
        }
        $before = $this->tenant(function ($db) use ($ids, $passwords): array {
            $rows = $db->table(AtribuicaoNutricionistaService::TABLE)->orderBy('assignment_type')->get();
            $this->assertCount(2, $rows);
            $expiry = SchoolYear::query()->where('year', 2027)->sole()->end_date->toDateString();
            foreach ([self::RT, self::QT] as $index => $email) {
                $row = $rows[$index];
                $this->assertSame($ids[$email], $row->user_id);
                $this->assertSame($index + 1, (int) $row->assignment_type);
                $this->assertSame(3, (int) $row->crn_region);
                $this->assertStringContainsString('FICTICIO', $row->crn_number);
                $this->assertStringContainsString($index === 0 ? 'ART-FICTICIA' : 'DQT-FICTICIA', $row->credential_number);
                $this->assertStringContainsString('DEMO-FICTICIO', $row->designation_reference);
                $this->assertTrue((bool) $row->direct_individual_employment);
                $this->assertSame('2027-03-01', $row->valid_from);
                $this->assertSame($expiry, $row->credential_valid_until);
                $this->assertNull($row->valid_until);
                $this->assertSame($ids[self::MANAGER], $row->recorded_by);
                $this->assertSame($index === 0 ? [] : [self::SCHOOL], $db->table(AtribuicaoNutricionistaService::SCHOOLS)
                    ->where('assignment_id', $row->id)->pluck('school_id')->all());
            }
            foreach (['students', 'student_enrollments', 'meal_orientation_catalog', 'meal_orientation_catalog_versions', 'student_meal_orientations', 'student_meal_orientation_items'] as $table) {
                $this->assertSame(0, $db->table($table)->count());
            }
            $events = $db->table('audit_logs')->where('action', AtribuicaoNutricionistaService::AUDIT_TYPE.'.demo_registered')->orderBy('id')->get();
            $this->assertCount(2, $events);
            foreach ($events as $event) {
                $this->assertSame($ids[self::MANAGER], $event->user_id);
                $this->assertNull($event->before);
                $after = json_decode($event->after, true, flags: JSON_THROW_ON_ERROR);
                $this->assertEqualsCanonicalizing([
                    'id', 'user_id', 'municipality_id', 'assignment_type', 'crn_region',
                    'credential_valid_until', 'valid_from', 'valid_until', 'school_count',
                ], array_keys($after));
                foreach ($passwords as $password) {
                    $this->assertFalse(str_contains($event->after, $password));
                }
                $this->assertStringNotContainsString('FICTICI', $event->after);
            }

            return [$rows->all(), $events->all()];
        });
        $this->travelTo(now()->addDay());
        $this->assertSame(0, $this->runDemo());
        $this->assertSame([], $this->passwords());
        $this->assertStringContainsString('Senha preservada', $this->lastOutput);
        foreach ($hashes as $email => $hash) {
            $account = User::query()->where('email', $email)->sole();
            $this->assertTrue($hash === $account->password);
            $this->assertSame($ids[$email], $account->id);
        }
        $after = $this->tenant(fn ($db): array => [
            $db->table(AtribuicaoNutricionistaService::TABLE)->orderBy('assignment_type')->get()->all(),
            $db->table('audit_logs')->where('action', AtribuicaoNutricionistaService::AUDIT_TYPE.'.demo_registered')->orderBy('id')->get()->all(),
        ]);
        $this->assertEquals($before, $after);
    }

    public function test_fluxo_normal_de_2fa_na_cozinha_e_renovacao_das_seis_senhas(): void
    {
        $this->assertSame(0, $this->runDemo());
        $initial = $this->passwords();
        $account = User::query()->where('email', self::KITCHEN)->sole();
        $url = route('school.meals.operational', ['municipio' => 'monte-sereno', 'escola' => self::SCHOOL]);
        $this->post('/login', ['email' => self::KITCHEN, 'password' => $initial[self::KITCHEN]])->assertRedirect('/');
        $this->get($url)->assertRedirect(route('two-factor.challenge'));
        $this->get(route('two-factor.challenge'))->assertRedirect(route('two-factor.settings'));
        $this->post(route('two-factor.begin'), ['password' => $initial[self::KITCHEN]])->assertRedirect(route('two-factor.settings'));
        $secret = $account->fresh()->two_factor_pending_secret;
        $this->assertTrue(is_string($secret) && $secret !== '');
        $this->post(route('two-factor.confirm'), ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])
            ->assertRedirect(route('two-factor.settings'));
        $this->get($url)->assertOk();
        $this->get($url.'?imprimir=1')->assertOk();
        $this->get('/m/monte-sereno/escolas')->assertForbidden();
        $this->get(route('school.meals.operational', ['municipio' => 'monte-sereno', 'escola' => PrepareMonteSerenoDemo::KIT_SCHOOLS['E01']['id']]))->assertForbidden();
        $account = $account->fresh();
        $this->assertNotNull($account->two_factor_confirmed_at);
        $factor = [$account->two_factor_secret, $account->two_factor_confirmed_at->toISOString(), $account->two_factor_recovery_codes, $account->two_factor_last_step];

        $this->assertSame(0, $this->runDemo(['--renovar-senha' => true]));
        $renewed = $this->passwords();
        $this->assertSame(array_keys(self::ROLES), array_keys($renewed));
        foreach ($renewed as $email => $password) {
            $current = User::query()->where('email', $email)->sole();
            $this->assertTrue(Hash::check($password, $current->password));
            $this->assertFalse(Hash::check($initial[$email], $current->password));
        }
        $current = $account->fresh();
        $this->assertTrue($factor === [$current->two_factor_secret, $current->two_factor_confirmed_at->toISOString(), $current->two_factor_recovery_codes, $current->two_factor_last_step]);
        $this->assertSame(0, $this->runDemo());
        $this->assertSame([], $this->passwords());
    }

    public function test_conta_reservada_inativa_ou_escopo_divergente_nao_e_corrigida(): void
    {
        $this->assertSame(0, $this->runDemo());
        $manager = User::query()->where('email', self::MANAGER)->sole();
        $account = User::query()->where('email', self::DIRECTOR)->sole();
        $membership = Membership::query()->where('user_id', $account->id)->sole();
        $hash = $manager->password;
        $account->status = 'inactive';
        $account->save();
        $this->assertSame(1, $this->runDemo(['--renovar-senha' => true]));
        $this->assertSame([], $this->passwords());
        $this->assertSame('inactive', $account->fresh()->status);
        $account->status = 'active';
        $account->save();
        DB::connection('platform')->table('school_scopes')->where('membership_id', $membership->id)
            ->update(['school_id' => PrepareMonteSerenoDemo::KIT_SCHOOLS['E01']['id']]);
        $this->assertSame(1, $this->runDemo(['--renovar-senha' => true]));
        $this->assertSame([], $this->passwords());
        $this->assertTrue($manager->fresh()->password === $hash);
        $this->assertSame([PrepareMonteSerenoDemo::KIT_SCHOOLS['E01']['id']], DB::connection('platform')->table('school_scopes')
            ->where('membership_id', $membership->id)->pluck('school_id')->all());
    }

    public function test_atribuicao_encerrada_e_outra_rt_nao_sao_substituidas(): void
    {
        $this->assertSame(0, $this->runDemo());
        $manager = User::query()->where('email', self::MANAGER)->sole();
        $hash = $manager->password;
        $other = $this->criarUsuario('rt-outra-ficticia@astuti.invalid');
        $this->vincular($other, $this->demo(), Membership::PNAE_NUTRITIONIST);
        $before = $this->tenant(function ($db) use ($manager, $other): array {
            $db->table(AtribuicaoNutricionistaService::TABLE)->where('assignment_type', 1)->update(['valid_until' => '2027-03-02']);
            $db->table(AtribuicaoNutricionistaService::TABLE)->insert([
                'id' => (string) Str::uuid(), 'user_id' => $other->id, 'assignment_type' => 1, 'crn_region' => 3,
                'crn_number' => 'OUTRA-FICTICIA', 'credential_number' => 'ART-OUTRA-FICTICIA',
                'credential_valid_until' => '2027-12-17', 'designation_reference' => 'Outra RT fictícia',
                'direct_individual_employment' => true, 'valid_from' => '2027-03-02', 'recorded_by' => $manager->id,
            ]);

            return $db->table(AtribuicaoNutricionistaService::TABLE)->orderBy('id')->get()->all();
        });
        $this->travelTo(now()->addDay());
        $this->assertSame(1, $this->runDemo(['--renovar-senha' => true]));
        $this->assertSame([], $this->passwords());
        $this->assertTrue($manager->fresh()->password === $hash);
        $this->assertEquals($before, $this->tenant(fn ($db): array => $db->table(AtribuicaoNutricionistaService::TABLE)->orderBy('id')->get()->all()));
    }

    public function test_ambiente_divergente_e_contexto_ativo_recusam_antes_de_gravar(): void
    {
        $this->assertSame(0, $this->runDemo());
        $hash = User::query()->where('email', self::MANAGER)->sole()->password;
        config()->set('app.env', 'production');
        $this->assertSame(1, $this->runDemo(['--renovar-senha' => true]));
        $this->assertSame([], $this->passwords());
        config()->set('app.env', 'testing');
        app(TenantContext::class)->runFor($this->demo(), function (): void {
            $this->assertSame(1, $this->runDemo(['--renovar-senha' => true]));
            $this->assertSame([], $this->passwords());
        });
        $this->assertTrue($hash === User::query()->where('email', self::MANAGER)->sole()->password);
    }

    public function test_falha_de_auditoria_das_atribuicoes_reverte_tenant_e_nao_emite_senhas(): void
    {
        $audit = app(AuditTrail::class);
        $this->partialMock(AuditTrail::class, function ($mock): void {
            $mock->shouldReceive('record')->withArgs(fn ($connection, $action) => $connection === 'tenant'
                && $action === AtribuicaoNutricionistaService::AUDIT_TYPE.'.demo_registered')->once()
                ->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            $mock->shouldReceive('record')->withArgs(fn ($connection, $action) => $connection !== 'tenant'
                || $action !== AtribuicaoNutricionistaService::AUDIT_TYPE.'.demo_registered')->passthru();
        });
        try {
            $this->assertSame(1, $this->runDemo());
            $this->assertSame([], $this->passwords());
            $this->assertSame(0, $this->tenant(fn ($db): int => $db->table(AtribuicaoNutricionistaService::TABLE)->count()));
        } finally {
            app()->instance(AuditTrail::class, $audit);
        }

        $this->assertSame(0, $this->runDemo(['--renovar-senha' => true]));
        $this->assertSame(array_keys(self::ROLES), array_keys($this->passwords()));
        $this->assertSame(2, $this->tenant(fn ($db): int => $db->table(AtribuicaoNutricionistaService::TABLE)->count()));
    }

    private function demo(): Municipality
    {
        return Municipality::query()->where('slug', 'monte-sereno')->sole();
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->demo(), fn () => $callback(DB::connection('tenant')));
    }

    private function runDemo(array $options = []): int
    {
        $output = new BufferedOutput;
        $result = Artisan::call('astuti:demo-preparar', $options, $output);
        $this->lastOutput = $output->fetch();

        return $result;
    }

    private function passwords(): array
    {
        preg_match_all('/Usuario de teste: ([^\s]+)\RSenha de teste: ([^\s]+)/', $this->lastOutput, $matches, PREG_SET_ORDER);
        $passwords = [];
        foreach ($matches as $match) {
            $this->assertTrue(strlen($match[2]) === 24);
            $passwords[$match[1]] = $match[2];
        }

        return $passwords;
    }
}
