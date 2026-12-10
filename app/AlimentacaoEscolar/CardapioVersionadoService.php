<?php

namespace App\AlimentacaoEscolar;

use App\Audit\AuditTrail;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CardapioVersionadoService
{
    public const GENRES = 'pnae_food_genres';

    public const RECIPES = 'pnae_recipe_versions';

    public const MENUS = 'pnae_menu_versions';

    public const EXCEPTIONS = 'pnae_menu_exceptions';

    public const SERVED = 'pnae_menu_served_versions';

    public const AUDIT_TYPE = 'pnae_versioned_menu';

    public const LOCK_KEY = 0x4D454E5500000001;

    public const CATEGORIAS = [
        1 => 'Creche regular', 2 => 'Pré-escola regular', 3 => 'Ensino fundamental - anos iniciais',
        4 => 'Ensino fundamental - anos finais', 5 => 'EJA - ensino fundamental', 6 => 'AEE complementar',
    ];

    public const REFEICOES = [1 => 'Café', 2 => 'Almoço', 3 => 'Lanche', 4 => 'Jantar'];

    public const MOTIVOS = [
        1 => 'Indisponibilidade do gênero', 2 => 'Qualidade inadequada',
        3 => 'Contingência de preparo', 4 => 'Adequação técnica coletiva',
    ];

    public function incluirGenero(Request $request, string $nome): string
    {
        return $this->operation($request, function (Connection $db, User $actor, callable $check) use ($nome): string {
            $this->text($nome, 2, 100);
            if (preg_match('/\p{L}/u', $nome) !== 1) {
                $this->reject('genero_invalido');
            }
            $existing = $db->table(self::GENRES)->whereRaw('lower(name) = lower(?)', [$nome])->first(['id', 'name']);
            if ($existing !== null) {
                return $existing->id;
            }

            return $this->insert($db, self::GENRES, ['name' => $nome], $actor, $check, 'genre_added');
        });
    }

    /** Cada salvamento recebe o conteúdo inteiro e cria nova versão. */
    public function salvarFicha(Request $request, ?string $anterior, string $nome, string $preparo, int $rendimento, array $ingredientes): string
    {
        return $this->operation($request, function (Connection $db, User $actor, callable $check) use ($anterior, $nome, $preparo, $rendimento, $ingredientes): string {
            $this->text($nome, 2, 120);
            $this->text($preparo, 3, 500);
            if ($rendimento < 1 || $rendimento > 100000 || count($ingredientes) < 1 || count($ingredientes) > 80 || array_is_list($ingredientes) === false) {
                $this->reject('ficha_invalida');
            }
            $items = [];
            $ids = [];
            foreach ($ingredientes as $item) {
                if (is_array($item) === false || count($item) !== 3 || array_diff(['genre_id', 'unit', 'per_capita'], array_keys($item)) !== []
                    || is_string($item['genre_id']) === false || Str::isUuid($item['genre_id']) === false
                    || in_array($item['unit'], ['g', 'ml'], true) === false
                    || (is_int($item['per_capita']) === false && is_string($item['per_capita']) === false)
                    || preg_match('/\A[0-9]{1,5}(?:\.[0-9]{1,3})?\z/D', (string) $item['per_capita']) !== 1
                    || (float) $item['per_capita'] <= 0 || (float) $item['per_capita'] > 10000) {
                    $this->reject('ingrediente_invalido');
                }
                $id = strtolower($item['genre_id']);
                if (isset($ids[$id]) || $db->table(self::GENRES)->where('id', $id)->exists() === false) {
                    $this->reject('genero_duplicado_ou_indisponivel');
                }
                $ids[$id] = true;
                $items[] = ['genre_id' => $id, 'unit' => $item['unit'], 'per_capita' => (float) $item['per_capita']];
            }
            $head = $this->head($db, self::RECIPES, $anterior);

            return $this->version($db, self::RECIPES, $head, [
                'status' => 'draft', 'name' => $nome, 'preparation' => $preparo,
                'yield_portions' => $rendimento, 'ingredients' => json_encode($items, JSON_THROW_ON_ERROR),
            ], $actor, $check, 'recipe_draft');
        });
    }

    public function validarFicha(Request $request, string $rascunho): string
    {
        return $this->operation($request, function (Connection $db, User $actor, callable $check) use ($rascunho): string {
            $head = $this->head($db, self::RECIPES, $rascunho);
            if ($head->status !== 'draft') {
                $this->reject('rascunho_exigido');
            }

            return $this->version($db, self::RECIPES, $head, [
                'status' => 'published', 'name' => $head->name, 'preparation' => $head->preparation,
                'yield_portions' => $head->yield_portions, 'ingredients' => $head->ingredients,
            ], $actor, $check, 'recipe_validated');
        });
    }

    /**
     * Datas explícitas, fim exclusivo. Cada slot é day/meal/recipes
     * (IDs de fichas validadas, em ordem de apresentação).
     */
    public function salvarCardapio(Request $request, ?string $anterior, string $ano, int $categoria, string $inicio, string $fim, array $refeicoes): string
    {
        return $this->operation($request, function (Connection $db, User $actor, callable $check) use ($anterior, $ano, $categoria, $inicio, $fim, $refeicoes): string {
            $this->uuid($ano);
            $this->date($inicio);
            $this->date($fim);
            $year = $this->year($db, $ano, true);
            if (isset(self::CATEGORIAS[$categoria]) === false || $inicio < $this->today() || $inicio < $year->start_date
                || $fim <= $inicio || $fim > CarbonImmutable::parse($year->end_date)->addDay()->toDateString()
                || CarbonImmutable::parse($inicio)->diffInDays(CarbonImmutable::parse($fim)) > 366) {
                $this->reject('periodo_cardapio_invalido');
            }
            if (array_is_list($refeicoes) === false || count($refeicoes) < 1 || count($refeicoes) > 1464) {
                $this->reject('refeicoes_invalidas');
            }
            $slots = [];
            $seen = [];
            foreach ($refeicoes as $slot) {
                if (is_array($slot) === false || count($slot) !== 3 || array_diff(['day', 'meal', 'recipes'], array_keys($slot)) !== []
                    || is_string($slot['day']) === false || is_int($slot['meal']) === false || isset(self::REFEICOES[$slot['meal']]) === false
                    || is_array($slot['recipes']) === false || array_is_list($slot['recipes']) === false || count($slot['recipes']) < 1 || count($slot['recipes']) > 12) {
                    $this->reject('refeicoes_invalidas');
                }
                $this->date($slot['day']);
                $key = $slot['day'].'|'.$slot['meal'];
                if (isset($seen[$key]) || $slot['day'] < $inicio || $slot['day'] >= $fim) {
                    $this->reject('refeicao_duplicada_ou_fora_periodo');
                }
                $seen[$key] = true;
                $recipes = [];
                foreach ($slot['recipes'] as $id) {
                    if (is_string($id) === false) {
                        $this->reject('ficha_indisponivel');
                    }
                    $this->uuid($id);
                    $id = strtolower($id);
                    if ($db->table(self::RECIPES)->where('id', $id)->where('status', 'published')->exists() === false) {
                        $this->reject('ficha_indisponivel');
                    }
                    $recipes[] = $id;
                }
                $slots[] = ['day' => $slot['day'], 'meal' => $slot['meal'], 'recipes' => $recipes];
            }
            $head = $this->head($db, self::MENUS, $anterior);
            if ($head !== null && ($head->school_year_id !== $ano || (int) $head->category_code !== $categoria || $head->valid_until !== $fim)) {
                $this->reject('escopo_cardapio_divergente');
            }

            return $this->version($db, self::MENUS, $head, [
                'status' => 'draft', 'school_year_id' => $ano, 'category_code' => $categoria,
                'valid_from' => $inicio, 'valid_until' => $fim, 'slots' => json_encode($slots, JSON_THROW_ON_ERROR),
            ], $actor, $check, 'menu_draft');
        });
    }

    public function publicarCardapio(Request $request, string $rascunho): string
    {
        return $this->operation($request, function (Connection $db, User $actor, callable $check) use ($rascunho): string {
            $head = $this->head($db, self::MENUS, $rascunho);
            if ($head->status !== 'draft') {
                $this->reject('rascunho_exigido');
            }
            $year = $this->year($db, $head->school_year_id, true);
            if ($head->valid_from < $this->today() || $head->valid_from < $year->start_date
                || $head->valid_until > CarbonImmutable::parse($year->end_date)->addDay()->toDateString()) {
                $this->reject('periodo_cardapio_invalido');
            }
            $previous = $db->table(self::MENUS)->where('series_id', $head->series_id)->where('status', 'published')->orderByDesc('revision')->first();
            if ($previous !== null && $head->valid_from <= $previous->valid_from) {
                $this->reject('substituicao_retroativa');
            }
            if ($db->table(self::MENUS)->where('school_year_id', $head->school_year_id)->where('category_code', $head->category_code)
                ->where('status', 'published')->where('series_id', '<>', $head->series_id)
                ->where('valid_from', '<', $head->valid_until)->where('valid_until', '>', $head->valid_from)->exists()) {
                $this->reject('periodo_sobreposto');
            }
            foreach ([self::EXCEPTIONS, self::SERVED] as $table) {
                if ($db->table($table.' as f')->join(self::MENUS.' as v', 'v.id', '=', 'f.menu_version_id')
                    ->where('v.series_id', $head->series_id)->where('f.service_on', '>=', $head->valid_from)->exists()) {
                    $this->reject('substituicao_afeta_fatos_preservados');
                }
            }

            return $this->version($db, self::MENUS, $head, [
                'status' => 'published', 'school_year_id' => $head->school_year_id, 'category_code' => $head->category_code,
                'valid_from' => $head->valid_from, 'valid_until' => $head->valid_until, 'slots' => $head->slots,
            ], $actor, $check, 'menu_published');
        });
    }

    public function registrarExcecao(Request $request, string $escola, string $versao, string $dia, int $refeicao, int $posicao, string $ficha, int $motivo): string
    {
        return $this->operation($request, function (Connection $db, User $actor, callable $check) use ($escola, $versao, $dia, $refeicao, $posicao, $ficha, $motivo): string {
            $this->uuid($ficha);
            $slot = $this->effectiveSlot($db, $escola, $versao, $dia, $refeicao);
            if ($dia < $this->today() || isset(self::MOTIVOS[$motivo]) === false || $posicao < 1 || $posicao > count($slot['recipes'])
                || $slot['recipes'][$posicao - 1] === strtolower($ficha)
                || $db->table(self::RECIPES)->where('id', $ficha)->where('status', 'published')->exists() === false) {
                $this->reject('excecao_invalida');
            }
            $scope = $this->mealScope($escola, $versao, $dia, $refeicao);
            if ($db->table(self::SERVED)->where($scope)->exists() || $db->table(self::EXCEPTIONS)->where($scope)->where('position', $posicao)->exists()) {
                $this->reject('excecao_ou_servico_ja_registrado');
            }

            return $this->insert($db, self::EXCEPTIONS, [...$scope, 'position' => $posicao, 'replacement_recipe_id' => $ficha, 'reason_code' => $motivo], $actor, $check, 'exception_recorded');
        }, true, $escola, true);
    }

    /** Confirmação humana das preparações efetivamente servidas, não de quantidade. */
    public function confirmarVersaoServida(Request $request, string $escola, string $versao, string $dia, int $refeicao, array $fichasConfirmadas): string
    {
        return $this->operation($request, function (Connection $db, User $actor, callable $check) use ($escola, $versao, $dia, $refeicao, $fichasConfirmadas): string {
            $slot = $this->effectiveSlot($db, $escola, $versao, $dia, $refeicao);
            if ($dia > $this->today()) {
                $this->reject('servico_futuro');
            }
            $scope = $this->mealScope($escola, $versao, $dia, $refeicao);
            $planned = $this->resolvedRecipes($db, $scope, $slot['recipes']);
            if ($fichasConfirmadas !== array_column($planned, 'recipe_id')) {
                $this->reject('confirmacao_diverge_da_oferta');
            }
            $existing = $db->table(self::SERVED)->where($scope)->first(['id', 'served_recipes']);
            if ($existing !== null) {
                return $existing->id;
            }

            return $this->insert($db, self::SERVED, $scope, $actor, $check, 'served_version_confirmed');
        });
    }

    /** Fonte para impressão futura (#242), sem alterar impressão ou registros legados. */
    public function consultarDia(Request $request, string $ano, int $categoria, string $dia, ?string $escola = null): array
    {
        return $this->operation($request, function (Connection $db, User $actor, callable $check) use ($ano, $categoria, $dia, $escola): array {
            $this->uuid($ano);
            $this->date($dia);
            $year = $this->year($db, $ano, false);
            if (isset(self::CATEGORIAS[$categoria]) === false || $dia < $year->start_date || $dia > $year->end_date) {
                $this->reject('periodo_cardapio_invalido');
            }
            if ($escola !== null) {
                $this->school($db, $escola);
            }
            $menu = $this->effectiveMenu($db, $ano, $categoria, $dia);
            $rows = [];
            if ($menu !== null) {
                foreach ($this->decode($menu->slots) as $slot) {
                    if ($slot['day'] !== $dia) {
                        continue;
                    }
                    $scope = $escola === null ? null : $this->mealScope($escola, $menu->id, $dia, $slot['meal']);
                    $served = $scope === null ? null : $db->table(self::SERVED)->where($scope)->first(['id', 'served_recipes']);
                    $recipes = $scope === null ? $this->resolvedRecipes($db, [], $slot['recipes']) : $this->resolvedRecipes($db, $scope, $slot['recipes']);
                    $snapshot = $served === null ? null : $this->decode($served->served_recipes);
                    $rows[] = [
                        'meal_code' => $slot['meal'], 'previsto' => $this->recipeDetails($db, $recipes),
                        'servido' => $snapshot === null ? null : $this->recipeDetails($db, $snapshot),
                        'confirmacao_id' => $served?->id,
                    ];
                }
            }
            $check();
            $this->audit('day_viewed', $menu?->id, ['school_year_id' => $ano, 'category_code' => $categoria, 'school_id' => $escola, 'service_on' => $dia, 'item_count' => count($rows)], $actor);

            return ['menu_version_id' => $menu?->id, 'categoria' => $categoria, 'dia' => $dia, 'refeicoes' => $rows];
        }, false, $escola);
    }

    /** Estado substituído é derivado; nunca modificar a publicação histórica. */
    public function consultarVersoes(Request $request, string $serie, bool $ficha = false): array
    {
        return $this->operation($request, function (Connection $db, User $actor, callable $check) use ($serie, $ficha): array {
            $this->uuid($serie);
            $table = $ficha ? self::RECIPES : self::MENUS;
            $rows = $db->table($table)->where('series_id', $serie)->orderBy('revision')->get();
            $lastPublication = $rows->where('status', 'published')->last()?->id;
            $result = $rows->map(function (object $row) use ($lastPublication, $ficha): array {
                $data = (array) $row;
                unset($data['recorded_by']);
                $data['estado'] = $row->status === 'draft' ? 'rascunho' : ($row->id === $lastPublication ? 'publicado' : 'substituido');
                $key = $ficha ? 'ingredients' : 'slots';
                $data[$key] = $this->decode($data[$key]);

                return $data;
            })->all();
            $check();
            $this->audit('versions_viewed', $serie, ['series_id' => $serie, 'item_count' => count($result)], $actor);

            return $result;
        });
    }

    private function recipeDetails(Connection $db, array $items): array
    {
        $result = [];
        foreach ($items as $item) {
            $recipe = $db->table(self::RECIPES)->where('id', $item['recipe_id'])->where('status', 'published')->first(['id', 'name', 'revision']);
            abort_if($recipe === null, 409);
            $result[] = [...$item, 'name' => $recipe->name, 'revision' => (int) $recipe->revision];
        }

        return $result;
    }

    private function resolvedRecipes(Connection $db, array $scope, array $ids): array
    {
        $exceptions = $scope === [] ? collect() : $db->table(self::EXCEPTIONS)->where($scope)->get(['id', 'position', 'replacement_recipe_id'])->keyBy('position');
        $rows = [];
        foreach ($ids as $index => $id) {
            $exception = $exceptions->get($index + 1);
            $rows[] = ['position' => $index + 1, 'recipe_id' => $exception?->replacement_recipe_id ?? $id, 'exception_id' => $exception?->id];
        }

        return $rows;
    }

    private function mealScope(string $school, string $version, string $day, int $meal): array
    {
        return ['school_id' => $school, 'menu_version_id' => $version, 'service_on' => $day, 'meal_code' => $meal];
    }

    private function effectiveSlot(Connection $db, string $school, string $version, string $day, int $meal): array
    {
        $this->uuid($version);
        $this->date($day);
        $this->school($db, $school);
        $menu = $db->table(self::MENUS)->where('id', $version)->where('status', 'published')->first();
        if ($menu === null || $this->effectiveMenu($db, $menu->school_year_id, (int) $menu->category_code, $day)?->id !== $version) {
            $this->reject('versao_central_indisponivel');
        }
        $year = $this->year($db, $menu->school_year_id, true);
        if ($day < $year->start_date || $day > $year->end_date) {
            $this->reject('periodo_cardapio_invalido');
        }
        foreach ($this->decode($menu->slots) as $slot) {
            if ($slot['day'] === $day && $slot['meal'] === $meal) {
                return $slot;
            }
        }
        $this->reject('refeicao_sem_oferta');
    }

    private function effectiveMenu(Connection $db, string $year, int $category, string $day): ?object
    {
        return $db->table(self::MENUS)->where('school_year_id', $year)->where('category_code', $category)
            ->where('status', 'published')->where('valid_from', '<=', $day)->where('valid_until', '>', $day)
            ->orderByDesc('valid_from')->orderByDesc('revision')->first();
    }

    private function year(Connection $db, string $id, bool $write): object
    {
        $year = $db->table('school_years')->where('id', $id)->whereNull('deleted_at')->sharedLock()->first(['id', 'start_date', 'end_date', 'status']);
        if ($year === null || $year->start_date === null || $year->end_date === null || ($write && $year->status === 'completed')) {
            $this->reject('ano_letivo_indisponivel');
        }

        return $year;
    }

    private function school(Connection $db, string $id): void
    {
        $this->uuid($id);
        abort_unless($db->table('schools')->where('id', $id)->where('status', 'active')->whereNull('deleted_at')->exists(), 404);
    }

    private function head(Connection $db, string $table, ?string $id): ?object
    {
        if ($id === null) {
            return null;
        }
        $this->uuid($id);
        $row = $db->table($table)->where('id', $id)->first();
        abort_if($row === null, 404);
        if ($db->table($table)->where('series_id', $row->series_id)->orderByDesc('revision')->value('id') !== $id) {
            $this->reject('versao_desatualizada');
        }

        return $row;
    }

    private function version(Connection $db, string $table, ?object $head, array $content, User $actor, callable $check, string $action): string
    {
        $id = Str::uuid()->toString();
        $revision = (int) ($head?->revision ?? 0) + 1;
        if ($revision > 2147483647) {
            $this->reject('limite_versoes');
        }

        return $this->insert($db, $table, [
            'id' => $id, 'series_id' => $head?->series_id ?? $id, 'revision' => $revision, 'previous_version_id' => $head?->id, ...$content,
        ], $actor, $check, $action);
    }

    private function insert(Connection $db, string $table, array $row, User $actor, callable $check, string $action): string
    {
        $row['id'] ??= Str::uuid()->toString();
        $row['recorded_by'] = $actor->id;
        $check();
        $db->table($table)->insert($row);
        $this->audit($action, $row['id'], array_intersect_key($row, array_flip([
            'id', 'series_id', 'revision', 'status', 'school_year_id', 'category_code', 'valid_from', 'valid_until', 'school_id', 'menu_version_id', 'service_on', 'meal_code',
        ])), $actor);

        return $row['id'];
    }

    private function operation(Request $request, callable $callback, bool $technical = true, ?string $schoolId = null, bool $localException = false): mixed
    {
        [$municipality, $actor] = $this->identity($request);
        $db = DB::connection('tenant');
        try {
            return $db->transaction(function () use ($db, $request, $municipality, $actor, $callback, $technical, $schoolId, $localException): mixed {
                $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [AtribuicaoNutricionistaService::LOCK_KEY]);
                $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [self::LOCK_KEY]);
                $db->table(AtribuicaoNutricionistaService::TABLE)->where('assignment_type', 1)->orderBy('id')->sharedLock()->get(['id']);
                $check = function () use ($db, $request, $municipality, $actor, $technical, $schoolId, $localException): void {
                    [$fresh, $user] = $this->identity($request);
                    abort_unless($fresh->id === $municipality->id && $fresh->db_key === $municipality->db_key && $user->id === $actor->id, 403);
                    if (Gate::forUser($user)->allows('managePnaeMealCatalog', [School::class, $fresh])
                        && app(AutoridadeTecnicaPnae::class)->canManageCatalog($db, $user, $this->today())) {
                        return;
                    }
                    if ($localException && $schoolId !== null && $this->canManageLocalException($fresh, $user, $schoolId)) {
                        return;
                    }
                    if ($technical) {
                        $this->reject('cardapio_sem_autoridade_tecnica');
                    }
                    if ($schoolId === null) {
                        if (app(AutoridadeTecnicaPnae::class)->hasIdentity($user, $fresh)
                            && app(AutoridadeTecnicaPnae::class)->canConfirm($db, $fresh, $user, $this->today())) {
                            return;
                        }
                        Gate::forUser($user)->authorize('viewNetworkPanel', [School::class, $fresh]);
                    } else {
                        $this->uuid($schoolId);
                        $school = School::query()->where('status', 'active')->findOrFail($schoolId);
                        abort_unless(Gate::forUser($user)->allows('manageStudents', [$school, $fresh])
                            || app(CozinhaAccess::class)->mayRead($user, $fresh, $schoolId), 403);
                    }
                };
                $check();
                $result = $callback($db, $actor, $check);
                $check();

                return $result;
            }, 3);
        } catch (QueryException $exception) {
            // Não devolver SQL com nomes de gêneros ou modo de preparo.
            if (in_array((string) $exception->getCode(), ['23514', '23505', '23503', '22P02', '22007', '22008'], true)) {
                $this->reject('cardapio_fato_incompativel');
            }
            throw $exception;
        }
    }

    /** Direção da própria escola, sem delegar publicação ou validação técnica. */
    public function canManageLocalException(Municipality $municipality, User $actor, string $schoolId, ?School $carregada = null): bool
    {
        if ($actor->status !== 'active' || $municipality->status !== 'active' || Str::isUuid($schoolId) === false) {
            return false;
        }
        // Reaproveita a unidade já lida na mesma requisição, sem afrouxar a situação ativa.
        $school = $carregada !== null && $carregada->id === $schoolId && $carregada->status === 'active'
            ? $carregada : School::query()->where('status', 'active')->find($schoolId);
        if ($school === null || Gate::forUser($actor)->allows('manageStudents', [$school, $municipality]) === false) {
            return false;
        }

        return DB::connection('platform')->table('memberships as m')->join('school_scopes as s', 's.membership_id', '=', 'm.id')
            ->where('m.user_id', $actor->id)->where('m.municipality_id', $municipality->id)
            ->where('m.status', 'active')->where('m.role', 'school_director')->where('s.school_id', $schoolId)->exists();
    }

    private function identity(Request $request): array
    {
        $context = app(TenantContext::class)->current();
        $municipality = $context?->fresh();
        $actor = $request->user()?->fresh();
        abort_unless($municipality instanceof Municipality && $municipality->status === 'active'
            && $municipality->db_key === $context->db_key
            && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $actor instanceof User && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);

        return [$municipality, $actor];
    }

    private function audit(string $action, ?string $id, array $metadata, User $actor): void
    {
        app(AuditTrail::class)->record('tenant', self::AUDIT_TYPE.'.'.$action, self::AUDIT_TYPE, $id, null, $metadata, userId: $actor->id);
    }

    private function decode(string $json): array
    {
        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    private function text(string $value, int $min, int $max): void
    {
        if (mb_check_encoding($value, 'UTF-8') === false || mb_strlen($value, 'UTF-8') < $min || mb_strlen($value, 'UTF-8') > $max
            || preg_match('/\A[\s\p{Z}]|[\s\p{Z}]\z|\p{Cc}|\p{Zl}|\p{Zp}/u', $value) !== 0) {
            $this->reject('texto_cardapio_invalido');
        }
    }

    private function uuid(string $id): void
    {
        abort_unless(Str::isUuid($id), 404);
    }

    private function date(string $day): void
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $day, $parts) !== 1
            || checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) === false) {
            $this->reject('data_invalida');
        }
    }

    private function today(): string
    {
        return today('America/Sao_Paulo')->toDateString();
    }

    private function reject(string $reason): never
    {
        throw ValidationException::withMessages(['cardapio_versionado' => $reason]);
    }
}
