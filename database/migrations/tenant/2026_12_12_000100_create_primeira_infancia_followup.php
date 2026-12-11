<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
ALTER TABLE pi_status_versions DROP CONSTRAINT pi_status_versions_new_status_check;
ALTER TABLE pi_status_versions ADD CONSTRAINT pi_status_versions_new_status_check
    CHECK (new_status IN ('situacao_nao_confirmada','matriculada','matriculada_privada','sem_matricula_identificada','solicitacao_ja_registrada','demanda_por_vaga'));

CREATE TABLE pi_events (
    id uuid PRIMARY KEY,
    referral_id uuid NOT NULL REFERENCES pi_referrals(id) ON DELETE CASCADE,
    sequence integer NOT NULL CHECK (sequence > 0),
    event_type varchar(16) NOT NULL CHECK (event_type IN ('entry','crossing','decision','contact','action','queue','feedback','print')),
    previous_event_id uuid,
    actor_id uuid NOT NULL,
    actor_name varchar(255) NOT NULL,
    sector varchar(10) NOT NULL CHECK (sector IN ('education','social')),
    detail varchar(255) NOT NULL,
    source_version integer CHECK (source_version > 0),
    recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE(referral_id,sequence),
    UNIQUE(id,referral_id),
    FOREIGN KEY(previous_event_id,referral_id) REFERENCES pi_events(id,referral_id) ON DELETE CASCADE
);
CREATE INDEX pi_events_kind_idx ON pi_events(referral_id,event_type,sequence DESC);

CREATE TABLE pi_contacts (
    id uuid PRIMARY KEY,
    referral_id uuid NOT NULL REFERENCES pi_referrals(id) ON DELETE CASCADE,
    version integer NOT NULL CHECK (version > 0),
    contacted_on date NOT NULL,
    method varchar(24) NOT NULL CHECK (method IN ('telefone','visita','whatsapp','presencial','carta')),
    result varchar(24) NOT NULL CHECK (result IN ('realizado','sem_sucesso','nao_localizada','recusou','interessada')),
    action varchar(24) NOT NULL CHECK (action IN ('orientacao','encaminhamento','solicitacao','nenhuma')),
    school_id uuid REFERENCES schools(id) ON DELETE RESTRICT,
    observation_encrypted text,
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE(referral_id,version),
    UNIQUE(id,referral_id)
);
CREATE TABLE pi_waitlist_links (
    referral_id uuid PRIMARY KEY REFERENCES pi_referrals(id) ON DELETE CASCADE,
    waitlist_request_id uuid NOT NULL UNIQUE REFERENCES waitlist_requests(id) ON DELETE RESTRICT,
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE TABLE pi_feedback_versions (
    id uuid PRIMARY KEY,
    referral_id uuid NOT NULL REFERENCES pi_referrals(id) ON DELETE CASCADE,
    version integer NOT NULL CHECK (version > 0),
    status_version integer NOT NULL,
    contact_id uuid,
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    snapshot_encrypted text NOT NULL,
    UNIQUE(referral_id,version),
    FOREIGN KEY(referral_id,status_version) REFERENCES pi_status_versions(referral_id,version) ON DELETE CASCADE,
    FOREIGN KEY(contact_id,referral_id) REFERENCES pi_contacts(id,referral_id) ON DELETE CASCADE
);
REVOKE ALL ON pi_contacts,pi_waitlist_links,pi_feedback_versions,pi_events FROM PUBLIC;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname='astuti_aplicacao') THEN
        REVOKE ALL ON pi_contacts,pi_waitlist_links,pi_feedback_versions,pi_events FROM astuti_aplicacao;
        GRANT SELECT,INSERT ON pi_contacts,pi_waitlist_links,pi_feedback_versions,pi_events TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        $db = DB::connection('tenant');
        $db->statement('LOCK TABLE pi_contacts,pi_waitlist_links,pi_feedback_versions,pi_events IN ACCESS EXCLUSIVE MODE');
        foreach (['pi_contacts', 'pi_waitlist_links', 'pi_feedback_versions', 'pi_events'] as $table) {
            if ($db->table($table)->exists()) {
                throw new RuntimeException('Existem acompanhamentos da primeira infância. Reversão recusada.');
            }
        }
        if ($db->table('pi_status_versions')->where('new_status', 'matriculada_privada')->exists()) {
            throw new RuntimeException('Existem decisões de matrícula privada. Reversão recusada.');
        }
        $db->statement('DROP TABLE pi_feedback_versions,pi_waitlist_links,pi_contacts,pi_events');
        $db->unprepared(<<<'SQL'
ALTER TABLE pi_status_versions DROP CONSTRAINT pi_status_versions_new_status_check;
ALTER TABLE pi_status_versions ADD CONSTRAINT pi_status_versions_new_status_check
    CHECK (new_status IN ('situacao_nao_confirmada','matriculada','sem_matricula_identificada','solicitacao_ja_registrada','demanda_por_vaga'));
SQL);
    }
};
