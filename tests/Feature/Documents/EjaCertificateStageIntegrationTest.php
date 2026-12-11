<?php

namespace Tests\Feature\Documents;

use App\Documents\CompletionCertificate;
use App\Documents\EjaCertificateStage;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\StudentEnrollment;
use App\Tenancy\TenantContext;
use Tests\Support\CertificadoTelasFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class EjaCertificateStageIntegrationTest extends TwoMunicipalityTestCase
{
    use CertificadoTelasFixtures;

    public function test_classificacao_usa_codigo_da_turma_e_nao_texto_livre(): void
    {
        [, $neutral] = $this->certificadoFixture(false, 'Turma Azul');
        [, $withoutCode] = $this->certificadoFixture(false, 'EJA 2º segmento');

        app(TenantContext::class)->runFor($this->municipioA, function () use ($neutral, $withoutCode): void {
            $entry = StudentEnrollment::query()->findOrFail($neutral);
            SchoolClassCensus::query()->updateOrCreate(['school_class_id' => $entry->school_class_id], ['inep_stage_code' => 70]);
            $entry->inep_stage_code = 70;
            $this->assertSame(['modality' => 'eja', 'segment' => 'segundo', 'impediment' => 'conclusao_integral_nao_comprovada'], EjaCertificateStage::forEnrollment($entry));
            $this->assertNull(CompletionCertificate::kind($entry));

            $entry = StudentEnrollment::query()->findOrFail($withoutCode);
            $this->assertSame(['modality' => null, 'segment' => null, 'impediment' => 'codigo_turma_ausente'], EjaCertificateStage::forEnrollment($entry));
            $this->assertNull(CompletionCertificate::kind($entry));
        });
    }

    public function test_classificacao_multietapas_le_etapa_individual(): void
    {
        [, $id] = $this->certificadoFixture(false, 'EJA Multietapas');

        app(TenantContext::class)->runFor($this->municipioA, function () use ($id): void {
            $entry = StudentEnrollment::query()->findOrFail($id);
            SchoolClassCensus::query()->updateOrCreate(['school_class_id' => $entry->school_class_id], ['inep_stage_code' => 72]);
            foreach ([69, 70, 72, null] as $code) {
                // Os casos ambíguos são avaliados em memória, sem gravar código individual inválido.
                $entry->inep_stage_code = $code;
                $this->assertSame(EjaCertificateStage::classify(72, $code), EjaCertificateStage::forEnrollment($entry));
                $this->assertNull(CompletionCertificate::kind($entry));
            }
        });
    }

    public function test_certificado_regular_e_declaracao_infantil_continuam_classificados_como_antes(): void
    {
        $cases = [
            [41, 41, '9º Ano A', 'Ensino Fundamental', 'completion_certificate'],
            [22, 41, 'Multi 8º e 9º ano A', 'Ensino Fundamental', 'completion_certificate'],
            [23, 41, 'Multi 8º e 9º ano B', 'Ensino Fundamental', 'completion_certificate'],
            [56, 41, 'Multi 8º e 9º ano C', 'Ensino Fundamental', 'completion_certificate'],
            [2, 2, 'Pré II', 'Educação infantil', 'infant_stage_declaration'],
        ];

        foreach ($cases as [$classCode, $enrollmentCode, $name, $stage, $kind]) {
            [, $id] = $this->certificadoFixture(false, $name, $stage);
            app(TenantContext::class)->runFor($this->municipioA, function () use ($id, $classCode, $enrollmentCode, $kind): void {
                $entry = StudentEnrollment::query()->findOrFail($id);
                SchoolClassCensus::query()->updateOrCreate(['school_class_id' => $entry->school_class_id], ['inep_stage_code' => $classCode]);
                $entry->inep_stage_code = $enrollmentCode;
                $this->assertSame($kind, CompletionCertificate::kind($entry));
                $this->assertSame('codigo_turma_fora_da_eja', EjaCertificateStage::forEnrollment($entry)['impediment']);
            });
        }
    }
}
