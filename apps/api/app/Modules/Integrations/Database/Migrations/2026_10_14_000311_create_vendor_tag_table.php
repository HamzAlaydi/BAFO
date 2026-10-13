<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FEEDBACK_R1 §4, §10: the vendor ↔ tag pivot.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_tag', function (Blueprint $table): void {
            $table->foreignId('vendor_id')->constrained('vendors')->cascadeOnDelete();
            $table->foreignId('vendor_tag_id')->index()->constrained('vendor_tags')->cascadeOnDelete();
            $table->timestampTz('created_at')->nullable();

            $table->primary(['vendor_id', 'vendor_tag_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_tag');
    }
};
