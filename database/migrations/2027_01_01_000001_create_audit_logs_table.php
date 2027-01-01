<?php

use App\Support\Migration as MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_log_purges', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->timestampTz('cutoff', 6);
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->timestampTz('occurred_at', 6);
            $table->timestampTz('recorded_at', 6);
            $table->uuid('user_id');
            $table->jsonb('roles');
            $table->string('action');
            $table->string('entity_type')->nullable();
            $table->uuid('entity_id')->nullable();
            $table->uuid('operation_id');
            $table->jsonb('details');

            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();

            $table->index(['occurred_at', 'id']);
            $table->index(['user_id', 'occurred_at']);
            $table->index(['entity_type', 'entity_id', 'occurred_at']);
            $table->index(['action', 'occurred_at']);
            $table->index('operation_id');
        });

        MigrationHelper::setUuidPrimaryKeyDefault('audit_log_purges');
        MigrationHelper::setUuidPrimaryKeyDefault('audit_logs');

        $this->createAppendOnlyGuards();
    }

    public function down(): void
    {
        $this->dropAppendOnlyGuards();

        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('audit_log_purges');
    }

    private function createAppendOnlyGuards(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION audit_logs_append_only() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'UPDATE' THEN
                        RAISE EXCEPTION 'audit_logs is append-only';
                    END IF;

                    IF TG_OP = 'TRUNCATE' THEN
                        RAISE EXCEPTION 'audit_logs is append-only';
                    END IF;

                    IF TG_OP = 'DELETE' THEN
                        IF NOT EXISTS (
                            SELECT 1 FROM audit_log_purges p WHERE OLD.occurred_at < p.cutoff
                        ) THEN
                            RAISE EXCEPTION 'audit_logs is append-only';
                        END IF;

                        RETURN OLD;
                    END IF;

                    RETURN NULL;
                END;
                $$ LANGUAGE plpgsql;
            SQL);

            DB::unprepared('CREATE TRIGGER audit_logs_no_update BEFORE UPDATE ON audit_logs FOR EACH ROW EXECUTE FUNCTION audit_logs_append_only()');
            DB::unprepared('CREATE TRIGGER audit_logs_no_delete BEFORE DELETE ON audit_logs FOR EACH ROW EXECUTE FUNCTION audit_logs_append_only()');
            DB::unprepared('CREATE TRIGGER audit_logs_no_truncate BEFORE TRUNCATE ON audit_logs FOR EACH STATEMENT EXECUTE FUNCTION audit_logs_append_only()');

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER audit_logs_no_update
            BEFORE UPDATE ON audit_logs
            BEGIN
                SELECT RAISE(ABORT, 'audit_logs is append-only');
            END;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER audit_logs_no_delete
            BEFORE DELETE ON audit_logs
            WHEN NOT EXISTS (
                SELECT 1 FROM audit_log_purges p WHERE OLD.occurred_at < p.cutoff
            )
            BEGIN
                SELECT RAISE(ABORT, 'audit_logs is append-only');
            END;
        SQL);
    }

    private function dropAppendOnlyGuards(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_no_update ON audit_logs');
            DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_no_delete ON audit_logs');
            DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_no_truncate ON audit_logs');
            DB::unprepared('DROP FUNCTION IF EXISTS audit_logs_append_only()');

            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_no_delete');
    }
};
