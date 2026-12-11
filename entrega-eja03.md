## **EJA03 - Tela de decisão da conclusão da EJA**

Base conferida: `feature/eja02-conclusao`, PR #526, head `1eec6485eeef94821b35973ec7c194b1971465cf`.

A implementação abaixo utiliza as tabelas da migração `000097`, sem necessidade de nova migração. Os arquivos existentes recebem somente alterações pontuais, identificadas pelas respectivas âncoras.

## **1. Arquivos novos**

`app/Documents/EjaCompletionPreview.php`

```
<?php

namespace App\Documents;

use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\EjaCompletionPolicy;
use App\Models\Tenant\School;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentPriorSchoolYear;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EjaCompletionPreview
{
    public const DECISIONS = [
        'reconhecida' => 'Conclusão reconhecida',
        'nao_reconhecida' => 'Conclusão não reconhecida',
    ];

    public const REASONS = [
        'integralizacao_confirmada' => 'Integralização curricular confirmada',
        'carga_insuficiente' => 'Carga horária insuficiente',
        'evidencia_pendente' => 'Evidência acadêmica pendente',
        'revisao_academica' => 'Revisão acadêmica necessária',
    ];

    public const AREAS = [
        'linguagens' => 'Linguagens',
        'matematica' => 'Matemática',
        'ciencias_natureza' => 'Ciências da Natureza',
        'ciencias_humanas' => 'Ciências Humanas',
    ];

    public function __construct(
        private readonly EjaCompletionEvidence $evidence,
    ) {}

    /**
     * A etapa é determinada pelo código da turma.
     * O código individual pode ser nulo em turma homogênea.
     */
    public function entries(School $school): Builder
    {
        return StudentEnrollment::query()
            ->where('student_enrollments.school_id', $school->id)
            ->whereIn('student_enrollments.status', ['active', 'completed'])
            ->where(function (Builder $query): void {
                $query->whereNull('student_enrollments.inep_stage_code')
                    ->orWhere('student_enrollments.inep_stage_code', 70);
            })
            ->whereHas('student', fn ($query) => $query->whereNull('deleted_at'))
            ->whereHas('schoolYear', fn ($query) => $query->where('status', '<>', 'planned'))
            ->whereHas('schoolClass', fn ($query) => $query
                ->whereColumn('school_classes.school_id', 'student_enrollments.school_id')
                ->whereColumn('school_classes.school_year_id', 'student_enrollments.school_year_id'))
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('school_class_census')
                    ->whereColumn(
                        'school_class_census.school_class_id',
                        'student_enrollments.school_class_id'
                    )
                    ->where('inep_stage_code', 70);
            })
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('class_year_closures')
                    ->whereColumn(
                        'class_year_closures.school_class_id',
                        'student_enrollments.school_class_id'
                    )
                    ->whereNotNull('closed_at')
                    ->where('closed_at', '<=', now());
            });
    }

    public function policy(): ?EjaCompletionPolicy
    {
        return EjaCompletionPolicy::query()
            ->where('inep_stage_code', 70)
            ->orderByDesc('version')
            ->first();
    }

    /**
     * Prévia informativa, sem reconhecer automaticamente nenhuma unidade.
     *
     * Cada opção é verificada pelo mesmo resolvedor usado na confirmação.
     * A combinação das opções será validada novamente no POST, inclusive
     * quanto à duplicidade e à capacidade total das fontes.
     */
    public function build(
        School $school,
        StudentEnrollment $entry,
        ?EjaCompletionPolicy $policy,
    ): array {
        abort_unless($entry->school_id === $school->id, 404);

        return DB::connection('tenant')->transaction(function () use (
            $school,
            $entry,
            $policy,
        ): array {
            $pending = [];
            $approved = false;
            $policyValid = false;
            $units = [];

            try {
                $this->evidence->approvedResult($entry, lock: false);
                $approved = true;
            } catch (ValidationException $exception) {
                $pending = $exception->validator->errors()->all();
            }

            if ($policy === null) {
                $pending[] = 'O município ainda não possui política de conclusão da EJA cadastrada.';

                return compact('pending', 'approved', 'policyValid', 'units');
            }

            try {
                $requirements = EjaCompletionUnits::requirements(
                    $policy->curricular_requirements,
                    $policy->required_minutes
                );
            } catch (ValidationException $exception) {
                $pending = [
                    ...$pending,
                    ...$exception->validator->errors()->all(),
                ];

                return compact('pending', 'approved', 'policyValid', 'units');
            }

            $components = CurricularComponent::query()
                ->whereIn('id', array_column($requirements, 'component_id'))
                ->get(['id', 'name'])
                ->keyBy('id');

            foreach ($requirements as $requirement) {
                if (! $components->has($requirement['component_id'])) {
                    $pending[] = 'A política municipal contém componente curricular indisponível.';

                    return compact('pending', 'approved', 'policyValid', 'units');
                }
            }

            $policyValid = true;

            $network = $this->entries($school)
                ->where('student_enrollments.student_id', $entry->student_id)
                ->whereHas('schoolYear', fn ($query) => $query
                    ->where('year', '<=', $entry->schoolYear->year))
                ->with(['schoolClass', 'schoolYear'])
                ->orderBy('student_enrollments.school_year_id')
                ->orderBy('student_enrollments.id')
                ->get();

            $prior = StudentPriorSchoolYear::query()
                ->where('student_id', $entry->student_id)
                ->where('school_year', '<', $entry->schoolYear->year)
                ->whereNotNull('confirmed_at')
                ->whereNotNull('confirmed_by')
                ->orderByDesc('school_year')
                ->get([
                    'id',
                    'school_year',
                    'source_type',
                    'revision_number',
                ]);

            $resolved = [];

            foreach ($requirements as $requirement) {
                $options = [];
                $failures = [];

                foreach ($network as $source) {
                    $label = 'Rede municipal - '.$source->schoolYear->year
                        .' - '.$source->schoolClass->name;

                    $this->addOption(
                        $options,
                        $failures,
                        $resolved,
                        $requirement,
                        'rede',
                        $source->id,
                        $label,
                        fn () => $this->evidence->network(
                            $source,
                            $requirement,
                            lock: false
                        )
                    );
                }

                foreach ($prior as $source) {
                    $types = ['estudos_anteriores'];

                    if ($source->source_type === 'ata') {
                        $types[] = 'aproveitamento_formal';
                    }

                    foreach ($types as $type) {
                        $label = ($type === 'aproveitamento_formal'
                            ? 'Aproveitamento formal'
                            : 'Estudos anteriores')
                            .' - '.$source->school_year
                            .' - revisão '.$source->revision_number;

                        $selection = [
                            'unit_id' => $requirement['unit_id'],
                            'source_type' => $type,
                            'source_id' => $source->id,
                        ];

                        $this->addOption(
                            $options,
                            $failures,
                            $resolved,
                            $requirement,
                            $type,
                            $source->id,
                            $label,
                            fn () => $this->evidence->prior(
                                $entry,
                                $requirement,
                                $selection,
                                lock: false
                            )
                        );
                    }
                }

                $units[] = [
                    'id' => $requirement['unit_id'],
                    'component' => $components->get($requirement['component_id'])->name,
                    'area' => self::AREAS[$requirement['area']],
                    'module' => $requirement['module'],
                    'minutes' => $requirement['minutes'],
                    'options' => $options,
                    'pending' => $options === []
                        ? ($failures !== []
                            ? array_values(array_unique($failures))
                            : ['Nenhuma fonte acadêmica disponível para esta unidade.'])
                        : [],
                ];
            }

            usort($units, fn (array $a, array $b): int => [
                $a['module'],
                $a['area'],
                $a['component'],
                $a['id'],
            ] <=> [
                $b['module'],
                $b['area'],
                $b['component'],
                $b['id'],
            ]);

            if (collect($units)->contains(
                fn (array $unit): bool => $unit['options'] === []
            )) {
                $pending[] = 'Existem unidades curriculares sem fonte suficiente.';
            }

            return [
                'pending' => array_values(array_unique($pending)),
                'approved' => $approved,
                'policyValid' => $policyValid,
                'units' => $units,
            ];
        });
    }

    public static function formatMinutes(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $remaining = $minutes % 60;

        return number_format($hours, 0, ',', '.').' h'
            .($remaining === 0 ? '' : ' '.$remaining.' min');
    }

    private function addOption(
        array &$options,
        array &$failures,
        array &$resolved,
        array $requirement,
        string $type,
        string $sourceId,
        string $label,
        callable $resolver,
    ): void {
        $key = $type.':'.$sourceId.':'.$requirement['component_id'];

        if (! array_key_exists($key, $resolved)) {
            try {
                $resolved[$key] = [
                    'capacity' => $resolver()['capacity_minutes'],
                    'errors' => [],
                ];
            } catch (ValidationException $exception) {
                $resolved[$key] = [
                    'capacity' => 0,
                    'errors' => $exception->validator->errors()->all(),
                ];
            }
        }

        $result = $resolved[$key];

        if ($result['errors'] !== []) {
            $failures = [...$failures, ...$result['errors']];

            return;
        }

        if ($result['capacity'] < $requirement['minutes']) {
            $failures[] = 'A carga da fonte é inferior à exigida para esta unidade.';

            return;
        }

        $options[] = [
            'value' => $type.':'.$sourceId,
            'label' => $label,
            'capacity_minutes' => $result['capacity'],
        ];
    }
}
```

`app/Http/Controllers/EjaCompletionController.php`

```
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
```

`resources/views/documents/eja-completion-index.blade.php`

