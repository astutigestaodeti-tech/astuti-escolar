<?php

namespace App\Http\Controllers;

use App\Documents\EjaCompletionPreview;
use App\Documents\EjaCompletionRecords;
use App\Documents\EjaCompletionUnits;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\Tenant\StudentEjaCompletionVersion;
use App\Models\Tenant\StudentFinalResult;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class EjaCompletionController extends Controller
{
    public function index(
        Request $request,
        string $municipio,
        string $escola,
        EjaCompletionPreview $preview,
    ): Response {
        [$municipality, $school] = $this->scope($request, $escola);

        $policy = $preview->policy();

        $entries = $preview->entries($school)
            ->with([
                'student:id,full_name',
                'schoolClass:id,name,school_id,school_year_id',
                'schoolYear:id,year',
            ])
            ->orderByDesc('student_enrollments.school_year_id')
            ->orderBy('student_enrollments.id')
            ->paginate(25);

        $results = StudentFinalResult::query()
            ->whereIn('student_enrollment_id', $entries->pluck('id'))
            ->get([
                'id',
                'student_enrollment_id',
                'school_class_id',
                'result',
                'confirmed_at',
                'assessment_needs_review',
            ])
            ->keyBy('student_enrollment_id');

        // Última decisão da própria escola, sem expor registros de outras.
        $versions = StudentEjaCompletionVersion::query()
            ->where('school_id', $school->id)
            ->whereIn('student_id', $entries->pluck('student_id')->unique())
            ->selectRaw('DISTINCT ON (student_id) student_id, version, decision, recognized_minutes, policy_id')
            ->orderBy('student_id')
            ->orderByDesc('version')
            ->get()
            ->keyBy('student_id');

        return response()->view('documents.eja-completion-index', [
            'municipality' => $municipality,
            'school' => $school,
            'policy' => $policy,
            'entries' => $entries,
            'results' => $results,
            'versions' => $versions,
            'decisions' => EjaCompletionPreview::DECISIONS,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function show(
        Request $request,
        string $municipio,
        string $escola,
        string $matricula,
        EjaCompletionPreview $preview,
    ): Response {
        [$municipality, $school] = $this->scope($request, $escola);

        $entry = $preview->entries($school)
            ->with([
                'student:id,full_name',
                'schoolClass',
                'schoolYear',
            ])
            ->findOrFail($matricula);

        $policy = $preview->policy();

        $assessment = $preview->build($school, $entry, $policy);

        $historyQuery = StudentEjaCompletionVersion::query()
            ->where('school_id', $school->id)
            ->where('student_id', $entry->student_id);

        $latest = (clone $historyQuery)
            ->orderByDesc('version')
            ->first();

        $history = $historyQuery
            ->orderByDesc('version')
            ->paginate(15, [
                'id',
                'version',
                'decision',
                'policy_id',
                'required_minutes',
                'recognized_minutes',
                'reason_code',
                'completed_on',
                'confirmed_at',
            ], 'historico');

        $canConfirm = $policy !== null
            && $assessment['policyValid']
            && Gate::allows('confirmEjaCompletion', [$school, $municipality]);

        $canRecognize = $canConfirm
            && $assessment['approved']
            && $assessment['pending'] === [];

        return response()->view('documents.eja-completion-show', [
            'municipality' => $municipality,
            'school' => $school,
            'entry' => $entry,
            'policy' => $policy,
            'assessment' => $assessment,
            'history' => $history,
            'latest' => $latest,
            'canConfirm' => $canConfirm,
            'canRecognize' => $canRecognize,
            'decisions' => EjaCompletionPreview::DECISIONS,
            'reasons' => EjaCompletionPreview::REASONS,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(
        Request $request,
        string $municipio,
        string $escola,
        string $matricula,
        EjaCompletionPreview $preview,
        EjaCompletionRecords $records,
    ): RedirectResponse {
        [$municipality, $school] = $this->scope($request, $escola);

        $entry = $preview->entries($school)->findOrFail($matricula);

        $back = fn (): RedirectResponse => redirect()->route(
            'school.eja-completion.show',
            [$municipio, $escola, $matricula],
            303
        )->header('Cache-Control', 'private, no-store');

        if ($preview->policy() === null) {
            return $back()->withErrors([
                'decision' => 'O município ainda não possui política de conclusão da EJA cadastrada.',
            ]);
        }

        Gate::authorize('confirmEjaCompletion', [$school, $municipality]);

        $fields = [
            'policy_id',
            'expected_version',
            'decision',
            'reason_code',
            'completed_on',
            'sources',
            'ciencia',
        ];

        // Não aceitar campos adicionais, documentos ou textos livres.
        if ($request->allFiles() !== []
            || array_diff(array_keys($request->all()), [...$fields, '_token']) !== []) {
            return $back()->withErrors([
                'decision' => 'O formulário contém campos não permitidos.',
            ]);
        }

        $validator = Validator::make($request->only($fields), [
            'policy_id' => ['required', 'uuid'],
            'expected_version' => ['required', 'integer', 'between:0,2147483646'],
            'decision' => ['required', 'in:reconhecida,nao_reconhecida'],
            'reason_code' => ['required', 'in:'.implode(',', EjaCompletionRecords::REASONS)],
            'completed_on' => [
                'nullable',
                'date_format:Y-m-d',
                'before_or_equal:today',
                'required_if:decision,reconhecida',
                'prohibited_if:decision,nao_reconhecida',
            ],
            'sources' => ['sometimes', 'array', 'max:1000'],
            'sources.*' => [
                'nullable',
                'string',
                'max:80',
                'regex:/\A(?:rede|estudos_anteriores|aproveitamento_formal):[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D',
            ],
            'ciencia' => ['required', 'accepted'],
        ]);

        if ($validator->fails()) {
            return $back()->withErrors([
                'decision' => 'Confira a decisão, o motivo, a data, as fontes selecionadas e a ciência da conferência.',
            ]);
        }

        $data = $validator->validated();
        $selections = [];

        foreach ($data['sources'] ?? [] as $unitId => $source) {
            if (! EjaCompletionUnits::uuid($unitId)) {
                return $back()->withErrors([
                    'recognized_units' => 'Identificador de unidade curricular inválido.',
                ]);
            }

            if ($source === null || $source === '') {
                continue;
            }

            [$type, $sourceId] = explode(':', $source, 2);

            $selections[] = [
                'unit_id' => $unitId,
                'source_type' => $type,
                'source_id' => $sourceId,
            ];
        }

        try {
            $records->confirm(
                $request,
                $school->id,
                $entry->id,
                (int) $data['expected_version'],
                $data['decision'],
                $data['reason_code'],
                $data['completed_on'] ?? null,
                $selections,
                expectedPolicyId: $data['policy_id']
            );
        } catch (ValidationException $exception) {
            // As recusas do serviço são mensagens administrativas fixas.
            // Nunca guardar os dados da decisão em _old_input.
            return $back()->withErrors($exception->validator->errors());
        }

        return $back()->with(
            'status',
            'Decisão acadêmica registrada. Nenhum certificado foi emitido.'
        );
    }

    /** @return array{Municipality, School} */
    private function scope(Request $request, string $schoolId): array
    {
        $municipality = $request->attributes->get('astuti.municipality');

        abort_unless($municipality instanceof Municipality, 403);

        $school = School::query()
            ->where('status', 'active')
            ->findOrFail($schoolId);

        Gate::authorize('viewEjaCompletion', [$school, $municipality]);

        return [$municipality, $school];
    }
}
