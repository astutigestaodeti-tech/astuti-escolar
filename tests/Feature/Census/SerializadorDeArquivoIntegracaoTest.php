<?php

namespace Tests\Feature\Census;

use App\Educacenso\MontagemDaEscola;
use App\Educacenso\SerializadorDeArquivo;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolCensus;
use App\Models\Tenant\SchoolYear;
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class SerializadorDeArquivoIntegracaoTest extends TwoMunicipalityTestCase
{
    public function test_montagem_real_com_recusas_nao_gera_arquivo(): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $ano = SchoolYear::query()->create(['id' => (string) Str::uuid(), 'year' => 2026,
                'start_date' => '2026-02-01', 'end_date' => '2026-12-18', 'status' => 'active']);
            $escola = School::query()->findOrFail(self::ESCOLA_A1);
            SchoolCensus::query()->create(['school_id' => $escola->id, 'operating_status' => 1, 'administrative_dependency' => 3]);
            $montagem = app(MontagemDaEscola::class)->para($escola, $ano, '2026-05-27');
            $this->assertFalse($montagem['pronta']);
            $resultado = app(SerializadorDeArquivo::class)->para(collect([$escola]), $ano, '2026-05-27');
            $this->assertSame([], $resultado['lotes']);
            $this->assertSame(1, $resultado['resumo']['total_excluidas']);
            $this->assertSame('montagem', $resultado['resumo']['escolas'][0]['motivo']);
            $this->assertSame($montagem['recusas'], array_sum($resultado['resumo']['escolas'][0]['recusas_por_registro']));
            $this->assertGreaterThan(0, $resultado['resumo']['escolas'][0]['recusas_por_registro']['00']);
        });
    }
}
