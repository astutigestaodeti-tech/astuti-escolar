<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
CREATE TABLE pnae_meal_execution_versions (
    id uuid PRIMARY KEY,
    school_id uuid NOT NULL REFERENCES schools(id) ON DELETE RESTRICT,
    menu_version_id uuid NOT NULL,
    service_on date NOT NULL CHECK (isfinite(service_on)),
    meal_code smallint NOT NULL CHECK (meal_code BETWEEN 1 AND 4),
    revision integer NOT NULL CHECK (revision > 0),
    previous_version_id uuid REFERENCES pnae_meal_execution_versions(id) ON DELETE RESTRICT,
    status varchar(12) NOT NULL CHECK (status IN ('planned', 'produced', 'served', 'zero', 'cancelled')),
    planned_portions integer CHECK (planned_portions BETWEEN 0 AND 1000000),
    produced_portions integer CHECK (produced_portions BETWEEN 0 AND 1000000),
    served_portions integer CHECK (served_portions BETWEEN 0 AND 1000000),
    leftover_portions integer CHECK (leftover_portions BETWEEN 0 AND 1000000),
    served_version_id uuid,
    reason_code smallint,
    revision_reason_code smallint,
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL,
    UNIQUE (school_id, menu_version_id, service_on, meal_code, revision),
    UNIQUE (previous_version_id),
    CHECK ((revision = 1 AND previous_version_id IS NULL AND revision_reason_code IS NULL)
        OR (revision > 1 AND previous_version_id IS NOT NULL AND revision_reason_code IS NOT NULL AND revision_reason_code BETWEEN 1 AND 3)),
    CHECK (
        (status = 'planned' AND planned_portions IS NOT NULL AND produced_portions IS NULL
            AND served_portions IS NULL AND leftover_portions IS NULL AND served_version_id IS NULL AND reason_code IS NULL)
        OR (status = 'produced' AND produced_portions IS NOT NULL AND produced_portions > 0
            AND served_portions IS NULL AND leftover_portions IS NULL AND served_version_id IS NULL AND reason_code IS NULL)
        OR (status = 'served' AND served_portions IS NOT NULL AND served_portions > 0
            AND served_version_id IS NOT NULL AND reason_code IS NULL)
        OR (status = 'zero' AND served_portions IS NOT NULL AND served_portions = 0 AND served_version_id IS NULL
            AND reason_code IS NOT NULL AND reason_code BETWEEN 1 AND 4)
        OR (status = 'cancelled' AND produced_portions IS NULL AND served_portions IS NULL
            AND leftover_portions IS NULL AND served_version_id IS NULL AND reason_code IS NOT NULL AND reason_code BETWEEN 5 AND 8)
    ),
    CHECK (leftover_portions IS NULL OR produced_portions IS NOT NULL),
    CHECK (produced_portions IS NULL OR COALESCE(served_portions, 0) + COALESCE(leftover_portions, 0) <= produced_portions)
);
CREATE INDEX pnae_execution_menu_day ON pnae_meal_execution_versions(menu_version_id, service_on);
COMMENT ON TABLE pnae_meal_execution_versions IS 'Fatos coletivos, por slot do cardápio; ausência de linha não é zero. Revisão por INSERT.';
COMMENT ON COLUMN pnae_meal_execution_versions.menu_version_id IS 'Referência verificada por trigger à publicação imutável da 000092; guarda de TRUNCATE e substituição.';
COMMENT ON COLUMN pnae_meal_execution_versions.served_version_id IS 'Referência à confirmação técnica exata da 000092, nunca inferida de porções.';
COMMENT ON COLUMN pnae_meal_execution_versions.reason_code IS '1 ausência de demanda; 2 preparo não disponibilizado; 3 interrupção durante serviço; 4 outra contingência operacional; 5 suspensão das atividades; 6 falta de insumo; 7 indisponibilidade de equipe/equipamento; 8 contingência operacional.';
COMMENT ON COLUMN pnae_meal_execution_versions.revision_reason_code IS '1 correção de contagem; 2 complementação de registro; 3 correção de situação.';

-- Ordem única: designações PNAE, cardápio, execução.
CREATE FUNCTION lock_pnae_execution() RETURNS void LANGUAGE plpgsql AS $$
BEGIN
    PERFORM pg_advisory_xact_lock(5786634335826214914);
    PERFORM pg_advisory_xact_lock(5567942641292673025);
    PERFORM pg_advisory_xact_lock(5567942641292673026);
END;
$$;

