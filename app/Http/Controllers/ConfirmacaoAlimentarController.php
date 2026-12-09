<?php

namespace App\Http\Controllers;

use App\Academics\EnrollmentAllocationHistory;
use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\AlimentacaoEscolar\AutoridadeTecnicaPnae;
use App\AlimentacaoEscolar\OrientacaoAlimentarService;
use App\Audit\AuditTrail;
use App\Models\Platform\Municipality;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ConfirmacaoAlimentarController extends Controller
{
    private const ACTIONS = [1 => 'Evitar', 2 => 'Substituição aprovada', 3 => 'Prevenção de contato cruzado', 4 => 'Consistência ou textura'];

    private const BASES = [1 => 'Laudo médico', 2 => 'Avaliação nutricional', 3 => 'Laudo médico e avaliação nutricional'];

    private const REASONS = [
        'vinculo_inativo_ou_encerrado' => 'O vínculo escolar não está ativo.',
        'ano_letivo_indisponivel' => 'O ano letivo não está disponível para confirmação.',
        'inicio_fora_da_vigencia' => 'O início da orientação está fora da vigência do vínculo ou do ano letivo.',
        'base_confirmacao_invalida' => 'Selecione uma base documental válida.',
        'data_documento_futura' => 'A data do documento não pode ser futura.',
        'data_documento_anterior_ao_ano_letivo' => 'A data do documento não pode ser anterior ao início do ano letivo.',
        'orientacao_ja_encerrada' => 'A orientação já foi encerrada.',
        'orientacao_sem_itens' => 'A orientação não contém itens operacionais.',
        'orientacao_ja_confirmada' => 'A orientação já foi confirmada.',
        'escopo_alterado_refaca_consulta' => 'O escopo foi alterado. Refaça a consulta.',
        'confirmacao_sem_autoridade_tecnica_configurada' => 'A autoridade técnica não está disponível para esta operação.',
        'data_invalida' => 'Confira a data do documento.',
    ];

    public function index(Request $request, string $municipio): Response|RedirectResponse
    {
        $this->identity($request);
        $query = $request->query();
        abort_unless(array_diff(array_keys($query), ['escola', 'page']) === [], 422);
        $validator = Validator::make($query, ['escola' => ['sometimes', 'nullable', 'uuid'], 'page' => ['sometimes', 'integer', 'between:1,100000']]);
        abort_if($validator->fails(), 422);
        if (null !== ($challenge = $this->challenge($request))) {
            return $challenge;
        }
        $filter = array_filter($validator->validated(), fn ($value): bool => $value !== null && $value !== '');

        return $this->read($request, function (Connection $db, Municipality $municipality, User $actor, string $today) use ($filter): array {
            $scope = $this->candidates($db, $municipality, $actor, $today);
            // Opções de escola derivadas apenas do universo pendente autorizado.
            $schools = $db->query()->fromSub((clone $scope)->select('e.school_id')->distinct(), 'allowed')
                ->join('schools as s', 's.id', '=', 'allowed.school_id')->orderBy('s.name')->orderBy('s.id')->get(['s.id', 's.name']);
            if (isset($filter['escola'])) {
                abort_unless($schools->contains('id', $filter['escola']), 404);
                $scope->where('e.school_id', $filter['escola']);
            }
            $rows = $this->nominal($db, $scope, $today)->orderBy('s.name')->orderBy('student.full_name')->orderBy('allowed.id')
                ->paginate(20, ['*'], 'page', (int) ($filter['page'] ?? 1))->appends(array_diff_key($filter, ['page' => true]));
            $items = $this->items($db, $rows->getCollection());

            return [
                'alimentacao.confirmacoes-pnae',
                compact('rows', 'items', 'schools', 'filter') + ['actions' => self::ACTIONS],
                $rows->getCollection(),
            ];
        });
    }

    public function show(Request $request, string $municipio, string $orientacao): Response|RedirectResponse
    {
        $this->identity($request);
        abort_unless($request->query() === [], 422);
        if (null !== ($challenge = $this->challenge($request))) {
            return $challenge;
        }

        return $this->read($request, function (Connection $db, Municipality $municipality, User $actor, string $today) use ($orientacao): array {
            $scope = $this->candidates($db, $municipality, $actor, $today)->where('o.id', $orientacao);
            $row = $this->nominal($db, $scope, $today)->first();
            abort_if($row === null, 404);
            $items = $this->items($db, collect([$row]))->get($row->id, collect());

            return ['alimentacao.confirmar-orientacao-pnae', compact('row', 'items', 'today') + [
                'actions' => self::ACTIONS, 'bases' => self::BASES,
            ], collect([$row])];
        });
    }

    public function store(Request $request, string $municipio, string $orientacao, OrientacaoAlimentarService $service): RedirectResponse
    {
        $this->identity($request);
        abort_unless($request->query() === [], 422);
        if (null !== ($challenge = $this->challenge($request))) {
            return $challenge;
        }

        $db = DB::connection('tenant');
        try {
            return $db->transaction(function () use ($db, $request, $municipio, $orientacao, $service): RedirectResponse {
                $this->lock($db);
                [$municipality, $actor, $today] = $this->authorized($request, $db);
                // Não distingue um ID inexistente de um ID fora da autoridade.
                // Inclui orientações já confirmadas/encerradas apenas para que
                // o serviço preserve a sua regra de idempotência e recusa.
                $entry = $this->scopedEntries($db, $municipality, $actor, $today)
                    ->where('o.id', $orientacao)->first(['o.id', 'year.start_date']);
                abort_if($entry === null, 404);
                $validator = Validator::make($request->only(['base', 'data_documento']), [
                    'base' => ['required', 'integer', 'in:1,2,3'],
                    'data_documento' => ['required', 'date_format:Y-m-d'],
                ]);
                if ($validator->fails()) {
                    return $this->refused($municipio, 'Selecione a base documental e informe uma data válida.');
                }
                $data = $validator->validated();
                $service->confirmar($request, $orientacao, (int) $data['base'], $data['data_documento']);

                return $this->destination($municipio)->with('status', 'Orientação confirmada. A cozinha recebe apenas orientações confirmadas e vigentes.');
            }, 3);
        } catch (ValidationException $exception) {
            $reason = $exception->errors()['orientacao'][0] ?? '';

            return $this->refused($municipio, self::REASONS[$reason] ?? 'Não foi possível confirmar a orientação. Refaça a consulta.');
        }
    }

    // Somente identificadores e metadados antes de aplicar a autoridade.
    private function scopedEntries(Connection $db, Municipality $municipality, User $actor, string $today): Builder
    {
        $query = $db->table(OrientacaoAlimentarService::ORIENTATIONS.' as o')
            ->join('student_enrollments as e', function ($join): void {
                $join->on('e.id', '=', 'o.enrollment_id')->on('e.school_id', '=', 'o.school_id')
                    ->on('e.school_year_id', '=', 'o.school_year_id');
            })->join('school_years as year', 'year.id', '=', 'e.school_year_id');

        return app(AutoridadeTecnicaPnae::class)->restrictConfirmationEntries($query, $db, $municipality, $actor, $today);
    }

    private function candidates(Connection $db, Municipality $municipality, User $actor, string $today): Builder
    {
        return $this->scopedEntries($db, $municipality, $actor, $today)
            ->where('o.status', 'pending')->whereNull('o.valid_until')
            ->where('e.status', 'active')->whereNull('e.deleted_at')->whereNull('e.ended_at')->where('e.started_at', '<=', $today)
            ->where('year.status', 'active')->whereNull('year.deleted_at')->where('year.start_date', '<=', $today)->where('year.end_date', '>=', $today)
            ->whereColumn('o.valid_from', '>=', 'e.started_at')->whereColumn('o.valid_from', '>=', 'year.start_date')->whereColumn('o.valid_from', '<=', 'year.end_date')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('schools as school')->whereColumn('school.id', 'e.school_id')
                ->where('school.status', 'active')->whereNull('school.deleted_at'))
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('students as person')->whereColumn('person.id', 'e.student_id')->whereNull('person.deleted_at'))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('enrollment_transfer_links as transfer')->whereColumn('transfer.source_enrollment_id', 'e.id'))
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from(OrientacaoAlimentarService::ITEMS.' as item')
                ->whereColumn('item.orientation_id', 'o.id')->whereColumn('item.school_id', 'o.school_id')
                ->whereColumn('item.enrollment_id', 'o.enrollment_id')->whereColumn('item.school_year_id', 'o.school_year_id'));
    }

    private function nominal(Connection $db, Builder $scope, string $today): Builder
    {
        $scope->select(['o.id', 'e.id as enrollment_id', 'e.student_id', 'e.school_id', 'e.school_year_id', 'o.valid_from', 'year.year', 'year.start_date']);
        $allocations = EnrollmentAllocationHistory::atDate($today)->select(['enrollment_id', 'school_id', 'school_year_id', 'school_class_id']);

        return $db->query()->fromSub($scope, 'allowed')
            ->join('students as student', 'student.id', '=', 'allowed.student_id')
            ->join('schools as s', 's.id', '=', 'allowed.school_id')
            ->leftJoinSub($allocations, 'a', function ($join): void {
                $join->on('a.enrollment_id', '=', 'allowed.enrollment_id')->on('a.school_id', '=', 'allowed.school_id')
                    ->on('a.school_year_id', '=', 'allowed.school_year_id');
            })->leftJoin('school_classes as c', function ($join): void {
                $join->on('c.id', '=', 'a.school_class_id')->on('c.school_id', '=', 'allowed.school_id')
                    ->on('c.school_year_id', '=', 'allowed.school_year_id')->where('c.status', 'active')->whereNull('c.deleted_at');
            })->select(['allowed.id', 'allowed.enrollment_id', 'allowed.school_id', 'allowed.school_year_id',
                'allowed.valid_from', 'allowed.year', 'allowed.start_date', 'student.full_name', 's.name as school_name', 'c.name as class_name']);
    }

    private function items(Connection $db, Collection $rows): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }

        return $db->table(OrientacaoAlimentarService::ITEMS.' as item')
            ->join(OrientacaoAlimentarService::CATALOG.' as catalog', function ($join): void {
                $join->on('catalog.catalog_version', '=', 'item.catalog_version')->on('catalog.code', '=', 'item.code');
            })->where(function (Builder $scope) use ($rows): void {
                foreach ($rows as $row) {
                    $scope->orWhere(fn (Builder $q) => $q->where('item.orientation_id', $row->id)
                        ->where('item.school_id', $row->school_id)->where('item.enrollment_id', $row->enrollment_id)
                        ->where('item.school_year_id', $row->school_year_id));
                }
            })->orderBy('item.catalog_version')->orderBy('item.code')
            ->get(['item.orientation_id', 'item.catalog_version', 'item.code', 'catalog.action_kind', 'catalog.operational_label'])->groupBy('orientation_id');
    }

    private function identity(Request $request): array
    {
        $context = app(TenantContext::class)->current();
        $municipality = $context?->fresh();
        $actor = $request->user()?->fresh();
        abort_unless($municipality instanceof Municipality && $municipality->status === 'active'
            && $municipality->db_key === $context->db_key && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $actor instanceof User && app(AutoridadeTecnicaPnae::class)->hasIdentity($actor, $municipality), 403);

        return [$municipality, $actor];
    }

    private function challenge(Request $request): ?RedirectResponse
    {
        $actor = $request->user()?->fresh();
        $twoFactor = app(TwoFactorSession::class);
        if ($actor instanceof User && $twoFactor->isRecentlyVerifiedWithoutBypass($request, $actor)) {
            return null;
        }
        $twoFactor->rememberDestination($request, 'Confirme o segundo fator novamente e refaça a consulta.');

        return redirect()->route('two-factor.challenge');
    }

    private function lock(Connection $db): void
    {
        $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [AtribuicaoNutricionistaService::LOCK_KEY]);
    }

    private function authorized(Request $request, Connection $db): array
    {
        [$municipality, $actor] = $this->identity($request);
        $today = today('America/Sao_Paulo')->toDateString();
        abort_unless(app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor)
            && app(AutoridadeTecnicaPnae::class)->canConfirm($db, $municipality, $actor, $today), 403);

        return [$municipality, $actor, $today];
    }

    private function read(Request $request, callable $callback): Response
    {
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $request, $callback): Response {
            $this->lock($db);
            [$municipality, $actor, $today] = $this->authorized($request, $db);
            [$view, $data, $rows] = $callback($db, $municipality, $actor, $today);
            $response = response()->view($view, $data + [
                'municipality' => $municipality, 'areaNutricionista' => true, 'canConfirmOrientations' => true,
                'canManageCatalog' => app(AutoridadeTecnicaPnae::class)->canManageCatalog($db, $actor, $today), 'ocultarVoltar' => true,
            ]);
            [$current, $freshActor, $day] = $this->authorized($request, $db);
            abort_unless($current->id === $municipality->id && $current->db_key === $municipality->db_key
                && $freshActor->id === $actor->id && $day === $today, 403);
            if ($rows->isNotEmpty()) {
                // Revalidar cada página já projetada; alocações/vínculos
                // podem mudar independentemente da trava PNAE.
                $visible = $this->candidates($db, $current, $freshActor, $day)->whereIn('o.id', $rows->pluck('id'))
                    ->count();
                abort_unless($visible === $rows->count(), 403);
            }
            app(AuditTrail::class)->record('tenant', 'meals.orientations.technical.viewed', userId: $actor->id);

            return $response;
        }, 3);
    }

    private function destination(string $municipio): RedirectResponse
    {
        return redirect()->route('meals.confirmation.index', ['municipio' => $municipio], 303);
    }

    private function refused(string $municipio, string $message): RedirectResponse
    {
        return $this->destination($municipio)->withErrors(['confirmacao' => $message]);
    }
}
