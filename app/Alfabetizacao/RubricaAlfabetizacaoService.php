<?php

namespace App\Alfabetizacao;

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
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/** Rubrica interna da rede; publicação não equivale a validação metodológica. */
final class RubricaAlfabetizacaoService
{
    public const VERSIONS = 'literacy_rubric_versions';

    public const LEVELS = 'literacy_rubric_levels';

    public const AUDIT_TYPE = 'literacy_rubric_version';

    // Bigint reservado à alfabetização (LITE, A03), por banco tenant.
    // Serializa MAX+1, inclusão e publicação; distinto da chave PNAE.
    public const LOCK_KEY = 0x4C49544500000001;

    public function criarRascunho(Request $request, ?string $copiarVersao = null): string
    {
        return $this->operation($request, function (Connection $db, User $actor, callable $revalidate) use ($copiarVersao): string {
            if ($copiarVersao !== null) {
                $source = $this->version($db, $copiarVersao);
                if ($source->status !== 'published') {
                    $this->reject('rubrica_origem_nao_publicada');
                }
            }

            $max = (int) $db->table(self::VERSIONS)->max('version');
            if ($max >= 2147483647) {
                $this->reject('limite_versoes_rubrica');
            }
            $id = (string) Str::uuid();
            $revalidate();
            $db->table(self::VERSIONS)->insert([
                'id' => $id, 'version' => $max + 1, 'created_by' => $actor->id,
            ]);
            if ($copiarVersao !== null) {
                $db->table(self::LEVELS)->insertUsing(
                    ['rubric_version_id', 'domain_code', 'level_code', 'label', 'description'],
                    $db->table(self::LEVELS)->where('rubric_version_id', $copiarVersao)
                        ->selectRaw('CAST(? AS uuid), domain_code, level_code, label, description', [$id])
                        ->orderBy('domain_code')->orderBy('level_code'),
                );
            }
            $this->audit($db, 'created', $id, $max + 1, $actor);

            return $id;
        });
    }

    public function incluirNivel(Request $request, string $versionId, int $dominio, int $codigo, string $rotulo, string $descricao): string
    {
        return $this->operation($request, function (Connection $db, User $actor, callable $revalidate) use ($versionId, $dominio, $codigo, $rotulo, $descricao): string {
            $version = $this->version($db, $versionId);
            if ($version->status !== 'draft') {
                $this->reject('rubrica_publicada');
            }
            if (! in_array($dominio, [1, 2], true) || $codigo < 0 || $codigo > 32767) {
                $this->reject('dominio_ou_codigo_invalido');
            }
            $this->text($rotulo, 80);
            $this->text($descricao, 500);
            if (($codigo === 0 && $rotulo !== 'Não observado')
                || ($codigo > 0 && mb_strtolower($rotulo, 'UTF-8') === 'não observado')) {
                $this->reject('rotulo_nao_observado_invalido');
            }
            $existing = $db->table(self::LEVELS)->where('rubric_version_id', $version->id)
                ->where('domain_code', $dominio)->where('level_code', $codigo)->first(['label', 'description']);
            $revalidate();
            if ($existing !== null) {
                if ($rotulo === $existing->label && $descricao === $existing->description) {
                    return $version->id;
                }
                $this->reject('nivel_rubrica_divergente');
            }
            $db->table(self::LEVELS)->insert([
                'rubric_version_id' => $version->id, 'domain_code' => $dominio, 'level_code' => $codigo,
                'label' => $rotulo, 'description' => $descricao,
            ]);
            $this->audit($db, 'level_added', $version->id, (int) $version->version, $actor);

            return $version->id;
        });
    }

    public function publicar(Request $request, string $versionId): string
    {
        return $this->operation($request, function (Connection $db, User $actor, callable $revalidate) use ($versionId): string {
            $version = $this->version($db, $versionId);
            $revalidate();
            if ($version->status === 'published') {
                if ($actor->id === $version->published_by) {
                    return $version->id;
                }
                $this->reject('rubrica_publicada');
            }
            foreach ([1, 2] as $domain) {
                $levels = $db->table(self::LEVELS)->where('rubric_version_id', $version->id)->where('domain_code', $domain);
                if (! (clone $levels)->where('level_code', 0)->exists() || ! $levels->where('level_code', '>', 0)->exists()) {
                    $this->reject('rubrica_incompleta');
                }
            }
            $revalidate();
            if ($db->table(self::VERSIONS)->where('id', $version->id)->where('status', 'draft')
                ->update(['status' => 'published', 'published_by' => $actor->id]) !== 1) {
                throw new LogicException('Publicação da rubrica não realizada sob trava.');
            }
            $this->audit($db, 'published', $version->id, (int) $version->version, $actor);

            return $version->id;
        });
    }

    private function operation(Request $request, callable $callback): string
    {
        [$municipality, $actor] = $this->authorize($request);
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $request, $municipality, $actor, $callback): string {
            $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [self::LOCK_KEY]);
            $revalidate = function () use ($request, $municipality, $actor): void {
                $this->authorize($request, $municipality, $actor->id);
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
        Gate::forUser($actor)->authorize('publishLiteracyRubric', [School::class, $municipality]);

        return [$municipality, $actor];
    }

    private function version(Connection $db, string $id): object
    {
        abort_unless(Str::isUuid($id), 404);
        $row = $db->table(self::VERSIONS)->where('id', $id)->lockForUpdate()
            ->first(['id', 'version', 'status', 'published_by']);
        abort_if($row === null, 404);

        return $row;
    }

    private function text(string $value, int $max): void
    {
        if (! mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') < 3 || mb_strlen($value, 'UTF-8') > $max
            || preg_match('/\A[\s\p{Z}]|[\s\p{Z}]\z|\p{Cc}|\p{Zl}|\p{Zp}/u', $value) !== 0) {
            $this->reject('texto_rubrica_invalido');
        }
    }

    private function audit(Connection $db, string $action, string $id, int $version, User $actor): void
    {
        $levels = $db->table(self::LEVELS)->where('rubric_version_id', $id);
        app(AuditTrail::class)->record('tenant', self::AUDIT_TYPE.'.'.$action, self::AUDIT_TYPE, $id, null, [
            'version' => $version,
            'writing_level_count' => (clone $levels)->where('domain_code', 1)->count(),
            'reading_level_count' => $levels->where('domain_code', 2)->count(),
        ], userId: $actor->id);
    }

    private function reject(string $reason): never
    {
        throw ValidationException::withMessages(['rubrica_alfabetizacao' => $reason]);
    }
}
