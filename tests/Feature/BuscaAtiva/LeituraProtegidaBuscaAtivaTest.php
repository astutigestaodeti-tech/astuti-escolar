<?php

namespace Tests\Feature\BuscaAtiva;

use App\BuscaAtiva\LeituraProtegidaBuscaAtiva;
use InvalidArgumentException;
use Tests\TestCase;

final class LeituraProtegidaBuscaAtivaTest extends TestCase
{
    private function unidade(int $ambas = 6, int $legada = 6, int $atual = 6, int $nenhuma = 6, int $sem = 6): array
    {
        $com = $ambas + $legada + $atual + $nenhuma;

        return [
            'cobertura' => [
                'elegiveis' => $com + $sem, 'com_triagem_comparavel' => $com, 'sem_triagem_comparavel' => $sem,
                'universo_indeterminado' => 15, 'fora_escopo' => 5,
                'cobertura_pct' => $com + $sem > 0 ? round(100 * $com / ($com + $sem), 1) : null,
                'pendencias' => ['alocacao_ou_janela_nao_comprovada' => 5, 'conflito_de_vinculos' => 5,
                    'tipo_curricular_nao_comprovado' => 5],
            ],
            'triagens' => [
                'ambas_sinalizam' => $com > 0 ? $ambas : null,
                'somente_legada' => $com > 0 ? $legada : null,
                'somente_atual' => $com > 0 ? $atual : null,
                'nenhuma_sinaliza_nas_marcas' => $com > 0 ? $nenhuma : null,
                'divergentes' => $com > 0 ? $legada + $atual : null,
                'indeterminadas' => $sem, 'motivo' => $com > 0 ? null : 'sem_triagens_comparaveis',
                'pendencias' => ['criterio_legado_exclusivo' => $legada, 'criterio_atual_exclusivo' => $atual],
            ],
            'titularidade' => [
                'abertos_ou_encaminhados' => 20, 'titularidade_comprovada' => 5, 'pendentes' => 15, 'estado_indeterminado' => 5,
                'pendencias' => ['escopo_do_caso_divergente' => 5, 'outro_vinculo_vigente_no_corte' => 5,
                    'titularidade_no_corte_nao_comprovada' => 5, 'estado_do_caso_no_corte_nao_comprovado' => 5],
            ],
            'documentos' => [
                'emitidos_nao_revogados' => 20, 'revogados' => 5, 'indeterminados' => 5, 'sem_envio_registrado' => 5,
                'sem_recibo_registrado' => 5, 'sem_trilha_de_entrega' => 5, 'com_recibo_registrado' => 5,
                'pendencias' => ['emissao_ou_escopo_nao_comprovado' => 5, 'eca_sem_trilha_de_entrega_no_legado' => 5,
                    'envio_nao_comprovado_no_corte' => 5, 'recibo_nao_comprovado_no_corte' => 5],
            ],
        ];
    }

    private function fonte(array $escolas): array
    {
        $rede = $this->unidade(0, 0, 0, 0, 0);
        foreach ($rede as &$grupo) {
            foreach ($grupo as $campo => &$valor) {
                $valor = match ($campo) {
                    'pendencias' => [],
                    'motivo', 'cobertura_pct' => null,
                    default => 0,
                };
            }
            unset($valor);
        }
        unset($grupo);
        foreach ($escolas as $escola) {
            foreach ($rede as $grupo => &$campos) {
                foreach ($campos as $campo => &$valor) {
                    if ($campo === 'pendencias') {
                        foreach ($escola[$grupo][$campo] as $motivo => $n) {
                            $valor[$motivo] = ($valor[$motivo] ?? 0) + $n;
                        }
                    } elseif (! in_array($campo, ['motivo', 'cobertura_pct'], true)) {
                        $valor += $escola[$grupo][$campo] ?? 0;
                    }
                }
                unset($valor);
            }
            unset($campos);
        }
        $n = $rede['cobertura']['elegiveis'];
        $com = $rede['cobertura']['com_triagem_comparavel'];
        $rede['cobertura']['cobertura_pct'] = $n > 0 ? round(100 * $com / $n, 1) : null;
        if ($com === 0) {
            $rede['triagens']['motivo'] = 'sem_triagens_comparaveis';
            foreach (['ambas_sinalizam', 'somente_legada', 'somente_atual', 'nenhuma_sinaliza_nas_marcas', 'divergentes'] as $campo) {
                $rede['triagens'][$campo] = null;
            }
        }

        return [
            'uso_interno' => true, 'exige_projecao_de_divulgacao' => true, 'disponivel' => true,
            'ano_letivo' => 2027, 'corte' => '2027-07-15', 'atributos_na_emissao' => '2027-07-15',
            'estado_regra_juridica' => 'provisorio_B04', 'escolas' => $escolas, 'rede' => $rede,
        ];
    }

