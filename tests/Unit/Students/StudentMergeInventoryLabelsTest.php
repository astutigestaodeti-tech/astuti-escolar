<?php

namespace Tests\Unit\Students;

use App\Students\StudentMergeInventory;
use PHPUnit\Framework\TestCase;

class StudentMergeInventoryLabelsTest extends TestCase
{
    public function test_todo_registro_da_unificacao_tem_nome_em_portugues(): void
    {
        $tables = array_keys(StudentMergeInventory::MUTABLE + StudentMergeInventory::HISTORICAL);
        sort($tables);
        $labeled = array_keys(StudentMergeInventory::LABELS);
        sort($labeled);

        $this->assertSame($tables, $labeled);
        foreach ($tables as $table) {
            $this->assertStringNotContainsString('_', StudentMergeInventory::label($table));
        }
    }
}
