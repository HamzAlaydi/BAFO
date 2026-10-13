<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * FEEDBACK_R1 §4, D-R1-13: organisations may cover their invitees' participation fees by default
 * (sponsorship is core). Ops can still switch it off per organisation. `auction_enabled` stays a
 * per-organisation guardrail and is not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE organizations ALTER COLUMN sponsorship_enabled SET DEFAULT true');
        DB::table('organizations')->where('sponsorship_enabled', false)->update(['sponsorship_enabled' => true]);
    }

    public function down(): void
    {
        // The default only: the backfilled rows keep their value.
        DB::statement('ALTER TABLE organizations ALTER COLUMN sponsorship_enabled SET DEFAULT false');
    }
};