    private function projetar(array $fonte): array
    {
        return app(LeituraProtegidaBuscaAtiva::class)->para($fonte);
    }

    private function protegida(array $celula, string $motivo = 'supressao_complementar'): void
    {
        self::assertSame(['valor' => null, 'motivo' => $motivo], $celula);
    }

    private function liberada(int|float $valor, array $celula): void
    {
        self::assertSame(['valor' => $valor, 'motivo' => null], $celula);
    }

    public function test_cobertura_e_triagens_complementares_e_pendencias_fixas(): void
    {
        $u = $this->unidade(5, 2, 1, 1, 3);
        $u['cobertura']['pendencias']['triagem_atual_nao_comprovada'] = 3;
        $u['cobertura']['fora_escopo'] = 0;
        $r = $this->projetar($this->fonte(['escola-ficticia' => $u]))['escolas'][0];
        $this->liberada(12, $r['cobertura']['elegiveis']);
        $this->protegida($r['cobertura']['com_triagem_comparavel']);
        $this->protegida($r['cobertura']['sem_triagem_comparavel']);
        $this->protegida($r['cobertura']['cobertura_pct']);
        $this->protegida($r['cobertura']['fora_escopo'], 'grupo_pequeno');
        foreach (['ambas_sinalizam', 'somente_legada', 'somente_atual', 'nenhuma_sinaliza_nas_marcas', 'divergentes', 'indeterminadas'] as $campo) {
            $this->protegida($r['triagens'][$campo]);
        }
        $this->protegida($r['triagens']['pendencias']['criterio_legado_exclusivo']);
        $this->protegida($r['cobertura']['pendencias']['triagem_atual_nao_comprovada']);
        $this->protegida($r['cobertura']['pendencias']['marca_nao_reconhecida']);
        $this->liberada(5, $r['cobertura']['pendencias']['conflito_de_vinculos']);
        self::assertCount(11, $r['cobertura']['pendencias']);
    }

    public function test_celulas_grandes_e_percentual_liberados_quando_redundantes(): void
    {
        $u = $this->unidade();
        $r = $this->projetar($this->fonte(['escola-ficticia' => $u]));
        foreach ([$r['escolas'][0], $r['rede']] as $p) {
            $this->liberada(30, $p['cobertura']['elegiveis']);
            $this->liberada(24, $p['cobertura']['com_triagem_comparavel']);
            $this->liberada(6, $p['cobertura']['sem_triagem_comparavel']);
            $this->liberada(80.0, $p['cobertura']['cobertura_pct']);
            $this->liberada(12, $p['triagens']['divergentes']);
            $this->liberada(6, $p['triagens']['pendencias']['criterio_legado_exclusivo']);
            $this->liberada(5, $p['titularidade']['titularidade_comprovada']);
            $this->liberada(5, $p['titularidade']['pendencias']['outro_vinculo_vigente_no_corte']);
            $this->liberada(5, $p['documentos']['sem_envio_registrado']);
            $this->liberada(5, $p['documentos']['pendencias']['envio_nao_comprovado_no_corte']);
        }
    }

    public function test_particoes_encadeadas_nao_revelam_parcela_por_duplicata_ou_diferenca(): void
    {
        $u = $this->unidade(9, 1, 5, 5, 5);
        $u['titularidade']['abertos_ou_encaminhados'] = 6;
        $u['titularidade']['titularidade_comprovada'] = 5;
        $u['titularidade']['pendentes'] = 1;
        $u['titularidade']['pendencias']['escopo_do_caso_divergente'] = 1;
        $u['titularidade']['pendencias']['outro_vinculo_vigente_no_corte'] = 0;
        $u['titularidade']['pendencias']['titularidade_no_corte_nao_comprovada'] = 0;
        $u['documentos']['emitidos_nao_revogados'] = 6;
        $u['documentos']['sem_envio_registrado'] = 5;
        $u['documentos']['sem_recibo_registrado'] = 1;
        $u['documentos']['sem_trilha_de_entrega'] = 0;
        $u['documentos']['com_recibo_registrado'] = 0;
        $u['documentos']['pendencias']['recibo_nao_comprovado_no_corte'] = 1;
        $u['documentos']['pendencias']['eca_sem_trilha_de_entrega_no_legado'] = 0;
        $r = $this->projetar($this->fonte(['escola-ficticia' => $u]))['escolas'][0];
        $this->liberada(20, $r['cobertura']['com_triagem_comparavel']);
        $this->protegida($r['triagens']['divergentes']);
        $this->protegida($r['triagens']['pendencias']['criterio_legado_exclusivo']);
        $this->liberada(6, $r['titularidade']['abertos_ou_encaminhados']);
        self::assertNull($r['titularidade']['titularidade_comprovada']['valor']);
        self::assertNull($r['titularidade']['pendentes']['valor']);
        $this->protegida($r['titularidade']['pendencias']['escopo_do_caso_divergente']);
        $this->liberada(6, $r['documentos']['emitidos_nao_revogados']);
        // 6 - 5 = 1 distribuído entre três células primárias: cada
        // uma ainda admite 0 ou 1. A cópia da parcela pública é redundante.
        $this->liberada(5, $r['documentos']['sem_envio_registrado']);
        foreach (['sem_recibo_registrado', 'sem_trilha_de_entrega', 'com_recibo_registrado'] as $campo) {
            $this->protegida($r['documentos'][$campo], 'grupo_pequeno');
        }
        $this->liberada(5, $r['documentos']['pendencias']['envio_nao_comprovado_no_corte']);
        $this->protegida($r['documentos']['pendencias']['recibo_nao_comprovado_no_corte']);
    }

