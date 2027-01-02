<?php

namespace App\Http\Controllers;

use App\Accounts\AdministracaoDeContas;
use App\Accounts\PapeisDeAcesso;
use App\Audit\AuditTrail;
use App\Models\Tenant\School;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * E15: contas e papéis da Prefeitura, pela gestão municipal (papéis fixos,
 * escopo por escola). Sem e-mail configurado, o link de acesso aparece uma
 * vez na tela para ser entregue à pessoa.
 */
final class UserAdministrationController extends Controller
{
    public function index(Request $request): Response
    {
        [$municipality, , $autoridade] = $this->autorizar($request);
        $filtros = $request->validate([
            'busca' => ['nullable', 'string', 'max:120'],
            'papel' => ['nullable', Rule::in([...array_keys(PapeisDeAcesso::ATRIBUIVEIS), ...array_keys(PapeisDeAcesso::SOMENTE_CONSULTA)])],
            'escola' => ['nullable', 'uuid'],
            'situacao' => ['nullable', Rule::in(['ativos', 'inativos'])],
        ]);
        $busca = Str::of($filtros['busca'] ?? '')->ascii()->lower()->squish()->value();
        $admin = app(AdministracaoDeContas::class);
        $contas = $admin->contas($municipality)->filter(fn (object $linha): bool => $admin->visivel($linha, $autoridade))->filter(function (object $linha) use ($filtros, $busca): bool {
            $texto = Str::of($linha->user->name.' '.$linha->user->email)->ascii()->lower()->value();
            $papeis = collect($linha->papeis);
            $ativos = $papeis->where('ativo', true);

            return ($busca === '' || str_contains($texto, $busca))
                && (! isset($filtros['papel']) || $papeis->contains('papel', $filtros['papel']))
                && (! isset($filtros['escola']) || $papeis->contains(fn (array $p): bool => in_array($filtros['escola'], $p['escolas'], true)))
                && (! isset($filtros['situacao']) || ($filtros['situacao'] === 'ativos' ? $ativos->isNotEmpty() : $ativos->isEmpty()));
        })->values();

        return $this->privado(response()->view('accounts.index', [
            'municipality' => $municipality, 'contas' => $contas, 'filtros' => $filtros,
            'escolas' => $this->escolas($autoridade), 'papeis' => PapeisDeAcesso::ATRIBUIVEIS + array_map(fn (string $r): array => [$r, 'tecnico', ''], PapeisDeAcesso::SOMENTE_CONSULTA),
            'autoridade' => $autoridade, 'todasEscolas' => $this->escolas(),
        ]));
    }

    public function create(Request $request): Response
    {
        [$municipality, , $autoridade] = $this->autorizar($request);

        return $this->privado(response()->view('accounts.form', [
            'municipality' => $municipality, 'conta' => null, 'papeisAtuais' => [], 'escolas' => $this->escolas($autoridade), 'exclusiva' => true,
            'autoridade' => $autoridade, 'cuida' => true, 'todasEscolas' => $this->escolas(),
        ]));
    }

    public function store(Request $request): RedirectResponse
    {
        [$municipality, $actor, $autoridade] = $this->autorizar($request);
        $dados = $request->validate([
            'nome' => ['required', 'string', 'min:3', 'max:160'],
            'email' => ['required', 'string', 'email:rfc', 'max:160'],
            ...$this->regrasPapeis(),
        ]);
        $papeis = $this->papeisDoFormulario($dados);
        if (collect($papeis)->only($autoridade['papeis'])->where('ativo', true)->isEmpty()) {
            throw ValidationException::withMessages(['papeis' => 'Marque ao menos um papel para a conta nova.']);
        }
        $admin = app(AdministracaoDeContas::class);
        $user = DB::connection('platform')->transaction(function () use ($admin, $actor, $municipality, $dados, $papeis, $autoridade): User {
            $user = $admin->criar($actor, $municipality, Str::squish($dados['nome']), mb_strtolower(trim($dados['email'])));
            $admin->salvarPapeis($actor, $municipality, $user, $papeis, $this->escolas()->pluck('id')->all(), $autoridade);

            return $user;
        });

        return redirect()->route('accounts.edit', ['municipio' => $municipality->slug, 'usuario' => $user->id])
            ->with('status', 'Conta salva. Gere o link de primeiro acesso e entregue à pessoa.');
    }

