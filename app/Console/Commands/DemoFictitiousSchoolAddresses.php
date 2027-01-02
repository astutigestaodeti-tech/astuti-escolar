<?php

namespace App\Console\Commands;

use App\Audit\AuditActor;
use App\Audit\AuditTrail;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Identidade própria do município fictício de Monte Sereno: as três escolas do kit
 * recebem endereços fictícios (antes havia ruas reais de Santa Isabel/SP, vindas de
 * um script antigo). Só mexe nas três escolas do kit, pelos ids fixos, e só em
 * Monte Sereno. Por padrão mostra a prévia; grava apenas com --aplicar.
 */
class DemoFictitiousSchoolAddresses extends Command
{
    protected $signature = 'astuti:demo-enderecos-ficticios {--aplicar : Grava os endereços fictícios com auditoria}';

    protected $description = 'Troca os endereços das três escolas do kit Monte Sereno por endereços fictícios; por padrão, somente prévia.';

    public const ACTOR_ID = 'd85a22d4-21bc-4d13-8a8e-2840e66e617f';

    public const ADDRESSES = [
        PrepareMonteSerenoDemo::KIT_SCHOOLS['E01']['id'] => [
            'postal_code' => null, 'address_street' => 'Rua das Acácias', 'address_number' => '215',
            'address_complement' => null, 'address_district' => 'Jardim Primavera', 'address_city' => 'Monte Sereno', 'address_state' => 'SP',
        ],
        PrepareMonteSerenoDemo::KIT_SCHOOLS['E02']['id'] => [
            'postal_code' => null, 'address_street' => 'Avenida Brasil', 'address_number' => '1040',
            'address_complement' => null, 'address_district' => 'Centro', 'address_city' => 'Monte Sereno', 'address_state' => 'SP',
        ],
        PrepareMonteSerenoDemo::KIT_SCHOOLS['E03']['id'] => [
            'postal_code' => null, 'address_street' => 'Estrada Municipal do Bairro das Palmeiras', 'address_number' => 'km 4',
            'address_complement' => null, 'address_district' => 'Bairro das Palmeiras', 'address_city' => 'Monte Sereno', 'address_state' => 'SP',
        ],
    ];

    public function handle(TenantContext $context, AuditActor $actor, AuditTrail $audit): int
    {
        $municipality = Municipality::query()->where('slug', 'monte-sereno')->where('db_key', 'monte_sereno')
            ->where('legal_name', 'Prefeitura Municipal de Monte Sereno')->where('status', 'active')->first();
        if (Auth::id() !== null || $context->hasActive() || $municipality === null || ! is_array(config('tenancy.connections.monte_sereno'))) {
            $this->error('Só vale para o município fictício de Monte Sereno. Nenhuma alteração foi feita.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('aplicar');

        $changes = $context->runFor($municipality, fn (): array => $actor->runAs(self::ACTOR_ID, fn (): array => DB::connection('tenant')->transaction(function () use ($apply, $audit): array {
            $changes = [];
            foreach (self::ADDRESSES as $id => $address) {
                $school = School::query()->lockForUpdate()->find($id);
                if ($school === null) {
                    continue;
                }
                $before = $school->only(School::ADDRESS_FIELDS);
                if ($before == $address) {
                    continue;
                }
                $changes[] = [$school->name, trim(implode(', ', array_filter($before))) ?: 'sem endereço', implode(', ', array_filter($address))];
                if ($apply) {
                    $school->forceFill($address)->save();
                    $audit->record('tenant', 'demo.school_address.fictitious', School::class, $school->id, $before, $school->only(School::ADDRESS_FIELDS), role: 'server_operator');
                }
            }

            return $changes;
        })));

        if ($changes === []) {
            $this->info('As três escolas do kit já têm os endereços fictícios de Monte Sereno.');

            return self::SUCCESS;
        }
        $this->table(['Escola', 'Endereço atual', 'Endereço fictício'], $changes);
        $this->info($apply ? 'Endereços fictícios gravados, com auditoria.' : 'Prévia: nada foi gravado. Para gravar, rode de novo com --aplicar.');

        return self::SUCCESS;
    }
}
