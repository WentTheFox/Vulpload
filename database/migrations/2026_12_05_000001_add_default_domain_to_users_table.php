<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The domain an account's uploads go to when the request names none (it came in on the APP_URL host without a `domain`). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Removing the domain just clears the preference
            $table->foreignUuid('default_domain_id')->nullable()->constrained('domains')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_domain_id');
        });
    }
};
