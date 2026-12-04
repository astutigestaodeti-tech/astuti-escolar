<?php

use App\Academics\EnrollmentAllocationHistory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $db = DB::connection('tenant');
        // btree_gist é extensão confiável do PostgreSQL; não removê-la no down,
        // pois pode já existir ou ser compartilhada por outras restrições.
        $db->unprepared(<<<'SQL'
CREATE EXTENSION IF NOT EXISTS btree_gist;
LOCK TABLE school_classes, school_class_census, student_enrollments IN SHARE MODE;
CREATE UNIQUE INDEX class_allocation_parent_scope ON school_classes (id, school_id, school_year_id);
CREATE UNIQUE INDEX enrollment_allocation_parent_scope ON student_enrollments (id, school_id, school_year_id);
CREATE TABLE enrollment_class_allocations (
    id uuid PRIMARY KEY,
    enrollment_id uuid NOT NULL,
    school_id uuid NOT NULL,
    school_year_id uuid NOT NULL,
    school_class_id uuid,
    inep_stage_code integer,
    class_inep_stage_code integer,
    class_type integer,
    valid_from date NOT NULL,
    valid_until date,
    recorded_by uuid,
    recorded_at timestamp without time zone NOT NULL,
    source varchar(40) NOT NULL,
    reason varchar(120) NOT NULL,
    CONSTRAINT allocation_enrollment_scope FOREIGN KEY (enrollment_id, school_id, school_year_id)
        REFERENCES student_enrollments (id, school_id, school_year_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT allocation_class_scope FOREIGN KEY (school_class_id, school_id, school_year_id)
        REFERENCES school_classes (id, school_id, school_year_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT allocation_dates CHECK (valid_until IS NULL OR valid_until >= valid_from),
    CONSTRAINT allocation_source CHECK (source IN ('estado na implantação', 'ingresso', 'transferencia', 'troca_turma', 'troca_etapa', 'censo', 'restauracao') AND length(trim(reason)) > 0),
    CONSTRAINT allocation_actor CHECK (recorded_by IS NOT NULL OR source = 'estado na implantação'),
    CONSTRAINT allocation_class_codes CHECK (school_class_id IS NOT NULL OR (class_inep_stage_code IS NULL AND class_type IS NULL)),
    CONSTRAINT allocation_no_overlap EXCLUDE USING gist (enrollment_id WITH =, daterange(valid_from, valid_until, '[)') WITH &&)
);
CREATE UNIQUE INDEX allocation_one_open ON enrollment_class_allocations (enrollment_id) WHERE valid_until IS NULL;
CREATE INDEX allocation_class_history ON enrollment_class_allocations (school_class_id);
CREATE FUNCTION protect_enrollment_class_allocation() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF OLD.valid_until IS NOT NULL OR NEW.valid_until IS NULL
        OR (to_jsonb(NEW) - 'valid_until') IS DISTINCT FROM (to_jsonb(OLD) - 'valid_until') THEN
        RAISE EXCEPTION 'A alocação histórica permite somente o encerramento de uma vigência aberta.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER enrollment_class_allocation_close_only BEFORE UPDATE ON enrollment_class_allocations
FOR EACH ROW EXECUTE FUNCTION protect_enrollment_class_allocation();
REVOKE ALL ON TABLE enrollment_class_allocations FROM PUBLIC;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
        REVOKE ALL ON TABLE enrollment_class_allocations FROM astuti_aplicacao;
        GRANT SELECT, INSERT, UPDATE (valid_until) ON TABLE enrollment_class_allocations TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
        // Mesma transação da migration: qualquer FK inválida aborta tudo.
        EnrollmentAllocationHistory::seedCurrent();
    }

    public function down(): void
    {
        // Apenas objetos desta migration. Guardar as alocações produzidas em
        // backup verificado antes do down, conforme roteiro especial.
        DB::connection('tenant')->unprepared(<<<'SQL'
DROP TABLE enrollment_class_allocations;
DROP FUNCTION protect_enrollment_class_allocation();
DROP INDEX enrollment_allocation_parent_scope;
DROP INDEX class_allocation_parent_scope;
SQL);
    }
};
