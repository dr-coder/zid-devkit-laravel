<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Monitoring: failures the package saw (API errors with status/endpoint, 429s, token refresh, webhook handlers, installs…).
// Shown on /zid/health and /zid/admin, pruned after zid.keep_errors_days.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zid_errors', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 32);                                    // api | rate_limit | refresh | webhook | install | purge | rotation
            $table->unsignedBigInteger('store_id')->nullable()->index();   // Zid store id
            $table->unsignedSmallInteger('status')->nullable();            // HTTP status when there is one
            $table->string('endpoint', 500)->nullable();                   // "GET /managers/store/orders", an event name…
            $table->text('message')->nullable();                           // credentials scrubbed
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zid_errors');
    }
};
