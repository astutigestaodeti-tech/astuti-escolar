<?php

namespace Tests\Feature\Academics;

use App\Academics\ComponentAttendance;
use App\Academics\ReportCard;
use App\Academics\ReportCardContent;
use App\Academics\YearEndResults;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceOperation;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\CurriculumMatrix;
use App\Models\Tenant\ExternalAssessment;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\LessonConfirmation;
use App\Models\Tenant\LessonRecord;
use App\Models\Tenant\ReportCardPublication;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolCalendarDay;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StaffMember;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use App\Models\Tenant\WeeklyLessonSchedule;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\TwoMunicipalityTestCase;

class ComponentAttendanceTest extends TwoMunicipalityTestCase
{
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = $this->tenant(function (): array {
            $start = today()->subDays(100);
            $year = SchoolYear::query()->create([
                'id' => Str::uuid()->toString(), 'year' => $start->year, 'start_date' => $start->toDateString(),
                'end_date' => $start->copy()->addDays(95)->toDateString(), 'status' => 'active',
            ]);
            $period = AcademicPeriod::query()->where('school_year_id', $year->id)->where('number', 1)->sole();
            $component = CurricularComponent::query()->where('code', 'matematica')->sole();
            $matrix = CurriculumMatrix::query()->create([
                'id' => Str::uuid()->toString(), 'school_year_id' => $year->id, 'inep_stage_code' => 19,
                'version' => 1, 'components' => [['component_id' => $component->id, 'name' => $component->name, 'hours' => 80]],
                'created_by' => $this->auditFixtureUser->id, 'created_at' => now(),
            ]);
            $classes = [];
            $assignments = [];
            foreach (['origin' => self::ESCOLA_A1, 'destination' => self::ESCOLA_A2, 'other' => self::ESCOLA_A1] as $key => $school) {
                $class = SchoolClass::query()->create([
                    'id' => Str::uuid()->toString(), 'school_id' => $school, 'school_year_id' => $year->id,
                    'name' => 'Turma fictícia '.$key, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
                ]);
                SchoolClassCensus::query()->create(['school_class_id' => $class->id, 'inep_stage_code' => 19]);
                $classes[$key] = $class->id;
                WeeklyLessonSchedule::query()->create([
                    'id' => Str::uuid()->toString(), 'school_class_id' => $class->id, 'curriculum_matrix_id' => $matrix->id,
                    'version' => 1, 'starts_on' => $start->toDateString(), 'ends_on' => $year->end_date->toDateString(),
                    'lesson_minutes' => 45, 'weekly_counts' => [$component->id => array_fill(0, 7, 2)],
                    'created_by' => $this->auditFixtureUser->id, 'created_at' => now(), 'reason' => 'Grade inicial fictícia.',
                ]);
                $teacher = StaffMember::query()->create([
                    'id' => Str::uuid()->toString(), 'school_id' => $school, 'role' => 'teacher', 'status' => 'active',
                    'full_name' => 'Docente fictício '.$key, 'institutional_email' => $key.'@example.invalid',
                ]);
                $assignment = ClassTeacherAssignment::query()->create([
                    'id' => Str::uuid()->toString(), 'school_class_id' => $class->id, 'staff_member_id' => $teacher->id,
                    'curricular_component_id' => $component->id, 'starts_on' => $start->toDateString(),
                ]);
                $assignments[$key] = ['id' => $assignment->id, 'staff' => $teacher->id];
            }
            $this->ids = ['year' => $year->id, 'period' => $period->id, 'component' => $component->id,
                'classes' => $classes, 'assignments' => $assignments, 'start' => $start->toDateString()];
            foreach (range(0, 5) as $offset) {
                $this->confirm('origin', $offset);
            }
            foreach (range(6, 11) as $offset) {
                $this->confirm('destination', $offset);
            }
            SchoolCalendarDay::query()->create([
                'id' => Str::uuid()->toString(), 'school_year_id' => $year->id, 'school_id' => self::ESCOLA_A2,
                'date' => $this->day(5), 'kind' => 'holiday', 'description' => 'Feriado fictício da escola de destino.',
            ]);

            return $this->ids;
        });
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function day(int $offset): string
    {
        return Carbon::parse($this->ids['start'])->addDays($offset)->toDateString();
    }

