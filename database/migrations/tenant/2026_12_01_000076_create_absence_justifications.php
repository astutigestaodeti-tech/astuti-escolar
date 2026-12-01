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
        $schema->create('absence_justifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('student_id')->constrained('students')->restrictOnDelete();
            $table->foreignUuid('student_enrollment_id')->constrained('student_enrollments')->restrictOnDelete();
            $table->foreignUuid('school_id')->constrained('schools')->restrictOnDelete();
            $table->foreignUuid('school_class_id')->constrained('school_classes')->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('document_type', 24);
            $table->string('protocol', 40);
            $table->date('received_on');
            $table->uuid('received_by');
            $table->timestampTz('created_at');
            $table->unique(['school_id', 'protocol']);
            $table->index(['student_enrollment_id', 'starts_on', 'ends_on'], 'absence_justifications_window_idx');
        });
        $schema->create('absence_justification_revisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('absence_justification_id')->constrained('absence_justifications')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('status', 12);
            $table->uuid('author_id');
            $table->timestampTz('created_at');
            $table->uuid('reviewed_by')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->string('refusal_reason', 24)->nullable();
            $table->string('closed_reason', 24)->nullable();
            $table->unique(['absence_justification_id', 'version'], 'absence_justification_version_unique');
        });
        $schema->table('attendance_marks', function (Blueprint $table): void {
            $table->foreignUuid('absence_justification_revision_id')->nullable()->constrained('absence_justification_revisions')->restrictOnDelete();
        });
        $schema->create('absence_justification_effects', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('revision_id')->constrained('absence_justification_revisions')->restrictOnDelete();
            $table->foreignUuid('attendance_mark_id')->constrained('attendance_marks')->restrictOnDelete();
            $table->string('before_status', 12);
            $table->string('after_status', 12);
            $table->unique(['revision_id', 'attendance_mark_id']);
        });
        DB::connection('tenant')->unprepared(<<<'SQL'
ALTER TABLE absence_justifications ADD CONSTRAINT absence_justification_valid CHECK (
    starts_on <= ends_on AND ends_on <= received_on AND document_type IN ('certificate','declaration','family_notice','other')
    AND protocol ~ '^[A-Za-z0-9][A-Za-z0-9./-]{0,39}$'
);
ALTER TABLE absence_justification_revisions ADD CONSTRAINT absence_justification_revision_valid CHECK (
    version >= 1 AND status IN ('received','confirmed','refused')
    AND ((status = 'received' AND reviewed_by IS NULL AND reviewed_at IS NULL AND refusal_reason IS NULL AND closed_reason IS NULL)
        OR (status <> 'received' AND reviewed_by IS NOT NULL AND reviewed_by = author_id AND reviewed_at IS NOT NULL
            AND ((status = 'confirmed' AND refusal_reason IS NULL) OR
                (status = 'refused' AND refusal_reason IS NOT NULL AND refusal_reason IN ('invalid','out_of_window','duplicate','withdrawn','other')))))
    AND (closed_reason IS NULL OR closed_reason IN ('document_review','administrative_review'))
);
ALTER TABLE attendance_marks ADD CONSTRAINT attendance_justification_owner_valid CHECK (
    absence_justification_revision_id IS NULL OR status = 'justified'
);
ALTER TABLE absence_justification_effects ADD CONSTRAINT absence_justification_effect_valid CHECK (
    (before_status = 'absent' AND after_status = 'justified') OR
    (before_status = 'justified' AND after_status = 'absent')
);
CREATE FUNCTION protect_absence_justification() RETURNS trigger LANGUAGE plpgsql AS $guard$
BEGIN
    RAISE EXCEPTION 'Justificativa imutável; registre nova revisão.' USING ERRCODE = '23514';
END;
$guard$;
CREATE TRIGGER absence_justifications_immutable BEFORE UPDATE OR DELETE ON absence_justifications
    FOR EACH STATEMENT EXECUTE FUNCTION protect_absence_justification();
CREATE TRIGGER absence_justification_revisions_immutable BEFORE UPDATE OR DELETE ON absence_justification_revisions
    FOR EACH STATEMENT EXECUTE FUNCTION protect_absence_justification();
CREATE TRIGGER absence_justification_effects_immutable BEFORE UPDATE OR DELETE ON absence_justification_effects
    FOR EACH STATEMENT EXECUTE FUNCTION protect_absence_justification();

CREATE FUNCTION validate_absence_justification() RETURNS trigger LANGUAGE plpgsql AS $guard$
BEGIN
    PERFORM 1 FROM school_classes WHERE id = NEW.school_class_id FOR UPDATE;
    IF NOT EXISTS (
        SELECT 1 FROM student_enrollments e JOIN school_classes c ON c.id = e.school_class_id
        JOIN school_years y ON y.id = e.school_year_id
        WHERE e.id = NEW.student_enrollment_id AND e.student_id = NEW.student_id
          AND e.school_id = NEW.school_id AND e.school_class_id = NEW.school_class_id
          AND c.school_id = e.school_id AND c.school_year_id = e.school_year_id
          AND e.deleted_at IS NULL AND c.deleted_at IS NULL AND y.deleted_at IS NULL
          AND e.started_at IS NOT NULL AND NEW.starts_on >= e.started_at
          AND NEW.ends_on <= COALESCE(e.ended_at, y.end_date)
          AND NEW.starts_on >= y.start_date AND NEW.ends_on <= y.end_date
    ) THEN
        RAISE EXCEPTION 'Justificativa fora do vínculo.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$guard$;
CREATE TRIGGER absence_justification_scope BEFORE INSERT ON absence_justifications
    FOR EACH ROW EXECUTE FUNCTION validate_absence_justification();

CREATE FUNCTION validate_absence_justification_revision() RETURNS trigger LANGUAGE plpgsql AS $guard$
DECLARE
    j absence_justifications%ROWTYPE;
    previous absence_justification_revisions%ROWTYPE;
    year_id uuid;
    closed boolean;
BEGIN
    SELECT * INTO j FROM absence_justifications WHERE id = NEW.absence_justification_id;
    SELECT school_year_id INTO year_id FROM school_classes WHERE id = j.school_class_id FOR UPDATE;
    SELECT * INTO previous FROM absence_justification_revisions WHERE absence_justification_id = j.id ORDER BY version DESC LIMIT 1;
    IF NEW.version <> COALESCE(previous.version, 0) + 1
        OR (previous.version IS NULL AND NEW.status <> 'received')
        OR (previous.version IS NOT NULL AND (NEW.status = 'received' OR previous.status = 'refused' OR previous.status = NEW.status)) THEN
        RAISE EXCEPTION 'Revisão inválida ou desatualizada.' USING ERRCODE = '23514';
    END IF;
    IF NEW.status <> 'received' THEN
        IF NOT EXISTS (SELECT 1 FROM student_enrollments e WHERE e.id = j.student_enrollment_id AND e.student_id = j.student_id AND e.school_id = j.school_id AND e.school_class_id = j.school_class_id AND e.deleted_at IS NULL AND e.started_at <= j.starts_on AND (e.ended_at IS NULL OR e.ended_at >= j.ends_on)) THEN
            RAISE EXCEPTION 'Vínculo alterado.' USING ERRCODE = '23514';
        END IF;
        PERFORM 1 FROM school_years WHERE id = year_id FOR SHARE;
        PERFORM 1 FROM class_year_closures WHERE school_class_id = j.school_class_id FOR UPDATE;
        IF EXISTS (SELECT 1 FROM class_year_closures WHERE school_class_id = j.school_class_id AND closed_at IS NOT NULL) THEN
            RAISE EXCEPTION 'Ano encerrado.' USING ERRCODE = '23514';
        END IF;
        SELECT EXISTS (SELECT 1 FROM academic_periods WHERE school_year_id = year_id
            AND starts_on <= j.ends_on AND ends_on >= j.starts_on AND closed_at IS NOT NULL) INTO closed;
        IF closed AND NEW.closed_reason IS NULL THEN
            RAISE EXCEPTION 'Período fechado exige correção autorizada.' USING ERRCODE = '23514';
        END IF;
        IF NEW.status = 'confirmed' AND EXISTS (
            SELECT 1 FROM absence_justifications other
            JOIN LATERAL (SELECT status FROM absence_justification_revisions WHERE absence_justification_id = other.id ORDER BY version DESC LIMIT 1) last ON true
            WHERE other.id <> j.id AND other.student_enrollment_id = j.student_enrollment_id
              AND other.starts_on <= j.ends_on AND other.ends_on >= j.starts_on AND last.status = 'confirmed'
        ) THEN
            RAISE EXCEPTION 'Intervalo já conferido.' USING ERRCODE = '23514';
        END IF;
    END IF;
    RETURN NEW;
END;
$guard$;
CREATE TRIGGER absence_justification_revision_scope BEFORE INSERT ON absence_justification_revisions
    FOR EACH ROW EXECUTE FUNCTION validate_absence_justification_revision();

CREATE FUNCTION guard_attendance_justification_owner() RETURNS trigger LANGUAGE plpgsql AS $guard$
BEGIN
    -- Uma correção independente de J para F/P perde a titularidade.
    IF NEW.status <> 'justified' THEN
        NEW.absence_justification_revision_id := NULL;
    END IF;
    IF TG_OP = 'UPDATE' AND OLD.absence_justification_revision_id IS NOT NULL AND NEW.status = 'justified' AND NEW.absence_justification_revision_id IS DISTINCT FROM OLD.absence_justification_revision_id THEN
        RAISE EXCEPTION 'Não altere a origem de uma marca justificada.' USING ERRCODE = '23514';
    END IF;
    IF NEW.absence_justification_revision_id IS NOT NULL
        AND (TG_OP = 'INSERT' OR NEW.absence_justification_revision_id IS DISTINCT FROM OLD.absence_justification_revision_id) THEN
        IF TG_OP = 'INSERT' OR OLD.status <> 'absent' OR NEW.status <> 'justified' OR NOT EXISTS (
            SELECT 1 FROM absence_justification_revisions r JOIN absence_justifications j ON j.id = r.absence_justification_id
            JOIN attendance_sessions s ON s.id = NEW.attendance_session_id
            WHERE r.id = NEW.absence_justification_revision_id AND r.status = 'confirmed'
              AND j.student_id = NEW.student_id AND j.school_class_id = s.school_class_id
              AND s.attendance_date BETWEEN j.starts_on AND j.ends_on
              AND NOT EXISTS (SELECT 1 FROM absence_justification_revisions newer WHERE newer.absence_justification_id = j.id AND newer.version > r.version)
        ) THEN
            RAISE EXCEPTION 'Origem de justificativa inválida.' USING ERRCODE = '23514';
        END IF;
    END IF;
    RETURN NEW;
END;
$guard$;
CREATE TRIGGER attendance_justification_owner BEFORE INSERT OR UPDATE ON attendance_marks
    FOR EACH ROW EXECUTE FUNCTION guard_attendance_justification_owner();

CREATE FUNCTION validate_absence_justification_effect() RETURNS trigger LANGUAGE plpgsql AS $guard$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM absence_justification_revisions r JOIN absence_justifications j ON j.id = r.absence_justification_id
        JOIN attendance_marks m ON m.id = NEW.attendance_mark_id
        JOIN attendance_sessions s ON s.id = m.attendance_session_id
        WHERE r.id = NEW.revision_id AND m.student_id = j.student_id AND s.school_class_id = j.school_class_id
          AND s.attendance_date BETWEEN j.starts_on AND j.ends_on AND m.status = NEW.after_status
          AND ((r.status = 'confirmed' AND NEW.after_status = 'justified' AND m.absence_justification_revision_id = r.id)
            OR (r.status = 'refused' AND NEW.after_status = 'absent' AND m.absence_justification_revision_id IS NULL
                AND EXISTS (SELECT 1 FROM absence_justification_effects old_effect
                    JOIN absence_justification_revisions old_revision ON old_revision.id = old_effect.revision_id
                    WHERE old_revision.absence_justification_id = j.id AND old_effect.attendance_mark_id = m.id
                    AND old_effect.after_status = 'justified')))
    ) THEN
        RAISE EXCEPTION 'Efeito não corresponde à revisão e marca.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$guard$;
CREATE TRIGGER absence_justification_effect_scope BEFORE INSERT ON absence_justification_effects
    FOR EACH ROW EXECUTE FUNCTION validate_absence_justification_effect();
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve os protocolos e as revisões de justificativas.');
    }
};
