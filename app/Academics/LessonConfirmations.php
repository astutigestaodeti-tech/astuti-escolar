<?php

namespace App\Academics;

use App\Audit\AuditTrail;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\LessonConfirmation;
use App\Models\Tenant\LessonRecord;
use App\Models\Tenant\SchoolClass;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class LessonConfirmations
{
    public function __construct(private readonly LessonDiary $diary, private readonly DiaryCalendar $calendar, private readonly LessonForecast $forecast) {}

    public function applies(SchoolClass $class, ?string $component): bool
    {
        return $component !== null && ! $this->diary->polivalent($class);
    }

    public function current(SchoolClass $class, Carbon $date, string $component): ?LessonConfirmation
    {
        return $this->query($class, $component)->whereDate('lesson_date', $date->toDateString())->orderByDesc('version')->first();
    }

    public function assignments(SchoolClass $class, Carbon $date, string $component): Collection
    {
        return ClassTeacherAssignment::query()->where('school_class_id', $class->id)
            ->where('curricular_component_id', $component)
            ->whereDate('starts_on', '<=', $date->toDateString())
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $date->toDateString()))
            ->whereHas('staffMember', fn ($query) => $query->where('school_id', $class->school_id)->where('role', 'teacher'))
            ->with('staffMember')->orderBy('id')->get();
    }

    public function actorAssignment(SchoolClass $class, Carbon $date, string $component, User $actor): ?ClassTeacherAssignment
    {
        return $this->assignments($class, $date, $component)->first(fn (ClassTeacherAssignment $assignment): bool => (
            $assignment->staffMember !== null && ! $assignment->staffMember->trashed()
            && $assignment->staffMember->status === 'active'
            && $assignment->starts_on->lte(today()) && ($assignment->ends_on === null || $assignment->ends_on->gte(today()))
            && filled($assignment->staffMember->institutional_email) && filled($actor->email)
            && mb_strtolower(trim($assignment->staffMember->institutional_email)) === mb_strtolower(trim($actor->email))
        ));
    }

    public function planned(SchoolClass $class, Carbon $date, string $component): ?int
    {
        $data = $this->forecast->forRange($class, $component, $date, $date);

        return $data['unit'] === 'lesson' ? ($data['dates'][$date->toDateString()]['lessons'] ?? null) : null;
    }

    /** O chamador deve manter o lock da turma e a transação do conteúdo. */
    public function save(SchoolClass $class, Carbon $date, string $component, array $data, User $actor, bool $director, bool $recent): void
    {
        $ownAssignment = $director ? null : $this->actorAssignment($class, $date, $component, $actor);
        abort_unless($director || $ownAssignment !== null, 403);
        $this->requireFields($data);
        $hash = hash('sha256', json_encode([$class->id, $date->toDateString(), $component, $actor->id, $data], JSON_THROW_ON_ERROR));
        $replay = LessonConfirmation::query()->where('operation_id', $data['confirmation_operation_id'])->first();
        if ($replay !== null) {
            if (! hash_equals($replay->request_sha256, $hash)) {
                $this->invalid('confirmation_operation_id', 'Esta operação já foi utilizada. Reabra o formulário.');
            }

            return;
        }

        $state = $this->calendar->state($class, $date, lock: true);
        $reason = $this->calendar->authorize($state, $director, $director || $date->lt(today()), $recent, $data['motivo'] ?? null, 'conteudo', 'conteudo');
        $current = $this->current($class, $date, $component);
        if (($current?->version ?? 0) !== (int) $data['confirmation_version']) {
            $this->invalid('confirmation_version', 'A confirmação mudou. Reabra o formulário.');
        }
        $given = (int) $data['aulas_dadas'];
        $notGiven = (int) $data['aulas_nao_dadas'];
        $notGivenReason = $data['motivo_nao_dadas'] ?? null;
        if ($given + $notGiven > 24 || ($notGiven > 0) !== ($notGivenReason !== null)) {
            $this->invalid('motivo_nao_dadas', 'Informe o motivo da aula não dada somente quando houver aulas não dadas, e até 24 aulas no total.');
        }

        $assignment = $ownAssignment;
        if ($director && $given > 0) {
            $assignment = $this->assignments($class, $date, $component)->firstWhere('id', $data['docente_atribuicao'] ?? null);
        }
        if ($given > 0 && $assignment === null) {
            $this->invalid('docente_atribuicao', 'Selecione o docente atribuído ao componente na data da aula.');
        }
        if (! $director && filled($data['docente_atribuicao'] ?? null) && $data['docente_atribuicao'] !== $ownAssignment?->id) {
            abort(403);
        }

        $origin = $data['reposicao_data'] ?? null;
        $replacementCount = 0;
        if ($origin !== null) {
            if ($origin >= $date->toDateString() || $origin < $class->schoolYear->start_date->toDateString()) {
                $this->invalid('reposicao_data', 'Informe uma data anterior no mesmo ano letivo.');
            }
            $original = $this->current($class, Carbon::parse($origin), $component);
            $replacementCount = $original?->not_given_count ?? 0;
            if ($replacementCount === 0 || $given < $replacementCount) {
                $this->invalid('reposicao_data', 'A reposição deve cobrir todas as aulas não dadas na data original.');
            }
        }
        // Somente as revisões vigentes contam para detectar vínculos de reposição.
        $linked = $this->query($class, $component)->selectRaw('DISTINCT ON (lesson_date) *')
            ->orderBy('lesson_date')->orderByDesc('version')->get();
        if ($origin !== null && $linked->contains(fn (LessonConfirmation $row): bool => (
            $row->replacement_date?->toDateString() === $origin && ! $row->lesson_date->isSameDay($date)
        ))) {
            $this->invalid('reposicao_data', 'Esta data original já possui reposição.');
        }
        if ($linked->contains(fn (LessonConfirmation $row): bool => (
            $row->replacement_date?->isSameDay($date) && $row->replacement_count !== $notGiven
        ))) {
            $this->invalid('aulas_nao_dadas', 'Confira a reposição vinculada antes de alterar a quantidade não dada.');
        }

        $planned = $this->planned($class, $date, $component);
        $regular = $given - $replacementCount;
        $requiresReview = $origin !== null || ($given > 0 && ($planned === null || $regular > $planned));
        $facts = [
            'given_count' => $given, 'not_given_count' => $notGiven, 'not_given_reason' => $notGivenReason,
            'replacement_date' => $origin, 'replacement_count' => $replacementCount,
            'teacher_assignment_id' => $given > 0 ? $assignment->id : null,
            'taught_by' => $given > 0 ? $assignment->staff_member_id : null,
        ];
        $previousFacts = $current?->only(array_keys($facts));
        if ($previousFacts !== null) {
            $previousFacts['replacement_date'] = $current->replacement_date?->toDateString();
        }
        $sameFacts = $previousFacts === $facts;
        $review = (bool) ($data['conferir_aulas'] ?? false);
        if ($review) {
            abort_unless($director && $recent, 403);
            if ($current?->review_state !== 'pending' || ! $sameFacts) {
                $this->invalid('conferir_aulas', 'Confira a revisão pendente sem alterar os dados; se precisar corrigir, registre antes uma nova revisão.');
            }
        }
        $reviewedBy = $review ? $actor->id : ($sameFacts ? $current?->reviewed_by : null);
        $reviewedAt = $review ? now() : ($sameFacts ? $current?->reviewed_at : null);
        $reviewState = ($requiresReview || ($sameFacts && $current?->review_state === 'pending')) && $reviewedBy === null ? 'pending' : 'confirmed';

        $record = LessonRecord::query()->where('school_class_id', $class->id)->whereDate('lesson_date', $date->toDateString())
            ->where('curricular_component_id', $component)->lockForUpdate()->first();
        if (($record?->version ?? 0) !== (int) $data['versao']) {
            $this->invalid('versao', 'O conteúdo mudou. Confira a versão atual.');
        }
        if ($given > 0 && ! filled($data['conteudo'] ?? null)) {
            $this->invalid('conteudo', 'Informe o conteúdo das aulas dadas.');
        }
        if (filled($data['conteudo'] ?? null)) {
            $record = $this->diary->save($class, $date, $component, $data, $actor->id, $director, $recent);
        } elseif (filled($data['atividade'] ?? null) || $data['bncc_codes'] !== []) {
            $this->invalid('conteudo', 'Informe o conteúdo ou deixe atividade e BNCC vazios.');
        }

        $confirmation = LessonConfirmation::query()->create([
            ...$facts, 'id' => Str::uuid()->toString(), 'school_class_id' => $class->id,
            'lesson_date' => $date->toDateString(), 'curricular_component_id' => $component,
            'lesson_record_id' => $record?->id, 'recorded_by' => $actor->id,
            'version' => ($current?->version ?? 0) + 1, 'operation_id' => $data['confirmation_operation_id'],
            'request_sha256' => $hash, 'review_state' => $reviewState, 'reviewed_by' => $reviewedBy,
            'reviewed_at' => $reviewedAt, 'closed_period_correction_by' => $state['periodClosed'] ? $actor->id : null,
            'correction_reason' => $reason, 'created_at' => now(),
        ]);
        $metadata = ['version', 'review_state', 'school_class_id', 'curricular_component_id', 'lesson_date', 'replacement_count'];
        app(AuditTrail::class)->record('tenant', 'lesson_confirmation.created', LessonConfirmation::class, $confirmation->id,
            $current?->only($metadata), $confirmation->only($metadata));
    }

    private function query(SchoolClass $class, string $component): Builder
    {
        return LessonConfirmation::query()->where('school_class_id', $class->id)->where('curricular_component_id', $component);
    }

    private function requireFields(array $data): void
    {
        foreach (['aulas_dadas', 'aulas_nao_dadas', 'confirmation_version', 'confirmation_operation_id'] as $field) {
            if (! isset($data[$field])) {
                $this->invalid($field, 'Confirme as quantidades de aulas e reabra o formulário se necessário.');
            }
        }
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
