<?php

use App\Support\Migration as MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Time-limited invitations for a person at a pickup to pin their location.
 *
 * location_shares predicate: a controller issued one time-limited invitation
 * for a person at a pickup to pin their location. The raw token is never
 * stored; only its SHA-256 hash.
 *
 * location_share_pins predicate: this invitation received its one confirmed pin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('location_shares', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('created_by_user_id')
                ->constrained('users')
                ->restrictOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at')->index();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        MigrationHelper::setUuidPrimaryKeyDefault('location_shares');

        Schema::create('location_share_pins', function (Blueprint $table) {
            $table->uuid('location_share_id')->primary();
            $table->foreign('location_share_id')
                ->references('id')
                ->on('location_shares')
                ->cascadeOnDelete();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('location_share_pins');
        Schema::dropIfExists('location_shares');
    }
};
