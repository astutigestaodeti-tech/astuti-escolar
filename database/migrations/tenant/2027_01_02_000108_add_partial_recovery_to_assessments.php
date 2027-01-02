<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recuperação de cada avaliação parcial (instrumento): uma nota de recuperação
 * própria por avaliação, ligada na política. A nota original fica guardada; o
 * cálculo aplica a regra de substituição da política (maior ou média). Quem não
 * compareceu faz a recuperação como segunda chamada. Coluna nova com valor
 * padrão desligado; nenhuma nota existente muda.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->table('assessment_policies', function (Blueprint $table): void {
            $table->boolean('partial_recovery')->default(false);
        });
        $db = DB::connection('tenant');
        $db->statement('ALTER TABLE assessment_attempts DROP CONSTRAINT assessment_attempts_kind_check');
        // Alargamento sem perda: "instrument_recovery" não cabe em 12 caracteres.
        $db->statement('ALTER TABLE assessment_attempts ALTER COLUMN kind TYPE varchar(24)');
        $db->statement("ALTER TABLE assessment_attempts ADD CONSTRAINT assessment_attempts_kind_check CHECK (revision >= 1 AND ((kind = 'instrument' AND assessment_instrument_id IS NOT NULL AND target_key = 'instrument:' || assessment_instrument_id::text) OR (kind = 'instrument_recovery' AND assessment_instrument_id IS NOT NULL AND target_key = 'recovery:' || assessment_instrument_id::text) OR (kind IN ('parallel', 'final') AND assessment_instrument_id IS NULL AND target_key = kind)))");
        $db->unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION guard_assessment_supplemental() RETURNS trigger LANGUAGE plpgsql AS $guard$
DECLARE
    year_id uuid;
    class_code integer;
    enrollment_code integer;
    expected_group text;
    p assessment_policies%ROWTYPE;
    period academic_periods%ROWTYPE;
    instrument assessment_instruments%ROWTYPE;
BEGIN
    SELECT c.school_year_id, census.inep_stage_code INTO year_id, class_code
      FROM school_classes c LEFT JOIN school_class_census census ON census.school_class_id = c.id
     WHERE c.id = NEW.school_class_id;
    SELECT * INTO p FROM assessment_policies WHERE id = NEW.assessment_policy_id;
    SELECT * INTO period FROM academic_periods WHERE id = NEW.academic_period_id;
    IF p.school_year_id IS DISTINCT FROM year_id OR period.school_year_id IS DISTINCT FROM year_id
        OR p.stage_group IS DISTINCT FROM NEW.stage_group OR p.form NOT IN ('numeric', 'numeric_opinion')
        OR NEW.assessment_date NOT BETWEEN period.starts_on AND period.ends_on THEN
        RAISE EXCEPTION 'Escopo ou política inválidos na avaliação complementar.' USING ERRCODE = '23514';
    END IF;
    IF TG_TABLE_NAME = 'assessment_instruments' THEN
        IF NOT p.instruments THEN
            RAISE EXCEPTION 'Instrumentos desligados na política.' USING ERRCODE = '23514';
        END IF;
    ELSE
        SELECT e.inep_stage_code INTO enrollment_code FROM student_enrollments e
         JOIN school_classes c ON c.id = NEW.school_class_id
         WHERE e.id = NEW.student_enrollment_id AND e.school_class_id = c.id
            AND e.school_id = c.school_id AND e.school_year_id = c.school_year_id;
        IF NOT FOUND THEN
            RAISE EXCEPTION 'Matrícula fora do escopo da avaliação.' USING ERRCODE = '23514';
        END IF;
        IF class_code IS NULL OR class_code IN (22, 23, 56) THEN
            class_code := enrollment_code;
        END IF;
        expected_group := CASE
            WHEN class_code IN (1,2,3) THEN 'infant'
            WHEN class_code IN (14,15,16,17,18) THEN 'early'
            WHEN class_code IN (19,20,21,41) THEN 'late'
            WHEN class_code IN (67,69,70,71,72,73,74) THEN 'eja'
            ELSE NULL END;
        IF expected_group IS DISTINCT FROM NEW.stage_group
            OR (NEW.grade IS NOT NULL AND (NEW.grade > p.maximum OR NEW.grade <> round(NEW.grade, p.decimals)))
            OR (NEW.kind = 'parallel' AND NOT p.parallel_recovery)
            OR (NEW.kind = 'final' AND (NOT p.final_recovery OR period.number <> (SELECT max(number) FROM academic_periods WHERE school_year_id = year_id))) THEN
            RAISE EXCEPTION 'Nota ou modalidade incompatível com a política.' USING ERRCODE = '23514';
        END IF;
        IF NEW.kind IN ('instrument', 'instrument_recovery') THEN
            SELECT * INTO instrument FROM assessment_instruments WHERE id = NEW.assessment_instrument_id;
            IF NOT p.instruments OR instrument.school_class_id IS DISTINCT FROM NEW.school_class_id
                OR instrument.academic_period_id IS DISTINCT FROM NEW.academic_period_id
                OR instrument.curricular_component_id IS DISTINCT FROM NEW.curricular_component_id
                OR instrument.stage_group IS DISTINCT FROM NEW.stage_group
                OR (NEW.kind = 'instrument' AND instrument.assessment_date IS DISTINCT FROM NEW.assessment_date)
                OR (NEW.kind = 'instrument_recovery' AND (NOT p.partial_recovery OR NEW.assessment_date < instrument.assessment_date)) THEN
                RAISE EXCEPTION 'Instrumento fora do escopo da tentativa.' USING ERRCODE = '23514';
            END IF;
        END IF;
    END IF;
    RETURN NEW;
