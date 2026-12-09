<?php

namespace App\AlimentacaoEscolar;

use App\Audit\AuditTrail;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;

final class CatalogoOrientacaoAlimentarService
{
    public const VERSIONS = 'meal_orientation_catalog_versions';

    public const ITEMS = OrientacaoAlimentarService::CATALOG;

    public const AUDIT_TYPE = 'meal_orientation_catalog_version';

    private const MAX_INTEGER = 2147483647;

    public function criarRascunho(Request $request, ?int $copiarVersao = null): int
    {
        return $this->operation($request, function (Connection $db, User $actor, callable $revalidate) use ($copiarVersao): int {
            if ($copiarVersao !== null) {
                $source = $this->version($db, $copiarVersao);
                if ($source->status !== 'published') {
                    $this->reject('versao_catalogo_indisponivel');
                }
            }
            $revalidate();
            $max = (int) $db->table(self::VERSIONS)->max('catalog_version');
            if ($max >= self::MAX_INTEGER) {
                $this->reject('limite_versoes_catalogo');
            }
            $version = $max + 1;
            $revalidate();
            $db->table(self::VERSIONS)->insert(['catalog_version' => $version, 'created_by' => $actor->id]);
            if ($copiarVersao !== null) {
                $db->table(self::ITEMS)->insertUsing(
                    ['catalog_version', 'code', 'action_kind', 'operational_label'],
                    $db->table(self::ITEMS)->where('catalog_version', $copiarVersao)
                        ->selectRaw('CAST(? AS integer), code, action_kind, operational_label', [$version])->orderBy('code'),
                );
            }
            $this->audit($db, 'created', $version, $actor);

            return $version;
        });
    }

    public function incluirItem(Request $request, int $versao, int $codigo, int $tipoAcao, string $rotulo): int
    {
        return $this->operation($request, function (Connection $db, User $actor, callable $revalidate) use ($versao, $codigo, $tipoAcao, $rotulo): int {
            $version = $this->version($db, $versao);
            $revalidate();
            if ($version->status !== 'draft') {
                $this->reject('versao_catalogo_publicada');
            }
            if ($codigo < 1 || $codigo > self::MAX_INTEGER) {
                $this->reject('codigo_catalogo_invalido');
            }
            if (! in_array($tipoAcao, [1, 2, 3, 4], true)) {
                $this->reject('tipo_acao_catalogo_invalido');
            }
            if (! mb_check_encoding($rotulo, 'UTF-8') || mb_strlen($rotulo, 'UTF-8') < 3 || mb_strlen($rotulo, 'UTF-8') > 120
                || preg_match('/\A[\s\p{Z}]|[\s\p{Z}]\z|\p{Cc}|\p{Zl}|\p{Zp}/u', $rotulo) !== 0
                || preg_match('/\p{L}/u', $rotulo) !== 1) {
                $this->reject('rotulo_operacional_invalido');
            }
            $existing = $db->table(self::ITEMS)->where('catalog_version', $versao)->where('code', $codigo)
                ->first(['action_kind', 'operational_label']);
            if ($existing !== null) {
                if ((int) $existing->action_kind === $tipoAcao && $existing->operational_label === $rotulo) {
                    return $versao;
                }
                $this->reject('codigo_catalogo_divergente');
            }
            $revalidate();
            $db->table(self::ITEMS)->insert([
                'catalog_version' => $versao, 'code' => $codigo, 'action_kind' => $tipoAcao, 'operational_label' => $rotulo,
            ]);
            $this->audit($db, 'item_added', $versao, $actor);

            return $versao;
        });
    }

    public function publicar(Request $request, int $versao): int
    {
        return $this->operation($request, function (Connection $db, User $actor, callable $revalidate) use ($versao): int {
            $version = $this->version($db, $versao);
            $revalidate();
            if ($version->status === 'published') {
                if ($version->published_by === $actor->id) {
                    return $versao;
                }
                $this->reject('versao_catalogo_publicada');
            }
            if (! $db->table(self::ITEMS)->where('catalog_version', $versao)->exists()) {
                $this->reject('catalogo_sem_itens');
            }
            $revalidate();
            if ($db->table(self::VERSIONS)->where('catalog_version', $versao)->where('status', 'draft')
                ->update(['status' => 'published', 'published_by' => $actor->id]) !== 1) {
                throw new LogicException('Publicação do catálogo não realizada sob trava.');
            }
            $this->audit($db, 'published', $versao, $actor);

            return $versao;
        });
    }

    private function operation(Request $request, callable $callback): int
    {
        [$municipality, $actor] = $this->authorize($request);
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $request, $municipality, $actor, $callback): int {
            $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [AtribuicaoNutricionistaService::LOCK_KEY]);
            $db->table(AtribuicaoNutricionistaService::TABLE)->where('assignment_type', 1)
                ->orderBy('id')->sharedLock()->get(['id']);
            $revalidate = function () use ($db, $request, $municipality, $actor): void {
                $this->authorize($request, $municipality, $actor->id);
                $today = today('America/Sao_Paulo')->toDateString();
                $rt = $db->table(AtribuicaoNutricionistaService::TABLE)->where('assignment_type', 1)
                    ->where('direct_individual_employment', true)->where('valid_from', '<=', $today)
                    ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>', $today))
                    ->where('credential_valid_until', '>=', $today)->get(['user_id']);
                if ($rt->count() !== 1 || $rt->first()->user_id !== $actor->id) {
                    $this->reject('catalogo_sem_autoridade_tecnica_configurada');
                }
            };
            $revalidate();

            return $callback($db, $actor, $revalidate);
        }, 3);
    }

    private function authorize(Request $request, ?Municipality $expected = null, ?string $actorId = null): array
    {
        $context = app(TenantContext::class)->current();
        $municipality = $context?->fresh();
        $actor = $request->user()?->fresh();
        abort_unless($municipality instanceof Municipality && $municipality->status === 'active'
            && $municipality->db_key === $context->db_key
            && ($expected === null || ($municipality->id === $expected->id && $municipality->db_key === $expected->db_key))
            && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $actor instanceof User && ($actorId === null || $actor->id === $actorId)
            && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);
        if (! Gate::forUser($actor)->allows('managePnaeMealCatalog', [School::class, $municipality])) {
            $this->reject('catalogo_sem_autoridade_tecnica_configurada');
        }

        return [$municipality, $actor];
    }

    private function version(Connection $db, int $version): object
    {
        if ($version < 1 || $version > self::MAX_INTEGER) {
            $this->reject('versao_catalogo_invalida');
        }
        $row = $db->table(self::VERSIONS)->where('catalog_version', $version)->lockForUpdate()
            ->first(['status', 'published_by']);
        if ($row === null) {
            $this->reject('versao_catalogo_indisponivel');
        }

        return $row;
    }

    private function audit(Connection $db, string $action, int $version, User $actor): void
    {
        app(AuditTrail::class)->record('tenant', self::AUDIT_TYPE.'.'.$action, self::AUDIT_TYPE, (string) $version, null, [
            'catalog_version' => $version,
            'item_count' => $db->table(self::ITEMS)->where('catalog_version', $version)->count(),
        ], userId: $actor->id);
    }

    private function reject(string $reason): never
    {
        throw ValidationException::withMessages(['catalogo_orientacao' => $reason]);
    }
}
