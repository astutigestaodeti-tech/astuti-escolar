<?php

namespace Tests\Unit\Academics;

use App\Documents\TranscriptPrintGrid;
use Tests\TestCase;

class TranscriptPrintGridTest extends TestCase
{
    public function test_quadro_casa_nomes_normalizados_sem_inventar_notas_ou_cargas(): void
    {
        $years = [
            [
                'year' => 2024, 'grades' => ['  MATEMÁTICA ' => 'A', 'Arte regional' => 'B'],
                'original_scale' => 'A a D', 'workload_hours' => 800,
            ],
            [
                'year' => 2025, 'grades' => ['Matematica' => '0,0', 'Ciências' => '7,5'],
                'workload_hours' => 160,
                'segments' => [[
                    'school' => 'Origem fictícia', 'components' => [['name' => 'Matematica', 'grade' => '9,0', 'hours' => 100]],
                ], [
                    'school' => 'Destino fictício', 'descriptive' => true,
                    'components' => [
                        ['name' => 'Matematica', 'grade' => '0,0', 'hours' => 100],
                        ['name' => 'Ciências', 'grade' => '7,5', 'hours' => 60],
                    ],
                    'external_assessments' => [[
                        'component' => 'Matematica', 'source_school' => 'Origem fictícia', 'grade' => '18',
                        'scale' => '0 a 20', 'equivalence' => '9,0', 'equivalence_decided' => true,
                        'source_document' => 'DOC-FICTICIO',
                    ]],
                ]],
            ],
            ['year' => 2026, 'grades' => [], 'situation' => 'Cursando'],
        ];

        $grid = TranscriptPrintGrid::build($years);
        $this->assertCount(4, $grid['rows']);
        $this->assertSame(['grade' => 'A', 'hours' => null], $grid['rows'][0]['cells'][0]);
        $this->assertSame(['grade' => '0,0', 'hours' => 100], $grid['rows'][0]['cells'][1]);
        $this->assertArrayNotHasKey(2, $grid['rows'][0]['cells']);
        $this->assertArrayNotHasKey(1, $grid['rows'][1]['cells']);
        $this->assertSame('Avaliação descritiva', $grid['rows'][3]['cells'][1]['grade']);
        $this->assertSame('-', TranscriptPrintGrid::value(null));
        $this->assertSame('0', TranscriptPrintGrid::value(0));
        $this->assertSame('-', TranscriptPrintGrid::hours(null));
        $this->assertSame('100,00 h', TranscriptPrintGrid::hours(100));
        $notes = implode(' ', array_column($grid['notes'], 'text'));
        $this->assertStringContainsString('Escala original: A a D', $notes);
        $this->assertStringContainsString('Matematica: 9,0', $notes);
        $this->assertStringContainsString('escala original 0 a 20', $notes);
        $this->assertStringContainsString('Equivalência: 9,0', $notes);
        $this->assertStringContainsString('DOC-FICTICIO', $notes);
    }
}
