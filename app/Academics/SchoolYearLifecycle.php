<?php

namespace App\Academics;

use App\Attendance\DailyAttendancePath;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AttendanceOperation;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\ReportCardPublication;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolCalendarDay;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use App\Models\Tenant\WaitlistRequest;
use App\Support\Plural;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Prévia e revalidação da conclusão de um ano, sem alterar os registros acadêmicos. */
final class SchoolYearLifecycle
{
    public function preview(SchoolYear $year): array
    {
        $classes = SchoolClass::query()->where('school_year_id', $year->id)
            ->with('school:id,name')->orderBy('id')->get();
        $classIds = $classes->pluck('id');
        $enrollments = StudentEnrollment::query()->where('school_year_id', $year->id)
            ->where('status', 'active')->whereIn('school_class_id', $classIds)->get(['id', 'school_class_id', 'student_id']);
        $closures = ClassYearClosure::query()->whereIn('school_class_id', $classIds)->get()->keyBy('school_class_id');
        $periods = AcademicPeriod::query()->where('school_year_id', $year->id)->orderBy('number')->get();
        $periodBlockers = $this->periodBlockers($periods);
        $unallocated = StudentEnrollment::query()->where('school_year_id', $year->id)
            ->where('status', 'active')->whereNull('school_class_id')
            ->selectRaw('school_id, count(*) as total')->groupBy('school_id')->orderBy('school_id')->get();
        $schoolNames = School::withTrashed()->whereIn('id', $unallocated->pluck('school_id'))->pluck('name', 'id');
        foreach ($unallocated as $row) {
            $schoolName = $schoolNames->get($row->school_id, 'Escola não identificada');
            $periodBlockers[] = $schoolName.': '.Plural::de($row->total, 'matrícula ativa sem turma', 'matrículas ativas sem turma').'.';
        }

        $transferLinks = DB::connection('tenant')->table('enrollment_transfer_links as link')
            ->join('student_enrollments as source', 'source.id', '=', 'link.source_enrollment_id')
            ->join('student_enrollments as destination', 'destination.id', '=', 'link.destination_enrollment_id')
            ->where(function ($query) use ($year): void {
                $query->where('source.school_year_id', $year->id)->orWhere('destination.school_year_id', $year->id);
            })->get(['link.source_enrollment_id', 'link.destination_enrollment_id', 'source.school_year_id as source_year_id',
                'destination.school_year_id as destination_year_id', 'source.school_class_id as source_class_id',
                'destination.school_class_id as destination_class_id', 'link.transfer_date']);
        $resultIds = $enrollments->pluck('id')->concat($transferLinks->pluck('source_enrollment_id'))
            ->concat($transferLinks->pluck('destination_enrollment_id'))->unique()->values();
        $results = StudentFinalResult::query()->whereIn('student_enrollment_id', $resultIds)->get()->keyBy('student_enrollment_id');
        $resultClassIds = $results->pluck('school_class_id')->merge($transferLinks->pluck('source_class_id'))
            ->merge($transferLinks->pluck('destination_class_id'))->filter()->unique()->values();
        $resultClasses = $classes->keyBy('id');
        $additionalClasses = SchoolClass::query()->withTrashed()->whereIn('id', $resultClassIds)
            ->whereNotIn('id', $resultClasses->keys())->get()->keyBy('id');
        $resultClasses = $resultClasses->merge($additionalClasses);
        $reviewByEnrollment = [];
        foreach ($results as $enrollmentId => $result) {
            $reviewByEnrollment[$enrollmentId] = (bool) $result->assessment_needs_review;
        }
        $yearEnd = app(YearEndResults::class);
        foreach ($resultClasses->whereIn('id', $resultClassIds) as $resultClass) {
            foreach ($yearEnd->forClass($resultClass)['records'] as $record) {
                if ($record['confirmed'] !== null && $record['needsReview']) {
                    $reviewByEnrollment[$record['enrollment']->id] = true;
                }
            }
        }
        $yearLinks = $transferLinks->filter(function ($link) use ($year): bool {
            return ($link->source_year_id === $year->id || $link->destination_year_id === $year->id)
                && $link->transfer_date >= $year->start_date->toDateString()
                && $link->transfer_date <= $year->end_date->toDateString();
        });
        $transferConflicts = [];
        if ($yearLinks->isNotEmpty()) {
            $transferConflicts = app(DailyAttendancePath::class)->conflictedTransferMarks(
                $year,
                $yearLinks->pluck('source_enrollment_id')->concat($yearLinks->pluck('destination_enrollment_id'))->unique()->values(),
                Carbon::parse($yearLinks->min('transfer_date')),
                Carbon::parse($yearLinks->max('transfer_date')),
            );
        }
        $transferPendingLinks = $yearLinks->filter(function ($link) use ($transferConflicts, $reviewByEnrollment, $year): bool {
            $date = Carbon::parse($link->transfer_date)->toDateString();
            $conflictedMarks = isset($transferConflicts[$link->source_enrollment_id.'|'.$date])
                || isset($transferConflicts[$link->destination_enrollment_id.'|'.$date]);
            $destinationNeedsReview = $link->destination_year_id === $year->id
                && ($reviewByEnrollment[$link->destination_enrollment_id] ?? false);

            return $conflictedMarks || $destinationNeedsReview;
        });
        $transferPendingByClass = [];
        foreach ($transferPendingLinks as $link) {
            foreach ([$link->source_class_id, $link->destination_class_id] as $classId) {
                if ($classId !== null && $classIds->contains($classId)) {
                    $transferPendingByClass[$classId] = ($transferPendingByClass[$classId] ?? 0) + 1;
                }
            }
        }
        $transferPending = $transferPendingLinks->count();

        $offlineByClass = AttendanceOperation::query()->whereIn('school_class_id', $classIds)
            ->where('status', 'review')->whereNull('resolved_at')->selectRaw('school_class_id, count(*) as total')
            ->groupBy('school_class_id')->pluck('total', 'school_class_id');
        $offlinePending = (int) $offlineByClass->sum();
        $rows = [];
        $blockers = $periodBlockers;
        foreach ($classes as $class) {
            $active = $enrollments->where('school_class_id', $class->id);
            $pendingResults = $active->filter(fn ($entry): bool => ! $results->has($entry->id))->count();
            $reviewResults = $active->filter(fn ($entry): bool => $reviewByEnrollment[$entry->id] ?? false)->count();
            $closure = $closures->get($class->id);
            $isClosed = $closure !== null && $closure->closed_at !== null;
            $empty = $active->isEmpty();
            $dispensation = $empty ? ($class->status === 'planned' ? 'turma somente planejada' : 'turma vazia') : null;
            $classBlockers = [];

            if (! $empty && ! $isClosed) {
                $classBlockers[] = 'Turma com alunos ativos ainda não encerrada.';
            }
            if ($pendingResults > 0) {
                $classBlockers[] = Plural::de($pendingResults, 'resultado final pendente', 'resultados finais pendentes').'.';
            }
            if ($reviewResults > 0) {
                $classBlockers[] = Plural::de($reviewResults, 'resultado final em revisão', 'resultados finais em revisão').'.';
            }
            $classTransferPending = $transferPendingByClass[$class->id] ?? 0;
            if ($classTransferPending > 0) {
                $classBlockers[] = Plural::de($classTransferPending, 'transferência com chamada repetida ou resultado a revisar na escola de destino', 'transferências com chamada repetida ou resultado a revisar na escola de destino').'.';
            }
            $classOfflinePending = (int) ($offlineByClass[$class->id] ?? 0);
            if ($classOfflinePending > 0) {
                $classBlockers[] = Plural::de($classOfflinePending, 'lançamento feito sem internet aguarda conferência', 'lançamentos feitos sem internet aguardam conferência').'.';
            }

            $rows[] = [
                'class' => $class,
                'active_enrollments' => $active->count(),
                'closure' => $closure?->closed_at,
                'is_closed' => $isClosed,
                'pending_results' => $pendingResults,
                'review_results' => $reviewResults,
                'transfer_pending' => $classTransferPending,
                'offline_pending' => $classOfflinePending,
                'dispensation' => $dispensation,
                'blockers' => $classBlockers,
            ];
            foreach ($classBlockers as $message) {
                $blockers[] = $class->school?->name.' / '.$class->name.': '.$message;
            }
        }

        if ($transferPending > 0) {
            $blockers[] = Plural::de($transferPending, 'transferência com chamada repetida ou resultado a revisar na escola de destino', 'transferências com chamada repetida ou resultado a revisar na escola de destino').'.';
        }
        if ($offlinePending > 0) {
            $blockers[] = Plural::de($offlinePending, 'lançamento feito sem internet aguarda conferência', 'lançamentos feitos sem internet aguardam conferência').'.';
        }

        $warnings = $this->warnings($year, $classes, $periods, $enrollments, $results);

        return [
            'classes' => $rows,
            'periods' => $periods,
            'blockers' => array_values(array_unique($blockers)),
            'warnings' => $warnings,
            'can_complete' => $blockers === [],
        ];
    }

