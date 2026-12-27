<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `device_tokens.sns_endpoint_arn`: the Amazon SNS platform endpoint of the token, created by the
 * `sns` push driver (null with the `log` driver, or until the endpoint exists). Nullable, so code
 * that predates it keeps working (expand only).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->string('sns_endpoint_arn', 255)->nullable()->after('locale');
        });
    }

    public function down(): void
    {
        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->dropColumn('sns_endpoint_arn');
        });
    }
};
