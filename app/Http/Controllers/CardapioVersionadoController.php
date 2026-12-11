<?php

namespace App\Http\Controllers;

use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\AlimentacaoEscolar\AutoridadeTecnicaPnae;
use App\AlimentacaoEscolar\CardapioVersionadoService as Cardapio;
use App\AlimentacaoEscolar\CozinhaAccess;
use App\Audit\AuditTrail;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use JsonException;

final class CardapioVersionadoController extends Controller
{
    private const REASONS = [
        'genero_invalido' => 'Informe um nome de gênero válido.',
        'ficha_invalida' => 'Confira o rendimento e a lista de ingredientes.',
        'ingrediente_invalido' => 'Confira o gênero, a unidade g ou ml e o per capita positivo com até três decimais.',
        'genero_duplicado_ou_indisponivel' => 'O gênero está duplicado ou não existe no catálogo.',
        'rascunho_exigido' => 'Selecione a versão atual em rascunho.',
        'periodo_cardapio_invalido' => 'Confira a categoria e o período dentro do ano letivo, com término exclusivo.',
        'refeicoes_invalidas' => 'Informe refeições válidas com preparações publicadas.',
        'refeicao_duplicada_ou_fora_periodo' => 'Há refeição duplicada ou fora da vigência.',
        'ficha_indisponivel' => 'Selecione uma ficha técnica publicada.',
        'escopo_cardapio_divergente' => 'A revisão deve preservar ano, categoria e término da série.',
        'substituicao_retroativa' => 'A nova publicação deve iniciar depois da publicação anterior.',
        'periodo_sobreposto' => 'Já existe outra série publicada neste período e categoria.',
        'substituicao_afeta_fatos_preservados' => 'A substituição afetaria exceções ou confirmações preservadas.',
        'excecao_invalida' => 'Confira a data, a preparação substituta, a posição e o motivo.',
        'excecao_ou_servico_ja_registrado' => 'Já existe exceção nesta posição ou confirmação da refeição.',
        'servico_futuro' => 'Não é possível confirmar uma refeição futura.',
        'confirmacao_diverge_da_oferta' => 'As preparações confirmadas divergem da oferta resolvida. Refaça a consulta.',
        'versao_central_indisponivel' => 'A versão central não está disponível nesta data.',
        'refeicao_sem_oferta' => 'Não há oferta central registrada para esta refeição.',
        'ano_letivo_indisponivel' => 'O ano letivo não está disponível para a operação.',
        'versao_desatualizada' => 'Existe versão mais recente. Refaça a consulta.',
        'limite_versoes' => 'O limite de versões foi atingido.',
        'cardapio_sem_autoridade_tecnica' => 'Operação reservada à autoridade técnica vigente ou à direção autorizada para exceção local.',
        'cardapio_fato_incompativel' => 'O registro não é compatível com os fatos preservados. Nenhum dado foi gravado.',
        'texto_cardapio_invalido' => 'Confira o tamanho e os caracteres dos textos culinários.',
        'data_invalida' => 'Informe uma data válida.',
    ];

    public function index(Request $request, string $municipio): Response
    {
        abort_unless($request->query() === [], 422);

        return $this->read($request, null, function (Connection $db, Municipality $municipality, User $actor, bool $rt): Response {
            abort_unless($rt || $this->technicalReader($db, $municipality, $actor), 403);
            if ($rt) {
                $data = $this->catalog($db);
                $data['recipes'] = $this->heads($db, Cardapio::RECIPES);
                $data['menus'] = $this->heads($db, Cardapio::MENUS);
                $data['schools'] = School::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']);
            } else {
                // QT não recebe rascunhos nem acesso à execução local da rede.
                $data = ['recipes' => collect(), 'menus' => collect(), 'schools' => collect()];
            }
            $this->audit($actor, 'catalog_viewed');

            return response()->view('alimentacao.cardapio-central', [...$data, ...$this->technicalLayout($municipality, $rt)]);
        });
    }

