<?php

namespace Tests\Feature\Tce;

use App\Tce\LeituraProtegidaTce;
use InvalidArgumentException;
use Tests\TestCase;

final class LeituraProtegidaTceTest extends TestCase
{
    private function unidade(int $registros = 50, int $candidatos = 40, int $comprovadas = 30, int $curriculares = 20, int $ativos = 37): array
    {
        $consumidores = [];
        foreach ([
            'painel_rede' => 'status_atual_nao_reconstitui_corte',
            'relatorio_mensal' => 'estoque_atual_nao_e_movimento_da_competencia',
            'conferencia_censo' => 'referencia_censitaria_distinta_do_corte',
            'equidade_universo_bruto' => 'ativos_e_concluidos_com_turma_atual_antes_da_protecao',
        ] as $nome => $recorte) {
            $n = $ativos;
            $consumidores[$nome] = [
                'contagem_na_emissao' => $n, 'diferenca_para_corte' => $n - $comprovadas,
                'motivo' => $n === $comprovadas ? $recorte : 'divergencia_de_contagem',
                'regra_de_recorte' => $recorte,
            ];
        }

        return [
            'matriculas' => [
                'registros_no_ano' => $registros, 'candidatos_no_corte' => $candidatos, 'comprovadas_no_corte' => $comprovadas,
                'curriculares' => $curriculares, 'adicionais' => $comprovadas - $curriculares, 'indeterminadas' => $candidatos - $comprovadas,
                'pendencias' => ['alocacao_ou_janela_indeterminada' => $candidatos - $comprovadas,
                    'conflito_de_vinculos' => min(5, $candidatos - $comprovadas), 'matricula_ativa_com_inicio_posterior_ao_corte' => min(5, $registros - $candidatos),
                    'composicao_ativos_diverge_do_corte' => 1],
            ],
            'consumidores' => $consumidores,
            'calendario' => ['dias_planejados_ano' => 198, 'dias_planejados_ate_corte' => 3, 'minimo_anual_provisorio' => 200,
                'dias_abaixo_referencia' => 2, 'pendencias' => ['planejamento_anual_abaixo_referencia_provisoria' => 1]],
            'cobertura' => ['turmas_com_alocacao_no_periodo' => 1, 'turmas_sem_calendario_explicito' => 0,
                'turmas_dia_esperadas' => 3, 'turmas_dia_com_chamada' => 2, 'turmas_dia_sem_chamada' => 1, 'sessoes_sem_marca' => 1,
                'pendencias' => ['vigencia_do_horario_nao_comprovada' => 1, 'turmas_sem_horario_explicito' => 1,
                    'turma_dia_letivo_sem_chamada' => 1, 'sessao_sem_marca' => 1]],
        ];
    }

    private function fonte(array $escolas): array
    {
        $rede = [];
        foreach ($escolas as $u) {
            foreach (['matriculas', 'calendario', 'cobertura'] as $grupo) {
                foreach ($u[$grupo] as $campo => $valor) {
                    if ($campo === 'pendencias') {
                        $rede[$grupo][$campo] ??= [];
                        foreach ($valor as $motivo => $n) {
                            $rede[$grupo][$campo][$motivo] = ($rede[$grupo][$campo][$motivo] ?? 0) + $n;
                        }
                    } elseif ($campo !== 'minimo_anual_provisorio') {
                        $rede[$grupo] ??= [];
                        $anterior = array_key_exists($campo, $rede[$grupo]) ? $rede[$grupo][$campo] : 0;
                        $rede[$grupo][$campo] = $valor === null || $anterior === null ? null : $anterior + $valor;
                    }
                }
            }
            foreach ($u['consumidores'] as $nome => $c) {
                $rede['consumidores'][$nome] ??= [
                    'contagem_na_emissao' => 0, 'diferenca_para_corte' => 0, 'escolas_com_divergencia' => 0,
                    'escolas_sem_comparacao' => 0, 'pendencias' => [],
                ];
                $a = &$rede['consumidores'][$nome];
                foreach (['contagem_na_emissao', 'diferenca_para_corte'] as $campo) {
                    $a[$campo] = $a[$campo] === null || $c[$campo] === null ? null : $a[$campo] + $c[$campo];
                }
                $a['escolas_sem_comparacao'] += $c['diferenca_para_corte'] === null ? 1 : 0;
                $a['escolas_com_divergencia'] += $c['diferenca_para_corte'] !== null && $c['diferenca_para_corte'] !== 0 ? 1 : 0;
                $a['pendencias'][$c['motivo']] = ($a['pendencias'][$c['motivo']] ?? 0) + 1;
                unset($a);
            }
        }
        if ($escolas !== []) {
            $rede['calendario']['unidade'] = 'escola_dias';
            $rede['calendario']['minimo_anual_provisorio_por_escola'] = 200;
        }

        return [
            'uso_interno' => true, 'exige_projecao_de_divulgacao' => true, 'tipo_exercicio' => 'ano_letivo',
            'exercicio' => 2026, 'corte' => '2026-05-27', 'atributos_na_emissao' => '2026-06-10',
            'estado_validacao' => 'provisorio_C04', 'disponivel' => true,
            'recortes' => ['conferencia_censo' => [
                'exercicio' => 2026, 'referencia_etaria' => '2026-03-31', 'referencia_censitaria' => '2026-05-27',
                'motivo' => 'status_atual_e_referencia_censitaria_distintos_do_corte',
            ]],
            'escolas' => $escolas, 'rede' => $rede,
        ];
    }

