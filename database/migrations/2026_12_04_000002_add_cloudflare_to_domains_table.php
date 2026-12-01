<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Separate from the migrations that created `domains` (those have run on live databases)
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            // Cloudflare zone the domain's file host (i.<host>) is in, and a token allowed to purge its cache.
            // Optional: without both, deleting an image purges nothing.
            $table->string('cloudflare_zone_id', 32)->nullable();
            $table->text('cloudflare_api_token')->nullable(); // encrypted
            $table->timestamp('cloudflare_last_purged_at')->nullable();
            $table->text('cloudflare_last_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropColumn(['cloudflare_zone_id', 'cloudflare_api_token', 'cloudflare_last_purged_at', 'cloudflare_last_error']);
        });
    }
};
