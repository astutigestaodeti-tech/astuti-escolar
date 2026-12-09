<?php

namespace Tests\Support;

use App\EducacaoEspecial\SessoesAeeService;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/** Dados exclusivamente fictícios, reutilizando os vínculos do S06. */
trait SessoesAeeTelasFixtures
{
    protected function prepararAee(): array
    {
        $rows = $this->prepararPei();
        $teachers = $this->tenantPei(function (Connection $db): array {
            $ids = [];
            foreach ([
                [self::ESCOLA_A1, 'Professor AEE Fictício', 'teacher'],
                [self::ESCOLA_A1, 'Outro Professor AEE Fictício', 'teacher'],
                [self::ESCOLA_A2, 'Professor Externo Fictício', 'teacher'],
                [self::ESCOLA_A1, 'Auxiliar Fictício', 'assistant'],
            ] as [$school, $name, $role]) {
                $id = Str::uuid()->toString();
                $db->table('staff_members')->insert([
                    'id' => $id, 'school_id' => $school, 'full_name' => $name, 'role' => $role, 'status' => 'active',
                ]);
                $ids[] = $id;
            }

            return $ids;
        });

        return [$rows[0], $rows[1], $teachers];
    }

    protected function urlAee(array $fixture): string
    {
        return '/m/municipio-a/escolas/'.$fixture['school'].'/alunos/'.$fixture['student'].'/matriculas/'.$fixture['entry'].'/aee';
    }

    protected function urlAgendaAee(array $fixture): string
    {
        return '/m/municipio-a/escolas/'.$fixture['school'].'/sessoes-aee';
    }

    protected function dadosOfertaAee(string $teacher, array $change = []): array
    {
        return array_replace([
            'professor' => $teacher, 'espaco' => 1, 'dia_semana' => 1,
            'hora_inicio' => '08:00', 'hora_fim' => '09:00', 'inicio' => '2027-03-01', 'fim' => '2027-06-01',
        ], $change);
    }

    protected function ofertaAee(array $fixture, string $teacher, array $change = []): string
    {
        $data = $this->dadosOfertaAee($teacher, $change);
        $this->post($this->urlAee($fixture).'/oferta', $data)->assertStatus(303)->assertSessionHasNoErrors();

        return $this->tenantPei(fn (Connection $db): string => $db->table(SessoesAeeService::OFFERS)
            ->where('enrollment_id', $fixture['entry'])->where('start_minute', (int) substr($data['hora_inicio'], 0, 2) * 60 + (int) substr($data['hora_inicio'], 3, 2))
            ->orderByDesc('revision')->value('id'));
    }

    protected function dadosSessaoAee(string $offer, array $change = []): array
    {
        return array_replace([
            'oferta' => $offer, 'dia' => '2027-03-01', 'resultado' => 1, 'presenca' => 1, 'confirmacao' => '1',
            'observacao' => 'Leu de 5 a 10 palavras.',
        ], $change);
    }

    protected function limparAee(): void
    {
        try {
            $this->tenantPei(function (Connection $db): void {
                $this->assertMatchesRegularExpression('/_test$/D', $db->getDatabaseName());
                $db->statement('TRUNCATE TABLE aee_session_versions, aee_offer_versions');
            });
        } finally {
            $this->limparPei();
        }
    }
}
