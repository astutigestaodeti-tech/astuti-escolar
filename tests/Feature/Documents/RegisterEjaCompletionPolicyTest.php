<?php

namespace Tests\Feature\Documents;

use App\Models\Tenant\EjaCompletionPolicy;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\EjaCompletionTelasFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class RegisterEjaCompletionPolicyTest extends TwoMunicipalityTestCase
{
    use EjaCompletionTelasFixtures;

    public function test_comando_confere_publica_e_audita_novas_versoes(): void
    {
        $fixture = $this->ejaFixture(withPolicy: false);

        $user = $this->criarUsuario('gestao-eja@example.invalid');

        $this->vincular(
            $user,
            $this->municipioA,
            'municipal_manager'
        );

        $data = [
            'version' => 1,
            'required_hours' => 1600,
            'confirmation_role' => 'school_director',
            'normative_reference' => 'Norma municipal fictícia de conclusão da EJA.',
            'curricular_requirements' => $fixture['requirements'],
        ];

        $path = $this->policyFile($data);

        try {
            $arguments = [
                'municipio' => 'municipio-a',
                '--arquivo' => $path,
                '--responsavel' => $user->email,
            ];

            $this->artisan('astuti:eja-politica', $arguments)
                ->expectsOutput('Conferência concluída. Nada foi gravado.')
                ->assertSuccessful();

            $this->ejaTenant(fn () => $this->assertSame(
                0,
                EjaCompletionPolicy::query()->count()
            ));

            $arguments['--confirmar'] = 'REGISTRAR-POLITICA-EJA';

            $this->artisan('astuti:eja-politica', $arguments)
                ->assertSuccessful();

            $this->ejaTenant(function () use ($user): void {
                $policy = EjaCompletionPolicy::query()->sole();

                $this->assertSame(1, $policy->version);
                $this->assertSame(96000, $policy->required_minutes);
                $this->assertSame('school_director', $policy->confirmation_role);
                $this->assertSame($user->id, $policy->recorded_by);

                $audit = DB::connection('tenant')
                    ->table('audit_logs')
                    ->where(
                        'action',
                        'academic.eja_completion_policy.registered'
                    )
                    ->where('auditable_id', $policy->id)
                    ->sole();

                $after = json_decode(
                    $audit->after,
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                );

                $this->assertSame($user->id, $audit->user_id);
                $this->assertSame(1, $after['version']);
                $this->assertSame(96000, $after['required_minutes']);
                $this->assertSame(4, $after['item_count']);

                $this->assertArrayNotHasKey(
                    'normative_reference',
                    $after
                );

                $this->assertArrayNotHasKey(
                    'curricular_requirements',
                    $after
                );
            });

            // Não pode repetir a versão anterior.
            $this->artisan('astuti:eja-politica', $arguments)
                ->assertExitCode(2);

            $data['version'] = 2;
            $data['required_hours'] = 1800;
            $data['confirmation_role'] = 'both';

            foreach ($data['curricular_requirements'] as &$unit) {
                $unit['minutes'] = 27000;
            }

            unset($unit);

            file_put_contents(
                $path,
                json_encode($data, JSON_THROW_ON_ERROR)
            );

            $this->artisan('astuti:eja-politica', $arguments)
                ->assertSuccessful();

            $this->ejaTenant(function (): void {
                $policies = EjaCompletionPolicy::query()
                    ->orderBy('version')
                    ->get();

                $this->assertCount(2, $policies);
                $this->assertSame(96000, $policies[0]->required_minutes);
                $this->assertSame(108000, $policies[1]->required_minutes);
                $this->assertSame('both', $policies[1]->confirmation_role);
            });
        } finally {
            unlink($path);
        }
    }

    public function test_comando_recusa_autoridade_alheia_e_carga_abaixo_do_piso(): void
    {
        $fixture = $this->ejaFixture(withPolicy: false);

        $manager = $this->criarUsuario('gestao-eja@example.invalid');
        $secretary = $this->criarUsuario('secretaria-eja@example.invalid');

        $this->vincular(
            $manager,
            $this->municipioA,
            'municipal_manager'
        );

        $this->vincular(
            $secretary,
            $this->municipioA,
            'school_secretary',
            [self::ESCOLA_A1]
        );

        $data = [
            'version' => 1,
            'required_hours' => 1600,
            'confirmation_role' => 'both',
            'normative_reference' => 'Norma municipal fictícia para ensaio.',
            'curricular_requirements' => $fixture['requirements'],
        ];

        $path = $this->policyFile($data);

        try {
            $arguments = [
                'municipio' => 'municipio-a',
                '--arquivo' => $path,
                '--responsavel' => $secretary->email,
                '--confirmar' => 'REGISTRAR-POLITICA-EJA',
            ];

            $this->artisan('astuti:eja-politica', $arguments)
                ->assertExitCode(2);

            $arguments['--responsavel'] = $manager->email;

            $data['required_hours'] = 1599;

            file_put_contents(
                $path,
                json_encode($data, JSON_THROW_ON_ERROR)
            );

            $this->artisan('astuti:eja-politica', $arguments)
                ->assertFailed();

            $this->ejaTenant(fn () => $this->assertSame(
                0,
                EjaCompletionPolicy::query()->count()
            ));
        } finally {
            unlink($path);
        }
    }

    private function policyFile(array $data): string
    {
        $path = tempnam(sys_get_temp_dir(), 'astuti-eja-test-');

        if ($path === false) {
            throw new RuntimeException('Não foi possível criar fixture temporária.');
        }

        file_put_contents(
            $path,
            json_encode($data, JSON_THROW_ON_ERROR)
        );

        return $path;
    }
}