```
@extends('layouts.municipal')

@section('title', 'Conclusão da EJA')

@section('content')
    <section class="folha">
        <div class="folha-cabecalho">
            <h1>Conclusão da EJA</h1>
        </div>

        <div class="folha-corpo">
            <p>Confira as matrículas do segundo segmento da Educação de Jovens e Adultos em turmas encerradas.</p>
            <p>O encerramento da turma não significa, por si só, a conclusão de todo o segmento.</p>

            @if ($policy === null)
                <div class="nota">
                    <x-icon name="info" />
                    <div>
                        <strong>Configuração municipal pendente</strong>
                        <p>O município ainda não possui política de conclusão da EJA cadastrada. Solicite a configuração à administração responsável. Nenhuma decisão pode ser registrada neste momento.</p>
                    </div>
                </div>
            @else
                <dl class="ficha-dados">
                    <div>
                        <dt>Política municipal</dt>
                        <dd>Versão {{ $policy->version }}</dd>
                    </div>
                    <div>
                        <dt>Carga horária mínima</dt>
                        <dd>{{ \App\Documents\EjaCompletionPreview::formatMinutes($policy->required_minutes) }}</dd>
                    </div>
                </dl>
            @endif
        </div>

        <div class="tabela-rolagem" style="max-width:100%;overflow-x:auto">
            <table>
                <thead>
                    <tr>
                        <th>Estudante</th>
                        <th>Ano letivo</th>
                        <th>Turma</th>
                        <th>Resultado final</th>
                        <th>Última decisão nesta escola</th>
                        <th>Ação</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($entries as $entry)
                        @php
                            $result = $results->get($entry->id);
                            $version = $versions->get($entry->student_id);
                        @endphp
                        <tr>
                            <td>{{ $entry->student->full_name }}</td>
                            <td>{{ $entry->schoolYear->year }}</td>
                            <td>{{ $entry->schoolClass->name }}</td>
                            <td>
                                @if ($result === null || $result->confirmed_at === null)
                                    Pendente de confirmação
                                @elseif ($result->school_class_id !== $entry->school_class_id || $result->assessment_needs_review)
                                    A revisar
                                @elseif ($result->result === 'aprovado')
                                    Aprovado - conferir integralização
                                @elseif ($result->result === 'retido')
                                    Retido
                                @else
                                    Conclusão não comprovada
                                @endif
                            </td>
                            <td>
                                @if ($version === null)
                                    Sem decisão registrada
                                @else
                                    {{ $decisions[$version->decision] }}
                                    <small>(versão {{ $version->version }})</small>
                                    @if ($policy !== null && $version->policy_id !== $policy->id)
                                        <small>Política anterior. Conferir novamente.</small>
                                    @endif
                                @endif
                            </td>
                            <td>
                                <a href="{{ route('school.eja-completion.show', [
                                    $municipality->slug,
                                    $school->id,
                                    $entry->id,
                                ]) }}">Conferir</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6">Nenhuma matrícula da EJA anos finais em turma encerrada.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="folha-corpo">
            {{ $entries->links() }}
        </div>
    </section>
@endsection
```

`resources/views/documents/eja-completion-show.blade.php`

```
@extends('layouts.municipal')

@section('title', 'Conferência da conclusão da EJA')

@section('content')
    <section class="folha">
        <div class="folha-cabecalho">
            <h1>Conferência da conclusão da EJA</h1>
        </div>

        <div class="folha-corpo">
            <p>
                <a href="{{ route('school.eja-completion.index', [
                    $municipality->slug,
                    $school->id,
                ]) }}">Voltar à lista de matrículas</a>
            </p>

            <dl class="ficha-dados">
                <div>
                    <dt>Estudante</dt>
                    <dd>{{ $entry->student->full_name }}</dd>
                </div>
                <div>
                    <dt>Escola</dt>
                    <dd>{{ $school->name }}</dd>
                </div>
                <div>
                    <dt>Ano letivo</dt>
                    <dd>{{ $entry->schoolYear->year }}</dd>
                </div>
                <div>
                    <dt>Turma</dt>
                    <dd>{{ $entry->schoolClass->name }}</dd>
                </div>
                <div>
                    <dt>Etapa</dt>
                    <dd>EJA anos finais do Ensino Fundamental - segundo segmento</dd>
                </div>
            </dl>

            @if (session('status'))
                <div class="nota" role="status">
                    <x-icon name="info" />
                    <div><p>{{ session('status') }}</p></div>
                </div>
            @endif

            @if ($errors->any())
                <div class="nota" role="alert">
                    <x-icon name="info" />
                    <div>
                        <strong>A decisão não foi registrada.</strong>
                        <ul>
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                        <p>Confira novamente as informações antes de enviar.</p>
                    </div>
                </div>
            @endif

            <div class="nota">
                <x-icon name="escudo" />
                <div>
                    <strong>Decisão acadêmica, não emissão de certificado</strong>
                    <p>O reconhecimento exige conferência do percurso completo, da aprovação, da carga horária e das fontes documentais. Esta tela não emite certificados.</p>
                </div>
            </div>
        </div>
    </section>

    <section class="folha">
        <div class="folha-cabecalho">
            <h2>Política municipal e apuração acadêmica</h2>
        </div>

        <div class="folha-corpo">
            @if ($policy === null)
                <div class="nota">
                    <x-icon name="info" />
                    <div>
                        <strong>Configuração municipal pendente</strong>
                        <p>O município ainda não possui política de conclusão da EJA cadastrada. Nenhuma decisão poderá ser confirmada até a configuração pela autoridade responsável.</p>
                    </div>
                </div>
            @else
                <dl class="ficha-dados">
                    <div>
                        <dt>Versão da política</dt>
                        <dd>{{ $policy->version }}</dd>
                    </div>
                    <div>
                        <dt>Carga horária mínima exigida</dt>
                        <dd>{{ \App\Documents\EjaCompletionPreview::formatMinutes($policy->required_minutes) }}</dd>
                    </div>
                    <div>
                        <dt>Autoridade responsável</dt>
                        <dd>
                            {{ match ($policy->confirmation_role) {
                                'school_director' => 'Direção escolar',
                                'school_secretary' => 'Secretaria escolar',
                                'both' => 'Direção ou secretaria escolar',
                                default => 'Não definida',
                            } }}
                        </dd>
                    </div>
                    <div>
                        <dt>Amparo normativo</dt>
                        <dd>{{ $policy->normative_reference }}</dd>
                    </div>
                </dl>
            @endif

            <p>
                <strong>Resultado e fechamento:</strong>
                {{ $assessment['approved']
                    ? 'Resultado aprovado e fechamento conferidos.'
                    : 'Existem requisitos acadêmicos pendentes.' }}
            </p>

            @if ($assessment['pending'] !== [])
                <div class="nota">
                    <x-icon name="info" />
                    <div>
                        <strong>Pendências encontradas</strong>
                        <ul>
                            @foreach ($assessment['pending'] as $pending)
                                <li>{{ $pending }}</li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            @endif

            @if ($latest !== null)
                <p>
                    <strong>Última carga reconhecida nesta escola:</strong>
                    {{ \App\Documents\EjaCompletionPreview::formatMinutes($latest->recognized_minutes) }}
                    (versão {{ $latest->version }}).
                </p>
            @else
                <p>Nenhuma decisão acadêmica registrada nesta escola.</p>
            @endif
        </div>
    </section>

    <section class="folha">
        <div class="folha-cabecalho">
            <h2>Unidades curriculares e fontes de comprovação</h2>
        </div>

        <div class="folha-corpo">
            <p>As fontes abaixo são candidatas ao reconhecimento. A indicação de uma fonte não comprova automaticamente que a unidade curricular foi integralizada.</p>
            <p>A soma definitiva será calculada pelo sistema na confirmação, considerando a capacidade de cada fonte e impedindo contagem em duplicidade.</p>

            @if (! $canConfirm)
                <p><strong>
                    {{ $policy === null
                        ? 'Confirmação indisponível até a configuração municipal.'
                        : 'Confirmação indisponível para o seu perfil ou para esta configuração curricular.' }}
                </strong></p>
            @endif
        </div>

        @if ($canConfirm)
            <form method="POST" action="{{ route('school.eja-completion.store', [
                $municipality->slug,
                $school->id,
                $entry->id,
            ]) }}">
                @csrf
                <input type="hidden" name="policy_id" value="{{ $policy->id }}">
                <input type="hidden" name="expected_version" value="{{ $latest?->version ?? 0 }}">
        @endif

        <div class="tabela-rolagem" style="max-width:100%;overflow-x:auto">
            <table>
                <thead>
                    <tr>
                        <th>Módulo</th>
                        <th>Área e componente</th>
                        <th>Carga da unidade</th>
                        <th>Fonte curricular</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($assessment['units'] as $unit)
                        <tr>
                            <td>{{ $unit['module'] }}</td>
                            <td>
                                {{ $unit['component'] }}
                                <small>{{ $unit['area'] }}</small>
                            </td>
                            <td>{{ \App\Documents\EjaCompletionPreview::formatMinutes($unit['minutes']) }}</td>
                            <td>
                                @if ($unit['options'] === [])
                                    <strong>Pendente</strong>
                                    <ul>
                                        @foreach ($unit['pending'] as $pending)
                                            <li>{{ $pending }}</li>
                                        @endforeach
                                    </ul>
                                @elseif ($canConfirm)
                                    <label for="eja-unit-{{ $unit['id'] }}">
                                        Fonte para {{ $unit['component'] }}
                                    </label>
                                    <select
                                        id="eja-unit-{{ $unit['id'] }}"
                                        name="sources[{{ $unit['id'] }}]"
                                        style="max-width:100%"
                                    >
                                        <option value="">Não reconhecer esta unidade</option>
                                        @foreach ($unit['options'] as $option)
                                            <option value="{{ $option['value'] }}">
                                                {{ $option['label'] }}
                                                (até {{ \App\Documents\EjaCompletionPreview::formatMinutes($option['capacity_minutes']) }})
                                            </option>
                                        @endforeach
                                    </select>
                                @else
                                    <ul>
                                        @foreach ($unit['options'] as $option)
                                            <li>
                                                {{ $option['label'] }}
                                                (até {{ \App\Documents\EjaCompletionPreview::formatMinutes($option['capacity_minutes']) }})
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4">Não há unidades disponíveis para conferência.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($canConfirm)
            <div class="folha-corpo">
                <h3>Registrar decisão</h3>

                <div class="campo">
                    <label for="eja-decision">Decisão</label>
                    <select id="eja-decision" name="decision" required>
                        <option value="">Selecione</option>
                        @if ($canRecognize)
                            <option value="reconhecida">Conclusão reconhecida</option>
                        @endif
                        <option value="nao_reconhecida">Conclusão não reconhecida</option>
                    </select>
                </div>

                <div class="campo">
                    <label for="eja-reason">Motivo</label>
                    <select id="eja-reason" name="reason_code" required>
                        <option value="">Selecione o motivo correspondente</option>
                        @foreach ($reasons as $code => $reason)
                            @if ($code !== 'integralizacao_confirmada' || $canRecognize)
                                <option value="{{ $code }}">{{ $reason }}</option>
                            @endif
                        @endforeach
                    </select>
                </div>

                <div class="campo">
                    <label for="eja-completed-on">Data de conclusão</label>
                    <input
                        id="eja-completed-on"
                        type="date"
                        name="completed_on"
                        min="{{ $entry->schoolYear->start_date->toDateString() }}"
                        max="{{ min(today()->toDateString(), $entry->schoolYear->end_date->toDateString()) }}"
                    >
                    <small>Preencha somente para conclusão reconhecida.</small>
                </div>

                <p>
                    <label>
                        <input type="checkbox" name="ciencia" value="1" required>
                        Confirmo que conferi as fontes selecionadas, sua correspondência com as unidades e módulos da EJA e a ausência de duplicidade de aproveitamento.
                    </label>
                </p>

                <p>O registro exige segundo fator recente. Uma nova versão preservará integralmente as anteriores.</p>

                <button type="submit" class="botao">
                    Registrar decisão acadêmica
                </button>
            </div>
            </form>
        @endif
    </section>

    <section class="folha">
        <div class="folha-cabecalho">
            <h2>Histórico de decisões nesta escola</h2>
        </div>

        <div class="tabela-rolagem" style="max-width:100%;overflow-x:auto">
            <table>
                <thead>
                    <tr>
                        <th>Versão</th>
                        <th>Decisão</th>
                        <th>Carga exigida</th>
                        <th>Carga reconhecida</th>
                        <th>Motivo</th>
                        <th>Conclusão</th>
                        <th>Confirmação</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($history as $version)
                        <tr>
                            <td>{{ $version->version }}</td>
                            <td>{{ $decisions[$version->decision] }}</td>
                            <td>{{ \App\Documents\EjaCompletionPreview::formatMinutes($version->required_minutes) }}</td>
                            <td>{{ \App\Documents\EjaCompletionPreview::formatMinutes($version->recognized_minutes) }}</td>
                            <td>{{ $reasons[$version->reason_code] }}</td>
                            <td>{{ $version->completed_on?->format('d/m/Y') ?? 'Não reconhecida' }}</td>
                            <td>{{ $version->confirmed_at->format('d/m/Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7">Nenhuma decisão anterior registrada nesta escola.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="folha-corpo">
            {{ $history->links() }}
            <p>As versões anteriores são preservadas para rastreabilidade. Nenhum registro histórico é alterado ou excluído por esta tela.</p>
        </div>
    </section>
@endsection
```

