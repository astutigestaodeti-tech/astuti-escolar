<?php

namespace Tests\Feature\Layout;

use App\Models\Tenant\Guardian;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentGuardian;
use App\Models\Tenant\StudentPickupAuthorization;
use App\Security\Totp;
use App\Students\PickupRestriction;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

final class PickupRestrictionVisualTest extends TwoMunicipalityTestCase
{
    public function test_telas_com_impedimento_ativo(): void
    {
        $this->assertSame('true', getenv('GITHUB_ACTIONS'));
        $this->assertSame('astuti_platform_test', getenv('PLATFORM_DB_DATABASE'));
        $this->assertSame('astuti_tenant_a_test', getenv('TENANCY_TEST_DB_A'));
        $this->assertSame('astuti_tenant_b_test', getenv('TENANCY_TEST_DB_B'));
        $this->travelTo(today()->setTime(15, 0));
        $user = $this->criarUsuario('diretoria-visual@example.invalid');
        $this->vincular($user, $this->municipioA, 'school_director', [self::ESCOLA_A1]);
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $ids = app(TenantContext::class)->runFor($this->municipioA, function () use ($user): array {
            $year = SchoolYear::query()->create(['id' => (string) Str::uuid(), 'year' => (int) today()->format('Y'), 'start_date' => today()->startOfYear(), 'end_date' => today()->endOfYear(), 'status' => 'active']);
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Ana Fictícia de Teste Visual']);
            StudentEnrollment::query()->create(['id' => (string) Str::uuid(), 'student_id' => $student->id, 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id, 'status' => 'active']);
            $g = Guardian::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Marta Fictícia de Teste Visual', 'phone' => '11987654321']);
            StudentGuardian::query()->create(['id' => (string) Str::uuid(), 'student_id' => $student->id, 'guardian_id' => $g->id, 'relationship' => 'mother', 'is_primary_contact' => true, 'is_legal_guardian' => true]);
            $p = StudentPickupAuthorization::query()->create(['id' => (string) Str::uuid(), 'student_id' => $student->id, 'full_name' => 'Vera Fictícia de Teste Visual', 'phone' => '11955554444']);
            $restriction = (string) Str::uuid();
            DB::connection('tenant')->table('student_pickup_restrictions')->insert([
                'id' => $restriction, 'student_id' => $student->id, 'blocked_type' => 'guardian', 'blocked_id' => $g->id,
                'recorded_by' => $user->id, 'recorded_at' => now(),
                'verified_candidates' => json_encode([app(PickupRestriction::class)->fingerprint($student->id, $p)], JSON_THROW_ON_ERROR),
            ]);

            return ['student' => $student->id, 'guardian' => $g->id, 'allowed' => $p->id];
        });
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
        $school = '/m/municipio-a/escolas/'.self::ESCOLA_A1;
        $student = $school.'/alunos/'.$ids['student'];
        $pages = [
            'restricoes_ativas' => $student.'/restricoes-retirada',
            'ficha_restrita' => $student,
            'portaria_restrita' => $school.'/saida?busca=Ana',
        ];
        $dump = getenv('ASTUTI_DUMP_TELAS');
        $this->assertNotEmpty($dump);
        foreach ($pages as $name => $url) {
            $response = $this->get($url)->assertOk();
            if ($name === 'portaria_restrita') {
                $response->assertSee('Retirada sob conferência especial')->assertDontSee('Entregar a Marta')->assertSee('Entregar a Vera');
            } elseif ($name === 'ficha_restrita') {
                $response->assertSee('1 pessoa autorizada')->assertSee('Não liberar. Procure a direção.');
            } else {
                $response->assertSee('Restrição vigente')->assertSee('Registrar conferência')->assertSee('Encerrar restrição');
            }
            $html = str_replace(rtrim((string) config('app.url'), '/').'/', 'file://'.public_path().'/', $response->getContent());
            file_put_contents(rtrim($dump, '/').'/'.$name.'.html', preg_replace('/\.(css|js)\?v=\d+/', '.$1', $html));
        }
        $response = $this->post($student.'/imprimir', ['grupos' => ['retirada']])->assertOk()
            ->assertSee('Vera Fictícia de Teste Visual')->assertDontSee('Marta Fictícia de Teste Visual')
            ->assertSee('Esta ficha não autoriza a entrega.');
        $html = str_replace(rtrim((string) config('app.url'), '/').'/', 'file://'.public_path().'/', $response->getContent());
        file_put_contents(rtrim($dump, '/').'/impressao_restrita.html', preg_replace('/\.(css|js)\?v=\d+/', '.$1', $html));
    }
}
