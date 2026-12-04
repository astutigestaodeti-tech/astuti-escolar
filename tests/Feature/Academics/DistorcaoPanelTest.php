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

class DistorcaoPanelTest extends TwoMunicipalityTestCase
{
    public function test_painel_reconcilia_classificacao_e_motivos_sem_expor_nominal_na_rede(): void
    {
        $this->travelTo(Carbon::parse('2027-04-15 10:00:00'));
        try {
            $yearId = app(TenantContext::class)->runFor($this->municipioA, function (): string {
                $year = SchoolYear::query()->create([
                    'id' => Str::uuid()->toString(), 'year' => 2027, 'start_date' => '2027-02-08',
                    'end_date' => '2027-12-18', 'status' => 'active',
                ]);
                $regular = $this->makeClass($year, '1º Ano Fictício', 14);
                $multi = $this->makeClass($year, 'Multisseriada Fictícia', 22);
                $medium = $this->makeClass($year, 'Ensino Médio Fictício', 25);
                $infant = $this->makeClass($year, 'Infantil Fictícia', 1);
                $eja = $this->makeClass($year, 'EJA Fictícia', 69);
                $unknown = $this->makeClass($year, '9º Ano Fictício sem código', null);
                $this->enroll($regular, 'Aluno Limite Fictício', '2020-02-08');
                $this->enroll($regular, 'Aluno Aniversário Posterior Fictício', '2020-02-09');
                $this->enroll($regular, 'Aluno Sem Nascimento Fictício', null);
                $this->enroll($multi, 'Aluno Multi Classificado Fictício', '2019-02-08', 15);
                $this->enroll($multi, 'Aluno Multi Sem Código Fictício', '2019-02-08');
                $this->enroll($medium, 'Aluno Médio Fictício', '2011-02-08');
                $this->enroll($infant, 'Aluno Infantil Fictício', '2019-02-08');
                $this->enroll($eja, 'Aluno EJA Fictício', '2000-02-08');
                $this->enroll($unknown, 'Aluno Sem Etapa Fictício', '2000-02-08');

                $data = app(PedagogicalPanel::class)->forYear($year);
                $this->assertSame('2027-02-08', $data['age_reference']->toDateString());
                $this->assertSame(4, $data['eligible']);
                $this->assertSame(3, $data['distorted']);
                $this->assertSame(5, $data['unclassified']);
                $this->assertSame(5, array_sum($data['reasons']));
                foreach (['nascimento_ausente', 'etapa_individual_ausente', 'etapa_ausente', 'infantil', 'eja'] as $reason) {
                    $this->assertSame(1, $data['reasons'][$reason]);
                }
                $unit = collect($data['schools'])->first(fn ($item) => $item['school']->id === self::ESCOLA_A1);
                $this->assertSame($data['reasons'], $unit['reasons']);
                $rows = collect($unit['classes'])->keyBy('class.id');
                $this->assertSame(1, $rows[$multi->id]['eligible']);
                $this->assertSame(1, $rows[$multi->id]['unclassified']);
                $this->assertSame(0, $rows[$unknown->id]['eligible']);
                $this->assertSame(0, $rows[$unknown->id]['distorted']);
                $this->assertSame([], $rows[$regular->id]['names']);

                return $year->id;
            });

            $this->login('municipal_manager');
            $this->get('/m/municipio-a/gestao-pedagogica?ano='.$yearId.'&nominal=1')->assertOk()
                ->assertSee('Distorção idade-série - estimativa interna')->assertSee('08/02/2027')
                ->assertDontSee('75,0%')->assertSee('Percentual suprimido')
                ->assertSee('Nascimento ausente: menos de 5')->assertSee('Etapa sem código válido: menos de 5')
                ->assertSee('Série individual a confirmar: menos de 5')->assertSee('Educação Infantil: menos de 5')->assertSee('EJA: menos de 5')
                ->assertDontSee('Aluno Limite Fictício')->assertDontSee('Aluno Sem Etapa Fictício');

            $this->login('school_director', [self::ESCOLA_A1]);
            $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/gestao-pedagogica?ano='.$yearId.'&nominal=1')->assertOk()
                ->assertSee('Aluno Limite Fictício')->assertSee('Aluno Multi Classificado Fictício')->assertSee('Aluno Médio Fictício')
                ->assertDontSee('Aluno Aniversário Posterior Fictício')->assertDontSee('Aluno Sem Nascimento Fictício')
                ->assertDontSee('Aluno Multi Sem Código Fictício')->assertDontSee('Aluno Sem Etapa Fictício');
        } finally {
            $this->travelBack();
        }
    }

    private function makeClass(SchoolYear $year, string $name, ?int $code): SchoolClass
    {
        $class = SchoolClass::query()->create([
            'id' => Str::uuid()->toString(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
            'name' => $name, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
        if ($code !== null) {
            SchoolClassCensus::query()->create([
                'school_class_id' => $class->id, 'inep_stage_code' => $code, 'mediation' => 1, 'class_type' => 6,
            ]);
        }

        return $class;
    }

    private function enroll(SchoolClass $class, string $name, ?string $birth, ?int $code = null): void
    {
        $student = Student::query()->create(['id' => Str::uuid()->toString(), 'full_name' => $name, 'birth_date' => $birth]);
        StudentEnrollment::query()->create([
            'id' => Str::uuid()->toString(), 'student_id' => $student->id, 'school_id' => $class->school_id,
            'school_year_id' => $class->school_year_id, 'school_class_id' => $class->id, 'status' => 'active',
            'started_at' => '2027-02-08', 'inep_stage_code' => $code,
        ]);
    }

    private function login(string $role, array $schools = []): void
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('astuti.two_factor.user_id', $user->id);
    }
}
