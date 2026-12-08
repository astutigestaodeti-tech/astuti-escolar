<?php

namespace Tests\Feature\Documents;

use App\Models\Tenant\ArchiveDocument;
use App\Models\Tenant\ArchiveDocumentVersion;
use App\Models\Tenant\ArchiveOriginal;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

final class ArchiveReceiptTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private const NOME_CLIENTE = 'nome-sigiloso-ficticio-nao-persistir.pdf';

    private string $aluno;

    private string $outroAluno;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        $this->travelTo(Carbon::parse('2027-10-15 15:00:00'));
        $this->tenant(function (): void {
            $ano = SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2027, 'status' => 'active',
                'start_date' => '2027-02-01', 'end_date' => '2027-12-15',
            ]);
            foreach ([self::ESCOLA_A1 => 'aluno', self::ESCOLA_A2 => 'outroAluno'] as $escola => $atributo) {
                $turma = SchoolClass::query()->create([
                    'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $ano->id,
                    'name' => 'Turma fictícia', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                    'shift' => 'Manhã', 'status' => 'active',
                ]);
                $pessoa = Student::query()->create([
                    'id' => (string) Str::uuid(), 'full_name' => 'Pessoa Fictícia '.($atributo === 'aluno' ? 'Alfa' : 'Beta'),
                ]);
                StudentEnrollment::query()->create([
                    'id' => (string) Str::uuid(), 'student_id' => $pessoa->id, 'school_id' => $escola,
                    'school_year_id' => $ano->id, 'school_class_id' => $turma->id, 'status' => 'active',
                    'started_at' => '2027-02-01',
                ]);
                $this->{$atributo} = $pessoa->id;
            }
        });
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function url(string $escola = self::ESCOLA_A1, ?string $aluno = null): string
    {
        return '/m/municipio-a/escolas/'.$escola.'/alunos/'.($aluno ?? $this->aluno).'/acervo/receber';
    }

    private function login(string $papel, array $escolas = []): void
    {
        $usuario = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($usuario, $this->municipioA, $papel, $escolas);
        $usuario->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($usuario)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
    }

    private function pdf(): string
    {
        $bytes = file_get_contents(base_path('tests/Fixtures/acervo/reportlab.pdf'));
        $this->assertNotFalse($bytes);

        return $bytes;
    }

    private function png(int $pixel = 127): string
    {
        $chunk = fn (string $tipo, string $dados): string => pack('N', strlen($dados)).$tipo.$dados.hash('crc32b', $tipo.$dados, true);

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 0, 0, 0, 0))
            .$chunk('IDAT', gzcompress("\0".chr($pixel))).$chunk('IEND', '');
    }

    private function dados(string $bytes, array $extra = []): array
    {
        return ['origem' => 'digital_received', 'arquivo' => UploadedFile::fake()->createWithContent(self::NOME_CLIENTE, $bytes), ...$extra];
    }

    private function contagens(int $documentos, int $versoes, int $originais): void
    {
        $this->tenant(function () use ($documentos, $versoes, $originais): void {
            $this->assertSame($documentos, ArchiveDocument::query()->count());
            $this->assertSame($versoes, ArchiveDocumentVersion::query()->count());
            $this->assertSame($originais, ArchiveOriginal::query()->count());
        });
    }

    private function pasta(string $tipo): string
    {
        return 'acervo/'.$this->municipioA->id.'/'.$tipo;
    }

    public function test_perfis_autorizados_e_duplicidade_nao_regravam_bytes(): void
    {
        $bytes = $this->pdf();
        $primeiro = null;
        foreach (['school_director', 'school_secretary', 'municipal_manager'] as $papel) {
            $this->login($papel, $papel === 'municipal_manager' ? [] : [self::ESCOLA_A1]);
            $this->get($this->url())->assertOk()->assertSee('Receber histórico de escola anterior')
                ->assertSee('Preserve o original físico')->assertDontSee(self::NOME_CLIENTE);
            $resposta = $this->post($this->url(), $this->dados($bytes), ['Accept' => 'application/json']);
            $resposta->assertStatus($primeiro === null ? 201 : 200);
            $this->assertStringContainsString('no-store', $resposta->headers->get('Cache-Control'));
            $json = $resposta->json();
            $this->assertSame(['documento', 'versao', 'numero', 'duplicado'], array_keys($json));
            $this->assertSame(1, $json['numero']);
            $this->assertSame($primeiro !== null, $json['duplicado']);
            if ($primeiro !== null) {
                $this->assertSame($primeiro['versao'], $json['versao']);
                $this->assertSame($primeiro['documento'], $json['documento']);
            }
            $primeiro ??= $json;
        }
        $this->contagens(1, 1, 1);
        $original = $this->tenant(fn () => ArchiveOriginal::query()->sole());
        // O modelo permanece vinculado ao tenant; os atributos já foram carregados.
        $this->assertTrue(Str::isUuid($original->storage_key));
        $this->assertSame('available', $original->status);
        $this->assertSame('application/pdf', $original->mime_type);
        $this->assertSame(strlen($bytes), $original->size_bytes);
        $this->assertSame(hash('sha256', $bytes), $original->sha256);
        $this->assertSame($bytes, Storage::disk('local')->get($this->pasta('objetos').'/'.$original->storage_key));
        $this->assertCount(1, Storage::disk('local')->allFiles($this->pasta('objetos')));
        $this->assertSame([], Storage::disk('local')->allFiles($this->pasta('quarentena')));
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertStringNotContainsString($original->storage_key, json_encode($primeiro, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($original->sha256, json_encode($primeiro, JSON_THROW_ON_ERROR));
        $this->tenant(function () use ($original): void {
            $documento = ArchiveDocument::query()->sole();
            $versao = ArchiveDocumentVersion::query()->sole();
            $this->assertSame('prior_school_transcript', $documento->series);
            $this->assertSame('pending_review', $versao->status);
            $this->assertSame($original->id, $versao->original_id);
            $logs = AuditLog::query()->where('action', 'like', 'archive.%')->get();
            $this->assertSame(1, $logs->where('action', 'archive.version.received')->count());
            $this->assertSame(2, $logs->where('action', 'archive.duplicate.detected')->count());
            $recebido = $logs->firstWhere('action', 'archive.version.received')->after;
            $this->assertEqualsCanonicalizing(['document_id', 'version_id', 'school_id', 'school_year_id', 'series', 'version_number', 'source_type', 'status'], array_keys($recebido));
            $conteudo = json_encode([$documento->getAttributes(), $versao->getAttributes(), $original->getAttributes(), $logs->toArray()], JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString(self::NOME_CLIENTE, $conteudo);
            $auditoria = json_encode($logs->toArray(), JSON_THROW_ON_ERROR);
            foreach ([$original->storage_key, $original->sha256, $this->aluno, 'Pessoa Fictícia'] as $proibido) {
                $this->assertStringNotContainsString($proibido, $auditoria);
            }
        });
    }

    public function test_vinculo_ativo_do_ano_anterior_nao_impede_recebimento_e_custodia_fica_no_ano_mais_recente(): void
    {
        // Renovação: o vínculo do ano anterior continua ativo até o fechamento do ano.
        $vinculoAtual = $this->tenant(function (): string {
            $anterior = SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2026, 'status' => 'active',
                'start_date' => '2026-02-01', 'end_date' => '2026-12-15',
            ]);
            $turma = SchoolClass::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $anterior->id,
                'name' => 'Turma fictícia anterior', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                'shift' => 'Manhã', 'status' => 'active',
            ]);
            StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $this->aluno, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $anterior->id, 'school_class_id' => $turma->id, 'status' => 'active',
                'started_at' => '2026-02-01',
            ]);

            return StudentEnrollment::query()->where('student_id', $this->aluno)
                ->whereHas('schoolYear', fn ($q) => $q->where('year', 2027))->sole()->id;
        });

        $this->login('school_secretary', [self::ESCOLA_A1]);
        $this->get($this->url())->assertOk();
        $this->post($this->url(), $this->dados($this->pdf()))->assertCreated();
        $this->tenant(fn () => $this->assertSame($vinculoAtual, ArchiveDocument::query()->sole()->custody_enrollment_id));
    }

    public function test_cada_perfil_autorizado_cria_original_distinto(): void
    {
        foreach (['school_director', 'school_secretary', 'municipal_manager'] as $i => $papel) {
            $this->login($papel, $papel === 'municipal_manager' ? [] : [self::ESCOLA_A1]);
            $response = $this->post($this->url(), $this->dados($this->png(40 + $i)));
            $response->assertCreated()->assertSee('Original recebido. A versão aguarda conferência humana.')
                ->assertDontSee(self::NOME_CLIENTE);
        }
        $this->contagens(3, 3, 3);
        $this->assertCount(3, Storage::disk('local')->allFiles($this->pasta('objetos')));
        $this->assertSame([], Storage::disk('local')->allFiles($this->pasta('quarentena')));
    }

    public function test_nova_versao_explicita_e_mesmos_bytes_em_outra_escola(): void
    {
        $this->login('municipal_manager');
        $a = $this->post($this->url(), $this->dados($this->pdf()), ['Accept' => 'application/json'])->assertCreated()->json();
        $b = $this->post($this->url(), $this->dados($this->png(), ['documento' => $a['documento']]), ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('numero', 2)->json();
        $this->assertSame($a['documento'], $b['documento']);
        $outra = $this->url(self::ESCOLA_A2, $this->outroAluno);
        $this->post($outra, $this->dados($this->pdf(), ['documento' => $a['documento']]), ['Accept' => 'application/json'])->assertForbidden();
        $c = $this->post($outra, $this->dados($this->pdf()), ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('duplicado', false)->json();
        $this->assertNotSame($a['documento'], $c['documento']);
        $this->contagens(2, 3, 3);
        $this->assertCount(3, Storage::disk('local')->allFiles($this->pasta('objetos')));
        $this->tenant(function () use ($b): void {
            $versao = ArchiveDocumentVersion::query()->findOrFail($b['versao']);
            $this->assertSame(1, $versao->previous_version_number);
            $this->assertSame('additional_receipt', $versao->reason_code);
        });
    }

    public function test_perfis_negados_e_escola_errada_nao_acessam_formulario_nem_envio(): void
    {
        foreach (['teacher', 'school_coordinator', 'school_director', 'school_secretary'] as $papel) {
            $escolas = in_array($papel, ['teacher', 'school_coordinator'], true) ? [self::ESCOLA_A1] : [self::ESCOLA_A2];
            $this->login($papel, $escolas);
            $this->get($this->url())->assertForbidden();
            $this->post($this->url(), $this->dados($this->pdf()), ['Accept' => 'application/json'])->assertForbidden();
        }
        $this->login('municipal_manager');
        $this->get($this->url(self::ESCOLA_A2))->assertForbidden();
        $this->post($this->url(self::ESCOLA_A2), $this->dados($this->pdf()), ['Accept' => 'application/json'])->assertForbidden();
        $this->contagens(0, 0, 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_confirmacao_recente_e_arquivo_unico_obrigatorios(): void
    {
        $usuario = $this->criarUsuario('sem-segundo-fator-acervo@example.invalid');
        $this->vincular($usuario, $this->municipioA, 'school_director', [self::ESCOLA_A1]);
        $usuario->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($usuario)->get($this->url())->assertRedirect(route('two-factor.challenge'));
        $this->post($this->url(), $this->dados($this->pdf()), ['Accept' => 'application/json'])->assertForbidden();
        $this->login('school_director', [self::ESCOLA_A1]);
        $this->travel(16)->minutes();
        $this->get($this->url())->assertOk();
        $this->post($this->url(), $this->dados($this->pdf()), ['Accept' => 'application/json'])->assertForbidden();
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->login('school_director', [self::ESCOLA_A1]);
        $arquivo = UploadedFile::fake()->createWithContent('outro-ficticio.pdf', $this->pdf());
        $this->post($this->url(), $this->dados($this->pdf(), ['outro' => $arquivo]), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('motivo', 'um_arquivo');
        $this->post($this->url(), $this->dados($this->pdf(), ['arquivo' => [$arquivo]]), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('motivo', 'um_arquivo');
        $this->contagens(0, 0, 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_recusa_nao_grava_original_e_audita_codigo(): void
    {
        $this->login('school_secretary', [self::ESCOLA_A1]);
        $this->post($this->url(), $this->dados('arquivo fictício que não é PDF'), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('motivo', 'formato_nao_permitido')->assertDontSee(self::NOME_CLIENTE);
        $this->contagens(0, 0, 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->tenant(function (): void {
            $falha = AuditLog::query()->where('action', 'archive.receive.failed')->sole();
            $this->assertSame('formato_nao_permitido', $falha->after['reason_code']);
            $this->assertEqualsCanonicalizing(['operation_id', 'school_id', 'reason_code'], array_keys($falha->after));
        });
    }

    public function test_falha_do_banco_preserva_quarentena_e_nao_vaza_detalhes(): void
    {
        $this->login('municipal_manager');
        $mensagens = [];
        Event::listen(MessageLogged::class, function (MessageLogged $evento) use (&$mensagens): void {
            $mensagens[] = $evento->message;
        });
        // Falha real de CHECK no INSERT, depois da gravação e antes do commit.
        ArchiveOriginal::creating(function (ArchiveOriginal $original): void {
            $original->status = 'estado_impossivel';
        });
        $bytes = $this->pdf();
        try {
            $resposta = $this->post($this->url(), $this->dados($bytes), ['Accept' => 'application/json'])
                ->assertStatus(503)->assertJsonPath('motivo', 'registro')->assertDontSee(self::NOME_CLIENTE);
        } finally {
            Event::forget('eloquent.creating: '.ArchiveOriginal::class);
        }
        $this->contagens(0, 0, 0);
        $quarentena = Storage::disk('local')->allFiles($this->pasta('quarentena'));
        $this->assertCount(1, $quarentena);
        $this->assertSame($bytes, Storage::disk('local')->get($quarentena[0]));
        $chave = basename($quarentena[0]);
        $this->assertTrue(Str::isUuid($chave));
        $this->assertStringNotContainsString($chave, $resposta->getContent());
        $this->assertStringNotContainsString(hash('sha256', $bytes), $resposta->getContent());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->tenant(function () use ($chave, $bytes, $mensagens): void {
            $this->assertSame(0, AuditLog::query()->where('action', 'archive.version.received')->count());
            $falha = AuditLog::query()->where('action', 'archive.receive.failed')->sole();
            $this->assertSame('registro', $falha->after['reason_code']);
            $texto = json_encode([$falha->toArray(), $mensagens], JSON_THROW_ON_ERROR);
            foreach ([$chave, hash('sha256', $bytes), self::NOME_CLIENTE, $this->aluno] as $proibido) {
                $this->assertStringNotContainsString($proibido, $texto);
            }
        });
    }
}
