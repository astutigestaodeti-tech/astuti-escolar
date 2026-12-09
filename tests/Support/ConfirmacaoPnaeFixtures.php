<?php

namespace Tests\Support;

use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\Models\Platform\Membership;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Exclusivamente dados fictícios e bases *_test validadas pelo caso de teste. */
trait ConfirmacaoPnaeFixtures
{
    protected function contaConfirmacao(string $role = Membership::PNAE_NUTRITIONIST, array $schools = []): User
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => app(Totp::class)->generateSecret(), 'two_factor_confirmed_at' => now()])->save();

        return $user;
    }

    protected function entrarConfirmacao(User $user, int $age = 0): void
    {
        $this->actingAs($user)->withSession(['astuti.two_factor' => [
            'user_id' => $user->id, 'secret_fingerprint' => hash('sha256', $user->two_factor_secret),
            'verified_at' => now()->subSeconds($age)->getTimestamp(),
        ]]);
    }

    protected function designacaoConfirmacao(User $user, int $type = 1, array $schools = []): array
    {
        return [
            'profissional' => $user->id, 'tipo' => $type, 'regiao' => 8,
            'crn' => 'CRN-FICTICIO-FILA', 'documento' => 'DOC-FICTICIO-FILA',
            'validade' => today('America/Sao_Paulo')->addYear()->toDateString(),
            'referencia' => 'Ato fictício da fila', 'vinculo_direto' => $type === 1 ? '1' : '0',
            'inicio' => today('America/Sao_Paulo')->toDateString(), 'escolas' => $schools,
        ];
    }

    protected function designarPelaTela(User $user, int $type = 1, array $schools = []): void
    {
        $url = '/m/municipio-a/alimentacao/nutricionistas';
        $this->get($url)->assertOk()->assertSee('Gestão de nutricionistas');
        $this->post($url, $this->designacaoConfirmacao($user, $type, $schools))->assertStatus(303)->assertSessionHasNoErrors();
    }

    protected function prepararFilaConfirmacao(bool $pending = true): array
    {
        return app(TenantContext::class)->runFor($this->municipioA, function () use ($pending): array {
            $db = DB::connection('tenant');
            foreach (['pnae_nutritionist_assignments', 'meal_orientation_catalog_versions', 'student_meal_orientations'] as $table) {
                $this->assertSame(0, $db->table($table)->count());
            }
            $today = today('America/Sao_Paulo');
            $date = $today->toDateString();
            $start = $today->copy()->startOfYear()->toDateString();
            $year = (string) Str::uuid();
            $actor = $this->auditFixtureUser->id;
            $db->table('school_years')->insert([
                'id' => $year, 'year' => $today->year, 'status' => 'active', 'start_date' => $start,
                'end_date' => $today->copy()->endOfYear()->toDateString(),
            ]);
            if ($pending) {
                $db->table('meal_orientation_catalog_versions')->insert(['catalog_version' => 1, 'created_by' => $actor]);
                $db->table('meal_orientation_catalog')->insert(['catalog_version' => 1, 'code' => 1, 'action_kind' => 1, 'operational_label' => 'Item fictício histórico']);
                $db->table('meal_orientation_catalog_versions')->where('catalog_version', 1)
                    ->update(['status' => 'published', 'published_by' => $actor]);
            }
            $ids = [];
            foreach ([
                'Infantil Fictício Silva' => [self::ESCOLA_A1, 1, 1, 6],
                'Regular Fictício Costa' => [self::ESCOLA_A1, 14, 14, 6],
                'Externo Fictício Lima' => [self::ESCOLA_A2, 14, 14, 6],
                'Sem Prova Fictício Reis' => [self::ESCOLA_A1, null, null, 6],
                'Mista Fictício Souza' => [self::ESCOLA_A1, 56, 2, 9],
                'Divergente Fictício Dias' => [self::ESCOLA_A1, 1, 2, 6],
                'Infantil Externo Fictício Melo' => [self::ESCOLA_A2, 2, 2, 6],
            ] as $name => [$school, $stage, $individual, $type]) {
                $student = (string) Str::uuid();
                $entry = (string) Str::uuid();
                $class = (string) Str::uuid();
                $orientation = (string) Str::uuid();
                $db->table('school_classes')->insert([
                    'id' => $class, 'school_id' => $school, 'school_year_id' => $year, 'name' => 'Turma fictícia '.Str::random(5),
                    'stage' => $stage === 14 ? 'Ensino Fundamental' : 'Educação Infantil',
                    'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
                ]);
                $db->table('students')->insert(['id' => $student, 'full_name' => $name]);
                $db->table('student_enrollments')->insert([
                    'id' => $entry, 'student_id' => $student, 'school_id' => $school, 'school_year_id' => $year,
                    'school_class_id' => $class, 'status' => 'active', 'started_at' => $start,
                ]);
                if ($stage !== null) {
                    $db->table('enrollment_class_allocations')->insert([
                        'id' => (string) Str::uuid(), 'enrollment_id' => $entry, 'school_id' => $school, 'school_year_id' => $year,
                        'school_class_id' => $class, 'class_type' => $type, 'inep_stage_code' => $individual,
                        'class_inep_stage_code' => $stage, 'valid_from' => $start, 'recorded_by' => $actor, 'recorded_at' => now(),
                        'source' => 'ingresso', 'reason' => 'Fixture fictícia',
                    ]);
                }
                if ($pending) {
                    // Itens só entram na transação de criação da orientação (000083).
                    $db->transaction(function () use ($db, $orientation, $entry, $school, $year, $date, $actor): void {
                        $db->table('student_meal_orientations')->insert([
                            'id' => $orientation, 'enrollment_id' => $entry, 'school_id' => $school, 'school_year_id' => $year,
                            'valid_from' => $date, 'recorded_by' => $actor, 'reason_code' => 1,
                        ]);
                        $db->table('student_meal_orientation_items')->insert([
                            'orientation_id' => $orientation, 'enrollment_id' => $entry, 'school_id' => $school, 'school_year_id' => $year,
                            'catalog_version' => 1, 'code' => 1,
                        ]);
                    });
                }
                $ids[$name] = ['entry' => $entry, 'orientation' => $orientation, 'student' => $student, 'class' => $class];
                if (! $pending) {
                    break;
                }
            }

            return $ids;
        });
    }

    protected function limparFilaConfirmacao(): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $db = DB::connection('tenant');
            $db->statement('TRUNCATE TABLE student_meal_orientation_items, meal_orientation_catalog, meal_orientation_catalog_versions, '.AtribuicaoNutricionistaService::SCHOOLS.', '.AtribuicaoNutricionistaService::TABLE);
            $db->table('student_meal_orientations')->delete();
            $this->limparBaseTenantDescartavel();
        });
    }
}
