<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Zero-downtime webhook credential rotation (zid:rotate-webhooks): the previous password stays valid until *_until.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zid_stores', function (Blueprint $table) {
            $table->text('webhook_password_previous')->nullable();          // encrypted cast
            $table->timestamp('webhook_password_previous_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('zid_stores', function (Blueprint $table) {
            $table->dropColumn(['webhook_password_previous', 'webhook_password_previous_until']);
        });
    }
};
