<?php

namespace App\Academics;

use App\Audit\AuditTrail;
use App\Models\Tenant\AssessmentAttempt;
use App\Models\Tenant\AssessmentInstrument;
use App\Models\Tenant\AssessmentPolicy;
use App\Models\Tenant\StudentEnrollment;
use App\Support\Plural;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class AssessmentCalculation
{
    /** Como a falta justificada entra na frequência do resultado final e do boletim. */
    public const JUSTIFIED_ABSENCES = [
        'absence' => 'Conta como falta',
        'presence' => 'Conta como presença',
        'excluded' => 'Fica fora da conta',
    ];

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
            'parallel_recovery' => false, 'final_recovery' => false, 'partial_recovery' => false, 'recovery_rule' => 'highest',
            'justified_absences' => 'absence',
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
        return $this->roundMean($this->rawMean($marks, $policy), $policy, $final);
    }

    private function rawMean(array $marks, array $policy): ?float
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
            // A política compatível mantém o algoritmo anterior. Médias
            // derivadas dos instrumentos podem ter frações de centésimo.
            $sum += ($policy['compatible'] ? (int) round(100 * (float) $mark) : 100 * (float) $mark) * $weight;
            $total += $weight;
        }
        if ($total === 0) {
            return null;
        }

        return $sum / ($total * 100);
    }

    private function roundMean(?float $mean, array $policy, bool $final): ?float
    {
        if ($mean === null) {
            return null;
        }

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

    /** Carregamento em lote, limitado à turma, matrículas e períodos solicitados. */
    public function supplemental(?string $classId, Collection $enrollmentIds, Collection $periods, bool $sameLink = false): array
    {
        $periodIds = $periods->pluck('id');
        $query = AssessmentAttempt::query()->whereIn('academic_period_id', $periodIds);
        $attempts = ($sameLink
            ? app(EnrollmentAcademicPath::class)->scope($query, $enrollmentIds)
            : $query->where('school_class_id', $classId)->whereIn('student_enrollment_id', $enrollmentIds))
            ->orderBy('revision')->orderBy('id')->get();
        $instruments = AssessmentInstrument::query()->whereIn('academic_period_id', $periodIds)
            ->where(fn ($q) => $q->where('school_class_id', $classId)
                ->orWhereIn('id', $attempts->pluck('assessment_instrument_id')->filter()->unique()))
            ->orderBy('id')->get();

        return ['instruments' => $instruments, 'attempts' => $attempts->groupBy('student_enrollment_id')];
    }

    /** A última revisão é vigente; nulo retira a tentativa do cálculo, não do histórico. */
    public function substitute(?float $original, ?float $recovery, string $rule): ?float
    {
        if ($original === null || $recovery === null) {
            return $original;
        }

        return $rule === 'average' ? ($original + $recovery) / 2 : max($original, $recovery);
    }

    /**
     * Nota vigente de uma avaliação parcial, já com a recuperação dela quando a
     * política liga. Quem não compareceu faz a recuperação como segunda chamada e
     * fica com essa nota; dispensado não tem recuperação; sem recuperação, vale a
     * nota original. Nada é gravado.
     */
    public function instrumentGrade(Collection $latest, string $instrumentId, array $policy, string $rule): ?float
    {
        $attempt = $latest->get('instrument:'.$instrumentId);
        $original = $attempt?->grade === null ? null : (float) $attempt->grade;
        if (! ($policy['partial_recovery'] ?? false) || $attempt?->student_status === 'dispensado') {
            return $original;
        }
        $recovery = $latest->get('recovery:'.$instrumentId)?->grade;
        if ($recovery === null) {
            return $original;
        }
        if ($original === null) {
            return $attempt?->student_status === 'nao_compareceu' ? (float) $recovery : null;
        }

        return $this->substitute($original, (float) $recovery, $rule);
    }

    /** Valores originais separados das médias efetivas. Nenhuma gravação. */
    public function componentResult(Collection $entries, Collection $periods, array $policy, Collection $instruments, Collection $attempts, bool $final): array
    {
        $group = $policy['stage_group'] ?? null;
        $instruments = $instruments->where('stage_group', $group);
        $attempts = $attempts->where('stage_group', $group);
        $originals = $this->periodMarks($entries, $periods);
        $marks = $originals;
        $details = [];
        $rule = $policy['recovery_rule'] ?? 'highest';
        foreach ($periods as $period) {
            $current = $attempts->where('academic_period_id', $period->id);
            $latest = $current->keyBy('target_key');
            $original = $originals[$period->number];
            $instrumentMean = null;
            if (($policy['instruments'] ?? false) && self::numeric($policy)) {
                $sum = 0.0;
                $weight = 0.0;
                // Instrumento inativo sai da média; as notas continuam no histórico.
                foreach ($instruments->where('academic_period_id', $period->id)->filter(fn ($instrument): bool => $instrument->active !== false) as $instrument) {
                    $grade = $this->instrumentGrade($latest, $instrument->id, $policy, $rule);
                    if ($grade !== null) {
                        $sum += (float) $grade * (float) $instrument->weight;
                        $weight += (float) $instrument->weight;
                    }
                }
                if ($weight > 0) {
                    $instrumentMean = $sum / $weight;
                }
            }
            $base = $instrumentMean ?? $original;
            $parallel = ($policy['parallel_recovery'] ?? false) && self::numeric($policy) ? $latest->get('parallel')?->grade : null;
            $effective = $this->substitute($base, $parallel === null ? null : (float) $parallel, $rule);
            $marks[$period->number] = $effective;
            $details[$period->number] = [
                'consolidated' => $original, 'instrumentMean' => $instrumentMean, 'original' => $base,
                'recovery' => $parallel === null ? null : (float) $parallel, 'effective' => $effective,
            ];
        }
        $annualOriginal = $this->rawMean($marks, $policy);
        $last = $periods->last();
        $annualRecovery = $final && ($policy['final_recovery'] ?? false) && $last !== null
            ? $attempts->where('academic_period_id', $last->id)->where('kind', 'final')->last()?->grade : null;
        $annualRecovery = $annualOriginal === null || $annualRecovery === null ? null : (float) $annualRecovery;
        $mean = $this->roundMean($this->substitute($annualOriginal, $annualRecovery, $rule), $policy, $final);

        return compact('marks', 'details', 'annualOriginal', 'annualRecovery', 'mean');
    }

    /** Marca revisão de decisão humana após mudança nas entradas complementares. */
    public function inputHash(Collection $grades, Collection $instruments, Collection $attempts, array $policy): ?string
    {
        $group = $policy['stage_group'] ?? null;
        $attempts = $attempts->where('stage_group', $group);
        if ($attempts->isEmpty()) {
            return null;
        }
        $used = $attempts->pluck('assessment_instrument_id')->filter()->unique();

        return hash('sha256', json_encode([
            $grades->sortBy('id')->map(fn ($grade) => [$grade->id, $grade->grade])->values()->all(),
            $instruments->whereIn('id', $used)->sortBy('id')->map(fn ($instrument) => [$instrument->id, $instrument->weight, $instrument->assessment_date->toDateString(), ...($instrument->active === false ? ['inativo'] : [])])->values()->all(),
            $attempts->sortBy('id')->pluck('id')->values()->all(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Frequência em porcentagem com uma casa, a partir dos totais de chamada
     * (total, present, justified). A falta justificada entra como a política
     * manda; sem chamada que conte, não há frequência.
     */
    public static function attendance(?object $totals, array $policy): ?float
    {
        $total = (int) ($totals?->total ?? 0);
        $present = (int) ($totals?->present ?? 0);
        $justified = (int) ($totals?->justified ?? 0);
        [$counted, $base] = match ($policy['justified_absences'] ?? 'absence') {
            'presence' => [$present + $justified, $total],
            'excluded' => [$present, $total - $justified],
            default => [$present, $total],
        };

        return $base > 0 ? round(100 * $counted / $base, 1) : null;
    }

    /** Frase curta que explica a conta, para o boletim. */
    public static function attendanceNote(int $present, int $justified, int $sessions, ?string $rule): string
    {
        $presencas = Plural::de($present, 'presença', 'presenças');
        $justificadas = Plural::de($justified, 'falta justificada', 'faltas justificadas');
        $contada = $justified === 1 ? 'contada' : 'contadas';

        return match (true) {
            $justified === 0 => $presencas.' em '.Plural::de($sessions, 'registro', 'registros'),
            $rule === 'presence' => $presencas.' e '.$justificadas.' '.$contada.' como presença, em '.Plural::de($sessions, 'registro', 'registros'),
            $rule === 'excluded' => $presencas.' em '.Plural::de($sessions - $justified, 'registro', 'registros').'; '.$justificadas.' fora da conta',
            default => $presencas.' em '.Plural::de($sessions, 'registro', 'registros').'; '.$justificadas.' '.$contada.' como falta',
        };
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
