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
        $schema->create('descriptive_assessments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('student_enrollment_id')->constrained('student_enrollments')->restrictOnDelete();
            $table->foreignUuid('school_class_id')->constrained('school_classes')->restrictOnDelete();
            $table->foreignUuid('academic_period_id')->constrained('academic_periods')->restrictOnDelete();
            $table->foreignUuid('assessment_policy_id')->nullable()->constrained('assessment_policies')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->text('opinion');
            $table->uuid('author_id');
            $table->timestampTz('created_at');
            $table->uuid('reviewed_by')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->string('review_reason', 500)->nullable();
            $table->unique(['student_enrollment_id', 'academic_period_id', 'revision'], 'descriptive_assessments_revision_unique');
        });
        $schema->create('enrollment_transfer_links', function (Blueprint $table): void {
            $table->foreignUuid('destination_enrollment_id')->primary()->constrained('student_enrollments')->restrictOnDelete();
            $table->foreignUuid('source_enrollment_id')->unique()->constrained('student_enrollments')->restrictOnDelete();
            $table->date('transfer_date');
        });
        $schema->create('external_assessments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('student_enrollment_id')->constrained('student_enrollments')->restrictOnDelete();
            $table->foreignUuid('school_class_id')->constrained('school_classes')->restrictOnDelete();
            $table->foreignUuid('academic_period_id')->constrained('academic_periods')->restrictOnDelete();
            $table->foreignUuid('curricular_component_id')->constrained('curricular_components')->restrictOnDelete();
            $table->string('source_school', 180);
            $table->string('source_document', 180);
            $table->string('source_grade', 40);
            $table->string('source_scale', 80);
            $table->string('intake_reason', 500)->nullable();
            $table->uuid('recorded_by');
            $table->timestampTz('created_at');
            $table->index(['student_enrollment_id', 'academic_period_id']);
        });
        $schema->create('external_assessment_equivalences', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('external_assessment_id')->constrained('external_assessments')->restrictOnDelete();
            $table->foreignUuid('assessment_policy_id')->nullable()->constrained('assessment_policies')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->string('equivalent_grade', 40)->nullable();
            $table->string('reason', 500);
            $table->uuid('decided_by');
            $table->timestampTz('created_at');
            $table->unique(['external_assessment_id', 'revision'], 'external_assessment_equivalence_revision_unique');
        });
        $db = DB::connection('tenant');
        $db->statement('ALTER TABLE descriptive_assessments ADD CONSTRAINT descriptive_assessments_valid CHECK (revision >= 1 AND char_length(btrim(opinion)) BETWEEN 1 AND 4000 AND ((reviewed_by IS NULL AND reviewed_at IS NULL AND review_reason IS NULL) OR (reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL)))');
        $db->statement('ALTER TABLE enrollment_transfer_links ADD CONSTRAINT enrollment_transfer_distinct CHECK (source_enrollment_id <> destination_enrollment_id)');
        $db->statement('ALTER TABLE external_assessment_equivalences ADD CONSTRAINT external_equivalence_valid CHECK (revision >= 1 AND char_length(btrim(reason)) BETWEEN 10 AND 500)');
        $db->unprepared(<<<'SQL'
CREATE FUNCTION guard_enrollment_transfer_link() RETURNS trigger LANGUAGE plpgsql AS $guard$
DECLARE
    origin student_enrollments%ROWTYPE;
    destination student_enrollments%ROWTYPE;
BEGIN
    SELECT * INTO origin FROM student_enrollments WHERE id = NEW.source_enrollment_id;
    SELECT * INTO destination FROM student_enrollments WHERE id = NEW.destination_enrollment_id;
    IF origin.student_id IS DISTINCT FROM destination.student_id
        OR origin.school_year_id IS DISTINCT FROM destination.school_year_id
        OR origin.school_id = destination.school_id
        OR origin.status <> 'transferred'
        OR origin.ended_at IS DISTINCT FROM NEW.transfer_date
        OR destination.started_at IS DISTINCT FROM NEW.transfer_date THEN
        RAISE EXCEPTION 'Vínculos de transferência interna incompatíveis.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$guard$;
CREATE TRIGGER enrollment_transfer_links_guard BEFORE INSERT ON enrollment_transfer_links
FOR EACH ROW EXECUTE FUNCTION guard_enrollment_transfer_link();

CREATE FUNCTION guard_assessment_origin_scope() RETURNS trigger LANGUAGE plpgsql AS $guard$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM student_enrollments e
        JOIN school_classes c ON c.id = NEW.school_class_id AND c.id = e.school_class_id
        JOIN academic_periods p ON p.id = NEW.academic_period_id AND p.school_year_id = e.school_year_id
        WHERE e.id = NEW.student_enrollment_id AND e.school_id = c.school_id
          AND e.school_year_id = c.school_year_id) THEN
        RAISE EXCEPTION 'Avaliação fora do escopo da matrícula.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$guard$;
CREATE TRIGGER descriptive_assessments_scope BEFORE INSERT ON descriptive_assessments
FOR EACH ROW EXECUTE FUNCTION guard_assessment_origin_scope();
CREATE TRIGGER external_assessments_scope BEFORE INSERT ON external_assessments
FOR EACH ROW EXECUTE FUNCTION guard_assessment_origin_scope();

CREATE FUNCTION protect_assessment_origin() RETURNS trigger LANGUAGE plpgsql AS $guard$
BEGIN
    RAISE EXCEPTION 'Preserve a origem e registre nova versão.' USING ERRCODE = '23514';
END;
$guard$;
CREATE TRIGGER enrollment_transfer_links_immutable BEFORE UPDATE ON enrollment_transfer_links
FOR EACH ROW EXECUTE FUNCTION protect_assessment_origin();
CREATE TRIGGER external_assessments_immutable BEFORE UPDATE ON external_assessments
FOR EACH ROW EXECUTE FUNCTION protect_assessment_origin();
CREATE TRIGGER external_equivalences_immutable BEFORE UPDATE ON external_assessment_equivalences
FOR EACH ROW EXECUTE FUNCTION protect_assessment_origin();

CREATE FUNCTION protect_descriptive_author() RETURNS trigger LANGUAGE plpgsql AS $guard$
BEGIN
    IF (to_jsonb(NEW) - ARRAY['reviewed_by','reviewed_at','review_reason'])
       IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['reviewed_by','reviewed_at','review_reason'])
       OR OLD.reviewed_at IS NOT NULL OR NEW.reviewed_at IS NULL THEN
        RAISE EXCEPTION 'Parecer e autoria são imutáveis; a revisão não altera o texto.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$guard$;
CREATE TRIGGER descriptive_assessments_author_guard BEFORE UPDATE ON descriptive_assessments
FOR EACH ROW EXECUTE FUNCTION protect_descriptive_author();
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve pareceres, transferências e equivalências registradas.');
    }
};
