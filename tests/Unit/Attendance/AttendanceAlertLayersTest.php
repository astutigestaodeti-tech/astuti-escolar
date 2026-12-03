<?php

namespace Tests\Unit\Attendance;

use App\Attendance\AttendanceAlertLayers;
use PHPUnit\Framework\TestCase;

class AttendanceAlertLayersTest extends TestCase
{
    public function test_gatilho_legal_usa_limite_estrito_e_inclui_justificadas(): void
    {
        $base = ['planned' => 200, 'present' => 5, 'absent' => 14, 'justified' => 1, 'expected' => 22, 'remaining' => 178];
        $atLimit = AttendanceAlertLayers::calculate($base, 75.0, 30, false, false);
        $above = AttendanceAlertLayers::calculate([...$base, 'absent' => 15], 75.0, 30, false, false);
        $this->assertEquals(50, $atLimit['allowed_absences']);
        $this->assertEquals(15, $atLimit['legal_limit']);
        $this->assertFalse($atLimit['legal_trigger']);
        $this->assertTrue($above['legal_trigger']);
        $this->assertSame(20, $atLimit['marks']);
        $this->assertEquals(25, $atLimit['frequency']);
        $this->assertEquals(100 * 183 / 198, $atLimit['maximum_possible']);
        $this->assertTrue(AttendanceAlertLayers::calculate($base, 75.0, 20, false, false)['legal_trigger']);
    }

    public function test_pre_escola_sem_retencao_e_apuracao_pendente(): void
    {
        $base = ['planned' => 200, 'present' => 20, 'absent' => 24, 'justified' => 0, 'expected' => 44, 'remaining' => 156];
        $atLimit = AttendanceAlertLayers::calculate($base, 60.0, 30, false, true);
        $this->assertFalse($atLimit['legal_trigger']);
        $this->assertTrue($atLimit['no_retention']);
        $this->assertTrue(AttendanceAlertLayers::calculate([...$base, 'justified' => 1], 60.0, 30, false, true)['legal_trigger']);
        $pending = AttendanceAlertLayers::calculate($base, null, 30, true, true);
        $this->assertTrue($pending['pending']);
        $this->assertFalse($pending['legal_trigger']);
        $this->assertNull($pending['maximum_possible']);
    }
}
