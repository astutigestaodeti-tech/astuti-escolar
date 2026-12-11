<?php

namespace App\Students;

use App\Audit\AuditTrail;
use App\Auth\SchoolAccess;
use App\EducacaoEspecial\TextoPedagogico;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Núcleo transacional da unificação. Mantém identidades e fatos históricos.
 */
final class StudentMergeService
{
    public function __construct(private readonly StudentMergeInventory $inventory) {}

    public function preview(Request $request, string $kept, string $merged): array
    {
        $this->authorize($request, false);
        $this->validateIds($kept, $merged);
        $db = DB::connection('tenant');
        $students = $this->students($db, $kept, $merged, false);

        return $this->snapshot($db, $students, $kept, $merged, false);
    }

    public function merge(Request $request, string $kept, string $merged, string $preview, mixed $reason, bool $acknowledged): string
    {
        $this->authorize($request, true);
        $this->validateIds($kept, $merged);
        $reason = $this->reason($reason);
        abort_unless(preg_match('/\A[0-9a-f]{64}\z/D', $preview) === 1, 422);
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($request, $db, $kept, $merged, $preview, $reason, $acknowledged): string {
            $actor = $this->authorize($request, true);
            $students = $this->students($db, $kept, $merged, true);
            $previous = $db->table('student_merges')->where('merged_student_id', $merged)
                ->whereNull('reverted_at')->first();
            if ($previous !== null && $previous->kept_student_id === $kept
                && $previous->merged_by === $actor->id && $previous->reason === $reason
                && hash_equals($previous->preview_sha256, $preview)
                && $students[$merged]->merged_into_id === $kept) {
                return $previous->id;
            }
            $plan = $this->snapshot($db, $students, $kept, $merged, true);
            $actor = $this->authorize($request, true);
            $this->refuse($plan['blockers']);
            if (! hash_equals($plan['sha256'], $preview)) {
                $this->refuse(['A prévia mudou. Confira os dois cadastros novamente.']);
            }
            if ($plan['requires_acknowledgement'] && ! $acknowledged) {
                $this->refuse(['Confirme ciência das diferenças e dos avisos da prévia.']);
            }
            $id = (string) Str::uuid();
            $moves = [];
            foreach (StudentMergeInventory::MUTABLE as $table => $columns) {
                $key = $columns[0];
                foreach ($this->inventory->for($plan['state'][$table], $merged) as $row) {
                    $rowId = $row[$key];
                    if (in_array($rowId, $plan['retained'][$table] ?? [], true)) {
                        continue;
                    }
                    $changed = $db->table($table)->where($key, $rowId)->where('student_id', $merged)
                        ->update(['student_id' => $kept]);
                    if ($changed !== 1) {
                        $this->refuse(['Referência alterada: '.$table.'.']);
                    }
                    $moves[] = [
                        'merge_id' => $id,
                        'position' => count($moves) + 1,
                        'table_name' => $table,
                        'row_id' => $rowId,
                        'from_student_id' => $merged,
                        'to_student_id' => $kept,
                    ];
                }
            }
            $at = now();
            $db->table('students')->where('id', $merged)->update(['merged_into_id' => $kept, 'merged_at' => $at]);
            $post = $this->fingerprint($this->students($db, $kept, $merged, false), $this->inventory->read($db, [$kept, $merged], false));
            $db->table('student_merges')->insert([
                'id' => $id, 'kept_student_id' => $kept, 'merged_student_id' => $merged,
                'reason' => $reason, 'merged_by' => $actor->id, 'merged_at' => $at,
                'preview_sha256' => $preview, 'post_state_sha256' => $post,
                'original_school_ids' => json_encode(array_values(array_unique(array_column(array_filter(
                    $this->inventory->for($plan['state']['student_enrollments'], $merged),
                    fn (array $row): bool => $row['status'] === 'active' && $row['deleted_at'] === null,
                ), 'school_id'))), JSON_THROW_ON_ERROR),
            ]);
            foreach (array_chunk($moves, 200) as $chunk) {
                $db->table('student_merge_moves')->insert($chunk);
            }
            $this->audit('student.merged', $id, $kept, $merged, count($moves), $actor);

            return $id;
        }, 3);
    }

    public function revert(Request $request, string $id, mixed $reason): void
    {
        $this->authorize($request, true);
        abort_unless(Str::isUuid($id), 404);
        $reason = $this->reason($reason);
        $db = DB::connection('tenant');

        $db->transaction(function () use ($request, $db, $id, $reason): void {
            $actor = $this->authorize($request, true);
            $record = $db->table('student_merges')->where('id', $id)->first();
            abort_if($record === null, 404);
            $kept = $record->kept_student_id;
            $merged = $record->merged_student_id;
            $students = $this->students($db, $kept, $merged, true);
            $record = $db->table('student_merges')->where('id', $id)->lockForUpdate()->first();
            if ($record->reverted_at !== null) {
                if ($record->reverted_by === $actor->id && $record->revert_reason === $reason) {
                    return;
                }
                $this->refuse(['Esta unificação já foi desfeita.']);
            }
            if ($students[$merged]->merged_into_id !== $kept || $students[$kept]->merged_into_id !== null
                || ! $this->inventory->schemaMatches($db)) {
                $this->refuse(['A identidade ou o inventário mudou desde a unificação.']);
            }
            $state = $this->inventory->read($db, [$kept, $merged], true);
            $moves = $db->table('student_merge_moves')->where('merge_id', $id)->orderByDesc('position')->get();
            $blockers = [];
            foreach ($moves as $move) {
                if (! isset(StudentMergeInventory::MUTABLE[$move->table_name])
                    || $move->from_student_id !== $merged || $move->to_student_id !== $kept) {
                    $blockers[] = 'Movimento fora do contrato.';

                    continue;
                }
                $key = StudentMergeInventory::key($move->table_name);
                $lookup = $key === 'student_id' ? $kept : $move->row_id;
                if (! $db->table($move->table_name)->where($key, $lookup)->where('student_id', $kept)->exists()) {
                    $blockers[] = 'Referência mudou: '.$move->table_name.'.';
                }
            }
            if (! hash_equals($record->post_state_sha256, $this->fingerprint($students, $state))) {
                $blockers[] = 'Há registros novos ou alterados desde a unificação. Confira os vínculos dos dois cadastros.';
            }
            $this->refuse(array_values(array_unique($blockers)));
            $actor = $this->authorize($request, true);

            $db->table('students')->where('id', $merged)->update(['merged_into_id' => null, 'merged_at' => null]);
            foreach ($moves as $move) {
                $key = StudentMergeInventory::key($move->table_name);
                $lookup = $key === 'student_id' ? $kept : $move->row_id;
                if ($db->table($move->table_name)->where($key, $lookup)->where('student_id', $kept)
                    ->update(['student_id' => $merged]) !== 1) {
                    $this->refuse(['Referência mudou: '.$move->table_name.'.']);
                }
            }
            $db->table('student_merges')->where('id', $id)->update([
                'reverted_by' => $actor->id, 'reverted_at' => now(), 'revert_reason' => $reason,
            ]);
            $this->audit('student.merge_reverted', $id, $kept, $merged, $moves->count(), $actor);
        }, 3);
    }

    public function reversalPreview(Request $request, string $id): array
    {
        $this->authorize($request, false);
        abort_unless(Str::isUuid($id), 404);
        $db = DB::connection('tenant');
        $record = $db->table('student_merges')->where('id', $id)->first();
        abort_if($record === null, 404);
        $students = $this->students($db, $record->kept_student_id, $record->merged_student_id, false);
        $blocks = [];
        if ($record->reverted_at !== null) {
            $blocks[] = 'Esta unificação já foi desfeita.';
        } elseif (! $this->inventory->schemaMatches($db)) {
            $blocks[] = 'Inventário de referências divergente.';
        } else {
            $state = $this->inventory->read($db, [$record->kept_student_id, $record->merged_student_id], false);
            if (! hash_equals($record->post_state_sha256, $this->fingerprint($students, $state))) {
                $blocks[] = 'Há registros novos ou alterados desde a unificação. Confira os vínculos.';
            }
            foreach ($db->table('student_merge_moves')->where('merge_id', $id)->orderByDesc('position')->get() as $move) {
                if (! isset(StudentMergeInventory::MUTABLE[$move->table_name])) {
                    $blocks[] = 'Movimento fora do contrato.';

                    continue;
                }
                $key = StudentMergeInventory::key($move->table_name);
                if (! $db->table($move->table_name)->where($key, $key === 'student_id' ? $record->kept_student_id : $move->row_id)
                    ->where('student_id', $record->kept_student_id)->exists()) {
                    $blocks[] = 'Referência mudou: '.$move->table_name.'.';
                }
            }
        }

        return [
            'record' => $record,
            'kept' => $this->masked($students[$record->kept_student_id]),
            'merged' => $this->masked($students[$record->merged_student_id]),
            'blockers' => array_values(array_unique($blocks)),
        ];
    }

    private function authorize(Request $request, bool $write): User
    {
        $actor = $request->user()?->fresh();
        $context = app(TenantContext::class);
        abort_unless($actor instanceof User && $context->hasActive()
            && app(SchoolAccess::class)->managesMunicipality($actor, $context->current()), 403);
        abort_if($write && ! app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);

        return $actor;
    }

    private function validateIds(string $kept, string $merged): void
    {
        abort_unless(Str::isUuid($kept) && Str::isUuid($merged), 404);
        if (strtolower($kept) === strtolower($merged)) {
            $this->refuse(['Escolha dois cadastros diferentes.']);
        }
        abort_unless($kept === strtolower($kept) && $merged === strtolower($merged), 422);
    }

    private function reason(mixed $reason): string
    {
        if (TextoPedagogico::motivo($reason) !== null || mb_strlen($reason) < 10) {
            throw ValidationException::withMessages(['motivo' => 'Informe motivo válido de 10 a 500 caracteres, sem conteúdo clínico.']);
        }

        return $reason;
    }

    /** Travas consultivas e de linha na mesma ordem, independentemente do sentido. */
    private function students(Connection $db, string $kept, string $merged, bool $lock): array
    {
        $ids = [$kept, $merged];
        sort($ids);
        if ($lock) {
            foreach ($ids as $id) {
                $db->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['astuti-unificacao-aluno:'.$id]);
            }
        }
        $query = $db->table('students')->whereIn('id', $ids)->orderBy('id')
            ->select(['id', 'full_name', 'birth_date', 'cpf', 'rg_number', 'birth_certificate', 'ra', 'deleted_at', 'merged_into_id', 'merged_at'])
            ->selectRaw('xmin::text AS row_version, ctid::text AS row_location');
        if ($lock) {
            $query->lockForUpdate();
        }
        $rows = $query->get()->keyBy('id')->all();
        abort_unless(count($rows) === 2, 404);

        return $rows;
    }

    private function snapshot(Connection $db, array $students, string $kept, string $merged, bool $lock): array
    {
        $blocks = [];
        $state = [];
        if (! $this->inventory->schemaMatches($db)) {
            $blocks[] = 'Inventário de referências divergente. A operação exige revisão técnica.';
        } else {
            $state = $this->inventory->read($db, [$kept, $merged], $lock);
            $blocks = $this->inventory->blockers($state, $kept, $merged);
        }
        if ($students[$merged]->merged_into_id !== null) {
            $blocks[] = 'O cadastro de origem já está unificado.';
        }
        if ($students[$kept]->merged_into_id !== null) {
            $blocks[] = 'O cadastro mantido já está unificado.';
        }
        if ($students[$kept]->deleted_at !== null || $students[$merged]->deleted_at !== null) {
            $blocks[] = 'Há cadastro arquivado.';
        }
        if ($db->table('students')->where('merged_into_id', $merged)->exists()) {
            $blocks[] = 'O cadastro de origem mantém outras unificações ativas. Não são permitidas cadeias.';
        }
        $retention = $state === [] ? ['retained' => [], 'warnings' => []] : $this->inventory->retention($state, $kept, $merged);
        $counts = [];
        foreach ($state as $table => $rows) {
            if (! isset(StudentMergeInventory::MUTABLE[$table]) && ! isset(StudentMergeInventory::HISTORICAL[$table])) {
                continue;
            }
            $count = count($this->inventory->for($rows, $merged));
            $stay = isset(StudentMergeInventory::HISTORICAL[$table]) ? $count : count($retention['retained'][$table] ?? []);
            $counts[$table] = ['move' => $count - $stay, 'stay' => $stay];
        }
        $a = $students[$kept];
        $b = $students[$merged];
        $differences = [];
        foreach (['full_name', 'birth_date', 'cpf', 'rg_number', 'birth_certificate', 'ra'] as $field) {
            $differences[$field] = $a->$field !== $b->$field;
        }

        return [
            'kept' => $this->masked($a), 'merged' => $this->masked($b),
            'differences' => $differences, 'counts' => $counts,
            'blockers' => array_values(array_unique($blocks)),
            'warnings' => $retention['warnings'],
            'requires_acknowledgement' => $differences['full_name'] || $differences['birth_date'] || $retention['warnings'] !== [],
            // A assinatura pós-operação continua no formato do #519, inclusive para unificações antigas.
            'sha256' => $this->fingerprint($students, $state, [$kept, $merged, $retention]),
            ...($lock ? ['state' => $state, 'retained' => $retention['retained']] : []),
        ];
    }

    private function masked(object $student): array
    {
        $fields = ['id' => $student->id, 'full_name' => $student->full_name, 'birth_date' => $student->birth_date];
        foreach (['cpf', 'rg_number', 'birth_certificate', 'ra'] as $field) {
            $fields[$field] = $student->$field === null || $student->$field === ''
                ? 'Não informado' : '********';
        }

        return $fields;
    }

    private function fingerprint(array $students, array $state, array $direction = []): string
    {
        $ids = [];
        foreach ($students as $student) {
            $ids[] = [$student->id, $student->row_version, $student->row_location, $student->merged_into_id];
        }

        // BOLSA02: uma tabela social vazia não modifica a assinatura
        // de unificações registradas antes da sua criação.
        if (($state['student_social_benefits'] ?? []) === []) {
            unset($state['student_social_benefits']);
        }

        // Identificadores e tokens MVCC, não o conteúdo dos registros.
        return hash('sha256', json_encode([$direction, $ids, $state], JSON_THROW_ON_ERROR));
    }

    private function refuse(array $blockers): void
    {
        if ($blockers !== []) {
            throw ValidationException::withMessages(['unificacao' => $blockers]);
        }
    }

    private function audit(string $action, string $id, string $kept, string $merged, int $count, User $actor): void
    {
        app(AuditTrail::class)->record('tenant', $action, 'student_merge', $id, after: [
            'kept_student_id' => $kept, 'merged_student_id' => $merged, 'move_count' => $count,
        ], userId: $actor->id, role: 'municipal_manager');
    }
}
