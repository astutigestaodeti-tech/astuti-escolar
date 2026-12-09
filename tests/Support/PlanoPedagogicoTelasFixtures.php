<?php

namespace Tests\Support;

use App\EducacaoEspecial\PlanoPedagogicoService;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Fixtures exclusivamente sintéticas, nos bancos descartáveis do caso base. */
trait PlanoPedagogicoTelasFixtures
{
    protected function tenantPei(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, fn () => $callback(DB::connection('tenant')));
    }

    protected function contaPei(string $role, array $schools = []): User
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => app(Totp::class)->generateSecret(), 'two_factor_confirmed_at' => now()])->save();

        return $user;
    }

    protected function entrarPei(User $user): void
    {
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at($user->two_factor_secret, now()->getTimestamp()),
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('astuti.two_factor.user_id', $user->id);
    }

    protected function prepararPei(): array
    {
        $this->travelTo(Carbon::parse('2027-03-01 10:00:00', 'America/Sao_Paulo'));

        return $this->tenantPei(function (Connection $db): array {
            $this->assertSame(0, $db->table(PlanoPedagogicoService::TABLE)->count());

            return $db->transaction(function () use ($db): array {
                $year = Str::uuid()->toString();
                $db->table('school_years')->insert([
                    'id' => $year, 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active',
                ]);
                $rows = [];
                foreach ([self::ESCOLA_A1, self::ESCOLA_A2] as $school) {
                    $class = Str::uuid()->toString();
                    $db->table('school_classes')->insert([
                        'id' => $class, 'school_id' => $school, 'school_year_id' => $year,
                        'name' => '1º Ano Fictício', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                        'shift' => 'Manhã', 'status' => 'active',
                    ]);
                    $student = Str::uuid()->toString();
                    $entry = Str::uuid()->toString();
                    $db->table('students')->insert([
                        'id' => $student, 'full_name' => $school === self::ESCOLA_A1 ? 'Aluno PEI Fictício' : 'Outro Aluno Fictício',
                    ]);
                    $db->table('student_enrollments')->insert([
                        'id' => $entry, 'student_id' => $student, 'school_id' => $school, 'school_year_id' => $year,
                        'school_class_id' => $class, 'status' => 'active', 'started_at' => '2027-02-15',
                    ]);
                    $db->table('enrollment_class_allocations')->insert([
                        'id' => Str::uuid()->toString(), 'enrollment_id' => $entry, 'school_id' => $school,
                        'school_year_id' => $year, 'school_class_id' => $class, 'class_type' => 6, 'class_inep_stage_code' => 14,
                        'valid_from' => '2027-02-15', 'recorded_by' => $this->auditFixtureUser->id,
                        'recorded_at' => now(), 'source' => 'ingresso', 'reason' => 'Fixture fictícia',
                    ]);
                    $rows[] = compact('school', 'student', 'entry', 'year');
                }

                return $rows;
            });
        });
    }

    protected function urlPei(array $fixture, string $tipo = 'pei'): string
    {
        return '/m/municipio-a/escolas/'.$fixture['school'].'/alunos/'.$fixture['student'].'/matriculas/'.$fixture['entry'].'/planejamento/'.$tipo;
    }

    protected function dadosPei(array $change = []): array
    {
        return array_replace([
            'inicio' => '2027-03-01', 'periodicidade' => 30,
            'barriers' => 'Ruído durante a atividade coletiva',
            'accessibility_resources' => 'Cartões de comunicação e rotina visual',
            'objectives' => 'Ler de 5 a 10 palavras e de 2 em 2 semanas comunicar escolhas',
            'strategies' => 'Apresentar opções visuais e oferecer tempo de resposta',
            'aee_teacher_participated' => '1', 'regular_teacher_participated' => '1',
            'coordination_participated' => '1', 'family_informed' => '0',
        ], $change);
    }

    protected function cabecaPei(array $fixture, int $kind = 2): string
    {
        return $this->tenantPei(fn (Connection $db): string => $db->table(PlanoPedagogicoService::TABLE)
            ->where('enrollment_id', $fixture['entry'])->where('kind', $kind)->orderByDesc('revision')->value('id'));
    }

    protected function limparPei(): void
    {
        try {
            $this->tenantPei(function (Connection $db): void {
                $this->assertMatchesRegularExpression('/_test$/D', $db->getDatabaseName());
                // Imutabilidade preservada: somente na base descartável,
                // sem CASCADE nem suspensão de triggers do plano.
                $db->statement('TRUNCATE TABLE special_education_pedagogical_versions');
                $this->limparBaseTenantDescartavel();
            });
        } finally {
            $this->travelBack();
        }
    }
}
