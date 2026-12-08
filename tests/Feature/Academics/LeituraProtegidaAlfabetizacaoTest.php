<?php

namespace Tests\Feature\Academics;

use App\Alfabetizacao\LeituraProtegidaAlfabetizacao;
use App\Equity\ProtecaoDeDivulgacao;
use App\Models\Tenant\LiteracyAssessment;
use PHPUnit\Framework\TestCase;

final class LeituraProtegidaAlfabetizacaoTest extends TestCase
{
    private const ESCOLA_A = '11111111-1111-4111-8111-111111111111';

    private const ESCOLA_B = '22222222-2222-4222-8222-222222222222';

    private function termo(int $n, array $escrita, array $leitura, int $indeterminadas = 0): array
    {
        $a = array_sum($escrita);
        $m = $n - $a;

        return [
            'disponivel' => true, 'elegiveis' => $n, 'avaliadas' => $a, 'nao_avaliadas' => $m,
            'sem_registro' => $m - $indeterminadas, 'indeterminadas' => $indeterminadas,
            'avaliadas_com_data_observada' => null,
            'escrita' => $a === 0 ? array_fill_keys(array_keys(LiteracyAssessment::WRITING), null)
                : array_replace(array_fill_keys(array_keys(LiteracyAssessment::WRITING), 0), $escrita),
            'leitura' => $a === 0 ? array_fill_keys(array_keys(LiteracyAssessment::READING), null)
                : array_replace(array_fill_keys(array_keys(LiteracyAssessment::READING), 0), $leitura),
            'cobertura_pct' => $n > 0 ? round(100 * $a / $n, 1) : null,
            'escrita_alfabetica_pct' => $a > 0 ? round(100 * ($escrita['alphabetic'] ?? 0) / $a, 1) : null,
            'pendencias' => $a + $indeterminadas > 0 ? ['avaliacao_sem_data' => $a + $indeterminadas] : [],
        ];
    }

    private function unidade(array $termo, array $pendencias = []): array
    {
        $etapas = [];
        foreach ([14, 15] as $etapa) {
            $n = $etapa === 14 ? $termo['elegiveis'] : 0;
            $etapas[$etapa] = ['elegiveis' => $n, 'bimestres' => []];
            foreach (range(1, 4) as $b) {
                $etapas[$etapa]['bimestres'][$b] = $b === 4
                    ? ['disponivel' => false, 'elegiveis' => null, 'avaliadas' => null, 'nao_avaliadas' => null]
                    : ($etapa === 14 && $b === 1 ? $termo : $this->termo($n, [], []));
            }
        }

        return ['etapas' => $etapas, 'pendencias' => $pendencias];
    }

    private function fonte(array $escolas, array $rede): array
    {
        $periodos = [];
        foreach (range(1, 4) as $b) {
            $periodos[$b] = [
                'disponivel' => $b !== 4, 'motivo' => $b === 4 ? 'bimestre_ainda_nao_iniciado' : null,
                'inicio' => '2027-02-01', 'fim' => '2027-12-20',
            ];
        }

        return [
            'uso_interno' => true, 'exige_projecao_de_divulgacao' => true,
            'estado_data_observada' => 'desconhecido', 'unidade' => 'pessoas_distintas',
            'ano_letivo' => 2027, 'corte' => '2027-08-10', 'atributos_na_emissao' => '2027-08-10',
            'referencia_ano' => 'vigente', 'disponivel' => true,
            'periodos' => $periodos, 'escolas' => $escolas, 'rede' => $rede,
        ];
    }

    private function projetar(array $escolas, array $rede): array
    {
        return (new LeituraProtegidaAlfabetizacao(new ProtecaoDeDivulgacao))->para($this->fonte($escolas, $rede));
    }

    private function protegida(array $celula, string $motivo): void
    {
        self::assertSame(['valor' => null, 'motivo' => $motivo], $celula);
    }

