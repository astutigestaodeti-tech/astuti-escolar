<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        // A extensão e os índices compostos dos pais já são compartilhados
        // com a migration 000079. Não removê-los na reversão.
        DB::connection('tenant')->unprepared(<<<'SQL'
CREATE EXTENSION IF NOT EXISTS btree_gist;
LOCK TABLE school_classes, school_class_census, student_enrollments IN SHARE MODE;
CREATE TABLE enrollment_additional_participations (
    id uuid PRIMARY KEY,
    enrollment_id uuid NOT NULL,
    school_id uuid NOT NULL,
    offering_school_id uuid NOT NULL,
    school_year_id uuid NOT NULL,
    school_class_id uuid NOT NULL,
    class_type integer NOT NULL,
    valid_from date NOT NULL,
    valid_until date,
    recorded_by uuid NOT NULL,
    recorded_at timestamp without time zone NOT NULL,
    CONSTRAINT additional_participation_enrollment_scope FOREIGN KEY (enrollment_id, school_id, school_year_id)
        REFERENCES student_enrollments (id, school_id, school_year_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT additional_participation_class_scope FOREIGN KEY (school_class_id, offering_school_id, school_year_id)
        REFERENCES school_classes (id, school_id, school_year_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT additional_participation_type CHECK (class_type IN (4, 5)),
    CONSTRAINT additional_participation_dates CHECK (valid_until IS NULL OR valid_until >= valid_from),
    CONSTRAINT additional_participation_no_overlap EXCLUDE USING gist (
        enrollment_id WITH =, school_class_id WITH =, daterange(valid_from, valid_until, '[)') WITH &&
    )
);
CREATE UNIQUE INDEX additional_participation_one_open ON enrollment_additional_participations (enrollment_id, school_class_id) WHERE valid_until IS NULL;
CREATE INDEX additional_participation_class_history ON enrollment_additional_participations (school_class_id);
CREATE FUNCTION protect_enrollment_additional_participation() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF OLD.valid_until IS NOT NULL OR NEW.valid_until IS NULL
        OR (to_jsonb(NEW) - 'valid_until') IS DISTINCT FROM (to_jsonb(OLD) - 'valid_until') THEN
        RAISE EXCEPTION 'A participação adicional permite somente o encerramento de uma vigência aberta.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER enrollment_additional_participation_close_only BEFORE UPDATE ON enrollment_additional_participations
FOR EACH ROW EXECUTE FUNCTION protect_enrollment_additional_participation();
REVOKE ALL ON TABLE enrollment_additional_participations FROM PUBLIC;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
        REVOKE ALL ON TABLE enrollment_additional_participations FROM astuti_aplicacao;
        GRANT SELECT, INSERT, UPDATE (valid_until) ON TABLE enrollment_additional_participations TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
        // Sem carga inicial: cadastro e matrículas legadas não provam nova
        // participação. O serviço posterior validará o tipo no corte sem
        // reescrever o histórico por alteração do Censo atual.
    }

    public function down(): void
    {
        // Não perder participações comprovadas, mesmo já encerradas.
        DB::connection('tenant')->unprepared(<<<'SQL'
LOCK TABLE enrollment_additional_participations IN ACCESS EXCLUSIVE MODE;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM enrollment_additional_participations) THEN
        RAISE EXCEPTION 'Participações adicionais existentes: preserve o schema e os dados antes de reverter.' USING ERRCODE = '23514';
    END IF;
END;
$$;
DROP TABLE enrollment_additional_participations;
DROP FUNCTION protect_enrollment_additional_participation();
SQL);
    }
};
