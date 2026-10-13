<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FEEDBACK_R1 §4, §10: the issuer's own free tags for its supplier book. A name is unique per
 * organisation regardless of case.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_tags', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('organization_id')->index()->constrained('organizations')->cascadeOnDelete();
            $table->string('name', 60);
            $table->timestampsTz();
        });

        DB::statement('CREATE UNIQUE INDEX vendor_tags_organization_id_lower_name_unique ON vendor_tags (organization_id, lower(name))');
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_tags');
    }
};
