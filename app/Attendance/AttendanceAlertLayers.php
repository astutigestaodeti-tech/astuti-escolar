<?php

namespace App\Attendance;

final class AttendanceAlertLayers
{
    public const LABELS = [
        'pedagogical_alert' => 'Alerta pedagógico',
        'annual_risk' => 'Risco de não atingir o mínimo anual',
        'legal_trigger' => 'Gatilho legal',
    ];

    /**
     * A frequência registrada usa marcas; a projeção usa somente dias letivos restantes.
     * O gatilho compara faltas comprovadas com uma fração da tolerância anual,
     * sem arredondamento prévio. Uma justificativa continua sendo ausência.
     */
    public static function calculate(array $counts, ?float $minimum, int $legalPercentage, bool $pending, bool $noRetention): array
    {
        $absences = $counts['absent'] + $counts['justified'];
        $marks = $counts['present'] + $absences;
        $frequency = $marks > 0 ? 100 * $counts['present'] / $marks : null;
        $projectionMarks = $marks + $counts['remaining'];
        $maximum = $projectionMarks > 0 ? 100 * ($counts['present'] + $counts['remaining']) / $projectionMarks : null;
        $minimumBasis = $minimum === null ? null : (int) round($minimum * 100);
        $legalNumerator = $minimumBasis === null || $counts['planned'] <= 0 ? null
            : $counts['planned'] * (10000 - $minimumBasis) * $legalPercentage;
        $legal = $legalNumerator !== null && $absences * 1000000 > $legalNumerator;

        return [
            ...$counts,
            'marks' => $marks,
            'frequency' => $frequency,
            'minimum' => $minimum,
            'maximum_possible' => $pending || $minimum === null ? null : $maximum,
            'needed_remaining' => $pending || $minimum === null ? null : max(0, (int) ceil($minimumBasis * $projectionMarks / 10000) - $counts['present']),
            'annual_risk' => ! $pending && $minimumBasis !== null && $marks > 0
                && $minimumBasis * $marks > $counts['present'] * 10000,
            'annual_unreachable' => ! $pending && $minimumBasis !== null && $projectionMarks > 0
                && ($counts['present'] + $counts['remaining']) * 10000 < $minimumBasis * $projectionMarks,
            'legal_trigger' => $legal && ! $pending,
            'legal_review' => $legal && $pending,
            'legal_limit' => $legalNumerator === null ? null : $legalNumerator / 1000000,
            'allowed_absences' => $minimumBasis === null || $counts['planned'] <= 0 ? null : $counts['planned'] * (10000 - $minimumBasis) / 10000,
            'absence_balance' => $minimumBasis === null || $counts['planned'] <= 0 ? null : intdiv($counts['planned'] * (10000 - $minimumBasis), 10000) - $absences,
            'legal_percentage' => $legalPercentage,
            'pending' => $pending || $minimum === null || $counts['planned'] === 0,
            'no_retention' => $noRetention,
        ];
    }
}
