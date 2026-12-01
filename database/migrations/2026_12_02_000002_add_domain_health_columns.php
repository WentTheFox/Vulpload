<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Separate from the migration that creates `domains`: that one has already run on live databases, and editing a
// migration that has run changes nothing there.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            // Who added the domain; they are the one told when it breaks. Null: every admin is.
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            // Consecutive failed scheduled probes (domains:reverify); reset by a passing one
            $table->unsignedSmallInteger('failed_checks')->default(0);
            // Set after enough consecutive failures, cleared by a passing check; uploads to the domain are refused meanwhile
            $table->timestamp('misconfigured_at')->nullable();
            // When the owner was told about the current outage (once per outage)
            $table->timestamp('notified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['failed_checks', 'misconfigured_at', 'notified_at']);
        });
    }
};
