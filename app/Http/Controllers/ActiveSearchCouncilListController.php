<?php

namespace App\Http\Controllers;

use App\Academics\SchoolYearReference;
use App\Attendance\ActiveSearchAlerts;
use App\Attendance\AttendanceCommunication;
use App\Audit\AuditTrail;
use App\Models\Tenant\Guardian;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Relação dos alunos com faltas acima do limite para o aviso ao Conselho Tutelar
 * (LDB, art. 12, VIII, com redação da Lei 13.803/2019). Usa o mesmo gatilho legal
 * da busca ativa, calculado com os parâmetros do ano letivo.
 */
final class ActiveSearchCouncilListController extends Controller
{
    public function __invoke(Request $request, string $municipio, string $escola, ActiveSearchAlerts $alerts): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        abort_if(app(AttendanceCommunication::class)->roles($request->user(), $municipality, $school) === [], 403);
        $years = SchoolYear::query()->orderByDesc('year')->get();
        $input = $request->validate([
            'ano' => ['nullable', 'integer', Rule::in($years->pluck('year')->all())],
            'turma' => ['nullable', 'uuid'],
        ]);
        $year = SchoolYearReference::select($years, $input['ano'] ?? null, byNumber: true)->year;

        $rows = collect();
        $classes = collect();
        if ($year !== null) {
            $enrollments = $alerts->enrollments($school, $year);
            $classes = $enrollments->pluck('schoolClass')->filter()->unique('id')->sortBy('name')->values();
            if (isset($input['turma'])) {
                abort_unless($classes->contains('id', $input['turma']), 404);
                $enrollments = $enrollments->where('school_class_id', $input['turma'])->values();
            }
            $summaries = $alerts->summaries($school, $year, $enrollments, today());
            $legal = $enrollments->filter(fn (StudentEnrollment $e): bool => ($summaries[$e->id]['legal_trigger'] ?? false) || ($summaries[$e->id]['legal_review'] ?? false));
            $documents = IssuedDocument::query()->where('school_id', $school->id)->where('snapshot_school_year', $year->year)
                ->whereNotNull('legal_trigger_key')->whereNull('revoked_at')->whereIn('enrollment_id', $legal->pluck('id'))
                ->orderByDesc('issued_at')->get(['enrollment_id', 'issued_at', 'sent_on', 'received_on'])->groupBy('enrollment_id');
            $rows = $legal->map(function (StudentEnrollment $e) use ($summaries, $documents): array {
                $s = $summaries[$e->id]['annual'] ?? [];
                $conferir = (bool) ($summaries[$e->id]['legal_review'] ?? false);
                $responsavel = app(AttendanceCommunication::class)->recipients($e->student_id)->first()?->guardian;
                $documento = $documents->get($e->id)?->first();

                return [
                    'aluno' => $e->student?->full_name,
                    'nascimento' => $e->student?->birth_date?->format('d/m/Y'),
                    'turma' => $e->schoolClass?->name,
                    'frequencia' => $s['frequency'] ?? null,
                    'faltas' => (int) ($s['absent'] ?? 0) + (int) ($s['justified'] ?? 0),
                    'justificadas' => (int) ($s['justified'] ?? 0),
                    'limite' => $s['legal_limit'] ?? null,
                    'conferir' => $conferir,
                    'responsavel' => $responsavel?->full_name,
                    'telefone' => Guardian::formatPhone($responsavel?->phone),
                    'oficio' => $documento === null ? null : ($documento->received_on !== null ? 'Recebido em '.$documento->received_on->format('d/m/Y')
                        : ($documento->sent_on !== null ? 'Enviado em '.$documento->sent_on->format('d/m/Y') : 'Emitido em '.$documento->issued_at->timezone('America/Sao_Paulo')->format('d/m/Y'))),
                ];
            })->sortBy(fn (array $r): string => Str::lower(Str::ascii((string) $r['aluno'])))->values();
            app(AuditTrail::class)->record('tenant', 'active_search.council_list.viewed', School::class, $school->id, null, ['ano' => $year->year, 'quantidade' => $rows->count()], userId: $request->user()->id);
        }

        return response()->view('active-search.council-list', [
            'municipality' => $municipality,
            'school' => $school,
            'year' => $year,
            'classes' => $classes,
            'selectedClass' => $input['turma'] ?? null,
            'rows' => $rows,
        ])->header('Cache-Control', 'no-store, private');
    }
}
