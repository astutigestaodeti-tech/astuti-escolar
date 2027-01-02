<?php

namespace Tests\Feature\Academics;

use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\PresenceRegistration;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\TwoMunicipalityTestCase;

class AnnualHistoricalConsultationTest extends TwoMunicipalityTestCase
{
    private const PRESENCE = '/m/municipio-a/sistema-presenca';

    private const REPORT = '/m/municipio-a/relatorio-mensal-secretaria';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $this->travelTo(Carbon::parse('2028-04-15 10:00:00'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_presenca_consulta_ano_anterior_sem_escrita_e_preserva_periodo_e_filtros(): void
    {
        [$past, $current, $previous, $planned, $student] = $this->tenant(function (): array {
            $past = $this->year(2026, 'active', '2026-02-01', '2026-12-18');
            $student = $this->attendance($past, 'Aluno Fictício Histórico', '2026-02-10', 'present');
            $past->update(['status' => 'completed']);
            $previous = $this->year(2027, 'active', '2027-02-01', '2027-12-18');
            $current = $this->year(2028, 'active', '2028-02-01', '2028-12-18');
            $this->attendance($current, 'Aluno Fictício Vigente', '2028-02-10', 'absent');
            $planned = $this->year(2029, 'planned', '2029-02-01', '2029-12-18');

            return [$past, $current, $previous, $planned, $student];
        });
        $this->login('municipal_manager');
        $network = $this->get(self::PRESENCE.'?ano='.$past->id.'&periodo=1')->assertOk()
            ->assertSee('Ano encerrado (consulta)')->assertSee('Calendário terminado, falta encerrar o ano')
            ->assertSee('Em preparação, as aulas ainda não começaram')->assertSee('Ano em aulas')
            ->assertSee('1 aluno na rede.')
            ->assertDontSee('Aluno Fictício Histórico')->assertDontSee('Aluno Fictício Vigente');
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/sistema-presenca';
        $network->assertSee($url.'?periodo=1&amp;ano='.$past->id, false);
        $this->dumpPage('presenca_rede_historica', $network);

        $this->login('school_secretary', [self::ESCOLA_A1]);
        $historic = $url.'?ano='.$past->id.'&periodo=1&situacao=sem_chamada&busca=Histórico';
        $page = $this->get($historic)->assertOk()->assertSee('Aluno Fictício Histórico')
            ->assertDontSee('Aluno Fictício Vigente')->assertSee('Consulta somente leitura')
            ->assertSee('name="busca" value="Histórico"', false)
            ->assertDontSee('name="ano_letivo"', false)->assertDontSee('>Marcar lançado</button>', false);
        $this->assertSame(1, $page->viewData('periodo'));
        $this->assertSame('sem_chamada', $page->viewData('filtro'));
        $this->assertFalse($page->viewData('canMark'));
        $this->dumpPage('presenca_escola_historica', $page);
        $this->get($url.'?ano='.$previous->id.'&periodo=1')->assertOk()->assertSee('Consulta somente leitura');
        $this->get($url.'?ano='.$planned->id.'&periodo=1')->assertOk()->assertSee('Consulta somente leitura');
        // O ano escolhido fica guardado; ao voltar ao ano de hoje, a tela mostra o vigente.
        $currentPage = $this->get($url.'?ano='.$current->id.'&periodo=1')->assertOk()->assertSee('Aluno Fictício Vigente')
            ->assertSee('name="ano_letivo" value="'.$current->id.'"', false);
        $this->dumpPage('presenca_escola_vigente', $currentPage);
        $this->from($historic)->post($url, [
            'aluno' => $student->id, 'ano_letivo' => $past->id, 'periodo' => 1, 'lancado' => '1',
        ])->assertSessionHasErrors('ano_letivo');
        $this->assertSame(0, $this->tenant(fn (): int => PresenceRegistration::query()->count()));
        $this->get($url.'?ano='.(string) Str::uuid())->assertNotFound();
        $this->get(str_replace(self::ESCOLA_A1, self::ESCOLA_A2, $historic))->assertForbidden();
    }

    public function test_relatorio_competencia_na_virada_exige_ano_e_nao_soma_calendarios(): void
    {
        [$cross, $outside] = $this->tenant(function (): array {
            $cross = $this->year(2027, 'active', '2027-02-01', '2028-01-31');
            $this->attendance($cross, 'Aluno Fictício Virada', '2028-01-10', 'present');
            $outside = $this->year(2028, 'planned', '2028-02-01', '2028-12-18');

            return [$cross, $outside];
        });
        $this->login('municipal_manager');
        $url = self::REPORT.'?mes=2028-01';
        $missing = $this->get($url)->assertOk()->assertSee('Selecione o ano letivo da competência')
            ->assertDontSee('Imprimir / salvar PDF A4');
        $this->assertNull($missing->viewData('data'));
        $this->assertSame([$cross->id], $missing->viewData('years')->pluck('id')->all());
        $this->get($url.'&ano='.$outside->id)->assertOk()->assertSee('O ano letivo escolhido não abrange esta competência')
            ->assertDontSee('Imprimir / salvar PDF A4');

        $selected = $this->get($url.'&ano='.$cross->id)->assertOk()
            ->assertSee('Janeiro de 2028')->assertSee('Ano letivo 2027')->assertSee('Imprimir / salvar PDF A4')
            ->assertDontSee('Aluno Fictício Virada');
        $this->assertSame(1, $selected->viewData('data')['attendance']['recorded']);
        $this->assertSame(1, $selected->viewData('data')['attendance']['present']);
        $this->dumpPage('relatorio_secretaria_virada', $selected);

        $overlap = $this->tenant(function () use ($cross, $outside): SchoolYear {
            $cross->update(['status' => 'completed']);
            $outside->update(['start_date' => '2028-01-15', 'status' => 'active']);
            $this->attendance($outside, 'Aluno Fictício Outro Ano', '2028-01-20', 'absent');

            return $outside->fresh();
        });
        $ambiguous = $this->get($url)->assertOk()->assertSee('Selecione o ano letivo da competência')
            ->assertDontSee('Imprimir / salvar PDF A4');
        $this->assertNull($ambiguous->viewData('data'));
        $this->assertCount(2, $ambiguous->viewData('years'));
        $this->dumpPage('relatorio_secretaria_competencia_ambigua', $ambiguous);
        $first = $this->get($url.'&ano='.$cross->id)->assertOk()->viewData('data');
        $second = $this->get($url.'&ano='.$overlap->id)->assertOk()
            ->assertSee('Ano letivo 2028')->assertDontSee('Aluno Fictício Outro Ano')->viewData('data');
        $this->assertSame(1, $first['attendance']['recorded']);
        $this->assertSame(1, $first['attendance']['present']);
        $this->assertSame(1, $second['attendance']['recorded']);
        $this->assertSame(0, $second['attendance']['present']);
        $this->assertSame(1, $first['matriculas']['active']);
        $this->assertSame(1, $second['matriculas']['active']);
        $this->assertStringNotContainsString('student_id', json_encode($second, JSON_THROW_ON_ERROR));
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function login(string $role, array $schools = []): void
    {
        $user = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at($secret, now()->getTimestamp()),
        ])->assertRedirect();
    }

    private function year(int $number, string $status, string $start, string $end): SchoolYear
    {
        return SchoolYear::query()->create([
            'id' => (string) Str::uuid(), 'year' => $number, 'status' => $status, 'start_date' => $start, 'end_date' => $end,
        ]);
    }

    private function attendance(SchoolYear $year, string $name, string $date, string $status): Student
    {
        $class = SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
            'name' => '3º Ano Fictício', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
            'shift' => 'Manhã', 'status' => 'active',
        ]);
        $student = Student::query()->create([
            'id' => (string) Str::uuid(), 'full_name' => $name, 'birth_date' => '2018-01-01',
        ]);
        StudentEnrollment::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
            'school_class_id' => $class->id, 'student_id' => $student->id, 'status' => 'active',
            'started_at' => $year->start_date,
        ]);
        $session = AttendanceSession::query()->create([
            'id' => (string) Str::uuid(), 'school_class_id' => $class->id, 'attendance_date' => $date,
            'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(),
        ]);
        AttendanceMark::query()->create([
            'id' => (string) Str::uuid(), 'attendance_session_id' => $session->id,
            'student_id' => $student->id, 'status' => $status,
        ]);

        return $student;
    }

    private function dumpPage(string $name, TestResponse $response): void
    {
        $dump = getenv('ASTUTI_DUMP_TELAS') ?: null;
        if ($dump !== null) {
            $html = str_replace(rtrim((string) config('app.url'), '/').'/', 'file://'.public_path().'/', $response->getContent());
            file_put_contents(rtrim($dump, '/').'/'.$name.'.html', preg_replace('/\\.(css|js)\\?v=\\d+/', '.$1', $html));
        }
    }
}
