<?php

namespace Tests\Feature\Students;

use Illuminate\Support\Facades\DB;
use Tests\Support\StudentMergeFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class StudentMergeStudentScopeMatrixTest extends TwoMunicipalityTestCase
{
    use StudentMergeFixtures;

    public function test_escola_e_papeis_nao_autorizados_nao_gravam_nem_acessam_previa(): void
    {
        $pair = $this->mergePair();
        $this->mergeTenant(function () use ($pair): void {
            foreach (['student_health_profiles', 'student_special_education', 'student_census'] as $table) {
                DB::connection('tenant')->table($table)->insert([['student_id' => $pair['kept']], ['student_id' => $pair['merged']]]);
            }
        });
        try {
            $url = $this->mergeUrl();
            $this->mergeLogin('municipal_manager');
            $preview = $this->get($this->previewUrl($pair))->assertOk()->viewData('plan');
            $payload = $this->mergePayload($pair, $preview['sha256']);
            foreach (['school_director', 'school_secretary', 'teacher'] as $role) {
                $this->mergeLogin($role, [self::ESCOLA_A2]);
                $this->get($url)->assertForbidden();
                $this->get($this->previewUrl($pair))->assertForbidden();
                $this->post($url, $payload)->assertForbidden();
            }
            $this->mergeTenant(fn () => $this->assertSame(0, DB::connection('tenant')->table('student_merges')->count()));
            $this->mergeLogin('municipal_manager');
            $this->post($url, $payload)->assertStatus(303);
            $id = $this->mergeTenant(fn (): string => DB::connection('tenant')->table('student_merges')->sole()->id);
            $this->mergeLogin('school_director', [self::ESCOLA_A2]);
            $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A2.'/alunos/'.$pair['merged'])->assertNotFound();
            $this->get($url.'/'.$id.'/desfazer')->assertForbidden();
            $this->post($url.'/'.$id.'/desfazer', ['motivo' => 'Reversão fictícia não autorizada'])->assertForbidden();
            $this->mergeLogin('school_director', [self::ESCOLA_A1]);
            $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$pair['merged'])->assertOk()->assertSee('Unificado em');
            $this->put('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$pair['merged'], ['full_name' => 'Alteração indevida'])->assertNotFound();
            $original = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$pair['merged'];
            foreach (['/saude', '/educacao-especial', '/censo', '/responsaveis/novo'] as $suffix) {
                $this->get($original.$suffix)->assertNotFound();
            }
            $this->post($original.'/saude', [])->assertNotFound();
            $this->post($original.'/educacao-especial', [])->assertNotFound();
            $this->put($original.'/censo', [])->assertNotFound();
            $this->post($original.'/responsaveis', [])->assertNotFound();
            $this->mergeTenant(function () use ($id, $pair): void {
                $db = DB::connection('tenant');
                $this->assertNull($db->table('student_merges')->where('id', $id)->value('reverted_at'));
                $this->assertSame($pair['kept'], $db->table('students')->where('id', $pair['merged'])->value('merged_into_id'));
            });
        } finally {
            $this->cleanStudentMergeFixture();
        }
    }

    public function test_confirmacao_expirada_nao_grava_e_nao_reapresenta_motivo(): void
    {
        $pair = $this->mergePair(false);
        $this->mergeLogin('municipal_manager');
        $preview = $this->get($this->previewUrl($pair))->assertOk()->viewData('plan');
        $this->travel(16)->minutes();
        try {
            $this->postJson($this->mergeUrl(), $this->mergePayload($pair, $preview['sha256']))->assertForbidden();
            $this->mergeTenant(fn () => $this->assertSame(0, DB::connection('tenant')->table('student_merges')->count()));
        } finally {
            $this->travelBack();
        }
    }
}
