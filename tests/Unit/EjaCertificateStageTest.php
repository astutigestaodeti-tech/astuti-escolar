<?php

namespace Tests\Unit;

use App\Documents\EjaCertificateStage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EjaCertificateStageTest extends TestCase
{
    #[DataProvider('stages')]
    public function test_classifica_codigos_sem_autorizar_emissao(?int $classCode, ?int $enrollmentCode, ?string $modality, ?string $segment, string $impediment): void
    {
        $this->assertSame([
            'modality' => $modality,
            'segment' => $segment,
            'impediment' => $impediment,
        ], EjaCertificateStage::classify($classCode, $enrollmentCode));
    }

    public static function stages(): array
    {
        return [
            'fic medio' => [67, 67, 'eja_integrada', 'terceiro', 'ensino_medio'],
            'anos iniciais' => [69, 69, 'eja', 'primeiro', 'anos_iniciais'],
            'anos finais' => [70, 70, 'eja', 'segundo', 'conclusao_integral_nao_comprovada'],
            'anos finais sem codigo individual' => [70, null, 'eja', 'segundo', 'conclusao_integral_nao_comprovada'],
            'anos finais com codigo incompativel' => [70, 41, 'eja', 'segundo', 'etapa_individual_incompativel'],
            'ensino medio' => [71, 71, 'eja', 'terceiro', 'ensino_medio'],
            'multi iniciais' => [72, 69, 'eja', 'primeiro', 'anos_iniciais'],
            'multi finais' => [72, 70, 'eja', 'segundo', 'multietapas_fora_do_escopo_atual'],
            'multi ambiguo' => [72, 72, 'eja', 'multietapas', 'etapa_individual_ambigua'],
            'multi sem etapa' => [72, null, 'eja', 'multietapas', 'etapa_individual_ausente'],
            'multi incompativel' => [72, 41, 'eja', 'multietapas', 'etapa_individual_incompativel'],
            'fic fundamental' => [73, 73, 'eja_integrada', 'fundamental_indeterminado', 'eja_integrada_fora_do_escopo'],
            'tecnico medio' => [74, 74, 'eja_integrada', 'terceiro', 'ensino_medio'],
            'desconhecido' => [999, 70, null, null, 'codigo_turma_fora_da_eja'],
            'turma sem codigo' => [null, null, null, null, 'codigo_turma_ausente'],
            'sem fallback individual' => [null, 70, null, null, 'codigo_turma_ausente'],
            'nono ano' => [41, 41, null, null, 'codigo_turma_fora_da_eja'],
            'multi 22' => [22, 41, null, null, 'codigo_turma_fora_da_eja'],
            'multi 23' => [23, 41, null, null, 'codigo_turma_fora_da_eja'],
            'multi 56' => [56, 41, null, null, 'codigo_turma_fora_da_eja'],
            'pre ii' => [2, 2, null, null, 'codigo_turma_fora_da_eja'],
        ];
    }
}