    private function projetar(array $fonte): array
    {
        return app(LeituraProtegidaTce::class)->para($fonte);
    }

    private function liberada(int $valor, array $celula): void
    {
        self::assertSame(['valor' => $valor, 'motivo' => null], $celula);
    }

    private function protegida(array $celula, string $motivo = 'supressao_complementar'): void
    {
        self::assertSame(['valor' => null, 'motivo' => $motivo], $celula);
    }

    public function test_escola_pequena_protegida_sem_mascarar_dias_e_turmas_dia(): void
    {
        $r = $this->projetar($this->fonte(['escola-ficticia' => $this->unidade(4, 3, 2, 1, 3)]));
        $p = $r['escolas'][0];
        foreach (['registros_no_ano', 'candidatos_no_corte', 'comprovadas_no_corte', 'curriculares', 'adicionais', 'indeterminadas'] as $campo) {
            self::assertNull($p['matriculas'][$campo]['valor']);
        }
        foreach ($p['consumidores'] as $c) {
            self::assertNull($c['contagem_na_emissao']['valor']);
            self::assertNull($c['diferenca_para_corte']['valor']);
            self::assertSame('comparacao_protegida', $c['motivo']);
        }
        foreach ([$p, $r['rede']] as $u) {
            $this->liberada(3, $u['calendario']['dias_planejados_ate_corte']);
            $this->liberada(2, $u['calendario']['dias_abaixo_referencia']);
            $this->liberada(1, $u['cobertura']['turmas_com_alocacao_no_periodo']);
            $this->liberada(3, $u['cobertura']['turmas_dia_esperadas']);
            $this->liberada(2, $u['cobertura']['turmas_dia_com_chamada']);
            $this->liberada(1, $u['cobertura']['turmas_dia_sem_chamada']);
            $this->liberada(1, $u['cobertura']['sessoes_sem_marca']);
            $this->liberada(1, $u['cobertura']['pendencias']['sessao_sem_marca']);
            $this->liberada(0, $u['cobertura']['turmas_sem_calendario_explicito']);
        }
    }

    public function test_particoes_e_pendencias_nao_reconstituem_parcela_pequena(): void
    {
        $p = $this->projetar($this->fonte(['escola-ficticia' => $this->unidade(50, 40, 38, 30, 45)]))['escolas'][0];
        $this->liberada(40, $p['matriculas']['candidatos_no_corte']);
        foreach (['comprovadas_no_corte', 'indeterminadas', 'curriculares', 'adicionais'] as $campo) {
            $this->protegida($p['matriculas'][$campo]);
        }
        foreach ($p['matriculas']['pendencias'] as $celula) {
            self::assertNull($celula['valor']);
        }
        foreach ($p['consumidores'] as $c) {
            self::assertNull($c['contagem_na_emissao']['valor']);
            self::assertNull($c['diferenca_para_corte']['valor']);
        }
        $p = $this->projetar($this->fonte(['escola-ficticia' => $this->unidade(50, 40, 30, 28, 20)]))['escolas'][0];
        $this->liberada(30, $p['matriculas']['comprovadas_no_corte']);
        $this->protegida($p['matriculas']['curriculares']);
        $this->protegida($p['matriculas']['adicionais']);
    }

