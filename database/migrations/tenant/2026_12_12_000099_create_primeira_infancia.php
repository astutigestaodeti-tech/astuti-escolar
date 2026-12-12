<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
CREATE TABLE pi_settings (
    id smallint PRIMARY KEY CHECK (id = 1),
    cutoff_month smallint NOT NULL CHECK (cutoff_month BETWEEN 1 AND 12),
    cutoff_day smallint NOT NULL CHECK (cutoff_day BETWEEN 1 AND 28 OR
        (cutoff_month IN (1,3,5,7,8,10,12) AND cutoff_day BETWEEN 29 AND 31) OR
        (cutoff_month IN (4,6,9,11) AND cutoff_day BETWEEN 29 AND 30)),
    prepared_day smallint NOT NULL CHECK (prepared_day BETWEEN 1 AND 31),
    sent_day smallint NOT NULL CHECK (sent_day BETWEEN prepared_day AND 31),
    return_day smallint NOT NULL CHECK (return_day BETWEEN sent_day AND 31),
    retention_days integer NOT NULL CHECK (retention_days BETWEEN 30 AND 3650),
    territories jsonb NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(territories) = 'array'),
    updated_by uuid NOT NULL,
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE TABLE pi_batches (
    id uuid PRIMARY KEY,
    reference_month date NOT NULL CHECK (extract(day FROM reference_month) = 1),
    sent_on date,
    sent_by uuid,
    received_on date,
    receipt_method varchar(20) CHECK (receipt_method IN ('papel','planilha','oficio','email')),
    entered_by uuid NOT NULL,
    entry_role varchar(10) NOT NULL CHECK (entry_role IN ('social','education')),
    CHECK ((entry_role = 'social' AND sent_on IS NOT NULL AND sent_by = entered_by AND sent_by IS NOT NULL
        AND received_on IS NULL AND receipt_method IS NULL)
        OR (entry_role = 'education' AND sent_on IS NULL AND sent_by IS NULL
        AND received_on IS NOT NULL AND receipt_method IS NOT NULL)),
    source varchar(10) NOT NULL CHECK (source IN ('csv','manual')),
    quantity integer NOT NULL CHECK (quantity BETWEEN 1 AND 500 AND (source <> 'manual' OR quantity <= 30)),
    cutoff_date date NOT NULL,
    preparation_due date NOT NULL,
    sending_due date NOT NULL,
    feedback_due date NOT NULL,
    expires_on date NOT NULL CHECK (expires_on > coalesce(received_on,sent_on)),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    CHECK (preparation_due <= sending_due AND sending_due <= feedback_due)
);

CREATE TABLE pi_referrals (
    id uuid PRIMARY KEY,
    batch_id uuid NOT NULL REFERENCES pi_batches(id) ON DELETE RESTRICT,
    protocol varchar(32) NOT NULL UNIQUE,
    -- Conteúdo pessoal mínimo em envelope autenticado. NIS não é duplicado.
    identity_encrypted text NOT NULL,
    territory varchar(120) NOT NULL CHECK (char_length(btrim(territory)) > 0),
    identity_hmac char(64) NOT NULL UNIQUE CHECK (identity_hmac ~ '^[0-9a-f]{64}$'),
    nis_encrypted text,
    nis_hmac char(64) UNIQUE CHECK (nis_hmac ~ '^[0-9a-f]{64}$'),
    age_band varchar(12) NOT NULL CHECK (age_band IN ('creche','pre_escola')),
    reported_reason varchar(32) NOT NULL CHECK (reported_reason IN
        ('sem_informacao','nao_frequencia_informada','outra')),
    CHECK ((nis_encrypted IS NULL) = (nis_hmac IS NULL))
);
CREATE INDEX pi_referrals_batch_idx ON pi_referrals(batch_id);
CREATE INDEX pi_referrals_territory_idx ON pi_referrals(territory,age_band);