    private function confirm(string $key, int $offset, int $given = 2, string $review = 'confirmed', bool $approve = false): void
    {
        $actor = $this->auditFixtureUser->id;
        $record = LessonRecord::query()->create([
            'id' => Str::uuid()->toString(), 'school_class_id' => $this->ids['classes'][$key], 'lesson_date' => $this->day($offset),
            'curricular_component_id' => $this->ids['component'], 'content' => 'Conteúdo fictício', 'bncc_codes' => [],
            'version' => 1, 'recorded_by' => $actor, 'updated_by' => $actor,
        ]);
        $data = [
            'school_class_id' => $record->school_class_id, 'lesson_date' => $this->day($offset), 'curricular_component_id' => $this->ids['component'],
            'lesson_record_id' => $record->id, 'given_count' => $given, 'not_given_count' => 0,
            'teacher_assignment_id' => $this->ids['assignments'][$key]['id'], 'taught_by' => $this->ids['assignments'][$key]['staff'],
            'recorded_by' => $actor, 'request_sha256' => str_repeat('a', 64),
        ];
        LessonConfirmation::query()->create([
            ...$data, 'id' => Str::uuid()->toString(), 'version' => 1, 'operation_id' => Str::uuid()->toString(),
            'review_state' => $approve ? 'pending' : $review,
        ]);
        if ($approve) {
            LessonConfirmation::query()->create([
                ...$data, 'id' => Str::uuid()->toString(), 'version' => 2, 'operation_id' => Str::uuid()->toString(),
                'review_state' => 'confirmed', 'reviewed_by' => $actor, 'reviewed_at' => now(),
            ]);
        }
    }

    private function entry(string $key = 'origin', ?int $start = 2, ?int $end = 5, ?int $absences = 2, ?string $studentId = null, string $status = 'completed', bool $grade = true): StudentEnrollment
    {
        $studentId ??= Student::query()->create([
            'id' => Str::uuid()->toString(), 'full_name' => 'Estudante fictício '.$key, 'birth_date' => '2014-03-01',
        ])->id;
        $entry = StudentEnrollment::query()->create([
            'id' => Str::uuid()->toString(), 'student_id' => $studentId,
            'school_id' => $key === 'destination' ? self::ESCOLA_A2 : self::ESCOLA_A1,
            'school_year_id' => $this->ids['year'], 'school_class_id' => $this->ids['classes'][$key],
            'started_at' => $start === null ? null : $this->day($start), 'ended_at' => $end === null ? null : $this->day($end), 'status' => $status,
        ]);
        if ($grade) {
            GradeEntry::query()->create([
                'id' => Str::uuid()->toString(), 'student_enrollment_id' => $entry->id, 'school_class_id' => $entry->school_class_id,
                'academic_period_id' => $this->ids['period'], 'curricular_component_id' => $this->ids['component'],
                'absences' => $absences, 'recorded_by' => $this->auditFixtureUser->id, 'updated_by' => $this->auditFixtureUser->id,
            ]);
        }

        return $entry;
    }

    private function actor(string $role = 'municipal_manager', array $schools = [], ?string $email = null): User
    {
        $actor = $this->criarUsuario($email ?? Str::uuid()->toString().'@example.invalid');
        $this->vincular($actor, $this->municipioA, $role, $schools);

        return $actor;
    }

    private function calculate(User $actor, StudentEnrollment $entry, bool $path = false): array
    {
        $service = app(ComponentAttendance::class);

        return $path
            ? $service->forPath($actor, $this->municipioA, $entry->id, $this->ids['component'], $this->ids['period'])
            : $service->forEnrollment($actor, $this->municipioA, $entry->id, $this->ids['component'], $this->ids['period']);
    }