`app/Console/Commands/RegisterEjaCompletionPolicy.php`

```
<?php

namespace App\Console\Commands;

use App\Audit\AuditTrail;
use App\Documents\EjaCompletionRecords;
use App\Documents\EjaCompletionUnits;
use App\Models\Platform\Municipality;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\EjaCompletionPolicy;
use App\Models\User;
use App\Support\EmailNormalizer;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class RegisterEjaCompletionPolicy extends Command
{
    protected $signature = 'astuti:eja-politica
        {municipio : Identificador público do município configurado}
        {--arquivo= : Caminho local do JSON da política curricular}
        {--responsavel= : Conta municipal ativa responsável pela autorização}
        {--confirmar= : Informe REGISTRAR-POLITICA-EJA para gravar}';

    protected $description = 'Confere ou registra uma nova versão da política municipal de conclusão da EJA, com autoria e auditoria.';

    public function handle(
        TenantContext $context,
        AuditTrail $audit,
    ): int {
        $confirmation = $this->option('confirmar');

        if ($confirmation !== null && $confirmation !== 'REGISTRAR-POLITICA-EJA') {
            $this->error('Confirmação incorreta. Nada foi alterado.');

            return self::INVALID;
        }

        if (! app()->runningInConsole()) {
            return self::FAILURE;
        }

        try {
            $configured = array_keys((array) config('tenancy.connections', []));

            $municipality = Municipality::query()
                ->where('slug', (string) $this->argument('municipio'))
                ->where('status', 'active')
                ->whereIn('db_key', $configured)
                ->first();

            if ($municipality === null) {
                $this->error('Município ativo não configurado nesta instalação.');

                return self::INVALID;
            }

            $data = $this->readPolicy();

            $responsible = User::query()
                ->where(
                    'email',
                    EmailNormalizer::fromLogin((string) $this->option('responsavel'))
                )
                ->where('status', 'active')
                ->first();

            if ($responsible === null
                || ! DB::connection('platform')->table('memberships')
                    ->where('user_id', $responsible->id)
                    ->where('municipality_id', $municipality->id)
                    ->where('role', 'municipal_manager')
                    ->where('status', 'active')
                    ->exists()) {
                $this->error('Informe a conta ativa da gestão municipal responsável pela autorização.');

                return self::INVALID;
            }

            $requiredMinutes = $this->minutes($data['required_hours']);

            $requirements = EjaCompletionUnits::requirements(
                $data['curricular_requirements'],
                $requiredMinutes
            );

            return $context->runFor($municipality, function () use (
                $municipality,
                $responsible,
                $confirmation,
                $data,
                $requiredMinutes,
                $requirements,
                $audit,
            ): int {
                $db = DB::connection('tenant');

                if (! $this->allowedConnection($municipality)) {
                    $this->error('Conexão administrativa da base municipal não autorizada.');

                    return self::FAILURE;
                }

                $componentIds = array_values(array_unique(
                    array_column($requirements, 'component_id')
                ));

                if (CurricularComponent::query()->whereIn('id', $componentIds)->count()
                    !== count($componentIds)) {
                    $this->error('A política contém componente curricular inexistente neste município.');

                    return self::INVALID;
                }

                $currentVersion = (int) EjaCompletionPolicy::query()->max('version');

                if ($data['version'] !== $currentVersion + 1) {
                    $this->error('A versão deve suceder a última política registrada.');

                    return self::INVALID;
                }

                $this->line('Município: '.$municipality->slug);
                $this->line('Nova versão: '.$data['version']);
                $this->line('Carga mínima em minutos: '.$requiredMinutes);
                $this->line('Perfil responsável: '.$data['confirmation_role']);
                $this->line('Unidades curriculares: '.count($requirements));

                if ($confirmation === null) {
                    $this->info('Conferência concluída. Nada foi gravado.');

                    return self::SUCCESS;
                }

                return $db->transaction(function () use (
                    $db,
                    $municipality,
                    $responsible,
                    $data,
                    $requiredMinutes,
                    $requirements,
                    $audit,
                ): int {
                    // Exclusivo durante a publicação. As confirmações
                    // escolares adquirem trava compartilhada do mesmo namespace.
                    $db->selectOne(
                        'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                        [EjaCompletionRecords::POLICY_LOCK]
                    );

                    if ($data['version'] !== (int) EjaCompletionPolicy::query()->max('version') + 1) {
                        $this->error('A política foi alterada por outra operação. Confira novamente.');

                        return self::INVALID;
                    }

                    $actor = $responsible->fresh();

                    if ($actor === null
                        || $actor->status !== 'active'
                        || ! DB::connection('platform')->table('memberships')
                            ->where('user_id', $actor->id)
                            ->where('municipality_id', $municipality->id)
                            ->where('role', 'municipal_manager')
                            ->where('status', 'active')
                            ->exists()) {
                        $this->error('A autoridade responsável não está mais habilitada.');

                        return self::INVALID;
                    }

                    $policy = EjaCompletionPolicy::query()->create([
                        'id' => (string) Str::uuid(),
                        'version' => $data['version'],
                        'inep_stage_code' => 70,
                        'required_minutes' => $requiredMinutes,
                        'confirmation_role' => $data['confirmation_role'],
                        'normative_reference' => $data['normative_reference'],
                        'curricular_requirements' => array_values($requirements),
                        'recorded_by' => $actor->id,
                    ]);

                    $audit->record(
                        connection: 'tenant',
                        action: 'academic.eja_completion_policy.registered',
                        auditableType: 'eja_completion_policy',
                        auditableId: $policy->id,
                        before: null,
                        after: [
                            'id' => $policy->id,
                            'version' => $policy->version,
                            'required_minutes' => $requiredMinutes,
                            'confirmation_role' => $data['confirmation_role'],
                            'item_count' => count($requirements),
                        ],
                        userId: $actor->id,
                        role: 'server_operator',
                    );

                    $this->info('Nova política municipal registrada. Versões anteriores preservadas.');

                    return self::SUCCESS;
                });
            });
        } catch (Throwable) {
            // Não imprimir SQL, bindings, credenciais, conteúdo do arquivo
            // ou detalhes da configuração privada do servidor.
            $this->error('Não foi possível registrar a política. Confira o arquivo, a carga horária, os requisitos curriculares e a conexão administrativa.');

            return self::FAILURE;
        }
    }

    private function allowedConnection(Municipality $municipality): bool
    {
        $db = DB::connection('tenant');

        if ($db->getDriverName() !== 'pgsql') {
            return false;
        }

        // Produção: somente a conta de migração já provisionada.
        // Nunca promover nem modificar as permissões da conta web.
        if (app()->environment('production')) {
            return $municipality->db_key === config('tenancy.deployed_db_key')
                && count((array) config('tenancy.connections')) === 1
                && $db->selectOne('SELECT current_user AS name')->name === 'astuti_migracao';
        }

        // Desenvolvimento exclusivamente fictício.
        if (app()->environment('local')) {
            return $municipality->db_key === 'monte_sereno'
                && $db->getDatabaseName() === 'astuti_monte_sereno_dev';
        }

        return app()->environment('testing')
            && getenv('TENANCY_INTEGRATION') === '1'
            && preg_match('/\A[a-z0-9_]+_test\z/D', $db->getDatabaseName()) === 1;
    }

    private function readPolicy(): array
    {
        $path = $this->option('arquivo');

        if (! is_string($path)
            || $path === ''
            || ! is_file($path)
            || ! is_readable($path)) {
            throw new RuntimeException('Arquivo de política indisponível.');
        }

        $size = filesize($path);

        if ($size === false || $size < 1 || $size > 1048576) {
            throw new RuntimeException('Tamanho de arquivo inválido.');
        }

        $raw = file_get_contents($path, false, null, 0, 1048577);

        if ($raw === false || strlen($raw) > 1048576) {
            throw new RuntimeException('Arquivo de política inválido.');
        }

        $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);

        $keys = [
            'version',
            'required_hours',
            'confirmation_role',
            'normative_reference',
            'curricular_requirements',
        ];

        if (! is_array($data)
            || array_is_list($data)
            || array_diff(array_keys($data), $keys) !== []
            || array_diff($keys, array_keys($data)) !== []
            || ! is_int($data['version'])) {
            throw new RuntimeException('Contrato de política inválido.');
        }

        Validator::make($data, [
            'version' => ['required', 'integer', 'between:1,2147483647'],
            'required_hours' => ['required'],
            'confirmation_role' => ['required', 'in:school_director,school_secretary,both'],
            'normative_reference' => ['required', 'string', 'min:10', 'max:1000'],
            'curricular_requirements' => ['required', 'array', 'max:1000'],
        ])->validate();

        $reference = trim($data['normative_reference']);

        if (mb_strlen($reference) < 10
            || preg_match('/[\x00-\x1f\x7f]/u', $reference) !== 0) {
            throw new RuntimeException('Referência normativa inválida.');
        }

        $data['normative_reference'] = $reference;

        return $data;
    }

    /**
     * Horas inteiras ou representação decimal em texto.
     * Não aceitar arredondamento que acrescente minutos artificialmente.
     */
    private function minutes(mixed $hours): int
    {
        if (! is_int($hours) && ! is_string($hours)) {
            throw new RuntimeException('Carga mínima inválida.');
        }

        $hours = (string) $hours;

        if (preg_match('/\A([0-9]{1,7})(?:[.,]([0-9]{1,2}))?\z/D', $hours, $parts) !== 1) {
            throw new RuntimeException('Carga mínima inválida.');
        }

        $fraction = (int) str_pad($parts[2] ?? '', 2, '0');
        $hundredths = ((int) $parts[1] * 100) + $fraction;
        $numerator = $hundredths * 60;

        if ($numerator % 100 !== 0) {
            throw new RuntimeException('A carga deve corresponder a minutos inteiros.');
        }

        $minutes = intdiv($numerator, 100);

        if ($minutes < EjaCompletionUnits::NATIONAL_MINIMUM_MINUTES
            || $minutes > 2147483647) {
            throw new RuntimeException('Carga mínima fora dos limites permitidos.');
        }

        return $minutes;
    }
}
```

