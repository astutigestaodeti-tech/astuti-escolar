<?php

namespace Tests\Feature\Documents;

use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\Student;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Tests\Support\CertificadoTelasFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class CompletionCertificateTest extends TwoMunicipalityTestCase
{
    use CertificadoTelasFixtures;

    public function test_emissao_recusa_matricula_sem_conclusao_e_serie_intermediaria(): void
    {
        $this->travelTo(Carbon::parse('2027-12-18 15:00:00'));
        [$student, $entry] = $this->certificadoFixture(false);
        [$other, $intermediate] = $this->certificadoFixture(true, '8º Ano A');
        $this->entrarCertificado();

        foreach ([[$student, $entry], [$other, $intermediate]] as [$id, $enrollment]) {
            $this->post($this->certificadoBase($id), ['matricula' => $enrollment])->assertStatus(303)->assertSessionHasErrors('certificado');
        }
        $this->assertSame(0, app(TenantContext::class)->runFor($this->municipioA, fn () => IssuedDocument::query()->count()));
    }

    public function test_snapshot_verificacao_sem_nome_revogacao_e_ficha_sem_dados_do_aluno(): void
    {
        $this->travelTo(Carbon::parse('2027-12-18 15:00:00'));
        [$student, $entry] = $this->certificadoFixture();
        $this->entrarCertificado();
        $base = $this->certificadoBase($student);
        $this->post($base, ['matricula' => $entry, 'livro' => '10', 'folha' => '20', 'registro' => '30'])->assertStatus(303)->assertSessionHasNoErrors();
        $document = app(TenantContext::class)->runFor($this->municipioA, fn () => IssuedDocument::query()->where('kind', 'completion_certificate')->sole());
        app(TenantContext::class)->runFor($this->municipioA, function () use ($student): void {
            Student::query()->findOrFail($student)->forceFill(['full_name' => 'Nome Fictício Alterado'])->save();
        });
        $this->get($base.'/'.$document->id)->assertOk()->assertSee('Estudante Fictício Certificado')->assertDontSee('Nome Fictício Alterado')
            ->assertSee('Livro: 10')->assertSee('com data de nascimento em 10/03/2013, natural de Monte Sereno/SP, RA ')->assertSee($document->declaration_snapshot['sha256'])->assertSee('documento-paisagem');
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $public = '/verificar/'.$document->verification_code;
        $this->get($public)->assertOk()->assertSee('Documento válido')->assertDontSee('Estudante Fictício Certificado')->assertDontSee('Nome Fictício Alterado');
        $this->post($public, ['hash' => $document->declaration_snapshot['sha256']])->assertOk()->assertSee('Impressão digital confere');
        $this->post($base.'/'.$document->id.'/revogar', ['motivo' => 'Correção administrativa necessária'])->assertStatus(303);
        $this->get($public)->assertOk()->assertSee('Documento revogado')->assertDontSee('Correção administrativa necessária');
        $this->get($base.'/'.$document->id)->assertOk()->assertSee('DOCUMENTO REVOGADO');
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/matriculas/ficha-em-branco')->assertOk()
            ->assertSee('Assinatura do responsável')->assertSee('Assinatura da escola')->assertSee('documento-retrato')
            ->assertDontSee('Estudante Fictício Certificado')->assertDontSee('Nome Fictício Alterado')->assertDontSee($student);
    }

    public function test_escopo_e_papel_sao_exigidos(): void
    {
        $this->travelTo(Carbon::parse('2027-12-18 15:00:00'));
        [$student, $entry] = $this->certificadoFixture();
        $this->entrarCertificado('teacher');
        $base = $this->certificadoBase($student);
        $this->get($base)->assertForbidden();
        $this->post($base, ['matricula' => $entry])->assertForbidden();
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/matriculas/ficha-em-branco')->assertForbidden();
        $this->entrarCertificado('school_director', self::ESCOLA_A2);
        $this->get($base)->assertForbidden();
        $this->post($base, ['matricula' => $entry])->assertForbidden();
    }

    public function test_escritas_exigem_segundo_fator_recente(): void
    {
        $this->travelTo(Carbon::parse('2027-12-18 15:00:00'));
        [$student, $entry] = $this->certificadoFixture();
        $this->entrarCertificado('school_director');
        $base = $this->certificadoBase($student);
        $this->post($base, ['matricula' => $entry])->assertStatus(303)->assertSessionHasNoErrors();
        $document = app(TenantContext::class)->runFor($this->municipioA, fn () => IssuedDocument::query()->where('kind', 'completion_certificate')->sole());
        $this->travel(16)->minutes();
        $this->post($base, ['matricula' => $entry])->assertRedirect(route('two-factor.challenge'));
        $this->post($base.'/'.$document->id.'/revogar', ['motivo' => 'Correção administrativa necessária'])->assertRedirect(route('two-factor.challenge'));
        $this->assertNull(app(TenantContext::class)->runFor($this->municipioA, fn () => IssuedDocument::query()->findOrFail($document->id)->revoked_at));
    }

    public function test_pre_escola_recebe_declaracao_e_nao_certificado(): void
    {
        $this->travelTo(Carbon::parse('2027-12-18 15:00:00'));
        [$student, $entry] = $this->certificadoFixture(true, 'Pré II', 'Educação infantil', 'acompanhado');
        $this->entrarCertificado();
        $base = $this->certificadoBase($student);
        $this->post($base, ['matricula' => $entry])->assertStatus(303)->assertSessionHasNoErrors();
        $document = app(TenantContext::class)->runFor($this->municipioA, fn () => IssuedDocument::query()->where('kind', 'infant_stage_declaration')->sole());
        $this->get($base.'/'.$document->id)->assertOk()->assertSee('Declaração de conclusão da etapa da educação infantil');
    }

    public function test_segunda_emissao_exige_revogar_a_primeira(): void
    {
        $this->travelTo(Carbon::parse('2027-12-18 15:00:00'));
        [$student, $entry] = $this->certificadoFixture();
        $this->entrarCertificado();
        $base = $this->certificadoBase($student);
        $this->post($base, ['matricula' => $entry])->assertStatus(303)->assertSessionHasNoErrors();
        $this->post($base, ['matricula' => $entry])->assertStatus(303)->assertSessionHasErrors('certificado');
        $this->get($base)->assertOk()->assertDontSee('name="matricula"', false)->assertSee('Abrir documento');
        $first = app(TenantContext::class)->runFor($this->municipioA, fn () => IssuedDocument::query()->where('kind', 'completion_certificate')->sole());
        $this->post($base.'/'.$first->id.'/revogar', ['motivo' => 'Correção administrativa necessária'])->assertStatus(303);
        $this->get($base)->assertOk()->assertSee('name="matricula"', false);
        $this->post($base, ['matricula' => $entry])->assertStatus(303)->assertSessionHasNoErrors();
        $this->assertSame(2, app(TenantContext::class)->runFor($this->municipioA, fn () => IssuedDocument::query()->where('kind', 'completion_certificate')->count()));
    }
}
