<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        // Reutiliza a extensão e o índice composto de turma da 000079.
        DB::connection('tenant')->unprepared(<<<'SQL'
CREATE EXTENSION IF NOT EXISTS btree_gist;
LOCK TABLE school_classes IN SHARE MODE;
CREATE TABLE school_class_schedule_versions (
    id uuid PRIMARY KEY,
    school_class_id uuid NOT NULL,
    school_id uuid NOT NULL,
    school_year_id uuid NOT NULL,
    mediation integer,
    alternance boolean,
    valid_from date NOT NULL,
    valid_until date,
    recorded_by uuid NOT NULL,
    recorded_at timestamp without time zone NOT NULL,
    reason varchar(120) NOT NULL,
    creation_xact xid8 NOT NULL,
    creation_transaction_at timestamp with time zone NOT NULL,
    CONSTRAINT schedule_version_class_scope FOREIGN KEY (school_class_id, school_id, school_year_id)
        REFERENCES school_classes (id, school_id, school_year_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT schedule_version_scope_unique UNIQUE (id, school_class_id),
    CONSTRAINT schedule_version_mediation CHECK (mediation IS NULL OR mediation IN (1, 2, 3)),
    CONSTRAINT schedule_version_dates CHECK (valid_until IS NULL OR valid_until >= valid_from),
    CONSTRAINT schedule_version_reason CHECK (length(trim(reason)) > 0),
    CONSTRAINT schedule_version_no_overlap EXCLUDE USING gist (
        school_class_id WITH =, daterange(valid_from, valid_until, '[)') WITH &&
    )
);
CREATE UNIQUE INDEX schedule_version_one_open ON school_class_schedule_versions (school_class_id) WHERE valid_until IS NULL;

CREATE TABLE school_class_schedule_intervals (
    version_id uuid NOT NULL,
    school_class_id uuid NOT NULL,
    weekday integer NOT NULL,
    start_minute integer NOT NULL,
    end_minute integer NOT NULL,
    PRIMARY KEY (version_id, weekday, start_minute),
    CONSTRAINT schedule_interval_version_scope FOREIGN KEY (version_id, school_class_id)
        REFERENCES school_class_schedule_versions (id, school_class_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT schedule_interval_weekday CHECK (weekday BETWEEN 1 AND 7),
    CONSTRAINT schedule_interval_minutes CHECK (
        start_minute BETWEEN 0 AND 1440 AND end_minute BETWEEN 0 AND 1440
        AND start_minute % 5 = 0 AND end_minute % 5 = 0 AND start_minute < end_minute
    ),
    CONSTRAINT schedule_interval_no_overlap EXCLUDE USING gist (
        version_id WITH =, weekday WITH =, int4range(start_minute, end_minute, '[)') WITH &&
    )
);

CREATE FUNCTION protect_school_class_schedule_version() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'INSERT' THEN
        -- Sobrescrever inclusive valores fornecidos pelo chamador. O xid8
        -- identifica a transação de topo, inclusive através de savepoints;
        -- o instante distingue transações em clusters restaurados.
        NEW.creation_xact := pg_current_xact_id();
        NEW.creation_transaction_at := transaction_timestamp();
        RETURN NEW;
    END IF;
    IF OLD.valid_until IS NOT NULL OR NEW.valid_until IS NULL
        OR (to_jsonb(NEW) - 'valid_until') IS DISTINCT FROM (to_jsonb(OLD) - 'valid_until') THEN
        RAISE EXCEPTION 'A versão da jornada permite somente o encerramento de uma vigência aberta.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER school_class_schedule_version_protect BEFORE INSERT OR UPDATE ON school_class_schedule_versions
FOR EACH ROW EXECUTE FUNCTION protect_school_class_schedule_version();

CREATE FUNCTION protect_school_class_schedule_interval() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    parent_version school_class_schedule_versions%ROWTYPE;
BEGIN
    IF TG_OP = 'UPDATE' THEN
        RAISE EXCEPTION 'Os intervalos da jornada são imutáveis.' USING ERRCODE = '23514';
    END IF;
    SELECT * INTO parent_version FROM school_class_schedule_versions
        WHERE id = NEW.version_id AND school_class_id = NEW.school_class_id;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Versão da jornada inexistente no escopo informado.' USING ERRCODE = '23503';
    END IF;
    IF parent_version.valid_until IS NOT NULL
        OR parent_version.creation_xact IS DISTINCT FROM pg_current_xact_id()
        OR parent_version.creation_transaction_at IS DISTINCT FROM transaction_timestamp() THEN
        RAISE EXCEPTION 'Intervalos só podem ser inseridos na transação de criação de uma versão aberta.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER school_class_schedule_interval_protect BEFORE INSERT OR UPDATE ON school_class_schedule_intervals
FOR EACH ROW EXECUTE FUNCTION protect_school_class_schedule_interval();

REVOKE ALL ON TABLE school_class_schedule_versions, school_class_schedule_intervals FROM PUBLIC;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
        REVOKE ALL ON TABLE school_class_schedule_versions, school_class_schedule_intervals FROM astuti_aplicacao;
        GRANT SELECT, INSERT, UPDATE (valid_until) ON TABLE school_class_schedule_versions TO astuti_aplicacao;
        GRANT SELECT, INSERT ON TABLE school_class_schedule_intervals TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
        // Sem reconstrução retroativa nem cópia do cadastro censitário.
    }

    public function down(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
LOCK TABLE school_class_schedule_intervals, school_class_schedule_versions IN ACCESS EXCLUSIVE MODE;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM school_class_schedule_intervals)
        OR EXISTS (SELECT 1 FROM school_class_schedule_versions) THEN
        RAISE EXCEPTION 'Histórico de jornada existente: preserve o schema e os dados antes de reverter.' USING ERRCODE = '23514';
    END IF;
END;
$$;
DROP TABLE school_class_schedule_intervals;
DROP TABLE school_class_schedule_versions;
DROP FUNCTION protect_school_class_schedule_interval();
DROP FUNCTION protect_school_class_schedule_version();
SQL);
    }
};
