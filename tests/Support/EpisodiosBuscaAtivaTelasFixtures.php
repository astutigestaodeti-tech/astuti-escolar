<?php

namespace Tests\Support;

use App\BuscaAtiva\EpisodiosBuscaAtivaService;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Vínculos e contas fictícios nos bancos descartáveis do caso base. */
trait EpisodiosBuscaAtivaTelasFixtures
{
    protected function prepararEpisodios(): array
    {
        return $this->prepararPei();
    }

    protected function contaEpisodio(string $role, array $schools, string $name): User
    {
        $user = $this->contaPei($role, $schools);
        $user->forceFill(['name' => $name])->save();

        return $user;
    }

    protected function urlEpisodio(array $fixture): string
    {
        return '/m/municipio-a/escolas/'.$fixture['school'].'/alunos/'.$fixture['student'].'/matriculas/'.$fixture['entry'].'/episodios-busca-ativa';
    }

    protected function urlBuscaEpisodios(array $fixture): string
    {
        return '/m/municipio-a/escolas/'.$fixture['school'].'/busca-ativa';
    }

    protected function planoEpisodio(array $changes = []): array
    {
        return array_replace(['acao' => 1, 'prazo' => today('America/Sao_Paulo')->addDay()->toDateString(), 'confirmacao' => '1'], $changes);
    }

    protected function abrirEpisodio(array $fixture, User $responsible): string
    {
        $this->post($this->urlEpisodio($fixture).'/abrir', $this->planoEpisodio(['responsavel' => $responsible->id]))
            ->assertStatus(303)->assertSessionHasNoErrors();

        return $this->cabecaEpisodio($fixture);
    }

    protected function cabecaEpisodio(array $fixture): string
    {
        return $this->tenantPei(fn (Connection $db): string => $db->table(EpisodiosBuscaAtivaService::TABLE)
            ->where('enrollment_id', $fixture['entry'])->orderByDesc('event_on')->orderByDesc('revision')->value('id'));
    }

    protected function avancarEpisodio(User $actor, string $day): void
    {
        $this->travelTo(Carbon::parse($day.' 10:00:00', 'America/Sao_Paulo'));
        // O 2FA real expira durante as viagens no tempo.
        $this->entrarPei($actor);
    }

    protected function presencasEpisodio(array $fixture): void
    {
        $this->tenantPei(function (Connection $db) use ($fixture): void {
            $class = $db->table('student_enrollments')->where('id', $fixture['entry'])->value('school_class_id');
            $db->table('school_calendar_days')->insert([
                'id' => Str::uuid()->toString(), 'school_year_id' => $fixture['year'], 'school_id' => $fixture['school'],
                'date' => '2027-03-01', 'kind' => 'event', 'description' => 'Calendário fictício',
            ]);
            foreach (['2027-03-02', '2027-03-03', '2027-03-04'] as $day) {
                $session = Str::uuid()->toString();
                $db->table('attendance_sessions')->insert([
                    'id' => $session, 'school_class_id' => $class, 'attendance_date' => $day,
                    'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id,
                ]);
                $db->table('attendance_marks')->insert([
                    'id' => Str::uuid()->toString(), 'attendance_session_id' => $session, 'student_id' => $fixture['student'], 'status' => 'present',
                ]);
            }
        });
    }

    protected function limparEpisodios(): void
    {
        try {
            $this->tenantPei(function (Connection $db): void {
                $this->assertMatchesRegularExpression('/_test$/D', $db->getDatabaseName());
                $db->statement('TRUNCATE TABLE active_search_episode_events');
            });
        } finally {
            $this->limparPei();
        }
    }
}