    public function recipe(Request $request, string $municipio, string $serie): Response
    {
        return $this->edit($request, $serie, true);
    }

    public function menu(Request $request, string $municipio, string $serie): Response
    {
        return $this->edit($request, $serie, false);
    }

    private function edit(Request $request, string $series, bool $recipe): Response
    {
        abort_unless($request->query() === [] || ($recipe && $request->query() === ['imprimir' => '1']), 422);

        return $this->read($request, null, function (Connection $db, Municipality $municipality, User $actor, bool $rt) use ($request, $series, $recipe): Response {
            abort_unless($rt, 403);
            $history = app(Cardapio::class)->consultarVersoes($request, $series, $recipe);
            abort_if($history === [], 404);

            return response()->view($recipe && $request->query('imprimir') === '1' ? 'alimentacao.cardapio-ficha-print' : 'alimentacao.cardapio-editar', [
                ...$this->catalog($db), ...$this->technicalLayout($municipality, true),
                'history' => $history, 'head' => end($history), 'recipe' => $recipe, 'series' => $series,
            ]);
        });
    }

    public function week(Request $request, string $municipio): Response
    {
        return $this->dayPage($request, null);
    }

    public function school(Request $request, string $municipio, string $escola): Response
    {
        return $this->dayPage($request, $escola);
    }

    private function dayPage(Request $request, ?string $schoolId): Response
    {
        $query = $request->query();
        abort_unless(array_diff(array_keys($query), ['ano', 'data', 'categoria', 'semana', 'imprimir']) === [], 422);
        $validator = Validator::make($query, [
            'ano' => ['sometimes', 'integer', 'between:2024,2100'], 'data' => ['sometimes', 'date_format:Y-m-d'],
            'categoria' => ['sometimes', 'integer', 'between:1,6'], 'semana' => ['sometimes', 'in:1'], 'imprimir' => ['sometimes', 'in:1'],
        ]);
        abort_if($validator->fails(), 422);

        return $this->read($request, $schoolId, function (Connection $db, Municipality $municipality, User $actor, bool $rt, ?School $school) use ($request, $query): Response {
            if ($school === null) {
                abort_unless($rt || $this->technicalReader($db, $municipality, $actor)
                    || Gate::forUser($actor)->allows('viewNetworkPanel', [School::class, $municipality]), 403);
            }
            $years = $db->table('school_years')->whereNull('deleted_at')->whereNotNull('start_date')->whereNotNull('end_date')->orderByDesc('year')->get(['id', 'year', 'start_date', 'end_date']);
            $year = isset($query['ano']) ? $years->firstWhere('year', (int) $query['ano']) : ($years->firstWhere('year', (int) substr($this->today(), 0, 4)) ?? $years->first());
            abort_if(isset($query['ano']) && $year === null, 422);
            $day = $query['data'] ?? $this->today();
            if ($year !== null && isset($query['data']) === false && ($day < $year->start_date || $day > $year->end_date)) {
                $day = $year->start_date;
            }
            abort_if($year !== null && ($day < $year->start_date || $day > $year->end_date), 422);
            $category = (int) ($query['categoria'] ?? 3);
            $print = isset($query['imprimir']);
            $weekly = $print || isset($query['semana']) || $school === null;
            $date = CarbonImmutable::parse($day, 'America/Sao_Paulo');
            $start = $weekly ? $date->startOfWeek() : $date;
            $rows = [];
            if ($year !== null) {
                for ($offset = 0; $offset < ($weekly ? 7 : 1); $offset++) {
                    $current = $start->addDays($offset)->toDateString();
                    if ($current >= $year->start_date && $current <= $year->end_date) {
                        $rows[] = app(Cardapio::class)->consultarDia($request, $year->id, $category, $current, $school?->id);
                    }
                }
            }
            $local = $school !== null && app(Cardapio::class)->canManageLocalException($municipality, $actor, $school->id);
            $canException = $school !== null && ($local || $rt) && $print === false && $weekly === false;
            $canConfirm = $school !== null && $rt && $print === false && $weekly === false;
            $recipes = $canException ? $this->publishedRecipes($db) : collect();
            $params = ['municipio' => $municipality->slug] + ($school === null ? [] : ['escola' => $school->id]);
            $route = $school === null ? 'meals.versioned.week' : 'school.meals.versioned.index';

            return response()->view($print ? 'alimentacao.cardapio-dia-print' : 'alimentacao.cardapio-dia', compact('municipality', 'school', 'years', 'year', 'day', 'category', 'print', 'weekly', 'rows', 'canException', 'canConfirm', 'recipes', 'params', 'route') + [
                'categories' => Cardapio::CATEGORIAS, 'meals' => Cardapio::REFEICOES, 'reasons' => Cardapio::MOTIVOS,
                'today' => $this->today(), 'start' => $start, 'rt' => $rt,
                'canExecution' => $school !== null && ($local || in_array($school->id, app(CozinhaAccess::class)->kitchenSchoolIds($actor, $municipality), true)),
            ]);
        });
    }