    public function edit(Request $request, string $municipio, string $usuario): Response
    {
        [$municipality, , $autoridade] = $this->autorizar($request);
        $linha = $this->conta($municipality, $usuario, $autoridade);
        $admin = app(AdministracaoDeContas::class);

        return $this->privado(response()->view('accounts.form', [
            'municipality' => $municipality, 'conta' => $linha->user, 'papeisAtuais' => collect($linha->papeis)->keyBy('papel')->all(),
            'escolas' => $this->escolas($autoridade), 'exclusiva' => $admin->exclusiva($linha->user, $municipality),
            'autoridade' => $autoridade, 'cuida' => $admin->cuidaDaConta($linha, $autoridade), 'todasEscolas' => $this->escolas(),
        ]));
    }

    public function update(Request $request, string $municipio, string $usuario): RedirectResponse
    {
        [$municipality, $actor, $autoridade] = $this->autorizar($request);
        $linha = $this->conta($municipality, $usuario, $autoridade);
        $dados = $request->validate(['nome' => ['required', 'string', 'min:3', 'max:160'], ...$this->regrasPapeis()]);
        $admin = app(AdministracaoDeContas::class);
        if ($admin->cuidaDaConta($linha, $autoridade)) {
            $admin->renomear($actor, $municipality, $linha->user, Str::squish($dados['nome']));
        }
        $mudancas = $admin->salvarPapeis($actor, $municipality, $linha->user, $this->papeisDoFormulario($dados), $this->escolas()->pluck('id')->all(), $autoridade);

        return redirect()->route('accounts.edit', ['municipio' => $municipality->slug, 'usuario' => $linha->user->id])
            ->with('status', $mudancas === 0 ? 'Nenhum papel mudou.' : 'Papéis salvos. A pessoa vê as mudanças no próximo clique.');
    }

    public function link(Request $request, string $municipio, string $usuario): Response
    {
        [$municipality, $actor, $autoridade] = $this->autorizar($request);
        $linha = $this->conta($municipality, $usuario, $autoridade);
        $admin = app(AdministracaoDeContas::class);
        if (! $admin->cuidaDaConta($linha, $autoridade)) {
            throw ValidationException::withMessages(['link' => 'Esta conta tem papéis fora das suas escolas. O link é gerado pela Secretaria de Educação.']);
        }
        $codigo = $admin->gerarLink($actor, $municipality, $linha->user);

        return $this->privado(response()->view('accounts.link', [
            'municipality' => $municipality, 'conta' => $linha->user,
            'url' => route('account-access.show', ['codigo' => $codigo]),
            'validade' => now()->addHours(AdministracaoDeContas::VALIDADE_LINK_HORAS)->timezone('America/Sao_Paulo'),
        ]));
    }

    /** @return array{0: mixed, 1: User, 2: array} */
    private function autorizar(Request $request): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $actor = $request->user();
        $autoridade = app(AdministracaoDeContas::class)->autoridade($actor, $municipality);
        abort_if($autoridade === null, 403);
        if ($request->isMethod('GET')) {
            app(AuditTrail::class)->record('platform', 'accounts.viewed', User::class, $actor->id, userId: $actor->id);
        }

        return [$municipality, $actor, $autoridade];
    }

    private function conta(mixed $municipality, string $usuario, array $autoridade): object
    {
        abort_unless(Str::isUuid($usuario), 404);
        $admin = app(AdministracaoDeContas::class);
        $linha = $admin->contas($municipality)->first(fn (object $l): bool => $l->user->id === $usuario);
        abort_if($linha === null || ! $admin->visivel($linha, $autoridade), 404);

        return $linha;
    }

    /** Escolas ativas; para a direção, só as que ela dirige. */
    private function escolas(?array $autoridade = null)
    {
        return School::query()->where('status', 'active')
            ->when(($autoridade['escolas'] ?? null) !== null, fn ($q) => $q->whereIn('id', $autoridade['escolas']))
            ->orderBy('name')->get(['id', 'name']);
    }

    private function regrasPapeis(): array
    {
        $regras = ['papeis' => ['nullable', 'array']];
        foreach (array_keys(PapeisDeAcesso::ATRIBUIVEIS) as $papel) {
            $regras["papeis.$papel.ativo"] = ['nullable', 'boolean'];
            $regras["papeis.$papel.escolas"] = ['nullable', 'array', 'max:200'];
            $regras["papeis.$papel.escolas.*"] = ['uuid'];
        }

        return $regras;
    }

    private function papeisDoFormulario(array $dados): array
    {
        $saida = [];
        foreach (array_keys(PapeisDeAcesso::ATRIBUIVEIS) as $papel) {
            $saida[$papel] = [
                'ativo' => (bool) ($dados['papeis'][$papel]['ativo'] ?? false),
                'escolas' => array_values($dados['papeis'][$papel]['escolas'] ?? []),
            ];
        }

        return $saida;
    }

    private function privado(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
