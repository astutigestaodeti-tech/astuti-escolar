<?php

namespace Tests\Feature\Documents;

use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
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

    public function test_lista_tem_um_aluno_por_linha_busca_filtros_e_total(): void
    {
        // Auditoria de 02/01/2027: a lista repetia o aluno (uma linha por matrícula),
        // sem busca, filtros nem total.
        $this->travelTo(Carbon::parse('2027-12-18 15:00:00'));
        [$student] = $this->certificadoFixture(false, '8º Ano A');
        app(TenantContext::class)->runFor($this->municipioA, function () use ($student): void {
            $year = SchoolYear::query()->create(['id' => (string) Str::uuid(), 'year' => 2026,
                'start_date' => '2026-02-01', 'end_date' => '2026-12-18', 'status' => 'completed']);
            $class = SchoolClass::query()->create(['id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year->id, 'name' => '7º Ano A', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'completed']);
            StudentEnrollment::query()->create(['id' => (string) Str::uuid(), 'student_id' => $student, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year->id, 'school_class_id' => $class->id, 'status' => 'completed']);
        });
        $this->certificadoFixture(false, '9º Ano B');
        app(TenantContext::class)->runFor($this->municipioA, fn () => Student::query()->whereKeyNot($student)->get()->each(fn (Student $item) => $item->forceFill(['full_name' => 'Conceição Fictícia Araújo'])->save()));
        $this->entrarCertificado();
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/certificados';

        $page = $this->get($url)->assertOk()->assertSee('Certificados de conclusão')->assertSee('Total: 2 alunos')
            ->assertSee('data-pesquisa-viva="resultados-certificados"', false);
        $this->assertSame(1, substr_count($page->getContent(), '>Estudante Fictício Certificado<'));
        $this->assertSame('8º Ano A', $page->viewData('students')->first(fn ($item) => $item->id === $student)->enrollments->first()->schoolClass->name);
        $this->get($url.'?busca=conceicao')->assertOk()->assertSee('Conceição Fictícia Araújo')->assertDontSee('>Estudante Fictício Certificado<', false)->assertSee('Total: 1 aluno');
        $year2026 = app(TenantContext::class)->runFor($this->municipioA, fn (): string => SchoolYear::query()->where('year', 2026)->value('id'));
        $this->get($url.'?ano='.$year2026)->assertOk()->assertSee('7º Ano A')->assertSee('Total: 1 aluno')->assertDontSee('Conceição Fictícia Araújo');
        $this->get($url.'?ano='.Str::uuid())->assertNotFound();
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
