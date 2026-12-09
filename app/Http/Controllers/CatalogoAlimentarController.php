<?php

namespace App\Http\Controllers;

use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\AlimentacaoEscolar\AutoridadeTecnicaPnae;
use App\AlimentacaoEscolar\CatalogoOrientacaoAlimentarService;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class CatalogoAlimentarController extends Controller
{
    private const ACTIONS = [
        1 => 'Evitar',
        2 => 'Substituição aprovada',
        3 => 'Prevenção de contato cruzado',
        4 => 'Consistência ou textura',
    ];

    private const REASONS = [
        'versao_catalogo_indisponivel' => 'A versão selecionada não está disponível para esta operação.',
        'limite_versoes_catalogo' => 'O limite de versões foi atingido.',
        'versao_catalogo_publicada' => 'A versão publicada é somente para consulta.',
        'codigo_catalogo_invalido' => 'Informe um código válido para o item.',
        'tipo_acao_catalogo_invalido' => 'Selecione um tipo de ação válido.',
        'rotulo_operacional_invalido' => 'Informe uma orientação operacional válida, de 3 a 120 caracteres.',
        'codigo_catalogo_divergente' => 'Este código já está associado a outro item da versão.',
        'catalogo_sem_itens' => 'Inclua pelo menos um item antes de publicar.',
        'catalogo_sem_autoridade_tecnica_configurada' => 'Somente a responsável técnica vigente pode administrar o catálogo.',
        'versao_catalogo_invalida' => 'Informe uma versão válida.',
    ];

    public function portal(Request $request, string $municipio): Response|RedirectResponse
    {
        $this->identity($request);
        abort_unless($request->query() === [], 422);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }

        return $this->read($request, false, fn (Connection $db, Municipality $municipality, bool $canManage): Response => response()->view(
            'alimentacao.nutricionista-portal', $this->viewData($municipality, $canManage) + [
                'canConfirmOrientations' => app(AutoridadeTecnicaPnae::class)->canConfirm($db, $municipality, $request->user()->fresh(), today('America/Sao_Paulo')->toDateString()),
            ],
        ));
    }

    public function index(Request $request, string $municipio): Response|RedirectResponse
    {
        $this->identity($request);
        abort_unless(array_diff(array_keys($request->query()), ['page']) === [], 422);
        $validator = Validator::make($request->query(), ['page' => ['sometimes', 'integer', 'between:1,100000']]);
        abort_if($validator->fails(), 422);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }

        return $this->read($request, true, function (Connection $db, Municipality $municipality) use ($validator): Response {
            $versions = $db->table(CatalogoOrientacaoAlimentarService::VERSIONS.' as version')
                ->select(['version.catalog_version', 'version.status'])
                ->selectSub($db->table(CatalogoOrientacaoAlimentarService::ITEMS.' as item')
                    ->whereColumn('item.catalog_version', 'version.catalog_version')->selectRaw('count(*)'), 'item_count')
                ->orderByDesc('version.catalog_version')->paginate(20, ['*'], 'page', (int) ($validator->validated()['page'] ?? 1));
            $latest = $db->table(CatalogoOrientacaoAlimentarService::VERSIONS)->where('status', 'published')->max('catalog_version');

            return response()->view('alimentacao.catalogo-orientacoes', [
                ...$this->viewData($municipality, true), 'versions' => $versions, 'latest' => $latest,
            ]);
        });
    }

    public function show(Request $request, string $municipio, string $versao): Response|RedirectResponse
    {
        $this->identity($request);
        abort_unless($request->query() === [], 422);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }

        return $this->read($request, true, function (Connection $db, Municipality $municipality) use ($versao): Response {
            $version = $db->table(CatalogoOrientacaoAlimentarService::VERSIONS)->where('catalog_version', $this->version($versao))
                ->first(['catalog_version', 'status']);
            abort_if($version === null, 404);
            $items = $db->table(CatalogoOrientacaoAlimentarService::ITEMS)->where('catalog_version', $version->catalog_version)
                ->orderBy('code')->get(['code', 'action_kind', 'operational_label']);

            return response()->view('alimentacao.catalogo-versao', [
                ...$this->viewData($municipality, true), 'version' => $version, 'items' => $items, 'actions' => self::ACTIONS,
            ]);
        });
    }

    public function create(Request $request, string $municipio, CatalogoOrientacaoAlimentarService $service): RedirectResponse
    {
        if (($challenge = $this->prepareWrite($request)) !== null) {
            return $challenge;
        }
        $validator = Validator::make($request->only('copiar'), ['copiar' => ['nullable', 'integer', 'between:1,2147483647']]);
        if ($validator->fails()) {
            return $this->refused($municipio, 'Selecione uma versão válida para copiar.');
        }
        $source = $validator->validated()['copiar'] ?? null;
        try {
            $version = $service->criarRascunho($request, $source === null ? null : (int) $source);
        } catch (ValidationException $exception) {
            return $this->serviceRefusal($municipio, $exception);
        }

        return $this->destination($municipio, $version)->with('status', 'Rascunho criado.');
    }

    public function item(Request $request, string $municipio, string $versao, CatalogoOrientacaoAlimentarService $service): RedirectResponse
    {
        if (($challenge = $this->prepareWrite($request)) !== null) {
            return $challenge;
        }
        $version = $this->version($versao);
        $validator = Validator::make($request->only(['codigo', 'acao', 'rotulo']), [
            'codigo' => ['required', 'integer', 'between:1,2147483647'],
            'acao' => ['required', 'integer', 'in:1,2,3,4'],
            'rotulo' => ['required', 'string', 'min:3', 'max:120'],
        ]);
        if ($validator->fails()) {
            return $this->refused($municipio, 'Confira o código, o tipo de ação e a orientação operacional.', $version);
        }
        $data = $validator->validated();
        try {
            $service->incluirItem($request, $version, (int) $data['codigo'], (int) $data['acao'], $data['rotulo']);
        } catch (ValidationException $exception) {
            return $this->serviceRefusal($municipio, $exception, $version);
        }

        return $this->destination($municipio, $version)->with('status', 'Item incluído.');
    }

    public function publish(Request $request, string $municipio, string $versao, CatalogoOrientacaoAlimentarService $service): RedirectResponse
    {
        if (($challenge = $this->prepareWrite($request)) !== null) {
            return $challenge;
        }
        $version = $this->version($versao);
        if (Validator::make($request->only('confirmacao'), ['confirmacao' => ['accepted']])->fails()) {
            return $this->refused($municipio, 'Confirme a publicação da versão.', $version);
        }
        try {
            $service->publicar($request, $version);
        } catch (ValidationException $exception) {
            return $this->serviceRefusal($municipio, $exception, $version);
        }

        return $this->destination($municipio, $version)->with('status', 'Versão publicada.');
    }

    private function identity(Request $request): array
    {
        $context = app(TenantContext::class)->current();
        $municipality = $context?->fresh();
        $actor = $request->user()?->fresh();
        abort_unless($municipality instanceof Municipality && $municipality->status === 'active'
            && $municipality->db_key === $context->db_key
            && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $actor instanceof User, 403);
        Gate::forUser($actor)->authorize('managePnaeMealCatalog', [School::class, $municipality]);

        return [$municipality, $actor];
    }

    private function challenge(Request $request): ?RedirectResponse
    {
        $actor = $request->user()?->fresh();
        $twoFactor = app(TwoFactorSession::class);
        if ($actor instanceof User && $twoFactor->isRecentlyVerifiedWithoutBypass($request, $actor)) {
            return null;
        }
        $twoFactor->rememberDestination($request, 'Confirme o segundo fator novamente. Nenhum formulário será reenviado automaticamente.');

        return redirect()->route('two-factor.challenge');
    }

    // Mesma trava PNAE das escritas. Autoridade antes de carregar qualquer
    // catálogo, e novamente antes de entregar o HTML. Não consultar credenciais.
    private function read(Request $request, bool $required, callable $callback): mixed
    {
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $request, $required, $callback): mixed {
            $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [AtribuicaoNutricionistaService::LOCK_KEY]);
            $check = function () use ($db, $request): array {
                [$municipality, $actor] = $this->identity($request);
                abort_unless(app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);
                $allowed = app(AutoridadeTecnicaPnae::class)->canManageCatalog($db, $actor, today('America/Sao_Paulo')->toDateString());

                return [$municipality, $allowed];
            };
            [$municipality, $allowed] = $check();
            abort_if($required && ! $allowed, 403);
            $response = $callback($db, $municipality, $allowed);
            [$current, $stillAllowed] = $check();
            abort_unless($municipality->id === $current->id && $municipality->db_key === $current->db_key && $allowed === $stillAllowed, 403);

            return $response;
        });
    }

    private function prepareWrite(Request $request): ?RedirectResponse
    {
        $this->identity($request);
        abort_unless($request->query() === [], 422);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }
        $this->read($request, true, fn () => null);

        return null;
    }

    private function version(string $value): int
    {
        abort_unless(preg_match('/\A[1-9][0-9]{0,9}\z/D', $value) === 1 && (int) $value <= 2147483647, 404);

        return (int) $value;
    }

    private function viewData(Municipality $municipality, bool $canManage): array
    {
        return [
            'municipality' => $municipality, 'areaNutricionista' => true,
            'canManageCatalog' => $canManage, 'ocultarVoltar' => true,
        ];
    }

    private function destination(string $municipio, ?int $version = null): RedirectResponse
    {
        $params = ['municipio' => $municipio];

        return $version === null
            ? redirect()->route('meals.catalog.index', $params, 303)
            : redirect()->route('meals.catalog.show', [...$params, 'versao' => $version], 303);
    }

    private function refused(string $municipio, string $message, ?int $version = null): RedirectResponse
    {
        return $this->destination($municipio, $version)->withErrors(['catalogo' => $message]);
    }

    private function serviceRefusal(string $municipio, ValidationException $exception, ?int $version = null): RedirectResponse
    {
        $reason = $exception->errors()['catalogo_orientacao'][0] ?? '';
        if ($reason === 'catalogo_sem_autoridade_tecnica_configurada') {
            return redirect()->route('meals.nutritionist.index', ['municipio' => $municipio], 303)
                ->withErrors(['catalogo' => self::REASONS[$reason]]);
        }
        if (in_array($reason, ['versao_catalogo_indisponivel', 'versao_catalogo_invalida'], true)) {
            $version = null;
        }

        return $this->refused($municipio, self::REASONS[$reason] ?? 'Não foi possível concluir a operação. Confira os dados.', $version);
    }
}
