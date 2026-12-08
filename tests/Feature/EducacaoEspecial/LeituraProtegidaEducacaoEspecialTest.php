<?php

namespace Tests\Feature\EducacaoEspecial;

use App\EducacaoEspecial\LeituraProtegidaEducacaoEspecial;
use InvalidArgumentException;
use Tests\TestCase;

final class LeituraProtegidaEducacaoEspecialTest extends TestCase
{
    private function unidade(): array
    {
        return [
            'universo' => ['elegiveis' => 60, 'curriculares' => 40, 'aee' => 20, 'indeterminados' => 15, 'fora_escopo' => 5,
                'pendencias' => ['alocacao_ou_janela_nao_comprovada' => 5, 'tipo_nao_comprovado' => 5, 'conflito_de_vinculos_curriculares' => 5]],
            'cadastro' => ['declarados' => 30, 'sem_informacao' => 15, 'inconsistentes' => 15, 'cobertura_pct' => 50.0,
                'pendencias' => ['cadastro_ausente' => 5, 'registro_vazio_sem_negativa_confirmada' => 10,
                    'lista_estruturada_invalida_ou_duplicada' => 5, 'situacao_aee_invalida' => 5, 'situacao_aee_desconhecida' => 5,
                    'apoio_desconhecido' => 5, 'participacao_sem_escola_declarada' => 5, 'dados_aee_sem_situacao_participa' => 5]],
            'comparacao_curricular' => [
                'publico_declarado_com_oferta_comprovada' => 10, 'publico_declarado_sem_oferta_comprovada' => 10,
                'oferta_comprovada_sem_publico_declarado' => 10, 'publico_e_oferta_indeterminados' => 10,
                'participacao_declarada_com_oferta_comprovada' => 5, 'participacao_declarada_sem_oferta_comprovada' => 5,
                'oferta_comprovada_sem_participacao_declarada' => 15,
                'pendencias' => ['oferta_aee_nao_comprovada_no_escopo' => 10, 'aee_sem_publico_declarado' => 10,
                    'participacao_sem_alocacao_tipo_5_no_escopo' => 5, 'situacao_aee_nao_confere_com_oferta' => 15],
            ],
            'oferta' => ['vinculos_tipo_5_comprovados' => 20, 'com_publico_declarado' => 10, 'sem_publico_declarado' => 10,
                'pendencias' => ['aee_sem_publico_declarado' => 10, 'aee_sem_curricular_comprovado_no_escopo' => 5,
                    'aee_multiplo_no_escopo' => 5, 'aee_sem_participacao_declarada' => 5, 'escola_ofertante_diverge_da_declarada' => 5]],
            'fontes_temporais' => ['pendencias' => [
                'escola_declarada_fora_do_escopo' => 5, 'escola_declarada_sem_oferta_correspondente' => 5,
                'inicio_aee_desconhecido' => 5, 'inicio_aee_posterior_ao_corte' => 5,
                'cadastro_sem_vigencia_historica' => 55, 'registro_temporal_nao_comprovado' => 5,
                'cadastro_registrado_ou_alterado_apos_corte' => 5, 'atividade_global_sem_vigencia_por_oferta' => 5,
                'classe_especial_atributo_na_emissao' => 5,
            ]],
            'mapeamento' => ['pendencias' => [
                'registro_30_17_29_desconhecidos' => 5, 'registro_30_17_2_publico_nao_declarado' => 5,
                'categoria_sem_mapeamento_estruturado_v6' => 5, 'registro_30_17_desconhecido' => 5,
                'registro_30_29_desconhecido' => 5, 'registro_30_49_negativa_nao_comprovada' => 5,
                'registro_30_recurso_incompativel_v6_provisorio' => 5, 'registro_60_10_20_atividade_nao_comprovada' => 5,
            ]],
        ];
    }