    public function test_rede_nao_revela_escola_pequena_e_ordem_sem_identificadores(): void
    {
        $pequena = $this->unidade(1, 0, 0, 1, 1);
        $pequena['cobertura']['pendencias']['identificador-ficticio-reservado'] = 99;
        $pequena['nome'] = 'Nome fictício reservado';
        $grande = $this->unidade();
        $fonte = $this->fonte(['escola-z-ficticia' => $pequena, 'escola-a-ficticia' => $grande]);
        $fonte['rotulo'] = 'Texto fictício reservado';
        $r = $this->projetar($fonte);
        self::assertTrue(array_is_list($r['escolas']));
        $this->protegida($r['escolas'][0]['cobertura']['elegiveis'], 'grupo_pequeno');
        $this->liberada(30, $r['escolas'][1]['cobertura']['elegiveis']);
        $this->protegida($r['rede']['cobertura']['elegiveis']);
        $this->protegida($r['rede']['cobertura']['cobertura_pct']);
        $this->protegida($r['rede']['triagens']['ambas_sinalizam']);
        $this->protegida($r['rede']['triagens']['pendencias']['criterio_legado_exclusivo']);
        $this->liberada(10, $r['rede']['cobertura']['fora_escopo']);
        $this->liberada(40, $r['rede']['documentos']['emitidos_nao_revogados']);
        $json = json_encode($r, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        foreach (['escola-z-ficticia', 'escola-a-ficticia', 'identificador-ficticio-reservado', 'Nome fictício reservado', 'Texto fictício reservado'] as $texto) {
            self::assertStringNotContainsString($texto, $json);
        }
        self::assertTrue($r['uso_interno']);
        self::assertTrue($r['exige_projecao_de_divulgacao']);
        self::assertTrue($r['projetada_para_divulgacao']);
        self::assertSame('provisorio_B04', $r['estado_regra_juridica']);
        self::assertStringContainsString('Diagnóstico provisório', $r['rotulo']);
        self::assertSame('2027-07-15', $r['corte']);
    }

    public function test_sem_triagens_comparaveis_e_corte_indisponivel(): void
    {
        $fonte = $this->fonte(['escola-ficticia' => $this->unidade(0, 0, 0, 0, 8)]);
        $r = $this->projetar($fonte);
        foreach ([$r['escolas'][0], $r['rede']] as $p) {
            self::assertSame('sem_triagens_comparaveis', $p['triagens']['motivo']);
            foreach (['ambas_sinalizam', 'somente_legada', 'somente_atual', 'nenhuma_sinaliza_nas_marcas', 'divergentes'] as $campo) {
                $this->protegida($p['triagens'][$campo], 'sem_triagens_comparaveis');
            }
            $this->protegida($p['cobertura']['com_triagem_comparavel'], 'sem_triagens_comparaveis');
            $this->protegida($p['cobertura']['cobertura_pct'], 'sem_triagens_comparaveis');
            $this->liberada(8, $p['triagens']['indeterminadas']);
        }

        $fonte['disponivel'] = false;
        $fonte['motivo'] = 'corte_indisponivel';
        $fonte['escolas'] = [];
        $fonte['rede'] = null;
        $r = $this->projetar($fonte);
        self::assertFalse($r['disponivel']);
        self::assertSame('corte_indisponivel', $r['motivo']);
        self::assertSame([], $r['escolas']);
        self::assertNull($r['rede']);
    }

    public function test_rede_inconsistente_e_fonte_ja_projetada_nao_sao_publicadas(): void
    {
        $fonte = $this->fonte(['escola-ficticia' => $this->unidade()]);
        $fonte['rede']['documentos']['revogados'] = 6;
        $r = $this->projetar($fonte);
        $this->liberada(5, $r['escolas'][0]['documentos']['revogados']);
        $this->protegida($r['rede']['documentos']['revogados']);
        $this->expectException(InvalidArgumentException::class);
        $this->projetar($r);
    }
}