O comando utiliza a conexão `tenant` ativada pelo `TenantContext`. Na produção, deve ser executado pelo operador com a configuração administrativa de CLI e a conta `astuti_migracao` já provisionada, sem substituir as credenciais do PHP-FPM ou conceder INSERT de políticas à conta web.

`docs/planejamento/eja03-politica-municipal.md`

````
# EJA03 - Configuração municipal e decisão acadêmica

## Escopo

Este bloco habilita a conferência e o registro de decisões acadêmicas
de conclusão do segundo segmento da EJA (código Inep 70).

Não habilita emissão de certificado.

As tabelas e as versões imutáveis são as da migração 000097.
Nenhuma política municipal é cadastrada automaticamente.

## Autoridade administrativa

A conta astuti_aplicacao mantém apenas SELECT em
eja_completion_policies.

Em produção, a publicação administrativa utiliza a conta
astuti_migracao, com configuração privada exclusiva do processo CLI.
Não alterar o .env da aplicação web, gravar credenciais em arquivos
versionados ou ampliar permissões PostgreSQL.

O operador indica a conta ativa da gestão municipal responsável
pela autorização administrativa.

O comando verifica a instalação municipal configurada, a carga mínima,
a sequência de versões e a existência dos componentes curriculares.

O operador deve ter em mãos o ato normativo aplicável e o currículo
formalmente aprovado. O comando não determina a validade jurídica
da norma inserida.

## Contrato do arquivo JSON

Campos obrigatórios:

- version: inteiro, começando em 1.
- required_hours: horas-relógio, inteiro ou decimal em texto,
  convertível exatamente em minutos inteiros. Mínimo de 1600.
- confirmation_role: school_director, school_secretary ou both.
  both significa que qualquer um dos dois perfis pode confirmar,
  sempre com vínculo ativo na própria escola.
- normative_reference: texto institucional do amparo normativo,
  de 10 a 1000 caracteres, sem dados de estudantes ou servidores.
- curricular_requirements: lista de unidades curriculares.

Cada unidade contém exclusivamente:

- unit_id: UUID estável da unidade curricular.
- component_id: UUID de curricular_components do município.
- area: linguagens, matematica, ciencias_natureza ou ciencias_humanas.
- module: número inteiro positivo do módulo.
- minutes: carga curricular positiva em minutos.

Os identificadores das unidades devem permanecer estáveis quando
o currículo continuar representando a mesma unidade curricular.
Não gerar nova identidade arbitrária a cada revisão da política.

A configuração precisa contemplar as quatro áreas do conhecimento
e a carga total exigida. A validação estrutural não substitui
a conferência da distribuição curricular conforme a norma aplicável.

## Exemplo exclusivamente fictício

Os UUIDs abaixo são exemplos. Não correspondem a componentes
existentes e precisam ser substituídos pelos identificadores do
currículo aprovado no município de demonstração.

```json
{
  "version": 1,
  "required_hours": 1600,
  "confirmation_role": "both",
  "normative_reference": "Norma municipal fictícia, exclusivamente para ensaio.",
  "curricular_requirements": [
    {
      "unit_id": "00000000-0000-4000-8000-000000000001",
      "component_id": "00000000-0000-4000-8000-000000000101",
      "area": "linguagens",
      "module": 1,
      "minutes": 24000
    },
    {
      "unit_id": "00000000-0000-4000-8000-000000000002",
      "component_id": "00000000-0000-4000-8000-000000000102",
      "area": "matematica",
      "module": 1,
      "minutes": 24000
    },
    {
      "unit_id": "00000000-0000-4000-8000-000000000003",
      "component_id": "00000000-0000-4000-8000-000000000103",
      "area": "ciencias_natureza",
      "module": 1,
      "minutes": 24000
    },
    {
      "unit_id": "00000000-0000-4000-8000-000000000004",
      "component_id": "00000000-0000-4000-8000-000000000104",
      "area": "ciencias_humanas",
      "module": 1,
      "minutes": 24000
    }
  ]
}
````

## **Operação**

Conferência, sem gravação:

php artisan astuti:eja-politica monte-sereno \
\--arquivo=/caminho/privado/politica-eja.json \
\--responsavel=gestao\@example.invalid

Gravação explicitamente autorizada:

php artisan astuti:eja-politica monte-sereno \
\--arquivo=/caminho/privado/politica-eja.json \
\--responsavel=gestao\@example.invalid \
\--confirmar=REGISTRAR-POLITICA-EJA

Os argumentos são fictícios e não constituem comando de implantação\
em um município real.

Para revisar a política, preparar arquivo com a próxima versão.\
Não editar ou apagar uma versão existente.

## **Decisão escolar**

A escola consulta matrículas da EJA em turmas encerradas.

A prévia oferece fontes candidatas por unidade curricular,\
sem reconhecimento automático e sem aceitar horas informadas\
pelo formulário.

A confirmação exige:

- perfil permitido pela política municipal;
- escopo na escola da matrícula;
- segundo fator recente, sem bypass;
- versão esperada da política e da decisão;
- ciência expressa da conferência curricular;
- validação das fontes pelo serviço EjaCompletionRecords.

Não salvar formulário ou referências acadêmicas em \_old_input.\
A prévia e o histórico não possuem acesso público ou cache.

A alteração posterior das fontes ou da política exige nova conferência.\
A emissão futura deverá revalidar as evidências e verificar pendências,\
sem revogar automaticamente documentos anteriormente emitidos.

## **LGPD**

O formulário recebe apenas identificadores administrativos,\
decisão, motivo enumerado e data acadêmica.

Não são solicitados dados clínicos, diagnósticos, observações livres,\
nomes de responsáveis ou arquivos pessoais.

O histórico é restrito à escola autorizada e não exibe documentos\
originais, hashes das evidências ou registros de outras escolas.

A auditoria da política registra versão, carga mínima, perfil e\
quantidade de unidades, sem copiar o texto normativo ou o currículo.

````

## 2. Alterações pontuais em arquivos existentes

### 2.1. Reutilização da apuração na prévia, sem travas exclusivas de escrita

`app/Documents/EjaCompletionEvidence.php`

**Âncora 1:** assinatura de `approvedResult()`.

Substituir:

```php
public function approvedResult(StudentEnrollment $entry): array
````

Por:

```
public function approvedResult(
    StudentEnrollment $entry,
    bool $lock = true,
): array
```

**Âncora 2:** consulta de `ClassYearClosure`, dentro de `approvedResult()`.

Substituir:

```
$closure = ClassYearClosure::query()
    ->whereKey($class->id)
    ->lockForUpdate()
    ->first();
```

Por:

```
$closure = ClassYearClosure::query()
    ->whereKey($class->id)
    ->when($lock, fn ($query) => $query->lockForUpdate())
    ->first();
```

**Âncora 3:** consulta de `StudentFinalResult`, dentro de `approvedResult()`.

Substituir:

```
$result = StudentFinalResult::query()
    ->where('student_enrollment_id', $entry->id)
    ->where('school_class_id', $class->id)
    ->lockForUpdate()
    ->first();
```

Por:

```
$result = StudentFinalResult::query()
    ->where('student_enrollment_id', $entry->id)
    ->where('school_class_id', $class->id)
    ->when($lock, fn ($query) => $query->lockForUpdate())
    ->first();
```

**Âncora 4:** início do método `network()`.

Substituir:

```
public function network(
    StudentEnrollment $entry,
    array $requirement,
): array {
    $academic = $this->approvedResult($entry);
```

Por:

```
public function network(
    StudentEnrollment $entry,
    array $requirement,
    bool $lock = true,
): array {
    $academic = $this->approvedResult($entry, $lock);
```

**Âncora 5:** início do método `prior()`.

