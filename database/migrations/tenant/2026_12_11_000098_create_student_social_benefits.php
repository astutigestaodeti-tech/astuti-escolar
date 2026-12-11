<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
CREATE TABLE student_social_benefits (
    student_id uuid PRIMARY KEY REFERENCES students(id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,

    nis text,

    beneficiary boolean,

    revision integer NOT NULL DEFAULT 1
        CHECK (revision > 0),

    updated_by uuid NOT NULL,

    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),

    CHECK (nis IS NULL OR char_length(nis) > 11)
);

COMMENT ON TABLE student_social_benefits IS
    'Cadastro social opcional e restrito. Não integra a matrícula nem confirma benefício federal.';

COMMENT ON COLUMN student_social_benefits.nis IS
    'NIS criptografado pela aplicação. Nunca armazenar o identificador em texto claro.';

COMMENT ON COLUMN student_social_benefits.beneficiary IS
    'Última informação registrada: true, false ou null quando não informado.';

COMMENT ON COLUMN student_social_benefits.updated_by IS
    'Identificador do usuário responsável pela última alteração.';

CREATE TABLE social_benefit_operator_assignments (
    membership_id uuid PRIMARY KEY,

    designated_by uuid NOT NULL,

    designated_at timestamptz NOT NULL DEFAULT clock_timestamp(),

    revoked_at timestamptz,

    CHECK (
        revoked_at IS NULL
        OR revoked_at >= designated_at
    )
);

COMMENT ON TABLE social_benefit_operator_assignments IS
    'Designações administrativas de gestores municipais autorizados a operar o cadastro social.';

COMMENT ON COLUMN social_benefit_operator_assignments.membership_id IS
    'Vínculo municipal ativo existente na base platform. Conferido pela aplicação a cada acesso.';

CREATE TRIGGER student_merge_reference_guard
    BEFORE INSERT OR UPDATE ON student_social_benefits
    FOR EACH ROW
    EXECUTE FUNCTION guard_student_merge_reference();

REVOKE ALL ON student_social_benefits,
    social_benefit_operator_assignments FROM PUBLIC;

DO $$
BEGIN
    IF EXISTS (
        SELECT 1
        FROM pg_roles
        WHERE rolname = 'astuti_aplicacao'
    ) THEN
        REVOKE ALL ON student_social_benefits,
            social_benefit_operator_assignments
            FROM astuti_aplicacao;

        GRANT SELECT, INSERT (
            student_id,
            nis,
            beneficiary,
            revision,
            updated_by,
            updated_at
        ), UPDATE (
            nis,
            beneficiary,
            revision,
            updated_by,
            updated_at
        ) ON student_social_benefits TO astuti_aplicacao;

        GRANT SELECT ON social_benefit_operator_assignments
            TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        $db = DB::connection('tenant');

        $db->statement(
            'LOCK TABLE student_social_benefits, social_benefit_operator_assignments IN ACCESS EXCLUSIVE MODE'
        );

        if ($db->table('student_social_benefits')->exists()
            || $db->table('social_benefit_operator_assignments')->exists()) {
            throw new RuntimeException(
                'Existem registros sociais ou designações. Reversão recusada.'
            );
        }

        $db->unprepared(<<<'SQL'
DROP TABLE student_social_benefits;
DROP TABLE social_benefit_operator_assignments;
SQL);
    }
};
