<?php

namespace App\Console\Commands;

use App\Audit\AuditTrail;
use App\Models\Platform\Municipality;
use App\Models\User;
use App\PrimeiraInfancia\Access;
use App\PrimeiraInfancia\Records;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class PrimeiraInfanciaRetention extends Command
{
    protected $signature = 'astuti:primeira-infancia-retencao
        {municipio}
        {--responsavel= : E-mail da autoridade municipal responsável}
        {--executar : Anonimizar definitivamente os registros vencidos}';

    protected $description = 'Confere ou anonimiza fichas com prazo de retenção encerrado, sem expor dados pessoais.';

    public function handle(TenantContext $context, Access $access): int
    {
        $municipality = Municipality::query()->where('slug', $this->argument('municipio'))->where('status', 'active')
            ->whereIn('db_key', array_keys((array) config('tenancy.connections', [])))->first();
        $actor = User::query()->where('email', (string) $this->option('responsavel'))->where('status', 'active')->first();
        $deployed = config('tenancy.deployed_db_key');
        if ($municipality === null || $actor === null || $access->role($actor, $municipality) !== 'education'
            || (filled($deployed) && $municipality->db_key !== $deployed)) {
            $this->error('Informe a Prefeitura configurada e a autoridade municipal ativa.');

            return self::INVALID;
        }

        try {
            return $context->runFor($municipality, function () use ($actor): int {
                $db = DB::connection('tenant');
                if (! $this->option('executar')) {
                    $count = $db->table('pi_referrals as r')->join('pi_batches as b', 'b.id', '=', 'r.batch_id')
                        ->where('b.expires_on', '<=', today('America/Sao_Paulo')->toDateString())->count();
                    $this->info("Fichas vencidas: {$count}. Nada foi alterado.");

                    return self::SUCCESS;
                }
                if (app()->environment('production') && $db->selectOne('SELECT current_user AS name')->name !== 'astuti_migracao') {
                    $this->error('Utilize a conexão administrativa autorizada, não a conta web.');

                    return self::FAILURE;
                }
                $count = $db->transaction(function () use ($db, $actor): int {
                    Records::lock();
                    $removed = (int) $db->selectOne('SELECT pi_anonymize_expired() AS removed')->removed;
                    app(AuditTrail::class)->record('tenant', 'primeira-infancia.retention.anonymized', userId: $actor->id, role: 'server_operator');

                    return $removed;
                });
                $this->info("Fichas anonimizadas: {$count}. Permanecem apenas totais sem identidade individual.");

                return self::SUCCESS;
            });
        } catch (Throwable) {
            $this->error('Não foi possível executar a retenção. Nenhum detalhe pessoal foi exibido.');

            return self::FAILURE;
        }
    }
}