CREATE FUNCTION protect_pnae_execution_fact() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    menu record;
    school_year record;
    prior record;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Fato de execução imutável.' USING ERRCODE = '23514';
    END IF;
    PERFORM lock_pnae_execution();
    SELECT * INTO menu FROM pnae_menu_versions WHERE id = NEW.menu_version_id AND status = 'published';
    IF menu.id IS NULL OR NEW.service_on < menu.valid_from OR NEW.service_on >= menu.valid_until
        OR EXISTS (SELECT 1 FROM pnae_menu_versions v WHERE v.series_id = menu.series_id AND v.status = 'published'
            AND v.revision > menu.revision AND v.valid_from <= NEW.service_on)
        OR NOT EXISTS (SELECT 1 FROM jsonb_array_elements(menu.slots) s
            WHERE s->>'day' = NEW.service_on::text AND (s->>'meal')::integer = NEW.meal_code)
        OR NOT EXISTS (SELECT 1 FROM schools WHERE id = NEW.school_id AND status = 'active' AND deleted_at IS NULL) THEN
        RAISE EXCEPTION 'Escola ou oferta central indisponível.' USING ERRCODE = '23514';
    END IF;
    SELECT id, start_date, end_date, status, deleted_at INTO school_year FROM school_years WHERE id = menu.school_year_id FOR SHARE;
    IF school_year.id IS NULL OR school_year.deleted_at IS NOT NULL OR school_year.status = 'completed'
        OR school_year.start_date IS NULL OR school_year.end_date IS NULL
        OR NEW.service_on < school_year.start_date OR NEW.service_on > school_year.end_date THEN
        RAISE EXCEPTION 'Ano letivo indisponível.' USING ERRCODE = '23514';
    END IF;
    IF NEW.served_version_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM pnae_menu_served_versions s WHERE s.id = NEW.served_version_id
            AND s.school_id = NEW.school_id AND s.menu_version_id = NEW.menu_version_id
            AND s.service_on = NEW.service_on AND s.meal_code = NEW.meal_code
    ) THEN
        RAISE EXCEPTION 'Confirmação técnica não pertence ao slot.' USING ERRCODE = '23514';
    END IF;
    SELECT * INTO prior FROM pnae_meal_execution_versions
        WHERE school_id = NEW.school_id AND menu_version_id = NEW.menu_version_id
          AND service_on = NEW.service_on AND meal_code = NEW.meal_code
        ORDER BY revision DESC LIMIT 1;
    IF (prior.id IS NULL AND NEW.revision <> 1)
        OR (prior.id IS NOT NULL AND (NEW.previous_version_id IS DISTINCT FROM prior.id
            OR NEW.revision::bigint <> prior.revision::bigint + 1)) THEN
        RAISE EXCEPTION 'Revisão de execução desatualizada.' USING ERRCODE = '23514';
    END IF;
    NEW.recorded_at := clock_timestamp();
    RETURN NEW;
END;
$$;
CREATE TRIGGER pnae_execution_protect BEFORE INSERT OR UPDATE OR DELETE ON pnae_meal_execution_versions
    FOR EACH ROW EXECUTE FUNCTION protect_pnae_execution_fact();

-- A 000092 já veda UPDATE/DELETE. As guardas adicionais preservam
-- a referência mesmo para execução sem confirmação de preparações.
CREATE FUNCTION guard_pnae_execution_source() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'TRUNCATE' THEN
        IF TG_TABLE_NAME = 'pnae_menu_exceptions' THEN
            IF EXISTS (SELECT 1 FROM pnae_menu_exceptions x JOIN pnae_meal_execution_versions e
                ON e.school_id = x.school_id AND e.menu_version_id = x.menu_version_id
                AND e.service_on = x.service_on AND e.meal_code = x.meal_code) THEN
                RAISE EXCEPTION 'Execução referencia exceção preservada.' USING ERRCODE = '23514';
            END IF;
            RETURN NULL;
        END IF;
        -- AFTER TRUNCATE: a limpeza conjunta do teste continua possível
        -- quando não restam fatos de execução. O papel web não tem TRUNCATE.
        IF EXISTS (SELECT 1 FROM pnae_meal_execution_versions e
            WHERE NOT EXISTS (SELECT 1 FROM pnae_menu_versions m WHERE m.id = e.menu_version_id)
                OR (e.served_version_id IS NOT NULL AND NOT EXISTS
                    (SELECT 1 FROM pnae_menu_served_versions s WHERE s.id = e.served_version_id))) THEN
            RAISE EXCEPTION 'Execução referencia cardápio preservado.' USING ERRCODE = '23514';
        END IF;
        RETURN NULL;
    END IF;
    PERFORM lock_pnae_execution();
    IF TG_TABLE_NAME = 'pnae_menu_versions' THEN
        IF NEW.status = 'published' AND EXISTS (
            SELECT 1 FROM pnae_meal_execution_versions e JOIN pnae_menu_versions m ON m.id = e.menu_version_id
            WHERE m.series_id = NEW.series_id AND e.service_on >= NEW.valid_from
        ) THEN
            RAISE EXCEPTION 'Publicação afetaria execução preservada.' USING ERRCODE = '23514';
        END IF;
    ELSIF EXISTS (SELECT 1 FROM pnae_meal_execution_versions e
        WHERE e.school_id = NEW.school_id AND e.menu_version_id = NEW.menu_version_id
            AND e.service_on = NEW.service_on AND e.meal_code = NEW.meal_code) THEN
        RAISE EXCEPTION 'Exceção afetaria execução preservada.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER pnae_execution_guard_publication BEFORE INSERT ON pnae_menu_versions
    FOR EACH ROW EXECUTE FUNCTION guard_pnae_execution_source();
