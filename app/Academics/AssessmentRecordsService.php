<?php

namespace App\Academics;

use App\Audit\AuditTrail;
use App\EducacaoEspecial\TextoPedagogico;
use App\Models\Platform\Municipality;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\DescriptiveAssessment;
use App\Models\Tenant\ExternalAssessment;
use App\Models\Tenant\ExternalAssessmentEquivalence;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentEnrollment;
use App\Security\TwoFactorSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AssessmentRecordsService
{
    public function roles(Request $request, string $municipalityId, string $schoolId): array
    {
        return DB::connection('platform')->table('memberships as membership')
            ->join('school_scopes as scope', 'scope.membership_id', '=', 'membership.id')
            ->where('membership.user_id', $request->user()->id)->where('membership.municipality_id', $municipalityId)
            ->where('membership.status', 'active')->where('scope.school_id', $schoolId)->pluck('membership.role')->all();
    }

    /** A ficha e a turma usam a mesma validação, transação, revisão e auditoria. */
    public function store(Request $request, Municipality $municipality, School $school, StudentEnrollment $enrollment, AssessmentCalculation $calculation, ?string $expectedClass = null): array
    {
        $data = $request->validate([
            'periodo' => ['required', 'uuid'],
            'action' => ['required', Rule::in($expectedClass === null ? ['author', 'review', 'intake', 'equivalence'] : ['author', 'review'])],
            'policy_version' => ['required', 'integer', 'min:0'],
            'revision' => ['required_if:action,author,review,equivalence', 'nullable', 'integer', 'min:0'],
            'opinion' => ['required_if:action,author', 'nullable', 'string', 'max:4000'],
            'external_id' => ['required_if:action,equivalence', 'nullable', 'uuid'],
            'component' => ['required_if:action,intake', 'nullable', 'uuid'],
            'source_school' => ['required_if:action,intake', 'nullable', 'string', 'max:180'],
            'source_document' => ['required_if:action,intake', 'nullable', 'string', 'max:180'],
            'source_grade' => ['required_if:action,intake', 'nullable', 'string', 'max:40'],
            'source_scale' => ['required_if:action,intake', 'nullable', 'string', 'max:80'],
            'equivalent_grade' => ['present_if:action,equivalence', 'nullable', 'string', 'max:40'],
            'reason' => ['required_if:action,equivalence', 'nullable', 'string', 'max:500'],
        ]);
        DB::connection('tenant')->transaction(function () use ($request, $municipality, $school, $enrollment, $calculation, $data, $expectedClass): void {
            $class = SchoolClass::query()->where('school_id', $school->id)->where('status', 'active')->lockForUpdate()->findOrFail($enrollment->school_class_id);
            abort_if($expectedClass !== null && $class->id !== $expectedClass, 403);
            if ($expectedClass !== null) {
                abort_unless(app(LessonAccess::class)->canViewOpinions($request->user(), $municipality, $school, $class), 403);
            }
            $year = app(SchoolYearWriteGuard::class)->lock($class->school_year_id);
            $period = AcademicPeriod::query()->where('school_year_id', $year->id)->lockForUpdate()->findOrFail($data['periodo']);
            $date = today()->min($period->ends_on);
            $calendar = app(DiaryCalendar::class);
            $state = $calendar->state($class, $date, true);
            $state['dateAllowed'] = $state['dateAllowed'] && $date->gte($period->starts_on);
            $state['periodClosed'] = $period->closed_at !== null;
            $entry = StudentEnrollment::query()->where('school_class_id', $class->id)->where('school_year_id', $year->id)
                ->where('school_id', $school->id)->where('student_id', $enrollment->student_id)->where('status', 'active')
                ->whereHas('student', fn ($query) => $query->whereNull('deleted_at'))->lockForUpdate()->findOrFail($enrollment->id);
            abort_unless(app(LessonAccess::class)->canViewReport($request->user(), $municipality, $school, $entry), 403);
            $code = AssessmentStage::classCode($class);
            $policy = $calculation->forEnrollment($calculation->policies($year->id), $code, $entry);
            if (in_array($data['action'], ['author', 'review'], true)) {
                $state['periodClosed'] = app(AssessmentLaunchWindows::class)->resolve($period, $school->id, AssessmentStage::forEnrollment($code, $entry))['closed'];
            }
            $reason = $calendar->authorize($state, $data['action'] !== 'author', $data['action'] === 'equivalence',
                app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $request->user()), $data['reason'] ?? null, 'periodo');
            if ($policy['version'] !== (int) $data['policy_version']) {
                throw ValidationException::withMessages(['policy_version' => 'A política mudou. Atualize a página.']);
            }
            $roles = $this->roles($request, $municipality->id, $school->id);
            $action = $data['action'];
            abort_unless(match ($action) {
                'author' => app(GradeAccess::class)->isAssignedTeacher($request->user(), $municipality, $school, $class, $date),
                'review' => in_array('school_coordinator', $roles, true),
                'intake' => in_array('school_secretary', $roles, true),
                'equivalence' => in_array('school_director', $roles, true),
            }, 403);
            // Receber documento histórico não altera nota local. Após fechar,
            // a recepção também exige motivo e 2FA recente; autoria permanece vedada.
            if (in_array($action, ['author', 'review'], true)) {
                if (! AssessmentProvenance::hasOpinion($policy)) {
                    throw ValidationException::withMessages(['action' => 'A política da etapa não prevê parecer descritivo.']);
                }
                $previous = DescriptiveAssessment::query()->where('student_enrollment_id', $entry->id)
                    ->where('academic_period_id', $period->id)
                    ->orderByDesc('revision')->first();
                if ((int) $data['revision'] !== ($previous?->revision ?? 0)) {
                    throw ValidationException::withMessages(['revision' => 'Parecer alterado. Atualize a página.']);
                }
                if ($action === 'review') {
                    if ($previous === null || $previous->reviewed_at !== null || $previous->school_class_id !== $class->id) {
                        throw ValidationException::withMessages(['revision' => 'Não há parecer vigente pendente de revisão.']);
                    }
                    if ($reason !== null) {
                        $this->validarTexto($reason, 'motivo', 500);
                    }
                    $before = $previous->toArray();
                    $previous->forceFill(['reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'review_reason' => $reason])->save();
                    app(AuditTrail::class)->record('tenant', 'academic.descriptive.reviewed', DescriptiveAssessment::class, $previous->id,
                        $before, [...$previous->toArray(), 'reason_changed' => $reason !== null]);

                    return;
                }
                $opinion = trim($data['opinion']);
                if ($opinion === '') {
                    throw ValidationException::withMessages(['opinion' => 'Informe o parecer descritivo.']);
                }
                $this->validarTexto($opinion, 'opinion', 4000);
                $record = DescriptiveAssessment::query()->create([
                    'id' => Str::uuid()->toString(), 'student_enrollment_id' => $entry->id, 'school_class_id' => $class->id,
                    'academic_period_id' => $period->id, 'assessment_policy_id' => $policy['id'],
                    'revision' => ($previous?->revision ?? 0) + 1, 'opinion' => $opinion,
                    'author_id' => $request->user()->id, 'created_at' => now(),
                ]);
                app(AuditTrail::class)->record('tenant', 'academic.descriptive.authored', DescriptiveAssessment::class, $record->id,
                    $previous?->toArray(), $record->toArray());

                return;
            }
            if ($action === 'intake') {
                $component = CurricularComponent::query()->where('active', true)->findOrFail($data['component']);
                foreach (['source_school', 'source_document', 'source_grade', 'source_scale'] as $field) {
                    if (trim($data[$field]) === '') {
                        throw ValidationException::withMessages([$field => 'Informe o valor original do documento.']);
                    }
                }
                $record = ExternalAssessment::query()->create([
                    'id' => Str::uuid()->toString(), 'student_enrollment_id' => $entry->id, 'school_class_id' => $class->id,
                    'academic_period_id' => $period->id, 'curricular_component_id' => $component->id,
                    'source_school' => trim($data['source_school']), 'source_document' => trim($data['source_document']),
                    'source_grade' => trim($data['source_grade']), 'source_scale' => trim($data['source_scale']),
                    'recorded_by' => $request->user()->id, 'created_at' => now(), 'intake_reason' => $reason,
                ]);
                app(AuditTrail::class)->record('tenant', 'academic.external_assessment.received', ExternalAssessment::class, $record->id,
                    null, [...$record->toArray(), 'reason_changed' => $reason !== null]);

                return;
            }
            $record = ExternalAssessment::query()->where('student_enrollment_id', $entry->id)->where('school_class_id', $class->id)
                ->where('academic_period_id', $period->id)->lockForUpdate()->findOrFail($data['external_id']);
            $previous = $record->equivalences()->orderByDesc('revision')->first();
            if ((int) $data['revision'] !== ($previous?->revision ?? 0)) {
                throw ValidationException::withMessages(['revision' => 'Equivalência alterada. Atualize a página.']);
            }
            $grade = $data['equivalent_grade'] ?? null;
            if ($grade !== null && $grade !== '') {
                $valid = $policy['form'] === 'concept' ? in_array($grade, $policy['concepts'], true) : $calculation->validGrade($grade, $policy);
                if (! $valid) {
                    throw ValidationException::withMessages(['equivalent_grade' => 'Equivalência incompatível com a política da etapa.']);
                }
            }
            $decision = $record->equivalences()->create([
                'id' => Str::uuid()->toString(), 'assessment_policy_id' => $policy['id'],
                'revision' => ($previous?->revision ?? 0) + 1, 'equivalent_grade' => $grade,
                'reason' => $reason, 'decided_by' => $request->user()->id, 'created_at' => now(),
            ]);
            app(AuditTrail::class)->record('tenant', 'academic.external_assessment.equivalence', ExternalAssessmentEquivalence::class,
                $decision->id, $previous?->toArray(), [...$decision->toArray(), 'reason_changed' => true]);
        });

        return $data;
    }

    private function validarTexto(string $texto, string $field, int $max): void
    {
        // Permite parágrafos no parecer, sem alterar o conteúdo armazenado.
        $normalizado = $field === 'opinion' ? trim(str_replace(["\r\n", "\r", "\n"], ' ', $texto)) : $texto;
        $error = TextoPedagogico::motivo($normalizado, $max);
        if ($error !== null) {
            throw ValidationException::withMessages([$field => $error === 'conteudo_clinico_nao_permitido'
                ? 'Use somente linguagem pedagógica, sem CID, diagnóstico ou conteúdo clínico.'
                : 'Informe um texto pedagógico válido.']);
        }
    }
}
