<?php

namespace App\Academics;

use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

final class DiaryCalendar
{
    public function dateAllowed(SchoolYear $year, Carbon $date): bool
    {
        return $year->start_date !== null && $year->end_date !== null
            && $date->lte(today()) && $date->betweenIncluded($year->start_date, $year->end_date);
    }

    /** Na escrita, chamar dentro da transação, depois do lock da turma. */
    public function state(SchoolClass $class, Carbon $date, bool $lock = false): array
    {
        // A configuração de períodos usa lock exclusivo no ano. O lock
        // compartilhado preserva também datas em intervalos sem período.
        $year = SchoolYear::query()->when($lock, fn ($query) => $query->sharedLock())->findOrFail($class->school_year_id);
        $periods = AcademicPeriod::query()->where('school_year_id', $year->id)
            ->whereDate('starts_on', '<=', $date->toDateString())
            ->whereDate('ends_on', '>=', $date->toDateString())
            ->orderBy('number')->when($lock, fn ($query) => $query->sharedLock())->get();
        // Fechar/reabrir a turma usa a mesma linha permanente.
        $closure = ClassYearClosure::query()->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($class->id);

        return [
            'dateAllowed' => $this->dateAllowed($year, $date),
            'schoolYearStatus' => $year->status,
            'yearClosed' => $closure->closed_at !== null,
            'periodClosed' => $periods->contains(fn (AcademicPeriod $period): bool => $period->closed_at !== null),
            // Prazo do diário vencido: depois da data limite só a direção registra, com motivo.
            'attendanceLate' => $periods->contains(fn (AcademicPeriod $period): bool => $period->attendance_due_on !== null && today()->gt($period->attendance_due_on)),
            'contentLate' => $periods->contains(fn (AcademicPeriod $period): bool => $period->content_due_on !== null && today()->gt($period->content_due_on)),
        ];
    }

    /** Estado de apresentação; o POST continua revalidando sob os locks. */
    public function allowsWrite(array $state, array $permissions): bool
    {
        return $permissions['write'] && $state['dateAllowed'] && ! $state['yearClosed']
            && ! in_array($state['schoolYearStatus'] ?? null, ['planned', 'completed'], true)
            && (! ($state['periodClosed'] || ($state['late'] ?? false)) || $permissions['director']);
    }

    /** Retorna o motivo normalizado apenas quando exigido pela operação. */
    public function authorize(array $state, bool $director, bool $requiresReason, bool $recent, ?string $reason, string $yearField, ?string $kind = null): ?string
    {
        $late = match ($kind) {
            'chamada' => $state['attendanceLate'] ?? false,
            'conteudo' => $state['contentLate'] ?? false,
            default => false,
        };
        if (($state['schoolYearStatus'] ?? null) === 'completed') {
            throw ValidationException::withMessages([$yearField => 'Ano letivo concluído. Solicite a reabertura à gestão municipal antes de alterar registros acadêmicos.']);
        }
        if (($state['schoolYearStatus'] ?? null) === 'planned') {
            throw ValidationException::withMessages([$yearField => 'Ano letivo planejado. Chamada, notas e conteúdo de aula só podem ser registrados quando o ano estiver em andamento.']);
        }
        if (! $state['dateAllowed']) {
            throw ValidationException::withMessages(['data' => 'Escolha uma data dentro do ano letivo, até hoje.']);
        }
        if ($state['yearClosed']) {
            throw ValidationException::withMessages([$yearField => 'Ano letivo encerrado. Solicite reabertura à gestão municipal.']);
        }
        if ($state['periodClosed'] && ! $director) {
            throw ValidationException::withMessages(['periodo' => 'Período fechado. Somente direção e coordenação podem corrigir com motivo e segundo fator recente.']);
        }
        if ($late && ! $director) {
            throw ValidationException::withMessages(['periodo' => 'O prazo para lançar '.($kind === 'chamada' ? 'a chamada' : 'o conteúdo').' deste período terminou. Peça à direção para registrar, com motivo.']);
        }

        if (! $requiresReason && ! $state['periodClosed'] && ! $late) {
            return null;
        }

        $reason = trim($reason ?? '');
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['motivo' => 'Informe o motivo, de 10 a 500 caracteres.']);
        }
        abort_unless($recent, 403, 'Confirme novamente o segundo fator antes de registrar uma correção.');

        return $reason;
    }
}