Substituir:

```
public function prior(
    StudentEnrollment $terminal,
    array $requirement,
    array $selection,
): array {
    $prior = StudentPriorSchoolYear::query()
        ->where('student_id', $terminal->student_id)
        ->lockForUpdate()
        ->find($selection['source_id']);
```

Por:

```
public function prior(
    StudentEnrollment $terminal,
    array $requirement,
    array $selection,
    bool $lock = true,
): array {
    $prior = StudentPriorSchoolYear::query()
        ->where('student_id', $terminal->student_id)
        ->when($lock, fn ($query) => $query->lockForUpdate())
        ->find($selection['source_id']);
```

O valor padrão continua sendo `true`. Portanto, o comportamento transacional das confirmações do EJA02 permanece preservado.

### **2.2. Impedir confirmação com política municipal desatualizada**

`app/Documents/EjaCompletionRecords.php`

**Âncora 1:** imediatamente após:

```
private const LOCK_NAMESPACE = 'student_eja_completion:';
```

Acrescentar:

```
public const POLICY_LOCK = 'eja_completion_policy_publication';
```

**Âncora 2:** final dos parâmetros do método `confirm()`.

Substituir:

```
?string $completedOn,
array $selections,
```

Por:

```
?string $completedOn,
array $selections,
?string $expectedPolicyId = null,
```

**Âncora 3:** declaração `use` da função anônima da transação dentro de `confirm()`.

Substituir:

```
$completedOn,
$selections,
): StudentEjaCompletionVersion {
    $db = DB::connection('tenant');
```

Por:

```
$completedOn,
$selections,
$expectedPolicyId,
): StudentEjaCompletionVersion {
    $db = DB::connection('tenant');

    // Ordem de travas: política, estudante e fontes acadêmicas.
    // A publicação administrativa usa trava exclusiva neste namespace.
    $db->selectOne(
        'SELECT pg_advisory_xact_lock_shared(hashtextextended(?, 0))',
        [self::POLICY_LOCK]
    );
```

**Âncora 4:** imediatamente após:

```
if ($policy === null) {
    self::reject(
        'decision',
        'Não existe configuração municipal aprovada para a EJA.'
    );
}
```

Acrescentar:

```
if ($expectedPolicyId !== null && $policy->id !== $expectedPolicyId) {
    self::reject(
        'decision',
        'A política municipal mudou. Reabra a conferência antes de confirmar.'
    );
}
```

O parâmetro é opcional para manter os consumidores e testes internos do EJA02. O controlador novo sempre informa a versão de política apresentada à escola.

### **2.3. Auditoria da publicação administrativa**

`app/Audit/AuditTrail.php`

**Âncora:** primeira entrada de `ALLOWED_FIELDS`:

```
'student_merge' => ['kept_student_id', 'merged_student_id', 'move_count'],
```

Acrescentar imediatamente depois:

```
'eja_completion_policy' => [
    'id',
    'version',
    'required_minutes',
    'confirmation_role',
    'item_count',
],
```

Não acrescentar `normative_reference` ou `curricular_requirements` à allowlist.

### **2.4. Rotas**

`routes/web.php`

**Âncora 1:**

```
use App\Http\Controllers\CompletionCertificateController;
```

Acrescentar na seção de imports:

```
use App\Http\Controllers\EjaCompletionController;
```

**Âncora 2:** imediatamente antes do comentário existente:

```
// Emissão, impressão e revogação ficam restritas à gestão da escola.
```

Acrescentar, dentro do mesmo grupo municipal:

```
// EJA03: decisão acadêmica, sem emissão de certificado.
Route::get(
    '/escolas/{escola}/eja/conclusao',
    [EjaCompletionController::class, 'index']
)->whereUuid('escola')
    ->middleware(RequireConfirmedTwoFactor::class.':'
        .RequireConfirmedTwoFactor::RECENT.','
        .RequireConfirmedTwoFactor::WITHOUT_BYPASS)
    ->name('school.eja-completion.index');

Route::get(
    '/escolas/{escola}/eja/conclusao/{matricula}',
    [EjaCompletionController::class, 'show']
)->whereUuid('escola')->whereUuid('matricula')
    ->middleware(RequireConfirmedTwoFactor::class.':'
        .RequireConfirmedTwoFactor::RECENT.','
        .RequireConfirmedTwoFactor::WITHOUT_BYPASS)
    ->name('school.eja-completion.show');

Route::post(
    '/escolas/{escola}/eja/conclusao/{matricula}',
    [EjaCompletionController::class, 'store']
)->whereUuid('escola')->whereUuid('matricula')
    ->middleware(RequireConfirmedTwoFactor::class.':'
        .RequireConfirmedTwoFactor::RECENT.','
        .RequireConfirmedTwoFactor::WITHOUT_BYPASS)
    ->name('school.eja-completion.store');
```

### **2.5. Formulário protegido e retorno do segundo fator**

`app/Security/RotasFormularioProtegido.php`

**Âncora:** entrada existente:

```
'school.certificates.index' => 'school.certificates.index',
```

Acrescentar imediatamente antes:

```
'school.eja-completion.index' => 'school.eja-completion.index',
'school.eja-completion.show' => 'school.eja-completion.index',
'school.eja-completion.store' => 'school.eja-completion.index',
```

Não incluir essas rotas em `RetomadaFormulario::CAMPOS`.

Após o desafio de segundo fator, o retorno será para a lista de conclusão da EJA, sem seleção de matrícula, referências de fontes ou conteúdo da decisão armazenados na sessão.

### **2.6. Impedimento de unificação**

`app/Students/StudentMergeInventory.php`

**Âncora:** dentro de `blockers()`, imediatamente após o bloco existente:

```
if ($right !== [] && $this->for($state['archive_documents'], $merged) !== []) {
    $blocks[] = 'A matrícula de origem é referenciada pelo acervo imutável.';
}
```

Acrescentar:

```
if ($this->for($state['student_eja_completion_versions'], $merged) !== []) {
    $blocks[] = 'O cadastro duplicado possui decisões de conclusão da EJA. A unificação fica bloqueada para preservar a identidade e o histórico acadêmico dessas decisões. Solicite revisão à gestão responsável.';
}
```

O impedimento utiliza exclusivamente os identificadores já incluídos no inventário pelo EJA02. Não lê a carga horária, o motivo ou as evidências da decisão.

Como `StudentMergeService::merge()` recalcula os impedimentos antes de movimentar os vínculos, a proteção abrange tanto a prévia quanto o POST.

### **2.7. Navegação**

`app/Navigation/CatalogoNavegacao.php`

**Âncora 1:** entrada existente de certificados em `ITENS`:

```
['Alunos e matrículas', 'school.certificates.index', 'Certificados de conclusão', 'escola', 'gerir', 'certificado diploma conclusão declaração etapa'],
```

Acrescentar imediatamente depois:

```
['Alunos e matrículas', 'school.eja-completion.index', 'Conclusão da EJA', 'escola', 'eja_conclusao', 'educação de jovens e adultos integralização segundo segmento anos finais decisão carga horária'],
```

**Âncora 2:** entrada existente em `EXCECOES`:

```
'school.students.certificates.create' => ['school.certificates.index', 'Exige registro selecionado'],
```

Acrescentar:

```
'school.eja-completion.show' => ['school.eja-completion.index', 'Exige matrícula selecionada'],
```

**Âncora 3:** no array retornado pela função `$flags`:

```
'equidade' => $gate->allows('viewEquity', [$s, $municipality]),
```

Acrescentar:

```
'eja_conclusao' => $gate->allows('viewEjaCompletion', [$s, $municipality]),
```

Não reutilizar o sinalizador `gerir`, pois ele pode abranger perfis municipais que não possuem autorização nominal para a decisão EJA.

### **2.8. Cartão na tela da escola**

`resources/views/schools/show.blade.php`

**Âncora:** imediatamente depois do fechamento da seção `titulo-matriculas` e antes do bloco `@can('manageStudents', ...)` que contém `titulo-censo-escola`.

Acrescentar:

```
@can('viewEjaCompletion', [$school, $municipality])
    <section class="folha cartao" aria-labelledby="titulo-conclusao-eja">
        <div class="folha-corpo">
            <span class="acao-icone">
                <x-icon name="alunos" />
            </span>

            <h2 id="titulo-conclusao-eja">Conclusão da EJA</h2>

            <p>Confira a integralização curricular dos estudantes dos anos finais da Educação de Jovens e Adultos e registre as decisões acadêmicas.</p>

            <a
                class="botao secundario"
                href="{{ route('school.eja-completion.index', [
                    'municipio' => $municipality->slug,
                    'escola' => $school->id,
                ]) }}"
            >Conferir conclusão da EJA</a>
        </div>
    </section>
@endcan
```

## **3. Testes**

`tests/Support/EjaCompletionTelasFixtures.php`

