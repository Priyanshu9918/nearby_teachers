<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_auth_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('auth_version');
            $table->char('token_hash', 64)->unique('user_auth_sessions_token_hash_unique');
            $table->unsignedBigInteger('expires_at');
            $table->dateTime('created_at', 6)->useCurrent();
            $table->index(['user_id', 'auth_version', 'expires_at'], 'user_auth_sessions_active_lookup');
            $table->index(['expires_at', 'id'], 'user_auth_sessions_expiry_cleanup');
            $table->foreign('user_id', 'user_auth_sessions_user_fk')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_auth_sessions');
    }
};
