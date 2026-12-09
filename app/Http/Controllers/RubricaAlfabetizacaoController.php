<?php

namespace App\Http\Controllers;

use App\Alfabetizacao\RubricaAlfabetizacaoService;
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

final class RubricaAlfabetizacaoController extends Controller
{
    private const DOMINIOS = [1 => 'Escrita', 2 => 'Leitura'];

    private const ROTULO = 'Rubrica pedagógica interna provisória da rede municipal. Não equivale ao ICA nem ao Saeb.';

    private const REASONS = [
        'rubrica_origem_nao_publicada' => 'Somente uma versão publicada pode servir de origem para a cópia.',
        'limite_versoes_rubrica' => 'O limite de versões foi atingido.',
        'rubrica_publicada' => 'A versão publicada é somente para consulta.',
        'dominio_ou_codigo_invalido' => 'Informe um domínio e código válidos.',
        'texto_rubrica_invalido' => 'Informe rótulo de 3 a 80 e descrição de 3 a 500 caracteres, sem quebras de linha ou espaços nas extremidades.',
        'rotulo_nao_observado_invalido' => 'O código 0 deve ter o rótulo exato Não observado, reservado exclusivamente a esse código.',
        'nivel_rubrica_divergente' => 'O código já possui outro nível imutável neste domínio. Crie outro rascunho para redefini-lo.',
        'rubrica_incompleta' => 'Inclua o código 0 e pelo menos um código positivo em cada domínio antes de publicar.',
    ];

    public function index(Request $request, string $municipio): Response|RedirectResponse
    {
        $this->identity($request);
        abort_unless(array_diff(array_keys($request->query()), ['page']) === [], 422);
        $validator = Validator::make($request->query(), ['page' => ['sometimes', 'integer', 'between:1,100000']]);
        abort_if($validator->fails(), 422);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }

