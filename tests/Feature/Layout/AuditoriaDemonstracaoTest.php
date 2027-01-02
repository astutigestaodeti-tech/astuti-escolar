<?php

namespace Tests\Feature\Layout;

use Tests\Support\TwoMunicipalityTestCase;

/** Auditoria de 02/01/2027: identidade do município fictício de demonstração. */
final class AuditoriaDemonstracaoTest extends TwoMunicipalityTestCase
{
    public function test_enderecos_ficticios_so_rodam_em_monte_sereno(): void
    {
        $this->artisan('astuti:demo-enderecos-ficticios')->assertFailed()
            ->expectsOutputToContain('Só vale para o município fictício de Monte Sereno');
        $this->artisan('astuti:demo-enderecos-ficticios', ['--aplicar' => true])->assertFailed();
    }
}
