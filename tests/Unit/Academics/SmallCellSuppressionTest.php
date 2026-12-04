<?php

namespace Tests\Unit\Academics;

use App\Academics\SmallCellSuppression;
use PHPUnit\Framework\TestCase;

class SmallCellSuppressionTest extends TestCase
{
    public function test_limite_nomeado_preserva_zero_e_oculta_de_um_a_quatro(): void
    {
        $service = new SmallCellSuppression;
        $this->assertSame(5, SmallCellSuppression::LIMITE_PUBLICACAO);
        foreach ([0, 1, 2, 3, 4, 5, 20] as $count) {
            $result = $service->protect(['network' => ['total' => $count]], [], []);
            $this->assertSame($count > 0 && $count < 5 ? 'menos de 5' : $count, $result['network']['total']);
        }
    }

    public function test_complementar_fecha_linha_e_coluna_sem_alterar_totais(): void
    {
        $service = new SmallCellSuppression;
        $rows = [
            'rede' => ['x' => 21, 'y' => 20, 'zero' => 0, 'total' => 41],
            'a' => ['x' => 3, 'y' => 10, 'zero' => 0, 'total' => 13],
            'b' => ['x' => 18, 'y' => 10, 'zero' => 0, 'total' => 28],
        ];
        $groups = ['rede' => ['a', 'b']];
        $columns = ['total' => ['x', 'y', 'zero']];
        $result = $service->protect($rows, $groups, $columns);
        $this->assertSame('menos de 5', $result['a']['x']);
        $this->assertSame('Suprimido', $result['a']['y']);
        $this->assertSame('Suprimido', $result['b']['x']);
        $this->assertSame('Suprimido', $result['b']['y']);
        $this->assertSame(0, $result['a']['zero']);
        $this->assertSame(21, $result['rede']['x']);
        $this->assertSame(20, $result['rede']['y']);
        $this->assertSame(41, $result['rede']['total']);
        $this->assertSame(13, $result['a']['total']);
        $this->assertSame(28, $result['b']['total']);

        // Outra tabela consistente com TODOS os valores/rótulos publicados.
        $alternative = $rows;
        $alternative['a']['x'] = 2;
        $alternative['a']['y'] = 11;
        $alternative['b']['x'] = 19;
        $alternative['b']['y'] = 9;
        $this->assertSame($result, $service->protect($alternative, $groups, $columns));
        $this->assertSame(3, $rows['a']['x']);
        $this->assertSame(18, $rows['b']['x']);
    }

    public function test_complementar_escolhe_menor_parcela_positiva(): void
    {
        $result = (new SmallCellSuppression)->protect(
            ['a' => ['total' => 33, 'x' => 3, 'y' => 10, 'z' => 20, 'zero' => 0]],
            [],
            ['total' => ['x', 'y', 'z', 'zero']],
        );
        $this->assertSame('menos de 5', $result['a']['x']);
        $this->assertSame('Suprimido', $result['a']['y']);
        $this->assertSame(20, $result['a']['z']);
        $this->assertSame(33, $result['a']['total']);
        $this->assertSame(0, $result['a']['zero']);
    }

    public function test_faixas_tambem_podem_revelar_valores_e_exigem_protecao_adicional(): void
    {
        $service = new SmallCellSuppression;
        $result = $service->protect(['rede' => ['total' => 6, 'x' => 1, 'y' => 5]], [], ['total' => ['x', 'y']]);
        $this->assertSame('Suprimido', $result['rede']['total']);
        $this->assertSame('menos de 5', $result['rede']['x']);
        $this->assertSame('Suprimido', $result['rede']['y']);
        // Quatro parcelas positivas e total menor que 5 revelariam quatro
        // uns mesmo sem qualquer valor exato. Não publicar este detalhamento.
        $this->assertNull($service->protect(
            ['rede' => ['total' => 4, 'a' => 1, 'b' => 1, 'c' => 1, 'd' => 1]],
            [],
            ['total' => ['a', 'b', 'c', 'd']],
        ));
    }
}
