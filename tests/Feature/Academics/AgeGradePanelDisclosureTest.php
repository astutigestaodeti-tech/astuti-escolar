<?php

namespace Tests\Feature\Academics;

use App\Academics\PedagogicalPanel;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class AgeGradePanelDisclosureTest extends TwoMunicipalityTestCase
{
    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_rede_protegida_nos_dois_universos_e_rota_escolar_preserva_autorizacoes(): void
    {
        $this->travelTo(Carbon::parse('2027-02-01 10:00:00'));
        $yearId = $this->tenant(function (): string {
            $year = SchoolYear::query()->create(['id' => Str::uuid()->toString(), 'year' => 2027,
                'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active']);
            $this->room($year, self::ESCOLA_A1, 'A', 3, 10);
            $this->room($year, self::ESCOLA_A2, 'B', 18, 10);

            return $year->id;
        });
        $this->travelTo(Carbon::parse('2027-06-01 10:00:00'));
        $this->tenant(function () use ($yearId): void {
            $raw = app(PedagogicalPanel::class)->forYear(SchoolYear::query()->findOrFail($yearId));
            $this->assertSame(21, $raw['distorted']);
            $this->assertSame(41, $raw['eligible']);
            $this->assertSame(41, $raw['census_universe']['total']);
            $this->assertSame(21, $raw['census_universe']['distorted']);
        });

        $this->login('municipal_manager');
        $network = $this->get('/m/municipio-a/gestao-pedagogica?ano='.$yearId.'&nominal=1');
        $network->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('menos de 5 de 13')->assertSee('Suprimido de 28')
            ->assertSee('21 de 41')->assertSee('51,2%')->assertSee('0 fora do cálculo')
            ->assertDontSee('3 de 13')->assertDontSee('18 de 28')
            ->assertDontSee('Nome fictício A 1')->assertDontSee('Nome fictício B 1')
            ->assertDontSee('2019-01-01')->assertDontSee('01/01/2019')->assertDontSee('Lista nominal de distorção');
        $network->assertViewHas('data', function (array $data): bool {
            $units = collect($data['schools'])->keyBy('school.id');
            $historic = collect($data['census_universe']['schools'])->keyBy('school.id');
            $this->assertSame('menos de 5', $units[self::ESCOLA_A1]['distorted']);
            $this->assertSame('Suprimido', $units[self::ESCOLA_A2]['distorted']);
            $this->assertSame('menos de 5', $units[self::ESCOLA_A1]['classes'][0]['distorted']);
            $this->assertSame('Suprimido', $units[self::ESCOLA_A2]['classes'][0]['distorted']);
            $this->assertSame('menos de 5', $historic[self::ESCOLA_A1]['distorted']);
            $this->assertSame('Suprimido', $historic[self::ESCOLA_A2]['distorted']);
            $this->assertSame(0, $data['unclassified']);
            $this->assertSame([], $units[self::ESCOLA_A1]['classes'][0]['names']);
            $this->assertSame([], $units[self::ESCOLA_A2]['classes'][0]['names']);
            $this->assertSame(41, $data['total']);
            $this->assertSame(41, $data['census_universe']['total']);

            return true;
        });

        $schoolUrl = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/gestao-pedagogica?ano='.$yearId.'&nominal=1';
        // Decisão expressa: gestão municipal autorizada na rota escolar
        // continua com números exatos e nominal, sem mudar gates.
        $this->get($schoolUrl)->assertOk()->assertSee('3 de 13')->assertSee('23,1%')
            ->assertSee('Nome fictício A 1')->assertDontSee('Nome fictício B 1');

        $this->login('school_director', [self::ESCOLA_A1]);
        $this->get($schoolUrl)->assertOk()->assertSee('3 de 13')->assertSee('23,1%')
            ->assertSee('Nome fictício A 1')->assertDontSee('Nome fictício B 1');
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A2.'/gestao-pedagogica?ano='.$yearId.'&nominal=1')->assertForbidden();
        $this->get('/m/municipio-a/gestao-pedagogica?ano='.$yearId)->assertForbidden();
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function room(SchoolYear $year, string $school, string $suffix, int $distorted, int $adequate): void
    {
        $class = SchoolClass::query()->create(['id' => Str::uuid()->toString(), 'school_id' => $school,
            'school_year_id' => $year->id, 'name' => 'Turma fictícia '.$suffix, 'stage' => 'Ensino Fundamental',
            'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
        SchoolClassCensus::query()->create(['school_class_id' => $class->id, 'inep_stage_code' => 14, 'class_type' => 6]);
        for ($i = 1; $i <= $distorted + $adequate; $i++) {
            $student = Student::query()->create(['id' => Str::uuid()->toString(),
                'full_name' => 'Nome fictício '.$suffix.' '.$i, 'birth_date' => $i <= $distorted ? '2019-01-01' : '2021-02-01']);
            StudentEnrollment::query()->create(['id' => Str::uuid()->toString(), 'student_id' => $student->id,
                'school_id' => $school, 'school_year_id' => $year->id, 'school_class_id' => $class->id,
                'status' => 'active', 'started_at' => '2027-02-01']);
        }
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
