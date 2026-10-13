<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FEEDBACK_R1 §4:
 *
 * - `issuer_live_visibility` (enum IssuerLiveVisibility, default `blind_until_close`): every
 *   existing row takes the default, the client wants it on the running demo (§5.2, item 9);
 * - `qa_closes_at`: the issuer's Q&A closing date, null = follow the effective close (§9);
 * - data: the invitation cutoff of scheduled and live competitions becomes their effective close
 *   (§7.2, item 5), and drafts below the new minimum of 2 participants move to 2 (§13.5, item 15).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competitions', function (Blueprint $table): void {
            $table->string('issuer_live_visibility', 20)->default('blind_until_close'); // enum:IssuerLiveVisibility
            $table->timestampTz('qa_closes_at', 6)->nullable();
        });

        DB::table('competitions')
            ->whereIn('status', ['scheduled', 'live'])
            ->whereNotNull('effective_close_at')
            ->update(['invitation_cutoff_at' => DB::raw('effective_close_at')]);

        DB::table('competitions')
            ->where('status', 'draft')
            ->where('min_participants', '<', 2)
            ->update(['min_participants' => 2]);
    }

    public function down(): void
    {
        Schema::table('competitions', function (Blueprint $table): void {
            $table->dropColumn(['issuer_live_visibility', 'qa_closes_at']);
        });
    }
};
