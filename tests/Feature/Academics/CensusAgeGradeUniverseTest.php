<?php

namespace Tests\Feature\Academics;

use App\Academics\CensusAgeGradeUniverse;
use App\Academics\PedagogicalPanel;
use App\Audit\AuditTrail;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Security\Totp;
use App\Services\EnrollmentMovementService;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class CensusAgeGradeUniverseTest extends TwoMunicipalityTestCase
{
    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_universo_por_data_transferencias_saidas_ingressos_e_anos_sem_duplicar(): void
    {
        $this->travelTo(Carbon::parse('2027-02-01 10:00:00'));
        $yearId = $this->tenant(function (): string {
            $year = $this->year(2027);
            $a = $this->room($year, self::ESCOLA_A1, 'Origem fictícia', 14);
            $b = $this->room($year, self::ESCOLA_A2, 'Destino fictício', 15);
            $before = $this->entry($this->person('Transferido antes'), $a);
            $on = $this->entry($this->person('Transferido no dia'), $a);
            $after = $this->entry($this->person('Transferido depois'), $a);
            $left = $this->entry($this->person('Saída anterior'), $a);
            $this->entry($this->person('Sem início'), $a, null);

            $universe = app(CensusAgeGradeUniverse::class);
            $this->assertSame('2027-05-26', $universe::dataReferenciaCenso(2027)->toDateString());
            $this->assertSame('2028-05-31', $universe::dataReferenciaCenso(2028)->toDateString());
            $this->assertFalse($universe->forYear($year)['available']);

            $this->travelTo(Carbon::parse('2027-05-20 10:00:00'));
            $this->transfer($before, $b, '2027-05-20');
            $left->update(['status' => 'left_network', 'ended_at' => '2027-05-20']);
            $this->travelTo(Carbon::parse('2027-05-26 10:00:00'));
            $this->transfer($on, $b, '2027-05-26');
            $this->travelTo(Carbon::parse('2027-06-01 10:00:00'));
            $this->transfer($after, $b, '2027-06-01');
            $this->entry($this->person('Ingresso posterior'), $b, '2027-06-01');

            $historical = $universe->forYear($year);
            $this->assertCounts($historical, 4, 3, 1, 1);
            $this->assertSame(1, $historical['reasons']['inicio_ausente']);
            $this->assertCounts($universe->forYear($year, School::query()->findOrFail(self::ESCOLA_A1)), 2, 1, 1, 1);
            $this->assertCounts($universe->forYear($year, School::query()->findOrFail(self::ESCOLA_A2)), 2, 2, 0, 0);
            $panel = app(PedagogicalPanel::class)->forYear($year);
            $this->assertSame(5, $panel['eligible']);
            $this->assertSame($historical['total'], $panel['census_universe']['total']);

            $this->travelTo(Carbon::parse('2028-02-01 10:00:00'));
            $next = $this->year(2028);
            $nextRoom = $this->room($next, self::ESCOLA_A1, 'Turma do outro ano', 15);
            $this->entry($before->student, $nextRoom, '2028-02-01');
            $this->travelTo(Carbon::parse('2028-06-01 10:00:00'));
            $this->assertCounts($universe->forYear($next), 1, 1, 1, 0);
            $this->assertCounts($universe->forYear($year), 4, 3, 1, 1);

            return $year->id;
        });
        $this->login('municipal_manager');
        $this->get('/m/municipio-a/gestao-pedagogica?ano='.$yearId.'&nominal=1')->assertOk()
            ->assertSee('Visão operacional')->assertSee('estimativa na referência do Censo')
            ->assertSee('26/05/2027')->assertDontSee('4 = 3 classificados + 1 fora do cálculo')
            ->assertSee('menos de 5 = menos de 5 classificados + menos de 5 fora do cálculo')
            ->assertSee('Sem data de início: menos de 5')->assertDontSee('Transferido antes')->assertDontSee('Transferido depois');
    }

    public function test_trocas_e_auditoria_legada_e_nova_impedem_classificacao_somente_apos_referencia(): void
    {
        $this->travelTo(Carbon::parse('2027-02-01 10:00:00'));
        $this->tenant(function (): void {
            $year = $this->year(2027);
            $regular = $this->room($year, self::ESCOLA_A1, 'Regular', 14);
            $other = $this->room($year, self::ESCOLA_A1, 'Outra regular', 15);
            $multi = $this->room($year, self::ESCOLA_A1, 'Multi', 22);
            $changedCode = $this->room($year, self::ESCOLA_A1, 'Código alterado', 14);
            $changedType = $this->room($year, self::ESCOLA_A1, 'Tipo alterado', 14);
            $legacy = $this->room($year, self::ESCOLA_A1, 'Censo legado', 14);
            $schedule = $this->room($year, self::ESCOLA_A1, 'Apenas horário', 14);
            $classBefore = $this->entry($this->person('Troca antes'), $regular);
            $classAfter = $this->entry($this->person('Troca depois'), $regular);
            $stageBefore = $this->entry($this->person('Etapa antes'), $multi, code: 14);
            $stageAfter = $this->entry($this->person('Etapa depois'), $multi, code: 14);
            $legacyStage = $this->entry($this->person('Etapa legada'), $multi, code: 14);
            $this->entry($this->person('Censo código'), $changedCode);
            $this->entry($this->person('Censo tipo'), $changedType);
            $this->entry($this->person('Censo antigo'), $legacy);
            $this->entry($this->person('Horário'), $schedule);

            $this->travelTo(Carbon::parse('2027-05-20 10:00:00'));
            $classBefore->update(['school_class_id' => $other->id]);
            $stageBefore->update(['inep_stage_code' => 15]);

            $this->travelTo(Carbon::parse('2027-06-01 10:00:00'));
            $classAfter->update(['school_class_id' => $other->id]);
            $stageAfter->update(['inep_stage_code' => 15]);
            $stageLog = AuditLog::query()->where('auditable_id', $stageAfter->id)->where('action', 'updated')->sole();
            $this->assertSame(14, (int) $stageLog->before['inep_stage_code']);
            $this->assertSame(15, (int) $stageLog->after['inep_stage_code']);
            app(AuditTrail::class)->record('tenant', 'enrollment.inep_stage.changed', StudentEnrollment::class, $legacyStage->id);

            $this->censusChange($changedCode, ['inep_stage_code' => 15]);
            $this->censusChange($changedType, ['class_type' => 9]);
            $this->censusChange($schedule, ['schedule_monday' => '07:00-11:00']);
            app(AuditTrail::class)->record('tenant', 'class_census.updated', SchoolClass::class, $legacy->id, [], []);
            $codeLog = AuditLog::query()->where('auditable_type', SchoolClassCensus::class)->where('auditable_id', $changedCode->id)->sole();
            $this->assertSame(['inep_stage_code' => 14], $codeLog->before);
            $this->assertSame(['inep_stage_code' => 15], $codeLog->after);
            $typeLog = AuditLog::query()->where('auditable_type', SchoolClassCensus::class)->where('auditable_id', $changedType->id)->sole();
            $this->assertSame(['class_type' => 6], $typeLog->before);
            $this->assertSame(['class_type' => 9], $typeLog->after);

            $data = app(CensusAgeGradeUniverse::class)->forYear($year);
            $this->assertCounts($data, 9, 3, 1, 6);
            $this->assertSame(6, $data['reasons']['serie_nao_comprovada']);
        });
    }

    public function test_fluxo_real_do_censo_audita_somente_etapa_e_tipo(): void
    {
        $this->travelTo(Carbon::parse('2027-05-20 10:00:00'));
        $ids = $this->tenant(function (): array {
            $year = $this->year(2027);
            $class = $this->room($year, self::ESCOLA_A1, '3º Ano fictício', 16);
            $this->entry($this->person('Aluno cadastrado'), $class, '2027-02-01');

            return [$year->id, $class->id];
        });
        $this->travelTo(Carbon::parse('2027-06-01 10:00:00'));
        $this->login('school_secretary', [self::ESCOLA_A1]);
        $this->put('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$ids[1].'/censo', [
            'class_type' => '6', 'mediation' => '1', 'inep_stage_code' => '17', 'special_class' => 'nao',
            'differentiated_location' => '0', 'organization' => '1', 'alternance' => 'nao', 'bilingual_deaf' => 'nao',
            'curricular_areas' => ['3', '5', '6', '10', '11', '12', '13'],
            'horario' => ['monday' => ['inicio' => '07:00', 'fim' => '11:30']],
        ])->assertRedirect('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/censo/turmas')->assertSessionHasNoErrors();

        $this->tenant(function () use ($ids): void {
            $log = AuditLog::query()->where('action', 'class_census.updated')->where('auditable_id', $ids[1])->sole();
            $this->assertSame(SchoolClassCensus::class, $log->auditable_type);
            $this->assertSame(['inep_stage_code' => 16], $log->before);
            $this->assertSame(['inep_stage_code' => 17], $log->after);
            $data = app(CensusAgeGradeUniverse::class)->forYear(SchoolYear::query()->findOrFail($ids[0]));
            $this->assertCounts($data, 1, 0, 0, 1);
            $this->assertSame(1, $data['reasons']['serie_nao_comprovada']);
        });
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function year(int $year): SchoolYear
    {
        return SchoolYear::query()->create(['id' => Str::uuid()->toString(), 'year' => $year,
            'start_date' => $year.'-02-01', 'end_date' => $year.'-12-17', 'status' => 'active']);
    }

    private function room(SchoolYear $year, string $school, string $name, int $code): SchoolClass
    {
        $class = SchoolClass::query()->create(['id' => Str::uuid()->toString(), 'school_id' => $school,
            'school_year_id' => $year->id, 'name' => $name, 'stage' => 'Ensino Fundamental',
            'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
        SchoolClassCensus::query()->create(['school_class_id' => $class->id, 'inep_stage_code' => $code, 'class_type' => 6]);

        return $class;
    }

    private function person(string $name): Student
    {
        return Student::query()->create(['id' => Str::uuid()->toString(), 'full_name' => $name.' fictício', 'birth_date' => '2020-02-01']);
    }

    private function entry(Student $student, SchoolClass $class, ?string $start = '2027-02-01', ?int $code = null): StudentEnrollment
    {
        return StudentEnrollment::query()->create(['id' => Str::uuid()->toString(), 'student_id' => $student->id,
            'school_id' => $class->school_id, 'school_year_id' => $class->school_year_id, 'school_class_id' => $class->id,
            'status' => 'active', 'started_at' => $start, 'inep_stage_code' => $code]);
    }

    private function transfer(StudentEnrollment $source, SchoolClass $destination, string $date): void
    {
        $entry = StudentEnrollment::query()->selectRaw('student_enrollments.*, xmin::text AS row_token')->findOrFail($source->id);
        app(EnrollmentMovementService::class)->transfer($entry, (string) $entry->row_token, $destination->school_id, $date);
        StudentEnrollment::query()->where('student_id', $source->student_id)->where('school_year_id', $source->school_year_id)
            ->where('status', 'active')->sole()->update(['school_class_id' => $destination->id]);
    }

    private function censusChange(SchoolClass $class, array $values): void
    {
        $census = SchoolClassCensus::query()->findOrFail($class->id);
        $before = $census->only(array_keys($values));
        $census->update($values);
        app(AuditTrail::class)->record('tenant', 'class_census.updated', SchoolClassCensus::class, $class->id, $before, $values);
    }

    private function assertCounts(array $data, int $total, int $classified, int $distorted, int $outside): void
    {
        $this->assertTrue($data['available']);
        $this->assertSame($total, $data['total']);
        $this->assertSame($classified, $data['eligible']);
        $this->assertSame($distorted, $data['distorted']);
        $this->assertSame($outside, $data['unclassified']);
        $this->assertSame($outside, array_sum($data['reasons']));
        $this->assertSame($total, $classified + $outside);
    }

    private function login(string $role, array $schools = []): void
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])
            ->assertRedirect()->assertSessionHasNoErrors();
    }
}
