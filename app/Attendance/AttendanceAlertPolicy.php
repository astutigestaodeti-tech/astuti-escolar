<?php

namespace App\Attendance;

use App\Academics\AssessmentStage;
use App\Audit\AuditTrail;
use App\Models\Tenant\SchoolYear;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AttendanceAlertPolicy
{
    public const MODALITIES = [
        'fundamental' => 'Ensino fundamental',
        'pre_school' => 'Pré-escola',
        'nursery' => 'Creche',
        'eja' => 'EJA',
        'other' => 'Etapa não determinada',
    ];

    public static function modality(?int $code): string
    {
        return match (AssessmentStage::group($code)) {
            'early', 'late' => 'fundamental',
            'infant' => match ($code) {
                1 => 'nursery',
                2 => 'pre_school',
                default => 'other',
            },
            'eja' => 'eja',
            default => 'other',
        };
    }

    public function versions(SchoolYear $year, array $legacy): Collection
    {
        $rows = DB::connection('tenant')->table('attendance_alert_policies')->where('school_year_id', $year->id)
            ->orderByDesc('version')->get()->unique('modality')->keyBy('modality');

        return collect(self::MODALITIES)->map(function (string $label, string $modality) use ($rows, $legacy): array {
            $row = $rows->get($modality);

            return [
                'version' => (int) ($row?->version ?? 0),
                'days' => (int) ($row?->consecutive_days ?? $legacy['days']),
                'percentage' => (int) ($row?->monthly_percentage ?? $legacy['percentage']),
                'legal_percentage' => (int) ($row?->legal_percentage ?? 30),
                'eja_minimum' => $row?->eja_minimum === null ? null : (int) $row->eja_minimum,
            ];
        });
    }

    /** O mesmo bloqueio do ano protege a numeração e a atualização dos parâmetros legados. */
    public function append(SchoolYear $year, string $modality, array $input, string $actor): void
    {
        DB::connection('tenant')->transaction(function () use ($year, $modality, $input, $actor): void {
            SchoolYear::query()->whereKey($year->id)->lockForUpdate()->firstOrFail();
            $table = DB::connection('tenant')->table('attendance_alert_policies');
            $previous = (clone $table)->where('school_year_id', $year->id)->where('modality', $modality)->orderByDesc('version')->first();
            $row = [
                'id' => (string) Str::uuid(),
                'school_year_id' => $year->id,
                'modality' => $modality,
                'version' => ($previous?->version ?? 0) + 1,
                'consecutive_days' => $input['dias'],
                'monthly_percentage' => $input['frequencia'],
                'legal_percentage' => $input['percentual_legal'],
                'eja_minimum' => $modality === 'eja' ? ($input['minimo_eja'] ?? null) : null,
                'created_by' => $actor,
                'created_at' => now(),
            ];
            $table->insert($row);
            app(AuditTrail::class)->record('tenant', 'attendance_alert.policy.created', self::class, $row['id'], null,
                ['school_year_id' => $year->id, 'modality' => $modality, 'version' => $row['version'],
                    'consecutive_days' => $row['consecutive_days'], 'monthly_percentage' => $row['monthly_percentage'],
                    'legal_percentage' => $row['legal_percentage'], 'eja_minimum' => $row['eja_minimum']]);
        });
    }
}
