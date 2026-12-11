<?php

namespace Tests\Feature\Students;

use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\StudentMergeFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class StudentMergeBlockersTest extends TwoMunicipalityTestCase
{
    use StudentMergeFixtures;

    public function test_previa_recusa_matriculas_simultaneas_mesmo_com_perfis_preservados(): void
    {
        $pair = $this->mergePair();
        $this->mergeLogin('municipal_manager');
        $this->mergeTenant(function () use ($pair): void {
            $db = DB::connection('tenant');
            StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $pair['kept'], 'school_id' => self::ESCOLA_A2,
                'school_year_id' => $pair['year'], 'status' => 'active', 'started_at' => '2027-02-05',
            ]);
            foreach (['student_census', 'student_health_profiles', 'student_special_education'] as $table) {
                $db->table($table)->insert([['student_id' => $pair['kept']], ['student_id' => $pair['merged']]]);
            }
        });
        $plan = $this->get($this->previewUrl($pair))->assertOk()->viewData('plan');
        $this->assertContains('Matrículas ativas no mesmo ano letivo. Conferir turmas e vínculos.', $plan['blockers']);
        foreach (['student_census', 'student_health_profiles', 'student_special_education'] as $table) {
            $this->assertSame(['move' => 0, 'stay' => 1], $plan['counts'][$table]);
        }
        $this->assertCount(3, $plan['warnings']);
        $this->post($this->mergeUrl(), $this->mergePayload($pair, $plan['sha256']))->assertStatus(303)->assertSessionHas('merge_errors');
        $this->mergeTenant(fn () => $this->assertSame(0, DB::connection('tenant')->table('student_merges')->count()));
    }

    public function test_previa_recusa_cadeia_e_reversao_com_nova_matricula(): void
    {
        $pair = $this->mergePair();
        $this->mergeLogin('municipal_manager');
        try {
            $plan = $this->get($this->previewUrl($pair))->assertOk()->viewData('plan');
            $this->post($this->mergeUrl(), $this->mergePayload($pair, $plan['sha256']))->assertStatus(303);
            $id = $this->mergeTenant(fn (): string => DB::connection('tenant')->table('student_merges')->sole()->id);
            $same = $this->get($this->previewUrl($pair))->assertOk()->viewData('plan');
            $this->assertContains('O cadastro de origem já está unificado.', $same['blockers']);
            $cross = $this->get($this->previewUrl(['kept' => $pair['merged'], 'merged' => $pair['kept']]))->assertOk()->viewData('plan');
            $this->assertContains('O cadastro mantido já está unificado.', $cross['blockers']);
            $this->mergeTenant(function () use ($pair): void {
                $year = SchoolYear::query()->create([
                    'id' => (string) Str::uuid(), 'year' => 2028,
                    'start_date' => '2028-02-01', 'end_date' => '2028-12-18', 'status' => 'active',
                ]);
                StudentEnrollment::query()->create([
                    'id' => (string) Str::uuid(), 'student_id' => $pair['kept'], 'school_id' => self::ESCOLA_A2,
                    'school_year_id' => $year->id, 'status' => 'active', 'started_at' => '2028-03-05',
                ]);
            });
            $url = $this->mergeUrl().'/'.$id.'/desfazer';
            $this->get($url)->assertOk()->assertSee('Há registros novos ou alterados desde a unificação');
            $this->post($url, ['motivo' => 'Revisão fictícia de duplicidade'])->assertStatus(303)->assertSessionHas('merge_errors');
            $this->mergeTenant(function () use ($pair, $id): void {
                $db = DB::connection('tenant');
                $this->assertNull($db->table('student_merges')->where('id', $id)->value('reverted_at'));
                $this->assertSame($pair['kept'], $db->table('students')->where('id', $pair['merged'])->value('merged_into_id'));
                $this->assertSame($pair['kept'], $db->table('student_enrollments')->where('id', $pair['enrollment'])->value('student_id'));
            });
        } finally {
            $this->cleanStudentMergeFixture();
        }
    }
}