    private function fonte(array $escolas): array
    {
        $rede = [];
        foreach ($escolas as $u) {
            foreach ($u as $grupo => $campos) {
                foreach ($campos as $campo => $valor) {
                    if ($campo === 'pendencias') {
                        $rede[$grupo][$campo] ??= [];
                        foreach ($valor as $motivo => $n) {
                            $rede[$grupo][$campo][$motivo] = ($rede[$grupo][$campo][$motivo] ?? 0) + $n;
                        }
                    } elseif ($campo !== 'cobertura_pct') {
                        $rede[$grupo][$campo] = ($rede[$grupo][$campo] ?? 0) + ($valor ?? 0);
                    }
                }
            }
        }
        if ($rede !== []) {
            $n = $rede['universo']['elegiveis'];
            $rede['cadastro']['cobertura_pct'] = $n > 0 ? round(100 * $rede['cadastro']['declarados'] / $n, 1) : null;
            foreach ([
                ['publico_declarado_com_oferta_comprovada', 'publico_declarado_sem_oferta_comprovada'],
                ['participacao_declarada_com_oferta_comprovada', 'participacao_declarada_sem_oferta_comprovada'],
            ] as [$a, $b]) {
                if ($rede['comparacao_curricular'][$a] + $rede['comparacao_curricular'][$b] === 0) {
                    $rede['comparacao_curricular'][$a] = $rede['comparacao_curricular'][$b] = null;
                }
            }
        }

        return [
            'uso_interno' => true, 'exige_projecao_de_divulgacao' => true, 'disponivel' => true,
            'unidade' => 'vinculos', 'estado_mapeamento' => 'provisorio_S03', 'estado_vigencia_cadastro' => 'desconhecido',
            'ano_leiaute' => 2026, 'ano_letivo' => 2027, 'corte' => '2027-07-15', 'atributos_na_emissao' => '2027-07-15',
            'escolas' => $escolas, 'rede' => $rede,
        ];
    }

    private function projetar(array $fonte): array
    {
        return app(LeituraProtegidaEducacaoEspecial::class)->para($fonte);
    }

    private function liberada(int|float $valor, array $celula): void
    {
        self::assertSame(['valor' => $valor, 'motivo' => null], $celula);
    }

    private function protegida(array $celula, string $motivo = 'supressao_complementar'): void
    {
        self::assertSame(['valor' => null, 'motivo' => $motivo], $celula);
    }

    private function grupoMascarado(array $grupo): void
    {
        foreach ($grupo as $campo => $celula) {
            if ($campo === 'pendencias') {
                $this->grupoMascarado($celula);
            } else {
                self::assertNull($celula['valor']);
                self::assertNotNull($celula['motivo']);
            }
        }
    }

    public function test_particoes_com_parcela_pequena_e_duplicatas_nao_reconstituiveis(): void
    {
        $u = $this->unidade();
        $u['universo']['indeterminados'] = 6;
        $u['universo']['pendencias'] = ['alocacao_ou_janela_nao_comprovada' => 1, 'tipo_nao_comprovado' => 5];
        $u['universo']['fora_escopo'] = 0;
        $u['cadastro']['declarados'] = 44;
        $u['cadastro']['sem_informacao'] = 1;
        $u['cadastro']['pendencias']['cadastro_ausente'] = 1;
        $u['cadastro']['pendencias']['registro_vazio_sem_negativa_confirmada'] = 0;
        $u['mapeamento']['pendencias']['registro_30_17_29_desconhecidos'] = 1;
        $u['fontes_temporais']['pendencias']['cadastro_sem_vigencia_historica'] = 59;
        $p = $this->projetar($this->fonte(['escola-ficticia' => $u]))['escolas'][0];
        $this->liberada(60, $p['universo']['elegiveis']);
        $this->liberada(6, $p['universo']['indeterminados']);
        $this->protegida($p['universo']['fora_escopo'], 'grupo_pequeno');
        $this->grupoMascarado($p['universo']['pendencias']);
        $this->grupoMascarado($p['cadastro']);
        $this->protegida($p['universo']['aee']);
        $this->protegida($p['universo']['curriculares']);
        $this->grupoMascarado($p['oferta']);
        $this->grupoMascarado($p['comparacao_curricular']);
        $this->grupoMascarado($p['fontes_temporais']);
        $this->grupoMascarado($p['mapeamento']);
    }

