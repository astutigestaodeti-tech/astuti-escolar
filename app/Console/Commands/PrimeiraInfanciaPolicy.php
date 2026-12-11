<?php

namespace App\Console\Commands;

use App\Audit\AuditTrail;
use App\Models\Platform\Municipality;
use App\Models\User;
use App\PrimeiraInfancia\Access;
use App\PrimeiraInfancia\Intake;
use App\PrimeiraInfancia\Records;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class PrimeiraInfanciaPolicy extends Command
{
    protected $signature = 'astuti:primeira-infancia-politica
        {municipio}
        {--responsavel= : E-mail da gestão municipal que autorizou a política}
        {--corte=03-31 : Mês e dia de corte anual}
        {--organizar=5 : Dia de organização}
        {--enviar=10 : Dia de envio}
        {--devolver=31 : Dia de devolutiva, limitado ao fim do mês}
        {--retencao= : Dias de retenção, conforme política aprovada}
        {--territorio=* : Território municipal (repita a opção para cada bairro)}
        {--confirmar : Gravar a política conferida}';

    protected $description = 'Confere ou registra a política municipal de prazos da primeira infância.';

    public function handle(TenantContext $context, Access $access): int
    {
        $municipality = Municipality::query()->where('slug', $this->argument('municipio'))->where('status', 'active')
            ->whereIn('db_key', array_keys((array) config('tenancy.connections', [])))->first();
        $actor = User::query()->where('email', (string) $this->option('responsavel'))->where('status', 'active')->first();
        $deployed = config('tenancy.deployed_db_key');
        $cutoff = (string) $this->option('corte');
        $prepare = filter_var($this->option('organizar'), FILTER_VALIDATE_INT);
        $send = filter_var($this->option('enviar'), FILTER_VALIDATE_INT);
        $return = filter_var($this->option('devolver'), FILTER_VALIDATE_INT);
        $retention = filter_var($this->option('retencao'), FILTER_VALIDATE_INT);
        if ($municipality === null || $actor === null || $access->role($actor, $municipality) !== 'education'
            || (filled($deployed) && $municipality->db_key !== $deployed)
            || preg_match('/\A(\d{2})-(\d{2})\z/', $cutoff, $parts) !== 1
            || ! checkdate((int) $parts[1], (int) $parts[2], 2027)
            || $prepare === false || $send === false || $return === false || $retention === false
            || $prepare < 1 || $send < $prepare || $return < $send || $return > 31
            || $retention < 30 || $retention > 3650) {
            $this->error('Confira a Prefeitura, a autoridade municipal, as datas e a retenção aprovada (30 a 3650 dias).');

            return self::INVALID;
        }
        $territories = array_values(array_unique(array_map(Intake::territoryKey(...), $this->option('territorio'))));
        if (count($territories) > 500 || array_filter($territories, fn ($value) => $value === '' || strlen($value) > 120 || preg_match('/[\\x00-\\x1f\\x7f]/', $value) === 1 || $value === Intake::OTHER) !== []) {
            $this->error('Informe apenas nomes válidos de territórios municipais.');

            return self::INVALID;
        }
        sort($territories);
        $this->info('Territórios informados: '.count($territories).'. A opção Outro / não informado é automática. Sem opções, a lista atual será preservada.');
        $this->line("Corte: {$cutoff}; organização: {$prepare}; envio: {$send}; devolutiva: {$return}; retenção: {$retention} dias.");
        if (! $this->option('confirmar')) {
            $this->info('Conferência apenas. Nada foi gravado.');

            return self::SUCCESS;
        }

        try {
            return $context->runFor($municipality, function () use ($actor, $parts, $prepare, $send, $return, $retention, $territories): int {
                $db = DB::connection('tenant');
                if (app()->environment('production') && $db->selectOne('SELECT current_user AS name')->name !== 'astuti_migracao') {
                    $this->error('Utilize a conexão administrativa autorizada, não a conta web.');

                    return self::FAILURE;
                }
                $db->transaction(function () use ($db, $actor, $parts, $prepare, $send, $return, $retention, $territories): void {
                    Records::lock();
                    $previous = $db->table('pi_settings')->where('id', 1)->first();
                    $db->table('pi_settings')->updateOrInsert(['id' => 1], [
                        'cutoff_month' => (int) $parts[1], 'cutoff_day' => (int) $parts[2],
                        'prepared_day' => $prepare, 'sent_day' => $send, 'return_day' => $return,
                        'retention_days' => $retention,
                        'territories' => $territories === [] ? ($previous->territories ?? '[]') : json_encode($territories, JSON_THROW_ON_ERROR),
                        'updated_by' => $actor->id, 'updated_at' => now(),
                    ]);
                    app(AuditTrail::class)->record('tenant', 'primeira-infancia.policy.configured', userId: $actor->id, role: 'server_operator');
                });
                $this->info('Política registrada para novos lotes. Prazos dos lotes anteriores preservados.');

                return self::SUCCESS;
            });
        } catch (Throwable) {
            $this->error('Não foi possível registrar a política. Confira a conexão e as permissões administrativas.');

            return self::FAILURE;
        }
    }
}
