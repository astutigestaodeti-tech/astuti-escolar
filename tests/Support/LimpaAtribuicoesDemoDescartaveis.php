<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Limpa somente as atribuições criadas pelo preparo fictício nos testes. */
trait LimpaAtribuicoesDemoDescartaveis
{
    private ?array $demoCleanupSettings = null;

    protected function rememberDemoCleanupSettings(array $settings): void
    {
        $this->demoCleanupSettings = $settings;
    }

    protected function limparAtribuicoesDemoDescartaveis(): void
    {
        if ($this->demoCleanupSettings === null) {
            return;
        }
        $name = (string) getenv('TENANCY_TEST_DB_B');
        if (getenv('TENANCY_INTEGRATION') !== '1'
            || ! preg_match('/\A[a-z0-9_]+_test\z/D', $name)
            || $name !== ($this->demoCleanupSettings['database'] ?? null)
            || $name === (string) getenv('PLATFORM_DB_DATABASE')
            || $name === (string) getenv('TENANCY_TEST_DB_A')) {
            throw new RuntimeException('Limpeza de atribuições somente no banco descartável B.');
        }

        // Usar a configuração guardada pelo setUp, não a que um teste de
        // conexão insegura ou município inativo possa ter modificado.
        config()->set('database.connections.demo_cleanup', $this->demoCleanupSettings);
        DB::purge('demo_cleanup');
        try {
            $db = DB::connection('demo_cleanup');
            if ($db->selectOne('SELECT current_database() AS name')->name !== $name) {
                throw new RuntimeException('Banco descartável divergente.');
            }
            if (Schema::connection('demo_cleanup')->hasTable('pnae_nutritionist_assignments')
                && Schema::connection('demo_cleanup')->hasTable('pnae_nutritionist_assignment_schools')) {
                // Antes de o próximo setUp remover usuários e escolas.
                $db->statement('TRUNCATE TABLE pnae_nutritionist_assignment_schools, pnae_nutritionist_assignments');
            }
        } finally {
            DB::purge('demo_cleanup');
            config()->set('database.connections.demo_cleanup', null);
        }
    }
}
