<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `device_tokens.personal_access_token_id`: the Sanctum token (app session) that registered the
 * device. Revoking a token removes its devices with it (ON DELETE CASCADE): sign-out, a password
 * reset or change (every other session), account deletion. A phone whose session was revoked
 * then gets no more push for that user.
 *
 * Nullable (expand only): rows registered before this column, or by a request without a Sanctum
 * token, keep the earlier lifecycle (sign-out, invalid token, stale prune) until the app
 * registers again, which links them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->foreignId('personal_access_token_id')->nullable()->after('user_id')
                ->constrained('personal_access_tokens')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('personal_access_token_id');
        });
    }
};
