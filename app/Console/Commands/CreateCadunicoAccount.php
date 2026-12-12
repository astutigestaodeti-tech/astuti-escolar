<?php

namespace App\Console\Commands;

use App\Audit\AuditTrail;
use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\User;
use App\PrimeiraInfancia\Access;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

final class CreateCadunicoAccount extends Command
{
    protected $signature = 'astuti:cadunico-usuario
        {municipio}
        {email : E-mail institucional da conta individual}
        {--nome= : Nome para conta nova}
        {--responsavel= : E-mail da autoridade municipal que autorizou o acesso}';

    protected $description = 'Cria ou vincula uma conta individual e exclusiva de gestão do Cadastro Único.';

    public function handle(Access $access): int
    {
        $municipality = Municipality::query()->where('slug', $this->argument('municipio'))->where('status', 'active')
            ->whereIn('db_key', array_keys((array) config('tenancy.connections', [])))->first();
        $actor = User::query()->where('email', (string) $this->option('responsavel'))->where('status', 'active')->first();
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $name = trim((string) $this->option('nome'));
        $deployed = config('tenancy.deployed_db_key');
        if ($municipality === null || $actor === null || $access->role($actor, $municipality) !== 'education'
            || (filled($deployed) && $municipality->db_key !== $deployed)
            || ! filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 160) {
            $this->error('Confira a Prefeitura, a conta institucional e a autoridade responsável.');

            return self::INVALID;
        }
        $existing = User::query()->where('email', $email)->first();
        $password = null;
        if ($existing === null) {
            if ($name === '' || mb_strlen($name) > 160 || ! $this->input->isInteractive()) {
                $this->error('Conta nova exige nome e senha digitada no terminal interativo.');

                return self::INVALID;
            }
            $password = (string) $this->secret('Senha da conta (mínimo 12 caracteres)');
            if (mb_strlen($password) < 12 || $password !== (string) $this->secret('Confirme a senha')) {
                $this->error('Senha inválida ou confirmação diferente.');

                return self::INVALID;
            }
        }
        try {
            $ok = DB::connection('platform')->transaction(function () use ($municipality, $actor, $email, $name, $password): bool {
                $user = User::query()->where('email', $email)->lockForUpdate()->first();
                if ($user === null) {
                    if ($password === null) {
                        return false;
                    }
                    $user = User::query()->create([
                        'id' => (string) Str::uuid(), 'email' => $email, 'name' => $name,
                        'status' => 'active', 'password' => Hash::make($password),
                    ]);
                }
                if ($user->status !== 'active' || Membership::query()->where('user_id', $user->id)
                    ->where('municipality_id', $municipality->id)->where('status', 'active')
                    ->where('role', '<>', Access::SOCIAL)->exists()) {
                    return false;
                }
                $membership = Membership::query()->where('user_id', $user->id)->where('municipality_id', $municipality->id)
                    ->where('role', Access::SOCIAL)->lockForUpdate()->first();
                if ($membership !== null) {
                    return $membership->status === 'active';
                }
                $membership = Membership::query()->create([
                    'id' => (string) Str::uuid(), 'user_id' => $user->id, 'municipality_id' => $municipality->id,
                    'role' => Access::SOCIAL, 'status' => 'active',
                ]);
                app(AuditTrail::class)->record('platform', 'primeira-infancia.membership.created', Membership::class, $membership->id, userId: $actor->id);

                return true;
            });
        } catch (Throwable) {
            $ok = false;
        }
        if (! $ok) {
            $this->error('Vínculo recusado. Use uma conta ativa exclusiva, sem outros perfis municipais.');

            return self::FAILURE;
        }
        $this->info('Conta do Cadastro Único disponível. Ative o segundo fator antes do primeiro encaminhamento.');

        return self::SUCCESS;
    }
}