    public function test_grupos_liberados_diferenca_assinada_e_recortes_fixos(): void
    {
        $u = $this->unidade(60, 50, 30, 20, 40);
        $u['consumidores']['equidade_universo_bruto']['contagem_na_emissao'] = 10;
        $u['consumidores']['equidade_universo_bruto']['diferenca_para_corte'] = -20;
        $r = $this->projetar($this->fonte(['escola-ficticia' => $u]));
        foreach ([$r['escolas'][0], $r['rede']] as $p) {
            $this->liberada(60, $p['matriculas']['registros_no_ano']);
            $this->liberada(50, $p['matriculas']['candidatos_no_corte']);
            $this->liberada(30, $p['matriculas']['comprovadas_no_corte']);
            $this->liberada(20, $p['matriculas']['curriculares']);
            $this->liberada(10, $p['matriculas']['adicionais']);
            $this->liberada(20, $p['matriculas']['indeterminadas']);
            $this->liberada(40, $p['consumidores']['painel_rede']['contagem_na_emissao']);
            $this->liberada(10, $p['consumidores']['painel_rede']['diferenca_para_corte']);
            $this->liberada(-20, $p['consumidores']['equidade_universo_bruto']['diferenca_para_corte']);
            self::assertSame('status_atual_nao_reconstitui_corte', $p['consumidores']['painel_rede']['regra_de_recorte']);
            self::assertSame('divergencia_de_contagem', $p['consumidores']['painel_rede']['motivo']);
            $this->liberada(20, $p['matriculas']['pendencias']['alocacao_ou_janela_indeterminada']);
        }
        $this->liberada(1, $r['rede']['consumidores']['painel_rede']['escolas_com_divergencia']);
        self::assertSame('2026-05-27', $r['recortes']['conferencia_censo']['referencia_censitaria']);
        self::assertSame('pedido_ano_ingresso_nao_equivale_a_matricula', $r['recortes']['fila']['motivo']);
    }

    public function test_pendencias_em_bloco_quando_subconjunto_revela_resto_pequeno(): void
    {
        $u = $this->unidade(60, 50, 30, 20, 40);
        $u['matriculas']['pendencias']['conflito_de_vinculos'] = 19;
        $r = $this->projetar($this->fonte(['escola-ficticia' => $u]));
        foreach ([$r['escolas'][0], $r['rede']] as $p) {
            $this->liberada(20, $p['matriculas']['indeterminadas']);
            foreach ($p['matriculas']['pendencias'] as $celula) {
                $this->protegida($celula);
            }
        }
    }

    public function test_diferenca_pequena_protege_contagem_duplicata_e_motivo_de_divergencia(): void
    {
        foreach ([28, 30, 32] as $ativos) {
            $r = $this->projetar($this->fonte(['escola-ficticia' => $this->unidade(50, 40, 30, 20, $ativos)]));
            $p = $r['escolas'][0];
            $this->liberada(30, $p['matriculas']['comprovadas_no_corte']);
            foreach (['painel_rede', 'relatorio_mensal'] as $nome) {
                $c = $p['consumidores'][$nome];
                $this->protegida($c['contagem_na_emissao']);
                $this->protegida($c['diferenca_para_corte']);
                self::assertSame('comparacao_protegida', $c['motivo']);
                $this->protegida($r['rede']['consumidores'][$nome]['escolas_com_divergencia']);
                $this->protegida($r['rede']['consumidores'][$nome]['pendencias']['divergencia_de_contagem']);
            }
            self::assertNull($p['matriculas']['pendencias']['composicao_ativos_diverge_do_corte']['valor']);
        }
    }