```
<?php

namespace Tests\Support;

use App\Academics\YearEndResults;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\EjaCompletionPolicy;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use App\Models\Tenant\StudentPriorSchoolYear;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;

trait EjaCompletionTelasFixtures
{
    private function ejaTenant(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(
            $this->municipioA,
            $operation
        );
    }

    private function ejaLogin(
        string $role = 'school_director',
        string $schoolId = self::ESCOLA_A1,
        bool $verify = true,
        bool $otherMunicipality = false,
    ): User {
        $user = $this->criarUsuario(
            Str::uuid()->toString().'@example.invalid'
        );

        $this->vincular(
            $user,
            $otherMunicipality ? $this->municipioB : $this->municipioA,
            $role,
            $role === 'municipal_manager' ? [] : [$schoolId]
        );

        $secret = app(Totp::class)->generateSecret();

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->actingAs($user);

        if ($verify) {
            $this->post('/seguranca/segundo-fator/desafio', [
                'code' => app(Totp::class)->at(
                    $secret,
                    now()->getTimestamp()
                ),
            ])->assertRedirect();
        }

        return $user;
    }

    private function ejaBase(
        string $schoolId = self::ESCOLA_A1,
    ): string {
        return '/m/municipio-a/escolas/'.$schoolId.'/eja/conclusao';
    }

    private function ejaFixture(
        bool $withPolicy = true,
        string $confirmationRole = 'both',
        int $classCode = 70,
        bool $closed = true,
        bool $confirmed = true,
        string $schoolId = self::ESCOLA_A1,
        string $studentName = 'Estudante Fictício da EJA',
    ): array {
        return $this->ejaTenant(function () use (
            $withPolicy,
            $confirmationRole,
            $classCode,
            $closed,
            $confirmed,
            $schoolId,
            $studentName,
        ): array {
            $actor = $this->auditFixtureUser->id;

            $year = SchoolYear::query()->firstOrCreate(
                ['year' => 2025],
                [
                    'id' => (string) Str::uuid(),
                    'start_date' => '2025-02-01',
                    'end_date' => '2025-12-18',
                    'status' => 'active',
                ]
            );

            $class = SchoolClass::query()->create([
                'id' => (string) Str::uuid(),
                'school_id' => $schoolId,
                'school_year_id' => $year->id,
                'name' => 'Turma EJA Fictícia '.substr((string) Str::uuid(), 0, 8),
                'stage' => 'Ensino Fundamental',
                'modality' => 'EJA',
                'shift' => 'Noite',
                'status' => 'active',
            ]);

            SchoolClassCensus::query()->updateOrCreate(
                ['school_class_id' => $class->id],
                ['inep_stage_code' => $classCode]
            );

            $student = Student::query()->create([
                'id' => (string) Str::uuid(),
                'full_name' => $studentName,
                'birth_date' => '1995-03-10',
            ]);

            // Código individual nulo: a etapa de turma homogênea
            // vem do Censo, não do campo de multisseriação.
            $entry = StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(),
                'student_id' => $student->id,
                'school_id' => $schoolId,
                'school_year_id' => $year->id,
                'school_class_id' => $class->id,
                'inep_stage_code' => null,
                'started_at' => '2025-02-01',
                'status' => 'active',
            ]);

            $areas = [
                'lingua-portuguesa' => 'linguagens',
                'matematica' => 'matematica',
                'ciencias' => 'ciencias_natureza',
                'historia' => 'ciencias_humanas',
            ];

            $components = CurricularComponent::query()
                ->whereIn('code', array_keys($areas))
                ->orderBy('code')
                ->get();

            $this->assertCount(4, $components);

            $requirements = $components->map(
                fn (CurricularComponent $component): array => [
                    'unit_id' => (string) Str::uuid(),
                    'component_id' => $component->id,
                    'area' => $areas[$component->code],
                    'module' => 1,
                    'minutes' => 24000,
                ]
            )->all();

            $policy = EjaCompletionPolicy::query()
                ->orderByDesc('version')
                ->first();

            if ($withPolicy && $policy === null) {
                $policy = EjaCompletionPolicy::query()->create([
                    'id' => (string) Str::uuid(),
                    'version' => 1,
                    'inep_stage_code' => 70,
                    'required_minutes' => 96000,
                    'confirmation_role' => $confirmationRole,
                    'normative_reference' => 'Norma municipal fictícia para ensaio da EJA.',
                    'curricular_requirements' => $requirements,
                    'recorded_by' => $actor,
                ]);
            }

            if ($policy !== null) {
                $requirements = $policy->curricular_requirements;
            }

            foreach (AcademicPeriod::query()
                ->where('school_year_id', $year->id)
                ->whereNull('closed_at')
                ->get() as $period) {
                $period->forceFill([
                    'closed_at' => now()->subMinutes(3),
                    'closed_by' => $actor,
                    'close_reason' => 'Fechamento de período fictício',
                ])->save();
            }

            if ($confirmed) {
                $data = app(YearEndResults::class)->forClass($class, false);

                $record = $data['records']->firstWhere(
                    'enrollment.id',
                    $entry->id
                );

                $suggestion = $record['suggestion'] ?? 'cursando';

                StudentFinalResult::query()->create([
                    'id' => (string) Str::uuid(),
                    'school_class_id' => $class->id,
                    'student_enrollment_id' => $entry->id,
                    'suggested_result' => $suggestion,
                    'result' => 'aprovado',
                    'override_reason' => $suggestion === 'aprovado'
                        ? null
                        : 'Decisão acadêmica fictícia para ensaio',
                    'confirmed_by' => $actor,
                    'confirmed_at' => now()->subMinute(),
                    'assessment_policy_id' => $record['policy_id'],
                    'assessment_input_hash' => $record['input_hash'],
                    'assessment_needs_review' => false,
                ]);
            }

            if ($closed) {
                ClassYearClosure::query()
                    ->findOrFail($class->id)
                    ->forceFill([
                        'closed_at' => now(),
                        'closed_by' => $actor,
                        'close_reason' => 'Fechamento fictício da turma',
                    ])->save();
            }

            $prior = StudentPriorSchoolYear::query()->create([
                'id' => (string) Str::uuid(),
                'student_id' => $student->id,
                'school_year' => 2024,
                'school_stage' => 'EJA - Ensino Fundamental - anos finais',
                'school_name' => 'Escola Anterior Fictícia',
                'city' => 'Monte Sereno',
                'state' => 'SP',
                'result' => 'Aprovado',
                'attendance_percent' => 90,
                'component_grades' => $components->mapWithKeys(
                    fn (CurricularComponent $component): array => [
                        $component->name => '8,0',
                    ]
                )->all(),
                'source_type' => 'historico',
                'source_reference' => 'HISTORICO-FICTICIO-EJA',
                'workload_hours' => '1600.00',
                'recorded_by' => $actor,
                'updated_by' => $actor,
            ]);

            $prior->forceFill([
                'confirmed_by' => $actor,
                'confirmed_at' => now(),
                'revision_reason' => 'Conferência documental fictícia',
                'updated_by' => $actor,
            ])->save();

            return [
                'student' => $student->id,
                'enrollment' => $entry->id,
                'class' => $class->id,
                'year' => $year->id,
                'policy' => $policy?->id,
                'requirements' => $requirements,
                'prior' => $prior->id,
                'sources' => collect($requirements)->mapWithKeys(
                    fn (array $unit): array => [
                        $unit['unit_id'] => 'estudos_anteriores:'.$prior->id,
                    ]
                )->all(),
            ];
        });
    }

    private function ejaPayload(
        array $fixture,
        int $version = 0,
    ): array {
        return [
            'policy_id' => $fixture['policy'],
            'expected_version' => $version,
            'decision' => 'reconhecida',
            'reason_code' => 'integralizacao_confirmada',
            'completed_on' => '2025-12-18',
            'sources' => $fixture['sources'],
            'ciencia' => '1',
        ];
    }
}
```

`tests/Feature/Documents/EjaCompletionControllerTest.php`

