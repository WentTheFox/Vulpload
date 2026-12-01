<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domains', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('host')->unique();
            // What /.well-known/vulpload-verification.txt answers with on the domain's names (see DomainVerifier)
            $table->string('verification_token', 64);
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->json('last_check')->nullable();
            // Who added the domain; they are the one told when it breaks. Null: every admin is.
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            // Consecutive failed scheduled probes (domains:reverify); reset by a passing one
            $table->unsignedSmallInteger('failed_checks')->default(0);
            // Set after enough consecutive failures, cleared by a passing check; uploads to the domain are refused meanwhile
            $table->timestamp('misconfigured_at')->nullable();
            // When the owner was told about the current outage (once per outage)
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();
        });

        // null = the default domain, the host of APP_URL. A domain in use can't be deleted: it would change URLs.
        Schema::table('upload_folders', function (Blueprint $table) {
            $table->foreignUuid('domain_id')->nullable()->constrained('domains')->restrictOnDelete();
        });
        Schema::table('uploads', function (Blueprint $table) {
            $table->foreignUuid('domain_id')->nullable()->constrained('domains')->restrictOnDelete();
        });

        // Before the flag goes away: what it meant (the old primary or secondary domain) becomes a domain of its own
        $this->carryOverLegacyDomains();

        Schema::table('upload_folders', function (Blueprint $table) {
            $table->dropColumn('secondary_domain');
        });
        Schema::table('uploads', function (Blueprint $table) {
            $table->dropColumn('secondary_domain');
        });
    }

    public function down(): void
    {
        Schema::table('uploads', function (Blueprint $table) {
            $table->boolean('secondary_domain')->default(false);
        });
        Schema::table('upload_folders', function (Blueprint $table) {
            $table->boolean('secondary_domain')->default(false);
        });

        // The flag only knew the old secondary domain: rows on that domain get it back, everything else is primary again
        $secondary = $this->legacyHost('secondary');
        if ($secondary !== '') {
            $id = DB::table('domains')->where('host', $secondary)->value('id');
            if ($id !== null) {
                foreach (['upload_folders', 'uploads'] as $table) {
                    DB::table($table)->where('domain_id', $id)->update(['secondary_domain' => true]);
                }
            }
        }

        Schema::table('uploads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('domain_id');
        });
        Schema::table('upload_folders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('domain_id');
        });
        Schema::dropIfExists('domains');
    }

    /**
     * Deployments that ran with PRIMARY_DOMAIN / SECONDARY_DOMAIN: rows flagged secondary move to the secondary domain,
     * the others to the primary one. Both become verified domains (they were serving before), unless one is the APP_URL
     * host, which is the default domain and stays null. A domain is only created when a row needs it, so a fresh install
     * with those variables set gets none.
     */
    private function carryOverLegacyDomains(): void
    {
        $appHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $ids = [];

        foreach (['upload_folders', 'uploads'] as $table) {
            foreach ([false => 'primary', true => 'secondary'] as $flag => $which) {
                $host = $this->legacyHost($which);
                if ($host === '' || $host === $appHost || ! DB::table($table)->where('secondary_domain', (bool) $flag)->exists()) {
                    continue;
                }
                $ids[$host] ??= DB::table('domains')->where('host', $host)->value('id') ?? $this->createVerified($host);
                DB::table($table)->where('secondary_domain', (bool) $flag)->update(['domain_id' => $ids[$host]]);
            }
        }
    }

    private function createVerified(string $host): string
    {
        $id = (string) Str::uuid();
        DB::table('domains')->insert([
            'id' => $id, 'host' => $host, 'verification_token' => Str::random(40),
            'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function legacyHost(string $which): string
    {
        return strtolower(trim((string) config("vulpload.legacy_domains.$which")));
    }
};
