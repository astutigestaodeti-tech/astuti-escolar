<?php

namespace Tests\Support;

use App\Alfabetizacao\ObservacaoAlfabetizacaoService;
use App\Alfabetizacao\RubricaAlfabetizacaoService;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait GestaoRubricasAlfabetizacaoFixtures
{
    protected function tenantRubricas(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, fn () => $callback(DB::connection('tenant')));
    }

    protected function contaRubricas(string $papel, array $escolas = []): User
    {
        $usuario = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($usuario, $this->municipioA, $papel, $escolas);
        $usuario->forceFill(['two_factor_secret' => app(Totp::class)->generateSecret(), 'two_factor_confirmed_at' => now()])->save();

        return $usuario;
    }

    protected function entrarRubricas(User $usuario): void
    {
        $this->actingAs($usuario)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at($usuario->two_factor_secret, now()->getTimestamp()),
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('astuti.two_factor.user_id', $usuario->id);
    }

    protected function urlRubricas(): string
    {
        return '/m/municipio-a/alfabetizacao/rubricas';
    }

    protected function criarRascunhoRubricas(?string $copiar = null): string
    {
        $resposta = $this->post($this->urlRubricas(), ['copiar' => $copiar])->assertStatus(303)->assertSessionHasNoErrors();
        $id = basename((string) $resposta->headers->get('Location'));
        $this->assertTrue(Str::isUuid($id));

        return $id;
    }

    protected function incluirNiveisRubricas(string $id): void
    {
        foreach ([1, 2] as $dominio) {
            foreach ([0, 1] as $codigo) {
                $this->post($this->urlRubricas().'/'.$id.'/niveis', [
                    'dominio' => $dominio, 'codigo' => $codigo,
                    'rotulo' => $codigo === 0 ? 'Não observado' : 'Nível pedagógico fictício',
                    'descricao' => 'Critério pedagógico fictício',
                ])->assertStatus(303)->assertSessionHasNoErrors();
            }
        }
    }

    protected function publicarRubricas(string $id): void
    {
        $this->post($this->urlRubricas().'/'.$id.'/publicar', ['confirmacao' => '1'])
            ->assertStatus(303)->assertSessionHasNoErrors();
    }

    protected function conferirBaseRubricasVazia(): void
    {
        $this->tenantRubricas(function (Connection $db): void {
            foreach ([ObservacaoAlfabetizacaoService::TABLE, RubricaAlfabetizacaoService::LEVELS, RubricaAlfabetizacaoService::VERSIONS] as $table) {
                $this->assertSame(0, $db->table($table)->count());
            }
        });
    }

    protected function limparRubricas(): void
    {
        $this->tenantRubricas(function (Connection $db): void {
            $this->assertMatchesRegularExpression('/_test$/D', $db->getDatabaseName());
            $db->statement('TRUNCATE TABLE literacy_observation_versions, literacy_rubric_levels, literacy_rubric_versions');
            $this->limparBaseTenantDescartavel();
        });
    }
}
