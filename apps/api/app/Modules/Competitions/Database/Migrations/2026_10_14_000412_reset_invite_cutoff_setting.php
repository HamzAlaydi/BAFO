<?php

declare(strict_types=1);

use App\Support\Settings\Settings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FEEDBACK_R1 §7.2, D-R1-05 (item 5): invitees may join until the effective close, so the setting
 * `competitions.invite_cutoff_minutes` becomes 0. The new code default alone is not enough: the
 * reference seeder only inserts missing rows, so a database seeded before round 1 keeps its stored
 * value (the old default 60 on the hosted demo), and every new competition and every extension
 * would still cut invitations 60 minutes before the close. Ops can raise it again in the panel.
 * Scheduled and live competitions published with the old stored value are realigned as well.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('app_settings')) {
            return;
        }

        $updated = DB::table('app_settings')
            ->where('key', 'competitions.invite_cutoff_minutes')
            ->update(['value' => '0', 'updated_at' => now()]);

        if ($updated > 0) {
            app(Settings::class)->flush();
        }

        DB::table('competitions')
            ->whereIn('status', ['scheduled', 'live'])
            ->whereNotNull('effective_close_at')
            ->whereColumn('invitation_cutoff_at', '<', 'effective_close_at')
            ->update(['invitation_cutoff_at' => DB::raw('effective_close_at')]);
    }

    public function down(): void
    {
        // Data only: the previous value is not restored.
    }
};
