<?php

namespace Tests\Feature\Documents;

use App\Academics\AssessmentCalculation;
use App\Academics\TranscriptAcademicSources;
use App\Academics\YearEndResults;
use App\Documents\TranscriptArchiveReference;
use App\Documents\TranscriptFingerprint;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AssessmentAttempt;
use App\Models\Tenant\AssessmentPolicy;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceOperation;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\CurriculumMatrix;
use App\Models\Tenant\DescriptiveAssessment;
use App\Models\Tenant\ExternalAssessment;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\InstitutionProfile;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\ReportCardPublication;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StaffMember;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use App\Models\Tenant\StudentPriorSchoolYear;
use App\Models\Tenant\TranscriptStandardNote;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDOException;
use RuntimeException;
use Tests\Support\TwoMunicipalityTestCase;

class SchoolTranscriptTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private string $studentId;

    private string $currentEnrollmentId;

    private string $closedEnrollmentId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-08-15 15:00:00'));
        [$this->studentId, $this->currentEnrollmentId, $this->closedEnrollmentId] =
            $this->tenant(function (): array {
                $student = Student::query()->create([
                    'id' => (string) Str::uuid(), 'full_name' => 'Ana Fictícia da Silva',
                    'birth_date' => '2016-03-10', 'birthplace_city' => 'Cidade Inventada',
                    'birthplace_state' => 'SP', 'ra' => '987654321-1/SP',
                ]);
                $oldYear = SchoolYear::query()->create([
                    'id' => (string) Str::uuid(), 'year' => 2026,
                    'start_date' => '2026-02-01', 'end_date' => '2026-12-16', 'status' => 'active',
                ]);
                $oldClass = SchoolClass::query()->create([
                    'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $oldYear->id,
                    'name' => '3º ano A', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                    'shift' => 'Manhã', 'status' => 'active',
                ]);
                SchoolClassCensus::query()->create(['school_class_id' => $oldClass->id, 'inep_stage_code' => 16]);
                $past = StudentEnrollment::query()->create([
                    'id' => (string) Str::uuid(), 'student_id' => $student->id,
                    'school_id' => self::ESCOLA_A1, 'school_year_id' => $oldYear->id,
                    'school_class_id' => $oldClass->id, 'status' => 'completed',
                ]);
                $currentYear = SchoolYear::query()->create([
                    'id' => (string) Str::uuid(), 'year' => 2027,
                    'start_date' => '2027-02-01', 'end_date' => '2027-12-16', 'status' => 'active',
                ]);
                $currentClass = SchoolClass::query()->create([
                    'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1,
                    'school_year_id' => $currentYear->id, 'name' => '4º ano A',
                    'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                    'shift' => 'Manhã', 'status' => 'active',
                ]);
                SchoolClassCensus::query()->create(['school_class_id' => $currentClass->id, 'inep_stage_code' => 17]);
                $current = StudentEnrollment::query()->create([
                    'id' => (string) Str::uuid(), 'student_id' => $student->id,
                    'school_id' => self::ESCOLA_A1, 'school_year_id' => $currentYear->id,
                    'school_class_id' => $currentClass->id, 'status' => 'active',
                ]);
                $component = CurricularComponent::query()->where('code', 'matematica')->sole();
                $this->matrix($oldYear->id, 16, $component, 200);
                $this->matrix($currentYear->id, 17, $component, 200);
                $periods = AcademicPeriod::query()->where('school_year_id', $oldYear->id)
                    ->orderBy('number')->limit(2)->get();
                foreach ($periods as $index => $period) {
                    GradeEntry::query()->create([
                        'id' => (string) Str::uuid(), 'school_class_id' => $oldClass->id,
                        'student_enrollment_id' => $past->id,
                        'academic_period_id' => $period->id,
                        'curricular_component_id' => $component->id,
                        'grade' => $index === 0 ? '7.0' : '9.0',
                        'recorded_by' => $this->auditFixtureUser->id,
                        'updated_by' => $this->auditFixtureUser->id,
                    ]);
                }
                foreach (AcademicPeriod::query()->where('school_year_id', $oldYear->id)->get() as $period) {
                    $period->forceFill([
                        'closed_at' => '2026-12-16 18:00:00',
                        'closed_by' => $this->auditFixtureUser->id,
                        'close_reason' => 'Fechamento fictício do período.',
                    ])->save();
                }
                StudentFinalResult::query()->create([
                    'id' => (string) Str::uuid(), 'school_class_id' => $oldClass->id,
                    'student_enrollment_id' => $past->id, 'suggested_result' => 'aprovado',
                    'result' => 'aprovado', 'confirmed_by' => $this->auditFixtureUser->id,
                    'confirmed_at' => '2026-12-17 09:00:00',
                ]);
                ClassYearClosure::query()->findOrFail($oldClass->id)->forceFill([
                    'closed_at' => '2026-12-17 11:00:00',
                    'closed_by' => $this->auditFixtureUser->id,
                    'close_reason' => 'Fechamento fictício após conferência anual.',
                ])->save();
                foreach ([1, 2, 3] as $number) {
                    $session = AttendanceSession::query()->create([
                        'id' => (string) Str::uuid(), 'school_class_id' => $oldClass->id,
                        'attendance_date' => '2026-10-0'.$number,
                        'recorded_at' => '2026-10-0'.$number.' 09:00:00',
                        'recorded_by' => $this->auditFixtureUser->id,
                    ]);
                    AttendanceMark::query()->create([
                        'id' => (string) Str::uuid(), 'attendance_session_id' => $session->id,
                        'student_id' => $student->id,
                        'status' => $number === 3 ? 'absent' : 'present',
                    ]);
                }

                return [$student->id, $current->id, $past->id];
            });
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function matrix(string $yearId, int $code, CurricularComponent $component, int $hours, int $version = 1): CurriculumMatrix
    {
        return CurriculumMatrix::query()->create([
            'id' => Str::uuid()->toString(), 'school_year_id' => $yearId, 'inep_stage_code' => $code,
            'version' => $version, 'components' => [['component_id' => $component->id, 'name' => $component->name, 'hours' => $hours]],
            'created_by' => $this->auditFixtureUser->id, 'created_at' => now(),
            'reason' => $version > 1 ? 'Revisão fictícia da matriz.' : null,
        ]);
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function login(string $role, array $schools = [self::ESCOLA_A1]): void
    {
        $user = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
    }

    private function url(string $school = self::ESCOLA_A1): string
    {
        return '/m/municipio-a/escolas/'.$school.'/alunos/'.$this->studentId.'/historico-escolar';
    }

    private function prior(int $year, array $extra = []): array
    {
        return array_replace([
            'year' => (string) $year,
            'stage' => '2º ano do Ensino Fundamental',
            'school' => 'Escola Externa Fictícia',
            'city' => 'Município Inventado',
            'state' => 'SP',
            'result' => 'Aprovado',
            'frequency' => '98,5',
            'grades' => [
                ['name' => 'Matemática', 'value' => 'A'],
                ['name' => 'Língua Portuguesa', 'value' => '8,5'],
            ],
        ], $extra);
    }

    private function confirmPrior(string $id, int $version = 1): void
    {
        $this->post($this->url().'/anteriores/'.$id.'/confirmar', [
            'expected_revision' => $version, 'confirmation' => '1',
            'reason' => 'Conferência expressa fictícia pela direção.',
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function issue(): array
    {
        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid(), 'observations' => 'Dados confirmados pela direção fictícia.'])->assertRedirect();

        return $this->tenant(fn (): array => IssuedDocument::query()
            ->where('kind', 'school_transcript')->sole()->toArray());
    }

    public function test_anos_fechados_entram_automaticamente_abertos_nao_e_prioridade_para_rede(): void
    {
        $this->login('school_secretary');
        $this->post($this->url().'/anteriores', $this->prior(2025))->assertRedirect();
        $this->post($this->url().'/anteriores', $this->prior(2026))->assertRedirect();

        $page = $this->get($this->url())->assertOk()
            ->assertSee('Ano em curso:')->assertSee('2027')
            ->assertSee('Ano anterior digitado coincide com vínculo da rede')
            ->assertSee('2025')->assertSee('2026');

        $preview = $page->viewData('data');
        $this->assertSame([], array_column($preview['years'], 'year'));
        $this->assertSame([2025, 2026, 2027], array_column($preview['previewYears'], 'year'));
        $this->assertSame('Cursando', $preview['previewYears'][2]['situation']);
        $this->assertSame([2027], $preview['inProgress']);
        $this->assertSame('anterior', $preview['previewYears'][0]['source']);
        $this->assertSame('rede', $preview['previewYears'][1]['source']);
        $this->assertSame('8,0', $preview['previewYears'][1]['grades']['Matemática']);
        $this->assertSame(66.7, $preview['previewYears'][1]['frequency']);
        $this->assertSame('aprovado', $preview['previewYears'][1]['result']);
        $this->assertCount(2, $preview['previous']);
        $this->login('school_director');
        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid()])->assertSessionHasErrors('observations');
    }

    public function test_anos_anteriores_aceitam_conceito_editam_e_nao_duplicam_o_ano(): void
    {
        $this->login('school_director');
        $this->post($this->url().'/anteriores', $this->prior(2025))->assertRedirect();
        $this->post($this->url().'/anteriores', $this->prior(2025))
            ->assertSessionHasErrors('year');

        $id = $this->tenant(fn (): string => StudentPriorSchoolYear::query()->sole()->id);
        $this->post($this->url().'/anteriores', $this->prior(2025, [
            'record' => $id, 'expected_revision' => 1, 'revision_reason' => 'Correção fictícia de conteúdo.', 'school' => 'Escola Fictícia Corrigida',
            'grades' => [['name' => 'Ciências', 'value' => 'B']],
        ]))->assertRedirect();
        $record = $this->tenant(fn (): array => StudentPriorSchoolYear::query()->sole()->toArray());
        $this->assertSame('Escola Fictícia Corrigida', $record['school_name']);
        $this->assertSame(['Ciências' => 'B'], $record['component_grades']);
        $this->assertSame(1, $this->tenant(fn (): int => AuditLog::query()->where('action', 'school_transcript.prior.created')->count()));
        $audit = $this->tenant(fn () => AuditLog::query()->where('action', 'school_transcript.prior.updated')->sole()->after);
        $this->assertTrue($audit['grades_changed']);
        $this->assertStringNotContainsString('Ciências', json_encode($audit));
    }

    public function test_emissao_verificavel_tem_snapshot_imutavel_e_pagina_publica_sem_nome(): void
    {
        $this->login('school_director');
        $this->post($this->url().'/anteriores', $this->prior(2025))->assertRedirect();
        $this->confirmPrior($this->tenant(fn (): string => StudentPriorSchoolYear::query()->sole()->id));
        $issued = $this->issue();
        $snapshot = $issued['transcript_snapshot'];

        $this->assertSame('school_transcript', $issued['kind']);
        $this->assertSame([2025, 2026], array_column($snapshot['years'], 'year'));
        $this->assertSame([2027], $snapshot['in_progress']);
        $this->assertSame('Ana Fictícia da Silva', $snapshot['header']['student']);
        $this->assertSame('987654321-1/SP', $snapshot['header']['ra']);
        $this->assertSame(TranscriptFingerprint::fromSnapshot($snapshot), $issued['transcript_sha256']);
        $this->assertMatchesRegularExpression('/\A[A-HJ-NP-Z2-9]{10}\z/D', $issued['verification_code']);

        $this->tenant(function (): void {
            Student::query()->findOrFail($this->studentId)->update(['full_name' => 'Nome Atualizado Posteriormente']);
            StudentPriorSchoolYear::query()->sole()->update(['school_name' => 'Escola Nova Alterada', 'revision_reason' => 'Correção fictícia após emissão.']);
        });

        $this->get($this->url().'/documentos/'.$issued['id'])->assertOk()
            ->assertSee('Ana Fictícia da Silva')->assertSee('Escola Externa Fictícia')
            ->assertDontSee('Nome Atualizado Posteriormente')->assertDontSee('Escola Nova Alterada')
            ->assertSee($issued['verification_code'])->assertSee('<svg', false)
            ->assertSee('documento-imprimir.js'); // padrão único (#516)

        $this->tenant(function () use ($issued): void {
            try {
                DB::connection('tenant')->table('issued_documents')->where('id', $issued['id'])
                    ->update(['transcript_sha256' => str_repeat('a', 64)]);
                $this->fail('Snapshot e hash precisam permanecer imutáveis no PostgreSQL.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('Snapshot do histórico escolar', $exception->getMessage());
            }
        });

        auth()->logout();
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $this->get('/verificar/'.$issued['verification_code'])->assertOk()
            ->assertSee('Histórico escolar')->assertSee('Unidade A')->assertSee('Documento válido')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertDontSee('Ana')->assertDontSee('Fictícia da Silva')
            ->assertDontSee('987654321')->assertDontSee('Matemática')
            ->assertDontSee('2026')->assertDontSee('2025')
            ->assertDontSee($issued['transcript_sha256']);
    }

    public function test_arquivamento_justificado_mantem_snapshot_e_auditoria_sem_motivo_em_claro(): void
    {
        $this->login('school_director');
        $this->post($this->url().'/anteriores', $this->prior(2025))->assertRedirect();
        $this->confirmPrior($this->tenant(fn (): string => StudentPriorSchoolYear::query()->sole()->id));
        $issued = $this->issue();
        $id = $this->tenant(fn (): string => StudentPriorSchoolYear::query()->sole()->id);

        $this->post($this->url().'/anteriores/'.$id.'/excluir', ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post($this->url().'/anteriores/'.$id.'/excluir', [
            'reason' => 'Registro anterior lançado incorretamente para teste.', 'expected_revision' => 2,
        ])->assertRedirect();
        $record = $this->tenant(fn (): array => StudentPriorSchoolYear::withTrashed()->findOrFail($id)->toArray());
        $this->assertNotNull($record['deleted_at']);
        $this->assertSame('Registro anterior lançado incorretamente para teste.', $record['deletion_reason']);
        $this->assertSame(3, $record['revision_number']);
        $this->assertSame(3, $this->tenant(fn (): int => StudentPriorSchoolYear::withTrashed()->findOrFail($id)->revisions()->count()));
        $page = $this->get($this->url())->assertOk()->assertSee('Anos anteriores arquivados')->assertSee('Revisão 3');
        $this->assertSame([2026, 2027], array_column($page->viewData('data')['previewYears'], 'year'));
        $this->get($this->url().'/documentos/'.$issued['id'])->assertOk()->assertSee('Escola Externa Fictícia');
        $log = $this->tenant(fn () => AuditLog::query()->where('action', 'school_transcript.prior.archived')->sole());
        $this->assertSame(2, $log->before['revision_number']);
        $this->assertSame(3, $log->after['revision_number']);
        $this->assertFalse($log->before['source_identified']);
        $this->assertFalse($log->after['source_identified']);
        $this->assertTrue($log->before['confirmed']);
        $this->assertTrue($log->after['confirmed']);
        $this->assertNull($log->before['deleted_at']);
        $this->assertNotNull($log->after['deleted_at']);
        $this->assertStringNotContainsString('Registro anterior lançado', json_encode([$log->before, $log->after]));
        $this->assertSame(1, $this->tenant(fn (): int => AuditLog::query()->where('action', 'school_transcript.issued')->count()));
    }

    public function test_professor_nao_consulta_nem_emite_e_gestao_municipal_so_consulta(): void
    {
        $this->login('teacher');
        $this->get($this->url())->assertForbidden();
        $this->post($this->url().'/anteriores', $this->prior(2025))->assertForbidden();
        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid()])->assertForbidden();

        $this->login('school_secretary', [self::ESCOLA_A2]);
        $this->get($this->url())->assertForbidden();
        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid()])->assertForbidden();

        $this->login('municipal_manager', []);
        $this->get($this->url())->assertOk()->assertSee('A gestão municipal consulta');
        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid()])->assertForbidden();
        $this->post($this->url().'/anteriores', $this->prior(2025))->assertForbidden();
    }

    public function test_revogacao_muda_validade_sem_mudar_snapshot_e_edicao_pede_2fa_recente(): void
    {
        $this->login('school_director');
        $issued = $this->issue();
        $this->travelTo(now()->addMinutes(20));
        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid()])->assertRedirect(route('two-factor.challenge'));
        $this->post($this->url().'/anteriores', $this->prior(2025))
            ->assertRedirect(route('two-factor.challenge'));
        $this->post($this->url().'/documentos/'.$issued['id'].'/revogar', [
            'reason' => 'Histórico substituído por documento retificado.',
        ])->assertRedirect(route('two-factor.challenge'));

        $this->assertSame(0, $this->tenant(fn (): int => StudentPriorSchoolYear::query()->count()));
        $this->assertNull($this->tenant(fn () => IssuedDocument::query()->findOrFail($issued['id'])->revoked_at));
    }

    public function test_h02_codigo_inep_identifica_eja_multi_e_exclui_infantil_e_medio(): void
    {
        $this->login('school_director');
        $this->tenant(function (): void {
            $entry = StudentEnrollment::query()->findOrFail($this->currentEnrollmentId);
            // O texto não define a etapa e um código individual residual não
            // prevalece em turma regular ou EJA.
            $entry->schoolClass->update(['stage' => 'Educação Infantil']);
            $entry->update(['inep_stage_code' => 17]);
        });

        $cases = [
            [69, 17, 'EJA - Ensino Fundamental (anos iniciais)'],
            [70, null, 'EJA - Ensino Fundamental (anos finais)'],
            [72, null, 'EJA - Ensino Fundamental (multietapas)'],
            [73, null, 'EJA - Ensino Fundamental (FIC integrado)'],
            [22, 16, '3º ano do Ensino Fundamental'],
            [23, 41, '9º ano do Ensino Fundamental'],
            [56, 17, '4º ano do Ensino Fundamental'],
            [18, 16, '5º ano do Ensino Fundamental'],
            [null, 16, '3º ano do Ensino Fundamental'],
        ];
        foreach ($cases as [$classCode, $individualCode, $label]) {
            $this->tenant(function () use ($classCode, $individualCode): void {
                $entry = StudentEnrollment::query()->findOrFail($this->currentEnrollmentId);
                SchoolClassCensus::query()->findOrFail($entry->school_class_id)->update(['inep_stage_code' => $classCode]);
                $entry->update(['inep_stage_code' => $individualCode]);
            });
            $page = $this->get($this->url())->assertOk()->assertSee($label);
            $data = $page->viewData('data');
            $this->assertSame([2027], $data['inProgress']);
            $this->assertSame($label, $data['previewYears'][1]['stage']);
            $this->assertSame(in_array($classCode, [22, 23, 56], true) || $classCode === null ? $individualCode : $classCode, $data['previewYears'][1]['segments'][0]['inep_stage_code']);
        }

        foreach ([[1, 17], [56, 2], [67, null], [71, null], [74, null]] as [$classCode, $individualCode]) {
            $this->tenant(function () use ($classCode, $individualCode): void {
                $entry = StudentEnrollment::query()->findOrFail($this->currentEnrollmentId);
                SchoolClassCensus::query()->findOrFail($entry->school_class_id)->update(['inep_stage_code' => $classCode]);
                $entry->update(['inep_stage_code' => $individualCode]);
            });
            $data = $this->get($this->url())->assertOk()->viewData('data');
            $this->assertSame([], $data['inProgress']);
            $this->assertSame([2026], array_column($data['previewYears'], 'year'));
        }

        foreach ([[22, null], [null, null]] as [$classCode, $individualCode]) {
            $this->tenant(function () use ($classCode, $individualCode): void {
                $entry = StudentEnrollment::query()->findOrFail($this->currentEnrollmentId);
                SchoolClassCensus::query()->findOrFail($entry->school_class_id)->update(['inep_stage_code' => $classCode]);
                $entry->update(['inep_stage_code' => $individualCode]);
            });
            $page = $this->get($this->url())->assertOk()
                ->assertSee('Turma ou matrícula sem código Inep')->assertSee('Cursando (pendente)');
            $this->assertSame([2027], $page->viewData('data')['inProgress']);
            $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid()])->assertSessionHasErrors('observations');
        }
    }

    public function test_h02_turma_sem_registro_censo_usa_codigo_16_da_matricula(): void
    {
        $this->login('school_director');
        $this->tenant(function (): void {
            $entry = StudentEnrollment::query()->findOrFail($this->currentEnrollmentId);
            $class = SchoolClass::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => $entry->school_id, 'school_year_id' => $entry->school_year_id,
                'name' => 'Turma fictícia sem Censo', 'stage' => 'Educação Infantil', 'modality' => 'Regular',
                'shift' => 'Manhã', 'status' => 'active',
            ]);
            $this->assertNull(SchoolClassCensus::query()->find($class->id));
            $entry->update(['school_class_id' => $class->id, 'inep_stage_code' => 16]);
        });
        $page = $this->get($this->url())->assertOk()->assertSee('3º ano do Ensino Fundamental');
        $data = $page->viewData('data');
        $this->assertSame([2027], $data['inProgress']);
        $this->assertSame([], $data['warnings']);
        $this->assertSame(16, $data['previewYears'][1]['segments'][0]['inep_stage_code']);
        $this->assertSame('3º ano do Ensino Fundamental', $data['previewYears'][1]['stage']);
    }

    private function transferCurrent(bool $linked): string
    {
        return $this->tenant(function () use ($linked): string {
            $origin = StudentEnrollment::query()->findOrFail($this->currentEnrollmentId);
            $origin->update(['started_at' => '2027-02-01', 'ended_at' => '2027-06-01', 'status' => 'transferred']);
            StudentFinalResult::query()->create([
                'id' => (string) Str::uuid(), 'school_class_id' => $origin->school_class_id,
                'student_enrollment_id' => $origin->id, 'suggested_result' => 'aprovado',
                'result' => 'aprovado', 'confirmed_by' => $this->auditFixtureUser->id, 'confirmed_at' => now()->subDay(),
            ]);
            ClassYearClosure::query()->findOrFail($origin->school_class_id)->forceFill([
                'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id,
                'close_reason' => 'Fechamento fictício de origem.',
            ])->save();
            $class = SchoolClass::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A2, 'school_year_id' => $origin->school_year_id,
                'name' => 'Destino fictício', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                'shift' => 'Manhã', 'status' => 'active',
            ]);
            SchoolClassCensus::query()->create(['school_class_id' => $class->id, 'inep_stage_code' => 17]);
            $destination = StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $origin->student_id, 'school_id' => self::ESCOLA_A2,
                'school_year_id' => $origin->school_year_id, 'school_class_id' => $class->id,
                'started_at' => '2027-06-01', 'status' => 'active',
            ]);
            if ($linked) {
                DB::connection('tenant')->table('enrollment_transfer_links')->insert([
                    'source_enrollment_id' => $origin->id, 'destination_enrollment_id' => $destination->id,
                    'transfer_date' => '2027-06-01',
                ]);
            }

            return $destination->id;
        });
    }

    public function test_h01_h03_h17_transferencia_ligada_preserva_percurso_e_restringe_escola_anterior(): void
    {
        $this->login('school_director');
        $oldDocument = $this->issue();
        $destination = $this->transferCurrent(true);
        $data = $this->get($this->url())->assertOk()->viewData('data');
        $this->assertSame([$this->currentEnrollmentId], array_column($data['previewYears'][1]['segments'], 'enrollment_id'));
        $this->assertSame('Transferido', $data['previewYears'][1]['situation']);
        $this->assertNull($data['previewYears'][1]['result']);
        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid()])->assertForbidden();
        $this->post($this->url().'/anteriores', $this->prior(2025))->assertForbidden();
        $this->get($this->url().'/documentos/'.$oldDocument['id'])->assertOk();
        $this->get($this->url(self::ESCOLA_A2))->assertForbidden();

        $this->login('school_director', [self::ESCOLA_A2]);
        $url = $this->url(self::ESCOLA_A2);
        $page = $this->get($url)->assertOk()
            ->assertSee('01/02/2027 a 01/06/2027')->assertSee('desde 01/06/2027')
            ->assertDontSee('Matrícula:')->assertDontSee('Início não informado')->assertDontSee('Término não informado')
            ->assertDontSee($this->currentEnrollmentId)->assertDontSee($destination)->assertDontSee($this->closedEnrollmentId);
        $data = $page->viewData('data');
        $this->assertSame([2027], $data['inProgress']);
        $this->assertSame([2026, 2027], array_column($data['previewYears'], 'year'));
        $row = $data['previewYears'][1];
        $this->assertSame([$this->currentEnrollmentId, $destination], array_column($row['segments'], 'enrollment_id'));
        $this->assertSame('2027-06-01', $row['segments'][0]['ended_at']);
        $this->assertSame('2027-06-01', $row['segments'][1]['started_at']);
        $this->assertNull($row['result']);
        $this->assertSame([], $row['grades']);
        $this->assertSame([], $row['segments'][0]['grades']);
        $issued = $this->post($url.'/emitir', ['operation_id' => (string) Str::uuid()])->assertRedirect();
        $this->get($issued->headers->get('Location'))->assertOk()
            ->assertSee('01/02/2027 a 01/06/2027')->assertSee('desde 01/06/2027')
            ->assertDontSee('Matrícula:')->assertDontSee('Início não informado')->assertDontSee('Término não informado')
            ->assertDontSee($this->currentEnrollmentId)->assertDontSee($destination)->assertDontSee($this->closedEnrollmentId);
        $this->get($url.'/documentos/'.$oldDocument['id'])->assertNotFound();
        $this->get(str_replace($this->studentId, (string) Str::uuid(), $url))->assertNotFound();
        $otherStudent = $this->tenant(function (): string {
            $entry = StudentEnrollment::query()->findOrFail($this->closedEnrollmentId);
            $other = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Outro Aluno Fictício']);
            StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $other->id, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $entry->school_year_id, 'school_class_id' => $entry->school_class_id, 'status' => 'completed',
            ]);

            return $other->id;
        });
        $this->get(str_replace($this->studentId, $otherStudent, $url))->assertNotFound();
        $this->post(str_replace($this->studentId, $otherStudent, $url).'/emitir', ['operation_id' => (string) Str::uuid()])->assertNotFound();
        $this->get($this->url())->assertForbidden();
        $this->assertSame(2, $this->tenant(fn (): int => IssuedDocument::query()->where('kind', 'school_transcript')->count()));
        $this->tenant(function () use ($destination): void {
            $entry = StudentEnrollment::query()->findOrFail($destination);
            $origin = StudentEnrollment::query()->findOrFail($this->currentEnrollmentId);
            $component = CurricularComponent::query()->where('code', 'matematica')->sole();
            $originClosure = ClassYearClosure::query()->findOrFail($origin->school_class_id);
            $originClosure->forceFill(['closed_at' => null, 'closed_by' => null, 'close_reason' => null])->save();
            $periods = AcademicPeriod::query()->where('school_year_id', $entry->school_year_id)->orderBy('number')->get();
            foreach ([$origin, $entry] as $index => $segment) {
                GradeEntry::query()->create([
                    'id' => Str::uuid()->toString(), 'school_class_id' => $segment->school_class_id,
                    'student_enrollment_id' => $segment->id, 'academic_period_id' => $periods[$index + 1]->id,
                    'curricular_component_id' => $component->id, 'grade' => '7.0',
                    'recorded_by' => $this->auditFixtureUser->id, 'updated_by' => $this->auditFixtureUser->id,
                ]);
            }
            foreach ([[$origin, '2027-05-31', 'present'], [$origin, '2027-06-01', 'absent'],
                [$entry, '2027-06-01', 'present'], [$entry, '2027-06-02', 'justified'],
                [$origin, '2027-06-03', 'absent'], [$entry, '2027-05-30', 'absent']] as [$segment, $date, $status]) {
                $session = AttendanceSession::query()->create([
                    'id' => Str::uuid()->toString(), 'school_class_id' => $segment->school_class_id,
                    'attendance_date' => $date, 'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id,
                ]);
                AttendanceMark::query()->create([
                    'id' => Str::uuid()->toString(), 'attendance_session_id' => $session->id,
                    'student_id' => $segment->student_id, 'status' => $status,
                ]);
            }
            StudentFinalResult::query()->where('student_enrollment_id', $origin->id)->update(['assessment_needs_review' => false]);
            $originClosure->forceFill(['closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício de origem.'])->save();
            foreach ($periods as $period) {
                $period->forceFill(['closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício do período.'])->save();
            }
            StudentFinalResult::query()->create([
                'id' => (string) Str::uuid(), 'school_class_id' => $entry->school_class_id,
                'student_enrollment_id' => $entry->id, 'suggested_result' => 'retido',
                'result' => 'retido', 'confirmed_by' => $this->auditFixtureUser->id, 'confirmed_at' => now(),
            ]);
            ClassYearClosure::query()->findOrFail($entry->school_class_id)->forceFill([
                'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício do destino.',
            ])->save();
        });
        $data = $this->get($url)->assertOk()->viewData('data');
        $this->assertSame([2026, 2027], array_column($data['years'], 'year'));
        $this->assertSame('retido', $data['years'][1]['result']);
        $this->assertSame([$this->currentEnrollmentId, $destination], array_column($data['years'][1]['segments'], 'enrollment_id'));
        $this->assertArrayHasKey('assessment_policy_id', $data['years'][1]);
        $this->assertArrayHasKey('assessment_input_hash', $data['years'][1]);
        // #388: nenhuma das duas marcas da fronteira comprovada conta.
        $this->assertNull($data['years'][1]['frequency']);
        $this->assertSame(2, $data['years'][1]['frequency_source']['recorded_days']);
        $this->assertEquals(200, $data['years'][1]['workload_hours']);
        $this->assertSame(1, $data['years'][1]['frequency_source']['present_days']);
        $this->assertSame('chamada_diaria', $data['years'][1]['frequency_source']['source']);
        $warning = 'Frequência diária pendente na data 01/06/2027: dupla chamada na transferência. A escola precisa corrigir a chamada.';
        $this->assertSame('Pendente', $data['years'][1]['situation']);
        $this->assertSame([$warning], $data['warnings'][2027]);
        $this->get($url)->assertOk()->assertSee($warning);
        $this->post($url.'/emitir', ['operation_id' => (string) Str::uuid()])
            ->assertSessionHasErrors(['observations' => 'Resolva as pendências do percurso por ano antes de emitir o histórico definitivo. '.$warning]);
        $this->tenant(function () use ($destination): void {
            $origin = StudentEnrollment::query()->findOrFail($this->currentEnrollmentId);
            $entry = StudentEnrollment::query()->findOrFail($destination);
            $sources = app(TranscriptAcademicSources::class);

            // Se apenas a origem lançou no dia de transferência, sua marca permanece.
            $origin->ended_at = '2027-06-01';
            $entry->started_at = '2027-06-02';
            $frequency = $sources->frequency(collect([$origin, $entry]));
            $this->assertSame(3, $frequency['recorded_days']);
            $this->assertSame(1, $frequency['present_days']);
            $this->assertSame(33.3, $frequency['frequency']);

            // Uma janela inteira sem marca não pode gerar percentual anual parcial.
            $entry->started_at = '2027-07-01';
            $frequency = $sources->frequency(collect([$origin, $entry]));
            $this->assertSame(2, $frequency['recorded_days']);
            $this->assertNull($frequency['frequency']);
            $this->assertNotEmpty($frequency['warnings']);
        });
    }

    public function test_h03_h12_vinculos_sem_ligacao_e_ano_manual_sobreposto_bloqueiam_emissao(): void
    {
        $this->login('school_director');
        $this->post($this->url().'/anteriores', $this->prior(2027))->assertRedirect();
        $this->get($this->url())->assertOk()->assertSee('Ano anterior digitado coincide com vínculo da rede');
        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid()])->assertSessionHasErrors('observations');
        $this->transferCurrent(false);
        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid()])->assertSessionHasErrors('observations');

        $this->login('municipal_manager', []);
        $this->get($this->url())->assertOk()->assertSee('Vínculos sem ligação de transferência comprovada');
        $this->assertSame(0, $this->tenant(fn (): int => IssuedDocument::query()->where('kind', 'school_transcript')->count()));
    }

    public function test_h04_saida_nao_reutiliza_resultado_de_aprovacao(): void
    {
        $this->login('school_director');
        foreach (['abandoned' => 'Abandono', 'left_network' => 'Transferido para fora da rede'] as $status => $label) {
            $this->tenant(fn () => StudentEnrollment::query()->findOrFail($this->closedEnrollmentId)->update([
                'status' => $status, 'ended_at' => '2026-12-16',
            ]));
            $data = $this->get($this->url())->assertOk()->viewData('data');
            $this->assertSame($label, $data['years'][0]['situation']);
            $this->assertNull($data['years'][0]['result']);
            $this->assertSame([], $data['years'][0]['grades']);
            $this->get($this->url())->assertOk()->assertSee('até 16/12/2026')->assertDontSee('Início não informado');
        }
    }

    public function test_h06_revisao_e_hash_divergente_impedem_definitivo(): void
    {
        $this->login('school_director');
        foreach ([['assessment_needs_review' => true], ['assessment_needs_review' => false, 'assessment_input_hash' => str_repeat('a', 64)]] as $values) {
            $this->tenant(function () use ($values): void {
                $result = StudentFinalResult::query()->where('student_enrollment_id', $this->closedEnrollmentId)->sole();
                $closure = ClassYearClosure::query()->findOrFail($result->school_class_id);
                $closure->forceFill(['closed_at' => null, 'closed_by' => null, 'close_reason' => null])->save();
                $result->forceFill($values)->save();
                $closure->forceFill([
                    'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício.',
                ])->save();
            });
            $this->get($this->url())->assertOk()->assertSee('Resultado anual sem fechamento confirmado ou a revisar');
            $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid()])->assertSessionHasErrors('observations');
        }
        $this->assertSame(0, $this->tenant(fn (): int => IssuedDocument::query()->where('kind', 'school_transcript')->count()));
    }

    public function test_h17_secretaria_prepara_mas_nao_emite_e_via_legada_permanece(): void
    {
        $this->login('school_secretary');
        $this->post($this->url().'/anteriores', $this->prior(2025))->assertRedirect();
        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid()])->assertForbidden();

        $issued = $this->tenant(function (): array {
            $snapshot = [
                'header' => [
                    'municipality' => 'Município Fictício', 'issuer_school' => 'Unidade A', 'issuer_inep' => null,
                    'student' => 'Estudante Fictício Legado', 'birth_date' => null, 'birthplace' => null,
                    'birth_state' => null, 'ra' => null, 'student_inep' => null,
                ],
                'years' => [[
                    'year' => 2025, 'stage' => '2º Ano', 'school' => 'Escola Legada Fictícia',
                    'city' => 'Cidade Fictícia', 'state' => 'SP', 'result' => 'Aprovado',
                    'frequency' => 95.0, 'grades' => ['Matemática' => '8,0'], 'source' => 'anterior',
                ]],
                'in_progress' => [2027], 'observations' => '',
            ];

            return IssuedDocument::query()->create([
                'id' => (string) Str::uuid(), 'kind' => 'school_transcript',
                'student_id' => $this->studentId, 'school_id' => self::ESCOLA_A1, 'enrollment_id' => $this->currentEnrollmentId,
                'verification_code' => 'ABCDEF2345', 'issued_by' => $this->auditFixtureUser->id, 'issued_at' => now(),
                'snapshot_student_name' => 'Estudante Fictício Legado', 'snapshot_school_name' => 'Unidade A',
                'snapshot_municipality_name' => 'Município Fictício', 'snapshot_school_year' => 2027,
                'snapshot_stage' => 'Ensino Fundamental', 'transcript_snapshot' => $snapshot,
                'transcript_sha256' => TranscriptFingerprint::fromSnapshot($snapshot),
            ])->toArray();
        });
        $this->get($this->url().'/documentos/'.$issued['id'])->assertOk()
            ->assertSee('Histórico escolar - Ensino Fundamental')->assertSee('Escola Legada Fictícia')
            ->assertSee('Ano em curso:')->assertSee('Matemática: 8,0')->assertDontSee('Matrícula:');
        $this->assertSame($issued['transcript_sha256'], $this->tenant(fn (): string => IssuedDocument::query()->findOrFail($issued['id'])->transcript_sha256));
        $this->login('school_director');
        $this->confirmPrior($this->tenant(fn (): string => StudentPriorSchoolYear::query()->sole()->id));
        $this->post($this->url().'/documentos/'.$issued['id'].'/retificar', [
            'operation_id' => (string) Str::uuid(), 'reason' => 'Conferência fictícia da via legada.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, $this->tenant(fn (): int => IssuedDocument::query()->where('previous_transcript_id', $issued['id'])->sole()->versionNumber()));
        $this->get($this->url().'/documentos/'.$issued['id'])->assertOk()->assertSee('Substituído pela versão 2')
            ->assertSee('Escola Legada Fictícia')->assertSee('Matemática: 8,0');
    }

    private function nextTransfer(string $originId, string $schoolId, string $date): string
    {
        return $this->tenant(function () use ($originId, $schoolId, $date): string {
            $origin = StudentEnrollment::query()->findOrFail($originId);
            $origin->update(['status' => 'transferred', 'ended_at' => $date]);
            $class = SchoolClass::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => $schoolId, 'school_year_id' => $origin->school_year_id,
                'name' => 'Retorno fictício '.$date, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                'shift' => 'Manhã', 'status' => 'active',
            ]);
            SchoolClassCensus::query()->create(['school_class_id' => $class->id, 'inep_stage_code' => 17]);
            $destination = StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $origin->student_id, 'school_id' => $schoolId,
                'school_year_id' => $origin->school_year_id, 'school_class_id' => $class->id,
                'started_at' => $date, 'status' => 'active',
            ]);
            DB::connection('tenant')->table('enrollment_transfer_links')->insert([
                'source_enrollment_id' => $origin->id, 'destination_enrollment_id' => $destination->id,
                'transfer_date' => $date,
            ]);

            return $destination->id;
        });
    }

    public function test_h03_retorno_e_nova_transferencia_preservam_ordem_sem_expor_outros_segmentos(): void
    {
        $second = $this->transferCurrent(true);
        $third = $this->nextTransfer($second, self::ESCOLA_A1, '2027-07-01');
        $this->login('school_director');
        $data = $this->get($this->url())->assertOk()->viewData('data');
        $this->assertSame([$this->currentEnrollmentId, $second, $third], array_column($data['previewYears'][1]['segments'], 'enrollment_id'));
        $this->assertSame('Cursando', $data['previewYears'][1]['situation']);
        $fourth = $this->nextTransfer($third, self::ESCOLA_A2, '2027-08-01');
        $page = $this->get($this->url())->assertOk()->assertDontSee($second)->assertDontSee($fourth);
        $data = $page->viewData('data');
        $this->assertSame([$this->currentEnrollmentId, $third], array_column($data['previewYears'][1]['segments'], 'enrollment_id'));
        $this->assertSame([], $data['warnings']);
        $this->assertNull($data['previewYears'][1]['result']);
        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid()])->assertForbidden();

        $this->login('school_director', [self::ESCOLA_A2]);
        $data = $this->get($this->url(self::ESCOLA_A2))->assertOk()->viewData('data');
        $this->assertSame([$this->currentEnrollmentId, $second, $third, $fourth], array_column($data['previewYears'][1]['segments'], 'enrollment_id'));
        $this->assertSame([2027], $data['inProgress']);
        $this->assertSame([], $data['warnings']);
    }

    public function test_h06_politica_divergente_bloqueia_emissao_mesmo_sem_marcacao_de_revisao(): void
    {
        $this->login('school_director');
        $this->tenant(function (): void {
            $entry = StudentEnrollment::query()->findOrFail($this->closedEnrollmentId);
            AssessmentPolicy::query()->create([
                ...AssessmentCalculation::compatible('early'),
                'id' => (string) Str::uuid(), 'school_year_id' => $entry->school_year_id,
                'stage_group' => 'early', 'version' => 1, 'compatible' => false,
                'created_by' => $this->auditFixtureUser->id, 'created_at' => now(),
            ]);
        });
        $this->get($this->url())->assertOk()->assertSee('Resultado anual sem fechamento confirmado ou a revisar');
        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid()])->assertSessionHasErrors('observations');
    }

    public function test_h11_h13_h18_origem_revisoes_concorrencia_e_conferencia(): void
    {
        $this->login('school_secretary');
        $payload = $this->prior(2025, [
            'source_type' => 'historico', 'source_reference' => 'Referência fictícia 42',
            'original_scale' => 'Conceitos A a D', 'workload_hours' => '800,50',
        ]);
        $this->post($this->url().'/anteriores', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $id = $this->tenant(fn (): string => StudentPriorSchoolYear::query()->sole()->id);
        $page = $this->get($this->url())->assertOk()->assertSee('Ano anterior sem conferência expressa da direção')
            ->assertSee('Histórico de revisões')->assertSee('Referência fictícia 42')->assertSee('Conceitos A a D');
        $this->assertSame([2025, 2026, 2027], array_column($page->viewData('data')['previewYears'], 'year'));
        $this->post($this->url().'/anteriores/'.$id.'/confirmar', [
            'expected_revision' => 1, 'confirmation' => 1, 'reason' => 'Conferência fictícia.',
        ])->assertForbidden();
        $this->login('school_director');
        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid()])->assertSessionHasErrors('observations');
        $this->post($this->url().'/anteriores', $payload + ['record' => $id, 'expected_revision' => 1])
            ->assertSessionHasErrors('revision_reason');
        $this->post($this->url().'/anteriores', array_replace($payload, [
            'record' => $id, 'expected_revision' => 1, 'revision_reason' => 'Correção fictícia do documento.',
            'source_type' => null, 'source_reference' => null, 'original_scale' => null,
            'workload_hours' => null, 'frequency' => null, 'grades' => [],
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $this->login('school_secretary');
        $this->post($this->url().'/anteriores', $payload + [
            'record' => $id, 'expected_revision' => 1, 'revision_reason' => 'Edição concorrente fictícia.',
        ])->assertSessionHasErrors('expected_revision');
        $this->tenant(function () use ($id): void {
            $current = StudentPriorSchoolYear::query()->findOrFail($id);
            $this->assertSame(2, $current->revision_number);
            $revisions = $current->revisions;
            $this->assertCount(2, $revisions);
            $this->assertSame(1, $revisions[0]->previous_revision_number);
            $this->assertSame('A', $revisions[1]->content['component_grades']['Matemática']);
            $this->assertSame('Referência fictícia 42', $revisions[1]->content['source_reference']);
            $this->assertEquals(800.5, $revisions[1]->content['workload_hours']);
            $this->assertNull($revisions[0]->content['workload_hours']);
            $this->assertNull($revisions[0]->content['attendance_percent']);
            $this->assertNull($revisions[0]->content['source_archive_id']);
            $this->assertNull($current->confirmed_at);
        });
        $this->login('school_director');
        $this->travel(20)->minutes();
        $this->post($this->url().'/anteriores/'.$id.'/confirmar', [
            'expected_revision' => 2, 'confirmation' => 1, 'reason' => 'Conferência fictícia.',
        ])->assertRedirect(route('two-factor.challenge'));
        $this->login('school_director');
        $this->post($this->url().'/anteriores/'.$id.'/confirmar', [
            'expected_revision' => 2, 'reason' => 'Conferência fictícia.',
        ])->assertSessionHasErrors('confirmation');
        $this->confirmPrior($id, 2);
        $this->get($this->url())->assertOk()->assertSee('Conferido pela direção')
            ->assertSee('Confirmação expressa sem documento de origem identificado');
        $this->tenant(function () use ($id): void {
            $current = StudentPriorSchoolYear::query()->findOrFail($id);
            $this->assertSame(3, $current->revision_number);
            $this->assertNotNull($current->confirmed_at);
            $this->assertSame(2, $current->revisions->first()->previous_revision_number);
            $created = AuditLog::query()->where('action', 'school_transcript.prior.created')->sole();
            $updated = AuditLog::query()->where('action', 'school_transcript.prior.updated')->sole();
            $audit = AuditLog::query()->where('action', 'school_transcript.prior.confirmed')->sole();
            $this->assertNull($created->before);
            foreach ([
                [$created->after, 1, true, false],
                [$updated->before, 1, true, false],
                [$updated->after, 2, false, false],
                [$audit->before, 2, false, false],
                [$audit->after, 3, false, true],
            ] as [$metadata, $revision, $source, $confirmed]) {
                $this->assertSame($revision, $metadata['revision_number']);
                $this->assertSame($source, $metadata['source_identified']);
                $this->assertSame($confirmed, $metadata['confirmed']);
                foreach (['component_grades', 'source_reference', 'source_type', 'original_scale', 'workload_hours', 'attendance_percent', 'result', 'school_stage', 'revision_reason', 'reason'] as $field) {
                    $this->assertArrayNotHasKey($field, $metadata);
                }
            }
            $this->assertStringNotContainsString('Conferência expressa fictícia', json_encode([$audit->before, $audit->after]));
            $this->assertStringNotContainsString('Referência fictícia 42', json_encode([$created->after, $updated->before, $updated->after]));
        });
        $issued = $this->issue();
        $row = $issued['transcript_snapshot']['years'][0];
        $this->assertNull($row['frequency']);
        $this->assertNull($row['workload_hours']);
        $this->assertSame([], $row['grades']);
        $this->assertSame(3, $row['revision_number']);
        $this->assertNull($row['source_archive_id']);
    }

    public function test_h11_upgrade_preserva_ano_legado_sem_inventar_documento(): void
    {
        $this->tenant(function (): void {
            $db = DB::connection('tenant');
            $db->beginTransaction();
            try {
                $migration = require database_path('migrations/tenant/2026_11_30_000071_create_prior_school_year_revisions.php');
                $migration->down();
                $id = (string) Str::uuid();
                $db->table('student_prior_school_years')->insert([
                    'id' => $id, 'student_id' => $this->studentId, 'school_year' => 2025,
                    'school_stage' => '2º ano', 'school_name' => 'Escola Legada Fictícia',
                    'city' => 'Cidade Fictícia', 'state' => 'SP', 'result' => 'Aprovado',
                    'component_grades' => json_encode(['Matemática' => 'B']),
                    'recorded_by' => $this->auditFixtureUser->id, 'updated_by' => $this->auditFixtureUser->id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $migration->up();
                $db->statement('SET CONSTRAINTS ALL IMMEDIATE');
                $record = StudentPriorSchoolYear::query()->findOrFail($id);
                $this->assertSame(1, $record->revision_number);
                $revision = $record->revisions()->sole();
                $this->assertSame('B', $revision->content['component_grades']['Matemática']);
                $this->assertNull($revision->previous_revision_number);
                $this->assertSame('unverified', $revision->content['verification_state']);
                foreach (['source_type', 'source_reference', 'source_archive_id', 'original_scale', 'workload_hours', 'attendance_percent', 'confirmed_at'] as $field) {
                    $this->assertNull($revision->content[$field]);
                }
                $this->assertSame($this->auditFixtureUser->id, $revision->author_id);
            } finally {
                $db->rollBack();
            }
        });
    }

    public function test_h10_matriz_versionada_mantem_via_anterior_e_bloqueia_mutacao_sql(): void
    {
        $this->login('school_director');
        $issued = $this->issue();
        $row = $issued['transcript_snapshot']['years'][0];
        $this->assertEquals(200, $row['workload_hours']);
        $this->assertSame(1, $row['segments'][0]['matrix']['version']);
        $this->assertSame(10, $row['assessment_policy']['maximum']);
        $this->tenant(function (): void {
            $entry = StudentEnrollment::query()->findOrFail($this->closedEnrollmentId);
            $component = CurricularComponent::query()->where('code', 'matematica')->sole();
            $this->matrix($entry->school_year_id, 16, $component, 240, 2);
            foreach (['UPDATE curriculum_matrices SET version = version', 'DELETE FROM curriculum_matrices'] as $sql) {
                try {
                    DB::connection('tenant')->statement($sql);
                    $this->fail('Matriz imutável sofreu alteração.');
                } catch (QueryException $exception) {
                    $this->assertSame('23514', $exception->getCode());
                }
            }
        });
        $this->get($this->url())->assertOk()->assertSee('240,00 h');
        $this->get($this->url().'/documentos/'.$issued['id'])->assertOk()
            ->assertSee('200,00 h')->assertDontSee('240,00 h');
        $this->assertSame($issued['transcript_sha256'], $this->tenant(fn (): string => IssuedDocument::query()->findOrFail($issued['id'])->transcript_sha256));
    }

    public function test_h10_matriz_ausente_bloqueia_definitivo_sem_inventar_carga(): void
    {
        $this->login('school_director');
        $this->tenant(function (): void {
            $entry = StudentEnrollment::query()->findOrFail($this->closedEnrollmentId);
            SchoolClassCensus::query()->findOrFail($entry->school_class_id)->update(['inep_stage_code' => 15]);
        });
        $page = $this->get($this->url())->assertOk()->assertSee('Matriz curricular anual não informada');
        $row = $page->viewData('data')['previewYears'][0];
        $this->assertNull($row['workload_hours']);
        $this->assertSame('8,0', $row['grades']['Matemática']);
        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid()])->assertSessionHasErrors('observations');
    }

    public function test_h10_configuracao_matriz_somente_gestao_municipal_com_segundo_fator_recente(): void
    {
        [$yearId, $componentId] = $this->tenant(function (): array {
            $entry = StudentEnrollment::query()->findOrFail($this->closedEnrollmentId);

            return [$entry->school_year_id, CurricularComponent::query()->where('code', 'matematica')->sole()->id];
        });
        $url = '/m/municipio-a/avaliacoes/anos/'.$yearId.'/matriz-curricular';
        $input = ['code' => '16', 'expected_version' => '1', 'hours' => [$componentId => '250,5'], 'reason' => 'Mudança fictícia de carga.'];
        $this->login('school_director');
        $this->get($url)->assertForbidden();
        $this->post($url, $input)->assertForbidden();
        $this->login('municipal_manager', []);
        $this->get($url.'?etapa=16')->assertOk()->assertSee('Versão vigente: 1.')->assertSee('Registrar versão')
            ->assertSee('confirme o segundo fator de autenticação')->assertDontSee('Registrar versão (2FA recente)');
        $this->post($url, $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $input)->assertSessionHasErrors('expected_version');
        $this->travel(20)->minutes();
        $this->post($url, array_replace($input, ['expected_version' => '2']))->assertRedirect(route('two-factor.challenge'));
        $this->assertSame(2, $this->tenant(fn (): int => CurriculumMatrix::query()->where('school_year_id', $yearId)->count()));
    }

    private function reopenAcademicFixture(StudentEnrollment $entry): void
    {
        ClassYearClosure::query()->findOrFail($entry->school_class_id)
            ->forceFill(['closed_at' => null, 'closed_by' => null, 'close_reason' => null])->save();
    }

    private function confirmAcademicFixture(StudentEnrollment $entry): void
    {
        $record = app(YearEndResults::class)->forClass($entry->schoolClass)['records']->firstWhere('enrollment.id', $entry->id);
        StudentFinalResult::query()->where('student_enrollment_id', $entry->id)->update([
            'assessment_policy_id' => $record['policy_id'], 'assessment_input_hash' => $record['input_hash'],
            'assessment_needs_review' => false, 'confirmed_at' => now(),
        ]);
        ClassYearClosure::query()->findOrFail($entry->school_class_id)->forceFill([
            'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício reconfirmado.',
        ])->save();
    }

    private function policy(StudentEnrollment $entry, array $values): AssessmentPolicy
    {
        return AssessmentPolicy::query()->create([
            ...AssessmentCalculation::compatible('early'),
            'id' => Str::uuid()->toString(), 'school_year_id' => $entry->school_year_id,
            'stage_group' => 'early', 'version' => 1, 'compatible' => false,
            'created_by' => $this->auditFixtureUser->id, 'created_at' => now(), ...$values,
        ]);
    }

    public function test_h05_escala_100_zero_nulo_recuperacao_usa_resultado_anual_sem_recalcular(): void
    {
        $this->login('school_director');
        $this->tenant(function (): void {
            $entry = StudentEnrollment::query()->findOrFail($this->closedEnrollmentId);
            $this->reopenAcademicFixture($entry);
            $policy = $this->policy($entry, ['maximum' => 100, 'minimum' => 60, 'decimals' => 0, 'rounding' => 'none', 'final_recovery' => true]);
            $periods = AcademicPeriod::query()->where('school_year_id', $entry->school_year_id)->orderBy('number')->get();
            $grades = GradeEntry::query()->where('student_enrollment_id', $entry->id)->get()->keyBy('academic_period_id');
            $grades[$periods[0]->id]->update(['grade' => 0]);
            $grades[$periods[1]->id]->update(['grade' => 80]);
            AssessmentAttempt::query()->create([
                'id' => Str::uuid()->toString(), 'school_class_id' => $entry->school_class_id,
                'student_enrollment_id' => $entry->id, 'academic_period_id' => $periods->last()->id,
                'curricular_component_id' => $grades[$periods[0]->id]->curricular_component_id,
                'assessment_policy_id' => $policy->id, 'stage_group' => 'early', 'kind' => 'final',
                'target_key' => 'final', 'revision' => 1, 'assessment_date' => $periods->last()->ends_on,
                'grade' => 60, 'recorded_by' => $this->auditFixtureUser->id, 'created_at' => now(),
            ]);
            $this->confirmAcademicFixture($entry);
        });
        $row = $this->issue()['transcript_snapshot']['years'][0];
        $component = $row['segments'][0]['components'][0];
        $this->assertSame(100, $row['assessment_policy']['maximum']);
        $this->assertSame('60', $component['grade']);
        $this->assertEquals(40, $component['annual_original']);
        $this->assertEquals(60, $component['annual_recovery']);
        $this->assertEquals(0, $component['periods'][1]['original']);
        $this->assertNull($component['periods'][3]['original']);
        $this->assertNotNull($row['assessment_input_hash']);
    }

    public function test_h07_avaliacao_descritiva_sem_parecer_no_snapshot_e_conceito_externo_sem_conversao(): void
    {
        $this->login('school_director');
        $this->tenant(function (): void {
            $entry = StudentEnrollment::query()->findOrFail($this->closedEnrollmentId);
            $this->reopenAcademicFixture($entry);
            $policy = $this->policy($entry, ['form' => 'opinion']);
            $period = AcademicPeriod::query()->where('school_year_id', $entry->school_year_id)->orderBy('number')->firstOrFail();
            DescriptiveAssessment::query()->create([
                'id' => Str::uuid()->toString(), 'student_enrollment_id' => $entry->id,
                'school_class_id' => $entry->school_class_id, 'academic_period_id' => $period->id,
                'assessment_policy_id' => $policy->id, 'revision' => 1, 'opinion' => 'PARECER FICTÍCIO RESERVADO',
                'author_id' => $this->auditFixtureUser->id, 'created_at' => now(),
            ]);
            $this->confirmAcademicFixture($entry);
        });
        $issued = $this->issue();
        $this->assertTrue($issued['transcript_snapshot']['years'][0]['segments'][0]['descriptive']);
        $this->assertStringNotContainsString('PARECER FICTÍCIO RESERVADO', json_encode($issued['transcript_snapshot']));
        $this->get($this->url().'/documentos/'.$issued['id'])->assertOk()
            ->assertSee('Avaliação descritiva')->assertDontSee('PARECER FICTÍCIO RESERVADO');
        $this->tenant(function (): void {
            $entry = StudentEnrollment::query()->findOrFail($this->closedEnrollmentId);
            $this->reopenAcademicFixture($entry);
            $policy = $this->policy($entry, ['form' => 'concept', 'concepts' => ['A', 'B'], 'version' => 2]);
            $period = AcademicPeriod::query()->where('school_year_id', $entry->school_year_id)->orderBy('number')->firstOrFail();
            $source = ExternalAssessment::query()->create([
                'id' => Str::uuid()->toString(), 'student_enrollment_id' => $entry->id,
                'school_class_id' => $entry->school_class_id, 'academic_period_id' => $period->id,
                'curricular_component_id' => CurricularComponent::query()->where('code', 'matematica')->sole()->id,
                'source_school' => 'Rede Fictícia', 'source_document' => 'Documento fictício',
                'source_grade' => 'B', 'source_scale' => 'A a D', 'recorded_by' => $this->auditFixtureUser->id, 'created_at' => now(),
            ]);
            $source->equivalences()->create([
                'id' => Str::uuid()->toString(), 'assessment_policy_id' => $policy->id, 'revision' => 1,
                'equivalent_grade' => 'B', 'reason' => 'Equivalência fictícia conferida.',
                'decided_by' => $this->auditFixtureUser->id, 'created_at' => now(),
            ]);
            $this->confirmAcademicFixture($entry);
        });
        $page = $this->get($this->url())->assertOk()->assertSee('Conceitos internos anuais sem fonte')
            ->assertSee('escala original A a D')->assertSee('Equivalência: B');
        $external = $page->viewData('data')['previewYears'][0]['segments'][0]['external_assessments'][0];
        $this->assertSame('B', $external['grade']);
        $this->assertSame('B', $external['equivalence']);
        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid()])->assertSessionHasErrors('observations');
    }

    public function test_h08_h21_nota_externa_e_referencia_da_publicacao_vigente(): void
    {
        $this->login('school_director');
        $externalId = $this->tenant(function (): string {
            $entry = StudentEnrollment::query()->findOrFail($this->closedEnrollmentId);
            $period = AcademicPeriod::query()->where('school_year_id', $entry->school_year_id)->orderBy('number')->firstOrFail();
            $source = ExternalAssessment::query()->create([
                'id' => Str::uuid()->toString(), 'student_enrollment_id' => $entry->id,
                'school_class_id' => $entry->school_class_id, 'academic_period_id' => $period->id,
                'curricular_component_id' => CurricularComponent::query()->where('code', 'matematica')->sole()->id,
                'source_school' => 'Rede Fictícia', 'source_document' => 'Histórico fictício nº 2',
                'source_grade' => '16', 'source_scale' => '0 a 20', 'recorded_by' => $this->auditFixtureUser->id, 'created_at' => now(),
            ]);
            foreach ([1, 2] as $version) {
                $publication = ReportCardPublication::query()->create([
                    'id' => Str::uuid()->toString(), 'school_class_id' => $entry->school_class_id,
                    'academic_period_id' => $period->id, 'version' => $version,
                    'published_by' => $this->auditFixtureUser->id, 'published_at' => now(),
                    'reason' => $version === 1 ? null : 'Correção fictícia publicada.',
                ]);
                $publication->snapshots()->create([
                    'id' => Str::uuid()->toString(), 'student_enrollment_id' => $entry->id,
                    'content' => ['marker' => 'CONTEÚDO DE BOLETIM NÃO COPIADO'],
                ]);
                $publication->forceFill(['sealed_at' => now()])->save();
            }

            return $source->id;
        });
        $this->get($this->url())->assertOk()->assertSee('Equivalência de avaliação externa pendente')->assertSee('escala original 0 a 20');
        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid()])->assertSessionHasErrors('observations');
        $this->tenant(function () use ($externalId): void {
            ExternalAssessment::query()->findOrFail($externalId)->equivalences()->create([
                'id' => Str::uuid()->toString(), 'revision' => 1, 'equivalent_grade' => '8',
                'reason' => 'Equivalência fictícia conferida.', 'decided_by' => $this->auditFixtureUser->id, 'created_at' => now(),
            ]);
        });
        $issued = $this->issue();
        $segment = $issued['transcript_snapshot']['years'][0]['segments'][0];
        $this->assertSame('16', $segment['external_assessments'][0]['grade']);
        $this->assertSame('0 a 20', $segment['external_assessments'][0]['scale']);
        $this->assertSame('8', $segment['external_assessments'][0]['equivalence']);
        $this->assertSame([2], array_column($segment['report_card_publications'], 'version'));
        $this->assertStringNotContainsString('CONTEÚDO DE BOLETIM NÃO COPIADO', json_encode($issued['transcript_snapshot']));
        $this->assertSame('8,0', $segment['grades']['Matemática']);
    }

    public function test_h09_operacao_offline_pendente_nao_conta_como_marca(): void
    {
        $this->login('school_director');
        $this->tenant(function (): void {
            $entry = StudentEnrollment::query()->findOrFail($this->closedEnrollmentId);
            AttendanceOperation::query()->create([
                'operation_id' => Str::uuid()->toString(), 'school_class_id' => $entry->school_class_id,
                'attendance_date' => '2026-10-04', 'user_id' => $this->auditFixtureUser->id,
                'status' => 'review', 'known_version' => 0, 'declared_at' => now(), 'received_at' => now(),
                'result_code' => 'conflict', 'http_status' => 409,
                'review_marks' => [$entry->student_id => ['status' => 'absent']],
            ]);
        });
        $row = $this->issue()['transcript_snapshot']['years'][0];
        $this->assertSame(3, $row['frequency_source']['recorded_days']);
        $this->assertSame(66.7, $row['frequency']);
    }

    public function test_h10_chamada_diaria_em_anos_finais_e_eja_sem_somar_faltas_por_componente(): void
    {
        $this->login('school_director');
        foreach ([19, 69, 70, 72, 73] as $code) {
            $this->tenant(function () use ($code): void {
                $entry = StudentEnrollment::query()->findOrFail($this->closedEnrollmentId);
                $this->reopenAcademicFixture($entry);
                SchoolClassCensus::query()->findOrFail($entry->school_class_id)->update(['inep_stage_code' => $code]);
                $component = CurricularComponent::query()->where('code', 'matematica')->sole();
                $this->matrix($entry->school_year_id, $code, $component, 200);
                GradeEntry::query()->where('student_enrollment_id', $entry->id)->update(['absences' => 99]);
                $this->confirmAcademicFixture($entry);
            });
            $row = $this->get($this->url())->assertOk()->viewData('data')['years'][0];
            $this->assertSame(66.7, $row['frequency']);
            $this->assertSame('chamada_diaria', $row['frequency_source']['source']);
            $this->assertSame(3, $row['frequency_source']['recorded_days']);
            $this->assertSame(2, $row['frequency_source']['present_days']);
        }
    }

    public function test_a17_a20_historico_complemento_pendente_nao_bloqueia_e_via_antiga_permanece(): void
    {
        $this->login('school_director');
        $old = $this->issue();
        $this->assertArrayNotHasKey('component_frequency', $old['transcript_snapshot']['years'][0]);
        $componentId = $this->tenant(function (): string {
            $entry = StudentEnrollment::query()->findOrFail($this->closedEnrollmentId);
            $this->reopenAcademicFixture($entry);
            SchoolClassCensus::query()->findOrFail($entry->school_class_id)->update(['inep_stage_code' => 19]);
            $component = CurricularComponent::query()->where('code', 'matematica')->sole();
            $this->matrix($entry->school_year_id, 19, $component, 200);
            $this->confirmAcademicFixture($entry);

            return $component->id;
        });
        $preview = $this->get($this->url())->assertOk()->assertSee('Frequência complementar por componente')->assertSee('Não informado')->viewData('data');
        $this->assertSame([], $preview['warnings']);
        $this->assertSame(66.7, $preview['years'][0]['frequency']);
        $this->assertSame('pending', $preview['years'][0]['component_frequency'][$componentId]['state']);
        $payload = ['operation_id' => Str::uuid()->toString(), 'reason' => 'Retificação fictícia com frequência complementar.'];
        $url = $this->url().'/documentos/'.$old['id'].'/retificar';
        $response = $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $payload)->assertRedirect($response->headers->get('Location'));
        $this->get($response->headers->get('Location'))->assertOk()->assertSee('frequência complementar por componente')->assertSee('Não informado');
        $this->get($this->url().'/documentos/'.$old['id'])->assertOk()->assertDontSee('FC: frequência complementar');
        $this->tenant(function () use ($old, $componentId): void {
            $previous = IssuedDocument::query()->findOrFail($old['id']);
            $this->assertEquals($old['transcript_snapshot'], $previous->transcript_snapshot);
            $this->assertSame($old['transcript_sha256'], $previous->transcript_sha256);
            $current = $previous->successor()->sole();
            $value = $current->transcript_snapshot['years'][0]['component_frequency'][$componentId];
            $this->assertSame('pending', $value['state']);
            $this->assertNull($value['percentage']);
            $this->assertSame(66.7, $current->transcript_snapshot['years'][0]['frequency']);
            $this->assertSame(TranscriptFingerprint::fromSnapshot($current->transcript_snapshot), $current->transcript_sha256);
        });
    }

    public function test_h09_sem_chamada_no_periodo_do_vinculo_bloqueia_definitivo(): void
    {
        $this->login('school_director');
        $this->tenant(fn () => StudentEnrollment::query()->findOrFail($this->closedEnrollmentId)->update(['started_at' => '2026-11-01']));
        $page = $this->get($this->url())->assertOk()->assertSee('Frequência diária não informada no período do vínculo');
        $row = $page->viewData('data')['previewYears'][0];
        $this->assertNull($row['frequency']);
        $this->assertSame(0, $row['frequency_source']['recorded_days']);
        $this->assertSame([], $page->viewData('data')['years']);
        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid()])->assertSessionHasErrors('observations');
    }

    public function test_h14_h15_segunda_via_retificacoes_idempotentes_e_estados_distintos(): void
    {
        $this->login('school_director');
        $payload = ['operation_id' => (string) Str::uuid(), 'observations' => 'Observação fictícia inicial.'];
        $url = $this->url();
        $first = $this->post($url.'/emitir', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $location = $first->headers->get('Location');
        $this->post($url.'/emitir', $payload)->assertRedirect($location);
        $this->post($url.'/emitir', ['observations' => 'Sem chave'])->assertSessionHasErrors('operation_id');
        $this->post($url.'/emitir', [...$payload, 'observations' => 'Outros dados'])->assertSessionHasErrors('operation_id');
        $issued = $this->tenant(fn (): array => IssuedDocument::query()->where('kind', 'school_transcript')->sole()->toArray());
        $this->get($location)->assertOk()->assertSee('Versão 1')->assertSee($issued['verification_code']);
        $this->get($location)->assertOk()->assertSee($issued['transcript_sha256']);
        $rectify = $url.'/documentos/'.$issued['id'].'/retificar';
        $revision = ['operation_id' => (string) Str::uuid(), 'reason' => 'Motivo fictício da retificação.', 'observations' => 'Observação fictícia corrigida.'];
        $this->post($rectify, ['operation_id' => $revision['operation_id']])->assertSessionHasErrors('reason');
        $this->login('school_secretary');
        $this->post($rectify, $revision)->assertForbidden();
        $this->login('school_director', [self::ESCOLA_A2]);
        $this->post($rectify, $revision)->assertForbidden();
        $this->login('school_director');
        $this->travel(20)->minutes();
        $this->post($rectify, $revision)->assertRedirect(route('two-factor.challenge'));
        $this->login('school_director');
        $second = $this->post($rectify, $revision)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($rectify, $revision)->assertRedirect($second->headers->get('Location'));
        $this->post($rectify, [...$revision, 'operation_id' => (string) Str::uuid()])->assertSessionHasErrors('reason');
        $this->post($url.'/documentos/'.$issued['id'].'/revogar', ['reason' => 'Revogação fictícia indevida.'])->assertSessionHasErrors('reason');
        $secondDocument = $this->tenant(fn (): array => IssuedDocument::query()->where('previous_transcript_id', $issued['id'])->sole()->toArray());
        $this->assertSame(2, $secondDocument['transcript_version']);
        $this->assertNotSame($issued['verification_code'], $secondDocument['verification_code']);
        $this->get($location)->assertOk()->assertSee('DOCUMENTO SUBSTITUÍDO')->assertSee('Substituído pela versão 2')
            ->assertSee($issued['verification_code'])->assertSee('Observação fictícia inicial.')->assertDontSee('Revogar via emitida');
        $this->get($second->headers->get('Location'))->assertOk()->assertSee('Retificação da versão 1')->assertSee('Motivo fictício da retificação.');
        $this->post($url.'/documentos/'.$secondDocument['id'].'/retificar', [
            'operation_id' => (string) Str::uuid(), 'reason' => 'Terceira versão fictícia.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $third = $this->tenant(fn (): array => IssuedDocument::query()->where('previous_transcript_id', $secondDocument['id'])->sole()->toArray());
        $this->assertSame(3, $third['transcript_version']);
        $this->post($url.'/documentos/'.$third['id'].'/revogar', ['reason' => 'Revogação fictícia da terceira via.'])->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($issued, $secondDocument): void {
            $original = IssuedDocument::query()->findOrFail($issued['id']);
            $this->assertEquals($issued['transcript_snapshot'], $original->transcript_snapshot);
            $this->assertSame($issued['transcript_sha256'], $original->transcript_sha256);
            $this->assertNull($original->revoked_at);
            $this->assertSame('Substituído', $original->transcriptStatus());
            $this->assertSame(3, IssuedDocument::query()->where('kind', 'school_transcript')->count());
            $audit = AuditLog::query()->where('action', 'school_transcript.rectified')->where('auditable_id', $secondDocument['id'])->sole();
            $this->assertSame(2, $audit->after['transcript_version']);
            $this->assertSame($issued['id'], $audit->after['previous_transcript_id']);
            $this->assertTrue($audit->after['reason_changed']);
            $this->assertStringNotContainsString('Motivo fictício', json_encode($audit->after));
            $this->assertArrayNotHasKey('transcript_snapshot', $audit->after);
            foreach (['transcript_version' => 9, 'previous_transcript_id' => null, 'verification_code' => 'ZYXWVU2345',
                'issued_by' => Str::uuid()->toString(), 'transcript_revision_reason' => 'Alteração fictícia indevida.'] as $field => $value) {
                try {
                    DB::connection('tenant')->table('issued_documents')->where('id', $secondDocument['id'])->update([$field => $value]);
                    $this->fail('Metadado imutável foi alterado: '.$field);
                } catch (QueryException $exception) {
                    $this->assertSame('23514', $exception->getCode());
                }
            }
        });
        auth()->logout();
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $public = '/verificar/'.$issued['verification_code'];
        $this->get($public)->assertOk()->assertSee('Documento substituído')->assertDontSee($secondDocument['verification_code']);
        $this->post($public, ['hash' => $issued['transcript_sha256']])->assertOk()->assertSee('Impressão digital confere')
            ->assertDontSee($issued['transcript_sha256'])->assertDontSee('Ana Fictícia');
        $this->post($public, ['hash' => str_repeat('0', 64)])->assertOk()->assertSee('Impressão digital não confere');
        $this->get('/verificar/'.$third['verification_code'])->assertOk()->assertSee('Documento revogado');
    }

    public function test_h19_verificacao_publica_hash_malformado_sem_vazamento_e_com_limite(): void
    {
        $this->login('school_director');
        $issued = $this->issue();
        auth()->logout();
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $url = '/verificar/'.$issued['verification_code'];

        $this->get($url)->assertOk()->assertDontSee('Impressão digital não confere');
        $response = $this->post($url, ['hash' => strtoupper($issued['transcript_sha256'])])
            ->assertOk()->assertSee('Impressão digital confere')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertDontSee($issued['transcript_sha256'])->assertDontSee('Ana Fictícia');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));

        $invalid = [
            ['hash' => 'hash-invalido'],
            ['hash' => str_repeat('g', 64)],
            ['hash' => str_repeat('a', 65)],
            ['hash' => ['invalid' => 'array']],
            ['hash' => null],
            [],
        ];
        foreach ($invalid as $payload) {
            $response = $this->post($url, $payload)->assertOk()
                ->assertSee('Impressão digital não confere')
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
                ->assertDontSee($issued['transcript_sha256'])->assertDontSee('Ana Fictícia');
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        }

        // GET e POST partilham o orçamento anônimo de 20 consultas por minuto.
        // Uma leitura, uma comparação válida e seis inválidas já consumiram oito.
        for ($attempt = 8; $attempt < 20; $attempt++) {
            $this->post($url, ['hash' => 'inválido'])->assertOk();
        }
        $this->post($url, ['hash' => 'inválido'])->assertStatus(429);
        $this->get($url)->assertStatus(429);
    }

    public function test_h18_identidade_e_signatarios_congelados_sem_inventar_ato(): void
    {
        $this->login('school_director');
        $this->tenant(function (): void {
            InstitutionProfile::query()->updateOrCreate(['id' => 1], ['department_name' => 'Secretaria Fictícia Original', 'updated_by' => $this->auditFixtureUser->id]);
            foreach (['director' => 'Diretora Fictícia Original', 'secretary' => 'Secretário Fictício Original'] as $role => $name) {
                StaffMember::query()->create(['id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'full_name' => $name, 'role' => $role, 'status' => 'active']);
            }
        });
        $issued = $this->issue();
        $this->assertSame(2, $issued['transcript_snapshot']['template_version']);
        $this->assertNull($issued['transcript_snapshot']['institution']['authorization_act']);
        $this->tenant(function (): void {
            InstitutionProfile::query()->findOrFail(1)->update(['department_name' => 'Secretaria Fictícia Nova']);
            School::query()->findOrFail(self::ESCOLA_A1)->update(['name' => 'Escola Fictícia Nova']);
            StaffMember::query()->where('school_id', self::ESCOLA_A1)->get()->each(fn (StaffMember $staff) => $staff->update(['full_name' => 'Signatário Fictício Novo']));
        });
        $page = $this->get($this->url().'/documentos/'.$issued['id'])->assertOk()
            ->assertSee('Secretaria Fictícia Original')->assertSee('Diretora Fictícia Original')->assertSee('Secretário Fictício Original');
        $html = $page->getContent();
        $paper = substr($html, strpos($html, '<section class="folha historico-papel'));
        $paper = substr($paper, 0, strpos($paper, '</section>'));
        // O formulário de retificação lista o quadro atual; a via guarda o de antes.
        $this->assertStringNotContainsString('Signatário Fictício Novo', $paper);
        $this->assertStringNotContainsString('Secretaria Fictícia Nova', $paper);
        $this->assertStringNotContainsString('Escola Fictícia Nova', $paper);
    }

    public function test_modelos_antigos_preservam_visualizacao_e_hash_com_modelo_2_nas_novas_vias(): void
    {
        $this->login('school_director');
        $issued = $this->issue();
        $this->assertSame(2, $issued['transcript_snapshot']['template_version']);
        $url = $this->url().'/documentos/';
        $this->get($url.$issued['id'])->assertOk()->assertViewIs('transcripts.show-v2')
            ->assertSee('Quadro curricular do histórico')->assertSee('Estabelecimentos de ensino por ano');
        foreach ([null, 1] as $version) {
            $legacy = $this->tenant(function () use ($issued, $version): IssuedDocument {
                $snapshot = $issued['transcript_snapshot'];
                if ($version === null) {
                    unset($snapshot['template_version'], $snapshot['institution']);
                } else {
                    $snapshot['template_version'] = $version;
                }

                return IssuedDocument::query()->create([
                    ...collect($issued)->only(['kind', 'student_id', 'school_id', 'enrollment_id', 'issued_by', 'issued_at',
                        'snapshot_student_name', 'snapshot_school_name', 'snapshot_municipality_name', 'snapshot_school_year', 'snapshot_stage'])->all(),
                    'id' => Str::uuid()->toString(), 'verification_code' => $version === null ? 'CDEFGH2345' : 'DEFGHJ2345',
                    'transcript_snapshot' => $snapshot, 'transcript_sha256' => TranscriptFingerprint::fromSnapshot($snapshot),
                ]);
            });
            $this->get($url.$legacy->id)->assertOk()->assertViewIs('transcripts.show')
                ->assertSee('Notas ou conceitos finais')->assertSee('Matemática: 8,0')
                ->assertSee($legacy->verification_code)->assertSee($legacy->transcript_sha256)
                ->assertDontSee('Quadro curricular do histórico')->assertDontSee('historico-escolar-v2.css');
            $this->assertSame($legacy->transcript_sha256, $this->tenant(fn (): string => IssuedDocument::query()->findOrFail($legacy->id)->transcript_sha256));
            $reference = $this->tenant(fn (): array => TranscriptArchiveReference::fromDocument(IssuedDocument::query()->findOrFail($legacy->id)));
            $this->assertSame(1, $reference['version']);
            $this->assertNull($reference['file_sha256']);
            $this->assertNull($reference['previous_transcript_id']);
        }
    }

    public function test_h15_transacao_reverte_retificacao_se_auditoria_falhar(): void
    {
        $this->login('school_director');
        $issued = $this->issue();
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$armed): void {
            if ($armed && $query->connectionName === 'tenant' && str_starts_with($query->sql, 'insert into "audit_logs"')) {
                $armed = false;
                throw new RuntimeException('Falha fictícia após inserção da auditoria.');
            }
        });
        $this->withoutExceptionHandling();
        try {
            $this->post($this->url().'/documentos/'.$issued['id'].'/retificar', [
                'operation_id' => (string) Str::uuid(), 'reason' => 'Retificação fictícia interrompida.',
            ]);
            $this->fail('Falha de auditoria não foi propagada.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Falha fictícia após inserção da auditoria.', $exception->getMessage());
        } finally {
            $armed = false;
            $this->withExceptionHandling();
        }
        $this->tenant(function () use ($issued): void {
            $original = IssuedDocument::query()->where('kind', 'school_transcript')->sole();
            $this->assertSame($issued['id'], $original->id);
            $this->assertNull($original->successor);
            $this->assertSame(0, AuditLog::query()->where('action', 'school_transcript.rectified')->count());
        });
    }

    public function test_h15_concorrencia_postgresql_reabertura_nao_interrompe_snapshot(): void
    {
        $this->login('school_director');
        $classId = $this->tenant(fn (): string => StudentEnrollment::query()->findOrFail($this->closedEnrollmentId)->school_class_id);
        $settings = config('tenancy.connections.municipio_a');
        config()->set('database.connections.transcript_contender', $settings);
        $other = DB::connection('transcript_contender')->getPdo();
        $other->exec("SET lock_timeout = '150ms'");
        $blocked = false;
        $armed = true;
        DB::listen(function (QueryExecuted $query) use ($other, $classId, &$blocked, &$armed): void {
            if (! $armed || $query->connectionName !== 'tenant'
                || ! str_contains($query->sql, '"class_year_closures"') || ! str_contains(strtolower($query->sql), 'for share')) {
                return;
            }
            $armed = false;
            try {
                $other->prepare('UPDATE class_year_closures SET closed_at = NULL, closed_by = NULL, close_reason = NULL WHERE school_class_id = ?')->execute([$classId]);
            } catch (PDOException $exception) {
                $this->assertSame('55P03', $exception->getCode());
                $blocked = true;
            }
        });
        try {
            $issued = $this->issue();
            $this->assertTrue($blocked, 'Conexão concorrente deveria aguardar o fechamento bloqueado pela emissão.');
            $other->prepare('UPDATE class_year_closures SET closed_at = NULL, closed_by = NULL, close_reason = NULL WHERE school_class_id = ?')->execute([$classId]);
            $other->prepare('UPDATE grade_entries SET grade = 6 WHERE student_enrollment_id = ?')->execute([$this->closedEnrollmentId]);
            $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid()])->assertSessionHasErrors('observations');
            $this->assertSame('8,0', $issued['transcript_snapshot']['years'][0]['grades']['Matemática']);
            $this->get($this->url().'/documentos/'.$issued['id'])->assertOk()
                ->assertSee('Quadro curricular do histórico')->assertSee('Matemática')->assertSee('8,0');
        } finally {
            $armed = false;
            DB::purge('transcript_contender');
        }
    }

    public function test_h20_referencia_do_acervo_usa_via_congelada_e_separa_hashes(): void
    {
        $this->login('school_director');
        $payload = $this->prior(2025, [
            'source_type' => 'historico', 'source_reference' => 'Documento fictício original',
            'original_scale' => 'Conceitos A a D', 'workload_hours' => '800',
        ]);
        $this->post($this->url().'/anteriores', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $id = $this->tenant(fn (): string => StudentPriorSchoolYear::query()->sole()->id);
        $this->confirmPrior($id);
        $issued = $this->issue();
        $read = fn (string $documentId): array => $this->tenant(fn (): array => TranscriptArchiveReference::fromDocument(IssuedDocument::query()->findOrFail($documentId)));
        $reference = $read($issued['id']);
        $this->assertSame($issued['id'], $reference['issued_document_id']);
        $this->assertSame($issued['verification_code'], $reference['verification_code']);
        $this->assertSame(1, $reference['version']);
        $this->assertNull($reference['previous_transcript_id']);
        $this->assertNull($reference['next_transcript_id']);
        $this->assertSame($issued['transcript_sha256'], $reference['transcript_sha256']);
        $this->assertNull($reference['file_sha256']);
        $this->assertCount(1, $reference['sources']);
        $this->assertSame($id, $reference['sources'][0]['prior_school_year_id']);
        $this->assertSame(2, $reference['sources'][0]['revision_number']);
        $this->assertSame('historico', $reference['sources'][0]['source_type']);
        $this->assertSame('Documento fictício original', $reference['sources'][0]['source_reference']);
        $this->assertNull($reference['sources'][0]['source_archive_id']);
        $this->assertArrayNotHasKey('transcript_snapshot', $reference);
        $this->assertArrayNotHasKey('student_id', $reference);
        $this->post($this->url().'/anteriores', array_replace($payload, [
            'record' => $id, 'expected_revision' => 2, 'revision_reason' => 'Correção fictícia da referência.',
            'source_reference' => 'Documento fictício corrigido',
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($reference, $read($issued['id']));
        $this->confirmPrior($id, 3);
        $this->post($this->url().'/documentos/'.$issued['id'].'/retificar', [
            'operation_id' => Str::uuid()->toString(), 'reason' => 'Retificação fictícia da origem.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $nextId = $this->tenant(fn (): string => IssuedDocument::query()->where('previous_transcript_id', $issued['id'])->sole()->id);
        $next = $read($nextId);
        $this->assertSame(2, $next['version']);
        $this->assertSame($issued['id'], $next['previous_transcript_id']);
        $this->assertSame($nextId, $read($issued['id'])['next_transcript_id']);
        $this->assertSame('Documento fictício corrigido', $next['sources'][0]['source_reference']);
        $this->assertSame(4, $next['sources'][0]['revision_number']);
        $this->assertSame($reference['sources'], $read($issued['id'])['sources']);
    }

    public function test_h16_estados_publicos_com_metadados_minimos_e_sem_cache(): void
    {
        $this->login('school_director');
        $issued = $this->issue();
        $this->post($this->url().'/documentos/'.$issued['id'].'/retificar', [
            'operation_id' => Str::uuid()->toString(), 'reason' => 'Retificação fictícia para consulta.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $next = $this->tenant(fn (): array => IssuedDocument::query()->where('previous_transcript_id', $issued['id'])->sole()->toArray());
        auth()->logout();
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $public = '/verificar/'.$next['verification_code'];
        $responses = [
            $this->get($public)->assertOk()->assertSee('Documento válido'),
            $this->get('/verificar/'.$issued['verification_code'])->assertOk()->assertSee('Documento substituído'),
            $this->get('/verificar/codigo-invalido')->assertNotFound(),
            $this->post($public, ['hash' => str_repeat('0', 64)])->assertOk()->assertSee('Impressão digital não confere'),
        ];
        $this->login('school_director');
        $this->post($this->url().'/documentos/'.$next['id'].'/revogar', [
            'reason' => 'Revogação fictícia para consulta.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        auth()->logout();
        $responses[] = $this->get($public)->assertOk()->assertSee('Documento revogado');
        foreach ($responses as $response) {
            $response->assertHeader('X-Robots-Tag', 'noindex, nofollow')
                ->assertDontSee('Ana Fictícia')->assertDontSee($issued['transcript_sha256'])
                ->assertDontSee($next['transcript_sha256'])->assertDontSee($this->studentId);
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
    }

    public function test_h17_matriz_final_de_acesso_e_urls_diretas(): void
    {
        $this->login('school_director');
        $issued = $this->issue();
        $url = $this->url();
        $this->post($url.'/anteriores', $this->prior(2025))->assertRedirect()->assertSessionHasNoErrors();
        $priorId = $this->tenant(fn (): string => StudentPriorSchoolYear::query()->sole()->id);
        $document = '/documentos/'.$issued['id'];
        $writes = [
            '/anteriores' => $this->prior(2024),
            '/anteriores/'.$priorId.'/confirmar' => ['expected_revision' => 1, 'confirmation' => 1, 'reason' => 'Conferência fictícia.'],
            '/emitir' => ['operation_id' => Str::uuid()->toString()],
            $document.'/retificar' => ['operation_id' => Str::uuid()->toString(), 'reason' => 'Retificação fictícia.'],
            $document.'/revogar' => ['reason' => 'Revogação fictícia.'],
        ];
        foreach (['school_secretary', 'municipal_manager', 'teacher'] as $role) {
            $this->login($role, $role === 'municipal_manager' ? [] : [self::ESCOLA_A1]);
            $status = $role === 'teacher' ? 403 : 200;
            $this->get($url)->assertStatus($status);
            $this->get($url.$document)->assertStatus($status);
            foreach ($writes as $path => $payload) {
                if ($role === 'school_secretary' && $path === '/anteriores') {
                    $this->post($url.$path, $payload)->assertRedirect()->assertSessionHasNoErrors();
                } else {
                    $this->post($url.$path, $payload)->assertForbidden();
                }
            }
        }

        $this->login('school_director');
        $this->confirmPrior($priorId);
        $wrongStudent = str_replace($this->studentId, Str::uuid()->toString(), $url);
        foreach ([$wrongStudent, $this->url(self::ESCOLA_A2)] as $otherUrl) {
            $status = $otherUrl === $wrongStudent ? 404 : 403;
            $this->get($otherUrl)->assertStatus($status);
            $this->get($otherUrl.$document)->assertStatus($status);
            foreach ($writes as $path => $payload) {
                $this->post($otherUrl.$path, $payload)->assertStatus($status);
            }
        }

        $otherStudent = $this->tenant(function (): string {
            $entry = StudentEnrollment::query()->findOrFail($this->closedEnrollmentId);
            $other = Student::query()->create(['id' => Str::uuid()->toString(), 'full_name' => 'Outro Estudante Fictício H17']);
            StudentEnrollment::query()->create([
                'id' => Str::uuid()->toString(), 'student_id' => $other->id, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $entry->school_year_id, 'school_class_id' => $entry->school_class_id, 'status' => 'completed',
            ]);

            return $other->id;
        });
        $otherUrl = str_replace($this->studentId, $otherStudent, $url);
        $this->get($otherUrl)->assertOk();
        $this->get($otherUrl.$document)->assertNotFound();
        $this->post($otherUrl.$document.'/retificar', $writes[$document.'/retificar'])->assertNotFound();
        $this->post($otherUrl.$document.'/revogar', $writes[$document.'/revogar'])->assertNotFound();

        $this->transferCurrent(true);
        $this->get($url)->assertOk();
        $this->get($url.$document)->assertOk();
        foreach ($writes as $path => $payload) {
            if ($path !== $document.'/revogar') {
                $this->post($url.$path, $payload)->assertForbidden();
            }
        }
        $this->post($url.$document.'/revogar', $writes[$document.'/revogar'])->assertRedirect()->assertSessionHasNoErrors();
        $this->login('school_director', [self::ESCOLA_A2]);
        $this->get($this->url(self::ESCOLA_A2))->assertOk();
        $this->get($this->url(self::ESCOLA_A2).$document)->assertNotFound();
        $this->post($this->url(self::ESCOLA_A2).$document.'/revogar', $writes[$document.'/revogar'])->assertNotFound();
        $this->get($url)->assertForbidden();
    }

    public function test_e05_observacoes_padrao_da_secretaria_e_quem_assina_na_emissao(): void
    {
        $this->login('school_director');
        $this->get('/m/municipio-a/historico-escolar/observacoes-padrao')->assertForbidden();

        $this->login('municipal_manager', []);
        $this->get('/m/municipio-a/historico-escolar/observacoes-padrao')->assertOk()->assertSee('Nenhuma observação padrão ainda.');
        $this->post('/m/municipio-a/historico-escolar/observacoes-padrao', ['title' => 'Recuperação', 'body' => 'Estudos de recuperação realizados ao longo do ano, conforme a política fictícia.', 'position' => 1])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/m/municipio-a/historico-escolar/observacoes-padrao', ['title' => 'Antiga', 'body' => 'Texto fictício que será desativado antes da emissão.'])->assertRedirect();
        [$boa, $antiga] = $this->tenant(fn (): array => [
            TranscriptStandardNote::query()->where('title', 'Recuperação')->sole()->id,
            TranscriptStandardNote::query()->where('title', 'Antiga')->sole()->id,
        ]);
        $this->post('/m/municipio-a/historico-escolar/observacoes-padrao/'.$antiga, ['title' => 'Antiga', 'body' => 'Texto fictício que será desativado antes da emissão.'])->assertRedirect();
        $this->get('/m/municipio-a/historico-escolar/observacoes-padrao')->assertOk()->assertSee('Desativada')->assertSee('Total: 2');
        $this->assertSame(2, $this->tenant(fn (): int => AuditLog::query()->where('action', 'school_transcript.standard_note.created')->count()));

        [$primeira, $segunda] = $this->tenant(function (): array {
            $ids = [];
            foreach (['Diretora Fictícia Um', 'Diretor Fictício Dois'] as $name) {
                $ids[] = StaffMember::query()->create(['id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'full_name' => $name, 'role' => 'director', 'status' => 'active'])->id;
            }

            return $ids;
        });

        $this->login('school_director');
        $this->get($this->url())->assertOk()->assertSee('Quem assina')->assertSee('Diretor Fictício Dois')
            ->assertSee('Estudos de recuperação realizados')->assertDontSee('será desativado');
        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid(), 'standard_notes' => [$antiga]])
            ->assertSessionHasErrors('standard_notes');
        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid(), 'signers' => ['director' => (string) Str::uuid()]])
            ->assertSessionHasErrors('signers.director');

        $this->post($this->url().'/emitir', [
            'operation_id' => (string) Str::uuid(), 'observations' => 'Texto livre fictício.',
            'standard_notes' => [$boa], 'signers' => ['director' => $segunda, 'secretary' => 'none'],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $issued = $this->tenant(fn (): array => IssuedDocument::query()->where('kind', 'school_transcript')->sole()->toArray());
        $snapshot = $issued['transcript_snapshot'];
        $this->assertSame(['Estudos de recuperação realizados ao longo do ano, conforme a política fictícia.'], $snapshot['standard_observations']);
        $this->assertSame('Diretor Fictício Dois', $snapshot['institution']['signatories'][0]['name']);
        $this->assertNull($snapshot['institution']['signatories'][1]['name']);
        $this->assertSame(TranscriptFingerprint::fromSnapshot($snapshot), $issued['transcript_sha256']);

        // A Secretaria muda o texto depois: a via emitida não muda.
        $this->tenant(fn () => TranscriptStandardNote::query()->findOrFail($boa)->update(['body' => 'Texto novo fictício da Secretaria.']));
        $html = $this->get($this->url().'/documentos/'.$issued['id'])->assertOk()->getContent();
        $paper = substr($html, strpos($html, '<section class="folha historico-papel'));
        $paper = substr($paper, 0, strpos($paper, '</section>'));
        $this->assertStringContainsString('Estudos de recuperação realizados', $paper);
        $this->assertStringContainsString('Texto livre fictício.', $paper);
        $this->assertStringContainsString('Diretor Fictício Dois', $paper);
        $this->assertStringNotContainsString('Diretora Fictícia Um', $paper);
        $this->assertStringNotContainsString('Texto novo fictício', $paper);
        $this->assertNotSame($primeira, $segunda);
    }

    public function test_e05_opcao_de_nao_listar_anos_com_retencao_avisa_na_via(): void
    {
        $this->login('school_director');
        $this->post($this->url().'/anteriores', $this->prior(2025, ['result' => 'Retido']))->assertRedirect();
        $this->confirmPrior($this->tenant(fn (): string => StudentPriorSchoolYear::query()->sole()->id));
        $this->get($this->url())->assertOk()->assertSee('Não listar os anos com retenção');

        $this->post($this->url().'/emitir', ['operation_id' => (string) Str::uuid(), 'omit_retained' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $issued = $this->tenant(fn (): array => IssuedDocument::query()->where('kind', 'school_transcript')->sole()->toArray());
        $this->assertSame([2026], array_column($issued['transcript_snapshot']['years'], 'year'));
        $this->assertTrue($issued['transcript_snapshot']['retained_years_omitted']);
        $this->get($this->url().'/documentos/'.$issued['id'])->assertOk()
            ->assertSee('Esta via não lista os anos com retenção')->assertDontSee('Escola Externa Fictícia')
            ->assertSee('Não listar os anos com retenção'); // a retificação mostra a mesma opção

        // A retificação guarda a opção anterior como padrão e pode voltar a listar.
        $this->post($this->url().'/documentos/'.$issued['id'].'/retificar', [
            'operation_id' => (string) Str::uuid(), 'reason' => 'Retificação fictícia para listar todos os anos.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $nova = $this->tenant(fn (): array => IssuedDocument::query()->where('kind', 'school_transcript')->whereNotNull('previous_transcript_id')->sole()->toArray());
        $this->assertSame([2025, 2026], array_column($nova['transcript_snapshot']['years'], 'year'));
        $this->assertFalse($nova['transcript_snapshot']['retained_years_omitted']);
    }
}