    public function test_a13_a14_denominador_da_janela_faltas_zero_nulas_e_excessivas(): void
    {
        $actor = $this->actor();
        $this->tenant(function () use ($actor): void {
            foreach ([2 => 75, 0 => 100, 9 => null] as $absences => $expected) {
                $entry = $this->entry(absences: $absences);
                $data = $this->calculate($actor, $entry);
                $this->assertSame(8, $data['given']);
                $this->assertSame($absences, $data['absences']);
                $this->assertEquals($expected, $data['percentage']);
                $this->assertSame(['from' => $this->day(2), 'until' => $this->day(5)], $data['window']);
                $this->assertCount(4, $data['confirmation_versions']);
                $this->assertSame(ComponentAttendance::VERSION, $data['version']);
                $this->assertSame(ComponentAttendance::SOURCE, $data['source']);
                $this->assertTrue($data['complementary']);
                $this->assertSame($absences === 9 ? ['absences_out_of_range'] : [], $data['pending_reasons']);
            }
            $null = $this->calculate($actor, $this->entry(absences: null));
            $this->assertNull($null['percentage']);
            $this->assertContains('absences_missing', $null['pending_reasons']);
            $uncertain = $this->calculate($actor, $this->entry(start: null));
            $this->assertNull($uncertain['percentage']);
            $this->assertContains('uncertain_enrollment_window', $uncertain['pending_reasons']);
            $zero = $this->calculate($actor, $this->entry(key: 'destination', start: 5, end: 5, absences: 0));
            $this->assertSame(0, $zero['given']);
            $this->assertNull($zero['percentage']);
            $this->assertContains('no_confirmed_lessons', $zero['pending_reasons']);
        });
    }

    public function test_a14_pendencias_na_janela_impedem_percentual_mas_fora_dela_nao(): void
    {
        $actor = $this->actor();
        $this->tenant(function () use ($actor): void {
            $this->confirm('origin', 6, given: 3, review: 'pending');
            $complete = $this->calculate($actor, $this->entry());
            $this->assertEquals(75, $complete['percentage']);
            $pending = $this->calculate($actor, $this->entry(end: 7));
            $this->assertSame(8, $pending['given']);
            $this->assertNull($pending['percentage']);
            $this->assertContains('lessons_awaiting_review', $pending['pending_reasons']);
            $this->assertContains('lessons_unconfirmed', $pending['pending_reasons']);
            $this->assertNull($pending['present']);
        });
    }

    private function transfer(bool $linked = true): array
    {
        $origin = $this->entry(status: 'transferred');
        $destination = $this->entry(key: 'destination', start: 5, end: 11, absences: 1, studentId: $origin->student_id);
        if ($linked) {
            DB::connection('tenant')->table('enrollment_transfer_links')->insert([
                'source_enrollment_id' => $origin->id, 'destination_enrollment_id' => $destination->id, 'transfer_date' => $this->day(5),
            ]);
        }

        return [$origin, $destination];
    }

    public function test_a15_transferencia_comprovada_soma_numeradores_e_denominadores_e_recusa_fronteira_ambigua(): void
    {
        $actor = $this->actor();
        $this->tenant(function () use ($actor): void {
            [$origin, $destination] = $this->transfer();
            $data = $this->calculate($actor, $destination, true);
            $this->assertSame('complete', $data['state']);
            $this->assertSame([$origin->id, $destination->id], array_column($data['segments'], 'enrollment_id'));
            $this->assertSame([8, 12], array_column($data['segments'], 'given'));
            $this->assertSame([2, 1], array_column($data['segments'], 'absences'));
            $this->assertSame(20, $data['given']);
            $this->assertSame(17, $data['present']);
            $this->assertEquals(85, $data['percentage']);
            $this->assertCount(10, $data['given_by_date']);

            $this->confirm('destination', 5, approve: true);
            $ambiguous = $this->calculate($actor, $destination, true);
            $this->assertNull($ambiguous['percentage']);
            $this->assertNull($ambiguous['given']);
            $this->assertContains('ambiguous_transfer_boundary', $ambiguous['pending_reasons']);

            [, $unlinked] = $this->transfer(false);
            $pending = $this->calculate($actor, $unlinked, true);
            $this->assertNull($pending['percentage']);
            $this->assertSame(['unproven_transfer_path'], $pending['pending_reasons']);
        });
    }

