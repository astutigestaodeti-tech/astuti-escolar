<?php

namespace App\Console\Commands;

use App\Audit\AuditTrail;
use App\Documents\EjaCompletionRecords;
use App\Documents\EjaCompletionUnits;
use App\Models\Platform\Municipality;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\EjaCompletionPolicy;
use App\Models\User;
use App\Support\EmailNormalizer;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class RegisterEjaCompletionPolicy extends Command
{
    protected $signature = 'astuti:eja-politica
        {municipio : Identificador público do município configurado}
        {--arquivo= : Caminho local do JSON da política curricular}
        {--responsavel= : Conta municipal ativa responsável pela autorização}
        {--confirmar= : Informe REGISTRAR-POLITICA-EJA para gravar}';

    protected $description = 'Confere ou registra uma nova versão da política municipal de conclusão da EJA, com autoria e auditoria.';

    public function handle(
        TenantContext $context,
        AuditTrail $audit,
    ): int {
        $confirmation = $this->option('confirmar');

        if ($confirmation !== null && $confirmation !== 'REGISTRAR-POLITICA-EJA') {
            $this->error('Confirmação incorreta. Nada foi alterado.');

            return self::INVALID;
        }

        if (! app()->runningInConsole()) {
            return self::FAILURE;
        }

        try {
            $configured = array_keys((array) config('tenancy.connections', []));

            $municipality = Municipality::query()
                ->where('slug', (string) $this->argument('municipio'))
                ->where('status', 'active')
                ->whereIn('db_key', $configured)
                ->first();

            if ($municipality === null) {
                $this->error('Município ativo não configurado nesta instalação.');

                return self::INVALID;
            }

            $data = $this->readPolicy();

            $responsible = User::query()
                ->where(
                    'email',
                    EmailNormalizer::fromLogin((string) $this->option('responsavel'))
                )
                ->where('status', 'active')
                ->first();

            if ($responsible === null
                || ! DB::connection('platform')->table('memberships')
                    ->where('user_id', $responsible->id)
                    ->where('municipality_id', $municipality->id)
                    ->where('role', 'municipal_manager')
                    ->where('status', 'active')
                    ->exists()) {
                $this->error('Informe a conta ativa da gestão municipal responsável pela autorização.');

                return self::INVALID;
            }

            $requiredMinutes = $this->minutes($data['required_hours']);

            $requirements = EjaCompletionUnits::requirements(
                $data['curricular_requirements'],
                $requiredMinutes
            );

            return $context->runFor($municipality, function () use (
                $municipality,
                $responsible,
                $confirmation,
                $data,
                $requiredMinutes,
                $requirements,
                $audit,
            ): int {
                $db = DB::connection('tenant');

                if (! $this->allowedConnection($municipality)) {
                    $this->error('Conexão administrativa da base municipal não autorizada.');

                    return self::FAILURE;
                }

                $componentIds = array_values(array_unique(
                    array_column($requirements, 'component_id')
                ));

                if (CurricularComponent::query()->whereIn('id', $componentIds)->count()
                    !== count($componentIds)) {
                    $this->error('A política contém componente curricular inexistente neste município.');

                    return self::INVALID;
                }

                $currentVersion = (int) EjaCompletionPolicy::query()->max('version');

                if ($data['version'] !== $currentVersion + 1) {
                    $this->error('A versão deve suceder a última política registrada.');

                    return self::INVALID;
                }

                $this->line('Município: '.$municipality->slug);
                $this->line('Nova versão: '.$data['version']);
                $this->line('Carga mínima em minutos: '.$requiredMinutes);
                $this->line('Perfil responsável: '.$data['confirmation_role']);
                $this->line('Unidades curriculares: '.count($requirements));

                if ($confirmation === null) {
                    $this->info('Conferência concluída. Nada foi gravado.');

                    return self::SUCCESS;
                }

                return $db->transaction(function () use (
                    $db,
                    $municipality,
                    $responsible,
                    $data,
                    $requiredMinutes,
                    $requirements,
                    $audit,
                ): int {
                    // Exclusivo durante a publicação. As confirmações
                    // escolares adquirem trava compartilhada do mesmo namespace.
                    $db->selectOne(
                        'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                        [EjaCompletionRecords::POLICY_LOCK]
                    );

                    if ($data['version'] !== (int) EjaCompletionPolicy::query()->max('version') + 1) {
                        $this->error('A política foi alterada por outra operação. Confira novamente.');

                        return self::INVALID;
                    }

                    $actor = $responsible->fresh();

                    if ($actor === null
                        || $actor->status !== 'active'
                        || ! DB::connection('platform')->table('memberships')
                            ->where('user_id', $actor->id)
                            ->where('municipality_id', $municipality->id)
                            ->where('role', 'municipal_manager')
                            ->where('status', 'active')
                            ->exists()) {
                        $this->error('A autoridade responsável não está mais habilitada.');

                        return self::INVALID;
                    }

                    $policy = EjaCompletionPolicy::query()->create([
                        'id' => (string) Str::uuid(),
                        'version' => $data['version'],
                        'inep_stage_code' => 70,
                        'required_minutes' => $requiredMinutes,
                        'confirmation_role' => $data['confirmation_role'],
                        'normative_reference' => $data['normative_reference'],
                        'curricular_requirements' => array_values($requirements),
                        'recorded_by' => $actor->id,
                    ]);

                    $audit->record(
                        connection: 'tenant',
                        action: 'academic.eja_completion_policy.registered',
                        auditableType: 'eja_completion_policy',
                        auditableId: $policy->id,
                        before: null,
                        after: [
                            'id' => $policy->id,
                            'version' => $policy->version,
                            'required_minutes' => $requiredMinutes,
                            'confirmation_role' => $data['confirmation_role'],
                            'item_count' => count($requirements),
                        ],
                        userId: $actor->id,
                        role: 'server_operator',
                    );

                    $this->info('Nova política municipal registrada. Versões anteriores preservadas.');

                    return self::SUCCESS;
                });
            });
        } catch (Throwable) {
            // Não imprimir SQL, bindings, credenciais, conteúdo do arquivo
            // ou detalhes da configuração privada do servidor.
            $this->error('Não foi possível registrar a política. Confira o arquivo, a carga horária, os requisitos curriculares e a conexão administrativa.');

            return self::FAILURE;
        }
    }

    private function allowedConnection(Municipality $municipality): bool
    {
        $db = DB::connection('tenant');

        if ($db->getDriverName() !== 'pgsql') {
            return false;
        }

        // Produção: somente a conta de migração já provisionada.
        // Nunca promover nem modificar as permissões da conta web.
        if (app()->environment('production')) {
            return $municipality->db_key === config('tenancy.deployed_db_key')
                && count((array) config('tenancy.connections')) === 1
                && $db->selectOne('SELECT current_user AS name')->name === 'astuti_migracao';
        }

        // Desenvolvimento exclusivamente fictício.
        if (app()->environment('local')) {
            return $municipality->db_key === 'monte_sereno'
                && $db->getDatabaseName() === 'astuti_monte_sereno_dev';
        }

        return app()->environment('testing')
            && getenv('TENANCY_INTEGRATION') === '1'
            && preg_match('/\A[a-z0-9_]+_test\z/D', $db->getDatabaseName()) === 1;
    }

    private function readPolicy(): array
    {
        $path = $this->option('arquivo');

        if (! is_string($path)
            || $path === ''
            || ! is_file($path)
            || ! is_readable($path)) {
            throw new RuntimeException('Arquivo de política indisponível.');
        }

        $size = filesize($path);

        if ($size === false || $size < 1 || $size > 1048576) {
            throw new RuntimeException('Tamanho de arquivo inválido.');
        }

        $raw = file_get_contents($path, false, null, 0, 1048577);

        if ($raw === false || strlen($raw) > 1048576) {
            throw new RuntimeException('Arquivo de política inválido.');
        }

        $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);

        $keys = [
            'version',
            'required_hours',
            'confirmation_role',
            'normative_reference',
            'curricular_requirements',
        ];

        if (! is_array($data)
            || array_is_list($data)
            || array_diff(array_keys($data), $keys) !== []
            || array_diff($keys, array_keys($data)) !== []
            || ! is_int($data['version'])) {
            throw new RuntimeException('Contrato de política inválido.');
        }

        Validator::make($data, [
            'version' => ['required', 'integer', 'between:1,2147483647'],
            'required_hours' => ['required'],
            'confirmation_role' => ['required', 'in:school_director,school_secretary,both'],
            'normative_reference' => ['required', 'string', 'min:10', 'max:1000'],
            'curricular_requirements' => ['required', 'array', 'max:1000'],
        ])->validate();

        $reference = trim($data['normative_reference']);

        if (mb_strlen($reference) < 10
            || preg_match('/[\x00-\x1f\x7f]/u', $reference) !== 0) {
            throw new RuntimeException('Referência normativa inválida.');
        }

        $data['normative_reference'] = $reference;

        return $data;
    }

    /**
     * Horas inteiras ou representação decimal em texto.
     * Não aceitar arredondamento que acrescente minutos artificialmente.
     */
    private function minutes(mixed $hours): int
    {
        if (! is_int($hours) && ! is_string($hours)) {
            throw new RuntimeException('Carga mínima inválida.');
        }

        $hours = (string) $hours;

        if (preg_match('/\A([0-9]{1,7})(?:[.,]([0-9]{1,2}))?\z/D', $hours, $parts) !== 1) {
            throw new RuntimeException('Carga mínima inválida.');
        }

        $fraction = (int) str_pad($parts[2] ?? '', 2, '0');
        $hundredths = ((int) $parts[1] * 100) + $fraction;
        $numerator = $hundredths * 60;

        if ($numerator % 100 !== 0) {
            throw new RuntimeException('A carga deve corresponder a minutos inteiros.');
        }

        $minutes = intdiv($numerator, 100);

        if ($minutes < EjaCompletionUnits::NATIONAL_MINIMUM_MINUTES
            || $minutes > 2147483647) {
            throw new RuntimeException('Carga mínima fora dos limites permitidos.');
        }

        return $minutes;
    }
}
