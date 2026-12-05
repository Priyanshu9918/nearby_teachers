<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('notification_states', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('user_id')->unique();
            $t->dateTime('last_active_at')->nullable(); $t->dateTime('last_search_at')->nullable();
            $t->unsignedInteger('subject_id')->nullable();
            $t->decimal('latitude', 10, 7)->nullable(); $t->decimal('longitude', 10, 7)->nullable();
            $t->decimal('radius_km', 6, 2)->nullable(); $t->unsignedInteger('result_count')->default(0);
            $t->boolean('marketing_email')->default(false); $t->timestamps();
        });
        Schema::create('notification_dispatches', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->string('template_id', 16);
            $t->string('dedupe_key', 190)->unique(); $t->unsignedBigInteger('campaign_id')->nullable();
            $t->dateTime('created_at'); $t->index(['user_id', 'template_id', 'created_at']);
        });
        Schema::table('conversations', function (Blueprint $t): void {
            $t->unsignedInteger('subject_id')->nullable(); $t->string('enquiry_area', 160)->nullable();
        });
    }
    public function down(): void
    {
        Schema::table('conversations', fn (Blueprint $t) => $t->dropColumn(['subject_id', 'enquiry_area']));
        Schema::dropIfExists('notification_dispatches'); Schema::dropIfExists('notification_states');
    }
};
