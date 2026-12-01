<?php

namespace Tests\Feature;

use App\Models\ImageUploadKey;
use App\Models\Upload;
use App\Models\UploadFolder;
use App\Models\User;
use App\Services\UploadStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** A stored file is answered only on the domain it belongs to; files nothing owns stay available everywhere. */
class UploadFileServingTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        $this->uploadDomain();

        return User::create(['name' => 'owner', 'email' => 'owner@example.com', 'password' => 'secret-password']);
    }

    /** Uploads through the API on the given host and returns the file name of the full-size URL. */
    private function upload(User $user, string $host, ?string $domain = null): array
    {
        $key = $user->rootImageUploadKey()->firstOrFail()->upload_key;
        $json = $this->postJson("https://$host/api/upload", array_filter(['upload_key' => $key, 'domain' => $domain, 'file' => UploadedFile::fake()->image('a.png', 10, 10)]))->assertOk()->json();

        return [$json, basename($json['full']), basename($json['preview'])];
    }

    public function test_a_file_is_answered_on_its_own_domain_only(): void
    {
        $user = $this->user();
        $this->customDomain();
        [$json, $name, $preview] = $this->upload($user, 'files.example');

        foreach ([$name, $preview, basename((string) $json['full_jpg'])] as $file) {
            $this->get("https://files.example/$file")->assertOk()
                ->assertHeader('X-Accel-Redirect', "/_uploads/$file")
                ->assertHeader('Content-Type', str_ends_with($file, 'p.png') || str_ends_with($file, '.png') ? 'image/png' : 'image/jpeg')
                ->assertCookieMissing(config('session.cookie'));
            $this->get("https://example.org/$file")->assertNotFound();
            $this->get("https://example.test/$file")->assertNotFound();
        }
        $this->get('https://files.example/nothere.png')->assertNotFound();
    }

    public function test_an_alias_of_the_domain_serves_its_files_too(): void
    {
        $user = $this->user();
        $this->uploadDomain()->update(['aliases' => ['old.example']]);
        [, $name] = $this->upload($user, 'files.example');

        $this->get("https://old.example/$name")->assertOk();
    }

    public function test_files_nothing_owns_are_served_on_every_host(): void
    {
        $this->user();
        $this->customDomain();
        $storage = app(UploadStorage::class);
        $storage->ensureDirectory();
        file_put_contents($storage->path('stray.txt'), 'hi');

        foreach (['files.example', 'example.org', 'example.test'] as $host) {
            $this->get("https://$host/stray.txt")->assertOk()->assertHeader('X-Accel-Redirect', '/_uploads/stray.txt');
        }
    }

    public function test_a_folders_domain_decides_for_the_files_in_it(): void
    {
        $user = $this->user();
        $other = $this->customDomain();
        $folder = UploadFolder::create(['user_id' => $user->id, 'name' => 'F', 'domain_id' => $other->id]);
        $folderKey = ImageUploadKey::create(['user_id' => $user->id, 'folder_id' => $folder->id, 'upload_key' => 'fk-'.bin2hex(random_bytes(8))])->upload_key;
        $json = $this->postJson("https://files.example/api/upload/$folderKey", ['file' => UploadedFile::fake()->image('a.png', 10, 10)])->assertOk()->json();
        $name = basename($json['full']);

        $this->assertStringStartsWith('https://example.org/', $json['full']);
        $this->get("https://example.org/$name")->assertOk();
        $this->get("https://files.example/$name")->assertNotFound();

        // Changing the folder's domain moves what is in it
        $folder->update(['domain_id' => $this->uploadDomain()->id]);
        $this->get("https://files.example/$name")->assertOk();
        $this->get("https://example.org/$name")->assertNotFound();
    }

    public function test_a_shared_folder_and_its_files_answer_on_its_own_domain_only(): void
    {
        $user = $this->user();
        $this->customDomain();
        $folder = UploadFolder::create(['user_id' => $user->id, 'name' => 'Trip', 'domain_id' => $this->uploadDomain()->id]);
        $folder->share_token = UploadFolder::makeShareToken();
        $folder->save();
        $upload = Upload::create(['uploaded_by' => $user->id, 'folder_id' => $folder->id, 'orig_filename' => 'a.png', 'filename' => 'abcdefghij', 'extension' => 'png', 'mimetype' => 'image/png', 'size' => 1, 'additional_size' => 0, 'uploaded_at' => now(), 'domain_id' => $folder->domain_id]);

        $this->get("https://files.example/s/{$folder->share_token}")->assertOk();
        $this->get("https://example.org/s/{$folder->share_token}")->assertNotFound();
        $this->get("https://example.org/s/{$folder->share_token}/{$upload->id}/view")->assertNotFound();
    }

    public function test_files_without_a_domain_use_the_accounts_default(): void
    {
        $user = $this->user();
        $default = $this->customDomain();
        $user->update(['default_domain_id' => $default->id]);
        $upload = Upload::create(['uploaded_by' => $user->id, 'orig_filename' => 'a.png', 'filename' => 'abcdefghij', 'extension' => 'png', 'mimetype' => 'image/png', 'size' => 1, 'additional_size' => 0, 'uploaded_at' => now()]);
        $storage = app(UploadStorage::class);
        $storage->ensureDirectory();
        file_put_contents($storage->path('abcdefghij.png'), 'x');

        $this->assertSame('https://example.org', $upload->host);
        $this->get('https://example.org/abcdefghij.png')->assertOk();
        $this->get('https://files.example/abcdefghij.png')->assertNotFound();
    }

    public function test_files_can_be_moved_to_another_domain_unless_their_folder_decides(): void
    {
        $user = $this->user();
        $other = $this->customDomain();
        [$json, $name] = $this->upload($user, 'files.example');
        $upload = Upload::findOrFail($json['id']);

        $locked = UploadFolder::create(['user_id' => $user->id, 'name' => 'F', 'domain_id' => $this->uploadDomain()->id]);
        $inFolder = Upload::create(['uploaded_by' => $user->id, 'folder_id' => $locked->id, 'orig_filename' => 'b.png', 'filename' => 'klmnopqrst', 'extension' => 'png', 'mimetype' => 'image/png', 'size' => 1, 'additional_size' => 0, 'uploaded_at' => now(), 'domain_id' => $locked->domain_id]);

        $url = 'https://example.test/uploads/move';
        $this->actingAs($user)->postJson($url, ['ids' => [$upload->id], 'domain_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'])->assertStatus(422);
        $this->actingAs($user)->postJson($url, ['ids' => [$inFolder->id], 'domain_id' => $other->id])->assertStatus(422);

        $this->actingAs($user)->postJson($url, ['ids' => [$upload->id, $inFolder->id], 'domain_id' => $other->id])->assertOk()
            ->assertJsonPath('moved', 1)->assertJsonPath('skipped', 1);
        $this->assertSame($other->id, $upload->fresh()->domain_id);
        $this->assertSame($locked->domain_id, $inFolder->fresh()->effectiveDomainId());

        $this->get("https://example.org/$name")->assertOk();
        $this->get("https://files.example/$name")->assertNotFound();

        // null: follow the account's default again
        $user->update(['default_domain_id' => $this->uploadDomain()->id]);
        $this->actingAs($user)->postJson($url, ['ids' => [$upload->id], 'domain_id' => null])->assertOk();
        $this->get("https://files.example/$name")->assertOk();

        // Other people's files are not found
        $stranger = User::create(['name' => 'x', 'email' => 'x@example.com', 'password' => 'secret-password']);
        $this->actingAs($stranger)->postJson($url, ['ids' => [$upload->id], 'domain_id' => $other->id])->assertNotFound();
    }
}
