<?php

namespace Tests\Unit;

use App\Equity\ProtecaoDeDivulgacao;
use PHPUnit\Framework\TestCase;

final class AlunosJornadaAlimentacaoProtecaoTest extends TestCase
{
    public function test_particoes_com_limiar_cinco_e_supressao_complementar_sem_total_rede(): void
    {
        $protecao = new ProtecaoDeDivulgacao;
        $grupo = fn (int $n): array => ['total' => $n, 'parcial' => $n, 'integral' => 0, 'indeterminada' => 0, 'com_marca' => null, 'sem_marca' => null];
        $origem = [
            1 => $grupo(2), 2 => $grupo(8), 3 => ['total' => 18, 'parcial' => 6, 'integral' => 7, 'indeterminada' => 5, 'com_marca' => 1, 'sem_marca' => 17],
            4 => ['total' => 12, 'parcial' => 6, 'integral' => 6, 'indeterminada' => 0, 'com_marca' => 6, 'sem_marca' => 6],
            5 => $grupo(10), 6 => $grupo(3),
        ];
        $origem[3]['pessoas'] = ['identificador-ficticio-proibido'];
        $r = $protecao->paraAlunosJornadaAlimentacao(['escola' => $origem]);
        $this->assertSame(['escola'], array_keys($r));
        $u = $r['escola'];
        $this->assertNull($u[1]['total']['valor']);
        $this->assertSame('protegido', $u[1]['total']['motivo']);
        $this->assertNull($u[6]['total']['valor']);
        $this->assertSame(18, $u[3]['total']['valor']);
        $this->assertSame(6, $u[3]['parcial']['valor']);
        $this->assertSame(7, $u[3]['integral']['valor']);
        $this->assertSame(5, $u[3]['indeterminada']['valor']);
        $this->assertNull($u[3]['com_marca']['valor']);
        $this->assertNull($u[3]['sem_marca']['valor']);
        $this->assertSame(6, $u[4]['com_marca']['valor']);
        $this->assertSame(6, $u[4]['sem_marca']['valor']);
        $this->assertNull($u[4]['indeterminada']['valor']);
        $this->assertTrue($u[4]['parcial']['valor'] === null || $u[4]['integral']['valor'] === null);
        $this->assertStringNotContainsString('identificador-ficticio-proibido', json_encode($r, JSON_THROW_ON_ERROR));
        foreach ($u as $categoria) {
            foreach ($categoria as $cell) {
                $this->assertTrue($cell['valor'] === null || $cell['valor'] >= 5);
            }
        }
    }

    public function test_ausencia_de_fonte_e_jornada_nao_comprovada_nao_viram_zero(): void
    {
        $protecao = new ProtecaoDeDivulgacao;
        $r = $protecao->paraAlunosJornadaAlimentacao(['escola' => [6 => ['total' => 8, 'parcial' => 0, 'integral' => 0, 'indeterminada' => 8]]]);
        $this->assertSame(['valor' => null, 'motivo' => 'base_nao_comprovada'], $r['escola'][1]['total']);
        $this->assertSame(8, $r['escola'][6]['total']['valor']);
        foreach (['parcial', 'integral', 'indeterminada', 'com_marca', 'sem_marca'] as $field) {
            $this->assertSame(['valor' => null, 'motivo' => 'base_nao_comprovada'], $r['escola'][6][$field]);
        }
        $r = $protecao->paraAlunosJornadaAlimentacao(['escola' => []]);
        $this->assertNull($r['escola'][6]['total']['valor']);
    }

    public function test_uma_categoria_unica_nao_revela_residuo_pequeno_por_diferenca(): void
    {
        $grupo = fn (int $n): array => ['total' => $n, 'parcial' => $n, 'integral' => 0, 'indeterminada' => 0];
        $r = (new ProtecaoDeDivulgacao)->paraAlunosJornadaAlimentacao(['escola' => [
            1 => $grupo(0), 2 => $grupo(0), 3 => $grupo(20), 4 => $grupo(0), 5 => $grupo(0),
        ]]);
        $this->assertNull($r['escola'][3]['total']['valor']);
        $this->assertNull($r['escola'][3]['parcial']['valor']);
    }
}