    public function test_blocos_com_todas_as_celulas_no_limiar_e_percentual_redundantes(): void
    {
        $r = $this->projetar($this->fonte(['escola-ficticia' => $this->unidade()]));
        foreach ([$r['escolas'][0], $r['rede']] as $p) {
            $this->liberada(60, $p['universo']['elegiveis']);
            $this->liberada(40, $p['universo']['curriculares']);
            $this->liberada(20, $p['universo']['aee']);
            $this->liberada(5, $p['universo']['fora_escopo']);
            $this->liberada(30, $p['cadastro']['declarados']);
            $this->liberada(50.0, $p['cadastro']['cobertura_pct']);
            $this->liberada(20, $p['oferta']['vinculos_tipo_5_comprovados']);
            $this->liberada(10, $p['oferta']['pendencias']['aee_sem_publico_declarado']);
            $this->liberada(10, $p['comparacao_curricular']['oferta_comprovada_sem_publico_declarado']);
            $this->liberada(55, $p['fontes_temporais']['pendencias']['cadastro_sem_vigencia_historica']);
            $this->liberada(5, $p['mapeamento']['pendencias']['registro_30_17_29_desconhecidos']);
        }
    }

    public function test_celula_sensivel_pequena_mascara_grupo_inteiro_e_rede(): void
    {
        $u = $this->unidade();
        $u['comparacao_curricular']['participacao_declarada_com_oferta_comprovada'] = 4;
        $u['comparacao_curricular']['oferta_comprovada_sem_participacao_declarada'] = 16;
        $u['comparacao_curricular']['pendencias']['situacao_aee_nao_confere_com_oferta'] = 16;
        $r = $this->projetar($this->fonte(['escola-z' => $u, 'escola-a' => $this->unidade()]));
        $this->grupoMascarado($r['escolas'][0]['comparacao_curricular']);
        $this->liberada(10, $r['escolas'][1]['comparacao_curricular']['publico_declarado_com_oferta_comprovada']);
        $this->grupoMascarado($r['rede']['comparacao_curricular']);
        $this->liberada(40, $r['rede']['oferta']['vinculos_tipo_5_comprovados']);
        $this->grupoMascarado($r['rede']['mapeamento']);

        // Mesmo uma pendência ausente é uma célula abaixo de cinco.
        $u = $this->unidade();
        unset($u['oferta']['pendencias']['aee_multiplo_no_escopo']);
        $r = $this->projetar($this->fonte(['escola-z' => $u, 'escola-a' => $this->unidade()]));
        $this->grupoMascarado($r['escolas'][0]['oferta']);
        $this->protegida($r['escolas'][0]['universo']['aee']);
        $this->protegida($r['escolas'][0]['universo']['curriculares']);
        $this->grupoMascarado($r['rede']['oferta']);
        $this->protegida($r['rede']['universo']['aee']);
        self::assertCount(5, $r['escolas'][0]['oferta']['pendencias']);
    }

