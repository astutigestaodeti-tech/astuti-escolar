<?php

namespace Tests\Unit\Educacenso;

use App\Educacenso\IdentificadoresInep;
use App\Educacenso\Leiaute;
use App\Educacenso\Pendencia;
use App\Educacenso\Registro30Aluno;
use App\Educacenso\Registro40;
use App\Models\Tenant\InepIdentifier;
use App\Models\Tenant\School;
use App\Models\Tenant\StaffMember;
use App\Models\Tenant\Student;
use Tests\TestCase;

class IdentificadoresInepTest extends TestCase
{
    private const A = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

    private const B = '0b1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

    private function escola(): School
    {
        return new School(['name' => 'Escola Fictícia', 'inep_code' => '35000001']);
    }

    private function aluno(School $escola): Registro30Aluno
    {
        $aluno = (new Student)->setDateFormat('Y-m-d H:i:s')->fill([
            'full_name' => 'Aluno Fictício', 'birth_date' => '2018-03-01', 'cpf' => '52998224725',
            'sex' => 'female', 'race_color' => 'parda', 'nationality' => 'brasileira',
        ]);
        $aluno->id = self::A;

        return Registro30Aluno::para($escola, $aluno, null, null, null, 2026);
    }

    private function identificador(string $tipo, string $entidade, string $codigo): InepIdentifier
    {
        return new InepIdentifier(['kind' => $tipo, 'entity_id' => $entidade, 'inep_code' => $codigo, 'census_year' => 2025]);
    }

    private function projetar(array $ids): Registro30Aluno
    {
        $escola = $this->escola();
        $registro = $this->aluno($escola);
        (new IdentificadoresInep($ids))->pessoa(InepIdentifier::STUDENT, self::A, $escola, Leiaute::do(2026), $registro);

        return $registro;
    }

    public function test_dois_ids_do_mesmo_cadastro_sao_recusa_sem_escolha(): void
    {
        // O índice único impede esta situação no schema atual. Testar o
        // resolvedor com dados sintéticos em memória, sem remover restrições.
        $registro = $this->projetar([
            $this->identificador(InepIdentifier::STUDENT, self::A, '123456789012'),
            $this->identificador(InepIdentifier::STUDENT, self::A, '987654321098'),
        ]);
        $this->assertNull($registro->valores[4]);
        $p = collect($registro->pendencias)->firstWhere('regra', 'identificacao_inep_multiplo');
        $this->assertNotNull($p);
        $this->assertTrue($p->recusa());
        $this->assertStringNotContainsString('123456789012', $p->mensagem);
        $this->assertStringNotContainsString('987654321098', $p->mensagem);
    }

    public function test_formato_invalido_e_recusa_sem_refletir_valor(): void
    {
        foreach (['123', '12345678901X', '1234567890123', ''] as $codigo) {
            $registro = $this->projetar([$this->identificador(InepIdentifier::STUDENT, self::A, $codigo)]);
            $this->assertNull($registro->valores[4]);
            $p = collect($registro->pendencias)->firstWhere('regra', 'identificacao_inep_formato');
            $this->assertNotNull($p);
            $this->assertTrue($p->recusa());
            if ($codigo !== '') {
                $this->assertStringNotContainsString($codigo, $p->mensagem);
            }
        }
    }

    public function test_ausencia_de_id_e_tipo_diferente_nao_inferem_identidade(): void
    {
        $escola = $this->escola();
        $original = $this->aluno($escola);
        $registro = $this->projetar([
            $this->identificador(InepIdentifier::STAFF_MEMBER, self::A, '123456789012'),
            $this->identificador(InepIdentifier::STUDENT, self::B, '987654321098'),
        ]);
        $this->assertNull($registro->valores[4]);
        $this->assertEquals($original->pendencias, $registro->pendencias);
    }

    public function test_mesmo_codigo_em_turma_nao_e_conflito_e_cpf_so_inep_confere(): void
    {
        $codigo = '000000000001';
        $registro = $this->projetar([
            $this->identificador(InepIdentifier::STUDENT, self::A, $codigo),
            $this->identificador(InepIdentifier::SCHOOL_CLASS, self::B, $codigo),
        ]);
        $this->assertSame($codigo, $registro->valores[4]);
        $aviso = collect($registro->pendencias)->firstWhere('regra', '30.5.5');
        $this->assertNotNull($aviso);
        $this->assertSame(Pendencia::AVISO, $aviso->gravidade);
        $this->assertStringNotContainsString($codigo, $aviso->mensagem);
        $this->assertStringNotContainsString('52998224725', $aviso->mensagem);
    }

    public function test_codigo_proprio_divergente_impede_uso_do_id_no_vinculo(): void
    {
        $escola = $this->escola();
        $servidor = new StaffMember(['id' => self::B, 'full_name' => 'Servidor Fictício', 'role' => 'director']);
        $registro = Registro40::para($escola, $servidor, null, null, 2026);
        $ids = new IdentificadoresInep([$this->identificador(InepIdentifier::STAFF_MEMBER, self::A, '123456789012')]);
        $ids->pessoa(InepIdentifier::STAFF_MEMBER, self::A, $escola, Leiaute::do(2026), $registro);
        $this->assertNull($registro->valores[4]);
        $this->assertTrue(collect($registro->pendencias)->contains(fn (Pendencia $p) => $p->regra === 'identificacao_inep_escopo' && $p->recusa()));
    }
}
