<?php

namespace App\Audit;

use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\Platform\PlatformAuditLog;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AcademicYearParameter;
use App\Models\Tenant\ActiveSearchCase;
use App\Models\Tenant\ActiveSearchContact;
use App\Models\Tenant\ActiveSearchParameter;
use App\Models\Tenant\AssessmentAttempt;
use App\Models\Tenant\AssessmentInstrument;
use App\Models\Tenant\AssessmentPolicy;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\CensusParameter;
use App\Models\Tenant\ClassCouncil;
use App\Models\Tenant\ClassCouncilStudent;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\ClassTeacherAssignmentCensus;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\CurriculumMatrix;
use App\Models\Tenant\DescriptiveAssessment;
use App\Models\Tenant\ExternalAssessment;
use App\Models\Tenant\ExternalAssessmentEquivalence;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\Guardian;
use App\Models\Tenant\IntegralFundebExpense;
use App\Models\Tenant\IntegralFundebFinance;
use App\Models\Tenant\IntegralPactTarget;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\LessonConfirmation;
use App\Models\Tenant\LessonRecord;
use App\Models\Tenant\LiteracyAssessment;
use App\Models\Tenant\LiteracyCycleSetting;
use App\Models\Tenant\PresenceRegistration;
use App\Models\Tenant\ReportCardPublication;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolCalendarDay;
use App\Models\Tenant\SchoolCensus;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolInfrastructureCensus;
use App\Models\Tenant\SchoolMealMenu;
use App\Models\Tenant\SchoolMealServing;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StaffCensus;
use App\Models\Tenant\StaffManagerCensus;
use App\Models\Tenant\StaffMember;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentCensus;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentExit;
use App\Models\Tenant\StudentFinalResult;
use App\Models\Tenant\StudentGuardian;
use App\Models\Tenant\StudentHealthAlert;
use App\Models\Tenant\StudentHealthProfile;
use App\Models\Tenant\StudentPickupAuthorization;
use App\Models\Tenant\StudentPriorSchoolYear;
use App\Models\Tenant\StudentSocialBenefit;
use App\Models\Tenant\StudentSpecialEducation;
use App\Models\Tenant\VaarCondition;
use App\Models\Tenant\WaitlistRequest;
use App\Models\Tenant\WeeklyLessonSchedule;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

class AuditTrail
{
    /** A consulta de uma via tem allowlist própria, mais restrita que a emissão. */
    private const TRANSCRIPT_VIEW_FIELDS = ['id', 'school_id', 'transcript_version', 'snapshot_school_year'];