END;
$guard$;
SQL);
    }

    public function down(): void
    {
        $db = DB::connection('tenant');
        if ($db->table('assessment_attempts')->where('kind', 'instrument_recovery')->exists()
            || $db->table('assessment_policies')->where('partial_recovery', true)->exists()) {
            throw new RuntimeException('Há recuperações de avaliação parcial registradas: preserve o histórico.');
        }
        $db->statement('ALTER TABLE assessment_attempts DROP CONSTRAINT assessment_attempts_kind_check');
        $db->statement('ALTER TABLE assessment_attempts ALTER COLUMN kind TYPE varchar(12)');
        $db->statement("ALTER TABLE assessment_attempts ADD CONSTRAINT assessment_attempts_kind_check CHECK (revision >= 1 AND ((kind = 'instrument' AND assessment_instrument_id IS NOT NULL AND target_key = 'instrument:' || assessment_instrument_id::text) OR (kind IN ('parallel', 'final') AND assessment_instrument_id IS NULL AND target_key = kind)))");
        // Volta a regra antiga antes de retirar a coluna que ela não conhece.
        $db->unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION guard_assessment_supplemental() RETURNS trigger LANGUAGE plpgsql AS $guard$
DECLARE
    year_id uuid;
    class_code integer;
    enrollment_code integer;
    expected_group text;
    p assessment_policies%ROWTYPE;
    period academic_periods%ROWTYPE;
    instrument assessment_instruments%ROWTYPE;
BEGIN
    SELECT c.school_year_id, census.inep_stage_code INTO year_id, class_code
      FROM school_classes c LEFT JOIN school_class_census census ON census.school_class_id = c.id
     WHERE c.id = NEW.school_class_id;
    SELECT * INTO p FROM assessment_policies WHERE id = NEW.assessment_policy_id;
    SELECT * INTO period FROM academic_periods WHERE id = NEW.academic_period_id;
    IF p.school_year_id IS DISTINCT FROM year_id OR period.school_year_id IS DISTINCT FROM year_id
        OR p.stage_group IS DISTINCT FROM NEW.stage_group OR p.form NOT IN ('numeric', 'numeric_opinion')
        OR NEW.assessment_date NOT BETWEEN period.starts_on AND period.ends_on THEN
        RAISE EXCEPTION 'Escopo ou política inválidos na avaliação complementar.' USING ERRCODE = '23514';
    END IF;
    IF TG_TABLE_NAME = 'assessment_instruments' THEN
        IF NOT p.instruments THEN
            RAISE EXCEPTION 'Instrumentos desligados na política.' USING ERRCODE = '23514';
        END IF;
    ELSE
        SELECT e.inep_stage_code INTO enrollment_code FROM student_enrollments e
         JOIN school_classes c ON c.id = NEW.school_class_id
         WHERE e.id = NEW.student_enrollment_id AND e.school_class_id = c.id
            AND e.school_id = c.school_id AND e.school_year_id = c.school_year_id;
        IF NOT FOUND THEN
            RAISE EXCEPTION 'Matrícula fora do escopo da avaliação.' USING ERRCODE = '23514';
        END IF;
        IF class_code IS NULL OR class_code IN (22, 23, 56) THEN
            class_code := enrollment_code;
        END IF;
        expected_group := CASE
            WHEN class_code IN (1,2,3) THEN 'infant'
            WHEN class_code IN (14,15,16,17,18) THEN 'early'
            WHEN class_code IN (19,20,21,41) THEN 'late'
            WHEN class_code IN (67,69,70,71,72,73,74) THEN 'eja'
            ELSE NULL END;
        IF expected_group IS DISTINCT FROM NEW.stage_group
            OR (NEW.grade IS NOT NULL AND (NEW.grade > p.maximum OR NEW.grade <> round(NEW.grade, p.decimals)))
            OR (NEW.kind = 'parallel' AND NOT p.parallel_recovery)
            OR (NEW.kind = 'final' AND (NOT p.final_recovery OR period.number <> (SELECT max(number) FROM academic_periods WHERE school_year_id = year_id))) THEN
            RAISE EXCEPTION 'Nota ou modalidade incompatível com a política.' USING ERRCODE = '23514';
        END IF;
        IF NEW.kind = 'instrument' THEN
            SELECT * INTO instrument FROM assessment_instruments WHERE id = NEW.assessment_instrument_id;
            IF NOT p.instruments OR instrument.school_class_id IS DISTINCT FROM NEW.school_class_id
                OR instrument.academic_period_id IS DISTINCT FROM NEW.academic_period_id
                OR instrument.curricular_component_id IS DISTINCT FROM NEW.curricular_component_id
                OR instrument.stage_group IS DISTINCT FROM NEW.stage_group
                OR instrument.assessment_date IS DISTINCT FROM NEW.assessment_date THEN
                RAISE EXCEPTION 'Instrumento fora do escopo da tentativa.' USING ERRCODE = '23514';
            END IF;
        END IF;
    END IF;
    RETURN NEW;
END;
$guard$;
SQL);
        Schema::connection('tenant')->table('assessment_policies', function (Blueprint $table): void {
            $table->dropColumn('partial_recovery');
        });
    }
};