    public function test_a15_troca_de_turma_sem_trilha_nao_rateia_faltas(): void
    {
        $actor = $this->actor();
        $this->tenant(function () use ($actor): void {
            $entry = $this->entry(grade: false);
            $entry->update(['school_class_id' => $this->ids['classes']['other']]);
            $data = $this->calculate($actor, $entry);
            $this->assertNull($data['percentage']);
            $this->assertSame(['untracked_class_change'], $data['pending_reasons']);
        });
    }

    public function test_a17_a20_boletim_destino_contribuicao_numerica_snapshot_e_offline(): void
    {
        $director = $this->actor('school_director', [self::ESCOLA_A2]);
        $secret = app(Totp::class)->generateSecret();
        $director->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $this->actingAs($director)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();

        [$studentId, $originId, $destinationId, $oldContent, $inputHash] = $this->tenant(function () use ($director): array {
            [$origin, $destination] = $this->transfer();
            $destination->update(['status' => 'active', 'ended_at' => null]);
            $period = AcademicPeriod::query()->findOrFail($this->ids['period']);
            $period->update(['ends_on' => $this->day(11)]);
            $school = School::query()->findOrFail(self::ESCOLA_A2);
            $service = app(ComponentAttendance::class);
            $map = [$this->ids['component'] => 'Matemática'];
            $projection = $service->forDocument($director, $this->municipioA, $school, $destination, collect([$period]), $map);
            $value = $projection[$this->ids['component']];
            $this->assertEquals(85, $value['percentage']);
            $this->assertSame(20, $value['given']);
            $this->assertSame(3, $value['absences']);
            $this->assertSame(['name', 'source', 'version', 'state', 'given', 'absences', 'percentage'], array_keys($value));
            $this->assertStringNotContainsString($origin->id, json_encode($projection));
            try {
                $service->forPath($director, $this->municipioA, $destination->id, $this->ids['component'], $period->id);
                $this->fail('Consulta nominal da origem indevidamente permitida.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }

            $period->forceFill(['closed_at' => now(), 'closed_by' => $director->id, 'close_reason' => 'Fechamento fictício para boletim.'])->save();
            // Simula uma publicação anterior à introdução do complemento.
            $old = app(ReportCardContent::class)->capture($school, $destination, $period, app(ReportCard::class));
            $publication = ReportCardPublication::query()->create([
                'id' => Str::uuid()->toString(), 'school_class_id' => $destination->school_class_id, 'academic_period_id' => $period->id,
                'version' => 1, 'published_by' => $director->id, 'published_at' => now(),
            ]);
            $publication->snapshots()->create(['id' => Str::uuid()->toString(), 'student_enrollment_id' => $destination->id, 'content' => $old]);
            $publication->forceFill(['sealed_at' => now()])->save();
            $hash = app(YearEndResults::class)->forClass($destination->schoolClass)['records']->firstWhere('enrollment.id', $destination->id)['input_hash'];
            AttendanceOperation::query()->create([
                'operation_id' => Str::uuid()->toString(), 'school_class_id' => $destination->school_class_id,
                'attendance_date' => $this->day(8), 'user_id' => $director->id, 'status' => 'review',
                'known_version' => 0, 'declared_at' => now(), 'received_at' => now(), 'result_code' => 'conflict',
                'http_status' => 409, 'review_marks' => [$destination->student_id => ['status' => 'absent']],
            ]);

            return [$destination->student_id, $origin->id, $destination->id, $old, $hash];
        });
        $schoolUrl = '/m/municipio-a/escolas/'.self::ESCOLA_A2;
        $url = $schoolUrl.'/alunos/'.$studentId.'/boletim?periodo='.$this->ids['period'];
        $publish = $schoolUrl.'/turmas/'.$this->ids['classes']['destination'].'/publicacoes-boletim';
        $this->get($url.'&versao=1')->assertOk()->assertDontSee('Frequência complementar');
        $this->get($url.'&previa=1')->assertOk()->assertSee('Frequência complementar')->assertSee('85,0%')->assertSee('Não informado');
        $this->post($publish, ['periodo' => $this->ids['period'], 'version' => 1, 'reason' => 'Nova versão fictícia com complemento.'])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($url.'&versao=2')->assertOk()->assertSee('85,0%')->assertSee('Frequência complementar');
        $this->tenant(function () use ($destinationId, $originId, $oldContent, $inputHash): void {
            $versions = ReportCardPublication::query()->orderBy('version')->get();
            $old = $versions[0]->snapshots()->sole()->content;
            $new = $versions[1]->snapshots()->sole()->content;
            $this->assertEquals($oldContent, $old);
            $this->assertArrayNotHasKey('component_frequency', $old);
            $this->assertEquals(85, $new['component_frequency'][$this->ids['component']]['percentage']);
            $this->assertSame('complete', $new['component_frequency'][$this->ids['component']]['state']);
            $this->assertStringNotContainsString($originId, json_encode($new['component_frequency']));
            $this->assertSame($old['frequency'], $new['frequency']);
            $entry = StudentEnrollment::query()->findOrFail($destinationId);
            $this->assertSame($inputHash, app(YearEndResults::class)->forClass($entry->schoolClass)['records']->firstWhere('enrollment.id', $entry->id)['input_hash']);
        });
        // Reenvio da mesma versão não cria uma publicação adicional.
        $this->post($publish, ['periodo' => $this->ids['period'], 'version' => 1, 'reason' => 'Nova versão fictícia com complemento.'])->assertSessionHasErrors('version');
        $this->tenant(fn () => $this->assertSame(2, ReportCardPublication::query()->count()));
    }

    public function test_a17_historico_destino_consolida_sem_expor_segmentos_na_frequencia(): void
    {
        $director = $this->actor('school_director', [self::ESCOLA_A2]);
        $previousDirector = $this->actor('school_director', [self::ESCOLA_A1]);
        $secret = app(Totp::class)->generateSecret();
        $director->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $this->actingAs($director)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
        [$studentId, $originId] = $this->tenant(function () use ($director, $previousDirector): array {
            [$origin, $destination] = $this->transfer();
            $period = AcademicPeriod::query()->findOrFail($this->ids['period']);
            $service = app(ComponentAttendance::class);
            $map = [$this->ids['component'] => 'Matemática'];
            $school = School::query()->findOrFail(self::ESCOLA_A2);
            $value = $service->forDocument($director, $this->municipioA, $school, $destination, collect([$period]), $map, true)[$this->ids['component']];
            $this->assertEquals(85, $value['percentage']);
            $previous = $service->forDocument($previousDirector, $this->municipioA, School::query()->findOrFail(self::ESCOLA_A1), $origin, collect([$period]), $map, true);
            $this->assertSame('pending', $previous[$this->ids['component']]['state']);
            $this->assertNull($previous[$this->ids['component']]['given']);
            foreach ([$origin, $destination] as $entry) {
                GradeEntry::query()->where('student_enrollment_id', $entry->id)->update(['grade' => 8]);
                $session = AttendanceSession::query()->create([
                    'id' => Str::uuid()->toString(), 'school_class_id' => $entry->school_class_id,
                    'attendance_date' => $entry->started_at->toDateString(), 'recorded_at' => now(), 'recorded_by' => $director->id,
                ]);
                AttendanceMark::query()->create([
                    'id' => Str::uuid()->toString(), 'attendance_session_id' => $session->id,
                    'student_id' => $entry->student_id, 'status' => 'present',
                ]);
            }
            AcademicPeriod::query()->where('school_year_id', $this->ids['year'])->update([
                'closed_at' => now(), 'closed_by' => $director->id, 'close_reason' => 'Fechamento fictício do período.',
            ]);
            foreach ([$origin, $destination] as $entry) {
                $record = app(YearEndResults::class)->forClass($entry->schoolClass)['records']->firstWhere('enrollment.id', $entry->id);
                StudentFinalResult::query()->create([
                    'id' => Str::uuid()->toString(), 'school_class_id' => $entry->school_class_id, 'student_enrollment_id' => $entry->id,
                    'suggested_result' => 'aprovado', 'result' => 'aprovado', 'confirmed_by' => $director->id,
                    'confirmed_at' => now(), 'assessment_policy_id' => $record['policy_id'], 'assessment_input_hash' => $record['input_hash'],
                ]);
                ClassYearClosure::query()->whereKey($entry->school_class_id)->update([
                    'closed_at' => now(), 'closed_by' => $director->id, 'close_reason' => 'Fechamento fictício da turma.',
                ]);
            }

            return [$destination->student_id, $origin->id];
        });
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A2.'/alunos/'.$studentId.'/historico-escolar';
        $preview = $this->get($url)->assertOk()->assertSee('85,0%')->viewData('data');
        $this->assertSame([], $preview['warnings']);
        $this->assertEquals(100, $preview['years'][0]['frequency']);
        $payload = ['operation_id' => Str::uuid()->toString()];
        $response = $this->post($url.'/emitir', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url.'/emitir', $payload)->assertRedirect($response->headers->get('Location'));
        $this->get($response->headers->get('Location'))->assertOk()->assertSee('85,0%')->assertSee('Frequência diária oficial');
        $this->tenant(function () use ($originId): void {
            $snapshot = IssuedDocument::query()->where('kind', 'school_transcript')->sole()->transcript_snapshot;
            $value = $snapshot['years'][0]['component_frequency'][$this->ids['component']];
            $this->assertEquals(85, $value['percentage']);
            $this->assertStringNotContainsString($originId, json_encode($value));
            $this->assertEquals(100, $snapshot['years'][0]['frequency']);
        });
    }

    public function test_a16_avaliacao_externa_nao_supre_faltas_e_escopo_nominal_e_reavaliado(): void
    {
        $manager = $this->actor();
        $director = $this->actor('school_director', [self::ESCOLA_A1]);
        $teacher = $this->actor('teacher', [self::ESCOLA_A1], 'origin@example.invalid');
        $otherTeacher = $this->actor('teacher', [self::ESCOLA_A1], 'other@example.invalid');
        $coordinator = $this->actor('school_coordinator', [self::ESCOLA_A1]);
        $secretary = $this->actor('school_secretary', [self::ESCOLA_A1]);
        $otherDirector = $this->actor('school_director', [self::ESCOLA_A2]);
        $this->tenant(function () use ($manager, $director, $teacher, $otherTeacher, $coordinator, $secretary, $otherDirector): void {
            $entry = $this->entry(grade: false);
            ExternalAssessment::query()->create([
                'id' => Str::uuid()->toString(), 'student_enrollment_id' => $entry->id, 'school_class_id' => $entry->school_class_id,
                'academic_period_id' => $this->ids['period'], 'curricular_component_id' => $this->ids['component'],
                'source_school' => 'Escola externa fictícia', 'source_document' => 'Documento fictício',
                'source_grade' => '10', 'source_scale' => '0 a 10', 'recorded_by' => $this->auditFixtureUser->id, 'created_at' => now(),
            ]);
            foreach ([$manager, $director, $teacher, $coordinator, $secretary] as $actor) {
                $data = $this->calculate($actor, $entry);
                $this->assertSame(8, $data['given']);
                $this->assertNull($data['percentage']);
                $this->assertSame(['absences_missing'], $data['pending_reasons']);
            }
            [, $destination] = $this->transfer();
            foreach ([
                fn () => $this->calculate($otherDirector, $entry),
                fn () => $this->calculate($otherTeacher, $entry),
                fn () => $this->calculate($director, $destination, true),
                fn () => $this->calculate($otherDirector, $destination, true),
            ] as $denied) {
                try {
                    $denied();
                    $this->fail('Acesso nominal fora do escopo.');
                } catch (HttpException $exception) {
                    $this->assertSame(403, $exception->getStatusCode());
                }
            }
            ClassTeacherAssignment::query()->whereKey($this->ids['assignments']['origin']['id'])->update(['ends_on' => $this->day(11)]);
            try {
                $this->calculate($teacher, $entry);
                $this->fail('Docente com atribuição encerrada conservou o acesso.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        });
    }
}
