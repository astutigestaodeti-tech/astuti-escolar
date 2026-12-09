<?php

namespace App\AlimentacaoEscolar;

use App\Audit\AuditTrail;
use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

final class AtribuicaoNutricionistaService
{
    public const TABLE = 'pnae_nutritionist_assignments';

    public const SCHOOLS = 'pnae_nutritionist_assignment_schools';

    public const AUDIT_TYPE = 'pnae_nutritionist_assignment';

    // Chave bigint exclusiva do módulo PNAE (N02b), por banco tenant.
    // Designação e encerramento usam a mesma trava transacional; reservar
    // também para operações futuras que precisem serializar a autoridade RT.
    public const LOCK_KEY = 0x504E414500000002;

    public function designar(
        Request $request,
        string $userId,
        int $tipo,
        int $crnRegiao,
        string $crnNumero,
        string $documento,
        string $validadeDocumento,
        string $referenciaDesignacao,
        bool $vinculoDireto,
        string $inicio,
        array $escolas,
    ): string {
        [$municipality] = $this->authorize($request);
        $userId = $this->uuid($userId);
        $this->professional($municipality, $userId);
        if (! in_array($tipo, [1, 2, 3], true)) {
            $this->reject('tipo_atribuicao_invalido');
        }
        if ($crnRegiao < 1 || $crnRegiao > 20) {
            $this->reject('regiao_crn_invalida');
        }
        $this->identifier($crnNumero, 1, 24, 'numero_crn_invalido');
        $this->identifier($documento, 1, 40, 'documento_profissional_invalido');
        $this->identifier($referenciaDesignacao, 3, 120, 'referencia_designacao_invalida');
        if ($tipo === 1 && ! $vinculoDireto) {
            $this->reject('rt_exige_vinculo_direto');
        }
        $this->date($inicio);
        $this->date($validadeDocumento);
        if ($validadeDocumento < $inicio) {
            $this->reject('documento_vencido_no_inicio');
        }
        $escolas = $this->normalizeSchools($escolas);
        if ($tipo === 1 && $escolas !== []) {
            $this->reject('rt_nao_admite_escolas');
        }

        $data = [
            'user_id' => $userId, 'assignment_type' => $tipo, 'crn_region' => $crnRegiao,
            'crn_number' => $crnNumero, 'credential_number' => $documento,
            'credential_valid_until' => $validadeDocumento, 'designation_reference' => $referenciaDesignacao,
            'direct_individual_employment' => $vinculoDireto, 'valid_from' => $inicio,
        ];
        $db = DB::connection('tenant');

        try {
            return $db->transaction(function () use ($db, $request, $municipality, $data, $escolas): string {
                $this->lockModule($db);
                $this->lockSchools($db, $escolas);
                $rows = $db->table(self::TABLE)->where('assignment_type', $data['assignment_type'])
                    ->when($data['assignment_type'] !== 1, fn ($query) => $query->where('user_id', $data['user_id']))
                    ->orderBy('id')->lockForUpdate()->get([
                        'id', 'user_id', 'assignment_type', 'crn_region', 'crn_number', 'credential_number',
                        'credential_valid_until', 'designation_reference', 'direct_individual_employment', 'valid_from', 'valid_until',
                    ]);
                [$current] = $this->authorize($request, $municipality);
                $this->professional($current, $data['user_id']);

                foreach ($rows as $row) {
                    if ($row->valid_until === null) {
                        if ($this->sameAssignment($db, $row, $data, $escolas)) {
                            // Reenvio sem nova gravação, inclusive após o início.
                            return $row->id;
                        }
                        $this->reject($data['assignment_type'] === 1 ? 'rt_aberta_exige_encerramento' : 'atribuicao_aberta_exige_encerramento');
                    }
                }
                if ($data['valid_from'] < today()->toDateString()) {
                    $this->reject('inicio_retroativo_nao_permitido');
                }
                foreach ($rows as $row) {
                    if ($row->valid_until > $data['valid_from'] && $row->valid_until > $row->valid_from) {
                        $this->reject('conflito_vigencia_atribuicao');
                    }
                }

                $id = (string) Str::uuid();
                [$current, $actor] = $this->authorize($request, $municipality);
                $this->professional($current, $data['user_id']);
                $db->table(self::TABLE)->insert(['id' => $id, ...$data, 'recorded_by' => $actor->id]);
                if ($escolas !== []) {
                    $db->table(self::SCHOOLS)->insert(array_map(
                        fn (string $schoolId): array => ['assignment_id' => $id, 'school_id' => $schoolId],
                        $escolas,
                    ));
                }
                $this->audit('registered', $id, $data['user_id'], $data['assignment_type'], $data['crn_region'],
                    $data['credential_valid_until'], $data['valid_from'], null, count($escolas), $actor, $current);

                return $id;
            }, 3);
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23P01') {
                $this->reject('conflito_vigencia_atribuicao');
            }
            throw $exception;
        }
    }

    public function encerrar(Request $request, string $assignmentId, string $fim): string
    {
        [$municipality] = $this->authorize($request);
        $assignmentId = $this->uuid($assignmentId);
        $this->date($fim);
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $request, $municipality, $assignmentId, $fim): string {
            $this->lockModule($db);
            $row = $db->table(self::TABLE)->where('id', $assignmentId)->lockForUpdate()->first([
                'id', 'user_id', 'assignment_type', 'crn_region', 'credential_valid_until', 'valid_from', 'valid_until',
            ]);
            abort_if($row === null, 404);
            $count = $db->table(self::SCHOOLS)->where('assignment_id', $row->id)->count();
            [$current, $actor] = $this->authorize($request, $municipality);
            // Encerrar deve continuar possível mesmo se o profissional ou
            // uma escola perdeu a condição de ativo. Não concede autoridade.
            if ($row->valid_until !== null) {
                if ($row->valid_until === $fim) {
                    return $row->id;
                }
                $this->reject('atribuicao_ja_encerrada');
            }
            if ($fim < $row->valid_from) {
                $this->reject('fim_fora_da_vigencia');
            }
            if ($db->table(self::TABLE)->where('id', $row->id)->whereNull('valid_until')->update(['valid_until' => $fim]) !== 1) {
                throw new LogicException('Encerramento da atribuição não realizado sob trava.');
            }
            $this->audit('closed', $row->id, $row->user_id, (int) $row->assignment_type, (int) $row->crn_region,
                $row->credential_valid_until, $row->valid_from, $fim, $count, $actor, $current);

            return $row->id;
        }, 3);
    }

    private function lockModule(Connection $db): void
    {
        $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [self::LOCK_KEY]);
    }

    private function lockSchools(Connection $db, array $schools): void
    {
        if ($schools === []) {
            return;
        }
        $active = $db->table('schools')->whereIn('id', $schools)->where('status', 'active')->whereNull('deleted_at')
            ->orderBy('id')->sharedLock()->pluck('id')->all();
        abort_unless($active === $schools, 404);
    }

    private function normalizeSchools(array $schools): array
    {
        abort_unless(array_is_list($schools), 404);
        $ids = [];
        foreach ($schools as $school) {
            abort_unless(is_string($school), 404);
            $ids[] = $this->uuid($school);
        }
        if (count(array_unique($ids)) !== count($ids)) {
            $this->reject('escolas_duplicadas');
        }
        sort($ids, SORT_STRING);

        return $ids;
    }

    private function sameAssignment(Connection $db, object $row, array $data, array $schools): bool
    {
        if ($row->user_id !== $data['user_id']
            || (int) $row->assignment_type !== $data['assignment_type']
            || (int) $row->crn_region !== $data['crn_region']
            || $row->crn_number !== $data['crn_number']
            || $row->credential_number !== $data['credential_number']
            || $row->credential_valid_until !== $data['credential_valid_until']
            || $row->designation_reference !== $data['designation_reference']
            || (bool) $row->direct_individual_employment !== $data['direct_individual_employment']
            || $row->valid_from !== $data['valid_from']) {
            return false;
        }

        return $db->table(self::SCHOOLS)->where('assignment_id', $row->id)->orderBy('school_id')->pluck('school_id')->all() === $schools;
    }

    private function authorize(Request $request, ?Municipality $expected = null): array
    {
        $context = app(TenantContext::class)->current();
        $municipality = $context?->fresh();
        $actor = $request->user()?->fresh();
        abort_unless($municipality instanceof Municipality && $municipality->status === 'active'
            && $municipality->db_key === $context->db_key
            && ($expected === null || ($municipality->id === $expected->id && $municipality->db_key === $expected->db_key))
            && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $actor instanceof User && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);
        Gate::forUser($actor)->authorize('designatePnaeNutritionist', [School::class, $municipality]);

        return [$municipality, $actor];
    }

    private function professional(Municipality $municipality, string $id): void
    {
        // A plataforma é outro banco. Somente leitura, sem criar ou alterar
        // memberships. N02c precisa revalidar em cada ato técnico.
        abort_unless(DB::connection('platform')->table('memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.municipality_id', $municipality->id)->where('m.user_id', $id)
            ->where('m.role', Membership::PNAE_NUTRITIONIST)->where('m.status', 'active')
            ->where('u.status', 'active')->exists(), 404);
    }

    private function audit(string $action, string $id, string $userId, int $type, int $region, string $expiry, string $start, ?string $end, int $count, User $actor, Municipality $municipality): void
    {
        app(AuditTrail::class)->record('tenant', self::AUDIT_TYPE.'.'.$action, self::AUDIT_TYPE, $id, null, [
            'id' => $id, 'user_id' => $userId, 'municipality_id' => $municipality->id,
            'assignment_type' => $type, 'crn_region' => $region,
            'credential_valid_until' => $expiry, 'valid_from' => $start, 'valid_until' => $end, 'school_count' => $count,
        ], userId: $actor->id);
    }

    private function identifier(string $value, int $min, int $max, string $reason): void
    {
        if (! mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') < $min
            || mb_strlen($value, 'UTF-8') > $max
            || preg_match('/\A[\s\p{Z}]|[\s\p{Z}]\z|\p{Cc}|\p{Zl}|\p{Zp}/u', $value) !== 0) {
            $this->reject($reason);
        }
    }

    private function date(string $value): void
    {
        if (! preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $this->reject('data_invalida');
        }
    }

    private function uuid(string $id): string
    {
        abort_unless(Str::isUuid($id), 404);

        return strtolower($id);
    }

    private function reject(string $reason): never
    {
        throw ValidationException::withMessages(['atribuicao_nutricionista' => $reason]);
    }
}
