<?php

namespace App\Waitlist;

use App\Audit\AuditTrail;
use App\Import\Students\ImportedGuardianLinker;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\WaitlistRequest;
use App\Students\DuplicateStudents;
use App\Students\EnrollmentAdmission;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class WaitlistAdmission
{
    /** O pedido delimita a busca: nunca oferecer um UUID de outra criança. */
    public function candidates(WaitlistRequest $record): Builder
    {
        return Student::query()->where(function ($query) use ($record): void {
            $query->where(fn ($q) => $q->whereRaw(DuplicateStudents::NAME_KEY." = regexp_replace(public.f_unaccent(lower(btrim(?))), '\\s+', ' ', 'g')", [$record->child_name])
                ->whereDate('birth_date', $record->birth_date->toDateString()));
            if ($record->cpf !== null) {
                $query->orWhere('cpf', $record->cpf);
            }
        });
    }

    public function selectable(WaitlistRequest $record): Builder
    {
        // Não confirmar por homônimo quando ambos têm CPFs incompatíveis.
        return $this->candidates($record)->when($record->cpf !== null,
            fn ($q) => $q->where(fn ($cpf) => $cpf->whereNull('cpf')->orWhere('cpf', $record->cpf)))
            ->whereDate('birth_date', $record->birth_date->toDateString());
    }

    public function capacity(SchoolClass $class): array
    {
        return [
            'occupied' => StudentEnrollment::query()->where('school_class_id', $class->id)->where('status', 'active')->count(),
            'capacity' => $class->capacity === null ? null : (int) $class->capacity,
        ];
    }

    public static function capacityMessage(array $capacity): string
    {
        $occupied = $capacity['occupied'];
        $limit = $capacity['capacity'];
        if ($limit === null) {
            return "Capacidade não informada ($occupied matrículas ativas).";
        }
        if ($limit === 0) {
            return "Ocupação $occupied/0. Capacidade cadastrada zero; confira o cadastro da turma.";
        }
        $percent = (int) round($occupied * 100 / $limit);

        $warning = match (true) {
            $occupied > $limit => ' Aviso: capacidade excedida; matrícula permitida.',
            $occupied === $limit => ' Aviso: turma no limite; nova matrícula permitida.',
            default => '',
        };

        return "Ocupação $occupied/$limit ($percent%).".$warning;
    }

    /**
     * Identidade global, nome, pedido, turma, ano, fechamento, escola, pessoa.
     * O elo existente é suficiente: FK + UNIQUE(enrollment_id) e a linha do
     * pedido travada. Um token representa uma operação, não a identidade.
     * A autorização de destino é conferida novamente sob as travas.
     */
    public function attend(string $requestId, string $classId, string $start, string $relationship,
        ?string $studentId, ?string $operation, string $actor, callable $canManage): array
    {
        return DB::connection('tenant')->transaction(function () use ($requestId, $classId, $start, $relationship, $studentId, $operation, $actor, $canManage): array {
            $admission = app(EnrollmentAdmission::class);
            $admission->lockIdentityCreation();
            $initial = WaitlistRequest::query()->findOrFail($requestId);
            DuplicateStudents::lock($initial->child_name);
            $record = WaitlistRequest::query()->lockForUpdate()->findOrFail($requestId);
            $hash = hash('sha256', json_encode([$requestId, $classId, $start, $relationship, $studentId, $actor], JSON_THROW_ON_ERROR));

            if ($record->enrollment_id !== null) {
                // Clientes antigos não possuem uma confirmação identificável.
                // Apenas reenvio da mesma operação/seleção recebe o recibo.
                if ($operation !== null && $record->status === 'atendido' && $record->enrollment_id === $operation) {
                    $receipt = AuditLog::query()->where('action', 'waitlist.enrolled')
                        ->where('auditable_type', WaitlistRequest::class)->where('auditable_id', $record->id)
                        ->whereRaw("after->>'enrollment_id' = ?", [$operation])->first();
                    $result = $receipt?->after ?? [];
                    $school = isset($result['school_id']) ? School::query()->where('status', 'active')->find($result['school_id']) : null;
                    if (($result['selection_hash'] ?? null) === $hash && $school !== null
                        && $record->preferences()->where('school_id', $school->id)->exists() && $canManage($school)) {
                        return [...$result, 'replayed' => true];
                    }
                }
                throw ValidationException::withMessages(['matricula' => 'Este pedido já foi encerrado ou matriculado. Nada foi gravado.']);
            }
            if (! in_array($record->status, ['aguardando', 'convocado'], true) || $record->student_id !== null) {
                throw ValidationException::withMessages(['matricula' => 'Este pedido já foi encerrado ou matriculado. Nada foi gravado.']);
            }

            $class = SchoolClass::query()->whereIn('status', ['active', 'planned'])->lockForUpdate()->find($classId);
            $year = $class === null ? null : SchoolYear::query()->whereIn('status', ['active', 'planned'])->lockForUpdate()->find($class->school_year_id);
            $closure = $class === null ? null : ClassYearClosure::query()->lockForUpdate()->find($class->id);
            $school = $class === null ? null : School::query()->where('status', 'active')->lockForUpdate()->find($class->school_id);
            if ($class === null || $year === null || (int) $year->year !== $record->intake_year || $closure?->closed_at !== null
                || $school === null || ! $record->preferences()->where('school_id', $school->id)->exists() || ! $canManage($school)) {
                throw ValidationException::withMessages(['school_class_id' => 'Escolha uma turma aberta do ano de ingresso em uma escola de preferência que você pode gerir.']);
            }
            if ($start < $year->start_date->toDateString() || $start > $year->end_date->toDateString()) {
                throw ValidationException::withMessages(['started_at' => 'A data de início precisa estar dentro do ano letivo '.$year->year.'.']);
            }
            if ($operation !== null && StudentEnrollment::withTrashed()->whereKey($operation)->exists()) {
                throw ValidationException::withMessages(['matricula' => 'Esta confirmação já foi utilizada. Consulte novamente o pedido.']);
            }
            if ($studentId !== null) {
                $student = $this->selectable($record)->whereKey($studentId)->lockForUpdate()->first();
                if ($student === null) {
                    throw ValidationException::withMessages(['matricula' => 'A identidade selecionada mudou. Confira novamente a criança do pedido.']);
                }
                // O atendimento não sobrescreve ficha, endereço ou responsáveis
                // da pessoa existente. A conferência desses dados é separada.
            } else {
                if ($this->candidates($record)->withTrashed()->exists() || DuplicateStudents::exists($record->child_name, $record->birth_date->toDateString())) {
                    throw ValidationException::withMessages(['matricula' => 'Já existe na rede um cadastro compatível. Localize e selecione a criança existente. Nada foi gravado.']);
                }
                $student = Student::query()->create([
                    'id' => (string) Str::uuid(),
                    'full_name' => $record->child_name,
                    'birth_date' => $record->birth_date->toDateString(),
                    'cpf' => $record->cpf,
                    ...$record->only(['address_street', 'address_number', 'address_complement', 'address_district', 'address_city', 'address_state', 'postal_code']),
                ]);
            }

            try {
                $entry = $admission->create([
                    'id' => $operation ?? (string) Str::uuid(), 'student_id' => $student->id,
                    'school_id' => $school->id, 'school_year_id' => $year->id, 'school_class_id' => $class->id,
                    'status' => 'active', 'started_at' => $start,
                ]);
            } catch (ValidationException) {
                throw ValidationException::withMessages(['matricula' => 'Não foi possível registrar o vínculo. Confira a situação acadêmica da criança com a gestão responsável.']);
            }
            if ($studentId === null) {
                (new ImportedGuardianLinker)->link($student, [
                    'name' => $record->guardian_name, 'relationship' => $relationship,
                    'phone' => $record->guardian_phone, 'cpf' => null,
                ]);
            }
            $before = $record->status;
            $record->forceFill(['status' => 'atendido', 'student_id' => $student->id, 'enrollment_id' => $entry->id])->save();
            DB::connection('tenant')->table('waitlist_status_changes')->insert([
                'id' => (string) Str::uuid(), 'waitlist_request_id' => $record->id,
                'previous_status' => $before, 'new_status' => 'atendido',
                'reason' => 'Matrícula vinculada pela lista de espera.',
                'changed_by' => $actor, 'changed_at' => now(),
            ]);
            $result = [
                'status' => 'atendido', 'student_id' => $student->id, 'enrollment_id' => $entry->id,
                'school_id' => $school->id, 'school_class_id' => $class->id, 'selection_hash' => $hash,
                ...$this->capacity($class),
            ];
            app(AuditTrail::class)->record('tenant', 'waitlist.enrolled', WaitlistRequest::class, $record->id, ['status' => $before], $result);

            return [...$result, 'replayed' => false];
        }, 3);
    }
}
