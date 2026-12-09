<?php

namespace Tests\Support;

use App\Alfabetizacao\ObservacaoAlfabetizacaoService;
use App\Alfabetizacao\RubricaAlfabetizacaoService;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Apenas dados fictícios, com os timestamps reais da migration 000087. */
trait PainelAlfabetizacaoVersionadoFixtures
{
    protected function tenantPainelVersionado(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, fn () => $callback(DB::connection('tenant')));
    }

    protected function contaPainelVersionado(string $papel, array $escolas = []): User
    {
        $usuario = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($usuario, $this->municipioA, $papel, $escolas);
        $usuario->forceFill(['two_factor_secret' => app(Totp::class)->generateSecret(), 'two_factor_confirmed_at' => now()])->save();

        return $usuario;
    }

    protected function entrarPainelVersionado(User $usuario): void
    {
        $this->actingAs($usuario)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at($usuario->two_factor_secret, now()->getTimestamp()),
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('astuti.two_factor.user_id', $usuario->id);
    }

    protected function prepararPainelVersionado(): array
    {
        return $this->tenantPainelVersionado(function (Connection $db): array {
            $dia = Carbon::parse($db->selectOne("SELECT (clock_timestamp() AT TIME ZONE 'America/Sao_Paulo')::date AS dia")->dia, 'America/Sao_Paulo');
            $inicio = $dia->copy()->subDays(65);
            $fim = $dia->copy()->addDays(180);
            $this->travelTo($dia->copy()->setHour(12));
            $fixture = $db->transaction(function () use ($db, $inicio, $fim): array {
                foreach ([ObservacaoAlfabetizacaoService::TABLE, RubricaAlfabetizacaoService::LEVELS, RubricaAlfabetizacaoService::VERSIONS] as $table) {
                    $this->assertSame(0, $db->table($table)->count());
                }
                $ano = (string) Str::uuid();
                $db->table('school_years')->insert([
                    'id' => $ano, 'year' => (int) $inicio->year, 'start_date' => $inicio->toDateString(),
                    'end_date' => $fim->toDateString(), 'status' => 'active',
                ]);
                $periodo = $db->table('academic_periods')->where('school_year_id', $ano)
                    ->where('kind', 'bimestre')->where('number', 1)->sole();
                $observada = Carbon::parse($periodo->starts_on)->addDays(1)->toDateString();
                $this->assertLessThanOrEqual($periodo->ends_on, $observada);
                $rubricas = [];
                foreach ([1, 2] as $numero) {
                    $id = (string) Str::uuid();
                    $db->table(RubricaAlfabetizacaoService::VERSIONS)->insert([
                        'id' => $id, 'version' => $numero, 'created_by' => $this->auditFixtureUser->id,
                    ]);
                    foreach ([1 => 'Escrita', 2 => 'Leitura'] as $dominio => $label) {
                        foreach ([0, 1, 2] as $codigo) {
                            $db->table(RubricaAlfabetizacaoService::LEVELS)->insert([
                                'rubric_version_id' => $id, 'domain_code' => $dominio, 'level_code' => $codigo,
                                'label' => $codigo === 0 ? 'Não observado' : $label.' fictícia '.$numero.' nível '.$codigo,
                                'description' => 'Critério pedagógico fictício',
                            ]);
                        }
                    }
                    $db->table(RubricaAlfabetizacaoService::VERSIONS)->where('id', $id)->update([
                        'status' => 'published', 'published_by' => $this->auditFixtureUser->id,
                    ]);
                    $rubricas[$numero] = $id;
                }
                $ids = [];
                foreach ([self::ESCOLA_A1 => 'Zeta Versionada Fictícia', self::ESCOLA_A2 => 'Alfa Versionada Fictícia'] as $escola => $nome) {
                    $db->table('schools')->where('id', $escola)->update(['name' => $nome]);
                    $turma = (string) Str::uuid();
                    $db->table('school_classes')->insert([
                        'id' => $turma, 'school_id' => $escola, 'school_year_id' => $ano,
                        'name' => '1º Ano Fictício', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                        'shift' => 'Manhã', 'status' => 'active',
                    ]);
                    $ids[] = $turma;
                    $registros = [];
                    if ($escola === self::ESCOLA_A1) {
                        foreach ($rubricas as $rubrica) {
                            foreach ([[1, 0], [0, 1], [2, 2], [0, 0]] as [$escrita, $leitura]) {
                                for ($i = 0; $i < 5; $i++) {
                                    $registros[] = [$rubrica, $escrita, $leitura];
                                }
                            }
                        }
                        $registros = [...$registros, ...array_fill(0, 10, null)];
                    } else {
                        $registros = [[$rubricas[1], 1, 1], null, null];
                    }
                    foreach ($registros as $i => $registro) {
                        $aluno = (string) Str::uuid();
                        $vinculo = (string) Str::uuid();
                        $ids[] = $aluno;
                        $ids[] = $vinculo;
                        $db->table('students')->insert([
                            'id' => $aluno, 'full_name' => 'Aluno Versionado Sigiloso '.$aluno,
                        ]);
                        $db->table('student_enrollments')->insert([
                            'id' => $vinculo, 'student_id' => $aluno, 'school_id' => $escola,
                            'school_year_id' => $ano, 'school_class_id' => $turma,
                            'started_at' => $inicio->toDateString(), 'status' => 'active',
                        ]);
                        $db->table('enrollment_class_allocations')->insert([
                            'id' => (string) Str::uuid(), 'enrollment_id' => $vinculo, 'school_id' => $escola,
                            'school_year_id' => $ano, 'school_class_id' => $turma, 'class_type' => 6, 'class_inep_stage_code' => 14,
                            'valid_from' => $inicio->toDateString(), 'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id,
                            'source' => 'ingresso', 'reason' => 'Fixture fictícia',
                        ]);
                        if ($registro !== null) {
                            [$rubrica, $escrita, $leitura] = $registro;
                            $id = (string) Str::uuid();
                            $ids[] = $id;
                            $db->table(ObservacaoAlfabetizacaoService::TABLE)->insert([
                                'id' => $id, 'observation_id' => $id, 'revision' => 1,
                                'enrollment_id' => $vinculo, 'school_id' => $escola, 'school_year_id' => $ano,
                                'school_class_id' => $turma, 'academic_period_id' => $periodo->id, 'term' => 1,
                                'rubric_version_id' => $rubrica, 'observed_on' => $observada,
                                'writing_level_code' => $escrita, 'reading_level_code' => $leitura,
                                'recorded_by' => $this->auditFixtureUser->id,
                            ]);
                        }
                        if ($escola === self::ESCOLA_A1 && $i < 5) {
                            // Registro anterior, sem equivalência com a rubrica.
                            $db->table('literacy_assessments')->insert([
                                'id' => (string) Str::uuid(), 'school_class_id' => $turma,
                                'student_enrollment_id' => $vinculo, 'term' => 1,
                                'writing' => 'alphabetic', 'reading' => 'words',
                                'recorded_by' => $this->auditFixtureUser->id, 'updated_by' => $this->auditFixtureUser->id,
                                'created_at' => $observada.' 10:00:00', 'updated_at' => $observada.' 10:00:00',
                            ]);
                        }
                    }
                }

                return ['ano' => $ano, 'ids' => [...$ids, ...array_values($rubricas)]];
            });
            $corte = $db->selectOne("SELECT (max(recorded_at) AT TIME ZONE 'America/Sao_Paulo')::date AS dia FROM literacy_observation_versions")->dia;
            $this->travelTo(Carbon::parse($corte, 'America/Sao_Paulo')->setHour(12));

            return [...$fixture, 'corte' => $corte, 'anterior' => $dia->copy()->subDay()->toDateString()];
        });
    }

    protected function limparPainelVersionado(): void
    {
        try {
            $this->tenantPainelVersionado(function (Connection $db): void {
                $this->assertMatchesRegularExpression('/_test$/D', $db->getDatabaseName());
                $db->statement('TRUNCATE TABLE literacy_observation_versions, literacy_rubric_levels, literacy_rubric_versions');
                $this->limparBaseTenantDescartavel();
            });
        } finally {
            $this->travelBack();
        }
    }
}
