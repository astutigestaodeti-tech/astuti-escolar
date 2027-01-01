<?php

namespace Tests\Feature\Layout;

use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

/**
 * Abre os relatórios impressos da rede como Secretaria, com dados fictícios
 * e endereço longo, e exige 200. Com ASTUTI_DUMP_TELAS=/pasta, grava o HTML
 * para scripts/qualidade/checar-largura-relatorios.py conferir, num navegador,
 * se alguma tabela passa da folha A4.
 */
class RelatoriosDaRedeImpressosTest extends TwoMunicipalityTestCase
{
    public function test_relatorios_impressos_da_rede_abrem_com_tabela_e_total(): void
    {
        $user = $this->criarUsuario('relatorios-rede@example.invalid');
        $this->vincular($user, $this->municipioA, 'municipal_manager');
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $year = SchoolYear::query()->firstOrCreate(['year' => 2027], [
                'id' => (string) Str::uuid(), 'start_date' => '2027-02-01', 'end_date' => '2027-12-18', 'status' => 'active',
            ]);
            School::query()->findOrFail(self::ESCOLA_A1)->forceFill([
                'address_street' => 'Rua Professora Ana Moutinho Gonçalves de Almeida Prado Fictícia', 'address_number' => 'S/N',
                'address_district' => 'Jardim Treze de Maio Fictício', 'address_city' => 'Santa Isabel', 'address_state' => 'SP', 'postal_code' => '07500-000',
            ])->save();
            foreach (['Alice Fictícia', 'Bruna Fictícia'] as $name) {
                $student = (string) Str::uuid();
                Student::query()->create(['id' => $student, 'full_name' => $name]);
                StudentEnrollment::query()->create([
                    'id' => (string) Str::uuid(), 'student_id' => $student, 'school_id' => self::ESCOLA_A1,
                    'school_year_id' => $year->id, 'status' => 'active',
                ]);
            }
        });

        $base = '/m/municipio-a';
        $pages = [
            'rede_escolas_impressao' => [$base.'/escolas?imprimir=1', 'Total: '],
            'rede_painel_impressao' => [$base.'/painel-da-rede?imprimir=1', 'Total da rede'],
            'rede_pendencias_impressao' => [$base.'/escolas/'.self::ESCOLA_A1.'/pendencias?imprimir=1', 'Total: '],
            'rede_dados_prefeitura_impressao' => [$base.'/dados-da-prefeitura/imprimir', null],
            'rede_mapa_vagas_impressao' => [$base.'/mapa-de-vagas?imprimir=1', null],
            'rede_movimentacao_impressao' => [$base.'/movimentacao-de-alunos?imprimir=1', null],
            'rede_quadro_servidores_impressao' => [$base.'/quadro-de-servidores?imprimir=1', null],
            'rede_lista_espera_relatorios_impressao' => [$base.'/lista-de-espera/relatorios?imprimir=1', null],
            'rede_lista_espera_publicacao' => [$base.'/lista-de-espera/publicacao', null],
        ];
        $dump = getenv('ASTUTI_DUMP_TELAS') ?: null;
        foreach ($pages as $name => [$url, $text]) {
            $response = $this->actingAs($user)->get($url);
            $this->assertSame(200, $response->getStatusCode(), $name.' não abriu: '.$url);
            if ($text !== null) {
                $response->assertSee($text);
            }
            if ($dump !== null) {
                $html = str_replace(rtrim((string) config('app.url'), '/').'/', 'file://'.public_path().'/', $response->getContent());
                file_put_contents(rtrim($dump, '/').'/'.$name.'.html', preg_replace('/\.(css|js)\?v=\d+/', '.$1', $html));
            }
        }
        $this->assertFalse(app(TenantContext::class)->hasActive());
    }
}
