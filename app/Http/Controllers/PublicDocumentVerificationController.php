<?php

namespace App\Http\Controllers;

use App\Documents\CompletionCertificate;
use App\Documents\VerificationCode;
use App\Models\Platform\Municipality;
use App\Models\Tenant\IssuedDocument;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class PublicDocumentVerificationController extends Controller
{
    /** Tela para digitar o código, para quem tem o papel e não leu o QR Code. */
    public function form(Request $request): Response
    {
        $typed = $request->query('codigo');
        if (is_string($typed) && trim($typed) !== '') {
            return redirect()->route('documents.verify', ['codigo' => self::normalize($typed)]);
        }

        return response()->view('documents.verify', ['info' => null, 'askCode' => true])->header('X-Robots-Tag', 'noindex, nofollow')->header('Cache-Control', 'private, no-store');
    }

    /** Aceita o código digitado em minúsculas, com espaços, pontos ou hífens. */
    public static function normalize(string $code): string
    {
        return mb_substr((string) preg_replace('/[^A-Z0-9]/', '', mb_strtoupper($code)), 0, 20);
    }

    public function __invoke(Request $request, string $codigo): Response
    {
        $codigo = self::normalize($codigo);
        // GET não compara; POST sem valor ou malformado sempre responde "não confere".
        $hash = $request->isMethod('POST') ? ($request->input('hash') ?? '') : null;
        $connections = config('tenancy.connections', []);
        $key = config('tenancy.deployed_db_key');
        // Sem a chave do município (notebook de teste), vale a única conexão configurada.
        // Com mais de uma Prefeitura configurada e sem chave, a consulta não adivinha.
        if ((! is_string($key) || $key === '') && is_array($connections) && count($connections) === 1) {
            $key = (string) array_key_first($connections);
        }
        if (! is_string($key) || ! is_array($connections) || ! isset($connections[$key])
            || preg_match('/\A[A-HJ-NP-Z2-9]{10}\z/D', $codigo) !== 1) {
            return $this->notFound();
        }

        $municipality = Municipality::query()->where('db_key', $key)->where('status', 'active')->first();
        if ($municipality === null) {
            return $this->notFound();
        }

        $info = app(TenantContext::class)->runFor($municipality, function () use ($codigo, $hash): ?array {
            $document = IssuedDocument::query()->where('verification_code', $codigo)->first();
            if ($document === null) {
                return null;
            }

            if ($document->kind === 'active_search_referral') {
                return [
                    'kind' => 'active_search_referral',
                    'status' => $document->revoked_at === null ? 'Documento válido' : 'Documento revogado',
                    'school' => $document->snapshot_school_name,
                    'issued' => $document->issued_at->format('d/m/Y'),
                ];
            }

            if ($document->kind === 'school_transcript') {
                return [
                    'kind' => 'school_transcript',
                    'status' => match ($document->transcriptStatus()) {
                        'Revogado' => 'Documento revogado',
                        'Substituído' => 'Documento substituído',
                        default => 'Documento válido',
                    },
                    'hash_matches' => $hash === null ? null : (is_string($hash)
                        && preg_match('/\\A[0-9a-fA-F]{64}\\z/D', trim($hash)) === 1
                        && hash_equals($document->transcript_sha256, strtolower(trim($hash)))),
                    'school' => $document->snapshot_school_name,
                    'issued' => $document->issued_at->format('d/m/Y'),
                ];
            }

            if (isset(IssuedDocument::CERTIFICATES[$document->kind])) {
                $snapshot = $document->declaration_snapshot;
                $valid = CompletionCertificate::validSnapshot($snapshot);

                return [
                    'kind' => $document->kind,
                    'status' => $document->revoked_at !== null ? 'Documento revogado' : ($valid ? 'Documento válido' : 'Documento inválido'),
                    'school' => $document->snapshot_school_name,
                    'issued' => $document->issued_at->format('d/m/Y'),
                    'hash_matches' => $hash === null ? null : (is_string($hash) && $valid && hash_equals($snapshot['sha256'], strtolower(trim($hash)))),
                ];
            }

            if (! isset(IssuedDocument::DECLARATIONS[$document->kind])) {
                return null;
            }

            return [
                'kind' => $document->kind,
                'status' => $document->revoked_at === null ? 'Documento válido' : 'Documento revogado',
                'student' => VerificationCode::abbreviate($document->snapshot_student_name),
                'school' => $document->snapshot_school_name,
                'year' => $document->snapshot_school_year,
                'stage' => $document->snapshot_stage,
                'issued' => $document->issued_at->format('d/m/Y'),
            ];
        });

        if ($info === null) {
            return $this->notFound();
        }

        return response()->view('documents.verify', ['info' => $info, 'codigo' => $codigo])->header('X-Robots-Tag', 'noindex, nofollow')->header('Cache-Control', 'private, no-store');
    }

    private function notFound(): Response
    {
        return response()->view('documents.verify', ['info' => null], 404)->header('X-Robots-Tag', 'noindex, nofollow')->header('Cache-Control', 'private, no-store');
    }
}