CREATE TRIGGER pnae_execution_guard_exception BEFORE INSERT ON pnae_menu_exceptions
    FOR EACH ROW EXECUTE FUNCTION guard_pnae_execution_source();
CREATE TRIGGER pnae_execution_guard_exception_truncate BEFORE TRUNCATE ON pnae_menu_exceptions
    FOR EACH STATEMENT EXECUTE FUNCTION guard_pnae_execution_source();
CREATE TRIGGER pnae_execution_guard_menu_truncate AFTER TRUNCATE ON pnae_menu_versions
    FOR EACH STATEMENT EXECUTE FUNCTION guard_pnae_execution_source();
CREATE TRIGGER pnae_execution_guard_served_truncate AFTER TRUNCATE ON pnae_menu_served_versions
    FOR EACH STATEMENT EXECUTE FUNCTION guard_pnae_execution_source();

REVOKE ALL ON TABLE pnae_meal_execution_versions FROM PUBLIC;
REVOKE INSERT (id, school_id, menu_version_id, service_on, meal_code, revision, previous_version_id, status, planned_portions, produced_portions, served_portions, leftover_portions, served_version_id, reason_code, revision_reason_code, recorded_by, recorded_at), UPDATE (id, school_id, menu_version_id, service_on, meal_code, revision, previous_version_id, status, planned_portions, produced_portions, served_portions, leftover_portions, served_version_id, reason_code, revision_reason_code, recorded_by, recorded_at) ON pnae_meal_execution_versions FROM PUBLIC;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
        REVOKE ALL ON TABLE pnae_meal_execution_versions FROM astuti_aplicacao;
        REVOKE INSERT (id, school_id, menu_version_id, service_on, meal_code, revision, previous_version_id, status, planned_portions, produced_portions, served_portions, leftover_portions, served_version_id, reason_code, revision_reason_code, recorded_by, recorded_at), UPDATE (id, school_id, menu_version_id, service_on, meal_code, revision, previous_version_id, status, planned_portions, produced_portions, served_portions, leftover_portions, served_version_id, reason_code, revision_reason_code, recorded_by, recorded_at) ON pnae_meal_execution_versions FROM astuti_aplicacao;
        GRANT SELECT, INSERT (id, school_id, menu_version_id, service_on, meal_code, revision, previous_version_id, status, planned_portions, produced_portions, served_portions, leftover_portions, served_version_id, reason_code, revision_reason_code, recorded_by) ON pnae_meal_execution_versions TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
LOCK TABLE pnae_meal_execution_versions IN ACCESS EXCLUSIVE MODE;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pnae_meal_execution_versions) THEN
        RAISE EXCEPTION 'Execução de refeições existente: preserve os dados antes de reverter a 000093.' USING ERRCODE = '23514';
    END IF;
END;
$$;
DROP TRIGGER pnae_execution_guard_publication ON pnae_menu_versions;
DROP TRIGGER pnae_execution_guard_exception ON pnae_menu_exceptions;
DROP TRIGGER pnae_execution_guard_exception_truncate ON pnae_menu_exceptions;
DROP TRIGGER pnae_execution_guard_menu_truncate ON pnae_menu_versions;
DROP TRIGGER pnae_execution_guard_served_truncate ON pnae_menu_served_versions;
DROP TABLE pnae_meal_execution_versions;
DROP FUNCTION guard_pnae_execution_source();
DROP FUNCTION protect_pnae_execution_fact();
DROP FUNCTION lock_pnae_execution();
SQL);
    }
};
