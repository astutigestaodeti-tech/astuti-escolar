<?php

namespace App\Students;

use App\Models\Tenant\StudentGuardian;
use App\Models\Tenant\StudentPickupAuthorization;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Núcleo do bloqueio de retirada. Chamado sob a mesma trava do aluno
 * usada para registrar saída, alterar vínculos e autorizações.
 */
final class PickupRestriction
{
    public function allows(string $studentId, StudentGuardian|StudentPickupAuthorization $candidate): bool
    {
        $connection = DB::connection('tenant');
        if ($connection->transactionLevel() === 0) {
            throw new LogicException('A conferência de retirada exige transação.');
        }
        if ($candidate->student_id !== $studentId) {
            return false;
        }

        $restrictions = $connection->table('student_pickup_restrictions')
            ->where('student_id', $studentId)->whereNull('closed_at')->lockForUpdate()->get();
        if ($restrictions->isEmpty()) {
            return true;
        }

        $type = $candidate instanceof StudentGuardian ? 'guardian' : 'authorization';
        $id = $candidate instanceof StudentGuardian ? $candidate->guardian_id : $candidate->id;
        foreach ($restrictions as $restriction) {
            // Uma restrição sem identidade confirmada exige conferência humana.
            if ($restriction->blocked_type === null || ($restriction->blocked_type === $type && $restriction->blocked_id === $id)) {
                return false;
            }

            $verified = json_decode($restriction->verified_candidates, true, flags: JSON_THROW_ON_ERROR);
            // Nunca autorizar automaticamente novo cadastro, outro tipo de vínculo
            // ou candidato que teve a identidade alterada após a conferência.
            if (! is_array($verified) || ! in_array($this->fingerprint($studentId, $candidate), $verified, true)) {
                return false;
            }
        }

        return true;
    }

    /** Identificador de conferência sem duplicar documentos, nomes ou telefones. */
    public function fingerprint(string $studentId, StudentGuardian|StudentPickupAuthorization $candidate): string
    {
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw new LogicException('Chave da aplicação indisponível.');
        }

        $identity = $candidate instanceof StudentGuardian
            ? ['guardian', $candidate->id, $candidate->guardian_id, $candidate->relationship, $candidate->guardian?->only(['full_name', 'cpf', 'rg_number', 'rg_state', 'phone', 'photo_path'])]
            : ['authorization', $candidate->id, $candidate->only(['full_name', 'relationship', 'document', 'phone', 'expires_at', 'photo_path'])];

        return hash_hmac('sha256', json_encode([$studentId, $identity], JSON_THROW_ON_ERROR), $key);
    }
}
