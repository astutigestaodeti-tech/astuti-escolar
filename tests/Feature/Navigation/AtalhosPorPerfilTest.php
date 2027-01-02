<?php

namespace Tests\Feature\Navigation;

use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Navigation\CatalogoNavegacao;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TwoMunicipalityTestCase;

/**
 * Auditoria de 02/01/2027 (AU-029, AU-039): todo atalho que o menu ou a
 * pesquisa de funções mostra para um perfil abre para esse perfil.
 */
final class AtalhosPorPerfilTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-04-15 10:00:00'));
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $year = SchoolYear::query()->create(['id' => (string) Str::uuid(), 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-18', 'status' => 'active']);
            $class = SchoolClass::query()->create(['id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
                'name' => '3º Ano A', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno Fictício Atalhos']);
            StudentEnrollment::query()->create(['id' => (string) Str::uuid(), 'student_id' => $student->id, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year->id, 'school_class_id' => $class->id, 'status' => 'active']);
        });
    }

    /** @return list<string> */
    private function links(string $html): array
    {
        preg_match_all('/<a\\s[^>]*href="([^"#]+)"/', $html, $found);
        $base = rtrim((string) config('app.url'), '/');
        $links = [];
        foreach ($found[1] as $href) {
            $href = html_entity_decode($href);
            if (str_starts_with($href, $base)) {
                $href = substr($href, strlen($base));
            }
            if (str_starts_with($href, '/m/municipio-a/') && ! str_contains($href, 'imprimir') && ! str_contains($href, '/sair')) {
                $links[] = $href;
            }
        }

        return array_values(array_unique($links));
    }

    public static function perfis(): array
    {
        return [
            'gestão municipal' => ['municipal_manager', []],
            'direção' => ['school_director', [self::ESCOLA_A1]],
            'secretaria' => ['school_secretary', [self::ESCOLA_A1]],
            'coordenação' => ['school_coordinator', [self::ESCOLA_A1]],
        ];
    }

    #[DataProvider('perfis')]
    public function test_atalhos_visiveis_abrem_para_o_perfil(string $role, array $schools): void
    {
        $user = $this->criarUsuario($role.'-atalhos@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())]);

        $negados = [];
        $abertos = 0;
        $vistos = [];
        foreach (['/m/municipio-a/escolas/'.self::ESCOLA_A1, '/m/municipio-a/escolas'] as $page) {
            $response = $this->get($page);
            if ($response->status() !== 200) {
                continue;
            }
            $navegacao = app(TenantContext::class)->runFor($this->municipioA, function () use ($page): array {
                $request = Request::create($page);
                $request->setUserResolver(fn () => auth()->user());
                $school = str_contains($page, self::ESCOLA_A1) ? School::query()->find(self::ESCOLA_A1) : null;

                return app(CatalogoNavegacao::class)->para($request, $this->municipioA, escolaCarregada: $school);
            });
            foreach ($navegacao['busca'] as $item) {
                if ($item['post'] || $item['escolher']) {
                    continue;
                }
                $response = $this->get($item['url']);
                $abertos++;
                if ($response->status() === 403) {
                    $negados[$item['rota']] = $item['titulo'];

                    continue;
                }
                // Um nível abaixo: os links que a própria tela mostra ao perfil.
                if ($response->status() === 200) {
                    foreach ($this->links((string) $response->getContent()) as $link) {
                        if (! isset($vistos[$link])) {
                            $vistos[$link] = true;
                            if ($this->get($link)->getStatusCode() === 403) {
                                $negados[$link] = 'link em '.$item['titulo'];
                            }
                        }
                    }
                }
            }
        }
        if ($role !== 'school_coordinator') {
            $this->assertGreaterThan(5, $abertos, 'O menu do perfil '.$role.' deveria ter atalhos.');
            $this->assertGreaterThan(10, count($vistos), 'As telas do perfil '.$role.' deveriam ter links.');
        }
        $this->assertSame([], $negados, 'Atalhos que levam a acesso negado para '.$role);
    }
}
