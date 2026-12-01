<?php

namespace Tests\Feature\Students;

use App\Security\Totp;
use App\Students\EnrollmentEligibility;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class EnrollmentDiagnosticsTest extends TwoMunicipalityTestCase
{
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $this->ids = $this->tenant(function (): array {
            $db = DB::connection('tenant');
            $year = (string) Str::uuid();
            $next = (string) Str::uuid();
            $db->table('school_years')->insert([
                ['id' => $year, 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active'],
                ['id' => $next, 'year' => 2028, 'start_date' => '2028-02-01', 'end_date' => '2028-12-17', 'status' => 'planned'],
            ]);
            $classes = [];
            foreach ([[self::ESCOLA_A1, $year, 'Ensino Fundamental'], [self::ESCOLA_A2, $year, 'Educação Infantil'], [self::ESCOLA_A1, $year, 'AEE'], [self::ESCOLA_A2, $next, 'Regular']] as [$school, $y, $modality]) {
                $classes[] = $class = (string) Str::uuid();
                $db->table('school_classes')->insert(['id' => $class, 'school_id' => $school, 'school_year_id' => $y,
                    'name' => 'Turma fictícia '.count($classes), 'stage' => 'Ensino Fundamental', 'modality' => $modality, 'shift' => 'Manhã', 'status' => 'active']);
            }
            $person = (string) Str::uuid();
            $homonym = (string) Str::uuid();
            $third = (string) Str::uuid();
            $db->table('students')->insert([['id' => $person, 'full_name' => 'Aluno Fictício Comum'], ['id' => $homonym, 'full_name' => 'Aluno Fictício Comum'], ['id' => $third, 'full_name' => 'Aluno Fictício Terceiro']]);
            $ids = ['year' => $year, 'next' => $next, 'person' => $person, 'homonym' => $homonym, 'classes' => $classes];
            $rows = [
                'origin' => [$person, self::ESCOLA_A1, $year, $classes[0], 'active', '2027-02-01', null],
                'other' => [$person, self::ESCOLA_A2, $year, $classes[1], 'active', '2027-03-01', null],
                'other_label' => [$third, self::ESCOLA_A1, $year, $classes[2], 'active', '2027-03-01', null],
                'next_link' => [$person, self::ESCOLA_A2, $next, $classes[3], 'active', '2028-02-01', null],
                'homonym_link' => [$homonym, self::ESCOLA_A1, $year, $classes[0], 'active', '2027-02-01', null],
            ];
            foreach ($rows as $key => [$student, $school, $y, $class, $status, $start, $end]) {
                $ids[$key] = (string) Str::uuid();
                $db->table('student_enrollments')->insert(['id' => $ids[$key], 'student_id' => $student, 'school_id' => $school,
                    'school_year_id' => $y, 'school_class_id' => $class, 'status' => $status, 'started_at' => $start, 'ended_at' => $end]);
            }

            return $ids;
        });
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function login(string $role, array $schools = []): void
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
    }

    public function test_m02_m09_catalogo_identidade_janelas_inclusivas_e_anos_distintos(): void
    {
        $this->tenant(function (): void {
            $service = app(EnrollmentEligibility::class);
            $rows = $service->links(null)->get()->keyBy('enrollment_id');
            $this->assertTrue($rows[$this->ids['origin']]->regular_overlap);
            $this->assertTrue($rows[$this->ids['other']]->regular_overlap);
            $this->assertFalse($rows[$this->ids['homonym_link']]->regular_overlap);
            $this->assertFalse($rows[$this->ids['next_link']]->regular_overlap);
            $this->assertFalse($rows[$this->ids['other_label']]->regular_overlap);
            $this->assertSame('regular', $rows[$this->ids['other_label']]->classification);
            $this->assertSame('eligible', $service->assessment($rows[$this->ids['other_label']]));
            $this->assertSame('regular', $rows[$this->ids['origin']]->classification);
            $this->assertSame('regular', $rows[$this->ids['other']]->classification);
            $this->assertArrayNotHasKey('unclassified', EnrollmentEligibility::ISSUES);
            $this->assertSame('conflict', $service->assessment($rows[$this->ids['origin']]));
            $this->assertSame('eligible', $service->assessment($rows[$this->ids['homonym_link']]));
            $this->assertCount(1, $service->forPerson($this->ids['person'], [self::ESCOLA_A1], $this->ids['year'])->get());
            $this->assertCount(1, $service->forPerson($this->ids['homonym'], [self::ESCOLA_A1], $this->ids['year'])->get());
            $db = DB::connection('tenant');
            $db->table('student_enrollments')->where('id', $this->ids['origin'])->update(['status' => 'transferred', 'ended_at' => '2027-03-01']);
            $this->assertTrue($service->links(null)->where('e.id', $this->ids['origin'])->first()->regular_overlap);
            $db->table('enrollment_transfer_links')->insert(['source_enrollment_id' => $this->ids['origin'], 'destination_enrollment_id' => $this->ids['other'], 'transfer_date' => '2027-03-01']);
            $this->assertFalse($service->links(null)->where('e.id', $this->ids['origin'])->first()->regular_overlap);
            $this->assertFalse($service->links(null)->where('e.id', $this->ids['other'])->first()->regular_overlap);
            $this->assertFalse($service->links(null)->where('e.id', $this->ids['origin'])->first()->missing_transfer_link);
        });
    }

    public function test_m09_matricula_sem_turma_e_regular_e_tambem_concorre_na_janela(): void
    {
        $this->tenant(function (): void {
            $db = DB::connection('tenant');
            $service = app(EnrollmentEligibility::class);
            $db->table('student_enrollments')->where('id', $this->ids['other'])->update(['school_class_id' => null]);

            $rows = $service->diagnostics(null, $this->ids['year'], 'regular_overlap')->get()->keyBy('enrollment_id');
            $this->assertCount(2, $rows);
            $this->assertTrue($rows[$this->ids['origin']]->regular_overlap);
            $this->assertTrue($rows[$this->ids['other']]->regular_overlap);
            $this->assertSame('regular', $rows[$this->ids['other']]->classification);
            $this->assertTrue($rows[$this->ids['other']]->missing_class);
            $this->assertNull($rows[$this->ids['other']]->class_name);
            $this->assertSame($this->ids['other'], $service->diagnostics([self::ESCOLA_A2], $this->ids['year'], 'missing_class')->sole()->enrollment_id);
            $this->assertSame('conflict', $service->assessment($rows[$this->ids['other']]));

            $db->table('student_enrollments')->where('id', $this->ids['origin'])->update(['status' => 'transferred', 'ended_at' => '2027-03-01']);
            $this->assertTrue($service->links(null)->where('e.id', $this->ids['origin'])->first()->regular_overlap);
            $db->table('enrollment_transfer_links')->insert(['source_enrollment_id' => $this->ids['origin'], 'destination_enrollment_id' => $this->ids['other'], 'transfer_date' => '2027-03-01']);
            $this->assertFalse($service->links(null)->where('e.id', $this->ids['origin'])->first()->regular_overlap);
            $destination = $service->links(null)->where('e.id', $this->ids['other'])->first();
            $this->assertFalse($destination->regular_overlap);
            $this->assertTrue($destination->missing_class);
            $this->assertSame('review', $service->assessment($destination));
        });
    }

    public function test_m10_candidato_datas_estado_turma_incompativel_e_pessoa_inexistente(): void
    {
        $this->tenant(function (): void {
            $s = app(EnrollmentEligibility::class);
            $id = $this->ids['homonym'];
            $year = $this->ids['year'];
            $class = $this->ids['classes'][0];
            $candidate = $s->candidate($id, self::ESCOLA_A1, $year, $class, '2027-12-17', '2027-02-01', 'active');
            $this->assertTrue($candidate->inverted_window);
            $this->assertTrue($candidate->active_with_exit);
            $this->assertSame('conflict', $s->assessment($candidate));
            $this->assertTrue($s->candidate($id, self::ESCOLA_A1, $year, $class, '2027-01-31', null)->outside_year);
            $this->assertTrue($s->candidate($id, self::ESCOLA_A1, $year, $this->ids['classes'][1], '2027-02-01', null)->class_scope);
            $this->assertTrue($s->candidate($id, self::ESCOLA_A2, $year, $this->ids['classes'][3], '2027-02-01', null)->class_scope);
            $this->assertTrue($s->candidate($id, self::ESCOLA_A1, $year, $class, '2027-02-01', '2027-02-01', 'transferred')->missing_transfer_link);
            $this->assertNull($s->candidate((string) Str::uuid(), self::ESCOLA_A1, $year, $class, '2027-02-01', null));
            $this->assertSame('review', $s->assessment($s->candidate($id, self::ESCOLA_A1, $year, $class, null, null)));
            $this->assertSame('eligible', $s->assessment($s->candidate($id, self::ESCOLA_A1, $year, $class, '2027-12-17', null, 'active', $this->ids['homonym_link'])));
        });
    }

    public function test_m10_diagnostico_de_registros_existentes_sem_corrigir(): void
    {
        $this->tenant(function (): void {
            $db = DB::connection('tenant');
            $id = $this->ids['homonym_link'];
            $service = app(EnrollmentEligibility::class);
            $db->table('student_enrollments')->where('id', $id)->update(['started_at' => '2027-12-17', 'ended_at' => '2027-01-31']);
            foreach (['inverted_window', 'outside_year', 'active_with_exit'] as $issue) {
                $this->assertSame($id, $service->diagnostics([self::ESCOLA_A1], $this->ids['year'], $issue)->sole()->enrollment_id);
            }
            $db->table('student_enrollments')->where('id', $id)->update(['status' => 'transferred', 'started_at' => '2027-02-01', 'ended_at' => '2027-12-17']);
            $before = $db->table('student_enrollments')->where('id', $id)->first();
            $this->assertSame($id, $service->diagnostics([self::ESCOLA_A1], $this->ids['year'], 'missing_transfer_link')->sole()->enrollment_id);
            $this->assertEquals($before, $db->table('student_enrollments')->where('id', $id)->first());
        });
    }

    public function test_m25_m26_tela_somente_leitura_com_ano_e_escopo_de_direcao(): void
    {
        $this->login('school_director', [self::ESCOLA_A1]);
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/matriculas/diagnostico';
        $before = $this->tenant(fn (): array => DB::connection('tenant')->table('student_enrollments')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
        $response = $this->get($url.'?tipo=regular_overlap')->assertOk()->assertSee('Aluno Fictício Comum')
            ->assertSee('Sobreposição de escolarizações regulares')->assertDontSee('Turma fictícia 2')
            ->assertDontSee($this->ids['other'])->assertDontSee($this->ids['next_link']);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->get($url.'?ano='.$this->ids['next'])->assertNotFound();
        $this->get('/m/municipio-a/matriculas/diagnostico')->assertForbidden();
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A2.'/matriculas/diagnostico')->assertForbidden();
        $this->get('/m/municipio-b/escolas/'.self::ESCOLA_B1.'/matriculas/diagnostico')->assertForbidden();
        $this->login('school_secretary', [self::ESCOLA_A1]);
        $this->get($url)->assertForbidden();
        $this->login('teacher', [self::ESCOLA_A1]);
        $this->get($url)->assertForbidden();
        $this->login('municipal_manager');
        $this->get('/m/municipio-a/matriculas/diagnostico?ano='.$this->ids['year'].'&tipo=regular_overlap')->assertOk()->assertSee('Turma fictícia 2')->assertDontSee('Turma fictícia 4');
        $after = $this->tenant(fn (): array => DB::connection('tenant')->table('student_enrollments')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
        $this->assertSame($before, $after);
    }

    public function test_resumo_de_datas_separadas_em_uma_consulta_e_escopo_de_escola(): void
    {
        $this->tenant(function (): void {
            $db = DB::connection('tenant');
            $db->table('student_enrollments')->where('id', $this->ids['origin'])->update(['started_at' => null]);
            $db->table('student_enrollments')->where('id', $this->ids['homonym_link'])->update(['status' => 'abandoned', 'ended_at' => null]);
            $db->table('student_enrollments')->where('id', $this->ids['other'])->update(['started_at' => null]);
            $service = app(EnrollmentEligibility::class);
            $db->flushQueryLog();
            $db->enableQueryLog();
            try {
                $counts = $service->issueCounts([self::ESCOLA_A1], $this->ids['year']);
                $queries = $db->getQueryLog();
            } finally {
                $db->disableQueryLog();
                $db->flushQueryLog();
            }
            $this->assertCount(1, $queries);
            $this->assertSame(1, $counts['missing_start_date']);
            $this->assertSame(1, $counts['missing_end_date']);
            $this->assertSame(0, $counts['regular_overlap']);
            $this->assertSame($this->ids['origin'], $service->diagnostics([self::ESCOLA_A1], $this->ids['year'], 'missing_start_date')->sole()->enrollment_id);
            $this->assertSame($this->ids['homonym_link'], $service->diagnostics([self::ESCOLA_A1], $this->ids['year'], 'missing_end_date')->sole()->enrollment_id);
        });
    }

    public function test_m32_uma_consulta_para_um_e_mil_vinculos_com_escopo_sql(): void
    {
        $this->tenant(function (): void {
            $db = DB::connection('tenant');
            $students = $entries = [];
            for ($i = 0; $i < 999; $i++) {
                $id = (string) Str::uuid();
                $students[] = ['id' => $id, 'full_name' => 'Aluno fictício escala '.$i];
                $entries[] = ['id' => (string) Str::uuid(), 'student_id' => $id, 'school_id' => self::ESCOLA_A1,
                    'school_year_id' => $this->ids['year'], 'school_class_id' => $this->ids['classes'][0], 'status' => 'active', 'started_at' => '2027-01-31'];
            }
            foreach (['students' => $students, 'student_enrollments' => $entries] as $table => $rows) {
                foreach (array_chunk($rows, 200) as $chunk) {
                    $db->table($table)->insert($chunk);
                }
            }
            $s = app(EnrollmentEligibility::class);
            foreach ([1, 1000] as $size) {
                $db->flushQueryLog();
                $db->enableQueryLog();
                try {
                    $rows = $s->diagnostics([self::ESCOLA_A1], $this->ids['year'])
                        ->whereIn('enrollment_id', [$this->ids['origin'], ...array_column($entries, 'id')])->limit($size)->get();
                    $queries = $db->getQueryLog();
                    $this->assertCount($size, $rows);
                    $this->assertCount(1, $queries);
                    $this->assertStringContainsString('"e"."school_id" in', $queries[0]['query']);
                    $this->assertStringContainsString('"e"."school_year_id" =', $queries[0]['query']);
                    $this->assertTrue($rows->every(fn ($row) => $row->school_id === self::ESCOLA_A1));
                    $this->assertStringNotContainsString('cpf', $queries[0]['query']);
                } finally {
                    $db->disableQueryLog();
                    $db->flushQueryLog();
                }
            }
        });
    }
}
