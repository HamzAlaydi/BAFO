<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FEEDBACK_R1 §4, §9: Q&A threads are private (issuer + the asker's organisation) until the issuer
 * answers publicly. Existing rows stay public: everyone already saw them. `answered_at` is set on
 * the first issuer reply to a top-level question.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comments', function (Blueprint $table): void {
            $table->string('visibility', 10)->default('public'); // enum:CommentVisibility
            $table->timestampTz('answered_at')->nullable(); // second precision like the rest of `comments` (ARCHITECTURE §4.3)

            $table->index(['competition_id', 'visibility', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('comments', function (Blueprint $table): void {
            $table->dropIndex(['competition_id', 'visibility', 'created_at']);
            $table->dropColumn(['visibility', 'answered_at']);
        });
    }
};
