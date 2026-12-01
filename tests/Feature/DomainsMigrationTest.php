<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The domains migration on a database that still has the old secondary_domain flags (an existing PRIMARY/SECONDARY_DOMAIN deployment). */
class DomainsMigrationTest extends TestCase
{
    // No wrapping transaction: SQLite ignores PRAGMA foreign_keys inside one (see up() below)
    use DatabaseMigrations;

    private function migration(string $name = '2026_12_02_000001_create_domains_table'): object
    {
        return require database_path("migrations/$name.php");
    }

    /** Back to before the domains migration: the health columns of the later migration go first, as a rollback does. */
    private function down(): void
    {
        $this->migration('2026_12_04_000002_add_cloudflare_to_domains_table')->down();
        $this->migration('2026_12_02_000002_add_domain_health_columns')->down();
        $this->migration()->down();
    }

    /**
     * Runs the migration the way PostgreSQL (production) experiences it. SQLite rebuilds a table to add a foreign key,
     * and with foreign keys enforced, dropping the old parent table cascades into its children: the rows would vanish
     * in the test only. So enforcement is off while it runs.
     */
    private function up(): void
    {
        Schema::disableForeignKeyConstraints();
        $this->migration()->up();
        Schema::enableForeignKeyConstraints();
        // The schema the test framework expects (and rolls back)
        $this->migration('2026_12_02_000002_add_domain_health_columns')->up();
        $this->migration('2026_12_04_000002_add_cloudflare_to_domains_table')->up();
    }

    /** Takes the schema back to before the migration, with one account, two folders and four uploads (two of each kind). */
    private function legacyData(): array
    {
        $this->down();
        $user = User::create(['name' => 'U', 'email' => 'u@example.com', 'password' => 'secret-password']);
        $rows = [];
        foreach ([false, true] as $secondary) {
            $folder = (string) Str::uuid();
            DB::table('upload_folders')->insert(['id' => $folder, 'user_id' => $user->id, 'name' => 'F', 'secondary_domain' => $secondary, 'created_at' => now(), 'updated_at' => now()]);
            $rows['folders'][(int) $secondary] = $folder;
            foreach ([1, 2] as $n) {
                $id = (string) Str::uuid();
                DB::table('uploads')->insert([
                    'id' => $id, 'uploaded_by' => $user->id, 'folder_id' => $folder, 'orig_filename' => 'a.png', 'filename' => 'f'.Str::random(8),
                    'extension' => 'png', 'mimetype' => 'image/png', 'size' => 1, 'secondary_domain' => $secondary,
                ]);
                $rows['uploads'][(int) $secondary][] = $id;
            }
        }

        return $rows;
    }

    public function test_the_old_primary_and_secondary_domains_become_verified_domains_that_the_rows_keep(): void
    {
        $rows = $this->legacyData();
        config(['app.url' => 'https://app.example.test', 'vulpload.legacy_domains' => ['primary' => 'Primary.example', 'secondary' => 'second.example']]);

        $this->up();

        $domains = DB::table('domains')->get()->keyBy('host');
        $this->assertSame(['primary.example', 'second.example'], $domains->keys()->sort()->values()->all());
        foreach ($domains as $domain) {
            $this->assertNotNull($domain->verified_at);
            $this->assertSame(40, strlen($domain->verification_token));
        }
        $this->assertNotSame($domains['primary.example']->verification_token, $domains['second.example']->verification_token);

        foreach ([0 => 'primary.example', 1 => 'second.example'] as $flag => $host) {
            $this->assertSame($domains[$host]->id, DB::table('upload_folders')->where('id', $rows['folders'][$flag])->value('domain_id'));
            foreach ($rows['uploads'][$flag] as $id) {
                $this->assertSame($domains[$host]->id, DB::table('uploads')->where('id', $id)->value('domain_id'));
            }
        }
        $this->assertFalse(Schema::hasColumn('uploads', 'secondary_domain'));
        $this->assertFalse(Schema::hasColumn('upload_folders', 'secondary_domain'));
    }

    public function test_a_primary_domain_that_is_the_app_host_stays_the_default_domain(): void
    {
        $rows = $this->legacyData();
        config(['app.url' => 'https://primary.example', 'vulpload.legacy_domains' => ['primary' => 'primary.example', 'secondary' => 'second.example']]);

        $this->up();

        $this->assertSame(['second.example'], DB::table('domains')->pluck('host')->all());
        $this->assertNull(DB::table('uploads')->where('id', $rows['uploads'][0][0])->value('domain_id'));
        $this->assertNotNull(DB::table('uploads')->where('id', $rows['uploads'][1][0])->value('domain_id'));
    }

    public function test_without_the_old_settings_nothing_is_created_and_everything_is_the_default_domain(): void
    {
        $rows = $this->legacyData();
        config(['app.url' => 'https://app.example.test', 'vulpload.legacy_domains' => ['primary' => null, 'secondary' => null]]);

        $this->up();

        $this->assertSame(0, DB::table('domains')->count());
        $this->assertSame(0, DB::table('uploads')->whereNotNull('domain_id')->count());
        $this->assertSame(4, DB::table('uploads')->count());
    }

    public function test_domains_are_only_created_when_a_row_needs_them(): void
    {
        $this->down();
        config(['vulpload.legacy_domains' => ['primary' => 'primary.example', 'secondary' => 'second.example']]);

        $this->up();

        $this->assertSame(0, DB::table('domains')->count());
    }

    public function test_rolling_back_restores_the_flag_for_rows_on_the_secondary_domain(): void
    {
        $rows = $this->legacyData();
        config(['app.url' => 'https://app.example.test', 'vulpload.legacy_domains' => ['primary' => 'primary.example', 'secondary' => 'second.example']]);
        $this->up();

        $this->down();

        $this->assertTrue((bool) DB::table('uploads')->where('id', $rows['uploads'][1][0])->value('secondary_domain'));
        $this->assertFalse((bool) DB::table('uploads')->where('id', $rows['uploads'][0][0])->value('secondary_domain'));
        $this->assertTrue((bool) DB::table('upload_folders')->where('id', $rows['folders'][1])->value('secondary_domain'));
        $this->up(); // leave the schema as the test framework expects it
    }
}
