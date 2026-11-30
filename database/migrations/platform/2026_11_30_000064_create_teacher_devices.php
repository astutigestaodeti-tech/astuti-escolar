<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('platform')->create('teacher_devices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('municipality_id')->constrained('municipalities')->restrictOnDelete();
            $table->string('name', 80);
            $table->string('key_hash', 64);
            $table->timestampTz('created_at');
            $table->timestampTz('last_synced_at')->nullable();
            $table->timestampTz('offline_valid_until');
            $table->timestampTz('revoked_at')->nullable();
            $table->uuid('revoked_by')->nullable();
            $table->string('revoke_reason', 40)->nullable();
            $table->index(['user_id', 'municipality_id']);
        });

        // A desativação e a revogação são atômicas, inclusive se a conta
        // for desativada por SQL administrativo em vez de Eloquent.
        DB::connection('platform')->unprepared(<<<'SQL'
            CREATE FUNCTION revoke_disabled_teacher_devices() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                WITH revoked AS (
                    UPDATE teacher_devices SET revoked_at = CURRENT_TIMESTAMP,
                        revoke_reason = 'user_disabled', revoked_by = NULL
                    WHERE user_id = NEW.id AND revoked_at IS NULL
                    RETURNING id, municipality_id, user_id, revoked_at
                )
                INSERT INTO platform_audit_logs (id, occurred_at, role, action, auditable_type, auditable_id, "after", request_id)
                SELECT gen_random_uuid(), CURRENT_TIMESTAMP, 'system', 'teacher_device.revoked',
                    'teacher_device', id::text,
                    json_build_object('id', id, 'municipality_id', municipality_id, 'user_id', user_id,
                        'revoked_at', revoked_at, 'revoke_reason', 'user_disabled'), gen_random_uuid()
                FROM revoked;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER users_revoke_teacher_devices
                AFTER UPDATE OF status ON users FOR EACH ROW
                WHEN (OLD.status IS DISTINCT FROM NEW.status AND NEW.status <> 'active')
                EXECUTE FUNCTION revoke_disabled_teacher_devices();
            SQL);
    }

    public function down(): void
    {
        DB::connection('platform')->unprepared('DROP TRIGGER IF EXISTS users_revoke_teacher_devices ON users; DROP FUNCTION IF EXISTS revoke_disabled_teacher_devices()');
        Schema::connection('platform')->dropIfExists('teacher_devices');
    }
};
