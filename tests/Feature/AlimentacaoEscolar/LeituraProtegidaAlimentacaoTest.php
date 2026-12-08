<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\AlimentacaoEscolar\LeituraProtegidaAlimentacao;
use InvalidArgumentException;
use Tests\TestCase;

final class LeituraProtegidaAlimentacaoTest extends TestCase
{
    private function unidade(): array
    {
        return [
            'calendario' => ['dias_letivos' => 3, 'dias_letivos_com_registro' => 1, 'dias_letivos_sem_registro' => 2,
                'dias_nao_letivos_com_registro' => 1, 'cobertura_registro_pct' => 33.3,
                'pendencias' => ['dia_letivo_sem_registro' => 2, 'registro_em_dia_nao_letivo' => 1]],
            'sugestao' => ['dias_letivos_com_sugestao_parcial_ou_total' => 1, 'dias_letivos_sem_sugestao_comprovavel' => 2,
                'dias_nao_letivos_com_chamada' => 0, 'presencas_identificadas_pessoas_dia' => 20,
                'slots_comparaveis' => 1, 'slots_sugestao_divergente' => 1, 'cobertura_sugestao_pct' => 33.3,
                'pendencias' => ['dia_letivo_sem_chamada' => 1, 'etapa_legada_ambigua' => 1, 'etapas_sem_marca_compativel' => 1,
                    'slot_sem_sugestao_armazenada_comprovavel' => 1, 'sugestao_atual_diverge_da_armazenada' => 1]],
            'porcoes' => ['slots_registrados' => 2, 'slots_validos' => 2, 'slots_invalidos' => 0, 'slots_zero_confirmado' => 1,
                'quantidade_registrada' => 3, 'quantidade_em_dia_letivo' => 3, 'quantidade_em_dia_nao_letivo' => 0,
                'slots_validos_letivos' => 1, 'slots_validos_nao_letivos' => 1, 'escola_dias_com_quantidade_positiva' => 1,
                'slots_com_sugestao_atual' => 1, 'slots_quantidade_diferente_da_sugestao' => 1, 'pendencias' => []],
            'titularidade' => ['curriculares_elegiveis' => 40, 'aee' => 5, 'complementares' => 5, 'indeterminados' => 15,
                'pendencias' => ['alocacao_nao_comprovada' => 5, 'conflito_de_vinculos' => 5, 'tipo_curricular_nao_comprovado' => 5,
                    'participacao_adicional_sem_contrato_T04_S04' => 10, 'sem_etapa' => 5, 'etapa_divergente' => 5, 'etapa_fora_escopo' => 5,
                    'modalidade_sem_slot_legado' => 5]],
            'modalidades' => ['creche' => 5, 'pre_escola' => 5, 'fundamental_iniciais' => 5, 'fundamental_finais' => 5, 'eja' => 5, 'sem_etapa' => 15],
            'jornada' => ['integral_comprovado' => 8, 'parcial_comprovado' => 8, 'inferido' => 8, 'desconhecido' => 8, 'divergente' => 8,
                'pendencias' => ['jornada_inferido' => 8, 'jornada_desconhecido' => 8, 'jornada_divergente' => 8]],
            'cobertura_no_corte' => ['esperados' => 40, 'com_marca' => 30, 'sem_marca_comprovada' => 10, 'presentes_identificados' => 15,
                'cobertura_pct' => 75.0, 'pendencias' => ['turma_sem_chamada' => 5, 'marca_ausente_ou_concorrente' => 5]],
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
                    } elseif (! str_ends_with($campo, '_pct')) {
                        $rede[$grupo][$campo] = ($rede[$grupo][$campo] ?? 0) + ($valor ?? 0);
                    }
                }
            }
        }
        if ($rede !== []) {
            foreach ([
                ['sugestao', 'presencas_identificadas_pessoas_dia', 'dias_letivos_com_sugestao_parcial_ou_total'],
                ['sugestao', 'slots_sugestao_divergente', 'slots_comparaveis'],
                ['porcoes', 'quantidade_registrada', 'slots_validos'],
                ['porcoes', 'quantidade_em_dia_letivo', 'slots_validos_letivos'],
                ['porcoes', 'quantidade_em_dia_nao_letivo', 'slots_validos_nao_letivos'],
                ['porcoes', 'slots_quantidade_diferente_da_sugestao', 'slots_com_sugestao_atual'],
                ['cobertura_no_corte', 'presentes_identificados', 'com_marca'],
            ] as [$grupo, $campo, $base]) {
                if ($rede[$grupo][$base] === 0) {
                    $rede[$grupo][$campo] = null;
                }
            }
        }

        return [
            'uso_interno' => true, 'exige_projecao_de_divulgacao' => true, 'disponivel' => true,
            'estado_validacao_rt' => 'provisorio_N02_N06', 'ano_letivo' => 2027, 'corte' => '2027-07-15',
            'atributos_na_emissao' => '2027-07-15',
            'orientacao_alimentar' => ['quantidade_registros' => null, 'motivo' => 'fonte_estruturada_nao_disponivel'],
            'escolas' => $escolas, 'rede' => $rede,
        ];
    }

    private function projetar(array $fonte): array
    {
        return app(LeituraProtegidaAlimentacao::class)->para($fonte);
    }

    private function liberada(int|float $valor, array $celula): void
    {
        self::assertSame(['valor' => $valor, 'motivo' => null], $celula);
    }

    private function protegida(array $celula, string $motivo = 'supressao_complementar'): void
    {
        self::assertSame(['valor' => null, 'motivo' => $motivo], $celula);
    }

    private function pequena(): array
    {
        $u = $this->unidade();
        $u['titularidade'] = ['curriculares_elegiveis' => 6, 'aee' => 1, 'complementares' => 5, 'indeterminados' => 6,
            'pendencias' => ['participacao_adicional_sem_contrato_T04_S04' => 6, 'alocacao_nao_comprovada' => 5, 'conflito_de_vinculos' => 1]];
        $u['modalidades'] = ['creche' => 5, 'pre_escola' => 1, 'fundamental_iniciais' => 0, 'fundamental_finais' => 0, 'eja' => 0, 'sem_etapa' => 0];
        $u['jornada'] = ['integral_comprovado' => 5, 'parcial_comprovado' => 1, 'inferido' => 0, 'desconhecido' => 0, 'divergente' => 0, 'pendencias' => []];
        $u['cobertura_no_corte'] = ['esperados' => 6, 'com_marca' => 5, 'sem_marca_comprovada' => 1, 'presentes_identificados' => 3,
            'pendencias' => ['turma_sem_chamada' => 1]];
        $u['sugestao']['presencas_identificadas_pessoas_dia'] = 3;
        $u['sugestao']['slots_sugestao_divergente'] = 0;
        unset($u['sugestao']['pendencias']['sugestao_atual_diverge_da_armazenada']);
        $u['porcoes']['slots_quantidade_diferente_da_sugestao'] = 0;

        return $u;
    }

    public function test_grupo_pequeno_e_supressao_complementar_sem_recuperar_por_diferenca(): void
    {
        $u = $this->pequena();
        $p = $this->projetar($this->fonte(['escola-ficticia' => $u]))['escolas'][0];
        $this->liberada(6, $p['titularidade']['curriculares_elegiveis']);
        $this->protegida($p['titularidade']['aee'], 'grupo_pequeno');
        $this->liberada(5, $p['titularidade']['complementares']);
        $this->protegida($p['titularidade']['pendencias']['participacao_adicional_sem_contrato_T04_S04']);
        $this->liberada(6, $p['cobertura_no_corte']['esperados']);
        foreach (['com_marca', 'sem_marca_comprovada', 'presentes_identificados', 'cobertura_pct'] as $campo) {
            $this->protegida($p['cobertura_no_corte'][$campo]);
        }
        $this->protegida($p['cobertura_no_corte']['pendencias']['turma_sem_chamada']);
        $this->protegida($p['sugestao']['presencas_identificadas_pessoas_dia'], 'grupo_pequeno');
        self::assertNull($p['modalidades']['pre_escola']['valor']);
        self::assertNull($p['jornada']['parcial_comprovado']['valor']);
    }

    public function test_contagens_no_limiar_percentuais_e_duplicatas_liberadas(): void
    {
        $r = $this->projetar($this->fonte(['escola-ficticia' => $this->unidade()]));
        foreach ([$r['escolas'][0], $r['rede']] as $p) {
            $this->liberada(40, $p['titularidade']['curriculares_elegiveis']);
            $this->liberada(10, $p['titularidade']['pendencias']['participacao_adicional_sem_contrato_T04_S04']);
            $this->liberada(5, $p['modalidades']['eja']);
            $this->liberada(5, $p['titularidade']['pendencias']['modalidade_sem_slot_legado']);
            $this->liberada(8, $p['jornada']['inferido']);
            $this->liberada(8, $p['jornada']['pendencias']['jornada_inferido']);
            $this->liberada(20, $p['sugestao']['presencas_identificadas_pessoas_dia']);
            $this->liberada(30, $p['cobertura_no_corte']['com_marca']);
            $this->liberada(15, $p['cobertura_no_corte']['presentes_identificados']);
            $this->liberada(75.0, $p['cobertura_no_corte']['cobertura_pct']);
            $this->liberada(5, $p['cobertura_no_corte']['pendencias']['turma_sem_chamada']);
        }
    }

    public function test_dias_e_porcoes_sem_limiar_sem_divulgar_igualdade_com_presentes(): void
    {
        $p = $this->projetar($this->fonte(['escola-ficticia' => $this->pequena()]))['escolas'][0];
        $this->liberada(3, $p['calendario']['dias_letivos']);
        $this->liberada(1, $p['calendario']['dias_letivos_com_registro']);
        $this->liberada(33.3, $p['calendario']['cobertura_registro_pct']);
        $this->liberada(33.3, $p['sugestao']['cobertura_sugestao_pct']);
        $this->liberada(3, $p['porcoes']['quantidade_registrada']);
        $this->liberada(0, $p['porcoes']['quantidade_em_dia_nao_letivo']);
        $this->liberada(1, $p['porcoes']['slots_zero_confirmado']);
        $this->liberada(1, $p['porcoes']['slots_com_sugestao_atual']);
        $this->liberada(1, $p['sugestao']['pendencias']['dia_letivo_sem_chamada']);
        $this->liberada(0, $p['sugestao']['pendencias']['chamada_sem_marca_compativel']);
        $this->protegida($p['porcoes']['slots_quantidade_diferente_da_sugestao']);
        $this->protegida($p['sugestao']['slots_sugestao_divergente']);
        $this->protegida($p['sugestao']['pendencias']['sugestao_atual_diverge_da_armazenada']);
        $this->protegida($p['sugestao']['presencas_identificadas_pessoas_dia'], 'grupo_pequeno');
    }

    public function test_rede_redundante_com_escolas_sem_identificadores(): void
    {
        $u = $this->pequena();
        $fonte = $this->fonte(['escola-z-ficticia' => $u, 'escola-a-ficticia' => $this->unidade()]);
        $fonte['rotulo'] = 'Texto fictício reservado';
        $fonte['orientacao_alimentar']['quantidade_registros'] = 99;
        $fonte['escolas']['escola-z-ficticia']['nome'] = 'Nome fictício reservado';
        $fonte['escolas']['escola-z-ficticia']['titularidade']['pendencias']['identificador-ficticio'] = 42;
        $r = $this->projetar($fonte);
        self::assertTrue(array_is_list($r['escolas']));
        $this->liberada(6, $r['escolas'][0]['titularidade']['curriculares_elegiveis']);
        $this->liberada(40, $r['escolas'][1]['titularidade']['curriculares_elegiveis']);
        $this->liberada(46, $r['rede']['titularidade']['curriculares_elegiveis']);
        $this->protegida($r['rede']['titularidade']['aee']);
        $this->protegida($r['rede']['titularidade']['pendencias']['participacao_adicional_sem_contrato_T04_S04']);
        $this->protegida($r['rede']['cobertura_no_corte']['com_marca']);
        $this->protegida($r['rede']['cobertura_no_corte']['sem_marca_comprovada']);
        $this->protegida($r['rede']['cobertura_no_corte']['cobertura_pct']);
        $this->protegida($r['rede']['sugestao']['presencas_identificadas_pessoas_dia']);
        $this->liberada(6, $r['rede']['porcoes']['quantidade_registrada']);
        $this->liberada(6, $r['rede']['calendario']['dias_letivos']);
        self::assertSame(['quantidade_registros' => null, 'motivo' => 'fonte_estruturada_nao_disponivel'], $r['orientacao_alimentar']);
        self::assertTrue($r['uso_interno']);
        self::assertTrue($r['exige_projecao_de_divulgacao']);
        self::assertTrue($r['projetada_para_divulgacao']);
        self::assertSame('provisorio_N02_N06', $r['estado_validacao_rt']);
        self::assertStringContainsString('não pessoas alimentadas', $r['rotulo']);
        $json = json_encode($r, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        foreach (['escola-z-ficticia', 'escola-a-ficticia', 'Nome fictício reservado', 'Texto fictício reservado', 'identificador-ficticio'] as $texto) {
            self::assertStringNotContainsString($texto, $json);
        }
    }

    public function test_indisponibilidade_estrutural_sem_imputar_zero_e_corte_indisponivel(): void
    {
        $u = $this->unidade();
        $u['calendario'] = ['dias_letivos' => 0, 'dias_letivos_com_registro' => 0, 'dias_letivos_sem_registro' => 0,
            'dias_nao_letivos_com_registro' => 0, 'pendencias' => []];
        $u['sugestao'] = ['dias_letivos_com_sugestao_parcial_ou_total' => 0, 'dias_letivos_sem_sugestao_comprovavel' => 0,
            'dias_nao_letivos_com_chamada' => 0, 'presencas_identificadas_pessoas_dia' => null,
            'slots_comparaveis' => 0, 'slots_sugestao_divergente' => null, 'pendencias' => []];
        foreach ($u['porcoes'] as $campo => $valor) {
            $u['porcoes'][$campo] = $campo === 'pendencias' ? [] : 0;
        }
        foreach (['quantidade_registrada', 'quantidade_em_dia_letivo', 'quantidade_em_dia_nao_letivo', 'slots_quantidade_diferente_da_sugestao'] as $campo) {
            $u['porcoes'][$campo] = null;
        }
        $u['cobertura_no_corte'] = ['esperados' => 0, 'com_marca' => 0, 'sem_marca_comprovada' => 0, 'presentes_identificados' => null, 'pendencias' => []];
        $r = $this->projetar($this->fonte(['escola-ficticia' => $u]));
        foreach ([$r['escolas'][0], $r['rede']] as $p) {
            $this->liberada(0, $p['calendario']['dias_letivos']);
            $this->protegida($p['calendario']['cobertura_registro_pct'], 'sem_dias_letivos');
            $this->protegida($p['sugestao']['presencas_identificadas_pessoas_dia'], 'sem_sugestao_comprovavel');
            $this->protegida($p['sugestao']['slots_sugestao_divergente'], 'sem_slots_comparaveis');
            $this->protegida($p['porcoes']['quantidade_registrada'], 'sem_slots_validos');
            $this->protegida($p['cobertura_no_corte']['esperados'], 'sem_base_de_cobertura_no_corte');
            $this->protegida($p['cobertura_no_corte']['presentes_identificados'], 'sem_base_de_cobertura_no_corte');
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

    public function test_sem_marcas_e_diferenca_implicita_entre_marcas_e_presentes(): void
    {
        $u = $this->unidade();
        $u['cobertura_no_corte'] = ['esperados' => 40, 'com_marca' => 0, 'sem_marca_comprovada' => 40,
            'presentes_identificados' => null, 'pendencias' => ['turma_sem_chamada' => 20, 'marca_ausente_ou_concorrente' => 20]];
        $p = $this->projetar($this->fonte(['escola-ficticia' => $u]))['escolas'][0];
        $this->protegida($p['cobertura_no_corte']['com_marca'], 'sem_marcas_comprovadas');
        $this->protegida($p['cobertura_no_corte']['presentes_identificados'], 'sem_marcas_comprovadas');
        $this->liberada(40, $p['cobertura_no_corte']['sem_marca_comprovada']);
        $u = $this->unidade();
        $u['cobertura_no_corte']['presentes_identificados'] = 29;
        $p = $this->projetar($this->fonte(['escola-ficticia' => $u]))['escolas'][0];
        $this->liberada(30, $p['cobertura_no_corte']['com_marca']);
        $this->protegida($p['cobertura_no_corte']['presentes_identificados']);
    }

    public function test_rede_com_soma_inconsistente_e_fonte_ja_projetada(): void
    {
        $fonte = $this->fonte(['escola-ficticia' => $this->unidade()]);
        $fonte['rede']['porcoes']['quantidade_registrada'] = 4;
        $fonte['rede']['sugestao']['pendencias']['chamada_registrada_ou_corrigida_apos_corte'] = 1;
        $r = $this->projetar($fonte);
        $this->liberada(3, $r['escolas'][0]['porcoes']['quantidade_registrada']);
        $this->protegida($r['rede']['porcoes']['quantidade_registrada']);
        $this->liberada(1, $r['escolas'][0]['sugestao']['pendencias']['dia_letivo_sem_chamada']);
        $this->protegida($r['rede']['sugestao']['pendencias']['dia_letivo_sem_chamada']);
        $this->protegida($r['rede']['sugestao']['pendencias']['chamada_registrada_ou_corrigida_apos_corte']);
        $this->expectException(InvalidArgumentException::class);
        $this->projetar($r);
    }
}
