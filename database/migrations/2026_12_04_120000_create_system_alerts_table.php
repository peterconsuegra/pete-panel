<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Critical events the admin must know about (failed SSL renewal, suspicious files,
 * attacks, panel login lockouts). Shown in the panel and emailed through the SMTP
 * server set in Notifications (App\Services\AdminNotifier).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('type', 40)->index();
            $table->string('severity', 10)->default('critical');
            // Same event = same fingerprint: repeats inside the cooldown are not new alerts.
            $table->string('fingerprint', 191)->index();
            $table->string('title');
            $table->text('body');
            $table->json('context')->nullable();
            $table->unsignedBigInteger('site_id')->nullable()->index();
            $table->timestamp('emailed_at')->nullable();
            $table->text('email_error')->nullable();
            $table->timestamp('resolved_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_alerts');
    }
};
