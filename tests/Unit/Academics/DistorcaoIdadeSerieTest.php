<?php

namespace Tests\Unit\Academics;

use App\Academics\DistorcaoIdadeSerie;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DistorcaoIdadeSerieTest extends TestCase
{
    public function test_idade_no_inicio_do_ano_e_acima_da_recomendada(): void
    {
        $service = new DistorcaoIdadeSerie;
        $reference = Carbon::parse('2026-02-02');
        $this->assertFalse($service->calcular(Carbon::parse('2019-02-03'), $reference, 6)['distorcao']);
        $this->assertTrue($service->calcular(Carbon::parse('2019-02-02'), $reference, 6)['distorcao']);
        $this->assertTrue($service->calcular(Carbon::parse('2018-02-02'), $reference, 6)['distorcao']);
        $this->assertSame(8, $service->calcular(Carbon::parse('2018-02-02'), $reference, 6)['idade']);
        $this->assertNull($service->calcular(null, $reference, 6));
        $this->assertNull($service->calcular(Carbon::parse('2027-01-01'), $reference, 6));
    }

    public function test_etapa_inep_prevalece_e_sugestao_e_provisoria(): void
    {
        $service = new DistorcaoIdadeSerie;
        $class = new SchoolClass(['name' => '3º Ano A', 'stage' => 'Ensino Fundamental']);
        $stage = $service->etapa($class, null);
        $this->assertSame(['idade' => null, 'etapa' => null, 'motivo' => 'etapa_ausente', 'sugerida' => true], $stage);
        $classification = $service->classificar(Carbon::parse('2010-01-01'), Carbon::parse('2026-02-02'), $stage);
        $this->assertSame(0, $classification['eligible']);
        $this->assertSame(0, $classification['distorted']);
        $this->assertSame(1, $classification['unclassified']);
        $this->assertSame(['idade' => 14, 'etapa' => 41, 'motivo' => null, 'sugerida' => false], $service->etapa($class, new SchoolClassCensus(['inep_stage_code' => 41, 'class_type' => 6])));
        foreach ([1, 2, 3, 22, 23, 56, 69, 70, 72] as $code) {
            $this->assertNull($service->etapa($class, new SchoolClassCensus(['inep_stage_code' => $code, 'class_type' => 6]))['idade']);
        }
        $this->assertNull($service->etapa($class, new SchoolClassCensus(['inep_stage_code' => 16, 'class_type' => 5]))['idade']);
    }
}