    public function test_rede_redundante_sem_deduzir_escola_pequena_ou_identificadores(): void
    {
        $fonte = $this->fonte(['escola-z-ficticia' => $this->unidade(4, 3, 2, 1, 3),
            'escola-a-ficticia' => $this->unidade(60, 50, 30, 20, 40)]);
        $fonte['rotulo'] = 'Texto fictício reservado';
        $fonte['recortes']['fila']['motivo'] = 'Texto fictício reservado';
        $fonte['escolas']['escola-z-ficticia']['nome'] = 'Nome fictício reservado';
        $fonte['escolas']['escola-z-ficticia']['matriculas']['pendencias']['identificador-ficticio'] = 42;
        $r = $this->projetar($fonte);
        self::assertTrue(array_is_list($r['escolas']));
        self::assertNull($r['escolas'][0]['matriculas']['candidatos_no_corte']['valor']);
        $this->liberada(50, $r['escolas'][1]['matriculas']['candidatos_no_corte']);
        $this->protegida($r['rede']['matriculas']['candidatos_no_corte']);
        $this->protegida($r['rede']['matriculas']['comprovadas_no_corte']);
        $this->protegida($r['rede']['consumidores']['painel_rede']['contagem_na_emissao']);
        $this->protegida($r['rede']['consumidores']['painel_rede']['diferenca_para_corte']);
        $this->liberada(6, $r['rede']['cobertura']['turmas_dia_esperadas']);
        $this->liberada(6, $r['rede']['calendario']['dias_planejados_ate_corte']);
        $this->liberada(200, $r['rede']['calendario']['minimo_anual_provisorio_por_escola']);
        self::assertSame('escola_dias', $r['rede']['calendario']['unidade']);
        self::assertTrue($r['uso_interno']);
        self::assertTrue($r['exige_projecao_de_divulgacao']);
        self::assertTrue($r['projetada_para_divulgacao']);
        self::assertSame('provisorio_C04', $r['estado_validacao']);
        self::assertSame('Inventário interno de evidências; não resposta, nota, remessa ou conformidade TCE-SP.', $r['rotulo']);
        $json = json_encode($r, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        foreach (['escola-z-ficticia', 'escola-a-ficticia', 'Texto fictício reservado', 'Nome fictício reservado', 'identificador-ficticio'] as $texto) {
            self::assertStringNotContainsString($texto, $json);
        }
    }

    public function test_indisponibilidade_de_fontes_e_corte_nao_sao_zero(): void
    {
        $u = $this->unidade(60, 50, 30, 20, 40);
        $u['consumidores']['conferencia_censo']['diferenca_para_corte'] = null;
        $u['consumidores']['conferencia_censo']['motivo'] = 'exercicio_do_consumidor_distinto_ou_indisponivel';
        $u['calendario']['dias_planejados_ano'] = null;
        $u['calendario']['dias_planejados_ate_corte'] = null;
        $u['calendario']['dias_abaixo_referencia'] = null;
        foreach (['turmas_dia_esperadas', 'turmas_dia_com_chamada', 'turmas_dia_sem_chamada', 'sessoes_sem_marca'] as $campo) {
            $u['cobertura'][$campo] = null;
        }
        $r = $this->projetar($this->fonte(['escola-ficticia' => $u]));
        $p = $r['escolas'][0];
        $this->protegida($p['consumidores']['conferencia_censo']['diferenca_para_corte'], 'exercicio_do_consumidor_distinto_ou_indisponivel');
        $this->liberada(40, $p['consumidores']['conferencia_censo']['contagem_na_emissao']);
        $this->protegida($r['rede']['consumidores']['conferencia_censo']['diferenca_para_corte'], 'exercicio_do_consumidor_distinto_ou_indisponivel');
        $this->liberada(1, $r['rede']['consumidores']['conferencia_censo']['escolas_sem_comparacao']);
        foreach ([$p, $r['rede']] as $unidade) {
            $this->protegida($unidade['calendario']['dias_planejados_ano'], 'calendario_anual_sem_registro_explicito');
            $this->protegida($unidade['cobertura']['turmas_dia_esperadas'], 'base_de_cobertura_nao_comprovada');
        }
        $fonte = $this->fonte([]);
        $fonte['disponivel'] = false;
        $fonte['rede'] = null;
        $r = $this->projetar($fonte);
        self::assertFalse($r['disponivel']);
        self::assertSame('corte_indisponivel', $r['motivo']);
        self::assertSame([], $r['escolas']);
        self::assertNull($r['rede']);
    }

    public function test_soma_rede_inconsistente_e_fonte_ja_projetada(): void
    {
        $fonte = $this->fonte(['escola-ficticia' => $this->unidade(60, 50, 30, 20, 40)]);
        $fonte['rede']['consumidores']['painel_rede']['contagem_na_emissao'] = 41;
        $fonte['rede']['calendario']['pendencias']['planejamento_anual_abaixo_referencia_provisoria'] = 2;
        $r = $this->projetar($fonte);
        $this->liberada(40, $r['escolas'][0]['consumidores']['painel_rede']['contagem_na_emissao']);
        foreach (['painel_rede', 'relatorio_mensal'] as $nome) {
            $this->protegida($r['rede']['consumidores'][$nome]['contagem_na_emissao']);
            $this->protegida($r['rede']['consumidores'][$nome]['diferenca_para_corte']);
        }
        foreach ($r['rede']['calendario']['pendencias'] as $celula) {
            $this->protegida($celula);
        }
        $this->expectException(InvalidArgumentException::class);
        $this->projetar($r);
    }
}
