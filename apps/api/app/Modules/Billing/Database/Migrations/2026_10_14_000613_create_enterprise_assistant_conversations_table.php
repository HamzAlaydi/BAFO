<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «مساعد بافو» conversations (the enterprise request-a-quote assistant). The transcript and the
 * extracted fields live here, server-side: the browser sends only the conversation id and the
 * visitor's message. A confirmed conversation points at the one lead it created.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enterprise_assistant_conversations', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('locale', 2);
            $table->jsonb('messages')->default('[]'); // the transcript, append-only
            $table->jsonb('fields')->default('{}'); // validated lead fields so far
            $table->string('stage', 20)->default('collecting'); // enum:AssistantStage
            $table->unsignedSmallInteger('turns')->default(0); // visitor messages answered
            $table->string('ip_hash', 64); // HMAC-SHA256 of the visitor IP (resume check)
            $table->foreignId('lead_id')->nullable()->unique()->constrained('enterprise_leads')->nullOnDelete();
            $table->timestampsTz();

            $table->index('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enterprise_assistant_conversations');
    }
};