CREATE TABLE pi_match_suggestions (
    id uuid PRIMARY KEY,
    referral_id uuid NOT NULL REFERENCES pi_referrals(id) ON DELETE CASCADE,
    run_number integer NOT NULL CHECK (run_number > 0),
    kind varchar(12) NOT NULL CHECK (kind IN ('student','waitlist','none')),
    student_id uuid REFERENCES students(id) ON DELETE RESTRICT,
    enrollment_id uuid REFERENCES student_enrollments(id) ON DELETE RESTRICT,
    waitlist_request_id uuid REFERENCES waitlist_requests(id) ON DELETE RESTRICT,
    score smallint NOT NULL CHECK (score BETWEEN 0 AND 100),
    confidence varchar(12) NOT NULL CHECK (confidence IN ('high','possible','none')),
    criteria jsonb NOT NULL CHECK (jsonb_typeof(criteria) = 'array'),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE(id, referral_id),
    CHECK (
        (kind = 'student' AND student_id IS NOT NULL AND waitlist_request_id IS NULL AND confidence <> 'none')
        OR (kind = 'waitlist' AND student_id IS NULL AND enrollment_id IS NULL AND waitlist_request_id IS NOT NULL AND confidence <> 'none')
        OR (kind = 'none' AND student_id IS NULL AND enrollment_id IS NULL AND waitlist_request_id IS NULL AND confidence = 'none' AND score = 0)
    )
);
CREATE INDEX pi_match_referral_idx ON pi_match_suggestions(referral_id,run_number DESC);
CREATE INDEX pi_match_student_idx ON pi_match_suggestions(student_id);
CREATE INDEX pi_match_enrollment_idx ON pi_match_suggestions(enrollment_id);
CREATE INDEX pi_match_waitlist_idx ON pi_match_suggestions(waitlist_request_id);

CREATE TABLE pi_status_versions (
    id uuid PRIMARY KEY,
    referral_id uuid NOT NULL REFERENCES pi_referrals(id) ON DELETE CASCADE,
    version integer NOT NULL CHECK (version > 0),
    previous_status varchar(32),
    new_status varchar(32) NOT NULL CHECK (new_status IN
        ('situacao_nao_confirmada','matriculada','sem_matricula_identificada','solicitacao_ja_registrada','demanda_por_vaga')),
    decision varchar(12) NOT NULL CHECK (decision IN ('initial','confirm','reject','pending')),
    suggestion_id uuid,
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE(referral_id,version),
    FOREIGN KEY(suggestion_id,referral_id) REFERENCES pi_match_suggestions(id,referral_id) ON DELETE CASCADE,
    CHECK ((version = 1 AND previous_status IS NULL AND decision = 'initial'
        AND new_status = 'situacao_nao_confirmada' AND suggestion_id IS NULL)
        OR (version > 1 AND previous_status IS NOT NULL AND decision <> 'initial')),
    CHECK (decision NOT IN ('reject','pending') OR new_status = 'situacao_nao_confirmada'),
    CHECK (decision <> 'reject' OR suggestion_id IS NOT NULL)
);

-- Depois do prazo não restam registros individualizados nem chaves de cruzamento.
-- Somente contagens internas por mês/faixa/território/situação, sem protocolo.
-- A divulgação depende da proteção de células pequenas do PI03.
CREATE TABLE pi_anonymous_totals (
    reference_month date NOT NULL,
    age_band varchar(12) NOT NULL,
    status varchar(32) NOT NULL,
    quantity bigint NOT NULL CHECK (quantity > 0),
    territory varchar(120) NOT NULL,
    PRIMARY KEY(reference_month,age_band,territory,status)
);

CREATE TRIGGER student_merge_reference_guard
    BEFORE INSERT ON pi_match_suggestions FOR EACH ROW
    EXECUTE FUNCTION guard_student_merge_reference();
CREATE TRIGGER student_merge_dependency_guard
    BEFORE INSERT OR UPDATE OR DELETE ON pi_match_suggestions FOR EACH ROW
    EXECUTE FUNCTION guard_student_merge_enrollment_dependency('enrollment_id');

CREATE FUNCTION pi_guard_history() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    last_version integer;
    last_status varchar(32);
