<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FEEDBACK_R1 §4, §5.2: whether an offer improved the leading amount when it was accepted (the
 * issuer's "best improved" signal while blind). Set at insert and never updated (the ledger is
 * append-only); it is not part of the ledger hash. Existing rows stay false (no backfill).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offers', function (Blueprint $table): void {
            $table->boolean('improved_best')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('offers', function (Blueprint $table): void {
            $table->dropColumn('improved_best');
        });
    }
};
