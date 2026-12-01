<?php

namespace App\Http\Controllers;

use App\Address\BrazilianStates;
use App\Audit\AuditTrail;
use App\Auth\WaitlistAccess;
use App\Documents\VerificationCode;
use App\Import\Students\ImportedGuardianLinker;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\WaitlistRequest;
use App\Services\PostalCodeLookupService;
use App\Students\EnrollmentAdmission;
use App\Validation\Cpf;
use App\Waitlist\StageCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WaitlistController extends Controller
{
    private const OPEN_STATUSES = ['aguardando', 'convocado'];

    private const SHIFTS = ['manha' => 'Manhã', 'tarde' => 'Tarde', 'integral' => 'Integral'];

    public function index(Request $request, string $municipio, WaitlistAccess $access, StageCalculator $calculator): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $user = $request->user();

        abort_unless($access->canView($user, $municipality), 403);
        $visible = $access->visibleSchoolIds($user, $municipality);
        $filters = $request->validate([
            'escola' => ['nullable', 'uuid', Rule::in($visible)],
            'etapa' => ['nullable', Rule::in(array_keys(WaitlistRequest::STAGES))],
            'situacao' => ['nullable', Rule::in(['abertos', 'todos', ...array_keys(WaitlistRequest::STATUSES)])],
            'busca' => ['nullable', 'string', 'max:120'],
            'ano' => ['nullable', 'integer', 'between:2020,2100'],
        ]);

        $year = (int) ($filters['ano'] ?? $calculator->cutoff()->year);
        $status = $filters['situacao'] ?? 'abertos';
        $search = trim((string) ($filters['busca'] ?? ''));

        // A posição é calculada ANTES dos filtros e da busca. Pedidos encerrados
        // ficam em partição separada e jamais alteram a posição dos abertos.
        // Uma inscrição aparece uma vez em cada escola de preferência.
        $ranked = DB::connection('tenant')->table('waitlist_requests as pedido')
            ->join('waitlist_preferences as pref', 'pref.waitlist_request_id', '=', 'pedido.id')
            ->join('schools as escola', 'escola.id', '=', 'pref.school_id')
            ->whereIn('pref.school_id', $visible)
            ->where('escola.status', 'active')
            ->whereNull('pedido.deleted_at')
            ->select([
                'pedido.id', 'pedido.protocol', 'pedido.child_name', 'pedido.guardian_name',
                'pedido.stage', 'pedido.intake_year', 'pedido.status',
                'pedido.priority_count', 'pedido.requested_at',
                'pref.school_id', 'pref.preference_order', 'escola.name as school_name',
            ])
            ->selectRaw("CASE WHEN pedido.status IN ('aguardando', 'convocado')
                THEN ROW_NUMBER() OVER (
                    PARTITION BY pref.school_id, pedido.intake_year, pedido.stage,
                        (pedido.status IN ('aguardando', 'convocado'))
                    ORDER BY pedido.priority_count DESC, pedido.requested_at, pedido.id
                ) ELSE NULL END AS queue_position");

        $items = DB::connection('tenant')->query()->fromSub($ranked, 'fila')
            ->where('fila.intake_year', $year)
            ->when(isset($filters['escola']), fn ($q) => $q->where('fila.school_id', $filters['escola']))
            ->when(isset($filters['etapa']), fn ($q) => $q->where('fila.stage', $filters['etapa']))
            ->when($status === 'abertos', fn ($q) => $q->whereIn('fila.status', self::OPEN_STATUSES))
            ->when($status !== 'abertos' && $status !== 'todos', fn ($q) => $q->where('fila.status', $status))
            ->when($search !== '', function ($q) use ($search): void {
                $pattern = '%'.addcslashes($search, '%_').'%';
                $q->where(function ($q) use ($pattern): void {
                    $q->where('fila.child_name', 'ilike', $pattern)
                        ->orWhere('fila.guardian_name', 'ilike', $pattern)
                        ->orWhere('fila.protocol', 'ilike', $pattern);
                });
            })
            ->orderBy('fila.school_name')->orderBy('fila.stage')
            ->orderByRaw('fila.queue_position ASC NULLS LAST')
            ->orderBy('fila.requested_at')->paginate(50)->withQueryString();

        $schools = School::query()->whereIn('id', $visible)->where('status', 'active')->orderBy('name')->get(['id', 'name']);
        app(AuditTrail::class)->record('tenant', 'waitlist.list.viewed');

        return response()->view('waitlist.index', [
            'municipality' => $municipality,
            'items' => $items,
            'schools' => $schools,
            'filters' => $filters,
            'search' => $search,
            'year' => $year,
            'status' => $status,
            'canCreate' => $access->canCreate($user, $municipality),
            'stages' => WaitlistRequest::STAGES,
            'statuses' => WaitlistRequest::STATUSES,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function create(Request $request, string $municipio, WaitlistAccess $access, StageCalculator $calculator): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        abort_unless($access->canCreate($request->user(), $municipality), 403);

        $eligible = $access->offeringSchoolIds();
        $schools = School::query()->whereIn('id', $eligible)->where('status', 'active')->orderBy('name')->get(['id', 'name']);

        return response()->view('waitlist.create', [
            'municipality' => $municipality,
            'schools' => $schools,
            'firstChoiceIds' => $access->writableSchoolIds($request->user(), $municipality),
            'cutoff' => $calculator->cutoff(),
            'priorities' => WaitlistRequest::PRIORITIES,
            'shifts' => self::SHIFTS,
            'states' => BrazilianStates::NAMES,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(
        Request $request,
        string $municipio,
        WaitlistAccess $access,
        StageCalculator $calculator,
    ): RedirectResponse {
        $municipality = $request->attributes->get('astuti.municipality');
        abort_unless($access->canCreate($request->user(), $municipality), 403);

        $rawCpf = trim((string) $request->input('cpf', ''));
        $request->merge([
            'child_name' => $this->cleanName($request->input('child_name')),
            'guardian_name' => $this->cleanName($request->input('guardian_name')),
            'cpf' => $rawCpf === '' ? null : (Cpf::normalize($rawCpf) ?? $rawCpf),
            'guardian_phone' => preg_replace('/\D/', '', (string) $request->input('guardian_phone')),
            'postal_code' => $this->formatCep($request->input('postal_code')),
        ]);

        // Os dois campos de preferência opcionais chegam vazios no HTML.
        // Não contam como escolhas nem acionam a validação de UUID.
        $preferences = $request->input('preferences', []);
        if (is_array($preferences)) {
            $request->merge(['preferences' => array_values(array_filter(
                $preferences,
                fn ($value): bool => is_string($value) && trim($value) !== '',
            ))]);
        }

        $data = $request->validate([
            'child_name' => ['required', 'string', 'min:5', 'max:180'],
            'birth_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'cpf' => ['nullable', new Cpf],
            'guardian_name' => ['required', 'string', 'min:5', 'max:180'],
            'guardian_phone' => ['required', 'regex:/\A[1-9]\d{9,10}\z/'],
            'postal_code' => ['required', 'regex:/\A\d{5}-\d{3}\z/'],
            'address_street' => ['required', 'string', 'max:180'],
            'address_number' => ['required', 'string', 'max:20'],
            'address_complement' => ['nullable', 'string', 'max:180'],
            'address_district' => ['required', 'string', 'max:120'],
            'address_city' => ['required', 'string', 'max:120'],
            'address_state' => ['required', 'size:2', BrazilianStates::VALIDATION_RULE],
            'desired_shift' => ['required', Rule::in(array_keys(self::SHIFTS))],
            'preferences' => ['required', 'array', 'min:1', 'max:3'],
            'preferences.*' => ['required', 'uuid', 'distinct'],
            'priority_flags' => ['nullable', 'array'],
            'priority_flags.*' => ['nullable', 'in:1'],
            'priority_reasons' => ['nullable', 'array'],
            'priority_reasons.*' => ['nullable', 'string', 'max:200'],
            'confirm_stage' => ['accepted'],
            'confirm_duplicate' => ['nullable', 'boolean'],
        ], [
            'confirm_stage.accepted' => 'Confira e confirme a etapa calculada pela data de corte.',
            'guardian_phone.regex' => 'Informe um telefone com DDD, de 10 ou 11 números.',
            'postal_code.regex' => 'Informe um CEP no formato 00000-000.',
        ]);

        $stage = $calculator->stageFor($data['birth_date']);
        if ($stage === null) {
            throw ValidationException::withMessages([
                'birth_date' => 'A data de nascimento não corresponde às etapas de educação infantil deste ano de ingresso.',
            ]);
        }

        $schools = array_values(array_unique($data['preferences']));
        $available = $access->offeringSchoolIds();
        if (array_diff($schools, $available) !== []) {
            throw ValidationException::withMessages(['preferences' => 'Selecione somente escolas ativas que ofereçam educação infantil.']);
        }
        if (! in_array($schools[0], $access->writableSchoolIds($request->user(), $municipality), true)) {
            abort(403, 'A primeira escola deve estar no escopo de cadastro da sua unidade.');
        }

        $reasons = $data['priority_reasons'] ?? [];
        $flags = $data['priority_flags'] ?? [];
        if (array_diff(array_keys($flags), array_keys(WaitlistRequest::PRIORITIES)) !== []
            || array_diff(array_keys($reasons), array_keys(WaitlistRequest::PRIORITIES)) !== []) {
            throw ValidationException::withMessages(['priority_flags' => 'Selecione somente critérios de prioridade disponíveis.']);
        }

        $criteria = [];
        foreach (WaitlistRequest::PRIORITIES as $code => $label) {
            if (($flags[$code] ?? null) === '1' || ($flags[$code] ?? null) === 1) {
                $justification = trim((string) ($reasons[$code] ?? ''));
                if (mb_strlen($justification) < 10) {
                    throw ValidationException::withMessages([
                        'priority_reasons.'.$code => 'Explique brevemente o critério selecionado, com pelo menos 10 caracteres.',
                    ]);
                }
                $criteria[$code] = $justification;
            }
        }

        if (! $request->boolean('confirm_duplicate') && $this->hasOpenDuplicate($data)) {
            return back()->withInput()->with('waitlist_duplicate_warning', true)->withErrors([
                'child_name' => 'Existe um pedido aberto com estes dados. Confira antes de registrar. Se for outro pedido legítimo, marque a confirmação e envie novamente.',
            ]);
        }

        $cutoff = $calculator->cutoff();
        $record = DB::connection('tenant')->transaction(function () use ($request, $data, $stage, $cutoff, $criteria, $schools): WaitlistRequest {
            $record = WaitlistRequest::query()->create([
                'id' => (string) Str::uuid(),
                'protocol' => VerificationCode::generate(),
                'child_name' => $data['child_name'],
                'birth_date' => $data['birth_date'],
                'cpf' => $data['cpf'] ?? null,
                'guardian_name' => $data['guardian_name'],
                'guardian_phone' => $data['guardian_phone'],
                'postal_code' => $data['postal_code'],
                'address_street' => trim($data['address_street']),
                'address_number' => trim($data['address_number']),
                'address_complement' => $data['address_complement'] ?? null,
                'address_district' => trim($data['address_district']),
                'address_city' => trim($data['address_city']),
                'address_state' => $data['address_state'],
                'intake_year' => $cutoff->year,
                'cutoff_date' => $cutoff->format('Y-m-d'),
                'stage' => $stage,
                'desired_shift' => $data['desired_shift'],
                'priority_criteria' => $criteria,
                'priority_count' => count($criteria),
                'status' => 'aguardando',
                'requested_at' => now(),
                'created_by' => $request->user()->id,
            ]);

            foreach ($schools as $position => $schoolId) {
                $record->preferences()->create([
                    'id' => (string) Str::uuid(),
                    'school_id' => $schoolId,
                    'preference_order' => $position + 1,
                ]);
            }

            app(AuditTrail::class)->record('tenant', 'waitlist.created', WaitlistRequest::class, $record->id, null, [
                'status' => $record->status,
                'stage' => $record->stage,
                'intake_year' => $record->intake_year,
                'requested_at' => $record->requested_at,
                'cpf' => $record->cpf,
                'guardian_phone' => $record->guardian_phone,
                'priority_criteria' => $record->priority_criteria,
            ]);

            return $record;
        });

        return redirect()->route('waitlist.show', ['municipio' => $municipality->slug, 'pedido' => $record->id])
            ->with('status', 'Pedido de vaga registrado. Informe à família o protocolo '.$record->protocol.'.');
    }

    public function show(Request $request, string $municipio, string $pedido, WaitlistAccess $access): Response
    {
        [$municipality, $record, $canChange] = $this->authorizedRequest($request, $pedido, $access);
        $record->load(['preferences.school']);
        $history = DB::connection('tenant')->table('waitlist_status_changes')
            ->where('waitlist_request_id', $record->id)->orderByDesc('changed_at')->get();

        app(AuditTrail::class)->record('tenant', 'waitlist.viewed', WaitlistRequest::class, $record->id);

        return response()->view('waitlist.show', [
            'municipality' => $municipality,
            'record' => $record,
            'history' => $history,
            'canChange' => $canChange,
            'statuses' => WaitlistRequest::STATUSES,
            'stages' => WaitlistRequest::STAGES,
            'priorities' => WaitlistRequest::PRIORITIES,
            'shifts' => self::SHIFTS,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function changeStatus(
        Request $request,
        string $municipio,
        string $pedido,
        WaitlistAccess $access,
    ): RedirectResponse {
        [$municipality, $record, $canChange] = $this->authorizedRequest($request, $pedido, $access);
        abort_unless($canChange, 403);

        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(WaitlistRequest::STATUSES))],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        DB::connection('tenant')->transaction(function () use ($record, $data, $request): void {
            $locked = WaitlistRequest::query()->lockForUpdate()->findOrFail($record->id);
            $before = $locked->status;
            if ($before === $data['status']) {
                throw ValidationException::withMessages(['status' => 'Escolha uma situação diferente da atual.']);
            }

            $locked->status = $data['status'];
            $locked->save();

            DB::connection('tenant')->table('waitlist_status_changes')->insert([
                'id' => (string) Str::uuid(),
                'waitlist_request_id' => $locked->id,
                'previous_status' => $before,
                'new_status' => $locked->status,
                'reason' => trim($data['reason']),
                'changed_by' => $request->user()->id,
                'changed_at' => now(),
            ]);
            app(AuditTrail::class)->record('tenant', 'waitlist.status.changed', WaitlistRequest::class, $locked->id,
                ['status' => $before], ['status' => $locked->status, 'status_reason' => $data['reason']]);
        });

        return redirect()->route('waitlist.show', ['municipio' => $municipality->slug, 'pedido' => $record->id])
            ->with('status', 'Situação atualizada com justificativa e auditoria.');
    }

    public function archive(
        Request $request,
        string $municipio,
        string $pedido,
        WaitlistAccess $access,
    ): RedirectResponse {
        [$municipality, $record, $canChange] = $this->authorizedRequest($request, $pedido, $access);
        abort_unless($canChange, 403);
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']]);

        DB::connection('tenant')->transaction(function () use ($record, $data, $request): void {
            $locked = WaitlistRequest::query()->lockForUpdate()->findOrFail($record->id);
            // O motivo fica no pedido (que pode conter dado sensível) e não vai para a auditoria.
            $locked->forceFill([
                'deleted_at' => now(),
                'deleted_by' => $request->user()->id,
                'deletion_reason' => trim($data['reason']),
            ])->save();

            app(AuditTrail::class)->record('tenant', 'waitlist.archived', WaitlistRequest::class, $locked->id,
                ['deleted_at' => null], ['deleted_at' => $locked->deleted_at]);
        });

        return redirect()->route('waitlist.index', ['municipio' => $municipality->slug])
            ->with('status', 'Pedido arquivado sem exclusão dos registros.');
    }

    /**
     * Matrícula a partir da fila: a criança vira aluno da turma escolhida, o
     * responsável é vinculado e o pedido fica "Atendido", tudo numa transação.
     * Só para escolas de preferência que a pessoa pode gerir.
     */
    public function enrollForm(Request $request, string $municipio, string $pedido, WaitlistAccess $access): Response|RedirectResponse
    {
        [$municipality, $record, $canChange] = $this->authorizedRequest($request, $pedido, $access);
        abort_unless($canChange, 403);
        if (! in_array($record->status, self::OPEN_STATUSES, true)) {
            return redirect()->route('waitlist.show', ['municipio' => $municipality->slug, 'pedido' => $record->id])
                ->withErrors(['matricula' => 'Só pedidos aguardando ou convocados podem ser matriculados.']);
        }

        $options = $this->enrollmentOptions($request, $municipality, $record);
        $duplicate = $this->existingStudent($record);

        return response()->view('waitlist.enroll', [
            'municipality' => $municipality,
            'record' => $record,
            'options' => $options,
            'duplicate' => $duplicate,
            'stages' => WaitlistRequest::STAGES,
            'shifts' => self::SHIFTS,
            // Início sugerido: hoje, ou o primeiro dia do ano letivo de ingresso se ele ainda não começou.
            'today' => ($options !== [] && $options[0]['year']->start_date->isFuture() ? $options[0]['year']->start_date : today())->format('Y-m-d'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function enroll(Request $request, string $municipio, string $pedido, WaitlistAccess $access): RedirectResponse
    {
        [$municipality, $record, $canChange] = $this->authorizedRequest($request, $pedido, $access);
        abort_unless($canChange, 403);

        $data = $request->validate([
            'school_class_id' => ['required', 'uuid'],
            'started_at' => ['required', 'date_format:Y-m-d'],
            'relationship' => ['required', Rule::in(ImportedGuardianLinker::RELATIONSHIPS)],
        ], [
            'school_class_id.required' => 'Escolha a turma.',
            'started_at.required' => 'Informe a data de início da matrícula.',
        ]);

        $choice = collect($this->enrollmentOptions($request, $municipality, $record))
            ->flatMap(fn (array $option): array => array_map(fn (array $class): array => [...$class, 'school' => $option['school'], 'year' => $option['year']], $option['classes']))
            ->firstWhere('id', $data['school_class_id']);
        if ($choice === null) {
            throw ValidationException::withMessages(['school_class_id' => 'Escolha uma turma de uma das escolas de preferência que você pode gerir.']);
        }
        $year = $choice['year'];
        if ($data['started_at'] < $year->start_date->format('Y-m-d') || $data['started_at'] > $year->end_date->format('Y-m-d')) {
            throw ValidationException::withMessages(['started_at' => 'A data de início precisa estar dentro do ano letivo '.$year->year.'.']);
        }

        $result = DB::connection('tenant')->transaction(function () use ($record, $data, $choice, $year, $request): array {
            app(EnrollmentAdmission::class)->lockIdentityCreation();
            $locked = WaitlistRequest::query()->lockForUpdate()->findOrFail($record->id);
            if (! in_array($locked->status, self::OPEN_STATUSES, true) || $locked->enrollment_id !== null) {
                throw ValidationException::withMessages(['matricula' => 'Este pedido já foi encerrado ou matriculado. Nada foi gravado.']);
            }
            if ($this->existingStudent($locked) !== null) {
                throw ValidationException::withMessages(['matricula' => 'Já existe na rede um aluno com o mesmo nome e data de nascimento, ou com o mesmo CPF. Matricule pela ficha desse aluno e depois registre aqui a situação "Atendido". Nada foi gravado.']);
            }
            $class = SchoolClass::query()->whereKey($choice['id'])->whereIn('status', ['active', 'planned'])->lockForUpdate()->first();
            if ($class === null) {
                throw ValidationException::withMessages(['school_class_id' => 'A turma deixou de estar disponível. Escolha outra.']);
            }

            $student = Student::query()->create([
                'id' => (string) Str::uuid(),
                'full_name' => $locked->child_name,
                'birth_date' => $locked->birth_date->format('Y-m-d'),
                'cpf' => $locked->cpf,
                'address_street' => $locked->address_street,
                'address_number' => $locked->address_number,
                'address_complement' => $locked->address_complement,
                'address_district' => $locked->address_district,
                'address_city' => $locked->address_city,
                'address_state' => $locked->address_state,
                'postal_code' => $locked->postal_code,
            ]);
            $enrollment = app(EnrollmentAdmission::class)->create([
                'id' => (string) Str::uuid(),
                'student_id' => $student->id,
                'school_id' => $class->school_id,
                'school_year_id' => $year->id,
                'school_class_id' => $class->id,
                'status' => 'active',
                'started_at' => $data['started_at'],
            ]);
            (new ImportedGuardianLinker)->link($student, [
                'name' => $locked->guardian_name,
                'relationship' => $data['relationship'],
                'phone' => $locked->guardian_phone,
                'cpf' => null,
            ]);

            $before = $locked->status;
            $locked->forceFill(['status' => 'atendido', 'student_id' => $student->id, 'enrollment_id' => $enrollment->id])->save();
            DB::connection('tenant')->table('waitlist_status_changes')->insert([
                'id' => (string) Str::uuid(),
                'waitlist_request_id' => $locked->id,
                'previous_status' => $before,
                'new_status' => 'atendido',
                'reason' => 'Matriculado pela lista de espera na turma '.$class->name.' de '.$choice['school']->name.'.',
                'changed_by' => $request->user()->id,
                'changed_at' => now(),
            ]);
            app(AuditTrail::class)->record('tenant', 'waitlist.enrolled', WaitlistRequest::class, $locked->id,
                ['status' => $before],
                ['status' => 'atendido', 'student_id' => $student->id, 'enrollment_id' => $enrollment->id, 'school_id' => $class->school_id, 'school_class_id' => $class->id]);

            return [$student, $class];
        });

        [$student, $class] = $result;

        return redirect()->route('school.students.show', ['municipio' => $municipality->slug, 'escola' => $class->school_id, 'aluno' => $student->id])
            ->with('status', 'Matrícula feita pela lista de espera (protocolo '.$record->protocol.'). Confira a ficha e complete os dados do Censo.');
    }

    /**
     * Escolas de preferência que a pessoa pode gerir, com as turmas do ano de
     * ingresso. A turma da mesma etapa vem marcada como sugestão.
     *
     * @return list<array{school: School, year: SchoolYear, classes: list<array{id: string, label: string, suggested: bool}>}>
     */
    private function enrollmentOptions(Request $request, mixed $municipality, WaitlistRequest $record): array
    {
        $year = SchoolYear::query()->where('year', $record->intake_year)->whereIn('status', ['active', 'planned'])->first();
        if ($year === null) {
            return [];
        }

        $stageWords = array_filter(preg_split('/\s+/u', mb_strtolower(WaitlistRequest::STAGES[$record->stage] ?? '')) ?: []);
        $options = [];
        foreach ($record->preferences()->with('school')->orderBy('preference_order')->get() as $preference) {
            $school = $preference->school;
            if ($school === null || $school->status !== 'active' || ! Gate::allows('manageStudents', [$school, $municipality])) {
                continue;
            }
            $classes = SchoolClass::query()->where('school_id', $school->id)->where('school_year_id', $year->id)
                ->whereIn('status', ['active', 'planned'])->orderBy('name')->get();
            if ($classes->isEmpty()) {
                continue;
            }
            $options[] = [
                'school' => $school,
                'year' => $year,
                'classes' => $classes->map(function (SchoolClass $class) use ($stageWords): array {
                    $text = mb_strtolower($class->stage.' '.$class->name);
                    $suggested = $stageWords !== [] && collect($stageWords)->every(fn (string $word): bool => str_contains($text, $word));

                    return [
                        'id' => $class->id,
                        'label' => $class->name.' - '.$class->stage.' - '.$class->shift,
                        'suggested' => $suggested,
                    ];
                })->sortByDesc('suggested')->values()->all(),
            ];
        }

        return $options;
    }

    private function existingStudent(WaitlistRequest $record): ?Student
    {
        return Student::query()
            ->where(function ($query) use ($record): void {
                $query->where(fn ($q) => $q->whereRaw('public.f_unaccent(lower(full_name)) = public.f_unaccent(lower(?))', [$record->child_name])
                    ->whereDate('birth_date', $record->birth_date->format('Y-m-d')));
                if ($record->cpf !== null) {
                    $query->orWhere('cpf', $record->cpf);
                }
            })->first();
    }

    public function postalLookup(
        Request $request,
        string $municipio,
        string $cep,
        WaitlistAccess $access,
        PostalCodeLookupService $lookup,
    ): JsonResponse {
        $municipality = $request->attributes->get('astuti.municipality');
        abort_unless($access->canCreate($request->user(), $municipality), 403);

        if (preg_match('/\A(?:\d{8}|\d{5}-\d{3})\z/', $cep) !== 1) {
            return response()->json(['message' => 'Informe um CEP com oito números.'], 422);
        }

        [$data, $status] = $lookup->lookup(str_replace('-', '', $cep));

        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }

    /** @return array{0: mixed, 1: WaitlistRequest, 2: bool} */
    private function authorizedRequest(Request $request, string $id, WaitlistAccess $access): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        abort_unless($access->canView($request->user(), $municipality), 403);

        $visible = $access->visibleSchoolIds($request->user(), $municipality);
        $record = WaitlistRequest::query()->whereHas('preferences', fn ($query) => $query->whereIn('school_id', $visible))
            ->findOrFail($id);

        $writable = $access->writableSchoolIds($request->user(), $municipality);
        $canChange = $record->preferences()->whereIn('school_id', $writable)->exists();

        return [$municipality, $record, $canChange];
    }

    private function cleanName(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        return preg_replace('/\s+/u', ' ', trim($value));
    }

    private function formatCep(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $digits = preg_replace('/\D/', '', $value);

        return is_string($digits) && strlen($digits) === 8
            ? substr($digits, 0, 5).'-'.substr($digits, 5)
            : $value;
    }

    private function hasOpenDuplicate(array $data): bool
    {
        return WaitlistRequest::query()->whereIn('status', self::OPEN_STATUSES)
            ->where(function ($q) use ($data): void {
                $q->where(function ($q) use ($data): void {
                    $q->whereRaw('lower(child_name) = ?', [mb_strtolower($data['child_name'])])
                        ->whereDate('birth_date', $data['birth_date']);
                });
                if (! empty($data['cpf'])) {
                    $q->orWhere('cpf', $data['cpf']);
                }
            })->exists();
    }
}