BEGIN
    PERFORM pg_advisory_xact_lock(hashtextextended('pi_history:' || NEW.referral_id::text,0));
    SELECT version,new_status INTO last_version,last_status
      FROM pi_status_versions WHERE referral_id = NEW.referral_id
      ORDER BY version DESC LIMIT 1;
    IF NEW.version <> coalesce(last_version,0) + 1
       OR NEW.previous_status IS DISTINCT FROM last_status THEN
        RAISE EXCEPTION 'Histórico da primeira infância desatualizado.' USING ERRCODE = '23514';
    END IF;
    NEW.recorded_at := clock_timestamp();
    RETURN NEW;
END;
$$;
CREATE TRIGGER pi_history_guard BEFORE INSERT ON pi_status_versions
    FOR EACH ROW EXECUTE FUNCTION pi_guard_history();

-- Sem argumentos de prazo, sem SQL dinâmico e sem DELETE concedido à conta web.
-- A função é administrativa; o comando registra a execução na auditoria na mesma transação.
CREATE FUNCTION pi_anonymize_expired() RETURNS bigint
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp AS $$
DECLARE
    removed bigint;
BEGIN
    PERFORM pg_advisory_xact_lock(hashtextextended('pi01',0));
    INSERT INTO public.pi_anonymous_totals(reference_month,age_band,territory,status,quantity)
    SELECT b.reference_month,r.age_band,r.territory,coalesce(v.new_status,'situacao_nao_confirmada'),count(*)
      FROM public.pi_referrals r JOIN public.pi_batches b ON b.id=r.batch_id
      LEFT JOIN LATERAL (SELECT new_status FROM public.pi_status_versions
        WHERE referral_id=r.id ORDER BY version DESC LIMIT 1) v ON true
      WHERE b.expires_on <= (now() AT TIME ZONE 'America/Sao_Paulo')::date
      GROUP BY 1,2,3,4
      ON CONFLICT(reference_month,age_band,territory,status) DO UPDATE
      SET quantity=public.pi_anonymous_totals.quantity+excluded.quantity;
    DELETE FROM public.pi_referrals r USING public.pi_batches b
      WHERE r.batch_id=b.id AND b.expires_on <= (now() AT TIME ZONE 'America/Sao_Paulo')::date;
    GET DIAGNOSTICS removed = ROW_COUNT;
    RETURN removed;
END;
$$;

REVOKE ALL ON FUNCTION pi_anonymize_expired() FROM PUBLIC;
REVOKE ALL ON pi_settings,pi_batches,pi_referrals,pi_match_suggestions,pi_status_versions,pi_anonymous_totals FROM PUBLIC;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname='astuti_aplicacao') THEN
        REVOKE ALL ON pi_settings,pi_batches,pi_referrals,pi_match_suggestions,pi_status_versions,pi_anonymous_totals FROM astuti_aplicacao;
        GRANT SELECT ON pi_settings TO astuti_aplicacao;
        GRANT SELECT,INSERT ON pi_batches,pi_referrals,pi_match_suggestions,pi_status_versions TO astuti_aplicacao;
        GRANT SELECT ON pi_anonymous_totals TO astuti_aplicacao;
        REVOKE ALL ON FUNCTION pi_anonymize_expired() FROM astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        $db = DB::connection('tenant');
        $db->statement('LOCK TABLE pi_settings,pi_batches,pi_referrals,pi_match_suggestions,pi_status_versions,pi_anonymous_totals IN ACCESS EXCLUSIVE MODE');
        foreach (['pi_settings', 'pi_batches', 'pi_referrals', 'pi_match_suggestions', 'pi_status_versions', 'pi_anonymous_totals'] as $table) {
            if ($db->table($table)->exists()) {
                throw new RuntimeException('Existem registros da primeira infância. Reversão recusada.');
            }
        }

        $db->unprepared(<<<'SQL'
DROP FUNCTION pi_anonymize_expired();
DROP TABLE pi_status_versions,pi_match_suggestions,pi_referrals,pi_batches,pi_settings,pi_anonymous_totals;
DROP FUNCTION pi_guard_history();
SQL);
    }
};
