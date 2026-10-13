<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FEEDBACK_R1 §11.2: request-a-quote leads of the enterprise plan (`POST /enterprise-leads`).
 * Only `email` is required; the ops panel works them through `status`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enterprise_leads', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('company_name', 200)->nullable();
            $table->string('contact_name', 150)->nullable();
            $table->string('email', 255);
            $table->string('phone', 20)->nullable(); // E.164 KSA
            $table->integer('procurement_staff_count')->nullable();
            $table->integer('users_count')->nullable();
            $table->bigInteger('procurement_value_minor')->nullable(); // halalas
            $table->string('procurement_value_period', 10)->nullable(); // annual, monthly
            $table->string('erp_system', 30)->nullable(); // enum:ErpSystem
            $table->string('erp_other', 100)->nullable();
            $table->integer('active_suppliers_count')->nullable();
            $table->integer('approved_suppliers_count')->nullable();
            $table->bigInteger('budget_minor')->nullable(); // budget allocated for the new system
            $table->string('timeline', 30)->nullable(); // enum:LeadTimeline
            $table->text('message')->nullable();
            $table->string('locale', 2);
            $table->string('status', 20)->default('new'); // enum:LeadStatus
            $table->text('admin_notes')->nullable();
            // ref → admins (unconstrained: Admin is a later module)
            $table->unsignedBigInteger('handled_by_admin_id')->nullable()->index();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestampsTz(); // second precision: not a precise table (ARCHITECTURE §4.3)

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enterprise_leads');
    }
};
