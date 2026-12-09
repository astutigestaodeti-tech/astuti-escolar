<?php

namespace Tests\Feature\Academics;

use App\Academics\CensusAgeGradeUniverse;
use App\Academics\EnrollmentAllocationHistory;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use App\Security\Totp;
use App\Services\EnrollmentMovementService;
use App\Students\EnrollmentAdministrativeCorrection;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class EnrollmentAllocationHistoryTest extends TwoMunicipalityTestCase
{
    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_carga_inicial_idempotente_reversao_e_sem_passado_presumido(): void
    {
        $this->travelTo(Carbon::parse('2027-06-01 10:00:00'));
        $this->tenant(function (): void {
            $year = $this->year();
            $class = $this->room($year, self::ESCOLA_A1, 'Primeiro ano', 14);
            $entry = $this->entry($class);
            $ended = $this->entry($class);
            $ended->update(['status' => 'left_network', 'ended_at' => '2027-05-20']);
            $before = DB::connection('tenant')->table('student_enrollments')->orderBy('id')->get()->all();
            $migration = require database_path('migrations/tenant/2026_12_04_000079_create_enrollment_class_allocations.php');
            // As migrations 000081 a 000091 dependem da sequência anterior; reverter
            // na ordem inversa, como o migrate:rollback faria.
            $participacoes = require database_path('migrations/tenant/2026_12_08_000081_create_enrollment_additional_participations.php');
            $jornada = require database_path('migrations/tenant/2026_12_08_000082_create_school_class_schedule_history.php');
            $orientacoes = require database_path('migrations/tenant/2026_12_08_000083_create_meal_orientations.php');
            $estados = require database_path('migrations/tenant/2026_12_08_000084_create_special_education_state_versions.php');
            $nutricionista = require database_path('migrations/tenant/2026_12_09_000085_create_pnae_nutritionist_assignments.php');
            $catalogo = require database_path('migrations/tenant/2026_12_09_000086_version_meal_orientation_catalog.php');
            $rubricas = require database_path('migrations/tenant/2026_12_09_000087_create_literacy_observations.php');
            $pedagogico = require database_path('migrations/tenant/2026_12_09_000088_create_special_education_pedagogical_versions.php');
            $apoio = require database_path('migrations/tenant/2026_12_09_000089_create_school_support_facts.php');
            $aee = require database_path('migrations/tenant/2026_12_09_000090_create_aee_session_facts.php');
            $episodios = require database_path('migrations/tenant/2026_12_09_000091_create_active_search_episode_events.php');
            $db = DB::connection('tenant');
            // A tabela está vazia nesta base descartável, antes da simulação
            // de implantação. Não executar down em banco de uso.
            $this->assertSame(0, $db->table(EnrollmentAllocationHistory::TABLE)->count());
            $db->transaction(function () use ($migration, $participacoes, $jornada, $orientacoes, $estados, $nutricionista, $catalogo, $rubricas, $pedagogico, $apoio, $aee, $episodios): void {
                $episodios->down();
                $aee->down();
                $apoio->down();
                $pedagogico->down();
                $rubricas->down();
                $catalogo->down();
                $nutricionista->down();
                $estados->down();
                $orientacoes->down();
                $jornada->down();
                $participacoes->down();
                $migration->down();
                $this->assertFalse(Schema::connection('tenant')->hasTable(EnrollmentAllocationHistory::TABLE));
                $migration->up();
                $participacoes->up();
                $jornada->up();
                $orientacoes->up();
                $estados->up();
                $nutricionista->up();
                $catalogo->up();
                $rubricas->up();
                $pedagogico->up();
                $apoio->up();
                $aee->up();
                $episodios->up();
            });
            $row = $this->allocations($entry)->sole();
            $this->assertSame('2027-06-01', $row->valid_from);
            $this->assertSame(EnrollmentAllocationHistory::DEPLOYMENT, $row->source);
            $this->assertNull($row->recorded_by);
            $this->assertNull($row->valid_until);
            $this->assertSame(0, EnrollmentAllocationHistory::seedCurrent());
            $this->assertCount(0, $this->allocations($ended));
            $this->assertEquals($before, $db->table('student_enrollments')->orderBy('id')->get()->all());
            $db->transaction(function () use ($migration, $participacoes, $jornada, $orientacoes, $estados, $nutricionista, $catalogo, $rubricas, $pedagogico, $apoio, $aee, $episodios, $before, $db): void {
                $episodios->down();
                $aee->down();
                $apoio->down();
                $pedagogico->down();
                $rubricas->down();
                $catalogo->down();
                $nutricionista->down();
                $estados->down();
                $orientacoes->down();
                $jornada->down();
                $participacoes->down();
                $migration->down();
                $this->assertFalse(Schema::connection('tenant')->hasTable(EnrollmentAllocationHistory::TABLE));
                $this->assertEquals($before, $db->table('student_enrollments')->orderBy('id')->get()->all());
                // Deixar o schema da suíte no estado migrado.
                $migration->up();
                $participacoes->up();
                $jornada->up();
                $orientacoes->up();
                $estados->up();
                $nutricionista->up();
                $catalogo->up();
                $rubricas->up();
                $pedagogico->up();
                $apoio->up();
                $aee->up();
                $episodios->up();
            });
        });
    }

    public function test_trocas_reais_de_turma_e_etapa_no_mesmo_dia_e_censo_posterior(): void
    {
        $this->travelTo(Carbon::parse('2027-05-20 10:00:00'));
        $ids = $this->tenant(function (): array {
            $year = $this->year();
            $a = $this->room($year, self::ESCOLA_A1, '1º Ano A', 14);
            $b = $this->room($year, self::ESCOLA_A1, 'Multi anos iniciais', 22);
            $entry = $this->entry($a);
            EnrollmentAllocationHistory::seedCurrent();

            return [$year->id, $a->id, $b->id, $entry->id, $entry->student_id];
        });
        $this->travelTo(Carbon::parse('2027-06-01 10:00:00'));
        $user = $this->login('school_director');
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$ids[4];
        $this->put($url, $this->payload($ids[3], $ids[2], 14))->assertRedirect()->assertSessionHasNoErrors();
        $this->put($url, $this->payload($ids[3], $ids[2], 15))->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($ids, $user): void {
            $entry = StudentEnrollment::query()->findOrFail($ids[3]);
            $rows = $this->allocations($entry);
            $this->assertCount(3, $rows);
            $this->assertSame('2027-06-01', $rows->firstWhere('source', EnrollmentAllocationHistory::DEPLOYMENT)->valid_until);
            $empty = $rows->firstWhere('source', 'troca_turma');
            $this->assertSame($empty->valid_from, $empty->valid_until);
            $this->assertSame(14, (int) $empty->inep_stage_code);
            $open = $rows->firstWhere('valid_until', null);
            $this->assertSame(15, (int) $open->inep_stage_code);
            $this->assertSame($user->id, $open->recorded_by);
            $this->assertSame(22, (int) $open->class_inep_stage_code);
            $data = app(CensusAgeGradeUniverse::class)->forYear(SchoolYear::query()->findOrFail($ids[0]));
            $this->assertSame(1, $data['eligible']);
            $this->assertSame(1, $data['distorted']);
        });
        $this->travelTo(Carbon::parse('2027-06-02 10:00:00'));
        $this->login('school_secretary');
        $censusUrl = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$ids[2].'/censo';
        $values = [
            'class_type' => '6', 'mediation' => '1', 'inep_stage_code' => '16', 'special_class' => 'nao',
            'differentiated_location' => '0', 'organization' => '1', 'alternance' => 'nao', 'bilingual_deaf' => 'nao',
            'curricular_areas' => ['3', '5', '6', '10', '11', '12', '13'],
            'horario' => ['monday' => ['inicio' => '07:00', 'fim' => '11:30']],
        ];
        $this->put($censusUrl, $values)->assertRedirect()->assertSessionHasNoErrors();
        $values['horario']['monday']['fim'] = '12:00';
        $this->put($censusUrl, $values)->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($ids): void {
            $entry = StudentEnrollment::query()->findOrFail($ids[3]);
            $rows = $this->allocations($entry);
            $this->assertCount(4, $rows);
            $open = $rows->firstWhere('valid_until', null);
            $this->assertSame(16, (int) $open->class_inep_stage_code);
            $this->assertSame('censo', $open->source);
            $this->assertSame('2027-06-02', $open->valid_from);
            $this->assertSame('2027-06-02', $rows->firstWhere('source', 'troca_etapa')->valid_until);
            $data = app(CensusAgeGradeUniverse::class)->forYear(SchoolYear::query()->findOrFail($ids[0]));
            $this->assertSame(1, $data['distorted']);
        });

        // Turma de origem não tem mais matrícula atual, mas tem histórico.
        $this->login('school_director');
        $payload = $this->tenant(function () use ($ids): array {
            $next = $this->year(2028);
            $class = DB::connection('tenant')->table('school_classes')->selectRaw('school_classes.*, xmin::text AS versao')->where('id', $ids[1])->first();

            return ['name' => $class->name, 'stage' => $class->stage, 'modality' => $class->modality, 'shift' => $class->shift,
                'school_year_id' => $next->id, 'versao' => $class->versao];
        });
        $this->put('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$ids[1], $payload)->assertSessionHasErrors(['school_year_id' => 'Esta turma já tem registros acadêmicos vinculados. O ano letivo não pode ser alterado.']);
        $this->tenant(fn () => $this->assertSame($ids[0], SchoolClass::query()->findOrFail($ids[1])->school_year_id));
    }

    public function test_transferencia_retroativa_anterior_a_carga_e_restauracao_sem_reescrever_periodos(): void
    {
        $this->travelTo(Carbon::parse('2027-05-20 10:00:00'));
        $this->tenant(function (): void {
            $year = $this->year();
            $a = $this->room($year, self::ESCOLA_A1, 'Origem', 14);
            $b = $this->room($year, self::ESCOLA_A2, 'Destino', 15);
            $entry = $this->entry($a);
            $restore = $this->entry($a);
            $this->travelTo(Carbon::parse('2027-06-01 10:00:00'));
            EnrollmentAllocationHistory::seedCurrent();
            $this->travelTo(Carbon::parse('2027-06-07 10:00:00'));
            $movement = app(EnrollmentMovementService::class);
            $source = $this->token($entry);
            $movement->transfer($source, (string) $source->row_token, self::ESCOLA_A2, '2027-05-20');
            $row = $this->allocations($entry)->sole();
            $this->assertSame('2027-06-01', $row->valid_from);
            $this->assertSame('2027-06-01', $row->valid_until);
            $this->assertSame('2027-05-20', $entry->fresh()->ended_at->toDateString());
            $destination = StudentEnrollment::query()->where('student_id', $entry->student_id)->where('school_id', self::ESCOLA_A2)->sole();
            $this->assertSame('2027-05-20', $destination->started_at->toDateString());
            $this->assertSame('2027-06-07', $this->allocations($destination)->sole()->valid_from);
            $destination->update(['school_class_id' => $b->id]);
            $log = AuditLog::query()->where('action', 'enrollment.internal_transfer_linked')->where('auditable_id', $destination->id)->sole();
            $this->assertSame('2027-05-20', $log->after['transfer_date']);
            $data = app(CensusAgeGradeUniverse::class)->forYear($year);
            $this->assertSame(2, $data['total']);
            $this->assertSame(1, $data['eligible']);
            $this->assertSame(1, $data['reasons']['serie_nao_comprovada']);

            $token = $this->token($restore);
            $movement->deleteRegistration($token, (string) $token->row_token, 'Arquivamento fictício por erro', $this->auditFixtureUser->id);
            // O serviço arquiva também a pessoa se não há outro vínculo; a
            // correção administrativa exige que o pai esteja ativo.
            $restore->student()->withTrashed()->firstOrFail()->restoreWithReason('Restaurar pessoa fictícia', $this->auditFixtureUser->id);
            $this->travelTo(Carbon::parse('2027-06-08 10:00:00'));
            $archived = $this->token($restore);
            app(EnrollmentAdministrativeCorrection::class)->restore($archived, (string) $archived->row_token, 'Correção de arquivamento fictício', $this->auditFixtureUser->id);
            $this->assertCount(2, $this->allocations($restore));
            $this->assertSame('2027-06-07', $this->allocations($restore)->firstWhere('source', EnrollmentAllocationHistory::DEPLOYMENT)->valid_until);
            $this->assertSame('2027-06-08', $this->allocations($restore)->firstWhere('source', 'restauracao')->valid_from);
        });
    }

    public function test_transferencia_na_fronteira_e_depois_e_alteracao_de_tipo_em_lote(): void
    {
        $this->travelTo(Carbon::parse('2027-05-20 10:00:00'));
        $ids = $this->tenant(function (): array {
            $year = $this->year();
            $origin = $this->room($year, self::ESCOLA_A1, 'Origem', 14);
            $destination = $this->room($year, self::ESCOLA_A2, 'Destino', 15);
            SchoolClassCensus::query()->findOrFail($origin->id)->update(['class_type' => 9]);
            $on = $this->entry($origin);
            $after = $this->entry($origin);
            $stay = $this->entry($origin);
            EnrollmentAllocationHistory::seedCurrent();

            $move = app(EnrollmentMovementService::class);
            $this->travelTo(Carbon::parse('2027-05-26 10:00:00'));
            $token = $this->token($on);
            $move->transfer($token, (string) $token->row_token, self::ESCOLA_A2, '2027-05-26');
            $new = StudentEnrollment::query()->where('student_id', $on->student_id)->where('school_id', self::ESCOLA_A2)->sole();
            $new->update(['school_class_id' => $destination->id]);
            $this->assertSame('2027-05-26', $this->allocations($on)->sole()->valid_until);
            $this->assertSame('2027-05-26', $this->allocations($new)->firstWhere('valid_until', null)->valid_from);

            $this->travelTo(Carbon::parse('2027-06-01 10:00:00'));
            $token = $this->token($after);
            $move->transfer($token, (string) $token->row_token, self::ESCOLA_A2, '2027-06-01');
            $this->assertSame('2027-06-01', $this->allocations($after)->sole()->valid_until);
            $data = app(CensusAgeGradeUniverse::class)->forYear($year);
            $this->assertSame(3, $data['total']);
            $this->assertSame(3, $data['eligible']);
            $this->assertSame(2, $data['distorted']);
            $this->assertSame(0, $data['unclassified']);

            return [$year->id, $origin->id, $stay->id];
        });
        $this->login('school_secretary');
        $this->post('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/censo/turmas/lote', [
            'ano' => $ids[0], 'turmas' => [$ids[1]], 'class_type' => '6',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($ids): void {
            $entry = StudentEnrollment::query()->findOrFail($ids[2]);
            $rows = $this->allocations($entry);
            $this->assertCount(2, $rows);
            $this->assertSame(9, (int) $rows->firstWhere('source', EnrollmentAllocationHistory::DEPLOYMENT)->class_type);
            $this->assertSame('2027-06-01', $rows->firstWhere('source', EnrollmentAllocationHistory::DEPLOYMENT)->valid_until);
            $this->assertSame(6, (int) $rows->firstWhere('valid_until', null)->class_type);
            $this->assertSame('censo', $rows->firstWhere('valid_until', null)->source);
            $data = app(CensusAgeGradeUniverse::class)->forYear(SchoolYear::query()->findOrFail($ids[0]));
            $this->assertSame(3, $data['eligible']);
            $this->assertSame(2, $data['distorted']);
        });
    }

    public function test_concorrencia_exclusao_de_intervalos_escopo_e_imutabilidade_no_postgres(): void
    {
        $this->tenant(function (): void {
            $year = $this->year();
            $entry = $this->entry($this->room($year, self::ESCOLA_A1, 'Origem', 14));
            $other = $this->room($year, self::ESCOLA_A2, 'Outra escola', 15);
            $db = DB::connection('tenant');
            $values = ['id' => (string) Str::uuid(), 'enrollment_id' => $entry->id,
                'school_id' => $entry->school_id, 'school_year_id' => $year->id, 'school_class_id' => $entry->school_class_id,
                'valid_from' => '2027-04-01', 'valid_until' => '2027-06-01', 'recorded_at' => now(),
                'recorded_by' => $this->auditFixtureUser->id, 'source' => 'ingresso', 'reason' => 'Teste fictício'];
            config()->set('database.connections.allocation_concurrent', $db->getConfig());
            DB::purge('allocation_concurrent');
            $second = DB::connection('allocation_concurrent');
            try {
                $second->statement("SET lock_timeout = '150ms'");
                $db->beginTransaction();
                $db->table(EnrollmentAllocationHistory::TABLE)->insert($values);
                $overlap = [...$values, 'id' => (string) Str::uuid(), 'valid_from' => '2027-05-01', 'valid_until' => '2027-07-01'];
                $this->denied(fn () => $second->table(EnrollmentAllocationHistory::TABLE)->insert($overlap), '55P03');
                $db->commit();
                $this->denied(fn () => $second->table(EnrollmentAllocationHistory::TABLE)->insert($overlap), '23P01');
                $adjacent = [...$values, 'id' => (string) Str::uuid(), 'valid_from' => '2027-06-01', 'valid_until' => null];
                $second->table(EnrollmentAllocationHistory::TABLE)->insert($adjacent);
                $this->denied(fn () => $second->table(EnrollmentAllocationHistory::TABLE)->insert([...$adjacent, 'id' => (string) Str::uuid()]), ['23505', '23P01']);
                $this->denied(fn () => $second->table(EnrollmentAllocationHistory::TABLE)->insert([...$values, 'id' => (string) Str::uuid(), 'school_class_id' => $other->id, 'valid_from' => '2027-01-01', 'valid_until' => '2027-02-01']), '23503');
                $this->denied(fn () => $second->table(EnrollmentAllocationHistory::TABLE)->where('id', $values['id'])->update(['valid_until' => '2027-05-01']), '23514');
                $this->denied(fn () => $second->table(EnrollmentAllocationHistory::TABLE)->where('id', $adjacent['id'])->update(['inep_stage_code' => 15, 'valid_until' => '2027-07-01']), '23514');
                $second->table(EnrollmentAllocationHistory::TABLE)->where('id', $adjacent['id'])->update(['valid_until' => '2027-06-01']);
                $this->assertSame(2, $this->allocations($entry)->count());
            } finally {
                if ($db->transactionLevel() > 0) {
                    $db->rollBack();
                }
                DB::purge('allocation_concurrent');
            }
        });
    }

    private function denied(callable $operation, string|array $states): void
    {
        try {
            $operation();
            $this->fail('Operação incompatível aceita.');
        } catch (QueryException $exception) {
            $this->assertContains($exception->getCode(), (array) $states);
        }
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function year(int $year = 2027): SchoolYear
    {
        return SchoolYear::query()->create(['id' => (string) Str::uuid(), 'year' => $year,
            'start_date' => $year.'-02-01', 'end_date' => $year.'-12-17', 'status' => 'active']);
    }

    private function room(SchoolYear $year, string $school, string $name, int $code): SchoolClass
    {
        $class = SchoolClass::query()->create(['id' => (string) Str::uuid(), 'school_id' => $school,
            'school_year_id' => $year->id, 'name' => $name, 'stage' => 'Ensino Fundamental',
            'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
        SchoolClassCensus::query()->create(['school_class_id' => $class->id, 'inep_stage_code' => $code, 'class_type' => 6]);

        return $class;
    }

    private function entry(SchoolClass $class): StudentEnrollment
    {
        $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno fictício '.Str::ucfirst(collect(range(1, 8))->map(fn (): string => chr(random_int(97, 122)))->implode('')), 'birth_date' => '2020-02-01']);

        return StudentEnrollment::query()->create(['id' => (string) Str::uuid(), 'student_id' => $student->id,
            'school_id' => $class->school_id, 'school_year_id' => $class->school_year_id, 'school_class_id' => $class->id,
            'started_at' => '2027-02-01', 'status' => 'active']);
    }

    private function allocations(StudentEnrollment $entry): Collection
    {
        return DB::connection('tenant')->table(EnrollmentAllocationHistory::TABLE)->where('enrollment_id', $entry->id)->get();
    }

    private function token(StudentEnrollment $entry): StudentEnrollment
    {
        return StudentEnrollment::withTrashed()->selectRaw('student_enrollments.*, xmin::text AS row_token')->findOrFail($entry->id);
    }

    private function payload(string $entryId, string $classId, int $code): array
    {
        return $this->tenant(function () use ($entryId, $classId, $code): array {
            $entry = $this->token(StudentEnrollment::query()->findOrFail($entryId));
            $student = Student::query()->selectRaw('students.*, xmin::text AS row_token')->findOrFail($entry->student_id);

            return ['full_name' => $student->full_name, 'birth_date' => $student->birth_date->toDateString(),
                'enrollment_id' => $entryId, 'school_class_id' => $classId, 'inep_stage_code' => $code,
                'versao' => (string) $student->row_token, 'versao_matricula' => (string) $entry->row_token];
        });
    }

    private function login(string $role): User
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, [self::ESCOLA_A1]);
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])
            ->assertRedirect()->assertSessionHasNoErrors();

        return $user;
    }
}
