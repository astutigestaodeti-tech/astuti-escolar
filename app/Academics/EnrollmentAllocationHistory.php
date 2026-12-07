<?php

namespace App\Academics;

use App\Audit\AuditActor;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** Somente fatos conhecidos a partir do registro; intervalos de dia [início, fim). */
final class EnrollmentAllocationHistory
{
    public const TABLE = 'enrollment_class_allocations';

    public const DEPLOYMENT = 'estado na implantação';

    /** Carga inicial, somente na janela exclusiva de implantação. Idempotente por vínculo. */
    public static function seedCurrent(): int
    {
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db): int {
            $db->statement('LOCK TABLE enrollment_class_allocations IN SHARE ROW EXCLUSIVE MODE');

            return $db->affectingStatement(<<<'SQL'
                INSERT INTO enrollment_class_allocations
                    (id, enrollment_id, school_id, school_year_id, school_class_id, inep_stage_code,
                     class_inep_stage_code, class_type, valid_from, recorded_at, source, reason)
                SELECT gen_random_uuid(), e.id, e.school_id, e.school_year_id, e.school_class_id, e.inep_stage_code,
                    c.inep_stage_code, c.class_type, ?, ?, ?, 'Carga inicial sem reconstrução do passado'
                FROM student_enrollments e LEFT JOIN school_class_census c ON c.school_class_id = e.school_class_id
                WHERE e.status = 'active' AND e.deleted_at IS NULL AND e.ended_at IS NULL
                    AND NOT EXISTS (SELECT 1 FROM enrollment_class_allocations a WHERE a.enrollment_id = e.id)
                SQL, [today()->toDateString(), now(), self::DEPLOYMENT]);
        });
    }

    /** Leitura da vigência de dia [início, fim), incluindo somente intervalos não vazios. */
    public static function atDate(string $date): Builder
    {
        return DB::connection('tenant')->table(self::TABLE)
            ->where('valid_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', $date));
    }

    private function rows(string $id): Builder
    {
        $db = DB::connection('tenant');
        if ($db->transactionLevel() === 0) {
            throw new LogicException('A alocação deve ser gravada na transação do vínculo.');
        }

        return $db->table(self::TABLE)->where('enrollment_id', $id);
    }

    public function close(StudentEnrollment $entry, string $effective): void
    {
        $open = $this->rows($entry->id)->whereNull('valid_until')->lockForUpdate()->first();
        if ($open !== null) {
            $this->rows($entry->id)->where('id', $open->id)->whereNull('valid_until')
                ->update(['valid_until' => max($effective, $open->valid_from)]);
        }
    }

    /** O chamador mantém as travas da turma e do vínculo; não voltar aos pais. */
    public function record(StudentEnrollment $entry, string $source, string $reason, ?string $effective = null, ?string $actor = null): void
    {
        if ($entry->trashed() || $entry->status !== 'active' || $entry->ended_at !== null) {
            return;
        }

        $actor ??= Auth::id() ?? app(AuditActor::class)->current();
        if (! is_string($actor) || ! Str::isUuid($actor)) {
            throw new LogicException('Informe autoria da alocação escolar.');
        }

        $date = max(today()->toDateString(), $effective ?? today()->toDateString(), $entry->started_at?->toDateString() ?? '');
        $census = $entry->school_class_id === null ? null : SchoolClassCensus::query()->find($entry->school_class_id);
        $snapshot = [
            'school_id' => $entry->school_id,
            'school_year_id' => $entry->school_year_id,
            'school_class_id' => $entry->school_class_id,
            'inep_stage_code' => $entry->inep_stage_code,
            'class_inep_stage_code' => $census?->inep_stage_code,
            'class_type' => $census?->class_type,
        ];
        $open = $this->rows($entry->id)->whereNull('valid_until')->lockForUpdate()->first();
        if ($open !== null) {
            $same = true;
            foreach ($snapshot as $field => $value) {
                if ($value !== $open->$field) {
                    $same = false;
                    break;
                }
            }
            if ($same) {
                return;
            }
            $date = max($date, $open->valid_from);
            $this->close($entry, $date);
        }
        // Restauração após encerramento vazio/futuro: nunca reabrir ou
        // sobrescrever uma vigência encerrada.
        $last = $this->rows($entry->id)->max('valid_until');
        $date = max($date, $last ?? $date);

        DB::connection('tenant')->table(self::TABLE)->insert([
            'id' => (string) Str::uuid(), 'enrollment_id' => $entry->id, ...$snapshot,
            'valid_from' => $date, 'recorded_at' => now(), 'recorded_by' => $actor,
            'source' => $source, 'reason' => $reason,
        ]);
    }

    public function censusChanged(string $classId): void
    {
        // Turma travada antes do Censo, inclusive no lote. Não ler nomes nem
        // dados pessoais; travar vínculos em ordem estável.
        foreach (StudentEnrollment::query()->where('school_class_id', $classId)->where('status', 'active')
            ->whereNull('ended_at')->orderBy('id')->lockForUpdate()->get() as $entry) {
            $this->record($entry, 'censo', 'Alteração de etapa ou tipo estruturado da turma');
        }
    }
}
