<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('tenant');
        $schema->create('report_card_publications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_class_id')->constrained('school_classes')->restrictOnDelete();
            $table->foreignUuid('academic_period_id')->constrained('academic_periods')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->uuid('published_by');
            $table->timestampTz('published_at');
            $table->timestampTz('sealed_at')->nullable();
            $table->string('reason', 500)->nullable();
            $table->unique(['school_class_id', 'academic_period_id', 'version'], 'report_publications_version_unique');
        });
        $schema->create('report_card_snapshots', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('report_card_publication_id')->constrained('report_card_publications')->restrictOnDelete();
            $table->foreignUuid('student_enrollment_id')->constrained('student_enrollments')->restrictOnDelete();
            $table->jsonb('content');
            $table->unique(['report_card_publication_id', 'student_enrollment_id'], 'report_snapshots_enrollment_unique');
        });
        $schema->table('student_final_results', function (Blueprint $table): void {
            $table->boolean('assessment_needs_review')->default(false);
        });
        $db = DB::connection('tenant');
        $db->statement('ALTER TABLE report_card_publications ADD CONSTRAINT report_publications_valid CHECK (version >= 1 AND ((version = 1 AND reason IS NULL) OR (version > 1 AND reason IS NOT NULL AND char_length(btrim(reason)) BETWEEN 10 AND 500)))');
        $db->unprepared(<<<'SQL'
CREATE FUNCTION guard_report_publication() RETURNS trigger LANGUAGE plpgsql AS $guard$
BEGIN
    IF NEW.sealed_at IS NOT NULL OR NOT EXISTS (
        SELECT 1 FROM academic_periods p JOIN school_classes c ON c.school_year_id = p.school_year_id
        WHERE p.id = NEW.academic_period_id AND c.id = NEW.school_class_id AND p.closed_at IS NOT NULL
    ) THEN
        RAISE EXCEPTION 'Publicação exige período fechado da turma.' USING ERRCODE = '23514';
    END IF;
    IF NEW.version <> COALESCE((SELECT max(version) FROM report_card_publications
        WHERE school_class_id = NEW.school_class_id AND academic_period_id = NEW.academic_period_id), 0) + 1 THEN
        RAISE EXCEPTION 'Versão de publicação fora da sequência.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$guard$;
CREATE TRIGGER report_publications_scope BEFORE INSERT ON report_card_publications
FOR EACH ROW EXECUTE FUNCTION guard_report_publication();

CREATE FUNCTION guard_report_snapshot() RETURNS trigger LANGUAGE plpgsql AS $guard$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM report_card_publications p
        JOIN school_classes c ON c.id = p.school_class_id
        JOIN student_enrollments e ON e.school_class_id = c.id AND e.school_year_id = c.school_year_id AND e.school_id = c.school_id
        WHERE p.id = NEW.report_card_publication_id AND p.sealed_at IS NULL AND e.id = NEW.student_enrollment_id
    ) THEN
        RAISE EXCEPTION 'Matrícula fora da publicação.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$guard$;
CREATE TRIGGER report_snapshots_scope BEFORE INSERT ON report_card_snapshots
FOR EACH ROW EXECUTE FUNCTION guard_report_snapshot();

CREATE FUNCTION protect_report_publication() RETURNS trigger LANGUAGE plpgsql AS $guard$
BEGIN
    IF TG_TABLE_NAME = 'report_card_publications' AND TG_OP = 'UPDATE' THEN
        IF OLD.sealed_at IS NULL AND NEW.sealed_at IS NOT NULL
           AND (to_jsonb(NEW) - 'sealed_at') = (to_jsonb(OLD) - 'sealed_at')
           AND EXISTS (SELECT 1 FROM report_card_snapshots WHERE report_card_publication_id = OLD.id) THEN
            RETURN NEW;
        END IF;
    END IF;
    RAISE EXCEPTION 'Boletim publicado é imutável; publique nova versão.' USING ERRCODE = '23514';
END;
$guard$;
CREATE TRIGGER report_publications_immutable BEFORE UPDATE ON report_card_publications
FOR EACH ROW EXECUTE FUNCTION protect_report_publication();
CREATE TRIGGER report_snapshots_immutable BEFORE UPDATE ON report_card_snapshots
FOR EACH ROW EXECUTE FUNCTION protect_report_publication();

CREATE FUNCTION mark_grade_result_review() RETURNS trigger LANGUAGE plpgsql AS $guard$
BEGIN
    IF TG_OP = 'INSERT' AND NEW.grade IS NULL AND TG_TABLE_NAME = 'grade_entries' THEN
        RETURN NEW;
    END IF;
    IF TG_OP = 'UPDATE' AND NEW.grade IS NOT DISTINCT FROM OLD.grade THEN
        RETURN NEW;
    END IF;
    IF TG_OP = 'DELETE' THEN
        IF OLD.grade IS NOT NULL THEN
            UPDATE student_final_results SET assessment_needs_review = true
            WHERE student_enrollment_id = OLD.student_enrollment_id AND school_class_id = OLD.school_class_id
              AND NOT assessment_needs_review;
        END IF;
        RETURN OLD;
    END IF;
    UPDATE student_final_results SET assessment_needs_review = true
    WHERE student_enrollment_id = NEW.student_enrollment_id AND school_class_id = NEW.school_class_id
      AND NOT assessment_needs_review;
    RETURN NEW;
END;
$guard$;
CREATE TRIGGER grade_entries_result_review AFTER INSERT OR UPDATE OR DELETE ON grade_entries
FOR EACH ROW EXECUTE FUNCTION mark_grade_result_review();
CREATE TRIGGER assessment_attempts_result_review AFTER INSERT ON assessment_attempts
FOR EACH ROW EXECUTE FUNCTION mark_grade_result_review();

CREATE FUNCTION mark_instrument_result_review() RETURNS trigger LANGUAGE plpgsql AS $guard$
BEGIN
    IF NEW.weight IS DISTINCT FROM OLD.weight OR NEW.assessment_date IS DISTINCT FROM OLD.assessment_date THEN
        UPDATE student_final_results r SET assessment_needs_review = true
        WHERE r.school_class_id = NEW.school_class_id AND NOT r.assessment_needs_review
          AND EXISTS (SELECT 1 FROM assessment_attempts a WHERE a.assessment_instrument_id = NEW.id
                      AND a.student_enrollment_id = r.student_enrollment_id AND a.grade IS NOT NULL);
    END IF;
    RETURN NEW;
END;
$guard$;
CREATE TRIGGER assessment_instruments_result_review AFTER UPDATE ON assessment_instruments
FOR EACH ROW EXECUTE FUNCTION mark_instrument_result_review();
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve as publicações e o histórico de revisão.');
    }
};
