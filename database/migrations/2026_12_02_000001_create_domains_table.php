<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domains', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('host')->unique();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->json('last_check')->nullable();
            $table->timestamps();
        });

        // null = the default domain, the host of APP_URL. A domain in use can't be deleted: it would change URLs.
        Schema::table('upload_folders', function (Blueprint $table) {
            $table->foreignUuid('domain_id')->nullable()->constrained('domains')->restrictOnDelete();
            $table->dropColumn('secondary_domain');
        });
        Schema::table('uploads', function (Blueprint $table) {
            $table->foreignUuid('domain_id')->nullable()->constrained('domains')->restrictOnDelete();
            $table->dropColumn('secondary_domain');
        });
    }

    public function down(): void
    {
        Schema::table('uploads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('domain_id');
            $table->boolean('secondary_domain')->default(false);
        });
        Schema::table('upload_folders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('domain_id');
            $table->boolean('secondary_domain')->default(false);
        });
        Schema::dropIfExists('domains');
    }
};
