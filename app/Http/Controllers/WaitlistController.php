<?php

namespace App\Http\Controllers;

use App\Address\BrazilianStates;
use App\Audit\AuditTrail;
use App\Auth\WaitlistAccess;
use App\Documents\VerificationCode;
use App\Import\Students\ImportedGuardianLinker;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\InstitutionProfile;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\WaitlistRequest;
use App\PrimeiraInfancia\Access as PrimeiraInfanciaAccess;
use App\PrimeiraInfancia\Followup;
use App\PrimeiraInfancia\Identity;
use App\PrimeiraInfancia\Records;
use App\Services\PostalCodeLookupService;
use App\Students\DuplicateStudents;
use App\Validation\Cpf;
use App\Validation\SedRa;
use App\Waitlist\StageCalculator;
use App\Waitlist\WaitlistAdmission;
use App\Waitlist\WaitlistPublication;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use JsonException;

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
            // Só critérios não sigilosos podem virar filtro: filtrar por um sigiloso revelaria quem o tem.
            'criterio' => ['nullable', Rule::in(array_keys(array_filter(WaitlistRequest::criteria(), fn (array $c): bool => ! $c['sigiloso'])))],
            'espera' => ['nullable', Rule::in(['30', '60', '90', '180'])],
        ]);

        $year = (int) ($filters['ano'] ?? $calculator->cutoff()->year);
        $status = $filters['situacao'] ?? 'abertos';
        $search = trim((string) ($filters['busca'] ?? ''));

        $ranked = $this->rankedQuery($visible);

        $items = DB::connection('tenant')->query()->fromSub($ranked, 'fila')
            ->where('fila.intake_year', $year)
            ->when(isset($filters['escola']), fn ($q) => $q->where('fila.school_id', $filters['escola']))
            ->when(isset($filters['etapa']), fn ($q) => $q->where('fila.stage', $filters['etapa']))
            ->when($status === 'abertos', fn ($q) => $q->whereIn('fila.status', self::OPEN_STATUSES))
            ->when($status !== 'abertos' && $status !== 'todos', fn ($q) => $q->where('fila.status', $status))
            ->when(isset($filters['criterio']), fn ($q) => $q->whereRaw(
                'jsonb_exists((SELECT r.priority_criteria FROM waitlist_requests r WHERE r.id = fila.id), ?)', [$filters['criterio']]))
            ->when(isset($filters['espera']), fn ($q) => $q->where('fila.requested_at', '<=', now()->subDays((int) $filters['espera'])))
            ->when($search !== '', function ($q) use ($search): void {
                $pattern = '%'.addcslashes($search, '\\%_').'%';
                $q->where(function ($q) use ($pattern): void {
                    // Sem diferença de acento nem de cedilha: "Joao" acha "João".
                    $q->whereRaw('public.f_unaccent(lower(fila.child_name)) LIKE public.f_unaccent(lower(?))', [$pattern])
                        ->orWhereRaw('public.f_unaccent(lower(fila.guardian_name)) LIKE public.f_unaccent(lower(?))', [$pattern])
                        ->orWhere('fila.protocol', 'ilike', $pattern);
                });
            })
            ->orderBy('fila.school_name')->orderBy('fila.stage')
            ->orderByRaw('fila.queue_position ASC NULLS LAST')
            ->orderBy('fila.requested_at')->paginate($request->boolean('imprimir') ? 1000 : 50)->withQueryString();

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
            'criteriaFilter' => array_filter(WaitlistRequest::criteria(), fn (array $c): bool => ! $c['sigiloso']),
            // Pré-escola é obrigatória (LDB, arts. 4º, I, e 6º): pedido de 4 e 5 anos esperando vaga é alerta.
            'preschoolWaiting' => DB::connection('tenant')->query()->fromSub($this->rankedQuery($visible), 'fila')
                ->where('fila.intake_year', $year)->where('fila.status', 'aguardando')
                ->whereIn('fila.stage', WaitlistRequest::PRESCHOOL_STAGES)->distinct()->count('fila.id'),
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * Lista para publicação (LDB, art. 5º, § 1º, IV; Lei 14.851/2024, art. 3º, § 2º): por escola e
     * etapa, só com posição, protocolo, nome do responsável legal e data do pedido (LGPD). Nenhum
     * critério de prioridade por pessoa; a legenda mostra os critérios e a base legal.
     */
    public function publication(Request $request, string $municipio, WaitlistAccess $access, StageCalculator $calculator): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        abort_unless($access->canView($request->user(), $municipality), 403);
        $visible = $access->visibleSchoolIds($request->user(), $municipality);
        $filters = $request->validate([
            'escola' => ['nullable', 'uuid', Rule::in($visible)],
            'etapa' => ['nullable', Rule::in(array_keys(WaitlistRequest::STAGES))],
            'ano' => ['nullable', 'integer', 'between:2020,2100'],
        ]);
        $year = (int) ($filters['ano'] ?? $calculator->cutoff()->year);

        $publication = app(WaitlistPublication::class)->forYear($visible, $year, $filters['escola'] ?? null, $filters['etapa'] ?? null);

        app(AuditTrail::class)->record('tenant', 'waitlist.publication.viewed');

        return response()->view('waitlist.publication', [
            'municipality' => $municipality,
            'groups' => $publication['groups'],
            'vacancies' => $publication['vacancies'],
            'shifts' => WaitlistPublication::SHIFTS,
            'showGuardian' => InstitutionProfile::current()->waitlist_public_guardian !== false,
            'year' => $year,
            'stages' => WaitlistRequest::STAGES,
            'criteria' => WaitlistRequest::criteria(),
            'bases' => (array) config('lista-espera.base_geral', []),
            'schoolName' => isset($filters['escola']) ? School::query()->whereKey($filters['escola'])->value('name') : null,
            'stageName' => isset($filters['etapa']) ? WaitlistRequest::STAGES[$filters['etapa']] : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    /** Liga ou desliga a lista na internet e escolhe se ela mostra o nome do responsável legal. */
    public function publicationSettings(Request $request, string $municipio): RedirectResponse
    {
        $municipality = $request->attributes->get('astuti.municipality');
        Gate::authorize('viewNetworkPanel', [School::class, $municipality]);
        $data = $request->validate([
            'publicar' => ['required', 'in:0,1'],
            'responsavel' => ['required', 'in:0,1'],
        ]);
        DB::connection('tenant')->transaction(function () use ($request, $data): void {
            $profile = InstitutionProfile::query()->lockForUpdate()->find(1)
                ?? new InstitutionProfile(['id' => 1, 'department_name' => 'Secretaria Municipal de Educação']);
            $before = ['waitlist_public' => (bool) $profile->waitlist_public, 'waitlist_public_guardian' => $profile->waitlist_public_guardian !== false];
            $after = ['waitlist_public' => $data['publicar'] === '1', 'waitlist_public_guardian' => $data['responsavel'] === '1'];
            if ($before === $after && $profile->exists) {
                return;
            }
            $profile->fill([...$after, 'updated_by' => $request->user()->id])->save();
            app(AuditTrail::class)->record('tenant', 'waitlist.publication.settings', InstitutionProfile::class, '1', $before, $after);
        });
        app()->forgetInstance(InstitutionProfile::CACHE);

        return redirect()->route('waitlist.index', ['municipio' => $municipality->slug])
            ->with('status', $data['publicar'] === '1'
                ? 'Lista de espera publicada na internet. O endereço está logo abaixo, para colocar no site da Prefeitura.'
                : 'Lista de espera fora da internet.');
    }

    public function create(Request $request, string $municipio, WaitlistAccess $access, StageCalculator $calculator): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        abort_unless($access->canCreate($request->user(), $municipality), 403);

        $pi = $this->primeiraInfancia($request, $municipality);
        $prefill = [];
        if ($pi !== null) {
            $identity = app(Records::class)->identity($pi);
            $prefill = [
                'child_name' => $identity['nome_crianca'], 'birth_date' => $identity['data_nascimento'],
                'guardian_name' => $identity['responsavel'], 'guardian_phone' => $identity['telefone'],
                'address_street' => $identity['endereco'], 'address_district' => $identity['bairro'],
            ];
            Records::audit('waitlist.form.viewed', $pi->id);
        }
        $eligible = $access->offeringSchoolIds();
        $schools = School::query()->whereIn('id', $eligible)->where('status', 'active')->orderBy('name')->get(['id', 'name']);

        return response()->view('waitlist.create', [
            'municipality' => $municipality,
            'schools' => $schools,
            'firstChoiceIds' => $access->writableSchoolIds($request->user(), $municipality),
            'cutoff' => $calculator->cutoff(),
            'priorities' => WaitlistRequest::priorities(),
            'shifts' => self::SHIFTS,
            'states' => BrazilianStates::NAMES,
            'pi' => $pi, 'prefill' => $prefill,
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

        $pi = $this->primeiraInfancia($request, $municipality);
        if ($pi !== null) {
            try {
                return $this->registerRequest($request, $municipality, $access, $calculator, $pi);
            } catch (ValidationException $exception) {
                return redirect()->route('primeira-infancia.queue.create', ['municipio' => $municipio, 'ficha' => $pi->id], 303)
                    ->withErrors($exception->errors());
            } catch (\InvalidArgumentException $exception) {
                return redirect()->route('primeira-infancia.show', ['municipio' => $municipio, 'ficha' => $pi->id], 303)
                    ->with('pi_error', $exception->getMessage());
            }
        }

        return $this->registerRequest($request, $municipality, $access, $calculator, null);
    }

    private function primeiraInfancia(Request $request, mixed $municipality): ?object
    {
        if (! $request->routeIs('primeira-infancia.queue.*')) {
            return null;
        }
        abort_unless(app(PrimeiraInfanciaAccess::class)->role($request->user(), $municipality) === 'education', 403);
        $id = $request->route('ficha');
        $referral = app(Records::class)->referral($id);
        abort_if($referral === null, 404);
        abort_unless(app(Followup::class)->queueEligible($id), 409, 'Confirme a ausência de matrícula e verifique se já existe pedido vinculado.');

        return $referral;
    }

    private function registerRequest(Request $request, mixed $municipality, WaitlistAccess $access, StageCalculator $calculator, ?object $pi): RedirectResponse
    {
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

        if ($pi !== null) {
            $identity = app(Records::class)->identity($pi);
            if (! $request->boolean('confirm_pi') || Identity::name($data['child_name']) !== Identity::name($identity['nome_crianca'])
                || $data['birth_date'] !== $identity['data_nascimento']) {
                throw ValidationException::withMessages(['child_name' => 'Confirme a identidade da criança da ficha. Nome e nascimento devem corresponder ao encaminhamento.']);
            }
        }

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
        if (array_diff(array_keys($flags), array_keys(WaitlistRequest::priorities())) !== []
            || array_diff(array_keys($reasons), array_keys(WaitlistRequest::priorities())) !== []) {
            throw ValidationException::withMessages(['priority_flags' => 'Selecione somente critérios de prioridade disponíveis.']);
        }

        $criteria = [];
        foreach (WaitlistRequest::priorities() as $code => $label) {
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

        if ($pi !== null && $this->hasOpenDuplicate($data)) {
            throw ValidationException::withMessages(['child_name' => 'Já existe pedido aberto. Volte à ficha, atualize o cruzamento e confira o pedido existente.']);
        }
        if (! $request->boolean('confirm_duplicate') && $this->hasOpenDuplicate($data)) {
            return back()->withInput()->with('waitlist_duplicate_warning', true)->withErrors([
                'child_name' => 'Existe um pedido aberto com estes dados. Confira antes de registrar. Se for outro pedido legítimo, marque a confirmação e envie novamente.',
            ]);
        }

        $cutoff = $calculator->cutoff();
        $record = DB::connection('tenant')->transaction(function () use ($request, $data, $stage, $cutoff, $criteria, $schools, $pi): WaitlistRequest {
            if ($pi !== null) {
                Records::lock();
                if (! app(Followup::class)->queueEligible($pi->id) || $this->hasOpenDuplicate($data)) {
                    throw new \InvalidArgumentException('A ficha mudou ou já existe pedido. Confira novamente.');
                }
            }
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

            if ($pi !== null) {
                app(Followup::class)->linkQueue($pi->id, $record->id, $request->user()->id);
            }

            return $record;
        });

        if ($pi !== null) {
            return redirect()->route('primeira-infancia.show', ['municipio' => $municipality->slug, 'ficha' => $pi->id], 303)
                ->with('status', 'Solicitação de vaga registrada e vinculada. Nenhuma matrícula foi criada.');
        }

        return redirect()->route('waitlist.show', ['municipio' => $municipality->slug, 'pedido' => $record->id])
            ->with('status', 'Pedido de vaga registrado. Informe à família o protocolo '.$record->protocol.'.');
    }

    public function show(Request $request, string $municipio, string $pedido, WaitlistAccess $access): Response
    {
        [$municipality, $record, $canChange] = $this->authorizedRequest($request, $pedido, $access);
        $record->load(['preferences.school']);
        $visible = $access->visibleSchoolIds($request->user(), $municipality);
        $positions = [];
        if (in_array($record->status, self::OPEN_STATUSES, true)) {
            foreach ($record->preferences->whereIn('school_id', $visible) as $preference) {
                $ranked = DB::connection('tenant')->table('waitlist_requests as p')
                    ->join('waitlist_preferences as pref', 'pref.waitlist_request_id', '=', 'p.id')
                    ->where('pref.school_id', $preference->school_id)->whereNull('p.deleted_at')
                    ->where('p.intake_year', $record->intake_year)->where('p.stage', $record->stage)
                    ->whereIn('p.status', self::OPEN_STATUSES)->select('p.id')
                    ->selectRaw('ROW_NUMBER() OVER (ORDER BY p.priority_count DESC, p.requested_at, p.id) AS position');
                $positions[$preference->school_id] = DB::connection('tenant')->query()->fromSub($ranked, 'fila')->where('id', $record->id)->value('position');
            }
        }
        $history = DB::connection('tenant')->table('waitlist_status_changes')
            ->where('waitlist_request_id', $record->id)->orderByDesc('changed_at')->get();

        app(AuditTrail::class)->record('tenant', 'waitlist.viewed', WaitlistRequest::class, $record->id);

        return response()->view('waitlist.show', [
            'municipality' => $municipality,
            'record' => $record,
            'history' => $history,
            'positions' => $positions,
            'canChange' => $canChange,
            'statuses' => WaitlistRequest::STATUSES,
            'stages' => WaitlistRequest::STAGES,
            'priorities' => WaitlistRequest::priorities(),
            'callChannels' => WaitlistRequest::CALL_CHANNELS,
            'withdrawalReasons' => WaitlistRequest::WITHDRAWAL_REASONS,
            'callSchools' => $record->preferences->whereIn('school_id', $access->writableSchoolIds($request->user(), $municipality))->values(),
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

        $writable = $access->writableSchoolIds($request->user(), $municipality);
        $preferidas = $record->preferences()->whereIn('school_id', $writable)->pluck('school_id')->all();
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(WaitlistRequest::STATUSES))],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            // Convocação: escola entre as preferências do pedido, prazo e meio de contato.
            'escola_convocada' => ['exclude_unless:status,convocado', 'required', 'uuid', Rule::in($preferidas)],
            'prazo' => ['exclude_unless:status,convocado', 'required', 'date_format:Y-m-d', 'after_or_equal:today', 'before_or_equal:'.today()->addDays(30)->toDateString()],
            'canal' => ['exclude_unless:status,convocado', 'required', Rule::in(array_keys(WaitlistRequest::CALL_CHANNELS))],
            'motivo_codigo' => ['exclude_unless:status,desistiu', 'required', Rule::in(array_keys(WaitlistRequest::WITHDRAWAL_REASONS))],
        ], [
            'escola_convocada.required' => 'Escolha a escola em que a vaga foi oferecida.',
            'escola_convocada.in' => 'A escola da convocação precisa ser uma das escolas do pedido, no escopo da sua conta.',
            'prazo.required' => 'Informe até quando a família pode comparecer.',
            'prazo.after_or_equal' => 'O prazo não pode ser uma data passada.',
            'prazo.before_or_equal' => 'O prazo pode ser de até 30 dias.',
            'canal.required' => 'Informe como a família foi avisada.',
            'motivo_codigo.required' => 'Escolha o motivo da desistência.',
        ]);

        DB::connection('tenant')->transaction(function () use ($record, $data, $request): void {
            $locked = WaitlistRequest::query()->lockForUpdate()->findOrFail($record->id);
            $before = $locked->status;
            if ($locked->enrollment_id !== null || $data['status'] === 'atendido') {
                throw ValidationException::withMessages(['status' => 'Atendimento exige matrícula vinculada; o pedido já atendido não pode ser reaberto.']);
            }
            if ($before === $data['status']) {
                throw ValidationException::withMessages(['status' => 'Escolha uma situação diferente da atual.']);
            }

            $locked->status = $data['status'];
            if ($data['status'] === 'convocado') {
                $locked->forceFill([
                    'called_school_id' => $data['escola_convocada'], 'called_at' => now(),
                    'call_deadline' => $data['prazo'], 'call_channel' => $data['canal'],
                ]);
            } elseif ($data['status'] === 'aguardando') {
                // Volta à fila: a convocação anterior fica só no histórico.
                $locked->forceFill(['called_school_id' => null, 'called_at' => null, 'call_deadline' => null, 'call_channel' => null]);
            }
            $locked->save();

            DB::connection('tenant')->table('waitlist_status_changes')->insert([
                'id' => (string) Str::uuid(),
                'waitlist_request_id' => $locked->id,
                'previous_status' => $before,
                'new_status' => $locked->status,
                'reason' => trim($data['reason']),
                'reason_code' => $data['status'] === 'convocado'
                    ? 'convocacao:'.$data['canal'].':'.$data['prazo']
                    : ($data['motivo_codigo'] ?? null),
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

    public function enrollForm(Request $request, string $municipio, string $pedido, WaitlistAccess $access): Response|RedirectResponse
    {
        [$municipality, $record, $canChange] = $this->authorizedRequest($request, $pedido, $access);
        abort_unless($canChange, 403);
        if (! in_array($record->status, self::OPEN_STATUSES, true) || $record->enrollment_id !== null) {
            return redirect()->route('waitlist.show', ['municipio' => $municipality->slug, 'pedido' => $record->id])
                ->withErrors(['matricula' => 'Só pedidos aguardando ou convocados podem ser matriculados.']);
        }

        $admission = app(WaitlistAdmission::class);
        $options = $this->enrollmentOptions($request, $municipality, $record);
        $duplicate = $admission->candidates($record)->withTrashed()->exists()
            || DuplicateStudents::exists($record->child_name, $record->birth_date->toDateString());
        $results = [];
        $message = null;
        if ($request->isMethod('POST')) {
            // Mesmo contrato de identidade mínima do ingresso #379. A consulta
            // é POST, sem valores de documentos na URL, resposta ou old input.
            $validator = Validator::make($request->only(['name', 'birth_date', 'ra', 'cpf']), [
                'name' => ['nullable', 'string', 'max:120'],
                'birth_date' => ['nullable', 'date_format:Y-m-d'],
                'ra' => ['nullable', 'string', 'max:32', new SedRa],
                'cpf' => ['nullable', 'string', 'max:20', new Cpf],
            ]);
            if ($validator->fails()) {
                $message = 'Confira os dados de identificação informados.';
            } else {
                $data = $validator->validated();
                $name = trim($data['name'] ?? '');
                $birth = $data['birth_date'] ?? null;
                $ra = $data['ra'] ?? null;
                $cpf = Cpf::normalize($data['cpf'] ?? null);
                if ($ra === null && $cpf === null && (mb_strlen($name) < 3 || $birth === null)) {
                    $message = 'Informe nome completo e nascimento, ou RA ou CPF completo.';
                } else {
                    $query = $admission->selectable($record)->select(['id', 'full_name', 'birth_date']);
                    if ($ra !== null) {
                        $query->whereRaw("replace(upper(ra), '-', '') = replace(upper(?), '-', '')", [strtoupper(preg_replace('/\s+/', '', $ra) ?? '')]);
                    }
                    if ($cpf !== null) {
                        $query->where('cpf', $cpf);
                    }
                    if ($name !== '') {
                        $query->whereRaw(DuplicateStudents::NAME_KEY." = regexp_replace(public.f_unaccent(lower(btrim(?))), '\\s+', ' ', 'g')", [$name]);
                    }
                    if ($birth !== null) {
                        $query->whereDate('birth_date', $birth);
                    }
                    $people = $query->orderBy('full_name')->orderBy('id')->limit(26)->get();
                    app(AuditTrail::class)->record('tenant', 'waitlist.identity_search.viewed', WaitlistRequest::class, $record->id);
                    if ($people->count() > 25) {
                        $message = 'Há muitos resultados. Refine a identificação pelo RA ou CPF.';
                    } elseif ($people->isEmpty()) {
                        $message = 'Nenhum cadastro compatível com o pedido e a identificação informada.';
                    } else {
                        $current = DB::connection('tenant')->table('student_enrollments as e')->join('schools as s', 's.id', '=', 'e.school_id')
                            ->whereIn('e.student_id', $people->pluck('id'))->where('e.status', 'active')->whereNull('e.deleted_at')->whereNull('s.deleted_at')
                            ->select(['e.student_id', 's.name'])->distinct()->orderBy('s.name')->get()->groupBy('student_id');
                        $results = $people->map(fn (Student $person): array => [
                            'name' => $person->full_name, 'birth' => $person->birth_date?->format('d/m/Y'),
                            'schools' => $current->get($person->id, collect())->pluck('name')->all(),
                            'confirmation' => $this->confirmation($request, $municipality, $record, $person->id),
                        ])->all();
                    }
                }
            }
        }

        return response()->view('waitlist.enroll', [
            'municipality' => $municipality, 'record' => $record, 'options' => $options,
            'duplicate' => $duplicate, 'results' => $results, 'searchMessage' => $message,
            'confirmation' => $this->confirmation($request, $municipality, $record, null),
            'stages' => WaitlistRequest::STAGES, 'shifts' => self::SHIFTS,
            'today' => ($options !== [] && $options[0]['year']->start_date->isFuture() ? $options[0]['year']->start_date : today())->format('Y-m-d'),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function confirmation(Request $request, mixed $municipality, WaitlistRequest $record, ?string $student): string
    {
        return Crypt::encryptString(json_encode([
            'request' => $record->id, 'municipality' => $municipality->id, 'user' => $request->user()->id,
            'student' => $student, 'operation' => (string) Str::uuid(), 'expires' => now()->addMinutes(15)->timestamp,
        ], JSON_THROW_ON_ERROR));
    }

    public function enroll(Request $request, string $municipio, string $pedido, WaitlistAccess $access): RedirectResponse
    {
        [$municipality, $record, $canChange] = $this->authorizedRequest($request, $pedido, $access);
        abort_unless($canChange, 403);
        $back = redirect()->route('waitlist.enroll.form', ['municipio' => $municipio, 'pedido' => $pedido]);

        try {
            $data = Validator::make($request->only(['school_class_id', 'started_at', 'relationship', 'confirmation']), [
                'school_class_id' => ['required', 'uuid'],
                'started_at' => ['required', 'date_format:Y-m-d'],
                'relationship' => ['required', Rule::in(ImportedGuardianLinker::RELATIONSHIPS)],
                'confirmation' => ['nullable', 'string', 'max:4096'],
            ])->validate();
            $studentId = null;
            $operation = null;
            if (isset($data['confirmation'])) {
                $selection = json_decode(Crypt::decryptString($data['confirmation']), true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($selection) || ($selection['request'] ?? null) !== $record->id
                    || ($selection['municipality'] ?? null) !== $municipality->id || ($selection['user'] ?? null) !== $request->user()->id
                    || ! Str::isUuid($selection['operation'] ?? '')
                    || (($selection['expires'] ?? 0) < now()->timestamp && $record->enrollment_id !== $selection['operation'])
                    || ! array_key_exists('student', $selection) || ($selection['student'] !== null && ! Str::isUuid($selection['student']))) {
                    throw ValidationException::withMessages(['matricula' => 'Seleção inválida ou vencida. Consulte novamente o pedido.']);
                }
                $studentId = $selection['student'];
                $operation = $selection['operation'];
            }
            $result = app(WaitlistAdmission::class)->attend($record->id, $data['school_class_id'], $data['started_at'], $data['relationship'],
                $studentId, $operation, $request->user()->id,
                fn (School $school): bool => Gate::allows('manageStudents', [$school, $municipality])
                    && in_array($school->id, $access->writableSchoolIds($request->user(), $municipality), true));
        } catch (DecryptException|JsonException) {
            return $back->withErrors(['matricula' => 'Seleção inválida ou vencida. Consulte novamente o pedido.']);
        } catch (ValidationException $exception) {
            return $back->withErrors($exception->errors());
        }

        return redirect()->route('school.students.show', ['municipio' => $municipality->slug, 'escola' => $result['school_id'], 'aluno' => $result['student_id']])
            ->with('status', 'Matrícula feita pela lista de espera (protocolo '.$record->protocol.'). Confira a ficha e complete os dados do Censo. '.WaitlistAdmission::capacityMessage($result))
            ->with('waitlist_receipt', ['enrollment_id' => $result['enrollment_id'], 'occupied' => $result['occupied'], 'capacity' => $result['capacity']]);
    }

    /**
     * Escolas de preferência que a pessoa pode gerir, com as turmas do ano de
     * ingresso. A turma da mesma etapa vem marcada como sugestão.
     *
     * @return list<array{school: School, year: SchoolYear, classes: list<array{id: string, label: string, suggested: bool, capacity: string}>}>
     */
    private function enrollmentOptions(Request $request, mixed $municipality, WaitlistRequest $record): array
    {
        $year = SchoolYear::query()->where('year', $record->intake_year)->whereIn('status', ['active', 'planned'])->first();
        if ($year === null) {
            return [];
        }

        $stageWords = array_filter(preg_split('/\s+/u', mb_strtolower(WaitlistRequest::STAGES[$record->stage] ?? '')) ?: []);
        $options = [];
        $writable = app(WaitlistAccess::class)->writableSchoolIds($request->user(), $municipality);
        foreach ($record->preferences()->with('school')->orderBy('preference_order')->get() as $preference) {
            $school = $preference->school;
            if ($school === null || $school->status !== 'active' || ! in_array($school->id, $writable, true) || ! Gate::allows('manageStudents', [$school, $municipality])) {
                continue;
            }
            $classes = SchoolClass::query()->where('school_id', $school->id)->where('school_year_id', $year->id)
                ->whereIn('status', ['active', 'planned'])->whereNotIn('id', ClassYearClosure::query()->whereNotNull('closed_at')->select('school_class_id'))->orderBy('name')->get();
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
                        'capacity' => WaitlistAdmission::capacityMessage(app(WaitlistAdmission::class)->capacity($class)),
                    ];
                })->sortByDesc('suggested')->values()->all(),
            ];
        }

        return $options;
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

    /**
     * Fila ranqueada por escola, ano e etapa. A posição é calculada ANTES dos filtros e da busca.
     * Pedidos encerrados ficam em partição separada e jamais alteram a posição dos abertos.
     * Uma inscrição aparece uma vez em cada escola de preferência.
     *
     * @param  list<string>  $visible
     */
    private function rankedQuery(array $visible): Builder
    {
        return WaitlistPublication::rankedQuery($visible);
    }
}
