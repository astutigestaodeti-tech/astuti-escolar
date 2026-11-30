<?php

namespace App\Academics;

use App\Audit\AuditTrail;
use App\Models\Tenant\AssessmentPolicy;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class AssessmentCalculation
{
    public static function compatible(?string $group = null): array
    {
        return [
            'id' => null, 'version' => 0, 'compatible' => true,
            'form' => $group === 'infant' ? 'opinion' : 'numeric',
            'maximum' => 10, 'decimals' => 1,
            'minimum' => max(0, min(10, (float) config('academics.minimum_grade', 6))),
            'attendance_minimum' => max(0, min(100, (float) config('academics.minimum_attendance', 75))),
            'formula' => 'arithmetic', 'weights' => [], 'rounding' => 'tenth',
            'concepts' => [], 'instruments' => false,
        ];
    }

    /** Chamado sob lock exclusivo do ano ao fechar um período. */
    public function freezeDefaults(string $yearId, string $actorId): void
    {
        $existing = $this->policies($yearId);
        foreach (array_keys(AssessmentStage::GROUPS) as $group) {
            if ($existing->has($group)) {
                continue;
            }
            $values = self::compatible($group);
            unset($values['id'], $values['version']);
            $policy = AssessmentPolicy::query()->create([
                'id' => Str::uuid()->toString(), 'school_year_id' => $yearId, 'stage_group' => $group,
                'version' => 1, ...$values, 'recalculated' => false,
                'created_by' => $actorId, 'created_at' => now(),
            ]);
            app(AuditTrail::class)->record('tenant', 'academic.assessment_policy.frozen', AssessmentPolicy::class,
                $policy->id, null, $policy->toArray(), role: 'municipal_manager');
        }
    }

    public function policies(string $yearId): Collection
    {
        return AssessmentPolicy::query()->where('school_year_id', $yearId)
            ->orderByDesc('version')->get()->unique('stage_group')->keyBy('stage_group');
    }

    public function forGroup(Collection $policies, ?string $group): array
    {
        if ($group === null) {
            return self::compatible();
        }

        return $policies->get($group)?->toArray() ?? self::compatible($group);
    }

    public function forEnrollment(Collection $policies, ?int $classCode, StudentEnrollment $enrollment): array
    {
        return $this->forGroup($policies, AssessmentStage::forEnrollment($classCode, $enrollment));
    }

    public static function numeric(array $policy): bool
    {
        return in_array($policy['form'], ['numeric', 'numeric_opinion'], true);
    }

    /** Nota consolidada: nenhuma aproximação, nenhum conceito convertido em número. */
    public function validGrade(?string $raw, array $policy): bool
    {
        if ($raw === null || $raw === '') {
            return true;
        }
        if (! self::numeric($policy) || ! preg_match('/\A(?:0|[1-9][0-9]{0,2})(?:[.,][0-9]{1,2})?\z/D', $raw)) {
            return false;
        }
        $parts = explode('.', str_replace(',', '.', $raw));

        return strlen($parts[1] ?? '') <= $policy['decimals']
            && (float) implode('.', $parts) <= $policy['maximum'];
    }

    /** Chaves: número do período. Ausência não entra no denominador; zero entra. */
    public function mean(array $marks, array $policy, bool $final): ?float
    {
        if (! self::numeric($policy)) {
            return null;
        }
        $sum = 0;
        $total = 0;
        foreach ($marks as $number => $mark) {
            if ($mark === null) {
                continue;
            }
            $weight = $policy['formula'] === 'weighted' ? (int) round(100 * ($policy['weights'][$number - 1] ?? 0)) : 100;
            $sum += (int) round(100 * (float) $mark) * $weight;
            $total += $weight;
        }
        if ($total === 0) {
            return null;
        }
        $mean = $sum / ($total * 100);
        // Compatibilidade reproduz inclusive o arredondamento da média parcial.
        // Configurações explícitas arredondam apenas a média anual final.
        if (! $final && ! $policy['compatible']) {
            return $mean;
        }

        return match ($policy['rounding']) {
            'tenth' => round($mean, 1, PHP_ROUND_HALF_UP),
            'half' => round($mean * 2, 0, PHP_ROUND_HALF_UP) / 2,
            default => $mean,
        };
    }

    public function periodMarks(Collection $entries, Collection $periods): array
    {
        $entries = $entries->keyBy('academic_period_id');
        $marks = [];
        foreach ($periods as $period) {
            $grade = $entries->get($period->id)?->grade;
            $marks[$period->number] = $grade === null ? null : (float) $grade;
        }

        return $marks;
    }

    public static function display(?float $value, array $policy, bool $mean = false): string
    {
        if ($value === null) {
            return '-';
        }
        if ($policy['compatible']) {
            return number_format($value, 1, ',', '.');
        }
        if (! $mean) {
            return number_format($value, $policy['decimals'], ',', '.');
        }

        return rtrim(rtrim(number_format($value, 6, ',', '.'), '0'), ',');
    }
}
