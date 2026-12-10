<?php

namespace App\Http\Controllers;

use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\AlimentacaoEscolar\AutoridadeTecnicaPnae;
use App\AlimentacaoEscolar\CardapioVersionadoService as Cardapio;
use App\AlimentacaoEscolar\CozinhaAccess;
use App\AlimentacaoEscolar\ExecucaoRefeicoesService as Execucao;
use App\AlimentacaoEscolar\LeituraAlunosJornadaAlimentacao;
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
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ExecucaoRefeicoesController extends Controller
{
    private const REASONS = [
        'confirmacao_ou_data_invalida' => 'Confirme o registro humano e selecione uma data não futura.',
        'versao_central_indisponivel' => 'A versão central não está vigente na data. Refaça a consulta.',
        'refeicao_ou_ano_indisponivel' => 'A refeição ou o ano letivo não permite registro.',
        'revisao_desatualizada_ou_invalida' => 'A revisão está desatualizada ou o motivo é inválido. Refaça a consulta.',
        'quantidade_invalida' => 'As quantidades devem ser inteiras entre zero e um milhão.',
        'estado_ou_quantidades_incompativeis' => 'Confira a situação, as porções e o motivo: os valores são incompatíveis.',
        'versao_servida_incompativel' => 'A versão servida não corresponde à confirmação técnica desta refeição.',
        'limite_revisoes' => 'O limite de revisões foi atingido.',
        'categoria_invalida' => 'Selecione uma etapa ou modalidade válida.',
        'ano_letivo_indisponivel' => 'A data deve estar dentro do ano letivo selecionado.',
        'data_invalida' => 'Informe uma data válida.',
        'fato_execucao_incompativel' => 'O registro é incompatível com os fatos preservados. Nenhum dado foi gravado.',
        'formulario_invalido' => 'Confira os campos e a confirmação. Nenhum dado foi gravado.',
    ];

    public function school(Request $request, string $municipio, string $escola): Response
    {
        return $this->page($request, $escola);
    }

    public function network(Request $request, string $municipio): Response
    {
        return $this->page($request, null);
    }

    private function page(Request $request, ?string $schoolId): Response
    {
        $query = $request->query();
        $rules = ['ano' => ['sometimes', 'integer', 'between:2024,2100'], 'data' => ['sometimes', 'date_format:Y-m-d']];
        $rules += $schoolId === null
            ? ['escola' => ['nullable', 'uuid']]
            : ['categoria' => ['sometimes', 'integer', 'between:1,6'], 'imprimir' => ['sometimes', 'in:1']];
        abort_if(Validator::make($query, $rules)->fails() || array_diff(array_keys($query), array_keys($rules)) !== [], 422);

        $data = $this->guard($request, $schoolId, function (Connection $db, Municipality $municipality, ?School $school) use ($request, $query): array {
            $years = $db->table('school_years')->whereNull('deleted_at')->whereNotNull('start_date')->whereNotNull('end_date')
                ->orderByDesc('year')->get(['id', 'year', 'start_date', 'end_date', 'status']);
            $today = today('America/Sao_Paulo')->toDateString();
            $year = isset($query['ano']) ? $years->firstWhere('year', (int) $query['ano'])
                : ($years->firstWhere('year', (int) substr($today, 0, 4)) ?? $years->first());
            abort_if(isset($query['ano']) && $year === null, 422);
            $day = $query['data'] ?? $today;
            if ($year !== null && ! isset($query['data']) && ($day < $year->start_date || $day > $year->end_date)) {
                $day = $year->start_date;
            }
            abort_if($year !== null && ($day < $year->start_date || $day > $year->end_date), 422);
            $category = (int) ($query['categoria'] ?? 3);
            $print = isset($query['imprimir']);
            $params = ['municipio' => $municipality->slug] + ($school === null ? [] : ['escola' => $school->id]);
            $route = $school === null ? 'meals.execution.index' : 'school.meals.execution.index';
            $data = compact('municipality', 'school', 'years', 'year', 'day', 'category', 'print', 'params', 'route', 'today');
            $data += ['categories' => Cardapio::CATEGORIAS, 'meals' => Cardapio::REFEICOES, 'states' => Execucao::ESTADOS,
                'zeroReasons' => Execucao::MOTIVOS_ZERO, 'cancelReasons' => Execucao::MOTIVOS_CANCELAMENTO, 'revisionReasons' => Execucao::MOTIVOS_REVISAO];
            if ($school === null) {
                $selected = filled($query['escola'] ?? null) ? $query['escola'] : null;
                $network = app(Execucao::class)->consultarRede($request, $year?->id, $day, $selected);

                return $data + compact('network', 'selected');
            }
            $execution = $year === null ? null : app(Execucao::class)->consultarDia($request, $school->id, $year->id, $category, $day, referenciaInterna: false);
            $menu = $year === null ? null : app(Cardapio::class)->consultarDia($request, $year->id, $category, $day, $school->id);
            $recipes = collect($menu['refeicoes'] ?? [])->keyBy('meal_code');
            $canWrite = ! $print && $year !== null && $year->status !== 'completed' && $day <= $today;

            return $data + compact('execution', 'recipes', 'canWrite');
        });
        $data['alunosJornada'] = [];
        if ($data['year'] !== null) {
            $scope = $schoolId === null
                ? array_column($data['network']['linhas'], 'categorias', 'escola_id')
                : [$schoolId => array_keys(Cardapio::CATEGORIAS)];
            $data['alunosJornada'] = app(LeituraAlunosJornadaAlimentacao::class)->consultar(
                $request, $data['year']->id, $data['day'], $schoolId, $data['selected'] ?? null, $scope,
            );
        }

        // Renderizar dentro da guarda existente, após nova validação.
        return $this->guard($request, $schoolId, function (Connection $db, Municipality $municipality, ?School $school) use ($request, $data): Response {
            abort_unless($municipality->id === $data['municipality']->id && $municipality->db_key === $data['municipality']->db_key, 403);
            if ($school === null) {
                $scope = app(AutoridadeTecnicaPnae::class)->escopoExecucao($db, $municipality, $request->user()->fresh(), today('America/Sao_Paulo')->toDateString());
                // A lista de escolas e as categorias visíveis do N03
                // precisam permanecer autorizadas até a resposta.
                $ids = $data['network']['escolas']->pluck('id')->all();
                $atuais = array_keys($scope);
                sort($ids);
                sort($atuais);
                abort_unless($ids === $atuais, 403);
                foreach ($data['network']['linhas'] as $row) {
                    abort_unless(($scope[$row['escola_id']] ?? null) === $row['categorias'], 403);
                }
            }

            return response()->view($school === null ? 'alimentacao.execucao-rede' : 'alimentacao.execucao-dia', $data);
        });
    }

    public function store(Request $request, string $municipio, string $escola): RedirectResponse
    {
        return $this->write($request, $escola, false);
    }

    public function revise(Request $request, string $municipio, string $escola): RedirectResponse
    {
        return $this->write($request, $escola, true);
    }

    private function write(Request $request, string $schoolId, bool $revision): RedirectResponse
    {
        abort_unless($request->query() === [], 422);
        $request->session()->forget(['_old_input', 'astuti.two_factor.pending_input']);
        $params = ['municipio' => $request->route('municipio'), 'escola' => $schoolId];
        $selection = [];
        $destination = fn (array $selection): RedirectResponse => redirect()->route('school.meals.execution.index', [...$params, ...$selection], 303);
        try {
            $this->guard($request, $schoolId, function (Connection $db) use ($request, $schoolId, $revision, &$selection): void {
                $input = $request->except('_token');
                $keyRules = ['versao' => ['required', 'uuid'], 'dia' => ['required', 'date_format:Y-m-d']];
                $key = Validator::make($input, $keyRules);
                if (! $key->fails()) {
                    $menu = $db->table(Cardapio::MENUS)->where('id', $input['versao'])->where('status', 'published')->first(['school_year_id', 'category_code']);
                    $year = $menu === null ? null : $db->table('school_years')->where('id', $menu->school_year_id)->whereNull('deleted_at')->first(['year', 'start_date', 'end_date']);
                    if ($year !== null && $year->start_date !== null && $year->end_date !== null && $input['dia'] >= $year->start_date && $input['dia'] <= $year->end_date) {
                        $selection = ['ano' => $year->year, 'data' => $input['dia'], 'categoria' => $menu->category_code];
                    }
                }
                $rules = $keyRules + [
                    'refeicao' => ['required', 'integer', 'between:1,4'], 'estado' => ['required', 'in:planned,produced,served,zero,cancelled'],
                    'previsto' => ['nullable', 'integer', 'between:0,1000000'], 'produzido' => ['nullable', 'integer', 'between:0,1000000'],
                    'servido' => ['nullable', 'integer', 'between:0,1000000'], 'sobras' => ['nullable', 'integer', 'between:0,1000000'],
                    'versao_servida' => ['nullable', 'uuid'], 'motivo' => ['nullable', 'integer', 'between:1,8'], 'confirmacao' => ['accepted'],
                ];
                if ($revision) {
                    $rules += ['anterior' => ['required', 'uuid'], 'motivo_revisao' => ['required', 'integer', 'between:1,3']];
                }
                $validator = Validator::make($input, $rules);
                if ($validator->fails() || array_diff(array_keys($input), array_keys($rules)) !== []) {
                    throw ValidationException::withMessages(['execucao_refeicoes' => 'formulario_invalido']);
                }
                $data = $validator->validated();
                $number = fn (string $field): ?int => isset($data[$field]) ? (int) $data[$field] : null;
                $service = app(Execucao::class);
                $args = [$request, $schoolId, $data['versao'], $data['dia'], (int) $data['refeicao']];
                $values = [$data['estado'], $number('previsto'), $number('produzido'), $number('servido'), $number('sobras'), $data['versao_servida'] ?? null, $number('motivo'), true];
                if ($revision) {
                    $service->revisar(...[...$args, $data['anterior'], (int) $data['motivo_revisao'], ...$values]);
                } else {
                    $service->registrar(...[...$args, ...$values]);
                }
            });
        } catch (ValidationException $exception) {
            $reason = $exception->errors()['execucao_refeicoes'][0] ?? '';

            return $destination($selection)->withErrors(['execucao_refeicoes' => self::REASONS[$reason] ?? self::REASONS['formulario_invalido']]);
        }

        return $destination($selection)->with('status', $revision ? 'Revisão registrada.' : 'Execução registrada.');
    }

    private function guard(Request $request, ?string $schoolId, callable $callback): mixed
    {
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($request, $db, $schoolId, $callback): mixed {
            foreach ([AtribuicaoNutricionistaService::LOCK_KEY, Cardapio::LOCK_KEY, Execucao::LOCK_KEY] as $key) {
                $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [$key]);
            }
            $check = function () use ($request, $db, $schoolId): array {
                $context = app(TenantContext::class)->current();
                $municipality = $context?->fresh();
                $actor = $request->user()?->fresh();
                abort_unless($municipality instanceof Municipality && $municipality->status === 'active' && $municipality->db_key === $context->db_key
                    && $request->attributes->get('astuti.municipality')?->id === $municipality->id
                    && $actor instanceof User && $actor->status === 'active' && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);
                $school = null;
                if ($schoolId === null) {
                    $authority = app(AutoridadeTecnicaPnae::class);
                    abort_unless($authority->hasIdentity($actor, $municipality)
                        && $authority->canConfirm($db, $municipality, $actor, today('America/Sao_Paulo')->toDateString()), 403);
                } else {
                    abort_unless(app(Cardapio::class)->canManageLocalException($municipality, $actor, $schoolId)
                        || in_array($schoolId, app(CozinhaAccess::class)->kitchenSchoolIds($actor, $municipality), true), 403);
                    $school = School::query()->where('status', 'active')->findOrFail($schoolId);
                }

                return [$municipality, $actor, $school];
            };
            [$municipality, $actor, $school] = $check();
            $response = $callback($db, $municipality, $school);
            [$fresh, $user] = $check();
            abort_unless($fresh->id === $municipality->id && $fresh->db_key === $municipality->db_key && $user->id === $actor->id, 403);

            return $response;
        }, 3);
    }
}