```
<?php

namespace Tests\Feature\Documents;

use App\Models\Tenant\EjaCompletionPolicy;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEjaCompletionVersion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\EjaCompletionTelasFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class EjaCompletionControllerTest extends TwoMunicipalityTestCase
{
    use EjaCompletionTelasFixtures;

    private function prepare(): void
    {
        $this->travelTo(Carbon::parse('2025-12-18 15:00:00'));
        config()->set('tenancy.deployed_db_key', 'municipio_a');
    }

    #[DataProvider('allowedRoles')]
    public function test_direcao_e_secretaria_consultam_apuracao(
        string $role,
    ): void {
        $this->prepare();

        $fixture = $this->ejaFixture();
        $this->ejaLogin($role);

        $this->get($this->ejaBase())
            ->assertOk()
            ->assertSee('Estudante Fictício da EJA')
            ->assertSee('Conclusão da EJA')
            ->assertSee('Sem decisão registrada')
            ->assertHeader('Referrer-Policy', 'no-referrer');

        $response = $this->get(
            $this->ejaBase().'/'.$fixture['enrollment']
        )->assertOk()
            ->assertSee('Resultado aprovado e fechamento conferidos.')
            ->assertSee('Unidades curriculares e fontes de comprovação')
            ->assertSee('Registrar decisão acadêmica')
            ->assertSee('1.600 h')
            ->assertDontSee('HISTORICO-FICTICIO-EJA');

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );

        $assessment = $response->viewData('assessment');

        $this->assertTrue($assessment['approved']);
        $this->assertTrue($assessment['policyValid']);
        $this->assertCount(4, $assessment['units']);
        $this->assertSame([], $assessment['pending']);

        foreach ($assessment['units'] as $unit) {
            $this->assertContains(
                'estudos_anteriores:'.$fixture['prior'],
                array_column($unit['options'], 'value')
            );

            $this->assertArrayNotHasKey('source_sha256', $unit);
        }
    }

    public static function allowedRoles(): array
    {
        return [
            'direcao' => ['school_director'],
            'secretaria' => ['school_secretary'],
        ];
    }

    public function test_lista_apenas_turmas_70_encerradas_da_propria_escola(): void
    {
        $this->prepare();

        $this->ejaFixture(
            studentName: 'Estudante EJA Elegível Fictício'
        );

        $this->ejaFixture(
            classCode: 69,
            studentName: 'Estudante Anos Iniciais Fictício'
        );

        $this->ejaFixture(
            classCode: 72,
            studentName: 'Estudante Multietapas Fictício'
        );

        $this->ejaFixture(
            closed: false,
            studentName: 'Estudante Turma Aberta Fictício'
        );

        $foreign = $this->ejaFixture(
            schoolId: self::ESCOLA_A2,
            studentName: 'Estudante Escola Alheia Fictício'
        );

        $this->ejaLogin();

        $this->get($this->ejaBase())
            ->assertOk()
            ->assertSee('Estudante EJA Elegível Fictício')
            ->assertDontSee('Estudante Anos Iniciais Fictício')
            ->assertDontSee('Estudante Multietapas Fictício')
            ->assertDontSee('Estudante Turma Aberta Fictício')
            ->assertDontSee('Estudante Escola Alheia Fictício');

        $this->get($this->ejaBase().'/'.$foreign['enrollment'])
            ->assertNotFound();
    }

    #[DataProvider('deniedRoles')]
    public function test_outros_perfis_nao_consultam_nem_confirmam(
        string $role,
    ): void {
        $this->prepare();

        $fixture = $this->ejaFixture();

        $this->ejaLogin($role);

        $this->get($this->ejaBase())->assertForbidden();

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $this->get($url)->assertForbidden();
        $this->post($url, $this->ejaPayload($fixture))
            ->assertForbidden();

        $this->ejaTenant(fn () => $this->assertSame(
            0,
            StudentEjaCompletionVersion::query()->count()
        ));
    }

    public static function deniedRoles(): array
    {
        return [
            'professor' => ['teacher'],
            'gestao municipal sem autoridade escolar' => ['municipal_manager'],
        ];
    }

    public function test_politica_pode_restringir_confirmacao_a_direcao(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture(
            confirmationRole: 'school_director'
        );

        $this->ejaLogin('school_secretary');

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $this->get($url)
            ->assertOk()
            ->assertSee('Confirmação indisponível para o seu perfil')
            ->assertDontSee('Registrar decisão acadêmica');

        $this->post($url, $this->ejaPayload($fixture))
            ->assertForbidden();
    }

    public function test_escola_alheia_e_municipio_alheio_nao_acessam(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture();

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $this->ejaLogin(
            schoolId: self::ESCOLA_A2
        );

        $this->get($this->ejaBase())->assertForbidden();
        $this->get($url)->assertForbidden();
        $this->post($url, $this->ejaPayload($fixture))
            ->assertForbidden();

        $this->get(
            $this->ejaBase(self::ESCOLA_A2).'/'.$fixture['enrollment']
        )->assertNotFound();

        $this->ejaLogin(
            schoolId: self::ESCOLA_B1,
            otherMunicipality: true
        );

        $this->get($url)->assertForbidden();

        $this->postJson($url, $this->ejaPayload($fixture))
            ->assertForbidden();
    }

    public function test_politica_ausente_mostra_pendencia_e_impede_gravacao(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture(withPolicy: false);

        $this->ejaLogin();

        $this->get($this->ejaBase())
            ->assertOk()
            ->assertSee('Configuração municipal pendente');

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $this->get($url)
            ->assertOk()
            ->assertSee('O município ainda não possui política')
            ->assertDontSee('Registrar decisão acadêmica');

        $payload = $this->ejaPayload($fixture);
        $payload['policy_id'] = (string) Str::uuid();

        $this->post($url, $payload)
            ->assertStatus(303)
            ->assertSessionHasErrors('decision')
            ->assertSessionMissing('_old_input');

        $this->ejaTenant(fn () => $this->assertSame(
            0,
            StudentEjaCompletionVersion::query()->count()
        ));
    }

    public function test_resultado_pendente_aparece_e_impede_reconhecimento(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture(confirmed: false);

        $this->ejaLogin();

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $response = $this->get($url)
            ->assertOk()
            ->assertSee('Pendências encontradas')
            ->assertSee('É necessário resultado aprovado, confirmado e sem revisão pendente.');

        $this->assertFalse($response->viewData('canRecognize'));

        $this->post($url, $this->ejaPayload($fixture))
            ->assertStatus(303)
            ->assertSessionHasErrors('recognized_units');
    }

    public function test_sem_segundo_fator_real_nao_confirma(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture();

        $this->ejaLogin(verify: false);

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $this->get($url)
            ->assertRedirect(route('two-factor.challenge'));

        $this->postJson($url, $this->ejaPayload($fixture))
            ->assertForbidden();

        $this->ejaTenant(fn () => $this->assertSame(
            0,
            StudentEjaCompletionVersion::query()->count()
        ));
    }

    public function test_segundo_fator_expirado_nao_guarda_formulario(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture();

        $this->ejaLogin();

        $this->travel(16)->minutes();

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $this->post($url, $this->ejaPayload($fixture))
            ->assertRedirect(route('two-factor.challenge'))
            ->assertSessionMissing('_old_input')
            ->assertSessionMissing('astuti.two_factor.pending_input')
            ->assertSessionHas('url.intended', $this->ejaBase());

        $this->postJson($url, $this->ejaPayload($fixture))
            ->assertForbidden();

        $this->ejaTenant(fn () => $this->assertSame(
            0,
            StudentEjaCompletionVersion::query()->count()
        ));
    }

    public function test_registra_reconhecimento_e_nova_versao_sem_emitir(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture();

        $this->ejaLogin('school_secretary');

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $this->post($url, $this->ejaPayload($fixture))
            ->assertStatus(303)
            ->assertRedirect($url)
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('_old_input');

        $this->get($url)
            ->assertOk()
            ->assertSee('Conclusão reconhecida')
            ->assertSee('Histórico de decisões nesta escola');

        $firstId = $this->ejaTenant(function (): string {
            $first = StudentEjaCompletionVersion::query()->sole();

            $this->assertSame(1, $first->version);
            $this->assertSame(96000, $first->recognized_minutes);
            $this->assertSame('reconhecida', $first->decision);

            return $first->id;
        });

        $payload = $this->ejaPayload($fixture, 1);
        $payload['decision'] = 'nao_reconhecida';
        $payload['reason_code'] = 'revisao_academica';
        $payload['completed_on'] = null;
        $payload['sources'] = [];

        $this->post($url, $payload)
            ->assertStatus(303)
            ->assertSessionHasNoErrors();

        $this->get($url)
            ->assertOk()
            ->assertSee('Conclusão reconhecida')
            ->assertSee('Conclusão não reconhecida')
            ->assertSee('Revisão acadêmica necessária');

        $this->ejaTenant(function () use ($firstId, $fixture): void {
            $versions = StudentEjaCompletionVersion::query()
                ->orderBy('version')
                ->get();

            $this->assertCount(2, $versions);
            $this->assertSame($firstId, $versions[1]->previous_version_id);
            $this->assertSame(2, $versions[1]->version);
            $this->assertSame('nao_reconhecida', $versions[1]->decision);
            $this->assertSame(0, $versions[1]->recognized_minutes);
            $this->assertSame('reconhecida', $versions[0]->decision);

            $this->assertSame(
                0,
                IssuedDocument::query()
                    ->where('student_id', $fixture['student'])
                    ->count()
            );
        });

        $this->post($url, $payload)
            ->assertStatus(303)
            ->assertSessionHasErrors('expected_version');
    }

    public function test_formulario_com_politica_antiga_e_recusado(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture();

        $this->ejaLogin();

        $this->ejaTenant(function () use ($fixture): void {
            EjaCompletionPolicy::query()->create([
                'id' => (string) Str::uuid(),
                'version' => 2,
                'inep_stage_code' => 70,
                'required_minutes' => 96000,
                'confirmation_role' => 'both',
                'normative_reference' => 'Segunda norma municipal fictícia para ensaio.',
                'curricular_requirements' => $fixture['requirements'],
                'recorded_by' => $this->auditFixtureUser->id,
            ]);
        });

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $this->post($url, $this->ejaPayload($fixture))
            ->assertStatus(303)
            ->assertSessionHasErrors('decision')
            ->assertSessionMissing('_old_input');

        $this->ejaTenant(fn () => $this->assertSame(
            0,
            StudentEjaCompletionVersion::query()->count()
        ));
    }

    public function test_recusa_carga_injetada_e_fonte_de_outro_aluno(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture();
        $other = $this->ejaFixture(
            studentName: 'Outro Estudante Fictício'
        );

        $this->ejaLogin();

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $payload = $this->ejaPayload($fixture);
        $payload['recognized_minutes'] = 1000000;

        $this->post($url, $payload)
            ->assertStatus(303)
            ->assertSessionHasErrors('decision')
            ->assertSessionMissing('_old_input');

        $payload = $this->ejaPayload($fixture);

        $unitId = array_key_first($payload['sources']);

        $payload['sources'][$unitId] = 'estudos_anteriores:'.$other['prior'];

        $this->post($url, $payload)
            ->assertStatus(303)
            ->assertSessionHasErrors('recognized_units');

        $this->ejaTenant(fn () => $this->assertSame(
            0,
            StudentEjaCompletionVersion::query()->count()
        ));
    }

    public function test_previa_de_unificacao_bloqueia_cadastro_com_decisao_eja(): void
    {
        $this->prepare();

        $fixture = $this->ejaFixture();

        $this->ejaLogin();

        $url = $this->ejaBase().'/'.$fixture['enrollment'];

        $this->post($url, $this->ejaPayload($fixture))
            ->assertStatus(303)
            ->assertSessionHasNoErrors();

        $kept = $this->ejaTenant(fn (): string => Student::query()->create([
            'id' => (string) Str::uuid(),
            'full_name' => 'Cadastro Mantido Fictício',
            'birth_date' => '1995-03-10',
        ])->id);

        $this->ejaLogin('municipal_manager');

        $base = '/m/municipio-a/alunos/unificacoes';

        $preview = $this->get($base.'/previa?'.http_build_query([
            'mantido' => $kept,
            'origem' => $fixture['student'],
        ]))->assertOk()
            ->assertSee('O cadastro duplicado possui decisões de conclusão da EJA.')
            ->assertSee('A unificação fica bloqueada');

        $plan = $preview->viewData('plan');

        $this->assertSame(
            ['move' => 0, 'stay' => 1],
            $plan['counts']['student_eja_completion_versions']
        );

        $this->post($base, [
            'mantido' => $kept,
            'origem' => $fixture['student'],
            'preview_sha256' => $plan['sha256'],
            'motivo' => 'Conferência de duplicidade fictícia',
            'ciencia' => '1',
        ])->assertStatus(303)
            ->assertSessionHas('merge_errors');

        $this->ejaTenant(function () use ($fixture): void {
            $db = DB::connection('tenant');

            $this->assertSame(
                0,
                $db->table('student_merges')->count()
            );

            $this->assertSame(
                $fixture['student'],
                $db->table('student_enrollments')
                    ->where('id', $fixture['enrollment'])
                    ->value('student_id')
            );

            $this->assertSame(
                $fixture['student'],
                StudentEjaCompletionVersion::query()->sole()->student_id
            );
        });
    }
}
```

`tests/Feature/Documents/RegisterEjaCompletionPolicyTest.php`

