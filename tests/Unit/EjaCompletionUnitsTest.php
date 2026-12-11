<?php

namespace Tests\Unit;

use App\Documents\EjaCompletionUnits;
use App\Documents\TranscriptFingerprint;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class EjaCompletionUnitsTest extends TestCase
{
    public function test_unidades_sao_ordenadas_e_o_total_e_calculado(): void
    {
        $requirements = EjaCompletionUnits::requirements(
            $this->requirements(),
            96000
        );

        $selection = $this->selections();

        $first = EjaCompletionUnits::compile(
            $requirements,
            $selection,
            fn (): array => $this->evidence()
        );

        $second = EjaCompletionUnits::compile(
            $requirements,
            array_reverse($selection),
            fn (): array => $this->evidence()
        );

        $this->assertSame($first, $second);
        $this->assertSame(96000, $first['total']);
        $this->assertTrue($first['complete']);
        $this->assertCount(4, $first['units']);

        $this->assertSame(
            TranscriptFingerprint::fromSnapshot($first),
            TranscriptFingerprint::fromSnapshot($second)
        );

        foreach ($first['units'] as $unit) {
            $this->assertSame(24000, $unit['minutes']);
            $this->assertMatchesRegularExpression(
                '/\A[0-9a-f]{64}\z/D',
                $unit['source_sha256']
            );

            $this->assertArrayNotHasKey('budget_key', $unit);
            $this->assertArrayNotHasKey('capacity_minutes', $unit);
            $this->assertArrayNotHasKey('exclusive_key', $unit);
        }
    }

    public function test_politica_abaixo_do_piso_nacional_e_recusada(): void
    {
        $this->expectException(ValidationException::class);

        EjaCompletionUnits::requirements(
            $this->requirements(),
            95999
        );
    }

    public function test_politica_pode_exigir_carga_superior_ao_piso(): void
    {
        $requirements = array_map(function (array $unit): array {
            $unit['minutes'] = 27000;

            return $unit;
        }, $this->requirements());

        $normalized = EjaCompletionUnits::requirements(
            $requirements,
            108000
        );

        $result = EjaCompletionUnits::compile(
            $normalized,
            $this->selections(),
            fn (): array => $this->evidence(108000)
        );

        $this->assertSame(108000, $result['total']);
        $this->assertTrue($result['complete']);
    }

    public function test_politica_sem_uma_area_do_conhecimento_e_recusada(): void
    {
        $requirements = $this->requirements();
        $requirements[3]['area'] = 'linguagens';

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::requirements($requirements, 96000);
    }

    public function test_unidade_duplicada_na_politica_e_recusada(): void
    {
        $requirements = $this->requirements();
        $requirements[] = $requirements[0];

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::requirements($requirements, 96000);
    }

    public function test_unidade_duplicada_na_selecao_e_recusada(): void
    {
        $selection = $this->selections();
        $selection[] = $selection[0];

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::selections($selection);
    }

    public function test_carga_enviada_pelo_operador_e_recusada(): void
    {
        $selection = $this->selections();
        $selection[0]['minutes'] = 96000;

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::selections($selection);
    }

    public function test_hash_enviado_pelo_operador_e_recusado(): void
    {
        $selection = $this->selections();
        $selection[0]['source_sha256'] = str_repeat('a', 64);

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::selections($selection);
    }

    public function test_chave_de_texto_livre_na_selecao_e_recusada(): void
    {
        $selection = $this->selections();
        $selection[0]['observation'] = 'Texto fictício não permitido';

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::selections($selection);
    }

    public function test_tipo_de_reconhecimento_desconhecido_e_recusado(): void
    {
        $selection = $this->selections();
        $selection[0]['source_type'] = 'outro';

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::selections($selection);
    }

    public function test_unidade_nao_prevista_na_politica_e_recusada(): void
    {
        $requirements = EjaCompletionUnits::requirements(
            $this->requirements(),
            96000
        );

        $selection = $this->selections();
        $selection[0]['unit_id'] = $this->uuid(999);

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::compile(
            $requirements,
            $selection,
            fn (): array => $this->evidence()
        );
    }

    public function test_mesma_fonte_nao_pode_superar_sua_capacidade(): void
    {
        $requirements = EjaCompletionUnits::requirements(
            $this->requirements(),
            96000
        );

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::compile(
            $requirements,
            $this->selections(),
            fn (): array => $this->evidence(48000)
        );
    }

    public function test_evidencia_exclusiva_nao_pode_ser_reutilizada(): void
    {
        $requirements = EjaCompletionUnits::requirements(
            $this->requirements(),
            96000
        );

        $this->expectException(ValidationException::class);

        EjaCompletionUnits::compile(
            $requirements,
            $this->selections(),
            fn (): array => [
                ...$this->evidence(),
                'exclusive_key' => 'mesma-aprovacao-curricular',
            ]
        );
    }

    public function test_carga_parcial_nao_representa_integralizacao(): void
    {
        $requirements = EjaCompletionUnits::requirements(
            $this->requirements(),
            96000
        );

        $result = EjaCompletionUnits::compile(
            $requirements,
            array_slice($this->selections(), 0, 3),
            fn (): array => $this->evidence()
        );

        $this->assertSame(72000, $result['total']);
        $this->assertFalse($result['complete']);
    }

    public function test_minutos_nulos_negativos_ou_fracionarios_nao_sao_aceitos(): void
    {
        foreach ([null, 0, -1, 10.5, '24000'] as $minutes) {
            $requirements = $this->requirements();
            $requirements[0]['minutes'] = $minutes;

            try {
                EjaCompletionUnits::requirements($requirements, 96000);
                $this->fail('Carga inválida foi aceita.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey(
                    'recognized_units',
                    $exception->errors()
                );
            }
        }
    }

    private function requirements(): array
    {
        $requirements = [];

        foreach (EjaCompletionUnits::AREAS as $index => $area) {
            $requirements[] = [
                'unit_id' => $this->uuid($index + 1),
                'component_id' => $this->uuid($index + 101),
                'area' => $area,
                'module' => 1,
                'minutes' => 24000,
            ];
        }

        return $requirements;
    }

    private function selections(): array
    {
        return array_map(fn (array $unit): array => [
            'unit_id' => $unit['unit_id'],
            'source_type' => 'estudos_anteriores',
            'source_id' => $this->uuid(201),
        ], $this->requirements());
    }

    private function evidence(int $capacity = 96000): array
    {
        return [
            'source_sha256' => str_repeat('a', 64),
            'source_revision' => 2,
            'matrix_id' => null,
            'budget_key' => 'fonte-ficticia',
            'capacity_minutes' => $capacity,
            'exclusive_key' => null,
        ];
    }

    private function uuid(int $number): string
    {
        return sprintf(
            '00000000-0000-4000-8000-%012d',
            $number
        );
    }
}
