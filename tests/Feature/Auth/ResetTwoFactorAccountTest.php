<?php

namespace Tests\Feature\Auth;

use App\Models\Platform\PlatformAuditLog;
use App\Models\User;
use App\Security\Totp;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

final class ResetTwoFactorAccountTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private const RECOVERY = 'ABCDEF1234567890';

    private const COMMAND = 'astuti:segundo-fator-redefinir';

    private function account(string $email = 'recuperacao@example.invalid'): User
    {
        $user = $this->criarUsuario($email);
        $this->vincular($user, $this->municipioA, 'municipal_manager');
        $user->forceFill([
            'two_factor_secret' => self::SECRET,
            'two_factor_pending_secret' => self::SECRET,
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => [hash('sha256', self::RECOVERY)],
            'two_factor_last_step' => 123,
            'two_factor_failed_attempts' => 4,
            'two_factor_locked_until' => now()->addMinutes(15),
            'remember_token' => 'token-ficticio-para-teste',
        ])->save();

        return $user;
    }

    private function opcoesComando(User $user, array $extra = []): array
    {
        return [...['email' => $user->email, '--confirmar' => 'REDEFINIR-SEGUNDO-FATOR',
            '--motivo' => 'Perda do aplicativo confirmada pelo atendimento'], ...$extra];
    }

    public function test_conferencia_e_recusas_nao_modificam_conta(): void
    {
        $user = $this->account('conta-ficticia@usuarios.astuti.invalid');
        $before = (array) DB::connection('platform')->table('users')->where('id', $user->id)->first();
        $this->artisan(self::COMMAND, ['email' => 'CONTA-FICTICIA'])
            ->expectsOutput('Conta: '.$user->name.' ('.$user->email.')')
            ->expectsOutput('Papéis ativos: municipal_manager')
            ->expectsOutput('Segundo fator ativo: sim')
            ->expectsOutput('Modo de conferência. Nada foi alterado.')
            ->assertSuccessful();
        foreach ([
            $this->opcoesComando($user, ['--motivo' => '']),
            $this->opcoesComando($user, ['--motivo' => 'curto']),
            $this->opcoesComando($user, ['--motivo' => str_repeat('a', 501)]),
            $this->opcoesComando($user, ['--motivo' => 'Código '.self::RECOVERY]),
            $this->opcoesComando($user, ['--confirmar' => 'incorreto']),
        ] as $options) {
            $this->artisan(self::COMMAND, $options)->assertExitCode(2);
        }
        $this->artisan(self::COMMAND, ['email' => 'inexistente@example.invalid'])->expectsOutput('Conta não encontrada.')->assertFailed();
        $inactive = $this->criarUsuario('inativa@example.invalid', 'inactive');
        $this->artisan(self::COMMAND, $this->opcoesComando($inactive))->expectsOutput('Conta inativa. A redefinição foi recusada.')->assertFailed();
        $this->assertEquals($before, (array) DB::connection('platform')->table('users')->where('id', $user->id)->first());
        $this->assertSame(0, PlatformAuditLog::query()->where('action', 'auth.two_factor_reset_by_operator')->count());
    }

    public function test_redefine_e_revoga_sessoes_sem_segredos_e_login_abre_qr(): void
    {
        $user = $this->account();
        $other = $this->criarUsuario('outra@example.invalid');
        $db = DB::connection('platform');
        foreach ([$user->id, $user->id, $other->id] as $id) {
            $db->table('sessions')->insert(['id' => Str::random(40), 'user_id' => $id, 'payload' => 'fixture', 'last_activity' => now()->timestamp]);
        }
        $this->actingAs($user);
        $this->get(route('two-factor.challenge'))->assertOk()->assertSee('Sem eles, peça ao administrador');
        $this->assertSame(0, Artisan::call(self::COMMAND, $this->opcoesComando($user)));
        $output = Artisan::output();
        $fresh = $user->fresh();
        foreach (['two_factor_secret', 'two_factor_pending_secret', 'two_factor_confirmed_at', 'two_factor_recovery_codes',
            'two_factor_last_step', 'two_factor_locked_until', 'remember_token'] as $key) {
            $this->assertNull($fresh->{$key});
        }
        $this->assertSame(0, $fresh->two_factor_failed_attempts);
        $this->assertNotNull($fresh->two_factor_reset_generation);
        $this->assertSame($user->password, $fresh->password);
        $this->assertSame(0, $db->table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame(1, $db->table('sessions')->where('user_id', $other->id)->count());
        $event = PlatformAuditLog::query()->where('action', 'auth.two_factor_reset_by_operator')->sole();
        $this->assertSame($user->id, $event->auditable_id);
        $this->assertNull($event->user_id);
        $this->assertSame('server_operator', $event->role);
        $this->assertNotNull($event->occurred_at);
        $this->assertSame($this->opcoesComando($user)['--motivo'], $event->after['reason']);
        $this->assertNotEmpty($event->after['os_operator']);
        $this->assertSame(2, $event->after['sessions_revoked']);
        foreach ([self::SECRET, self::RECOVERY, hash('sha256', self::RECOVERY), $user->password,
            'token-ficticio-para-teste', $fresh->two_factor_reset_generation] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $output);
            $this->assertStringNotContainsString($sensitive, json_encode($event->toArray(), JSON_THROW_ON_ERROR));
        }

        // Sessão antiga não tem a nova geração, mesmo com armazenamento array.
        $this->actingAs($fresh)->get('/m/municipio-a/escolas')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->post('/login', ['email' => $user->email, 'password' => 'SenhaForteDeTeste123!'])->assertRedirect(route('two-factor.settings'));
        $this->get('/m/municipio-a/escolas')->assertRedirect(route('two-factor.settings'));
        $this->get(route('two-factor.settings'))->assertOk()->assertSee('QR Code para cadastrar', false)
            ->assertDontSee(self::SECRET)->assertHeader('Referrer-Policy', 'no-referrer');
        $secret = $user->fresh()->two_factor_pending_secret;
        $this->assertNotEmpty($secret);
        $this->assertNotSame(self::SECRET, $secret);
        $this->post(route('two-factor.confirm'), ['code' => app(Totp::class)->at($secret, now()->timestamp)])
            ->assertRedirect(route('two-factor.settings'));
        $codes = session('two_factor_recovery_codes');
        $this->assertCount(8, $codes);
        $this->get(route('two-factor.settings'))->assertOk()->assertSee('Imprimir códigos')->assertSee('Baixar códigos em texto')->assertSee($codes[0]);
        $this->get(route('two-factor.settings'))->assertOk()->assertDontSee($codes[0]);
        $this->get('/m/municipio-a/escolas')->assertOk();
    }

    public function test_gerar_codigos_exige_senha_totp_novo_e_invalida_anteriores(): void
    {
        $user = $this->account();
        $user->forceFill(['two_factor_locked_until' => null])->save();
        $this->actingAs($user);
        $this->post(route('two-factor.verify'), ['code' => app(Totp::class)->at(self::SECRET, now()->timestamp)])->assertRedirect('/');
        $this->travel(31)->seconds();
        $code = app(Totp::class)->at(self::SECRET, now()->timestamp);
        $url = route('two-factor.recovery-codes');
        $this->post($url, ['password' => 'incorreta', 'code' => $code])->assertSessionHasErrors('password');
        $this->assertSame([hash('sha256', self::RECOVERY)], $user->fresh()->two_factor_recovery_codes);
        $this->post($url, ['password' => 'SenhaForteDeTeste123!', 'code' => $code])->assertRedirect(route('two-factor.settings'))->assertSessionHasNoErrors();
        $codes = session('two_factor_recovery_codes');
        $this->assertCount(8, $codes);
        $this->assertSame(array_map(fn (string $value): string => hash('sha256', $value), $codes), $user->fresh()->two_factor_recovery_codes);
        $event = PlatformAuditLog::query()->where('action', 'auth.two_factor_recovery_codes_regenerated')->sole();
        foreach ($codes as $value) {
            $this->assertStringNotContainsString($value, json_encode($event->toArray(), JSON_THROW_ON_ERROR));
        }
        $this->travel(61)->seconds();
        $this->post(route('two-factor.verify'), ['code' => self::RECOVERY])->assertSessionHasErrors('code');
        $this->post(route('two-factor.verify'), ['code' => $codes[0]])->assertRedirect('/');
        $this->post(route('two-factor.verify'), ['code' => $codes[0]])->assertSessionHasErrors('code');
        $this->assertCount(7, $user->fresh()->two_factor_recovery_codes);
    }
}
