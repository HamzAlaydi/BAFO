<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where an enterprise lead came from: the request-a-quote form or «مساعد بافو», the AI assistant on
 * /enterprise (enum:LeadSource). Existing leads are form leads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enterprise_leads', function (Blueprint $table): void {
            $table->string('source', 20)->default('form'); // enum:LeadSource
        });
    }

    public function down(): void
    {
        Schema::table('enterprise_leads', function (Blueprint $table): void {
            $table->dropColumn('source');
        });
    }
};
