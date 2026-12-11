<?php

namespace Tests\Feature\Students;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\StudentMergeFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class StudentMergeConcurrencyTest extends TwoMunicipalityTestCase
{
    use StudentMergeFixtures;

    public function test_duas_unificacoes_cruzadas_concorrentes_nao_formam_cadeia(): void
    {
        $pair = $this->mergePair(false);
        $user = $this->mergeLogin('municipal_manager');
        $left = $this->get($this->previewUrl($pair))->assertOk()->viewData('plan')['sha256'];
        $right = $this->get($this->previewUrl(['kept' => $pair['merged'], 'merged' => $pair['kept']]))->assertOk()->viewData('plan')['sha256'];
        $workers = [];
        try {
            $this->mergeTenant(function () use ($pair, $user, $left, $right, &$workers): void {
                $db = DB::connection('tenant');
                $db->transaction(function () use ($db, $pair, $user, $left, $right, &$workers): void {
                    // Barreira: ambos os processos precisam iniciar antes de
                    // liberar a primeira trava ordenada dos dois candidatos.
                    $ids = [$pair['kept'], $pair['merged']];
                    sort($ids);
                    $db->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['astuti-unificacao-aluno:'.$ids[0]]);
                    $config = [
                        'tenant' => $db->getConfig(), 'platform' => DB::connection('platform')->getConfig(),
                        'municipality' => $this->municipioA->getAttributes(), 'actor' => $user->id,
                    ];
                    foreach ([
                        ['kept' => $pair['kept'], 'merged' => $pair['merged'], 'sha' => $left],
                        ['kept' => $pair['merged'], 'merged' => $pair['kept'], 'sha' => $right],
                    ] as $direction) {
                        $process = new Process([PHP_BINARY, base_path('tests/Support/StudentMergeWorker.php')], base_path());
                        $process->setInput(json_encode($config + $direction, JSON_THROW_ON_ERROR))->setTimeout(35);
                        $process->start();
                        $workers[] = $process;
                    }
                    foreach ($workers as $worker) {
                        $this->assertTrue($worker->waitUntil(fn (string $type, string $data): bool => str_contains($data, 'ready')));
                        $this->assertTrue($worker->isRunning());
                    }
                });
            });
            $accepted = $conflicts = 0;
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
                $accepted += (int) str_contains($worker->getOutput(), 'accepted');
                $conflicts += (int) str_contains($worker->getOutput(), 'conflict');
            }
            $this->assertSame(1, $accepted);
            $this->assertSame(1, $conflicts);
            $this->mergeTenant(function () use ($pair): void {
                $db = DB::connection('tenant');
                $this->assertSame(1, $db->table('student_merges')->whereNull('reverted_at')->count());
                $this->assertSame(1, $db->table('students')->whereIn('id', array_values($pair))->whereNotNull('merged_into_id')->count());
                $this->assertSame(1, $db->table('audit_logs')->where('action', 'student.merged')->count());
            });
        } finally {
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop(1);
                }
            }
            $this->cleanStudentMergeFixture();
        }
    }
}
