<?php

namespace Tests\Unit\Academics;

use App\Academics\DistorcaoIdadeSerie;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DistorcaoMetodologiaTest extends TestCase
{
    public function test_todas_as_series_regulares_e_aniversarios_no_limite(): void
    {
        $service = new DistorcaoIdadeSerie;
        $reference = Carbon::parse('2027-02-08');
        $class = new SchoolClass;
        foreach ([14 => 6, 15 => 7, 16 => 8, 17 => 9, 18 => 10, 19 => 11, 20 => 12, 21 => 13, 41 => 14,
            25 => 15, 26 => 16, 27 => 17, 28 => 18] as $code => $age) {
            $stage = $service->etapa($class, new SchoolClassCensus(['inep_stage_code' => $code, 'class_type' => 6]));
            $this->assertSame($age, $stage['idade']);
            $limit = $reference->copy()->subYears($age + 1);
            foreach ([$limit->copy()->subDay(), $limit, $limit->copy()->addDay()] as $i => $birth) {
                $result = $service->classificar($birth, $reference, $stage);
                $this->assertSame(1, $result['eligible']);
                $this->assertSame($i < 2 ? 1 : 0, $result['distorted']);
                $this->assertSame(0, $result['unclassified']);
            }
        }
    }

    public function test_codigos_individuais_e_etapas_excluidas_sem_texto_livre(): void
    {
        $service = new DistorcaoIdadeSerie;
        $class = new SchoolClass(['name' => '9º Ano', 'stage' => 'Ensino Fundamental', 'modality' => 'EJA']);
        foreach ([22, 23, 56, null] as $code) {
            $census = new SchoolClassCensus(['inep_stage_code' => $code, 'class_type' => 6]);
            $this->assertSame(7, $service->etapa($class, $census, 15)['idade']);
            $this->assertNull($service->etapa($class, $census)['idade']);
            $this->assertNull($service->etapa($class, $census, 999)['idade']);
        }
        foreach ([1, 2, 3, 67, 69, 70, 71, 72, 73, 74, 29, 35, 36, 37, 38, 39, 40, 64, 68, 75] as $code) {
            $stage = $service->etapa($class, new SchoolClassCensus(['inep_stage_code' => $code, 'class_type' => 6]));
            $this->assertNull($stage['idade']);
            $this->assertSame(1, $service->classificar(Carbon::parse('2000-01-01'), Carbon::parse('2027-02-08'), $stage)['unclassified']);
        }
        foreach ([4, 5] as $type) {
            $this->assertSame('tipo_nao_elegivel', $service->etapa($class, new SchoolClassCensus(['inep_stage_code' => 14, 'class_type' => $type]), 14)['motivo']);
        }
        $census = new SchoolClassCensus(['inep_stage_code' => 14, 'class_type' => 6]);
        $expected = $service->etapa($class, $census);
        $class->fill(['name' => 'Texto diferente', 'stage' => 'Educação Infantil', 'modality' => 'Regular']);
        $this->assertSame($expected, $service->etapa($class, $census));
        $this->assertSame('etapa_ausente', $service->etapa($class, null)['motivo']);
        $this->assertSame('nascimento_ausente', $service->classificar(null, Carbon::parse('2027-02-08'), $expected)['motivo']);
        $this->assertSame('nascimento_posterior', $service->classificar(Carbon::parse('2027-02-09'), Carbon::parse('2027-02-08'), $expected)['motivo']);
        $this->assertSame('referencia_ausente', $service->classificar(Carbon::parse('2018-01-01'), null, $expected)['motivo']);
    }
}
