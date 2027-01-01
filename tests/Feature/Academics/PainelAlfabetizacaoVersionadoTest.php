<?php

namespace Tests\Feature\Academics;

use App\Models\Tenant\AuditLog;
use Tests\Support\PainelAlfabetizacaoVersionadoFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class PainelAlfabetizacaoVersionadoTest extends TwoMunicipalityTestCase
{
    use PainelAlfabetizacaoVersionadoFixtures;

    private const REDE = '/m/municipio-a/alfabetizacao';

    private function escola(string $id): string
    {
        return '/m/municipio-a/escolas/'.$id.'/alfabetizacao';
    }

    public function test_rede_escola_impressao_e_painel_sem_distribuicao_bruta(): void
    {
        try {
            $fixture = $this->prepararPainelVersionado();
            $query = '?'.http_build_query(['ano' => $fixture['ano'], 'corte' => $fixture['corte']]);
            $manager = $this->contaPainelVersionado('municipal_manager');
            $diretor = $this->contaPainelVersionado('school_director', [self::ESCOLA_A1]);
            $this->entrarPainelVersionado($manager);
            $entrada = $this->get(self::REDE.'?ano='.$fixture['ano'])->assertOk()
                ->assertSee('Indicadores de alfabetização')->assertSee('Sondagem de escrita e leitura')
                ->assertSee('observações pela rubrica')->assertDontSee('Aluno Versionado Sigiloso');
            foreach (['distribution', 'second', 'schoolRows', 'classRows'] as $campo) {
                self::assertArrayNotHasKey($campo, $entrada->original->getData());
            }
            $url = self::REDE.'/indicadores'.$query;
            $tela = $this->get($url)->assertOk()->assertSee('Sondagem de escrita e leitura')
                ->assertSee('Observações pela rubrica da rede')->assertSee('rubrica (versão 1)')->assertSee('rubrica (versão 2)')
                ->assertSee('Não some com a sondagem acima')->assertSee('Escrita fictícia 1 nível 1')
                ->assertSee('Escrita fictícia 2 nível 1')->assertSee('Oculto')
                ->assertDontSee('Aluno Versionado Sigiloso');
            $consulta = $tela->viewData('consulta');
            $v = $consulta['indicadores']['versionadas'];
            self::assertTrue($v['projetada_para_divulgacao']);
            self::assertSame(['Alfa Versionada Fictícia', 'Zeta Versionada Fictícia'], array_column($v['escolas'], 'nome_escola'));
            $b = $v['escolas'][1]['etapas'][14]['bimestres'][1];
            self::assertSame(50, $b['elegiveis']['valor']);
            self::assertSame(40, $b['registradas']['valor']);
            self::assertSame(20, $b['rubricas'][1]['registradas']['valor']);
            self::assertSame(20, $b['rubricas'][2]['registradas']['valor']);
            self::assertSame(5, $b['rubricas'][1]['escrita'][1]['valor']);
            self::assertSame(40.0, $b['cobertura_escrita_pct']['valor']);
            self::assertNull($v['rede']['etapas'][14]['bimestres'][1]['registradas']['valor']);
            self::assertNull($v['rede']['etapas'][14]['bimestres'][1]['rubricas'][1]['registradas']['valor']);
            self::assertSame('desconhecido', $consulta['indicadores']['estado_data_observada']);
            $impressao = $this->get($url.'&imprimir=1')->assertOk()->assertViewIs('alfabetizacao.indicadores-print')
                ->assertSee('rubrica (versão 1)')->assertSee('rubrica (versão 2)')->assertSee('Sondagem de escrita e leitura')
                ->assertDontSee('Aluno Versionado Sigiloso');
            self::assertSame($consulta['indicadores'], $impressao->viewData('consulta')['indicadores']);
            foreach ([...$fixture['ids'], 'student_id', 'enrollment_id', 'recorded_by', 'Aluno Versionado Sigiloso'] as $proibido) {
                self::assertStringNotContainsString($proibido, json_encode($consulta, JSON_THROW_ON_ERROR));
                self::assertStringNotContainsString($proibido, $impressao->getContent());
            }
            self::assertDoesNotMatchRegularExpression('/<td>\s*0(?:[,.]0)?%?\s*<\/td>/u', $tela->getContent());
            $this->get(self::REDE.'/indicadores?'.http_build_query(['ano' => $fixture['ano'], 'corte' => $fixture['anterior']]))
                ->assertOk()->assertSee('Nenhuma rubrica publicada até a data de referência')->assertDontSee('rubrica (versão 1)');
            $this->entrarPainelVersionado($diretor);
            $this->get($this->escola(self::ESCOLA_A1))->assertOk()->assertSee('Indicadores de alfabetização');
            $propria = $this->get($this->escola(self::ESCOLA_A1).'/indicadores'.$query)->assertOk()
                ->assertDontSee('Alfa Versionada Fictícia')->assertDontSee('Aluno Versionado Sigiloso');
            $dados = $propria->viewData('consulta')['indicadores'];
            self::assertArrayNotHasKey('rede', $dados);
            self::assertArrayNotHasKey('rede', $dados['versionadas']);
            self::assertSame(['Zeta Versionada Fictícia'], array_column($dados['versionadas']['escolas'], 'nome_escola'));
            self::assertSame($b, $dados['versionadas']['escolas'][0]['etapas'][14]['bimestres'][1]);
            $this->get($this->escola(self::ESCOLA_A2).'/indicadores'.$query)->assertForbidden();
            $this->get($url)->assertForbidden();
            $this->getJson($this->escola(self::ESCOLA_A1).'/indicadores'.$query.'&escola='.self::ESCOLA_A2)->assertUnprocessable();
            $this->travel(16)->minutes();
            $this->get($this->escola(self::ESCOLA_A1).'/indicadores'.$query.'&imprimir=1')->assertRedirect(route('two-factor.challenge'));
            $this->tenantPainelVersionado(function () use ($fixture): void {
                $logs = AuditLog::query()->where('action', 'literacy.indicators.viewed')->get();
                self::assertCount(4, $logs);
                foreach ($logs as $log) {
                    self::assertNull($log->before);
                    self::assertNull($log->auditable_id);
                    $campos = array_keys($log->after);
                    sort($campos);
                    self::assertSame(['ano', 'corte', 'escopo', 'quantidade_escolas'], $campos);
                    self::assertContains($log->after['corte'], [$fixture['corte'], $fixture['anterior']]);
                }
            });
        } finally {
            $this->limparPainelVersionado();
        }
    }
}