    /** Nada fora desta lista chega ao JSON de auditoria. */
    private const ALLOWED_FIELDS = [
        'student_merge' => ['kept_student_id', 'merged_student_id', 'move_count'],
        'eja_completion_policy' => ['id', 'version', 'required_minutes', 'confirmation_role', 'item_count'],
        'school_class_schedule_version' => ['id', 'school_class_id', 'school_id', 'school_year_id', 'previous_version_id', 'valid_from', 'previous_valid_until', 'interval_count', 'weekly_minutes', 'reason_code'],
        'special_education_pedagogical_version' => ['id', 'enrollment_id', 'school_id', 'school_year_id', 'kind', 'revision', 'previous_version_id', 'status', 'valid_from', 'review_due_on', 'closed_on'],
        'active_search_episode_event' => ['id', 'episode_id', 'enrollment_id', 'school_id', 'school_year_id', 'revision', 'previous_version_id', 'event_code', 'event_on', 'due_on', 'day'],
        'aee_session_fact' => ['id', 'enrollment_id', 'school_id', 'school_year_id', 'offer_id', 'offer_version_id', 'revision', 'previous_version_id', 'valid_from', 'valid_until', 'session_on', 'day'],
        'school_support_fact' => ['id', 'enrollment_id', 'school_id', 'school_year_id', 'function_code', 'need_id', 'revision', 'previous_version_id', 'decision_id', 'assignment_id', 'absence_id', 'valid_from', 'valid_until', 'effective_on', 'day'],
        'student_special_education_state_version' => ['id', 'enrollment_id', 'school_id', 'school_year_id', 'domain_code', 'valid_from', 'valid_until'],
        'pnae_nutritionist_assignment' => ['id', 'user_id', 'municipality_id', 'assignment_type', 'crn_region', 'credential_valid_until', 'valid_from', 'valid_until', 'school_count'],
        'pnae_meal_execution' => ['school_id', 'school_year_id', 'category_code', 'menu_version_id', 'service_on', 'meal_code', 'revision', 'previous_version_id', 'status', 'item_count'],
        'pnae_versioned_menu' => ['id', 'series_id', 'revision', 'status', 'school_year_id', 'category_code', 'valid_from', 'valid_until', 'school_id', 'menu_version_id', 'service_on', 'meal_code', 'item_count'],
        'meal_orientation_catalog_version' => ['catalog_version', 'item_count'],
        'meal_orientation_operational' => ['school_id', 'data', 'quantidade'],
        'student_meal_orientation' => ['id', 'enrollment_id', 'school_id', 'school_year_id', 'status', 'valid_from', 'valid_until', 'item_count', 'confirmation_basis', 'confirmation_document_date'],
        'enrollment_additional_participation' => ['id', 'enrollment_id', 'school_id', 'offering_school_id', 'school_year_id', 'school_class_id', 'class_type', 'valid_from', 'valid_until', 'reason_code'],
        'demo_enrollment_start_repair' => ['regra', 'previstos', 'aplicados', 'pulados', 'inconsistencia', 'frequencia_fora_do_ano', 'fronteira_pendente', 'frequencia_sem_vinculo'],
        LiteracyAssessment::class => ['school_class_id', 'student_enrollment_id', 'term', 'writing', 'reading', 'updated_by', 'change_reason'],
        LiteracyCycleSetting::class => ['school_year_id', 'retain_first', 'retain_second', 'updated_by'],
        ActiveSearchParameter::class => ['school_year_id', 'consecutive_days', 'monthly_percentage', 'updated_by'],
        ActiveSearchCase::class => ['id', 'status', 'opened_at', 'returned_at', 'updated_by', 'reason_changed'],
        ActiveSearchContact::class => ['id', 'active_search_case_id', 'contact_date', 'recorded_by'],
        SchoolMealMenu::class => ['id', 'school_year_id', 'week_start', 'weekday', 'stage', 'meal_type', 'description', 'updated_by'],
        SchoolMealServing::class => ['id', 'school_id', 'school_year_id', 'meal_date', 'stage', 'meal_type', 'quantity', 'suggested_present', 'confirmed_by', 'confirmed_at', 'assessment_policy_id'],
        IntegralFundebExpense::class => ['id', 'school_year_id', 'description', 'amount_cents', 'created_by', 'has_evidence'],
        IntegralFundebFinance::class => ['id', 'school_year_id', 'revenue_cents', 'updated_by'],
        IntegralPactTarget::class => ['id', 'school_year_id', 'stage', 'target_enrollments', 'updated_by'],
        VaarCondition::class => ['id', 'reference_year', 'condition_number', 'status', 'responsible', 'updated_by', 'has_evidence'],
        CensusParameter::class => ['id', 'reference_year', 'vaaf_base', 'source_note', 'updated_by'],
        LessonConfirmation::class => ['version', 'review_state', 'school_class_id', 'curricular_component_id', 'lesson_date', 'replacement_count'],
        LessonRecord::class => ['version', 'changed_fields'],
        ClassCouncil::class => ['status', 'changed_fields', 'change_reason', 'school_id', 'school_class_id', 'school_year_id', 'academic_period_id'],
        ClassCouncilStudent::class => ['changed_fields', 'change_reason'],
        ClassYearClosure::class => ['school_class_id', 'closed_at', 'closed_by', 'close_reason', 'reopened_at', 'reopened_by', 'reopen_reason'],
        StudentFinalResult::class => ['id', 'school_class_id', 'student_enrollment_id', 'suggested_result', 'result', 'override_reason', 'confirmed_by', 'confirmed_at', 'assessment_policy_id', 'assessment_input_hash', 'assessment_needs_review'],
        ReportCardPublication::class => ['id', 'school_class_id', 'academic_period_id', 'version', 'published_by', 'published_at', 'reason_changed', 'snapshot_count'],
        AssessmentPolicy::class => ['school_year_id', 'stage_group', 'version', 'compatible', 'form', 'maximum', 'decimals', 'minimum', 'attendance_minimum', 'formula', 'weights', 'rounding', 'concepts', 'instruments', 'parallel_recovery', 'final_recovery', 'partial_recovery', 'recovery_rule', 'justified_absences', 'recalculated', 'recalculated_components', 'reason_changed', 'created_by'],
        AcademicYearParameter::class => ['school_year_id', 'secretary_can_record_grades', 'updated_by'],
        AcademicPeriod::class => ['id', 'school_year_id', 'kind', 'number', 'starts_on', 'ends_on', 'closed_at', 'closed_by', 'close_reason'],
        CurriculumMatrix::class => ['school_year_id', 'inep_stage_code', 'version'],
        WeeklyLessonSchedule::class => ['school_class_id', 'curriculum_matrix_id', 'version', 'starts_on', 'ends_on', 'lesson_minutes'],
        CurricularComponent::class => ['id', 'code', 'name', 'is_optional', 'active', 'display_order'],
        'assessment_launch_windows' => ['school_year_id', 'academic_period_id', 'school_id', 'stage_group', 'revision', 'previous_version_id', 'opens_on', 'closes_on', 'recorded_by', 'reason_changed'],
        DescriptiveAssessment::class => ['id', 'student_enrollment_id', 'school_class_id', 'academic_period_id', 'assessment_policy_id', 'revision', 'author_id', 'created_at', 'reviewed_by', 'reviewed_at', 'reason_changed'],
        ExternalAssessment::class => ['id', 'student_enrollment_id', 'school_class_id', 'academic_period_id', 'curricular_component_id', 'recorded_by', 'created_at', 'reason_changed'],
        ExternalAssessmentEquivalence::class => ['id', 'external_assessment_id', 'assessment_policy_id', 'revision', 'equivalent_grade', 'decided_by', 'created_at', 'reason_changed'],
        AssessmentInstrument::class => ['school_class_id', 'academic_period_id', 'curricular_component_id', 'assessment_policy_id', 'stage_group', 'name', 'assessment_date', 'weight', 'recorded_by', 'updated_by', 'change_reason', 'reason_changed'],
        AssessmentAttempt::class => ['school_class_id', 'student_enrollment_id', 'academic_period_id', 'curricular_component_id', 'assessment_policy_id', 'assessment_instrument_id', 'stage_group', 'kind', 'revision', 'assessment_date', 'grade', 'recorded_by', 'reason_changed'],
        GradeEntry::class => ['id', 'student_enrollment_id', 'school_class_id', 'academic_period_id', 'curricular_component_id', 'grade', 'absences', 'recorded_by', 'updated_by', 'change_reason'],
        'teacher_device' => ['id', 'user_id', 'municipality_id', 'offline_valid_until', 'revoked_at', 'revoked_by', 'revoke_reason', 'revoke_detail'],
        'attendance_operation' => ['operation_id', 'device_id', 'school_class_id', 'attendance_date', 'user_id', 'status', 'known_version', 'declared_at', 'received_at', 'result_version', 'result_code', 'http_status', 'resolved_by', 'resolved_at', 'resolution_reason'],
        AttendanceSession::class => ['id', 'school_class_id', 'attendance_date', 'recorded_by', 'recorded_at', 'last_corrected_by', 'last_corrected_at', 'correction_reason', 'present_count', 'absent_count', 'justified_count'],
        ClassTeacherAssignment::class => ['id', 'school_class_id', 'staff_member_id', 'subject', 'curricular_component_id', 'is_main', 'starts_on', 'ends_on'],
        StaffMember::class => ['id', 'school_id', 'full_name', 'registration_number', 'role', 'institutional_email', 'phone', 'status', 'deleted_at', 'deleted_by', 'deletion_reason', 'created_at', 'updated_at'],
        'absence_justification' => ['revision_id', 'version', 'status', 'author_id', 'refusal_reason', 'closed_reason'],
        AttendanceMark::class => ['id', 'attendance_session_id', 'student_id', 'status'],
        Guardian::class => ['id', 'full_name', 'cpf', 'phone', 'email', 'phone_secondary', 'workplace', 'work_phone', 'photo_updated_at', 'rg_number', 'rg_state'],
        // Educação especial: só quais campos mudaram, nunca os valores.
        StudentSpecialEducation::class => ['student_id', 'changed_fields'],
        StudentCensus::class => ['student_id', 'changed_fields'],
        StaffCensus::class => ['staff_member_id', 'changed_fields'],
        StaffManagerCensus::class => ['staff_member_id', 'changed_fields'],
        ClassTeacherAssignmentCensus::class => ['assignment_id', 'changed_fields'],
        SchoolCensus::class => ['school_id', 'changed_fields'],
        SchoolInfrastructureCensus::class => ['school_id', 'census_year', 'changed_fields'],
        StudentPriorSchoolYear::class => ['id', 'student_id', 'school_year', 'revision_number', 'source_identified', 'confirmed', 'grades_changed', 'deleted_at', 'deleted_by'],
        IssuedDocument::class => ['id', 'student_id', 'school_id', 'enrollment_id', 'issued_by', 'issued_at', 'verification_code', 'revoked_at', 'revoked_by', 'revoke_reason', 'transcript_version', 'previous_transcript_id', 'reason_changed'],
        StudentGuardian::class => ['id', 'student_id', 'guardian_id', 'relationship', 'is_legal_guardian', 'is_primary_contact', 'motivo'],
        StudentHealthProfile::class => ['student_id', 'blood_type', 'informed_by', 'informed_on'],
        StudentHealthAlert::class => ['id', 'student_id', 'kind', 'severity', 'alert_text', 'care_instructions', 'motivo'],
        StudentExit::class => ['id', 'student_id', 'school_id', 'person_type', 'person_id', 'person_name', 'person_relationship', 'exited_at', 'cancelled_at', 'cancelled_by', 'cancel_reason'],
        StudentPickupAuthorization::class => ['id', 'student_id', 'full_name', 'relationship', 'phone', 'document', 'expires_at', 'notes', 'motivo', 'photo_updated_at'],
        SchoolCalendarDay::class => ['id', 'school_year_id', 'school_id', 'date', 'kind', 'follows_weekday', 'created_at', 'updated_at'],
        School::class => ['id', 'name', 'inep_code', 'status', 'deleted_at', 'deleted_by', 'deletion_reason', 'restored_by', 'restoration_reason', 'created_at', 'updated_at', 'latitude', 'longitude', 'geo_source', 'geo_updated_at', 'postal_code', 'address_street', 'address_number', 'address_complement', 'address_district', 'address_city', 'address_state', 'routes_changed'],
        SchoolYear::class => ['id', 'year', 'start_date', 'end_date', 'status', 'reason', 'warning_reason', 'warnings_acknowledged', 'dispensation_count', 'operation_id', 'deleted_at', 'deleted_by', 'deletion_reason', 'restored_by', 'restoration_reason', 'created_at', 'updated_at'],
        'school_year_exemption' => ['school_year_id', 'school_class_id', 'reason'],
        SchoolClass::class => ['id', 'school_id', 'school_year_id', 'name', 'stage', 'modality', 'shift', 'daily_hours', 'capacity', 'status', 'deleted_at', 'deleted_by', 'deletion_reason', 'restored_by', 'restoration_reason', 'created_at', 'updated_at'],
        Student::class => ['id', 'full_name', 'birth_date', 'ra', 'address_street', 'address_number', 'address_complement', 'address_district', 'address_city', 'address_state', 'postal_code', 'residence_zone', 'social_name', 'sex', 'race_color', 'nationality', 'birthplace_city', 'birthplace_state', 'cpf', 'deleted_at', 'deleted_by', 'deletion_reason', 'restored_by', 'restoration_reason', 'created_at', 'updated_at', 'photo_updated_at', 'rg_number', 'rg_issuer', 'rg_state', 'rg_issued_at', 'birth_certificate', 'latitude', 'longitude', 'geo_source', 'geo_updated_at', 'printed_groups', 'print_purpose'],
        SchoolClassCensus::class => ['inep_stage_code', 'class_type'],
        StudentEnrollment::class => ['id', 'student_id', 'school_id', 'school_year_id', 'school_class_id', 'inep_stage_code', 'status', 'started_at', 'ended_at', 'administrative_correction_reason', 'destination_note', 'source_enrollment_id', 'destination_enrollment_id', 'transfer_date', 'transport_status', 'transport_route', 'transport_stop', 'transport_adapted_vehicle', 'deleted_at', 'deleted_by', 'deletion_reason', 'restored_by', 'restoration_reason', 'created_at', 'updated_at'],
        WaitlistRequest::class => ['id', 'status', 'stage', 'intake_year', 'requested_at', 'cpf', 'guardian_phone', 'priority_criteria', 'status_reason', 'deleted_at', 'student_id', 'enrollment_id', 'school_id', 'school_class_id', 'selection_hash', 'occupied', 'capacity'],
        'student_pickup_restriction' => ['student_id', 'blocked_type', 'blocked_id', 'verified_type', 'verified_id', 'recorded_at', 'closed_at', 'verified_count'],
        'enrollment_renewal' => ['source_class_id', 'destination_year_id', 'enrollment_ids', 'renewed_count', 'skipped_count', 'operation_id', 'selection_hash'],
        'student_import_receipt' => ['id', 'school_id', 'school_year_id', 'student_count', 'ignored_count', 'address_completed_count'],
        PresenceRegistration::class => ['id', 'school_id', 'school_year_id', 'student_id', 'period', 'source_hash'],
        StudentSocialBenefit::class => [
            'student_id',
            'school_id',
            'nis_present',
            'nis_changed',
            'beneficiary_changed',
            'revision',
        ],
        'archive_view' => ['document_id', 'version_id', 'school_id', 'school_year_id', 'version_number', 'result'],
        'archive_integrity' => ['document_id', 'version_id', 'school_id', 'result'],
        'archive_receipt' => ['document_id', 'version_id', 'school_id', 'school_year_id', 'series', 'version_number', 'source_type', 'status'],
        'archive_receipt_result' => ['operation_id', 'school_id', 'document_id', 'version_id', 'reason_code'],
        'presenca_lista' => [
            'school_id',
            'exercicio',
            'periodo',
            'quantidade_linhas',
            'somente_beneficiarios',
        ],
        'equity_indicators' => ['escopo', 'ano', 'referencia', 'mes', 'indicador', 'celulas_suprimidas'],
        'fundeb_ponderadas' => ['escopo', 'ano', 'referencia', 'estado', 'formato', 'revisao'],
        'integral_jornada' => ['escopo', 'ano', 'referencia', 'formato'],
        'literacy_rubric_version' => ['version', 'writing_level_count', 'reading_level_count'],
        'literacy_observation_version' => ['id', 'observation_id', 'revision', 'previous_version_id', 'enrollment_id', 'school_id', 'school_year_id', 'school_class_id', 'academic_period_id', 'term', 'rubric_version_id', 'writing_level_code', 'reading_level_code', 'revision_reason_code'],
        'literacy_indicators' => ['ano', 'corte', 'quantidade_escolas', 'escopo'],
        'active_search_indicators' => ['ano', 'corte', 'quantidade_escolas', 'escopo'],
        'special_education_indicators' => ['ano', 'corte', 'quantidade_escolas', 'escopo'],
        'school_meals_indicators' => ['ano', 'corte', 'quantidade_escolas', 'escopo'],
        'tce_indicators' => ['ano', 'corte', 'quantidade_escolas', 'escopo'],
        'educacenso_export' => ['scope', 'school_id', 'census_year', 'reference_date', 'schools', 'included', 'excluded', 'lot_count', 'lots_manifest', 'rehearsal'],
        'educacenso_return' => ['file_sha256', 'census_year', 'schools', 'linked', 'skipped', 'students', 'staff', 'classes', 'enrollments', 'conflicts', 'mismatches', 'not_found'],
        'transport_import_receipt' => ['id', 'school_id', 'school_year_id', 'row_count', 'changed_count'],
        Municipality::class => ['status', 'diary_offline_hours'],
    ];

