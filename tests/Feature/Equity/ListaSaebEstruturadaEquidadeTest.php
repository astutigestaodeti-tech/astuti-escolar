<?php

namespace Tests\Feature\Equity;

use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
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

final class ListaSaebEstruturadaEquidadeTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private const URL = '/m/municipio-a/equidade-vaar';

    private function login(string $role, array $schools = []): void
    {
        $user = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
    }

    private function turma(SchoolYear $ano, string $escola, string $nome, ?int $etapa): SchoolClass
    {
        $turma = SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $ano->id,
            'name' => $nome, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
            'shift' => 'Manhã', 'status' => 'active',
        ]);
        if ($etapa !== null) {
            SchoolClassCensus::query()->create([
                'school_class_id' => $turma->id, 'inep_stage_code' => $etapa, 'class_type' => 6,
            ]);
        }

        return $turma;
    }

    private function faltas(SchoolClass $turma, array $alunos): void
    {
        // A chamada posterior ao corte não pode entrar na quantidade de faltas.
        $sessions = [];
        foreach (['2027-10-14', '2027-10-16'] as $data) {
            $sessions[] = AttendanceSession::query()->create([
                'id' => (string) Str::uuid(), 'school_class_id' => $turma->id,
                'attendance_date' => $data, 'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id,
            ]);
        }
        foreach ($alunos as $nome => $etapa) {
            $aluno = Student::query()->create([
                'id' => (string) Str::uuid(), 'full_name' => $nome,
                'race_color' => 'parda', 'sex' => 'female', 'residence_zone' => 'urban',
            ]);
            StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $aluno->id,
                'school_id' => $turma->school_id, 'school_year_id' => $turma->school_year_id,
                'school_class_id' => $turma->id, 'status' => 'active', 'inep_stage_code' => $etapa,
            ]);
            foreach ($sessions as $session) {
                AttendanceMark::query()->create([
                    'id' => (string) Str::uuid(), 'attendance_session_id' => $session->id,
                    'student_id' => $aluno->id, 'status' => 'absent',
                ]);
            }
        }
    }

    public function test_lista_usa_etapas_estruturadas_e_corte_sem_ampliar_escopo(): void
    {
        $this->travelTo(Carbon::parse('2027-10-15 15:00:00'));
        try {
            app(TenantContext::class)->runFor($this->municipioA, function (): void {
                $ano = SchoolYear::query()->create([
                    'id' => (string) Str::uuid(), 'year' => 2027,
                    'start_date' => '2027-02-01', 'end_date' => '2027-12-15', 'status' => 'active',
                ]);
                $this->faltas($this->turma($ano, self::ESCOLA_A1, '5º Ano Enganoso', 16), ['Fictício Série Errada' => 18]);
                $this->faltas($this->turma($ano, self::ESCOLA_A1, 'Turma Azul', 41), ['Fictício Nono' => null]);
                $this->faltas($this->turma($ano, self::ESCOLA_A1, '9º Ano Sem Censo', null), ['Fictício Sem Censo' => 41]);
                $this->turma($ano, self::ESCOLA_A1, 'Turma Vazia Sem Censo', null);
                $this->faltas($this->turma($ano, self::ESCOLA_A1, '5º Ano Multi', 22), [
                    'Fictício Multi Elegível' => 15,
                    'Fictício Multi Outra Série' => 16,
                    'Fictício Multi Sem Série' => null,
                    'Fictício Multi Código Genérico' => 22,
                ]);
                $this->faltas($this->turma($ano, self::ESCOLA_A2, 'Turma Verde', 18), ['Fictício Outra Escola' => null]);
                $this->turma($ano, self::ESCOLA_A2, 'Outra Turma Sem Censo', null);
            });

            $this->login('municipal_manager');
            $response = $this->get(self::URL.'?ano=2027')->assertOk()
                ->assertSee('Corte: ano letivo 2027, chamadas até 15/10/2027')
                ->assertSee('Turmas sem etapa cadastrada: <strong>3</strong>', false);
            $dados = $response->viewData('data');
            $this->assertSame(3, $dados['saebSemEtapa']);
            $this->assertSame('2027-10-15', $dados['saebCorte']);
            $this->assertEqualsCanonicalizing(['Fictício Nono', 'Fictício Multi Elegível', 'Fictício Outra Escola'], $dados['saeb']->pluck('name')->all());
            foreach ($dados['saeb'] as $linha) {
                $this->assertSame(['name', 'school', 'class', 'absences', 'attendance'], array_keys($linha));
                $this->assertSame(1, $linha['absences']);
            }
            $response->assertDontSee('Fictício Série Errada')->assertDontSee('Fictício Sem Censo')
                ->assertDontSee('Fictício Multi Outra Série')->assertDontSee('Fictício Multi Sem Série')
                ->assertDontSee('Fictício Multi Código Genérico');

            $this->login('school_director', [self::ESCOLA_A1]);
            $escola = $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/equidade-vaar?ano=2027')->assertOk();
            $this->assertSame(2, $escola->viewData('data')['saebSemEtapa']);
            $this->assertEqualsCanonicalizing(['Fictício Nono', 'Fictício Multi Elegível'], $escola->viewData('data')['saeb']->pluck('name')->all());
            $escola->assertDontSee('Fictício Outra Escola');
            $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A2.'/equidade-vaar?ano=2027')->assertForbidden();
        } finally {
            $this->travelBack();
        }
    }
}
