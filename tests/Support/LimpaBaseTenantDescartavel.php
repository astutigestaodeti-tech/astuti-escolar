<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Limpeza das bases tenant *_test, compartilhada pelos casos de teste com dois municípios. */
trait LimpaBaseTenantDescartavel
{
    /**
     * Limpa a base tenant *_test do contexto atual, na mesma ordem do setUp.
     * Para testes que deixam turmas, alocações e marcas antes de outro
     * caso de teste com limpeza própria e mais restrita.
     */
    protected function limparBaseTenantDescartavel(): void
    {
        // As decisões e políticas EJA são imutáveis e possuem FKs compostas.
        // Limpeza exclusiva das bases descartáveis, antes das matrículas.
        if (Schema::connection('tenant')->hasTable('student_eja_completion_versions')) {
            $db = DB::connection('tenant');

            if (! preg_match('/\A[a-z0-9_]+_test\z/D', $db->getDatabaseName())) {
                throw new RuntimeException(
                    'Limpeza da conclusão da EJA disponível apenas em banco descartável.'
                );
            }

            $db->statement(
                'TRUNCATE TABLE student_eja_completion_versions, eja_completion_policies'
            );
        }

        // Exclusivamente nos bancos descartaveis *_test: turmas fechadas
        // protegem notas e resultados contra DELETE pelo trigger.
        // Reabrir as linhas antes da limpeza, sem tocar na protecao da
        // aplicacao nem em bancos reais.
        if (Schema::connection('tenant')->hasTable('class_year_closures')) {
            DB::connection('tenant')->table('class_year_closures')
                ->whereNotNull('closed_at')
                ->update(['closed_at' => null, 'closed_by' => null, 'close_reason' => null]);
        }

        if (Schema::connection('tenant')->hasTable('lesson_confirmations')) {
            DB::connection('tenant')->statement('TRUNCATE TABLE lesson_confirmations');
        }

        if (Schema::connection('tenant')->hasTable('curriculum_matrices')) {
            DB::connection('tenant')->statement(Schema::connection('tenant')->hasTable('weekly_lesson_schedules')
                ? 'TRUNCATE TABLE weekly_lesson_schedules, curriculum_matrices' : 'TRUNCATE TABLE curriculum_matrices');
        }

        // As duas tabelas referenciam-se; limpeza exclusivamente nas bases
        // descartáveis já verificadas, sem suspender os triggers de revisão.
        if (Schema::connection('tenant')->hasTable('student_prior_school_year_revisions')
            && Schema::connection('tenant')->hasTable('student_prior_school_years')) {
            DB::connection('tenant')->statement('TRUNCATE TABLE student_prior_school_year_revisions, student_prior_school_years');
        } elseif (Schema::connection('tenant')->hasTable('student_prior_school_years')) {
            DB::connection('tenant')->table('student_prior_school_years')->delete();
        }

        if (Schema::connection('tenant')->hasTable('transcript_standard_notes')) {
            DB::connection('tenant')->statement('TRUNCATE TABLE transcript_standard_notes');
        }

        // Histórico emitido é imutável. TRUNCATE só nestas bases descartáveis.
        if (Schema::connection('tenant')->hasColumn('issued_documents', 'transcript_version')) {
            DB::connection('tenant')->statement('TRUNCATE TABLE issued_documents');
        }

        // Marcas e revisões de justificativa têm FKs em ambas as
        // direções. Limpeza atômica somente nestas bases *_test, sem
        // CASCADE, sem desativar FKs ou gatilhos de imutabilidade.
        if (Schema::connection('tenant')->hasTable('attendance_alert_policies')) {
            DB::connection('tenant')->statement('TRUNCATE TABLE attendance_alert_policies');
        }
        if (Schema::connection('tenant')->hasTable('absence_justification_effects')) {
            DB::connection('tenant')->statement('TRUNCATE TABLE absence_justification_effects, attendance_marks, absence_justification_revisions, absence_justifications');
        }

        if (Schema::connection('tenant')->hasTable('assessment_launch_windows')) {
            if (! preg_match('/\A[a-z0-9_]+_test\z/D', DB::connection('tenant')->getDatabaseName())) {
                throw new RuntimeException('Limpeza de janelas disponível apenas em banco descartável.');
            }
            DB::connection('tenant')->statement('TRUNCATE TABLE assessment_launch_windows');
        }

        if (Schema::connection('tenant')->hasTable('pi_referrals')) {
            if (! preg_match('/\A[a-z0-9_]+_test\z/D', DB::connection('tenant')->getDatabaseName())) {
                throw new RuntimeException('Limpeza da primeira infância disponível apenas em banco descartável.');
            }
            $piTables = 'pi_status_versions, pi_match_suggestions, pi_referrals, pi_batches, pi_settings, pi_anonymous_totals';
            if (Schema::connection('tenant')->hasTable('pi_contacts')) {
                $piTables .= ', pi_contacts, pi_waitlist_links, pi_feedback_versions';
                if (Schema::connection('tenant')->hasTable('pi_events')) {
                    $piTables .= ', pi_events';
                }
            }
            DB::connection('tenant')->statement('TRUNCATE TABLE '.$piTables);
        }

        // BOLSA02: somente nas bases descartáveis de teste.
        foreach ([
            'student_social_benefits',
            'social_benefit_operator_assignments',
        ] as $table) {
            if (! Schema::connection('tenant')->hasTable($table)) {
                continue;
            }

            if (! preg_match(
                '/\A[a-z0-9_]+_test\z/D',
                DB::connection('tenant')->getDatabaseName(),
            )) {
                throw new RuntimeException(
                    'Limpeza social disponível apenas em banco descartável.'
                );
            }

            DB::connection('tenant')->table($table)->delete();
        }
        // Apagar primeiro os vinculos de teste, antes das FKs de
        // escolas e anos, sem desativar a integridade referencial.
        foreach (['lesson_records', 'presence_registrations', 'class_council_students', 'class_councils', 'inep_identifiers', 'class_teacher_assignment_census', 'staff_manager_census', 'staff_census', 'school_infrastructure_census', 'school_census', 'transport_route_census', 'student_census', 'school_class_census', 'multiprofessional_referrals', 'multiprofessional_attendances', 'multiprofessional_requests', 'institution_profile', 'literacy_assessments', 'literacy_cycle_settings', 'active_search_contacts', 'school_meal_servings', 'school_meal_menus', 'integral_fundeb_expenses', 'integral_fundeb_finances', 'integral_pact_targets', 'census_parameters', 'vaar_conditions', 'student_special_education', 'student_final_results', 'report_card_snapshots', 'report_card_publications', 'external_assessment_equivalences', 'external_assessments', 'descriptive_assessments', 'enrollment_transfer_links', 'assessment_attempts', 'assessment_instruments', 'assessment_policies', 'grade_entries', 'class_year_closures', 'academic_periods', 'waitlist_status_changes', 'waitlist_preferences', 'waitlist_requests', 'attendance_operations', 'attendance_marks', 'attendance_sessions', 'postal_code_cache', 'transport_import_receipts', 'student_import_receipts', 'issued_documents', 'active_search_cases', 'active_search_parameters', 'academic_year_parameters', 'student_enrollment_destinations', 'archive_document_versions', 'archive_originals', 'archive_documents', 'enrollment_class_allocations', 'student_enrollments', 'student_exits', 'student_health_alerts', 'student_health_profiles', 'student_pickup_restrictions', 'student_pickup_authorizations', 'student_guardians', 'guardians', 'students', 'class_teacher_assignments', 'staff_members', 'school_classes', 'school_calendar_days', 'school_years', 'schools', 'audit_logs'] as $table) {
            if (Schema::connection('tenant')->hasTable($table)) {
                if ($table === 'audit_logs') {
                    $this->limparAuditoriaDescartavel('tenant', 'audit_logs', 'audit_logs_block_truncate');
                } else {
                    DB::connection('tenant')->table($table)->delete();
                }
            }
        }
    }

    protected function limparAuditoriaDescartavel(string $connection, string $table, string $trigger): void
    {
        // Exclusivamente nas tres bases *_test: o usuario de migration do CI
        // pode suspender o gatilho por um instante para limpar fixtures.
        // Em producao, o usuario web nao e dono das tabelas e nao pode faze-lo.
        foreach ([(string) getenv('PLATFORM_DB_DATABASE'), (string) getenv('TENANCY_TEST_DB_A'), (string) getenv('TENANCY_TEST_DB_B')] as $name) {
            if (! preg_match('/\A[a-z0-9_]+_test\z/D', $name)) {
                throw new RuntimeException('Limpeza de auditoria disponivel apenas em bancos descartaveis.');
            }
        }

        $db = DB::connection($connection);
        $db->statement("ALTER TABLE {$table} DISABLE TRIGGER {$trigger}");

        try {
            $db->table($table)->truncate();
        } finally {
            $db->statement("ALTER TABLE {$table} ENABLE TRIGGER {$trigger}");
        }
    }
}
