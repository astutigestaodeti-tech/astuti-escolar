<?php

namespace App\Academics;

use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\StudentEnrollment;

final class TranscriptAttendanceWindow
{
    public static function byComponent(?int $code): bool
    {
        return in_array($code, [19, 20, 21, 41, 70], true);
    }

    public static function forEnrollment(StudentEnrollment $entry, bool $excludeTransferDate = false): array
    {
        $from = max($entry->schoolYear->start_date->toDateString(), $entry->started_at?->toDateString() ?? $entry->schoolYear->start_date->toDateString());
        $to = min($entry->schoolYear->end_date->toDateString(), $entry->ended_at?->toDateString() ?? $entry->schoolYear->end_date->toDateString(), today()->toDateString());
        if ($excludeTransferDate && $entry->status === 'transferred' && $entry->ended_at !== null) {
            $to = min($to, $entry->ended_at->copy()->subDay()->toDateString());
        }

        return [$from, $to];
    }

    public static function forPeriod(StudentEnrollment $entry, AcademicPeriod $period): ?array
    {
        [$from, $to] = self::forEnrollment($entry, true);
        $from = max($from, $period->starts_on->toDateString());
        $to = min($to, $period->ends_on->toDateString());

        return $from <= $to ? [$from, $to] : null;
    }
}