        return $this->read($request, function (Connection $db, Municipality $municipality) use ($validator): Response {
            $versions = $db->table(RubricaAlfabetizacaoService::VERSIONS.' as v')
                ->select('v.id', 'v.version', 'v.status')
                ->selectSub($db->table(RubricaAlfabetizacaoService::LEVELS.' as l')->whereColumn('l.rubric_version_id', 'v.id')
                    ->where('l.domain_code', 1)->selectRaw('count(*)'), 'writing_count')
                ->selectSub($db->table(RubricaAlfabetizacaoService::LEVELS.' as l')->whereColumn('l.rubric_version_id', 'v.id')
                    ->where('l.domain_code', 2)->selectRaw('count(*)'), 'reading_count')
                ->orderByDesc('v.version')->paginate(20, ['*'], 'page', (int) ($validator->validated()['page'] ?? 1));
            $latest = $db->table(RubricaAlfabetizacaoService::VERSIONS)->where('status', 'published')->max('version');
            $published = $db->table(RubricaAlfabetizacaoService::VERSIONS)->where('status', 'published')
                ->orderByDesc('version')->get(['id', 'version']);

            return response()->view('alfabetizacao.rubricas-index', [
                'municipality' => $municipality, 'rotulo' => self::ROTULO, 'versions' => $versions,
                'latest' => $latest, 'published' => $published,
            ]);
        });
    }

    public function show(Request $request, string $municipio, string $versao): Response|RedirectResponse
    {
        $this->identity($request);
        abort_unless(array_diff(array_keys($request->query()), ['imprimir']) === [], 422);
        $validator = Validator::make($request->query(), ['imprimir' => ['sometimes', 'boolean']]);
        abort_if($validator->fails(), 422);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }

        return $this->read($request, function (Connection $db, Municipality $municipality) use ($request, $versao): Response {
            $version = $db->table(RubricaAlfabetizacaoService::VERSIONS)->where('id', $versao)->first(['id', 'version', 'status']);
            abort_if($version === null, 404);
            $imprimir = $request->boolean('imprimir');
            abort_if($imprimir && $version->status !== 'published', 422);
            $levels = $db->table(RubricaAlfabetizacaoService::LEVELS)->where('rubric_version_id', $version->id)
                ->orderBy('domain_code')->orderBy('level_code')->get(['domain_code', 'level_code', 'label', 'description'])->groupBy('domain_code');
            $completa = true;
            foreach (array_keys(self::DOMINIOS) as $dominio) {
                $codes = $levels->get($dominio, collect())->pluck('level_code')->map(fn ($code): int => (int) $code);
                $completa = $completa && $codes->containsStrict(0) && $codes->contains(fn (int $code): bool => $code > 0);
            }

            return response()->view($imprimir ? 'alfabetizacao.rubrica-print' : 'alfabetizacao.rubrica-show', [
                'municipality' => $municipality, 'rotulo' => self::ROTULO, 'version' => $version,
                'levels' => $levels, 'dominios' => self::DOMINIOS, 'completa' => $completa,
            ]);
        });
    }

    public function create(Request $request, string $municipio, RubricaAlfabetizacaoService $service): RedirectResponse
    {
        if (($challenge = $this->prepareWrite($request)) !== null) {
            return $challenge;
        }
        $validator = Validator::make($request->only('copiar'), ['copiar' => ['nullable', 'uuid']]);
        if ($validator->fails()) {
            return $this->refused($municipio, 'Selecione uma versão publicada válida para copiar.');
        }
        try {
            $id = $service->criarRascunho($request, $validator->validated()['copiar'] ?? null);
        } catch (ValidationException $exception) {
            return $this->serviceRefusal($municipio, $exception);
        }

        return $this->destination($municipio, $id)->with('status', 'Rascunho criado.');
    }

    public function level(Request $request, string $municipio, string $versao, RubricaAlfabetizacaoService $service): RedirectResponse
    {
        if (($challenge = $this->prepareWrite($request)) !== null) {
            return $challenge;
        }
        $validator = Validator::make($request->only(['dominio', 'codigo', 'rotulo', 'descricao']), [
            'dominio' => ['required', 'integer', 'in:1,2'],
            'codigo' => ['required', 'integer', 'between:0,32767'],
            'rotulo' => ['required', 'string', 'min:3', 'max:80'],
            'descricao' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        if ($validator->fails()) {
            return $this->refused($municipio, 'Confira domínio, código, rótulo e descrição do nível.', $versao);
        }
        $data = $validator->validated();
        try {
            $service->incluirNivel($request, $versao, (int) $data['dominio'], (int) $data['codigo'], $data['rotulo'], $data['descricao']);
        } catch (ValidationException $exception) {
            return $this->serviceRefusal($municipio, $exception, $versao);
        }

        return $this->destination($municipio, $versao)->with('status', 'Nível registrado.');
    }

    public function publish(Request $request, string $municipio, string $versao, RubricaAlfabetizacaoService $service): RedirectResponse
    {
        if (($challenge = $this->prepareWrite($request)) !== null) {
            return $challenge;
        }
        if (Validator::make($request->only('confirmacao'), ['confirmacao' => ['accepted']])->fails()) {
            return $this->refused($municipio, 'Confirme expressamente a publicação da rubrica.', $versao);
        }
        try {
            $service->publicar($request, $versao);
        } catch (ValidationException $exception) {
            return $this->serviceRefusal($municipio, $exception, $versao);
        }

        return $this->destination($municipio, $versao)->with('status', 'Rubrica publicada.');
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
        Gate::forUser($actor)->authorize('publishLiteracyRubric', [School::class, $municipality]);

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

    private function read(Request $request, callable $callback): Response
    {
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $request, $callback): Response {
            $db->selectOne('SELECT pg_advisory_xact_lock_shared(CAST(? AS bigint))', [RubricaAlfabetizacaoService::LOCK_KEY]);
            [$municipality, $actor] = $this->identity($request);
            abort_unless(app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);
            $response = $callback($db, $municipality);
            [$current, $fresh] = $this->identity($request);
            abort_unless($current->id === $municipality->id && $current->db_key === $municipality->db_key
                && $fresh->id === $actor->id && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $fresh), 403);

            return $response;
        });
    }

    private function prepareWrite(Request $request): ?RedirectResponse
    {
        $this->identity($request);
        abort_unless($request->query() === [], 422);

        return $this->challenge($request);
    }

    private function destination(string $municipio, ?string $id = null): RedirectResponse
    {
        return $id === null
            ? redirect()->route('literacy.rubrics.index', ['municipio' => $municipio], 303)
            : redirect()->route('literacy.rubrics.show', ['municipio' => $municipio, 'versao' => $id], 303);
    }

    private function refused(string $municipio, string $message, ?string $id = null): RedirectResponse
    {
        return $this->destination($municipio, $id)->withErrors(['rubrica_alfabetizacao' => $message]);
    }

    private function serviceRefusal(string $municipio, ValidationException $exception, ?string $id = null): RedirectResponse
    {
        $reason = $exception->errors()['rubrica_alfabetizacao'][0] ?? '';

        return $this->refused($municipio, self::REASONS[$reason] ?? 'Não foi possível realizar a operação. Consulte a versão novamente.', $id);
    }
}
