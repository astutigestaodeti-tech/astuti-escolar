<?php

namespace App\Documents;

use App\Models\Tenant\IssuedDocument;
use InvalidArgumentException;

final class TranscriptArchiveReference
{
    /**
     * Contrato interno, somente leitura, para uma via já emitida no tenant ativo.
     * O chamador é responsável por autorização e auditoria de acesso.
     */
    public static function fromDocument(IssuedDocument $document): array
    {
        if (! $document->exists || $document->kind !== 'school_transcript') {
            throw new InvalidArgumentException('Referência exige uma via de histórico escolar emitida.');
        }

        $sources = [];
        foreach ($document->transcript_snapshot['years'] ?? [] as $year) {
            if (($year['source'] ?? null) !== 'anterior') {
                continue;
            }
            $sources[] = [
                'year' => $year['year'],
                'prior_school_year_id' => $year['prior_school_year_id'] ?? null,
                'revision_number' => $year['revision_number'] ?? null,
                'source_type' => $year['source_type'] ?? null,
                'source_reference' => $year['source_reference'] ?? null,
                'source_archive_id' => $year['source_archive_id'] ?? null,
            ];
        }

        return [
            'issued_document_id' => $document->id,
            'verification_code' => $document->verification_code,
            'version' => $document->versionNumber(),
            'previous_transcript_id' => $document->previous_transcript_id,
            'next_transcript_id' => $document->successor()->value('id'),
            'transcript_sha256' => $document->transcript_sha256,
            'file_sha256' => null,
            'sources' => $sources,
        ];
    }
}