    public function genre(Request $request, string $municipio): RedirectResponse
    {
        return $this->write($request, null, ['nome' => ['required', 'string', 'max:100']], function (array $data) use ($request): void {
            app(Cardapio::class)->incluirGenero($request, $data['nome']);
        }, 'Gênero registrado.');
    }

    public function saveRecipe(Request $request, string $municipio): RedirectResponse
    {
        return $this->write($request, null, [
            'anterior' => ['nullable', 'uuid'], 'nome' => ['required', 'string', 'max:120'],
            'preparo' => ['required', 'string', 'max:500'], 'rendimento' => ['required', 'integer', 'between:1,100000'],
            'payload' => ['required', 'string', 'max:40000'],
        ], function (array $data) use ($request): void {
            app(Cardapio::class)->salvarFicha($request, $data['anterior'] ?? null, $data['nome'], $data['preparo'], (int) $data['rendimento'], $this->payload($data['payload']));
        }, 'Nova versão em rascunho registrada.');
    }

    public function publishRecipe(Request $request, string $municipio): RedirectResponse
    {
        return $this->write($request, null, ['rascunho' => ['required', 'uuid'], 'confirmacao' => ['accepted']], function (array $data) use ($request): void {
            app(Cardapio::class)->validarFicha($request, $data['rascunho']);
        }, 'Ficha técnica validada e publicada.');
    }

    public function saveMenu(Request $request, string $municipio): RedirectResponse
    {
        return $this->write($request, null, [
            'anterior' => ['nullable', 'uuid'], 'ano' => ['required', 'uuid'], 'categoria' => ['required', 'integer', 'between:1,6'],
            'inicio' => ['required', 'date_format:Y-m-d'], 'fim' => ['required', 'date_format:Y-m-d'], 'payload' => ['required', 'string', 'max:900000'],
        ], function (array $data) use ($request): void {
            app(Cardapio::class)->salvarCardapio($request, $data['anterior'] ?? null, $data['ano'], (int) $data['categoria'], $data['inicio'], $data['fim'], $this->payload($data['payload']));
        }, 'Novo rascunho de cardápio registrado.');
    }

    public function publishMenu(Request $request, string $municipio): RedirectResponse
    {
        return $this->write($request, null, ['rascunho' => ['required', 'uuid'], 'confirmacao' => ['accepted']], function (array $data) use ($request): void {
            app(Cardapio::class)->publicarCardapio($request, $data['rascunho']);
        }, 'Cardápio central publicado.');
    }

    public function exception(Request $request, string $municipio, string $escola): RedirectResponse
    {
        return $this->write($request, $escola, [
            'versao' => ['required', 'uuid'], 'dia' => ['required', 'date_format:Y-m-d'], 'refeicao' => ['required', 'integer', 'between:1,4'],
            'posicao' => ['required', 'integer', 'between:1,12'], 'ficha' => ['required', 'uuid'], 'motivo' => ['required', 'integer', 'between:1,4'],
            'confirmacao' => ['accepted'],
        ], function (array $data) use ($request, $escola): void {
            app(Cardapio::class)->registrarExcecao($request, $escola, $data['versao'], $data['dia'], (int) $data['refeicao'], (int) $data['posicao'], $data['ficha'], (int) $data['motivo']);
        }, 'Exceção local registrada.', true);
    }

