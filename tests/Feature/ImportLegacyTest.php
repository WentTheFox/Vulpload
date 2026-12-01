<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\Upload;
use App\Models\UploadFolder;
use App\Models\User;
use App\Support\BlindIndex;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ImportLegacyTest extends TestCase
{
    use RefreshDatabase;

    private string $oldKey;

    private string $sourceFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sourceFile = sys_get_temp_dir().'/vulpload-source-'.bin2hex(random_bytes(4)).'.sqlite';
        touch($this->sourceFile);
        config(['database.connections.import' => ['driver' => 'sqlite', 'database' => $this->sourceFile, 'prefix' => '', 'foreign_key_constraints' => false]]);
        DB::purge('import');

        $schema = Schema::connection('import');
        $schema->create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email');
            $t->string('password');
            $t->string('role')->default('user');
            $t->string('lang')->default('en');
            $t->text('two_factor_secret')->nullable();
            $t->timestamp('two_factor_confirmed_at')->nullable();
        });
        $schema->create('upload_folders', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('parent_id')->nullable();
            $t->string('name');
            $t->boolean('disable_thumbnails')->default(false);
            $t->boolean('disable_conversion')->default(false);
            $t->boolean('secondary_domain')->default(false);
            $t->text('share_token')->nullable();
            $t->string('share_token_index')->nullable();
            $t->date('share_expires_at')->nullable();
            $t->string('share_lang')->default('hu');
        });
        $schema->create('image_upload_keys', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('folder_id')->nullable();
            $t->string('upload_key');
        });
        $schema->create('uploads', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('uploaded_by');
            $t->uuid('folder_id')->nullable();
            $t->text('orig_filename');
            $t->string('filename');
            $t->string('delete_key')->nullable();
            $t->string('extension');
            $t->string('mimetype');
            $t->integer('size');
            $t->integer('additional_size')->default(0);
            $t->timestamp('uploaded_at')->nullable();
            $t->integer('width')->nullable();
            $t->integer('height')->nullable();
            $t->boolean('secondary_domain')->default(false);
        });

        $this->oldKey = 'base64:'.base64_encode(random_bytes(32));
    }

    protected function tearDown(): void
    {
        DB::purge('import');
        @unlink($this->sourceFile);
        parent::tearDown();
    }

    private function seedSource(): void
    {
        $old = new Encrypter(base64_decode(substr($this->oldKey, 7)), config('app.cipher'));
        $source = DB::connection('import');
        $source->table('users')->insert(
            ['id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'name' => 'Old', 'email' => 'old@example.com', 'password' => '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234', 'role' => 'developer', 'lang' => 'hu', 'two_factor_secret' => $old->encryptString('SECRET234567'), 'two_factor_confirmed_at' => '2026-01-01 00:00:00'],
        );
        $source->table('users')->insert(
            ['id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'name' => 'Idle', 'email' => 'idle@example.com', 'password' => 'x', 'role' => 'user', 'lang' => 'en'],
        );
        $folders = [
            // The child comes first on purpose: parents must still be imported before it
            ['id' => 'cccccccc-cccc-4ccc-8ccc-cccccccccc02', 'user_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'parent_id' => 'cccccccc-cccc-4ccc-8ccc-cccccccccc01', 'name' => 'Child', 'share_lang' => 'hu'],
            ['id' => 'cccccccc-cccc-4ccc-8ccc-cccccccccc01', 'user_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'parent_id' => null, 'name' => 'Parent', 'secondary_domain' => true, 'share_token' => $old->encryptString(str_repeat('t', 48)), 'share_expires_at' => '2099-01-01', 'share_lang' => 'en'],
        ];
        foreach ($folders as $folder) {
            $source->table('upload_folders')->insert($folder);
        }
        $source->table('image_upload_keys')->insert([
            ['id' => 'dddddddd-dddd-4ddd-8ddd-dddddddddd01', 'user_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'folder_id' => null, 'upload_key' => 'root-key'],
            ['id' => 'dddddddd-dddd-4ddd-8ddd-dddddddddd02', 'user_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'folder_id' => 'cccccccc-cccc-4ccc-8ccc-cccccccccc01', 'upload_key' => 'folder-key'],
        ]);
        $source->table('uploads')->insert([
            ['id' => 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', 'uploaded_by' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'folder_id' => 'cccccccc-cccc-4ccc-8ccc-cccccccccc01', 'orig_filename' => 'cat.png', 'filename' => 'AbCdEfGhIj', 'delete_key' => 'del-1', 'extension' => 'png', 'mimetype' => 'image/png', 'size' => 1500, 'additional_size' => 500, 'uploaded_at' => '2025-05-05 10:00:00', 'width' => 10, 'height' => 20, 'secondary_domain' => true],
        ]);
    }

    public function test_it_keeps_ids_urls_and_keys_and_reencrypts_secrets(): void
    {
        $this->seedSource();

        $this->artisan('vulpload:import', ['--old-app-key' => $this->oldKey, '--secondary-domain' => 'files.example.org'])->assertSuccessful();

        $user = User::findOrFail('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
        $this->assertTrue($user->is_admin);
        $this->assertSame('hu', $user->lang);
        $this->assertSame('SECRET234567', $user->two_factor_secret);
        $this->assertTrue($user->hasTwoFactorEnabled());
        $this->assertNull(User::find('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'), 'accounts without uploads are left behind');

        // The share link keeps working with this deployment's key
        $token = str_repeat('t', 48);
        $folder = UploadFolder::findByShareToken($token);
        $this->assertSame('cccccccc-cccc-4ccc-8ccc-cccccccccc01', $folder?->id);
        $this->assertSame($token, $folder->share_token);
        $this->assertSame(BlindIndex::make($token), $folder->share_token_index);
        $this->assertSame('cccccccc-cccc-4ccc-8ccc-cccccccccc01', UploadFolder::findOrFail('cccccccc-cccc-4ccc-8ccc-cccccccccc02')->parent_id);

        // Upload keys, ids, file names and delete keys are unchanged
        $this->assertDatabaseHas('image_upload_keys', ['upload_key' => 'root-key', 'folder_id' => null]);
        $this->assertDatabaseHas('image_upload_keys', ['upload_key' => 'folder-key']);
        $upload = Upload::findOrFail('eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee');
        $this->assertSame(['AbCdEfGhIj.png', 'AbCdEfGhIj.jpg', 'AbCdEfGhIjp.png'], array_values($upload->getFilenames()));
        $this->assertSame('del-1', $upload->delete_key);
        $this->assertSame(1500, $upload->size);
        // The source's files lived on i.<host>: that is the domain here, and its old name stays an alias
        $domain = Domain::where('host', 'i.files.example.org')->firstOrFail();
        $this->assertSame(['files.example.org'], $domain->aliasList());
        $this->assertTrue($domain->isVerified());
        $this->assertSame($domain->id, $upload->domain_id);
        $this->assertSame($domain->id, UploadFolder::findOrFail('cccccccc-cccc-4ccc-8ccc-cccccccccc01')->domain_id);
        $this->assertNull(UploadFolder::findOrFail('cccccccc-cccc-4ccc-8ccc-cccccccccc02')->domain_id);
        $this->assertSame('https://i.files.example.org', $upload->host);

        // And the old links resolve
        $this->get("https://i.files.example.org/s/$token")->assertOk()->assertSee('Parent');
        $this->deleteJson('/api/upload/del-1')->assertOk();
    }

    public function test_a_dry_run_changes_nothing_and_a_rerun_creates_no_duplicates(): void
    {
        $this->seedSource();

        $secondary = ['--old-app-key' => $this->oldKey, '--secondary-domain' => 'files.example.org'];
        $this->artisan('vulpload:import', $secondary + ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, User::count());
        $this->assertSame(0, Domain::count());
        $this->assertSame(0, Upload::count());

        $this->artisan('vulpload:import', $secondary)->assertSuccessful();
        $this->artisan('vulpload:import', $secondary)->assertSuccessful();
        $this->assertSame(1, Domain::count());
        $this->assertSame(1, User::count());
        $this->assertSame(2, UploadFolder::count());
        $this->assertSame(1, Upload::count());
        $this->assertDatabaseCount('image_upload_keys', 2);
    }

    public function test_secondary_domain_rows_need_the_domain_to_map_them_to(): void
    {
        $this->seedSource();

        $this->artisan('vulpload:import', ['--old-app-key' => $this->oldKey])->assertFailed();
        $this->assertSame(0, Upload::count());
    }

    public function test_the_old_app_key_is_required(): void
    {
        $this->artisan('vulpload:import')->assertFailed();
    }
}