    public function test_escola_pequena_nao_dedutivel_e_lista_sem_identificadores(): void
    {
        $u = $this->unidade();
        $u['universo'] = ['elegiveis' => 3, 'curriculares' => 2, 'aee' => 1, 'indeterminados' => 0, 'fora_escopo' => 0, 'pendencias' => []];
        $u['cadastro'] = ['declarados' => 1, 'sem_informacao' => 2, 'inconsistentes' => 0,
            'pendencias' => ['cadastro_ausente' => 2, 'identificador-ficticio' => 99]];
        $u['oferta'] = ['vinculos_tipo_5_comprovados' => 1, 'com_publico_declarado' => 0, 'sem_publico_declarado' => 1,
            'pendencias' => ['aee_sem_publico_declarado' => 1]];
        $u['comparacao_curricular'] = ['publico_declarado_com_oferta_comprovada' => 0, 'publico_declarado_sem_oferta_comprovada' => 1,
            'oferta_comprovada_sem_publico_declarado' => 0, 'publico_e_oferta_indeterminados' => 1,
            'participacao_declarada_com_oferta_comprovada' => null, 'participacao_declarada_sem_oferta_comprovada' => null,
            'oferta_comprovada_sem_participacao_declarada' => 0, 'pendencias' => ['oferta_aee_nao_comprovada_no_escopo' => 1]];
        $u['fontes_temporais'] = ['pendencias' => ['cadastro_sem_vigencia_historica' => 1]];
        $u['mapeamento'] = ['pendencias' => ['registro_30_17_29_desconhecidos' => 2]];
        $fonte = $this->fonte(['escola-z-ficticia' => $u, 'escola-a-ficticia' => $this->unidade()]);
        $fonte['rotulo'] = 'Texto fictício reservado';
        $fonte['escolas']['escola-z-ficticia']['nome'] = 'Nome fictício reservado';
        $r = $this->projetar($fonte);
        self::assertTrue(array_is_list($r['escolas']));
        $this->protegida($r['escolas'][0]['universo']['elegiveis'], 'grupo_pequeno');
        $this->liberada(60, $r['escolas'][1]['universo']['elegiveis']);
        $this->protegida($r['rede']['universo']['elegiveis']);
        $this->grupoMascarado($r['rede']['oferta']);
        $this->grupoMascarado($r['rede']['comparacao_curricular']);
        $this->protegida($r['rede']['cadastro']['cobertura_pct']);
        $json = json_encode($r, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        foreach (['escola-z-ficticia', 'escola-a-ficticia', 'identificador-ficticio', 'Nome fictício reservado', 'Texto fictício reservado'] as $texto) {
            self::assertStringNotContainsString($texto, $json);
        }
        self::assertTrue($r['uso_interno']);
        self::assertTrue($r['exige_projecao_de_divulgacao']);
        self::assertTrue($r['projetada_para_divulgacao']);
        self::assertSame('vinculos', $r['unidade']);
        self::assertSame('provisorio_S03', $r['estado_mapeamento']);
        self::assertSame('desconhecido', $r['estado_vigencia_cadastro']);
        self::assertSame(2026, $r['ano_leiaute']);
        self::assertStringContainsString('diagnóstico provisório', $r['rotulo']);
    }

    public function test_corte_indisponivel_e_nulos_estruturais(): void
    {
        $u = $this->unidade();
        $u['comparacao_curricular']['publico_declarado_com_oferta_comprovada'] = null;
        $u['comparacao_curricular']['publico_declarado_sem_oferta_comprovada'] = null;
        $p = $this->projetar($this->fonte(['escola-ficticia' => $u]))['escolas'][0];
        $this->protegida($p['comparacao_curricular']['publico_declarado_com_oferta_comprovada'], 'base_nao_comprovada');
        $this->grupoMascarado($p['comparacao_curricular']);
        $fonte = $this->fonte([]);
        $fonte['disponivel'] = false;
        $fonte['motivo'] = 'corte_indisponivel';
        $fonte['rede'] = null;
        $r = $this->projetar($fonte);
        self::assertFalse($r['disponivel']);
        self::assertSame('corte_indisponivel', $r['motivo']);
        self::assertSame([], $r['escolas']);
        self::assertNull($r['rede']);
    }

    public function test_pendencias_em_bloco_rede_inconsistente_e_fonte_ja_projetada(): void
    {
        $u = $this->unidade();
        $u['fontes_temporais']['pendencias']['inicio_aee_desconhecido'] = 1;
        $fonte = $this->fonte(['escola-ficticia' => $u]);
        $p = $this->projetar($fonte)['escolas'][0];
        $this->grupoMascarado($p['cadastro']['pendencias']);
        $this->grupoMascarado($p['fontes_temporais']);
        $this->grupoMascarado($p['mapeamento']);
        $this->liberada(50.0, $p['cadastro']['cobertura_pct']);

        $fonte = $this->fonte(['escola-ficticia' => $this->unidade()]);
        $fonte['rede']['oferta']['pendencias']['aee_multiplo_no_escopo'] = 6;
        $r = $this->projetar($fonte);
        $this->liberada(5, $r['escolas'][0]['oferta']['pendencias']['aee_multiplo_no_escopo']);
        $this->grupoMascarado($r['rede']['oferta']);
        $this->protegida($r['rede']['universo']['aee']);
        $this->expectException(InvalidArgumentException::class);
        $this->projetar($r);
    }
}
