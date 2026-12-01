<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A domain used to be a name like `example.com` whose files lived on `i.example.com` and whose share pages and API on
 * `example.com` itself, so the apex had to point at this instance. Now a domain is ONE hostname that serves all three:
 * existing domains become their former files host (`i.example.com`: file URLs stay exactly as they were) and keep the old
 * name as an alias, so old API URLs, delete URLs and links on it are still answered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->json('aliases')->nullable();
        });

        foreach (DB::table('domains')->orderBy('host')->get() as $domain) {
            $serving = 'i.'.$domain->host;
            // Already in the new form (or the new name is taken): leave it
            if (str_starts_with($domain->host, 'i.') || DB::table('domains')->where('host', $serving)->exists()) {
                continue;
            }
            DB::table('domains')->where('id', $domain->id)->update(['host' => $serving, 'aliases' => json_encode([$domain->host])]);
        }
    }

    public function down(): void
    {
        foreach (DB::table('domains')->whereNotNull('aliases')->get() as $domain) {
            $original = json_decode($domain->aliases, true)[0] ?? null;
            if ($original !== null && 'i.'.$original === $domain->host) {
                DB::table('domains')->where('id', $domain->id)->update(['host' => $original]);
            }
        }

        Schema::table('domains', function (Blueprint $table) {
            $table->dropColumn('aliases');
        });
    }
};
