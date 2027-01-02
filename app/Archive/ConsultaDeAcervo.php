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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class ConsultaDeAcervo
{
    public function __construct(
        private readonly TenantContext $contexto,
        private readonly TwoFactorSession $segundoFator,
        private readonly LeituraDeOriginal $leitura,
        private readonly AuditTrail $auditoria,
    ) {}

    private function escopo(Request $request, string $escola, string $aluno, bool $recente = false, bool $travar = false): array
    {
        $municipio = $this->contexto->current()?->fresh();
        $user = $request->user()?->fresh();
        abort_unless($municipio !== null && $user !== null, 404);
        abort_unless($recente
            ? $this->segundoFator->isRecentlyVerifiedWithoutBypass($request, $user)
            : $this->segundoFator->isVerifiedWithoutBypass($request, $user), 403);
        $unidade = School::query()->where('status', 'active')->whereKey($escola)
            ->when($travar, fn ($q) => $q->sharedLock())->first();
        abort_unless($unidade !== null && Gate::forUser($user)->allows('viewArchive', [$unidade, $municipio]), 404);
        $pessoa = Student::query()->whereKey($aluno)->whereHas('enrollments', fn ($q) => $q->where('school_id', $escola)->where('status', 'active'))
            ->when($travar, fn ($q) => $q->sharedLock())->first();
        abort_unless($pessoa !== null, 404);
        // Auditoria de 02/01/2027 (AU-006): o vínculo do ano anterior continua
        // ativo até o fechamento do ano, então o aluno pode ter duas matrículas
        // ativas nesta escola. Vale a do ano letivo mais recente, como no
        // recebimento (RecebimentoDeOriginal).
        $ano = StudentEnrollment::query()->where('student_enrollments.school_id', $escola)
            ->where('student_enrollments.student_id', $aluno)->where('student_enrollments.status', 'active')
            ->join('school_years', 'school_years.id', '=', 'student_enrollments.school_year_id')
            ->max('school_years.year');
        abort_unless($ano !== null, 404);
        $vinculos = StudentEnrollment::query()->where('school_id', $escola)->where('student_id', $aluno)
            ->where('status', 'active')->whereHas('schoolYear', fn ($q) => $q->where('year', $ano))
            ->orderBy('id')->when($travar, fn ($q) => $q->sharedLock())->limit(2)->get(['id']);
        abort_unless($vinculos->count() === 1, 404);

        return [$municipio, $unidade, $pessoa, $user];
    }

    public function listar(Request $request, string $escola, string $aluno): array
    {
        return DB::connection('tenant')->transaction(function () use ($request, $escola, $aluno): array {
            [$municipality, $school, $student, $user] = $this->escopo($request, $escola, $aluno, travar: true);
            // Não selecionar hash/chave nem carregar o modelo Original completo.
            $linhas = DB::connection('tenant')->table('archive_documents as d')
                ->join('archive_document_versions as v', fn ($j) => $j->on('v.document_id', '=', 'd.id')->on('v.school_id', '=', 'd.school_id')->on('v.student_id', '=', 'd.student_id'))
                ->join('archive_originals as o', fn ($j) => $j->on('o.id', '=', 'v.original_id')->on('o.document_id', '=', 'v.document_id')->on('o.school_id', '=', 'v.school_id')->on('o.student_id', '=', 'v.student_id'))
                ->where('d.school_id', $escola)->where('d.student_id', $aluno)->where('d.series', 'prior_school_transcript')
                ->orderBy('d.recorded_at')->orderBy('d.id')->orderBy('v.version_number')
                ->get(['d.id as document_id', 'd.school_year_id', 'd.status as document_status', 'v.id as version_id',
                    'v.version_number', 'v.received_at', 'v.source_type', 'v.status as version_status',
                    'o.mime_type', 'o.size_bytes', 'o.status as original_status']);
            $this->escopo($request, $escola, $aluno);
            $documentos = [];
            foreach ($linhas as $linha) {
                $documentos[$linha->document_id]['estado'] = $linha->document_status;
                $documentos[$linha->document_id]['versoes'][] = [
                    'id' => $linha->version_id,
                    'numero' => (int) $linha->version_number,
                    'recebido' => $linha->received_at,
                    'origem' => $linha->source_type,
                    'estado' => $linha->version_status,
                    'integridade' => $linha->original_status,
                    'tipo' => $linha->mime_type,
                    'tamanho' => (int) $linha->size_bytes,
                    'abrir' => $linha->original_status === 'available' && in_array($linha->mime_type, LimitesDoAcervo::MIMES, true),
                ];
                $this->auditoria->record('tenant', 'archive.metadata.viewed', 'archive_view', $linha->version_id, null, [
                    'document_id' => $linha->document_id, 'version_id' => $linha->version_id,
                    'school_id' => $escola, 'school_year_id' => $linha->school_year_id,
                    'version_number' => (int) $linha->version_number, 'result' => 'consultado',
                ], userId: $user->id);
            }
            if ($linhas->isEmpty()) {
                $this->auditoria->record('tenant', 'archive.metadata.viewed', 'archive_view', null, null, [
                    'school_id' => $escola, 'result' => 'sem_documentos',
                ], userId: $user->id);
            }
            $documentos = array_values($documentos);

            return compact('municipality', 'school', 'student', 'documentos');
        });
    }

    public function original(Request $request, string $escola, string $aluno, string $versaoId): array
    {
        return DB::connection('tenant')->transaction(function () use ($request, $escola, $aluno, $versaoId): array {
            [$municipio, , , $user] = $this->escopo($request, $escola, $aluno, recente: true, travar: true);
            $versao = ArchiveDocumentVersion::query()->where('school_id', $escola)->where('student_id', $aluno)->find($versaoId);
            abort_unless($versao !== null, 404);
            $documento = ArchiveDocument::query()->where('school_id', $escola)->where('student_id', $aluno)
                ->where('series', 'prior_school_transcript')->find($versao->document_id);
            abort_unless($documento !== null, 404);
            $original = ArchiveOriginal::query()->where('school_id', $escola)->where('student_id', $aluno)
                ->where('document_id', $documento->id)->lockForUpdate()->find($versao->original_id);
            abort_unless($original !== null, 404);
            if ($original->status !== 'available') {
                return ['resultado' => 'indisponivel'];
            }
            $lido = in_array($original->mime_type, LimitesDoAcervo::MIMES, true)
                ? $this->leitura->ler($municipio->id, $original->storage_key, $original->size_bytes, $original->sha256)
                : ['resultado' => 'ilegivel'];
            [, , , $user] = $this->escopo($request, $escola, $aluno, recente: true);
            if ($lido['resultado'] !== 'integro') {
                // Alterar somente status, nunca o hash/bytes catalogados.
                $original->status = 'integrity_mismatch';
                if (! $original->save()) {
                    throw new \RuntimeException('Falha ao registrar incidente do acervo.');
                }
                $this->auditoria->record('tenant', 'archive.integrity.failed', 'archive_integrity', $versao->id, null, [
                    'document_id' => $documento->id, 'version_id' => $versao->id,
                    'school_id' => $escola, 'result' => $lido['resultado'],
                ], userId: $user->id);

                // Retornar, não abortar dentro da transação: o incidente deve persistir.
                return ['resultado' => 'integridade'];
            }
            $this->auditoria->record('tenant', 'archive.original.viewed', 'archive_view', $versao->id, null, [
                'document_id' => $documento->id, 'version_id' => $versao->id, 'school_id' => $escola,
                'school_year_id' => $documento->school_year_id, 'version_number' => $versao->version_number,
                'result' => 'integro',
            ], userId: $user->id);

            return [
                'resultado' => 'integro', 'bytes' => $lido['bytes'],
                'tipo' => $original->mime_type, 'numero' => $versao->version_number,
            ];
        });
    }
}
