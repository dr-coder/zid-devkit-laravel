<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zid_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('dedupe_key', 64)->unique();             // sha256 — Zid may deliver the same event more than once
            $table->string('source', 16);                           // store | app
            $table->string('event');
            $table->unsignedBigInteger('store_id')->nullable()->index();
            $table->json('payload');
            $table->string('status')->default('pending');           // pending | processed | failed | ignored
            $table->text('error')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zid_webhook_events');
    }
};