    private function periodBlockers($periods): array
    {
        if ($periods->isEmpty()) {
            return ['Períodos avaliativos ausentes.'];
        }
        $kind = $periods->first()->kind;
        if ($periods->contains(fn (AcademicPeriod $period): bool => $period->kind !== $kind)) {
            return ['Os períodos avaliativos têm formatos misturados.'];
        }
        $expected = $kind === 'trimestre' ? 3 : 4;
        $numbers = $periods->pluck('number')->map(fn ($value): int => (int) $value)->all();
        $missing = array_values(array_diff(range(1, $expected), $numbers));
        $blockers = [];
        if ($missing !== []) {
            $blockers[] = 'Períodos avaliativos ausentes: '.implode(', ', $missing).'.';
        }
        $open = $periods->whereNull('closed_at')->pluck('number')->map(fn ($value): int => (int) $value)->all();
        if ($open !== []) {
            $blockers[] = 'Períodos avaliativos ainda abertos: '.implode(', ', $open).'.';
        }

        return $blockers;
    }

    private function warnings(SchoolYear $year, $classes, $periods, $enrollments, $results): array
    {
        $activeClasses = $classes->where('status', 'active');
        $classIds = $activeClasses->pluck('id');
        $calendar = SchoolCalendarDay::query()->where('school_year_id', $year->id)->get()
            ->groupBy(fn (SchoolCalendarDay $entry): string => $entry->school_id ?? 'network');
        $census = SchoolClassCensus::query()->whereIn('school_class_id', $classIds)->get()->keyBy('school_class_id');
        $sessions = AttendanceSession::query()->whereIn('school_class_id', $classIds)
            ->whereBetween('attendance_date', [$year->start_date, $year->end_date])->get(['school_class_id', 'attendance_date'])->groupBy('school_class_id');
        $missingAttendance = 0;
        $lessons = app(AulasDoPeriodo::class);
        $today = Carbon::today();
        foreach ($activeClasses as $class) {
            if ($enrollments->where('school_class_id', $class->id)->isEmpty()) {
                continue;
            }
            $schoolCalendar = $calendar->get('network', collect())->concat($calendar->get($class->school_id, collect()));
            foreach ($periods as $period) {
                $missingAttendance += $lessons->calcular($year, $period, $schoolCalendar,
                    $sessions->get($class->id, collect()), $census->get($class->id), $today)['faltantes'];
            }
        }

        $waiting = WaitlistRequest::query()->where('intake_year', $year->year)
            ->whereIn('status', ['aguardando', 'convocado'])->count();
        $nextYear = SchoolYear::query()->where('year', $year->year + 1)->first();
        $renewalPending = 0;
        if ($nextYear !== null) {
            $approved = $enrollments->pluck('id')->filter(fn (string $id): bool => $results->get($id)?->result === 'aprovado');
            if ($approved->isNotEmpty()) {
                $students = StudentEnrollment::query()->whereIn('id', $approved)->pluck('student_id')->unique()->values();
                $renewed = StudentEnrollment::query()->where('school_year_id', $nextYear->id)->where('status', 'active')
                    ->whereIn('student_id', $students)->pluck('student_id')->unique()->count();
                $renewalPending = max(0, $students->count() - $renewed);
            }
        }
        $published = ReportCardPublication::query()->whereIn('school_class_id', $classIds)->get()
            ->groupBy(fn (ReportCardPublication $publication): string => $publication->school_class_id.'|'.$publication->academic_period_id);
        $notPublished = 0;
        foreach ($activeClasses as $class) {
            if ($enrollments->where('school_class_id', $class->id)->isEmpty()) {
                continue;
            }
            foreach ($periods as $period) {
                if (! $published->has($class->id.'|'.$period->id)) {
                    $notPublished++;
                }
            }
        }

        return array_values(array_filter([
            $missingAttendance > 0 ? ['key' => 'attendance', 'count' => $missingAttendance, 'label' => 'datas letivas vencidas sem chamada'] : null,
            $waiting > 0 ? ['key' => 'waitlist', 'count' => $waiting, 'label' => 'crianças na lista de espera deste ano'] : null,
            $renewalPending > 0 ? ['key' => 'renewal', 'count' => $renewalPending, 'label' => 'matrículas aprovadas sem rematrícula ativa no ano seguinte'] : null,
            $notPublished > 0 ? ['key' => 'report_cards', 'count' => $notPublished, 'label' => 'boletins por turma e período ainda não publicados'] : null,
        ]));
    }
}
