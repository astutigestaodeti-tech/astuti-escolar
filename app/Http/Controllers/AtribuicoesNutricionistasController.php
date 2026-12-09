<?php

namespace App\Http\Controllers;

use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class AtribuicoesNutricionistasController extends Controller
{
    private const TYPES = [1 => 'Responsável técnica (RT)', 2 => 'Quadro técnico (QT)', 3 => 'QT exclusivo da Educação Infantil'];

    private const REASONS = [
        'tipo_atribuicao_invalido' => 'Escolha um tipo de atribuição válido.',
        'regiao_crn_invalida' => 'Informe uma região válida do CRN.',
        'numero_crn_invalido' => 'Confira o número do CRN.',
        'documento_profissional_invalido' => 'Confira o número da ART ou DQT.',
        'referencia_designacao_invalida' => 'Confira a referência do ato de designação.',
        'rt_exige_vinculo_direto' => 'A RT precisa ter vínculo direto com a Entidade Executora como pessoa física.',
        'documento_vencido_no_inicio' => 'O documento deve estar válido no início da atribuição.',
        'rt_nao_admite_escolas' => 'A RT atua na rede. Não selecione escolas para essa atribuição.',
        'escolas_duplicadas' => 'Selecione cada escola apenas uma vez.',
        'rt_aberta_exige_encerramento' => 'Encerre a atribuição atual da RT antes de realizar uma nova designação.',
        'atribuicao_aberta_exige_encerramento' => 'Encerre a atribuição em aberto antes de realizar uma nova designação.',
        'inicio_retroativo_nao_permitido' => 'O início de uma nova atribuição não pode ser retroativo.',
        'conflito_vigencia_atribuicao' => 'A vigência informada conflita com outra atribuição.',
        'atribuicao_ja_encerrada' => 'Esta atribuição já tem encerramento registrado.',
        'fim_fora_da_vigencia' => 'O fim da vigência não pode ser anterior ao início.',
        'data_invalida' => 'Confira a data informada.',
    ];

    public function index(Request $request, string $municipio): Response|RedirectResponse
    {
        $municipality = $this->authorize($request);
        $filter = $this->filters($request);
        if (null !== ($challenge = $this->challenge($request))) {
            return $challenge;
        }

        $db = DB::connection('tenant');
        $today = today()->toDateString();
        $query = $db->table(AtribuicaoNutricionistaService::TABLE);
        if (isset($filter['tipo'])) {
            $query->where('assignment_type', (int) $filter['tipo']);
        }
        if ('encerrada' === ($filter['estado'] ?? null)) {
            $query->where(fn ($q) => $q->where('valid_until', '<=', $today)->orWhereColumn('valid_until', '<=', 'valid_from'));
        } elseif ('futura' === ($filter['estado'] ?? null)) {
            $query->where('valid_from', '>', $today)
                ->where(fn ($q) => $q->whereNull('valid_until')->orWhereColumn('valid_until', '>', 'valid_from'));
        } elseif ('vigente' === ($filter['estado'] ?? null)) {
            $query->where('valid_from', '<=', $today)
                ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', $today));
        }
        // Não selecionar documentos profissionais, nem mesmo para mascarar na view.
        $assignments = $query->orderByDesc('valid_from')->orderBy('id')->paginate(
            20, ['id', 'assignment_type', 'crn_region', 'valid_from', 'valid_until'], 'page', (int) ($filter['page'] ?? 1),
        )->appends(array_diff_key($filter, ['page' => true]));
        $scopes = $db->table(AtribuicaoNutricionistaService::SCHOOLS.' as scope')
            ->join('schools as school', 'school.id', '=', 'scope.school_id')
            ->whereIn('scope.assignment_id', $assignments->getCollection()->pluck('id'))
            ->orderBy('school.name')->orderBy('school.id')->get(['scope.assignment_id', 'school.name'])->groupBy('assignment_id');
        $schools = School::query()->where('status', 'active')->orderBy('name')->orderBy('id')->get(['id', 'name']);
        $professionals = DB::connection('platform')->table('users as u')
            ->join('memberships as m', 'm.user_id', '=', 'u.id')
            ->where('m.municipality_id', $municipality->id)->where('m.role', Membership::PNAE_NUTRITIONIST)
            ->where('m.status', 'active')->where('u.status', 'active')
            ->distinct()->orderBy('u.name')->orderBy('u.id')->get(['u.id', 'u.name']);
        $this->authorize($request);
        if (null !== ($challenge = $this->challenge($request))) {
            return $challenge;
        }

        return response()->view('alimentacao.atribuicoes-nutricionistas', [
            'municipality' => $municipality, 'assignments' => $assignments, 'scopes' => $scopes,
            'schools' => $schools, 'professionals' => $professionals, 'types' => self::TYPES,
            'filter' => $filter, 'today' => $today,
        ]);
    }

    public function store(Request $request, string $municipio, AtribuicaoNutricionistaService $service): RedirectResponse
    {
        $this->authorize($request);
        abort_unless([] === $request->query(), 422);
        if (null !== ($challenge = $this->challenge($request))) {
            return $challenge;
        }
        // Não usar Request::validate(), withInput() ou back(): os documentos
        // não podem entrar na sessão, nem quando a validação falhar.
        $validator = Validator::make($request->only([
            'profissional', 'tipo', 'regiao', 'crn', 'documento', 'validade', 'referencia', 'vinculo_direto', 'inicio', 'escolas',
        ]), [
            'profissional' => ['required', 'uuid'],
            'tipo' => ['required', 'integer', 'in:1,2,3'],
            'regiao' => ['required', 'integer', 'between:1,20'],
            'crn' => ['required', 'string', 'max:24'],
            'documento' => ['required', 'string', 'max:40'],
            'validade' => ['required', 'date_format:Y-m-d'],
            'referencia' => ['required', 'string', 'min:3', 'max:120'],
            'vinculo_direto' => ['required', 'boolean'],
            'inicio' => ['required', 'date_format:Y-m-d'],
            'escolas' => ['sometimes', 'array', 'list'],
            'escolas.*' => ['required', 'uuid', 'distinct'],
        ]);
        if ($validator->fails()) {
            return $this->refused($municipio, 'Confira os campos da designação e informe novamente os documentos profissionais.');
        }
        $data = $validator->validated();
        try {
            $service->designar($request, $data['profissional'], (int) $data['tipo'], (int) $data['regiao'],
                $data['crn'], $data['documento'], $data['validade'], $data['referencia'],
                (bool) $data['vinculo_direto'], $data['inicio'], $data['escolas'] ?? []);
        } catch (ValidationException $exception) {
            return $this->serviceRefusal($municipio, $exception);
        }

        return $this->destination($municipio)->with('status', 'Atribuição registrada.');
    }

    public function closeForm(Request $request, string $municipio, string $atribuicao): Response|RedirectResponse
    {
        $municipality = $this->authorize($request);
        abort_unless([] === $request->query(), 422);
        if (null !== ($challenge = $this->challenge($request))) {
            return $challenge;
        }
        $db = DB::connection('tenant');
        $assignment = $db->table(AtribuicaoNutricionistaService::TABLE)->where('id', $atribuicao)
            ->first(['id', 'user_id', 'assignment_type', 'crn_region', 'valid_from', 'valid_until']);
        abort_if(null === $assignment, 404);
        // Identidade apenas na confirmação individual, para evitar encerrar
        // a atribuição da pessoa errada. Nenhum dado documental.
        $professional = User::query()->where('id', $assignment->user_id)->value('name');
        $schools = $db->table(AtribuicaoNutricionistaService::SCHOOLS.' as scope')
            ->join('schools as school', 'school.id', '=', 'scope.school_id')->where('scope.assignment_id', $assignment->id)
            ->orderBy('school.name')->orderBy('school.id')->pluck('school.name');
        $this->authorize($request);
        if (null !== ($challenge = $this->challenge($request))) {
            return $challenge;
        }

        return response()->view('alimentacao.encerrar-atribuicao-nutricionista', [
            'municipality' => $municipality, 'assignment' => $assignment, 'professional' => $professional,
            'schools' => $schools, 'types' => self::TYPES, 'today' => today()->toDateString(),
        ]);
    }

    public function close(Request $request, string $municipio, string $atribuicao, AtribuicaoNutricionistaService $service): RedirectResponse
    {
        $this->authorize($request);
        abort_unless([] === $request->query(), 422);
        if (null !== ($challenge = $this->challenge($request))) {
            return $challenge;
        }
        $validator = Validator::make($request->only(['fim', 'confirmacao']), [
            'fim' => ['required', 'date_format:Y-m-d'],
            'confirmacao' => ['accepted'],
        ]);
        if ($validator->fails()) {
            return $this->refused($municipio, 'Informe a data final e confirme o encerramento.');
        }
        try {
            $service->encerrar($request, $atribuicao, $validator->validated()['fim']);
        } catch (ValidationException $exception) {
            return $this->serviceRefusal($municipio, $exception);
        }

        return $this->destination($municipio)->with('status', 'Encerramento da atribuição registrado.');
    }

    private function authorize(Request $request): Municipality
    {
        $context = app(TenantContext::class)->current();
        $municipality = $context?->fresh();
        $actor = $request->user()?->fresh();
        abort_unless($municipality instanceof Municipality && 'active' === $municipality->status
            && $municipality->db_key === $context->db_key
            && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $actor instanceof User && 'active' === $actor->status, 403);
        Gate::forUser($actor)->authorize('designatePnaeNutritionist', [School::class, $municipality]);

        return $municipality;
    }

    private function challenge(Request $request): ?RedirectResponse
    {
        $actor = $request->user()?->fresh();
        $twoFactor = app(TwoFactorSession::class);
        if ($actor instanceof User && $twoFactor->isRecentlyVerifiedWithoutBypass($request, $actor)) {
            return null;
        }
        $twoFactor->rememberDestination($request, 'Confirme o segundo fator novamente. Informe os documentos profissionais após voltar ao formulário.');

        return redirect()->route('two-factor.challenge');
    }

    private function filters(Request $request): array
    {
        $query = $request->query();
        abort_unless([] === array_diff(array_keys($query), ['estado', 'tipo', 'page']), 422);
        $validator = Validator::make($query, [
            'estado' => ['sometimes', 'nullable', 'string', 'in:vigente,futura,encerrada'],
            'tipo' => ['sometimes', 'nullable', 'string', 'in:1,2,3'],
            'page' => ['sometimes', 'integer', 'between:1,100000'],
        ]);
        abort_if($validator->fails(), 422);

        return array_filter($validator->validated(), fn ($value): bool => null !== $value && '' !== $value);
    }

    private function destination(string $municipio): RedirectResponse
    {
        return redirect()->route('meals.nutritionists.index', ['municipio' => $municipio], 303);
    }

    private function refused(string $municipio, string $message): RedirectResponse
    {
        return $this->destination($municipio)->withErrors(['atribuicao' => $message]);
    }

    private function serviceRefusal(string $municipio, ValidationException $exception): RedirectResponse
    {
        $reason = $exception->errors()['atribuicao_nutricionista'][0] ?? '';

        return $this->refused($municipio, self::REASONS[$reason] ?? 'Não foi possível registrar a operação. Confira os dados e tente novamente.');
    }
}
