<?php

namespace Tests\Support;

use App\EducacaoEspecial\ApoioEscolarService;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/** Reutiliza as fixtures fictícias de vínculo do S06, sem alterar os testes anteriores. */
trait ApoioEscolarTelasFixtures
{
    protected function prepararApoio(): array
    {
        $rows = $this->prepararPei();
        $staff = $this->tenantPei(function (Connection $db): array {
            $ids = [];
            foreach ([
                [self::ESCOLA_A1, 'Titular Fictício Apoio'],
                [self::ESCOLA_A1, 'Substituto Fictício Apoio'],
                [self::ESCOLA_A1, 'Segundo Substituto Fictício'],
                [self::ESCOLA_A2, 'Servidor Externo Fictício'],
            ] as [$school, $name]) {
                $id = Str::uuid()->toString();
                $db->table('staff_members')->insert([
                    'id' => $id, 'school_id' => $school, 'full_name' => $name,
                    'role' => 'assistant', 'status' => 'active',
                ]);
                $ids[] = $id;
            }

            return $ids;
        });

        return [$rows[0], $rows[1], $staff];
    }

    protected function urlApoio(array $fixture): string
    {
        return '/m/municipio-a/escolas/'.$fixture['school'].'/alunos/'.$fixture['student'].'/matriculas/'.$fixture['entry'].'/apoio';
    }

    protected function urlCobertura(array $fixture): string
    {
        return '/m/municipio-a/escolas/'.$fixture['school'].'/apoio-escolar';
    }

    protected function registrarNecessidadeApoio(array $fixture, int $function = 1): string
    {
        $this->post($this->urlApoio($fixture).'/necessidade', [
            'funcao' => $function, 'inicio' => '2027-03-01', 'fim' => '2027-06-01',
        ])->assertStatus(303)->assertSessionHasNoErrors();

        return $this->tenantPei(fn (Connection $db): string => $db->table(ApoioEscolarService::NEEDS)
            ->where('enrollment_id', $fixture['entry'])->where('function_code', $function)->value('id'));
    }

    protected function decidirApoio(array $fixture, string $need): string
    {
        $this->post($this->urlApoio($fixture).'/decisao', [
            'necessidade' => $need, 'decisao' => 2, 'inicio' => '2027-03-01',
        ])->assertStatus(303)->assertSessionHasNoErrors();

        return $this->tenantPei(fn (Connection $db): string => $db->table(ApoioEscolarService::DECISIONS)
            ->where('need_id', $need)->orderByDesc('revision')->value('id'));
    }

    protected function atribuirApoio(array $fixture, string $need, string $decision, string $staff): string
    {
        $this->post($this->urlApoio($fixture).'/atribuicao', [
            'necessidade' => $need, 'decisao' => $decision, 'profissional' => $staff,
            'inicio' => '2027-03-01', 'fim' => '2027-06-01',
        ])->assertStatus(303)->assertSessionHasNoErrors();

        return $this->tenantPei(fn (Connection $db): string => $db->table(ApoioEscolarService::ASSIGNMENTS)
            ->where('need_id', $need)->orderByDesc('revision')->value('id'));
    }

    protected function ausenciaApoio(array $fixture, string $need, string $assignment, string $staff): array
    {
        return [
            'necessidade' => $need, 'atribuicao' => $assignment, 'profissional' => $staff,
            'dia' => '2027-03-01', 'confirmacao' => '1',
        ];
    }

    protected function limparApoio(): void
    {
        try {
            $this->tenantPei(function (Connection $db): void {
                $this->assertMatchesRegularExpression('/_test$/D', $db->getDatabaseName());
                $db->statement('TRUNCATE TABLE school_support_substitutions, school_support_absences, school_support_assignments, school_support_decisions, school_support_needs');
            });
        } finally {
            $this->limparPei();
        }
    }
}