    /**
     * Registra o evento na conexão correta, sem persistir segredos ou laudos.
     * A conexão é deliberadamente explícita para evitar vazamento entre redes.
     */
    public function record(
        string $connection,
        string $action,
        ?string $auditableType = null,
        ?string $auditableId = null,
        ?array $before = null,
        ?array $after = null,
        ?string $userId = null,
        ?string $role = null,
    ): void {
        if (in_array($connection, ['tenant', 'platform'], true) === false) {
            throw new InvalidArgumentException('Destino de auditoria não permitido.');
        }

        if ($connection === 'tenant' && app(TenantContext::class)->hasActive() === false) {
            throw new InvalidArgumentException('Auditoria municipal exige contexto ativo.');
        }

        // Uma tentativa de senha incorreta pertence à conta informada,
        // nunca à sessão anterior ou ao contexto de um job em andamento.
        $actor = in_array($action, ['auth.failed', 'auth.two_factor_reset_by_operator'], true)
            ? $userId
            : ($userId ?? Auth::id() ?? app(AuditActor::class)->current());
        if ($connection === 'tenant' && $actor === null) {
            throw new LogicException('Uma gravação escolar exige autoria identificada, também em tarefas automáticas.');
        }
        $request = app()->bound('request') ? request() : null;
        $requestId = $request?->attributes->get('astuti.request_id');
        if ($requestId === null) {
            $requestId = (string) Str::uuid();
            $request?->attributes->set('astuti.request_id', $requestId);
        }

        if ($connection === 'tenant' && $role === null && $actor !== null) {
            $municipality = app(TenantContext::class)->current();
            $role = Membership::query()
                ->where('municipality_id', $municipality->id)
                ->where('user_id', $actor)
                ->where('status', 'active')
                ->pluck('role')->unique()->sort()->implode(',') ?: null;
        }

        $model = $connection === 'tenant' ? AuditLog::class : PlatformAuditLog::class;
        $model::query()->create([
            'id' => (string) Str::uuid(),
            'occurred_at' => now(),
            'user_id' => $actor,
            'role' => $role,
            'action' => $action,
            'auditable_type' => $auditableType,
            'auditable_id' => $auditableId,
            'before' => self::safeSnapshot($auditableType, $before, $action),
            'after' => self::safeSnapshot($auditableType, $after, $action),
            'ip' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
            'request_id' => $requestId,
        ]);
    }

