<?php

namespace Tests\Unit;

use App\Equity\FrequenciaMensalEquidade;
use App\Equity\ProtecaoDeDivulgacao;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ProtecaoDeDivulgacaoEquidadeTest extends TestCase
{
    private function projetar(array $escolas, array $extras = []): array
    {
        return (new ProtecaoDeDivulgacao)->para([
            'exige_projecao_de_divulgacao' => true,
            'disponivel' => true,
            'ano_letivo' => 2027,
            'atributos_na_emissao' => '2027-05-26',
            'escolas' => $escolas,
            ...$extras,
        ]);
    }

    private function universo(array $raca, array $extras = []): array
    {
        return ['vigentes' => array_sum($raca), 'recortes' => ['raca' => $raca], ...$extras];
    }

    private function mensal(int $pessoas, int $comChamada, int $pendencias = 0): array
    {
        return [
            'vinculos' => $pessoas + 2,
            'pessoas_distintas' => $pessoas,
            'pessoas_com_chamada' => $comChamada,
            'pessoas_com_presenca' => $comChamada,
            'pessoas_com_ausencia' => 0,
            'dias_com_chamada' => 10 * $comChamada,
            'presencas' => 10 * $comChamada,
            'percentual' => 100,
            'vinculos_com_pendencia' => $pendencias,
            'vinculos_pendentes_ou_cobertura_incompleta' => $pendencias,
        ];
    }

    private function desempenho(int $pessoas, int $comNota, int $pendencias = 0): array
    {
        return [
            'vigentes' => $pessoas,
            'vinculos_com_nota' => $comNota,
            'soma_medias' => 7.0 * $comNota,
            'media_notas' => 7.0,
            'pendencias_universo' => 0,
            'pendencias_notas' => $pendencias,
            'vinculos_com_pendencia' => $pendencias,
            'aprovados' => $pessoas,
            'retidos' => 0,
            'outros' => 0,
            'resultados_em_revisao' => 0,
            'sem_resultado_confirmado' => 0,
            'taxa_aprovacao' => 100.0,
            'taxa_retencao' => 0.0,
        ];
    }

    private function assertProtegida(array $celula, string $motivo = 'grupo_pequeno'): void
    {
        $this->assertNull($celula['valor']);
        $this->assertSame($motivo, $celula['motivo']);
    }

    private function assertMetricaProtegida(array $metrica, string $motivo): void
    {
        $this->assertProtegida($metrica, $motivo);
        $this->assertNull($metrica['numerador']);
        $this->assertNull($metrica['denominador']);
    }

    public function test_limiar_de_quatro_e_cinco_e_zero_nao_e_valor_divulgado(): void
    {
        $projecao = $this->projetar([$this->universo(['branca' => 5, 'preta' => 4, 'parda' => 2, 'amarela' => 0, 'sem_informacao' => 4])]);
        $grupo = $projecao['escolas'][0]['recortes']['raca'];
        $this->assertSame(['valor' => 5, 'motivo' => null], $grupo['branca']);
        $this->assertProtegida($grupo['preta']);
        $this->assertProtegida($grupo['amarela']);
        $this->assertProtegida($grupo['sem_informacao']);
        $this->assertTrue($projecao['projetada_para_divulgacao']);
    }

    public function test_suprime_menor_parcela_complementar_sem_ordenar_por_valor(): void
    {
        $dados = $this->universo(['branca' => 12, 'preta' => 4, 'parda' => 6]);
        $escola = $this->projetar([$dados])['escolas'][0];
        $raca = $escola['recortes']['raca'];
        $this->assertSame(['branca', 'preta', 'parda'], array_keys($raca));
        $this->assertSame(12, $raca['branca']['valor']);
        $this->assertProtegida($raca['preta']);
        $this->assertProtegida($raca['parda'], 'supressao_complementar');
        // O total menos parcelas visíveis é 10, não a célula 4.
        $residual = $escola['total']['valor'] - array_sum(array_column($raca, 'valor'));
        $this->assertSame(10, $residual);
        $this->assertNotSame(4, $residual);
        $alternativa = $this->universo(['branca' => 12, 'preta' => 3, 'parda' => 7]);
        $this->assertSame($escola, $this->projetar([$alternativa])['escolas'][0]);
    }

    public function test_empate_ou_limites_das_faixas_nao_revelam_uma_parcela_oculta(): void
    {
        $raca = $this->projetar([$this->universo(['branca' => 5, 'preta' => 4, 'parda' => 5])])['escolas'][0]['recortes']['raca'];
        $this->assertProtegida($raca['preta']);
        $this->assertProtegida($raca['branca'], 'supressao_complementar');
        $this->assertProtegida($raca['parda'], 'supressao_complementar');
    }

    public function test_total_de_escola_protegido_nao_pode_ser_reconstruido_pela_rede_ou_recortes(): void
    {
        $saida = $this->projetar([
            'escola-b' => $this->universo(['branca' => 12]),
            'escola-a' => $this->universo(['branca' => 4]),
            'escola-c' => $this->universo(['branca' => 6]),
        ]);
        $this->assertSame(22, $saida['rede']['valor']);
        $this->assertSame(12, $saida['escolas'][0]['total']['valor']);
        $this->assertProtegida($saida['escolas'][1]['total']);
        $this->assertProtegida($saida['escolas'][2]['total'], 'supressao_complementar');
        $this->assertProtegida($saida['escolas'][2]['recortes']['raca']['branca'], 'supressao_complementar');
        $this->assertSame(10, $saida['rede']['valor'] - array_sum(array_column(array_column($saida['escolas'], 'total'), 'valor')));
    }

    public function test_total_tambem_e_ocultado_quando_faixas_fixam_todas_as_parcelas(): void
    {
        $saida = $this->projetar([$this->universo(['branca' => 5, 'preta' => 0])]);
        $this->assertProtegida($saida['escolas'][0]['total'], 'supressao_complementar');
        $this->assertProtegida($saida['rede'], 'supressao_complementar');
    }

    public function test_agregacao_mensal_conta_a_mesma_pessoa_uma_vez_sem_expor_identificadores(): void
    {
        // Exercitar a agregação real sem abrir conexão de banco: cada linha
        // representa um vínculo já selecionado e autorizado pelo serviço.
        $classe = new ReflectionClass(FrequenciaMensalEquidade::class);
        $servico = $classe->newInstanceWithoutConstructor();
        $grupo = $classe->getMethod('contagensVazias')->invoke($servico);
        $somar = $classe->getMethod('somar');
        foreach ([['pessoa-a', 1, 0], ['pessoa-a', 0, 1], ['pessoa-b', 1, 0], ['pessoa-c', 0, 0]] as [$pessoa, $p, $f]) {
            $somar->invokeArgs($servico, [&$grupo, [
                'aluno' => $pessoa,
                'situacao' => 'completa',
                'fonte_divergente' => false,
                'projecao' => ['dias_com_chamada' => $p + $f, 'presencas' => $p, 'faltas' => $f, 'justificadas' => 0, 'percentual' => $p + $f === 0 ? null : 100 * $p, 'pendencias' => []],
            ]]);
        }
        $classe->getMethod('finalizar')->invokeArgs($servico, [&$grupo]);
        $this->assertSame(4, $grupo['vinculos']);
        $this->assertSame(3, $grupo['pessoas_distintas']);
        $this->assertSame(2, $grupo['pessoas_com_chamada']);
        $this->assertSame(2, $grupo['pessoas_com_presenca']);
        $this->assertSame(1, $grupo['pessoas_com_ausencia']);
        $this->assertSame(66, $grupo['percentual']);
        $this->assertArrayNotHasKey('_pessoas', $grupo);
        $this->assertStringNotContainsString('pessoa-a', json_encode($grupo, JSON_THROW_ON_ERROR));
    }

    public function test_frequencia_usa_pessoas_distintas_e_nao_vinculos_ou_dias(): void
    {
        $total = $this->mensal(4, 4);
        $saida = $this->projetar([['total' => $total, 'recortes' => []]], ['pessoas_distintas_rede' => 4]);
        $this->assertProtegida($saida['escolas'][0]['total']);
        $this->assertMetricaProtegida($saida['escolas'][0]['total']['metricas']['percentual'], 'grupo_pequeno');
        $total = $this->mensal(6, 4);
        $saida = $this->projetar([['total' => $total, 'recortes' => []]], ['pessoas_distintas_rede' => 6]);
        $this->assertSame(6, $saida['escolas'][0]['total']['valor']);
        $this->assertMetricaProtegida($saida['escolas'][0]['total']['metricas']['percentual'], 'grupo_pequeno');
    }

    public function test_sem_chamadas_prevalece_sobre_grupo_pequeno_sem_expor_termos(): void
    {
        foreach ([
            $this->mensal(3, 0),
            $this->mensal(6, 0),
            [...$this->mensal(6, 2), 'dias_com_chamada' => 0],
            [...$this->mensal(6, 0), 'dias_com_chamada' => 8],
        ] as $grupo) {
            $saida = $this->projetar([['total' => $grupo, 'recortes' => []]], [
                'pessoas_distintas_rede' => $grupo['pessoas_distintas'],
            ]);
            $this->assertMetricaProtegida($saida['escolas'][0]['total']['metricas']['percentual'], 'sem_chamadas');
        }

        $grupo = $this->mensal(6, 3);
        $saida = $this->projetar([['total' => $grupo, 'recortes' => []]], ['pessoas_distintas_rede' => 6]);
        $this->assertMetricaProtegida($saida['escolas'][0]['total']['metricas']['percentual'], 'grupo_pequeno');

        // Nulo não demonstra ausência de chamadas.
        $grupo = [...$this->mensal(6, 6), 'dias_com_chamada' => null, 'pessoas_com_chamada' => null];
        $saida = $this->projetar([['total' => $grupo, 'recortes' => []]], ['pessoas_distintas_rede' => 6]);
        $this->assertMetricaProtegida($saida['escolas'][0]['total']['metricas']['percentual'], 'base_nao_comprovada');
    }

    public function test_sem_chamadas_nao_revela_parcelas_de_escola_inteira_protegida(): void
    {
        $saida = $this->projetar([[
            'total' => $this->mensal(3, 0),
            'recortes' => ['raca' => ['branca' => $this->mensal(3, 0)]],
        ]], ['pessoas_distintas_rede' => 3]);
        $escola = $saida['escolas'][0];
        $this->assertProtegida($escola['total']);
        $this->assertMetricaProtegida($escola['total']['metricas']['percentual'], 'sem_chamadas');
        $this->assertMetricaProtegida($escola['recortes']['raca']['branca']['metricas']['percentual'], 'supressao_complementar');
    }

    public function test_frequencia_com_cinco_pessoas_e_sem_pendencias_pode_exibir_a_metrica(): void
    {
        $saida = $this->projetar([['total' => $this->mensal(5, 5), 'recortes' => []]], ['pessoas_distintas_rede' => 5]);
        $this->assertSame(['valor' => 100, 'numerador' => 50, 'denominador' => 50, 'motivo' => null], $saida['escolas'][0]['total']['metricas']['percentual']);
    }

    public function test_pendencia_impede_taxa_e_protege_ambos_os_termos(): void
    {
        $saida = $this->projetar([['total' => $this->mensal(8, 8, 1), 'recortes' => []]], ['pessoas_distintas_rede' => 8]);
        $this->assertMetricaProtegida($saida['escolas'][0]['total']['metricas']['percentual'], 'pendencia');
        $saida = $this->projetar([['total' => $this->desempenho(8, 8, 1), 'recortes' => []]]);
        $this->assertMetricaProtegida($saida['escolas'][0]['total']['metricas']['media_notas'], 'pendencia');
        $this->assertMetricaProtegida($saida['escolas'][0]['total']['metricas']['taxa_aprovacao'], 'pendencia');
    }

    public function test_media_com_quatro_notas_nao_divulga_soma_nem_denominador(): void
    {
        $saida = $this->projetar([['total' => $this->desempenho(10, 4), 'recortes' => []]]);
        $this->assertMetricaProtegida($saida['escolas'][0]['total']['metricas']['media_notas'], 'grupo_pequeno');
        $saida = $this->projetar([['total' => $this->desempenho(10, 5), 'recortes' => []]]);
        $this->assertSame(['valor' => 7.0, 'numerador' => 35.0, 'denominador' => 5, 'motivo' => null], $saida['escolas'][0]['total']['metricas']['media_notas']);
    }

    public function test_cobertura_protege_sem_informacao_e_nao_declarado(): void
    {
        $saida = $this->projetar([['vigentes' => 11, 'candidatos' => 12, 'pendentes_universo' => 1,
            'cobertura' => ['raca' => ['informado' => 5, 'nao_declarado' => 2, 'sem_informacao' => 4, 'pendentes_universo' => 1]]]]);
        $grupo = $saida['escolas'][0]['cobertura']['raca'];
        $this->assertSame(5, $grupo['informado']['valor']);
        $this->assertProtegida($grupo['nao_declarado']);
        $this->assertProtegida($grupo['sem_informacao']);
        $this->assertArrayNotHasKey('pendentes_universo', $grupo);
    }

    public function test_transferencia_nao_transforma_soma_das_escolas_em_pessoas_distintas_na_rede(): void
    {
        $saida = $this->projetar([
            ['total' => $this->mensal(5, 5), 'recortes' => []],
            ['total' => $this->mensal(5, 5), 'recortes' => []],
        ], ['pessoas_distintas_rede' => 9]);
        $this->assertProtegida($saida['rede'], 'supressao_complementar');
        $this->assertSame(5, $saida['escolas'][0]['total']['valor']);
        $this->assertSame(5, $saida['escolas'][1]['total']['valor']);
    }

    public function test_ausencia_da_prova_de_pessoas_distintas_falha_fechado(): void
    {
        $total = $this->mensal(6, 6);
        unset($total['pessoas_distintas'], $total['pessoas_com_chamada']);
        $saida = $this->projetar([['total' => $total, 'recortes' => []]]);
        $this->assertProtegida($saida['escolas'][0]['total'], 'base_nao_comprovada');
        $this->assertMetricaProtegida($saida['escolas'][0]['total']['metricas']['percentual'], 'base_nao_comprovada');
    }

    public function test_taxa_com_numerador_pequeno_nao_divulga_nenhuma_das_taxas_complementares(): void
    {
        $total = [...$this->desempenho(10, 10), 'aprovados' => 6, 'retidos' => 4, 'taxa_aprovacao' => 60.0, 'taxa_retencao' => 40.0];
        $saida = $this->projetar([['total' => $total, 'recortes' => []]]);
        $this->assertMetricaProtegida($saida['escolas'][0]['total']['metricas']['taxa_aprovacao'], 'grupo_pequeno');
        $this->assertMetricaProtegida($saida['escolas'][0]['total']['metricas']['taxa_retencao'], 'grupo_pequeno');
    }

    public function test_ppi_nao_reconstroi_categoria_racial_oculta_e_saida_nao_carrega_identificadores(): void
    {
        $dados = $this->universo(['branca' => 12, 'preta' => 4, 'parda' => 6, 'indigena' => 0], [
            'raca_agregada_ppi' => 10,
            'alocacoes' => [['turma' => 'turma-ficticia', 'nome' => 'Nome fictício', 'aluno' => 'aluno-ficticio', 'matricula' => 'matricula-ficticia']],
            'nome' => 'Nome fictício',
        ]);
        $saida = $this->projetar(['escola-ficticia' => $dados], ['nome' => 'Nome fictício', 'aluno' => 'aluno-ficticio', 'matricula' => 'matricula-ficticia']);
        $this->assertProtegida($saida['escolas'][0]['recortes']['raca_agregada_ppi']['ppi'], 'supressao_complementar');
        $json = json_encode($saida, JSON_THROW_ON_ERROR);
        foreach (['escola-ficticia', 'turma-ficticia', 'aluno-ficticio', 'matricula-ficticia', '"aluno"', '"matricula"', '"nome"', 'student_id', 'enrollment_id', 'Nome fictício'] as $proibido) {
            $this->assertStringNotContainsString($proibido, $json);
        }
    }
}
