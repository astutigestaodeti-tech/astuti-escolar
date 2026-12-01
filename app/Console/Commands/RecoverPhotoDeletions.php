<?php

namespace App\Console\Commands;

use App\Models\Platform\Municipality;
use App\Photos\PhotoDeletionRecovery;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Throwable;

class RecoverPhotoDeletions extends Command
{
    protected $signature = 'astuti:fotos-recuperar-exclusoes
        {municipio : Slug do município configurado}
        {--confirmar= : Digite RECUPERAR-EXCLUSOES para tentar novamente}';

    protected $description = 'Confere e recupera somente exclusões de fotografias registradas como pendentes.';

    public function handle(TenantContext $context, PhotoDeletionRecovery $recovery): int
    {
        $apply = $this->option('confirmar') !== null;
        if ($apply && $this->option('confirmar') !== 'RECUPERAR-EXCLUSOES') {
            $this->error('Confirmação inválida. Nada foi alterado.');

            return self::INVALID;
        }

        $municipality = Municipality::query()->where('slug', $this->argument('municipio'))
            ->where('status', 'active')->whereIn('db_key', array_keys((array) config('tenancy.connections', [])))->first();
        if ($municipality === null) {
            $this->error('Município indisponível nesta instalação.');

            return self::INVALID;
        }

        try {
            return $context->runFor($municipality, function () use ($recovery, $apply): int {
                $paths = $recovery->pending();
                $this->info(count($paths).' exclusão(ões) pendente(s).');
                if (! $apply) {
                    $this->info('Somente consulta. Nada foi alterado.');

                    return self::SUCCESS;
                }

                $recovered = 0;
                foreach ($paths as $path) {
                    if ($recovery->retry($path)) {
                        $recovered++;
                    }
                }
                $remaining = count($paths) - $recovered;
                $this->info($recovered.' recuperada(s); '.$remaining.' mantida(s) para conferência.');

                return $remaining === 0 ? self::SUCCESS : self::FAILURE;
            });
        } catch (Throwable) {
            $this->error('Não foi possível conferir as exclusões pendentes com segurança.');

            return self::FAILURE;
        }
    }
}
