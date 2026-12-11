<?php

namespace App\Documents;

use App\Academics\AssessmentStage;
use App\Academics\RenewalStage;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;

final class CompletionCertificate
{
    public static function kind(StudentEnrollment $entry): ?string
    {
        $class = $entry->schoolClass;
        $year = $entry->schoolYear;
        if (! $class || ! $year || $class->deleted_at || $year->deleted_at
            || $class->school_id !== $entry->school_id || $class->school_year_id !== $entry->school_year_id
            || ! in_array($entry->status, ['active', 'completed'], true)
            || ! RenewalStage::supported($class)) {
            return null;
        }

        $code = AssessmentStage::classCode($class);
        $level = RenewalStage::levels($class);
        if (RenewalStage::isMulti($class)) {
            return $entry->inep_stage_code === 41 && RenewalStage::allowsCode($class, 41)
                && ($code === null || in_array($code, [22, 23, 56], true))
                ? 'completion_certificate' : null;
        }

        if ($level === [9] && ($code === null || $code === 41)
            && ($entry->inep_stage_code === null || $entry->inep_stage_code === 41)) {
            return 'completion_certificate';
        }

        if ($level === [0] && ($code === null || $code === 2)
            && ($entry->inep_stage_code === null || $entry->inep_stage_code === 2)) {
            return 'infant_stage_declaration';
        }

        return null;
    }

    public static function eligible(StudentEnrollment $entry, ?StudentFinalResult $result, ?ClassYearClosure $closure): ?string
    {
        $kind = self::kind($entry);
        if (! $kind || ! $result || ! $closure || ! $closure->closed_at || $closure->closed_at->isFuture()
            || ! $result->confirmed_by || ! $result->confirmed_at || $result->confirmed_at->isFuture()
            || $result->assessment_needs_review || $result->school_class_id !== $entry->school_class_id
            || $result->student_enrollment_id !== $entry->id
            || $result->result !== ($kind === 'completion_certificate' ? 'aprovado' : 'acompanhado')) {
            return null;
        }

        return $kind;
    }

    public static function validSnapshot(?array $snapshot): bool
    {
        return is_array($snapshot['payload'] ?? null) && is_string($snapshot['sha256'] ?? null)
            && hash_equals($snapshot['sha256'], TranscriptFingerprint::fromSnapshot($snapshot['payload']));
    }
}