    public function test_grupo_pequeno_e_supressao_complementar_da_linha_e_dos_percentuais(): void
    {
        $u = $this->unidade($this->termo(4, ['alphabetic' => 3], ['words' => 3]));
        $r = $this->projetar([self::ESCOLA_A => $u], $u);
        $b = $r['escolas'][0]['etapas'][14]['bimestres'][1];
        $this->protegida($b['elegiveis'], 'grupo_pequeno');
        foreach (['avaliadas', 'nao_avaliadas', 'cobertura_pct', 'escrita_alfabetica_pct'] as $campo) {
            $this->protegida($b[$campo], 'supressao_complementar');
        }
        foreach ([...$b['escrita'], ...$b['leitura'], ...$b['pendencias']] as $celula) {
            $this->protegida($celula, 'supressao_complementar');
        }

        // N divulgado em outro bimestre também não revela A ou M.
        $u = $this->unidade($this->termo(12, ['alphabetic' => 9], ['words' => 9]));
        $b = $this->projetar([self::ESCOLA_A => $u], $u)['escolas'][0]['etapas'][14]['bimestres'][1];
        self::assertSame(12, $b['elegiveis']['valor']);
        $this->protegida($b['avaliadas'], 'supressao_complementar');
        $this->protegida($b['nao_avaliadas'], 'supressao_complementar');
        $this->protegida($b['escrita']['alphabetic'], 'supressao_complementar');
        $this->protegida($b['cobertura_pct'], 'supressao_complementar');
    }

    public function test_particoes_divulgaveis_e_percentuais_recalculados_so_com_celulas_liberadas(): void
    {
        $escrita = array_fill_keys(array_keys(LiteracyAssessment::WRITING), 5);
        $leitura = ['none' => 5, 'words' => 5, 'sentences' => 5, 'fluent_texts' => 10];
        $u = $this->unidade($this->termo(50, $escrita, $leitura, 10), ['sem_etapa' => 5]);
        $r = $this->projetar([self::ESCOLA_A => $u], $u);
        $b = $r['escolas'][0]['etapas'][14]['bimestres'][1];
        self::assertSame(['valor' => 50, 'motivo' => null], $b['elegiveis']);
        self::assertSame(25, $b['avaliadas']['valor']);
        self::assertSame(25, $b['nao_avaliadas']['valor']);
        self::assertSame(50.0, $b['cobertura_pct']['valor']);
        self::assertSame(20.0, $b['escrita_alfabetica_pct']['valor']);
        self::assertSame(5, $b['escrita']['alphabetic']['valor']);
        self::assertSame(10, $b['leitura']['fluent_texts']['valor']);
        self::assertSame(35, $b['pendencias']['avaliacao_sem_data']['valor']);
        self::assertSame(5, $r['escolas'][0]['pendencias']['sem_etapa']['valor']);
        self::assertSame($b, $r['rede']['etapas'][14]['bimestres'][1]);
        self::assertTrue($r['uso_interno']);
        self::assertTrue($r['exige_projecao_de_divulgacao']);
        self::assertTrue($r['projetada_para_divulgacao']);
        self::assertSame('desconhecido', $r['estado_data_observada']);
        self::assertStringContainsString('não é ICA nem Saeb', $r['rotulo_escrita_alfabetica']);
    }

    public function test_categoria_pequena_oculta_parcela_complementar_sem_perder_total_seguro(): void
    {
        $escrita = ['pre_syllabic' => 2, 'syllabic_no_sound' => 5, 'syllabic_sound' => 6,
            'syllabic_alphabetic' => 7, 'alphabetic' => 8];
        $leitura = ['none' => 6, 'words' => 6, 'sentences' => 8, 'fluent_texts' => 8];
        $u = $this->unidade($this->termo(40, $escrita, $leitura));
        $b = $this->projetar([self::ESCOLA_A => $u], $u)['escolas'][0]['etapas'][14]['bimestres'][1];
        self::assertSame(28, $b['avaliadas']['valor']);
        $this->protegida($b['escrita']['pre_syllabic'], 'grupo_pequeno');
        $this->protegida($b['escrita']['syllabic_no_sound'], 'supressao_complementar');
        self::assertSame(8, $b['escrita']['alphabetic']['valor']);
        self::assertSame(28.6, $b['escrita_alfabetica_pct']['valor']);
        self::assertSame(6, $b['leitura']['none']['valor']);
    }

    public function test_distribuicao_sem_testemunha_nao_anuncia_faixas_que_fixam_categorias(): void
    {
        $u = $this->unidade($this->termo(10, ['alphabetic' => 5], ['words' => 5]));
        $b = $this->projetar([self::ESCOLA_A => $u], $u)['escolas'][0]['etapas'][14]['bimestres'][1];
        self::assertSame(5, $b['avaliadas']['valor']);
        foreach ([...$b['escrita'], ...$b['leitura']] as $celula) {
            $this->protegida($celula, 'supressao_complementar');
        }
        $this->protegida($b['escrita_alfabetica_pct'], 'supressao_complementar');
    }