```
<?php

namespace Tests\Feature\Documents;

use App\Models\Tenant\EjaCompletionPolicy;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\EjaCompletionTelasFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class RegisterEjaCompletionPolicyTest extends TwoMunicipalityTestCase
{
    use EjaCompletionTelasFixtures;

    public function test_comando_confere_publica_e_audita_novas_versoes(): void
    {
        $fixture = $this->ejaFixture(withPolicy: false);

        $user = $this->criarUsuario('gestao-eja@example.invalid');

        $this->vincular(
            $user,
            $this->municipioA,
            'municipal_manager'
        );

        $data = [
            'version' => 1,
            'required_hours' => 1600,
            'confirmation_role' => 'school_director',
            'normative_reference' => 'Norma municipal fictícia de conclusão da EJA.',
            'curricular_requirements' => $fixture['requirements'],
        ];

        $path = $this->policyFile($data);

        try {
            $arguments = [
                'municipio' => 'municipio-a',
                '--arquivo' => $path,
                '--responsavel' => $user->email,
            ];

            $this->artisan('astuti:eja-politica', $arguments)
                ->expectsOutput('Conferência concluída. Nada foi gravado.')
                ->assertSuccessful();

            $this->ejaTenant(fn () => $this->assertSame(
                0,
                EjaCompletionPolicy::query()->count()
            ));

            $arguments['--confirmar'] = 'REGISTRAR-POLITICA-EJA';

            $this->artisan('astuti:eja-politica', $arguments)
                ->assertSuccessful();

            $this->ejaTenant(function () use ($user): void {
                $policy = EjaCompletionPolicy::query()->sole();

                $this->assertSame(1, $policy->version);
                $this->assertSame(96000, $policy->required_minutes);
                $this->assertSame('school_director', $policy->confirmation_role);
                $this->assertSame($user->id, $policy->recorded_by);

                $audit = DB::connection('tenant')
                    ->table('audit_logs')
                    ->where(
                        'action',
                        'academic.eja_completion_policy.registered'
                    )
                    ->where('auditable_id', $policy->id)
                    ->sole();

                $after = json_decode(
                    $audit->after,
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                );

                $this->assertSame($user->id, $audit->user_id);
                $this->assertSame(1, $after['version']);
                $this->assertSame(96000, $after['required_minutes']);
                $this->assertSame(4, $after['item_count']);

                $this->assertArrayNotHasKey(
                    'normative_reference',
                    $after
                );

                $this->assertArrayNotHasKey(
                    'curricular_requirements',
                    $after
                );
            });

            // Não pode repetir a versão anterior.
            $this->artisan('astuti:eja-politica', $arguments)
                ->assertExitCode(2);

            $data['version'] = 2;
            $data['required_hours'] = 1800;
            $data['confirmation_role'] = 'both';

            foreach ($data['curricular_requirements'] as &$unit) {
                $unit['minutes'] = 27000;
            }

            unset($unit);

            file_put_contents(
                $path,
                json_encode($data, JSON_THROW_ON_ERROR)
            );

            $this->artisan('astuti:eja-politica', $arguments)
                ->assertSuccessful();

            $this->ejaTenant(function (): void {
                $policies = EjaCompletionPolicy::query()
                    ->orderBy('version')
                    ->get();

                $this->assertCount(2, $policies);
                $this->assertSame(96000, $policies[0]->required_minutes);
                $this->assertSame(108000, $policies[1]->required_minutes);
                $this->assertSame('both', $policies[1]->confirmation_role);
            });
        } finally {
            unlink($path);
        }
    }

    public function test_comando_recusa_autoridade_alheia_e_carga_abaixo_do_piso(): void
    {
        $fixture = $this->ejaFixture(withPolicy: false);

        $manager = $this->criarUsuario('gestao-eja@example.invalid');
        $secretary = $this->criarUsuario('secretaria-eja@example.invalid');

        $this->vincular(
            $manager,
            $this->municipioA,
            'municipal_manager'
        );

        $this->vincular(
            $secretary,
            $this->municipioA,
            'school_secretary',
            [self::ESCOLA_A1]
        );

        $data = [
            'version' => 1,
            'required_hours' => 1600,
            'confirmation_role' => 'both',
            'normative_reference' => 'Norma municipal fictícia para ensaio.',
            'curricular_requirements' => $fixture['requirements'],
        ];

        $path = $this->policyFile($data);

        try {
            $arguments = [
                'municipio' => 'municipio-a',
                '--arquivo' => $path,
                '--responsavel' => $secretary->email,
                '--confirmar' => 'REGISTRAR-POLITICA-EJA',
            ];

            $this->artisan('astuti:eja-politica', $arguments)
                ->assertExitCode(2);

            $arguments['--responsavel'] = $manager->email;

            $data['required_hours'] = 1599;

            file_put_contents(
                $path,
                json_encode($data, JSON_THROW_ON_ERROR)
            );

            $this->artisan('astuti:eja-politica', $arguments)
                ->assertFailed();

            $this->ejaTenant(fn () => $this->assertSame(
                0,
                EjaCompletionPolicy::query()->count()
            ));
        } finally {
            unlink($path);
        }
    }

    private function policyFile(array $data): string
    {
        $path = tempnam(sys_get_temp_dir(), 'astuti-eja-test-');

        if ($path === false) {
            throw new RuntimeException('Não foi possível criar fixture temporária.');
        }

        file_put_contents(
            $path,
            json_encode($data, JSON_THROW_ON_ERROR)
        );

        return $path;
    }
}
```

### **3.1. Limpeza restrita das fixtures novas**

`tests/Support/LimpaBaseTenantDescartavel.php`

**Âncora:** início do método existente:

```
protected function limparBaseTenantDescartavel(): void
{
```

Acrescentar imediatamente após a abertura do método:

```
// As decisões e políticas EJA são imutáveis e possuem FKs compostas.
// Limpeza exclusiva das bases descartáveis, antes das matrículas.
if (Schema::connection('tenant')->hasTable('student_eja_completion_versions')) {
    $db = DB::connection('tenant');

    if (! preg_match('/\A[a-z0-9_]+_test\z/D', $db->getDatabaseName())) {
        throw new RuntimeException(
            'Limpeza da conclusão da EJA disponível apenas em banco descartável.'
        );
    }

    $db->statement(
        'TRUNCATE TABLE student_eja_completion_versions, eja_completion_policies'
    );
}
```

Essa alteração é necessária porque os testes HTTP da EJA03 efetivamente persistem as decisões, diferentemente dos testes transacionais isolados do EJA02.

Não utilizar `CASCADE`, desativar gatilhos ou suspender a integridade referencial.

### **3.2. Cobertura visual e verificação de margens**

`tests/Feature/Layout/AllSchoolPagesOpenTest.php`

**Âncora 1:**

```
use Tests\Support\CertificadoTelasFixtures;
```

Acrescentar na seção de imports:

```
use Tests\Support\EjaCompletionTelasFixtures;
```

**Âncora 2:**

```
use CertificadoTelasFixtures;
```

Acrescentar na seção de traits:

```
use EjaCompletionTelasFixtures;
```

**Âncora 3:** imediatamente antes do método existente:

```
public function test_certificados_e_ficha_em_branco_abrem_e_sao_dumpados(): void
```

Acrescentar:

```
public function test_conclusao_eja_abre_e_tem_margens_conferiveis(): void
{
    $this->travelTo(Carbon::parse('2025-12-18 15:00:00'));

    config()->set('tenancy.deployed_db_key', 'municipio_a');

    $fixture = $this->ejaFixture();

    $this->ejaLogin('school_director');

    $base = $this->ejaBase();

    $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1)
        ->assertOk()
        ->assertSee('Conferir conclusão da EJA');

    $dump = getenv('ASTUTI_DUMP_TELAS') ?: null;

    if ($dump !== null && ! is_dir($dump)) {
        mkdir($dump, 0775, true);
    }

    foreach ([
        'eja_conclusao_lista' => $base,
        'eja_conclusao_decisao' => $base.'/'.$fixture['enrollment'],
    ] as $name => $url) {
        $response = $this->get($url)->assertOk();

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );

        if ($dump !== null) {
            $html = str_replace(
                rtrim((string) config('app.url'), '/').'/',
                'file://'.public_path().'/',
                $response->getContent()
            );

            file_put_contents(
                rtrim($dump, '/').'/'.$name.'.html',
                $html
            );
        }
    }
}
```

## **4. Validação antes da publicação**

```
git diff --check

vendor/bin/pint --dirty

php artisan test --filter=EjaCompletion

php artisan test --filter=RegisterEjaCompletionPolicyTest

php artisan test --filter=StudentMerge

php artisan test --filter=ArchiveCatalogTest

php artisan test --filter=NavegacaoPorTarefa

php artisan test --filter=RetomadaFormularioTest

php artisan test --filter=SecurityHeadersTest

ASTUTI_DUMP_TELAS=/tmp/telas-eja03 \
    php artisan test --filter=AllSchoolPagesOpenTest

python3 scripts/qualidade/checar-margens.py \
    /tmp/telas-eja03 1440 390

npm run test:ui

php artisan test --testsuite=Feature

git diff --stat
```

## **5. Ressalvas para revisão do programador-chefe**

- **Nenhuma migração nova.** A EJA03 utiliza as duas tabelas da `000097`, preservando as permissões PostgreSQL já estabelecidas no #526.
- O comando administrativo registra a política usando a conexão municipal e, em produção, exige `astuti_migracao`. A conta web continua sem permissão de gravação de políticas.
- A prévia não seleciona fontes automaticamente. O reconhecimento exige decisão expressa e nova validação transacional pelo serviço.
- Há uma limitação importante herdada do EJA02: o resolvedor de estudos anteriores verifica a conferência documental, a existência do componente e o limite global da carga, mas não comprova sozinho a aprovação individual em cada módulo. O resolvedor da rede utiliza a carga da matriz, não a totalidade das aulas efetivamente ministradas. A ciência expressa da autoridade escolar não elimina essas limitações. Recomendo revisar esses pontos antes da disponibilização operacional e, obrigatoriamente, antes da EJA04.
- Não implementei emissão, impressão, revogação, QR Code ou alterações em `CompletionCertificate` e `RenewalStage`. A4 não se aplica a este bloco, pois não há impressão nova.
- Não executei Pint, PHPUnit, PostgreSQL, testes de interface ou CI neste ambiente. Os códigos acima constituem a proposta para revisão e ensaio. Nenhuma branch, commit, publicação ou merge foi realizado.

**EJA03 entregue para revisão. EJA04 não iniciada.**