    private static function safeSnapshot(?string $entity, ?array $values, string $action): ?array
    {
        if ($values === null) {
            return null;
        }

        $allow = $action === 'school_transcript.viewed' && $entity === IssuedDocument::class
            ? self::TRANSCRIPT_VIEW_FIELDS
            : ($action === 'auth.two_factor_reset_by_operator' && $entity === User::class
                ? ['two_factor_enabled', 'reason', 'os_operator', 'sessions_revoked']
                : (self::ALLOWED_FIELDS[$entity] ?? []));
        $values = array_intersect_key($values, array_flip($allow));

        foreach ($values as $key => $value) {
            // Onde a criança mora é dado delicado; a localização da escola é pública.
            if ($value !== null && $entity === Student::class && in_array($key, ['latitude', 'longitude'], true)) {
                $values[$key] = '[REDACTED]';

                continue;
            }
            // Observações de retirada podem mencionar saúde ou restrições familiares.
            if ($value !== null && $entity === StudentPickupAuthorization::class && $key === 'notes') {
                $values[$key] = '[REDACTED]';

                continue;
            }
            // A origem da informação de saúde é texto livre e pode conter
            // dados familiares ou de saúde. Preservar apenas a presença do campo.
            if ($value !== null && $entity === StudentHealthProfile::class && $key === 'informed_by') {
                $values[$key] = '[REDACTED]';

                continue;
            }
            // Dados sensíveis: a auditoria registra que mudou, sem guardar o valor.
            if ($value !== null && preg_match('/\A(?:password|senha|token|secret|segredo|laudo|medical|saude|saúde|diagnos(?:tico)?|cid|access_key|race_color|cpf|document|phone|institutional_email|phone_secondary|work_phone|transport_stop|transport_adapted_vehicle|guardian_phone|priority_criteria|status_reason|correction_reason|cancel_reason|revoke_reason|revoke_detail|resolution_reason|verification_code|blood_type|alert_text|care_instructions|rg_number|birth_certificate)\z/iu', (string) $key)) {
                $values[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $values[$key] = '[REDACTED]';
            }
        }

        return $values;
    }
}