    public function test_bimestre_futuro_e_ausencia_de_avaliadas_tem_motivos_de_indisponibilidade(): void
    {
        $u = $this->unidade($this->termo(12, [], []));
        $r = $this->projetar([self::ESCOLA_A => $u], $u);
        foreach ([$r['escolas'][0], $r['rede']] as $unidade) {
            $b = $unidade['etapas'][14]['bimestres'][4];
            self::assertFalse($b['disponivel']);
            self::assertSame('bimestre_ainda_nao_iniciado', $b['motivo']);
            foreach (['elegiveis', 'avaliadas', 'nao_avaliadas', 'cobertura_pct', 'escrita_alfabetica_pct'] as $campo) {
                $this->protegida($b[$campo], 'bimestre_ainda_nao_iniciado');
            }
            $this->protegida($b['escrita']['alphabetic'], 'bimestre_ainda_nao_iniciado');
            $b = $unidade['etapas'][14]['bimestres'][1];
            self::assertSame(12, $b['elegiveis']['valor']);
            self::assertSame(12, $b['nao_avaliadas']['valor']);
            $this->protegida($b['avaliadas'], 'sem_avaliadas');
            $this->protegida($b['escrita']['alphabetic'], 'sem_avaliadas');
            $this->protegida($b['leitura']['none'], 'sem_avaliadas');
            $this->protegida($b['escrita_alfabetica_pct'], 'sem_avaliadas');
            $this->protegida($b['cobertura_pct'], 'sem_avaliadas');
        }
    }

    public function test_rede_nao_revela_escola_pequena_por_diferenca_nem_percentuais(): void
    {
        $escrita = array_fill_keys(array_keys(LiteracyAssessment::WRITING), 5);
        $leitura = ['none' => 5, 'words' => 5, 'sentences' => 5, 'fluent_texts' => 10];
        $grande = $this->unidade($this->termo(40, $escrita, $leitura), ['sem_etapa' => 6]);
        $pequena = $this->unidade($this->termo(4, ['alphabetic' => 2], ['words' => 2]), ['sem_etapa' => 1]);
        $escrita['alphabetic'] += 2;
        $leitura['words'] += 2;
        $rede = $this->unidade($this->termo(44, $escrita, $leitura), ['sem_etapa' => 7]);
        $r = $this->projetar([self::ESCOLA_A => $grande, self::ESCOLA_B => $pequena], $rede);
        self::assertSame(40, $r['escolas'][0]['etapas'][14]['bimestres'][1]['elegiveis']['valor']);
        $this->protegida($r['escolas'][1]['etapas'][14]['bimestres'][1]['elegiveis'], 'grupo_pequeno');
        $b = $r['rede']['etapas'][14]['bimestres'][1];
        foreach (['elegiveis', 'avaliadas', 'nao_avaliadas', 'cobertura_pct', 'escrita_alfabetica_pct'] as $campo) {
            $this->protegida($b[$campo], 'supressao_complementar');
        }
        foreach ([...$b['escrita'], ...$b['leitura'], ...$b['pendencias']] as $celula) {
            $this->protegida($celula, 'supressao_complementar');
        }
        $this->protegida($r['rede']['pendencias']['sem_etapa'], 'supressao_complementar');
    }

    public function test_saida_positiva_sem_chaves_pessoais_e_sem_ordem_por_desempenho(): void
    {
        $u = $this->unidade($this->termo(12, [], []), ['sem_etapa' => 1, 'vinculo-secreto' => 99]);
        $u['student_id'] = 'pessoa-ficticia-secreta';
        $u['etapas'][14]['bimestres'][1]['school_class_id'] = 'turma-ficticia-secreta';
        $fonte = $this->fonte([self::ESCOLA_B => $u, self::ESCOLA_A => $this->unidade($this->termo(8, [], []))], $u);
        $fonte['rotulo'] = 'nome-ficticio-secreto';
        $r = (new LeituraProtegidaAlfabetizacao(new ProtecaoDeDivulgacao))->para($fonte);
        self::assertSame([0, 1], array_keys($r['escolas']));
        self::assertSame(12, $r['escolas'][0]['etapas'][14]['bimestres'][1]['elegiveis']['valor']);
        self::assertSame(8, $r['escolas'][1]['etapas'][14]['bimestres'][1]['elegiveis']['valor']);
        $this->protegida($r['escolas'][0]['pendencias']['sem_etapa'], 'grupo_pequeno');
        $json = json_encode($r, JSON_THROW_ON_ERROR);
        foreach ([self::ESCOLA_A, self::ESCOLA_B, 'student_id', 'school_class_id', 'pessoa-ficticia-secreta',
            'turma-ficticia-secreta', 'vinculo-secreto', 'nome-ficticio-secreto'] as $proibido) {
            self::assertStringNotContainsString($proibido, $json);
        }
    }
}
