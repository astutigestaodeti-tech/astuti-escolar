<?php

namespace App\Archive;

use App\Audit\AuditTrail;
use App\Models\Tenant\ArchiveDocument;
use App\Models\Tenant\ArchiveDocumentVersion;
use App\Models\Tenant\ArchiveOriginal;
use App\Models\Tenant\School;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class RecebimentoDeOriginal
{
    public function __construct(
        private readonly TenantContext $contexto,
        private readonly TwoFactorSession $segundoFator,
        private readonly ValidadorDeOriginal $validador,
        private readonly DepositoPrivadoAcervo $deposito,
        private readonly AuditTrail $auditoria,
    ) {}

    /** Verifica escola antes de consultar a pessoa; custódia histórica não autorizada. */
    public function escopo(Request $request, string $escola, string $aluno, bool $gravar = false, bool $travar = false): array
    {
        $municipio = $this->contexto->current()?->fresh();
        $user = $request->user()?->fresh();
        abort_unless($municipio !== null && $user !== null, 403);
        abort_unless($gravar
            ? $this->segundoFator->isRecentlyVerifiedWithoutBypass($request, $user)
            : $this->segundoFator->isVerifiedWithoutBypass($request, $user), 403);
        $unidade = School::query()->where('status', 'active')->whereKey($escola)
            ->when($travar, fn ($q) => $q->sharedLock())->first();
        abort_unless($unidade !== null && Gate::forUser($user)->allows('receiveArchive', [$unidade, $municipio]), 403);
        $pessoa = Student::query()->whereKey($aluno)
            ->whereHas('enrollments', fn ($q) => $q->where('school_id', $escola)->where('status', 'active'))
            ->when($travar, fn ($q) => $q->lockForUpdate())->first();
        abort_unless($pessoa !== null, 403);
        // A matrícula é única por ano letivo, mas o vínculo do ano anterior
        // continua ativo até o fechamento do ano. A custódia fica com o
        // vínculo ativo do ano letivo mais recente desta escola.
        $ano = StudentEnrollment::query()->where('student_enrollments.school_id', $escola)
            ->where('student_enrollments.student_id', $aluno)->where('student_enrollments.status', 'active')
            ->join('school_years', 'school_years.id', '=', 'student_enrollments.school_year_id')
            ->max('school_years.year');
        abort_unless($ano !== null, 403);
        $vinculos = StudentEnrollment::query()->where('school_id', $escola)->where('student_id', $aluno)
            ->where('status', 'active')->whereHas('schoolYear', fn ($q) => $q->where('year', $ano))
            ->orderBy('id')->when($travar, fn ($q) => $q->lockForUpdate())->limit(2)->get();
        abort_unless($vinculos->count() === 1, 409, 'Confirme o vínculo escolar ativo antes do recebimento.');

        return [$municipio, $unidade, $pessoa, $vinculos->first(), $user];
    }

    public function documento(?string $id, string $escola, string $aluno): ?ArchiveDocument
    {
        if ($id === null) {
            return null;
        }
        abort_unless(Str::isUuid($id), 403);
        $documento = ArchiveDocument::query()->where('school_id', $escola)->where('student_id', $aluno)
            ->where('series', 'prior_school_transcript')->where('status', 'active')->find($id);
        abort_unless($documento !== null, 403);

        return $documento;
    }

    public function receber(Request $request, string $escola, string $aluno): array
    {
        [, , , , $user] = $this->escopo($request, $escola, $aluno, gravar: true);
        $operacao = (string) Str::uuid();
        $locais = null;
        try {
            // Não validar pelo nome, extensão, Content-Type ou tamanho informado.
            $arquivos = $request->allFiles();
            $arquivo = $arquivos['arquivo'] ?? null;
            if (count($arquivos) !== LimitesDoAcervo::MAX_ARQUIVOS || ! $arquivo instanceof UploadedFile) {
                throw new FalhaDeRecebimento('um_arquivo');
            }
            if (! $arquivo->isValid()) {
                throw new FalhaDeRecebimento(in_array($arquivo->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                    ? 'grande_demais' : 'arquivo_truncado');
            }
            $origem = $request->input('origem');
            if (! in_array($origem, ['physical_scan', 'digital_received'], true)) {
                throw new FalhaDeRecebimento('origem_invalida');
            }
            $documentoId = $request->input('documento');
            abort_unless($documentoId === null || is_string($documentoId), 403);
            $this->documento($documentoId, $escola, $aluno);
            $temporario = $arquivo->getPathname();
            if (! $this->deposito->temporarioPrivado($temporario)) {
                throw new FalhaDeRecebimento('ilegivel');
            }
            $validacao = $this->validador->validar($temporario);
            if (! $validacao->aceito) {
                throw new FalhaDeRecebimento($validacao->motivo);
            }

            // A trava da pessoa serializa reenvios em toda a escola, inclusive
            // quando o primeiro documento ainda não existe. Não há retry automático
            // da transação com efeitos de disco.
            $resultado = DB::connection('tenant')->transaction(function () use ($request, $escola, $aluno, $origem, $documentoId, $temporario, $validacao, $operacao, &$locais): array {
                [$municipio, , , $vinculo, $user] = $this->escopo($request, $escola, $aluno, gravar: true, travar: true);
                $documento = $this->documento($documentoId, $escola, $aluno);
                $duplicado = ArchiveDocumentVersion::query()->where('school_id', $escola)->where('student_id', $aluno)
                    ->whereHas('original', fn ($q) => $q->where('school_id', $escola)->where('student_id', $aluno)
                        ->where('sha256', $validacao->sha256)->where('size_bytes', $validacao->tamanhoBytes))
                    ->orderBy('received_at')->orderBy('id')->first();
                if ($duplicado !== null) {
                    $this->auditoria->record('tenant', 'archive.duplicate.detected', 'archive_receipt_result', null, null, [
                        'operation_id' => $operacao, 'school_id' => $escola, 'document_id' => $duplicado->document_id,
                        'version_id' => $duplicado->id, 'reason_code' => 'duplicado',
                    ], userId: $user->id);

                    return $this->resumo($duplicado, true);
                }
                $chave = (string) Str::uuid();
                $locais = $this->deposito->gravar($municipio->id, $chave, $temporario, $validacao);
                // Revalidar autoria, 2FA e custódia imediatamente antes dos INSERTs.
                [, , , $atual, $user] = $this->escopo($request, $escola, $aluno, gravar: true, travar: true);
                abort_unless($atual->id === $vinculo->id, 403);
                $documento = $this->documento($documentoId, $escola, $aluno);
                $agora = now();
                if ($documento === null) {
                    $documento = ArchiveDocument::query()->create([
                        'id' => (string) Str::uuid(), 'school_id' => $escola, 'student_id' => $aluno,
                        'custody_enrollment_id' => $vinculo->id, 'school_year_id' => $vinculo->school_year_id,
                        'series' => 'prior_school_transcript', 'source_type' => $origem, 'status' => 'active',
                        'recorded_by' => $user->id, 'recorded_at' => $agora,
                    ]);
                }
                $numero = (int) ArchiveDocumentVersion::query()->where('document_id', $documento->id)
                    ->where('school_id', $escola)->where('student_id', $aluno)->max('version_number') + 1;
                $original = ArchiveOriginal::query()->create([
                    'id' => (string) Str::uuid(), 'document_id' => $documento->id, 'school_id' => $escola,
                    'student_id' => $aluno, 'storage_key' => $chave, 'mime_type' => $validacao->mime,
                    'size_bytes' => $validacao->tamanhoBytes, 'sha256' => $validacao->sha256,
                    'received_at' => $agora, 'status' => 'available',
                ]);
                $versao = ArchiveDocumentVersion::query()->create([
                    'id' => (string) Str::uuid(), 'document_id' => $documento->id, 'school_id' => $escola,
                    'student_id' => $aluno, 'original_id' => $original->id, 'version_number' => $numero,
                    'received_at' => $agora, 'received_by' => $user->id, 'source_type' => $origem,
                    'reason_code' => $numero === 1 ? null : 'additional_receipt', 'status' => 'pending_review',
                ]);
                $this->auditoria->record('tenant', 'archive.version.received', 'archive_receipt', $versao->id, null, [
                    'document_id' => $documento->id, 'version_id' => $versao->id, 'school_id' => $escola,
                    'school_year_id' => $documento->school_year_id, 'series' => $documento->series,
                    'version_number' => $numero, 'source_type' => $origem, 'status' => 'pending_review',
                ], userId: $user->id);

                return $this->resumo($versao, false);
            });
        } catch (HttpExceptionInterface $e) {
            // Sem evento que confirme existência de pessoa/documento a um perfil revogado.
            throw $e;
        } catch (Throwable $e) {
            $codigo = $e instanceof FalhaDeRecebimento ? $e->codigo : 'registro';
            // Não propagar/reportar a exceção original: QueryException pode conter
            // bindings de hash/chave, e erros de filesystem podem conter caminhos.
            try {
                $this->auditoria->record('tenant', 'archive.receive.failed', 'archive_receipt_result', null, null, [
                    'operation_id' => $operacao, 'school_id' => $escola, 'reason_code' => $codigo,
                ], userId: $user->id);
            } catch (Throwable) {
                // Se o banco/auditoria estiver indisponível, não alegar sucesso.
                throw new FalhaDeRecebimento('registro');
            }

            throw new FalhaDeRecebimento($codigo);
        }
        if ($locais !== null) {
            $this->deposito->confirmar($locais);
        }

        return $resultado;
    }

    private function resumo(ArchiveDocumentVersion $versao, bool $duplicado): array
    {
        return [
            'documento' => $versao->document_id, 'versao' => $versao->id,
            'numero' => $versao->version_number, 'duplicado' => $duplicado,
        ];
    }
}
