<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zid_stores', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->unique();      // Zid numeric store id (from GET /managers/account/store)
            $table->uuid('store_uuid')->nullable()->index();
            $table->string('name')->nullable();
            $table->string('url')->nullable();
            $table->string('email')->nullable();
            $table->string('language', 5)->default('ar');

            // Token mapping (do NOT "simplify"):
            //   token response "authorization" -> authorization_token -> header  Authorization: Bearer <value>
            //   token response "access_token"  -> manager_token       -> header  X-Manager-Token: <value>
            $table->text('authorization_token');                    // encrypted cast
            $table->text('manager_token');                          // encrypted cast
            $table->text('refresh_token');                          // encrypted cast
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('refreshed_at')->nullable();          // when the current refresh_token was issued

            $table->uuid('embedded_token')->nullable()->unique();   // UUID v4 lookup key for the dashboard iframe

            // Per-store Basic Auth credentials we give Zid when registering store webhooks.
            $table->string('webhook_username')->nullable();
            $table->text('webhook_password')->nullable();           // encrypted cast

            $table->string('status')->default('active');            // active | uninstalled | reauthorize
            $table->string('plan_name')->nullable();
            $table->string('subscription_status')->nullable();      // active | warning | suspended | expired | refunded
            $table->timestamp('subscription_ends_at')->nullable();

            $table->timestamp('installed_at')->nullable();
            $table->timestamp('uninstalled_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zid_stores');
    }
};
