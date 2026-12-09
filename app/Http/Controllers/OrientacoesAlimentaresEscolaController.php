<?php

namespace App\Http\Controllers;

use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\AlimentacaoEscolar\CatalogoOrientacaoAlimentarService;
use App\AlimentacaoEscolar\OrientacaoAlimentarService;
use App\Audit\AuditTrail;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class OrientacoesAlimentaresEscolaController extends Controller
{
    private const STATES = ['pending' => 'Pendente', 'confirmed' => 'Confirmada', 'closed' => 'Encerrada'];

    private const ACTIONS = [1 => 'Evitar', 2 => 'Substituição aprovada', 3 => 'Prevenção de contato cruzado', 4 => 'Consistência ou textura'];

    private const REASONS = [
        'vinculo_inativo_ou_encerrado' => 'O vínculo escolar não está disponível para novo registro.',
        'ano_letivo_indisponivel' => 'O ano letivo não está disponível para esta operação.',
        'inicio_fora_da_vigencia' => 'O início deve estar dentro da vigência do vínculo e do ano letivo.',
        'orientacao_aberta_exige_encerramento' => 'Já existe uma orientação em aberto. Encerre-a antes de registrar outra.',
        'conflito_vigencia_orientacao' => 'A vigência informada conflita com outra orientação.',
        'catalogo_indisponivel_ou_codigo_invalido' => 'Os itens selecionados não estão disponíveis no catálogo publicado.',
        'orientacao_ja_encerrada' => 'Esta orientação já foi encerrada.',
        'fim_fora_da_vigencia' => 'A data final deve respeitar a vigência da orientação, do vínculo e do ano letivo.',
        'escopo_alterado_refaca_consulta' => 'O vínculo foi alterado. Refaça a consulta.',
        'itens_catalogo_obrigatorios_ou_invalidos' => 'Selecione pelo menos um item válido do catálogo.',
        'codigo_catalogo_duplicado' => 'Selecione cada item apenas uma vez.',
        'data_invalida' => 'Confira a data informada.',
    ];

    public function index(Request $request, string $municipio, string $escola): Response|RedirectResponse
    {
        [$municipality, $school] = $this->authorize($request, $escola);
        $filter = $this->filters($request, true);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }
        $db = DB::connection('tenant');
        $query = $this->orientations($db, $escola);
        if (isset($filter['estado'])) {
            $query->where('o.status', $filter['estado']);
        }
        $rows = $query->orderBy('full_name')->orderByDesc('o.valid_from')->orderBy('o.id')
            ->paginate(20, ['*'], 'page', (int) ($filter['page'] ?? 1))->appends(array_diff_key($filter, ['page' => true]));
        $latest = $this->latest($db);

        return $this->render($request, $school->id, 'alimentacao.escola-orientacoes', [
            'municipality' => $municipality, 'school' => $school, 'rows' => $rows, 'filter' => $filter,
            'states' => self::STATES, 'latest' => $latest, 'today' => today()->toDateString(),
        ]);
    }

    public function select(Request $request, string $municipio, string $escola): Response|RedirectResponse
    {
        [$municipality, $school] = $this->authorize($request, $escola);
        $filter = $this->filters($request, false);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }
        $db = DB::connection('tenant');
        $entries = $this->eligible($db, $escola)->orderBy('student.full_name')->orderByDesc('year.year')->orderBy('e.id')
            ->paginate(20, ['*'], 'page', (int) ($filter['page'] ?? 1));

        return $this->render($request, $escola, 'alimentacao.escola-orientacao-selecao', compact('municipality', 'school', 'entries') + ['searched' => false]);
    }

    public function search(Request $request, string $municipio, string $escola): Response|RedirectResponse
    {
        [$municipality, $school] = $this->authorize($request, $escola);
        abort_unless($request->query() === [], 422);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }
        $validator = Validator::make($request->only('nome'), ['nome' => ['required', 'string', 'min:2', 'max:120']]);
        if ($validator->fails()) {
            return redirect()->route('school.meals.orientations.select', $this->params($municipio, $escola), 303)
                ->withErrors(['orientacao' => 'Informe pelo menos dois caracteres do nome.']);
        }
        // Consulta explícita por POST: nenhum termo nominal em URL ou sessão.
        $term = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $validator->validated()['nome']);
        $entries = $this->eligible(DB::connection('tenant'), $escola)
            ->whereRaw("student.full_name ILIKE ? ESCAPE '!'", ['%'.$term.'%'])
            ->orderBy('student.full_name')->orderByDesc('year.year')->orderBy('e.id')->limit(51)->get();

        return $this->render($request, $escola, 'alimentacao.escola-orientacao-selecao', compact('municipality', 'school', 'entries') + ['searched' => true]);
    }

    public function create(Request $request, string $municipio, string $escola, string $matricula): Response|RedirectResponse
    {
        [$municipality, $school] = $this->authorize($request, $escola);
        abort_unless($request->query() === [], 422);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }
        $db = DB::connection('tenant');
        $entry = $this->eligible($db, $escola)->where('e.id', $matricula)->first();
        abort_if($entry === null, 404);
        $latest = $this->latest($db);
        $items = $latest === null ? collect() : $db->table(OrientacaoAlimentarService::CATALOG)->where('catalog_version', $latest)
            ->orderBy('action_kind')->orderBy('code')->get(['code', 'action_kind', 'operational_label']);

        return $this->render($request, $escola, 'alimentacao.escola-orientacao-nova', compact('municipality', 'school', 'entry', 'latest', 'items') + [
            'actions' => self::ACTIONS, 'today' => today()->toDateString(),
        ]);
    }

    public function store(Request $request, string $municipio, string $escola, string $matricula): RedirectResponse
    {
        $this->authorize($request, $escola);
        abort_unless($request->query() === [], 422);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }
        $db = DB::connection('tenant');
        abort_unless($db->table('student_enrollments')->where('id', $matricula)->where('school_id', $escola)->exists(), 404);
        $validator = Validator::make($request->only(['inicio', 'versao', 'itens']), [
            'inicio' => ['required', 'date_format:Y-m-d'],
            'versao' => ['required', 'integer', 'between:1,2147483647'],
            'itens' => ['required', 'array', 'list', 'min:1', 'max:1000'],
            'itens.*' => ['required', 'integer', 'between:1,2147483647', 'distinct'],
        ]);
        if ($validator->fails()) {
            return $this->refused($municipio, $escola, 'Confira a data de início e os itens selecionados.');
        }
        $data = $validator->validated();
        try {
            // Serializar com a publicação e a confirmação. A regra de
            // versão mais recente vale para o formulário N02h, não altera
            // o contrato do serviço nem referências históricas.
            $db->transaction(function () use ($db, $request, $escola, $matricula, $data): void {
                $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [AtribuicaoNutricionistaService::LOCK_KEY]);
                $this->authorize($request, $escola);
                $latest = $this->latest($db);
                if ($latest === null || $latest !== (int) $data['versao']) {
                    throw ValidationException::withMessages(['orientacao' => 'catalogo_atualizado']);
                }
                $items = array_map(fn ($code): array => ['catalog_version' => $latest, 'code' => (int) $code], $data['itens']);
                $id = app(OrientacaoAlimentarService::class)->registrar($request, $matricula, $data['inicio'], $items);
                // Confirma o escopo gravado sob as travas do próprio serviço;
                // qualquer divergência reverte também a trilha de auditoria.
                abort_unless($db->table(OrientacaoAlimentarService::ORIENTATIONS)->where('id', $id)->where('school_id', $escola)->exists(), 404);
            }, 3);
        } catch (ValidationException $exception) {
            return $this->serviceRefusal($municipio, $escola, $exception);
        }

        return $this->destination($municipio, $escola)->with('status', 'Orientação registrada. Aguarda confirmação técnica.');
    }

    public function show(Request $request, string $municipio, string $escola, string $orientacao): Response|RedirectResponse
    {
        [$municipality, $school] = $this->authorize($request, $escola);
        abort_unless($request->query() === [], 422);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }
        $db = DB::connection('tenant');
        $row = $this->orientations($db, $escola)->where('o.id', $orientacao)->first();
        abort_if($row === null, 404);
        $items = $db->table(OrientacaoAlimentarService::ITEMS.' as item')
            ->join(OrientacaoAlimentarService::CATALOG.' as catalog', function ($join): void {
                $join->on('catalog.catalog_version', '=', 'item.catalog_version')->on('catalog.code', '=', 'item.code');
            })
            ->where('item.orientation_id', $row->id)->where('item.school_id', $escola)
            ->where('item.enrollment_id', $row->enrollment_id)->where('item.school_year_id', $row->school_year_id)
            ->orderBy('item.catalog_version')->orderBy('item.code')
            ->get(['item.catalog_version', 'item.code', 'catalog.action_kind', 'catalog.operational_label']);
        $limit = $row->end_date === null ? null : CarbonImmutable::parse($row->end_date)->addDay()->toDateString();
        if ($limit !== null && $row->ended_at !== null) {
            $limit = min($limit, max($row->valid_from, $row->ended_at));
        }
        $defaultEnd = $limit === null ? null : min($limit, max(today()->toDateString(), $row->valid_from));

        return $this->render($request, $escola, 'alimentacao.escola-orientacao-detalhe', compact('municipality', 'school', 'row', 'items', 'limit', 'defaultEnd') + [
            'actions' => self::ACTIONS, 'states' => self::STATES,
        ]);
    }

    public function close(Request $request, string $municipio, string $escola, string $orientacao): RedirectResponse
    {
        $this->authorize($request, $escola);
        abort_unless($request->query() === [], 422);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }
        $db = DB::connection('tenant');
        abort_unless($db->table(OrientacaoAlimentarService::ORIENTATIONS)->where('id', $orientacao)->where('school_id', $escola)->exists(), 404);
        $validator = Validator::make($request->only(['fim', 'confirmacao']), [
            'fim' => ['required', 'date_format:Y-m-d'], 'confirmacao' => ['accepted'],
        ]);
        if ($validator->fails()) {
            return $this->refused($municipio, $escola, 'Informe a data final e confirme o encerramento.');
        }
        try {
            app(OrientacaoAlimentarService::class)->encerrar($request, $orientacao, $validator->validated()['fim']);
        } catch (ValidationException $exception) {
            return $this->serviceRefusal($municipio, $escola, $exception);
        }

        return $this->destination($municipio, $escola)->with('status', 'Encerramento registrado.');
    }

    private function enrollments(Connection $db, string $school): Builder
    {
        return $db->table('student_enrollments as e')
            ->join('students as student', 'student.id', '=', 'e.student_id')
            ->join('school_years as year', 'year.id', '=', 'e.school_year_id')
            ->leftJoin('school_classes as class', function ($join): void {
                $join->on('class.id', '=', 'e.school_class_id')->on('class.school_id', '=', 'e.school_id')
                    ->on('class.school_year_id', '=', 'e.school_year_id');
            })->where('e.school_id', $school);
    }

    private function eligible(Connection $db, string $school): Builder
    {
        return $this->enrollments($db, $school)->where('e.status', 'active')->whereNull('e.deleted_at')
            ->whereNull('e.ended_at')->whereNotNull('e.started_at')->whereNull('student.deleted_at')
            ->whereNull('year.deleted_at')->where('year.status', '<>', 'completed')
            ->whereNotNull('year.start_date')->whereNotNull('year.end_date')->whereColumn('e.started_at', '<=', 'year.end_date')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('enrollment_transfer_links as transfer')->whereColumn('transfer.source_enrollment_id', 'e.id'))
            ->select(['e.id', 'student.full_name', 'class.name as class_name', 'year.year', 'year.start_date', 'year.end_date', 'e.started_at']);
    }

    private function orientations(Connection $db, string $school): Builder
    {
        return $this->enrollments($db, $school)
            ->join(OrientacaoAlimentarService::ORIENTATIONS.' as o', function ($join): void {
                $join->on('o.enrollment_id', '=', 'e.id')->on('o.school_id', '=', 'e.school_id')->on('o.school_year_id', '=', 'e.school_year_id');
            })->select(['o.id', 'o.enrollment_id', 'o.school_year_id', 'o.status', 'o.valid_from', 'o.valid_until',
                'class.name as class_name', 'year.year', 'year.end_date', 'e.ended_at'])
            ->selectRaw("CASE WHEN student.deleted_at IS NULL THEN student.full_name ELSE 'Cadastro indisponível' END AS full_name");
    }

    private function latest(Connection $db): ?int
    {
        $version = $db->table(CatalogoOrientacaoAlimentarService::VERSIONS)->where('status', 'published')->max('catalog_version');

        return $version === null ? null : (int) $version;
    }

    private function authorize(Request $request, string $escola): array
    {
        $context = app(TenantContext::class)->current();
        $municipality = $context?->fresh();
        $actor = $request->user()?->fresh();
        abort_unless($municipality instanceof Municipality && $municipality->status === 'active'
            && $municipality->db_key === $context->db_key && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $actor instanceof User && $actor->status === 'active', 403);
        $school = School::query()->where('status', 'active')->whereNull('deleted_at')->findOrFail($escola, ['id', 'name', 'status']);
        Gate::forUser($actor)->authorize('viewMealAllergyNames', [$school, $municipality]);

        return [$municipality, $school];
    }

    private function challenge(Request $request): ?RedirectResponse
    {
        $actor = $request->user()?->fresh();
        $twoFactor = app(TwoFactorSession::class);
        if ($actor instanceof User && $twoFactor->isRecentlyVerifiedWithoutBypass($request, $actor)) {
            return null;
        }
        $twoFactor->rememberDestination($request, 'Confirme o segundo fator novamente e refaça a seleção. Nenhum formulário será reenviado.');

        return redirect()->route('two-factor.challenge');
    }

    private function render(Request $request, string $school, string $view, array $data): Response
    {
        $this->authorize($request, $school);
        $actor = $request->user()?->fresh();
        abort_unless($actor instanceof User && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);

        $response = response()->view($view, $data + ['ocultarVoltar' => true]);
        $this->authorize($request, $school);
        $actor = $request->user()?->fresh();
        abort_unless($actor instanceof User && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);
        // Trilha de consulta sem nomes, códigos, termos da busca ou itens.
        app(AuditTrail::class)->record('tenant', 'meals.orientations.school.viewed', userId: $actor->id);

        return $response;
    }

    private function filters(Request $request, bool $states): array
    {
        $query = $request->query();
        abort_unless(array_diff(array_keys($query), $states ? ['estado', 'page'] : ['page']) === [], 422);
        $validator = Validator::make($query, [
            'estado' => ['sometimes', 'nullable', 'string', 'in:pending,confirmed,closed'],
            'page' => ['sometimes', 'integer', 'between:1,100000'],
        ]);
        abort_if($validator->fails(), 422);

        return array_filter($validator->validated(), fn ($value): bool => $value !== null && $value !== '');
    }

    private function params(string $municipio, string $escola): array
    {
        return ['municipio' => $municipio, 'escola' => $escola];
    }

    private function destination(string $municipio, string $escola): RedirectResponse
    {
        return redirect()->route('school.meals.orientations.index', $this->params($municipio, $escola), 303);
    }

    private function refused(string $municipio, string $escola, string $message): RedirectResponse
    {
        return $this->destination($municipio, $escola)->withErrors(['orientacao' => $message]);
    }

    private function serviceRefusal(string $municipio, string $escola, ValidationException $exception): RedirectResponse
    {
        $reason = $exception->errors()['orientacao'][0] ?? '';

        return $this->refused($municipio, $escola, $reason === 'catalogo_atualizado'
            ? 'O catálogo publicado mudou. Abra novamente o formulário e escolha os itens da versão atual.'
            : (self::REASONS[$reason] ?? 'Não foi possível concluir a operação. Confira os dados.'));
    }
}