    public function confirm(Request $request, string $municipio, string $escola): RedirectResponse
    {
        return $this->write($request, $escola, [
            'versao' => ['required', 'uuid'], 'dia' => ['required', 'date_format:Y-m-d'], 'refeicao' => ['required', 'integer', 'between:1,4'],
            'fichas' => ['required', 'array', 'min:1', 'max:12'], 'fichas.*' => ['required', 'uuid'], 'confirmacao' => ['accepted'],
        ], function (array $data) use ($request, $escola): void {
            app(Cardapio::class)->confirmarVersaoServida($request, $escola, $data['versao'], $data['dia'], (int) $data['refeicao'], array_values($data['fichas']));
        }, 'Versão servida confirmada.');
    }

    private function write(Request $request, ?string $schoolId, array $rules, callable $operation, string $status, bool $local = false): RedirectResponse
    {
        abort_unless($request->query() === [], 422);
        $request->session()->forget(['_old_input', 'astuti.two_factor.pending_input']);
        $params = ['municipio' => $request->route('municipio')] + ($schoolId === null ? [] : ['escola' => $schoolId]);
        $selection = [];
        $destination = fn (array $selection = []): RedirectResponse => redirect()->route($schoolId === null ? 'meals.versioned.index' : 'school.meals.versioned.index', [...$params, ...$selection], 303);
        try {
            $this->read($request, $schoolId, function (Connection $db, Municipality $municipality, User $actor, bool $rt) use ($request, $schoolId, $rules, $operation, $local, &$selection): void {
                abort_unless($rt || ($local && $schoolId !== null && app(Cardapio::class)->canManageLocalException($municipality, $actor, $schoolId)), 403);
                $input = $request->except('_token');
                $validator = Validator::make($input, $rules);
                if ($validator->fails() || array_diff(array_keys($input), array_keys($rules)) !== []) {
                    throw ValidationException::withMessages(['cardapio_versionado' => 'formulario_invalido']);
                }
                $data = $validator->validated();
                if ($schoolId !== null) {
                    $version = $db->table(Cardapio::MENUS)->where('id', $data['versao'])->where('status', 'published')->first(['school_year_id', 'category_code', 'valid_from', 'valid_until']);
                    $year = $version === null ? null : $db->table('school_years')->where('id', $version->school_year_id)->whereNull('deleted_at')->first(['year', 'start_date', 'end_date']);
                    if ($year !== null && $data['dia'] >= $year->start_date && $data['dia'] <= $year->end_date) {
                        $selection = ['ano' => $year->year, 'data' => $data['dia'], 'categoria' => $version->category_code];
                    }
                }
                $operation($data);
            });
        } catch (ValidationException $exception) {
            $reason = $exception->errors()['cardapio_versionado'][0] ?? '';

            return $destination($selection)->withErrors(['cardapio_versionado' => self::REASONS[$reason] ?? 'Confira os campos e a confirmação. Nenhum dado foi gravado.']);
        }

        return $destination($selection)->with('status', $status);
    }

    private function payload(string $json): array
    {
        try {
            $value = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
            if (is_array($value) && array_is_list($value)) {
                return $value;
            }
        } catch (JsonException) {
            // Mensagem fixa, sem persistir o conteúdo submetido.
        }
        throw ValidationException::withMessages(['cardapio_versionado' => 'formulario_invalido']);
    }

