<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// PDPL: tokens are wiped when a store uninstalls (Zid has revoked them anyway), so the columns must accept NULL.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zid_stores', function (Blueprint $table) {
            $table->text('authorization_token')->nullable()->change();
            $table->text('manager_token')->nullable()->change();
            $table->text('refresh_token')->nullable()->change();
        });
    }

    public function down(): void
    {
        // keep nullable: making them NOT NULL again would fail for uninstalled stores
    }
};
