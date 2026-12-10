<?php

namespace App\Console\Commands;

use App\Audit\AuditTrail;
use App\Models\Platform\Membership;
use App\Models\User;
use App\Support\EmailNormalizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Throwable;

final class ResetTwoFactorAccount extends Command
{
    protected $signature = 'astuti:segundo-fator-redefinir
        {email : E-mail ou nome de usuário curto da conta}
        {--motivo= : Motivo administrativo, de 10 a 500 caracteres}
        {--confirmar= : Informe REDEFINIR-SEGUNDO-FATOR para efetivar}';

    protected $description = 'Confere ou redefine o segundo fator de uma conta, com revogação de sessões e auditoria.';

    public function handle(): int
    {
        $email = EmailNormalizer::fromLogin((string) $this->argument('email'));
        $confirmation = $this->option('confirmar');
        if ($confirmation !== null && $confirmation !== 'REDEFINIR-SEGUNDO-FATOR') {
            $this->error('Confirmação incorreta. Nada foi alterado.');

            return self::INVALID;
        }

        try {
            if ($confirmation === null) {
                $user = User::query()->where('email', $email)->first();
                if ($user === null || $user->status !== 'active') {
                    return $this->refuseAccount($user);
                }
                $roles = Membership::query()->where('user_id', $user->id)->where('status', 'active')->distinct()->orderBy('role')->pluck('role')->implode(', ');
                $this->line('Conta: '.$user->name.' ('.$user->email.')');
                $this->line('Papéis ativos: '.($roles !== '' ? $roles : 'nenhum'));
                $this->line('Segundo fator ativo: '.($user->two_factor_confirmed_at !== null ? 'sim' : 'não'));
                $this->info('Modo de conferência. Nada foi alterado.');

                return self::SUCCESS;
            }

            $reason = trim((string) $this->option('motivo'));
            // Não aceitar códigos, chaves, hashes ou texto de controle no motivo.
            if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500
                || preg_match('/[\x00-\x1f\x7f]|(?<!\d)\d{6}(?!\d)|\b[0-9a-f]{16,}\b/iu', $reason) || preg_match('/\b[A-Z2-7]{16,}\b/u', $reason)) {
                $this->error('Informe motivo administrativo de 10 a 500 caracteres, sem senhas, chaves ou códigos.');

                return self::INVALID;
            }

            $operator = $this->operator();
            if ($operator === null) {
                $this->error('Não foi possível identificar o usuário do sistema operacional. Nada foi alterado.');

                return self::FAILURE;
            }

            $db = DB::connection('platform');
            if (config('session.driver') === 'database' && DB::connection(config('session.connection'))->getName() !== $db->getName()) {
                $this->error('O banco de sessões precisa ser o da plataforma para a redefinição atômica.');

                return self::FAILURE;
            }

            $result = $db->transaction(function () use ($db, $email, $reason, $operator): int {
                $user = User::query()->where('email', $email)->lockForUpdate()->first();
                if ($user === null || $user->status !== 'active') {
                    return $this->refuseAccount($user);
                }

                $wasEnabled = $user->two_factor_confirmed_at !== null;
                $user->forceFill([
                    'two_factor_secret' => null,
                    'two_factor_pending_secret' => null,
                    'two_factor_confirmed_at' => null,
                    'two_factor_recovery_codes' => null,
                    'two_factor_last_step' => null,
                    'two_factor_failed_attempts' => 0,
                    'two_factor_locked_until' => null,
                    'remember_token' => null,
                    'two_factor_reset_generation' => Str::uuid()->toString(),
                ])->save();

                // A produção mantém as sessões na plataforma. A geração
                // persistente invalida também sessões em arquivo/cache/cookie
                // e uma sessão antiga regravada por requisição em andamento.
                $sessions = $db->table(config('session.driver') === 'database' ? config('session.table', 'sessions') : 'sessions')
                    ->where('user_id', $user->id)->delete();

                app(AuditTrail::class)->record(
                    connection: 'platform',
                    action: 'auth.two_factor_reset_by_operator',
                    auditableType: User::class,
                    auditableId: $user->id,
                    before: ['two_factor_enabled' => $wasEnabled],
                    after: ['two_factor_enabled' => false, 'reason' => $reason, 'os_operator' => $operator, 'sessions_revoked' => $sessions],
                    role: 'server_operator',
                );

                return self::SUCCESS;
            });
            if ($result === self::SUCCESS) {
                $this->info('Segundo fator redefinido. Sessões anteriores revogadas. No próximo login, configure o novo autenticador.');
            }

            return $result;
        } catch (Throwable) {
            // Uma exceção de SQL pode conter bindings. Não exibir nem
            // propagar o detalhe de uma operação de autenticação.
            $this->error('Não foi possível concluir a operação. Verifique a configuração do servidor. Nenhuma redefinição foi confirmada.');

            return self::FAILURE;
        }
    }

    private function refuseAccount(?User $user): int
    {
        $this->error($user === null ? 'Conta não encontrada.' : 'Conta inativa. A redefinição foi recusada.');

        return self::FAILURE;
    }

    private function operator(): ?string
    {
        // get_current_user() retornaria o dono do arquivo PHP, não o executor.
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $identity = posix_getpwuid(posix_geteuid());
            $name = is_array($identity) ? ($identity['name'] ?? null) : null;
        } else {
            $process = new Process(['whoami']);
            $process->setTimeout(5);
            $process->run();
            $name = $process->isSuccessful() ? trim($process->getOutput()) : null;
        }

        return is_string($name) && $name !== '' && mb_strlen($name) <= 255 && ! preg_match('/[\x00-\x1f\x7f]/', $name)
            ? $name : null;
    }
}