    private function read(Request $request, ?string $schoolId, callable $callback): mixed
    {
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($request, $db, $schoolId, $callback): mixed {
            $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [AtribuicaoNutricionistaService::LOCK_KEY]);
            $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [Cardapio::LOCK_KEY]);
            $check = function () use ($request, $db, $schoolId): array {
                $context = app(TenantContext::class)->current();
                $municipality = $context?->fresh();
                $actor = $request->user()?->fresh();
                abort_unless($municipality instanceof Municipality && $municipality->status === 'active' && $municipality->db_key === $context->db_key
                    && $request->attributes->get('astuti.municipality')?->id === $municipality->id
                    && $actor instanceof User && $actor->status === 'active' && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);
                $rt = Gate::forUser($actor)->allows('managePnaeMealCatalog', [School::class, $municipality])
                    && app(AutoridadeTecnicaPnae::class)->canManageCatalog($db, $actor, $this->today());
                $school = $schoolId === null ? null : School::query()->where('status', 'active')->findOrFail($schoolId);
                if ($school !== null) {
                    abort_unless($rt || Gate::forUser($actor)->allows('manageStudents', [$school, $municipality])
                        || app(CozinhaAccess::class)->mayRead($actor, $municipality, $schoolId), 403);
                } else {
                    abort_unless($rt || $this->technicalReader($db, $municipality, $actor)
                        || Gate::forUser($actor)->allows('viewNetworkPanel', [School::class, $municipality]), 403);
                }

                return [$municipality, $actor, $rt, $school];
            };
            [$municipality, $actor, $rt, $school] = $check();
            $local = $school !== null && app(Cardapio::class)->canManageLocalException($municipality, $actor, $school->id);
            $technical = $this->technicalReader($db, $municipality, $actor);
            $response = $callback($db, $municipality, $actor, $rt, $school);
            [$fresh, $user, $stillRt] = $check();
            abort_unless($fresh->id === $municipality->id && $fresh->db_key === $municipality->db_key && $user->id === $actor->id && $stillRt === $rt
                && $technical === $this->technicalReader($db, $fresh, $user)
                && $local === ($school !== null && app(Cardapio::class)->canManageLocalException($fresh, $user, $school->id)), 403);

            return $response;
        }, 3);
    }

    private function technicalReader(Connection $db, Municipality $municipality, User $actor): bool
    {
        return app(AutoridadeTecnicaPnae::class)->hasIdentity($actor, $municipality)
            && app(AutoridadeTecnicaPnae::class)->canConfirm($db, $municipality, $actor, $this->today());
    }

    private function catalog(Connection $db): array
    {
        return [
            'genres' => $db->table(Cardapio::GENRES)->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'published' => $this->publishedRecipes($db),
            'years' => $db->table('school_years')->whereNull('deleted_at')->where('status', '<>', 'completed')->orderByDesc('year')->get(['id', 'year', 'start_date', 'end_date']),
            'categories' => Cardapio::CATEGORIAS, 'meals' => Cardapio::REFEICOES, 'today' => $this->today(),
        ];
    }

    private function heads(Connection $db, string $table): object
    {
        $query = $db->table($table)->selectRaw('DISTINCT ON (series_id) *')->orderBy('series_id')->orderByDesc('revision');

        return $db->query()->fromSub($query, 'heads')->orderByDesc('recorded_at')->orderBy('id')->get();
    }

    private function publishedRecipes(Connection $db): object
    {
        return $db->table(Cardapio::RECIPES)->where('status', 'published')->orderBy('name')->orderByDesc('revision')->orderBy('id')->get(['id', 'name', 'revision']);
    }

    private function technicalLayout(Municipality $municipality, bool $rt): array
    {
        return ['municipality' => $municipality, 'areaNutricionista' => true, 'canManageCatalog' => $rt, 'ocultarVoltar' => true];
    }

    private function audit(User $actor, string $action): void
    {
        app(AuditTrail::class)->record('tenant', Cardapio::AUDIT_TYPE.'.'.$action, Cardapio::AUDIT_TYPE, null, null, [], userId: $actor->id);
    }

    private function today(): string
    {
        return today('America/Sao_Paulo')->toDateString();
    }
}
