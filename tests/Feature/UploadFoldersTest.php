<?php

namespace Tests\Feature;

use App\Models\ImageUploadKey;
use App\Models\Upload;
use App\Models\UploadFolder;
use App\Models\User;
use App\Services\UploadStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

class UploadFoldersTest extends TestCase
{
    use RefreshDatabase;

    private array $filesToClean = [];

    protected function tearDown(): void
    {
        $dir = app(UploadStorage::class)->directory();
        foreach ($this->filesToClean as $filename) {
            @unlink("$dir/$filename");
        }
        parent::tearDown();
    }

    private function makeUser(string $name = 'testuser'): User
    {
        $this->uploadDomain();

        return User::create([
            'name' => $name,
            'email' => "$name@example.com",
            'password' => bcrypt('password'),
            'lang' => 'en',
        ]);
    }

    /** A folder on the verified test domain, for the dashboard uploads that need one (there is no default domain, so the root cannot take files). */
    private function domainFolder(User $user): UploadFolder
    {
        return UploadFolder::create(['domain_id' => $this->uploadDomain()->id, 'user_id' => $user->id, 'name' => 'Uploads']);
    }

    private function enableUploads(User $user): ImageUploadKey
    {
        return $user->rootImageUploadKey()->firstOrFail();
    }

    private function trackUploadFiles(array $json): void
    {
        foreach (['full', 'full_png', 'full_jpg', 'preview'] as $field) {
            if (! empty($json[$field])) {
                $this->filesToClean[] = basename(parse_url($json[$field], PHP_URL_PATH));
            }
        }
    }

    public function test_root_upload_shape_is_unchanged()
    {
        $user = $this->makeUser();
        $key = $this->enableUploads($user);

        $response = $this->postJson('/api/upload', [
            'upload_key' => $key->upload_key,
            'domain' => 'files.example',
            'file' => UploadedFile::fake()->image('test.png', 10, 10),
        ])->assertOk();

        $json = $response->json();
        $this->trackUploadFiles($json);

        $this->assertArrayHasKey('id', $json);
        $this->assertArrayHasKey('full', $json);
        $this->assertArrayHasKey('full_png', $json);
        $this->assertArrayHasKey('full_jpg', $json);
        $this->assertArrayHasKey('preview', $json);
        $this->assertNotNull($json['full_png']);
        $this->assertNotNull($json['full_jpg']);

        $upload = Upload::findOrFail($json['id']);
        $this->assertNull($upload->folder_id);
    }

    public function test_delete_url_removes_file_and_is_single_use()
    {
        $user = $this->makeUser();
        $key = $this->enableUploads($user);

        $json = $this->postJson('/api/upload', [
            'upload_key' => $key->upload_key,
            'domain' => 'files.example',
            'file' => UploadedFile::fake()->image('test.png', 10, 10),
        ])->assertOk()->json();

        $this->assertArrayHasKey('delete_url', $json);
        $deleteKey = basename(parse_url($json['delete_url'], PHP_URL_PATH));

        $upload = Upload::findOrFail($json['id']);
        $this->assertSame($deleteKey, $upload->delete_key);

        $dir = app(UploadStorage::class)->directory();
        $this->assertFileExists("$dir/{$upload->filename}.png");
        $this->assertFileExists("$dir/{$upload->filename}.jpg");
        $this->assertFileExists("$dir/{$upload->filename}p.png");

        $this->deleteJson("/api/upload/{$deleteKey}")->assertOk();

        $this->assertNull(Upload::find($json['id']));
        $this->assertFileDoesNotExist("$dir/{$upload->filename}.png");
        $this->assertFileDoesNotExist("$dir/{$upload->filename}.jpg");
        $this->assertFileDoesNotExist("$dir/{$upload->filename}p.png");

        // Reusing the same delete key a second time is a no-op 404, not an error
        $this->deleteJson("/api/upload/{$deleteKey}")->assertStatus(404);
    }

    public function test_webm_upload_is_kept_as_is_with_no_thumbnail_or_conversion()
    {
        config(['vulpload.ffmpeg_binary' => '/nonexistent/ffmpeg']); // no way to take a frame: the upload still works
        $user = $this->makeUser();
        $key = $this->enableUploads($user);

        $webm = UploadedFile::fake()->createWithContent(
            'test.webm',
            file_get_contents(base_path('tests/Fixtures/test.webm')),
        );

        $json = $this->postJson('/api/upload', [
            'upload_key' => $key->upload_key,
            'domain' => 'files.example',
            'file' => $webm,
        ])->assertOk()->json();
        $this->trackUploadFiles($json);

        $this->assertStringEndsWith('.webm', $json['full']);
        $this->assertNull($json['full_png']);
        $this->assertNull($json['full_jpg']);
        $this->assertSame($json['full'], $json['preview']);

        $upload = Upload::findOrFail($json['id']);
        $this->assertSame('webm', $upload->extension);
        $this->assertNull($upload->width);
        $this->assertNull($upload->height);

        $dir = app(UploadStorage::class)->directory();
        $this->assertFileExists("$dir/{$upload->filename}.webm");
        $this->assertFileDoesNotExist("$dir/{$upload->filename}.jpg");
        $this->assertFileDoesNotExist("$dir/{$upload->filename}p.png");
    }

    public function test_mp4_upload_is_kept_as_is_from_the_uploads_page_too()
    {
        config(['vulpload.ffmpeg_binary' => '/nonexistent/ffmpeg']);
        $user = $this->makeUser();
        $this->enableUploads($user);
        // Just the file type box of an MP4: enough for the type detection, nothing here needs to be playable
        $mp4 = UploadedFile::fake()->createWithContent('clip.mp4', "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom".str_repeat("\x00", 64));

        $json = $this->actingAs($user)->postJson('/uploads/upload', ['file' => $mp4, 'folder' => $this->domainFolder($user)->id])->assertJson(['status' => true])->json('upload');
        $this->trackUploadFiles($json);

        $upload = Upload::findOrFail($json['id']);
        $this->assertSame('mp4', $upload->extension);
        $this->assertTrue($upload->isVideo());
        $this->assertNull($json['full_png']);
        $this->assertNull($json['full_jpg']);
        $this->assertSame($json['full'], $json['preview']);
        $this->assertFileExists(app(UploadStorage::class)->directory()."/{$upload->filename}.mp4");
    }

    public function test_non_image_non_webm_file_is_rejected()
    {
        $user = $this->makeUser();
        $key = $this->enableUploads($user);

        $this->postJson('/api/upload', [
            'upload_key' => $key->upload_key,
            'domain' => 'files.example',
            'file' => UploadedFile::fake()->createWithContent('test.txt', 'not a real file'),
        ])->assertStatus(400);
    }

    public function test_delete_with_unrecognized_key_returns_404()
    {
        $this->deleteJson('/api/upload/not-a-real-delete-key')->assertStatus(404);
    }

    public function test_legacy_endpoint_rejects_folder_keys()
    {
        $user = $this->makeUser();
        $this->enableUploads($user);

        $folder = new UploadFolder(['domain_id' => $this->uploadDomain()->id, 'user_id' => $user->id, 'name' => 'Sub']);
        $folder->save();
        $folderKey = new ImageUploadKey(['user_id' => $user->id, 'folder_id' => $folder->id]);
        $folderKey->generateUploadKey();
        $folderKey->save();

        $this->postJson('/api/upload', [
            'upload_key' => $folderKey->upload_key,
            'domain' => 'files.example',
            'file' => UploadedFile::fake()->image('test.png', 10, 10),
        ])->assertStatus(401);
    }

    public function test_upload_by_key_scopes_to_folder_and_respects_disabled_flags()
    {
        $user = $this->makeUser();
        $this->enableUploads($user);

        $folder = new UploadFolder([
            'domain_id' => $this->uploadDomain()->id,
            'user_id' => $user->id,
            'name' => 'TestFolder',
            'disable_thumbnails' => true,
            'disable_conversion' => true,
        ]);
        $folder->save();

        $folderKey = new ImageUploadKey(['user_id' => $user->id, 'folder_id' => $folder->id]);
        $folderKey->generateUploadKey();
        $folderKey->save();

        $response = $this->postJson("/api/upload/{$folderKey->upload_key}", [
            'file' => UploadedFile::fake()->image('test.png', 10, 10),
        ])->assertOk();

        $json = $response->json();
        $this->trackUploadFiles($json);

        $this->assertNull($json['full_png']);
        $this->assertNull($json['full_jpg']);
        $this->assertSame($json['full'], $json['preview']);

        $upload = Upload::findOrFail($json['id']);
        $this->assertSame($folder->id, $upload->folder_id);

        $dir = app(UploadStorage::class)->directory();
        $this->assertFileDoesNotExist("$dir/{$upload->filename}.jpg");
        $this->assertFileDoesNotExist("$dir/{$upload->filename}p.png");
    }

    public function test_upload_by_key_uses_the_folders_domain()
    {
        $user = $this->makeUser();
        $this->enableUploads($user);

        $folder = new UploadFolder(['user_id' => $user->id, 'name' => 'SecondaryFolder', 'domain_id' => $this->customDomain()->id]);
        $folder->save();
        $folderKey = new ImageUploadKey(['user_id' => $user->id, 'folder_id' => $folder->id]);
        $folderKey->generateUploadKey();
        $folderKey->save();

        $json = $this->postJson("/api/upload/{$folderKey->upload_key}", [
            'file' => UploadedFile::fake()->image('test.png', 10, 10),
        ])->assertOk()->json();
        $this->trackUploadFiles($json);

        $this->assertStringContainsString('https://example.org/', $json['full']);
    }

    public function test_upload_by_key_enforces_quota()
    {
        $user = $this->makeUser();
        $key = $this->enableUploads($user);

        config(['vulpload.upload_quota_bytes' => 1]);

        $this->postJson("/api/upload/{$key->upload_key}", [
            'file' => UploadedFile::fake()->image('a.png', 10, 10),
        ])->assertStatus(422);

        $this->assertSame(0, Upload::where('uploaded_by', $user->id)->count());
    }

    public function test_invalid_upload_key_is_rejected_on_both_endpoints()
    {
        $this->postJson('/api/upload', [
            'upload_key' => 'not-a-real-key',
            'domain' => 'files.example',
            'file' => UploadedFile::fake()->image('test.png', 10, 10),
        ])->assertStatus(401);

        $this->postJson('/api/upload/not-a-real-key', [
            'file' => UploadedFile::fake()->image('test.png', 10, 10),
        ])->assertStatus(401);
    }

    public function test_folder_crud_lifecycle_and_delete_cascades()
    {
        $user = $this->makeUser();
        $this->actingAs($user);
        $this->enableUploads($user);

        $create = $this->postJson('/uploads/folders', ['domain_id' => $this->uploadDomain()->id, 'name' => 'Screenshots'])->assertOk()->json();
        $folderId = $create['id'];
        $this->assertNotEmpty($create['upload_key']);
        $this->assertNotEmpty($create['upload_url']);
        $this->assertStringContainsString($create['upload_key'], $create['upload_url']);
        $this->assertFalse($create['disable_thumbnails']);
        $this->assertFalse($create['disable_conversion']);
        $this->assertSame($this->uploadDomain()->id, $create['domain_id']);

        // Duplicate sibling name is rejected
        $this->postJson('/uploads/folders', ['domain_id' => $this->uploadDomain()->id, 'name' => 'Screenshots'])
            ->assertStatus(422)
            ->assertJsonPath('status', false);

        // Subfolder + upload inside it
        $sub = $this->postJson('/uploads/folders', ['domain_id' => $this->uploadDomain()->id, 'name' => 'Sub', 'parent_id' => $folderId])->assertOk()->json();

        $folderKey = ImageUploadKey::where('folder_id', $sub['id'])->firstOrFail();
        $uploadResponse = $this->postJson("/api/upload/{$folderKey->upload_key}", [
            'file' => UploadedFile::fake()->image('test.png', 10, 10),
        ])->assertOk()->json();
        $this->trackUploadFiles($uploadResponse);
        $uploadId = $uploadResponse['id'];

        // Rename
        $this->putJson("/uploads/folders/{$folderId}", ['name' => 'Renamed'])
            ->assertOk()
            ->assertJsonPath('name', 'Renamed');

        // Toggle settings
        $domain = $this->customDomain();
        $this->putJson("/uploads/folders/{$sub['id']}", ['disable_thumbnails' => true, 'domain_id' => $domain->id])
            ->assertOk()
            ->assertJsonPath('disable_thumbnails', true)
            ->assertJsonPath('domain_id', $domain->id);
        // Only verified domains can be chosen
        $unverified = $this->customDomain('pending.example', false);
        $this->putJson("/uploads/folders/{$sub['id']}", ['domain_id' => $unverified->id])->assertStatus(422);
        $this->putJson("/uploads/folders/{$sub['id']}", ['domain_id' => null])->assertOk()->assertJsonPath('domain_id', null);

        // Key regen changes the value and the URL
        $regen = $this->postJson("/uploads/folders/{$sub['id']}/regen")->assertOk()->json();
        $this->assertNotSame($folderKey->upload_key, $regen['upload_key']);
        $this->assertStringContainsString($regen['upload_key'], $regen['upload_url']);

        // Delete cascades: subfolder, its key, and its upload (with files) are all gone
        $this->deleteJson("/uploads/folders/{$folderId}")->assertOk();

        $this->assertNull(UploadFolder::find($folderId));
        $this->assertNull(UploadFolder::find($sub['id']));
        $this->assertNull(Upload::find($uploadId));
        $this->assertDatabaseMissing('image_upload_keys', ['folder_id' => $sub['id']]);

        $dir = app(UploadStorage::class)->directory();
        $filename = basename(parse_url($uploadResponse['full'], PHP_URL_PATH));
        $this->assertFileDoesNotExist("$dir/$filename");
    }

    public function test_listing_shows_the_files_of_the_selected_folder_only()
    {
        $user = $this->makeUser();
        $this->actingAs($user);
        $rootKey = $this->enableUploads($user);

        $folder = new UploadFolder(['domain_id' => $this->uploadDomain()->id, 'user_id' => $user->id, 'name' => 'Sub']);
        $folder->save();
        $folderKey = new ImageUploadKey(['user_id' => $user->id, 'folder_id' => $folder->id]);
        $folderKey->generateUploadKey();
        $folderKey->save();

        $rootUpload = $this->postJson('/api/upload', [
            'upload_key' => $rootKey->upload_key,
            'domain' => 'files.example',
            'file' => UploadedFile::fake()->image('root.png', 10, 10),
        ])->assertOk()->json();
        $this->trackUploadFiles($rootUpload);

        $folderUpload = $this->postJson("/api/upload/{$folderKey->upload_key}", [
            'file' => UploadedFile::fake()->image('folder.png', 10, 10),
        ])->assertOk()->json();
        $this->trackUploadFiles($folderUpload);

        $root = $this->getJson('/uploads/list?page=1')->assertOk()->json();
        $this->assertSame(1, $root['total']);
        $this->assertSame([$rootUpload['id']], array_column($root['uploads'], 'id'));

        $inFolder = $this->getJson("/uploads/list?page=1&folder={$folder->id}")->assertOk()->json();
        $this->assertSame(1, $inFolder['total']);
        $this->assertSame([$folderUpload['id']], array_column($inFolder['uploads'], 'id'));

        $this->getJson('/uploads/list?folder='.Str::uuid())->assertNotFound();
    }

    public function test_folder_tree_reports_direct_uploads_and_size_for_each_folder()
    {
        $user = $this->makeUser();
        $folder = UploadFolder::create(['domain_id' => $this->uploadDomain()->id, 'user_id' => $user->id, 'name' => 'Root']);
        $sub = UploadFolder::create(['domain_id' => $this->uploadDomain()->id, 'user_id' => $user->id, 'name' => 'Sub', 'parent_id' => $folder->id]);
        $empty = UploadFolder::create(['domain_id' => $this->uploadDomain()->id, 'user_id' => $user->id, 'name' => 'Empty']);
        $makeUpload = fn (UploadFolder $target, int $size) => Upload::create([
            'uploaded_by' => $user->id, 'folder_id' => $target->id, 'orig_filename' => 'a.png', 'filename' => Str::random(10),
            'delete_key' => Str::random(24), 'extension' => 'png', 'mimetype' => 'image/png', 'size' => $size,
            'additional_size' => 0, 'uploaded_at' => now(), 'domain_id' => $this->uploadDomain()->id,
        ]);
        $makeUpload($folder, 1000);
        $makeUpload($folder, 2000);
        $makeUpload($sub, 5000);
        Upload::create([
            'uploaded_by' => $user->id, 'folder_id' => null, 'orig_filename' => 'root.png', 'filename' => Str::random(10),
            'delete_key' => Str::random(24), 'extension' => 'png', 'mimetype' => 'image/png', 'size' => 7000,
            'additional_size' => 0, 'uploaded_at' => now(), 'domain_id' => $this->uploadDomain()->id,
        ]);

        $data = $this->actingAs($user)->getJson('/uploads/folders')->assertOk()->json();
        $this->assertSame(1, $data['root']['upload_count']);
        $this->assertSame(7000, $data['root']['upload_bytes']);
        $folders = collect($data['folders'])->keyBy('id');

        $this->assertSame(2, $folders[$folder->id]['upload_count']);
        $this->assertSame(3000, $folders[$folder->id]['upload_bytes']);
        $this->assertSame(1, $folders[$sub->id]['upload_count']);
        $this->assertSame(5000, $folders[$sub->id]['upload_bytes']);
        $this->assertSame(0, $folders[$empty->id]['upload_count']);
        $this->assertSame(0, $folders[$empty->id]['upload_bytes']);
    }

    public function test_wipe_only_deletes_the_calling_users_files()
    {
        $userA = $this->makeUser('usera');
        $userB = $this->makeUser('userb');
        $keyA = $this->enableUploads($userA);
        $keyB = $this->enableUploads($userB);

        $uploadA = $this->postJson('/api/upload', [
            'domain' => 'files.example',
            'upload_key' => $keyA->upload_key,
            'file' => UploadedFile::fake()->image('a.png', 10, 10),
        ])->assertOk()->json();
        $this->trackUploadFiles($uploadA);
        $uploadB = $this->postJson('/api/upload', [
            'domain' => 'files.example',
            'upload_key' => $keyB->upload_key,
            'file' => UploadedFile::fake()->image('b.png', 10, 10),
        ])->assertOk()->json();
        $this->trackUploadFiles($uploadB);

        // User A asking for user B's file (alone, or among their own) must not touch it
        $this->actingAs($userA);
        $this->postJson('/uploads/wipe', ['ids' => [$uploadB['id']]])->assertNotFound();
        $this->assertNotNull(Upload::find($uploadB['id']));
        $this->postJson('/uploads/wipe', ['ids' => [$uploadA['id'], $uploadB['id']]])->assertOk();

        $this->assertNull(Upload::find($uploadA['id']));
        $this->assertNotNull(Upload::find($uploadB['id']));
        $filenameB = basename(parse_url($uploadB['full'], PHP_URL_PATH));
        $this->assertFileExists(app(UploadStorage::class)->path($filenameB));
    }

    public function test_admin_upload_requires_login()
    {
        $this->postJson('/uploads/upload', ['file' => UploadedFile::fake()->image('test.png', 10, 10)])->assertUnauthorized();
        $this->assertSame(0, Upload::count());
    }

    public function test_admin_upload_stores_into_the_given_own_folder_without_a_key()
    {
        $user = $this->makeUser();
        $this->enableUploads($user);
        $folder = UploadFolder::create(['domain_id' => $this->uploadDomain()->id, 'user_id' => $user->id, 'name' => 'Mine']);
        $foreign = UploadFolder::create(['domain_id' => $this->uploadDomain()->id, 'user_id' => $this->makeUser('other')->id, 'name' => 'Theirs']);

        $json = $this->actingAs($user)->postJson('/uploads/upload', [
            'file' => UploadedFile::fake()->image('a.png', 10, 10), 'folder' => $folder->id,
        ])->assertOk()->assertJson(['status' => true])->json('upload');
        $this->trackUploadFiles($json);
        $this->assertSame($folder->id, Upload::findOrFail($json['id'])->folder_id);

        // The root has no domain (there is no default one), so nothing can be uploaded there from the dashboard
        $this->actingAs($user)->postJson('/uploads/upload', ['file' => UploadedFile::fake()->image('b.png', 10, 10)])
            ->assertStatus(422)->assertJson(['status' => false, 'message' => __('uploads.no-domain')]);

        $this->actingAs($user)->postJson('/uploads/upload', [
            'file' => UploadedFile::fake()->image('c.png', 10, 10), 'folder' => $foreign->id,
        ])->assertJson(['status' => false]);
        $this->assertSame(1, Upload::count());
    }

    public function test_admin_upload_rejects_non_images_and_respects_the_quota()
    {
        $user = $this->makeUser();
        $this->enableUploads($user);

        $this->actingAs($user)->postJson('/uploads/upload', ['file' => UploadedFile::fake()->create('x.pdf', 1, 'application/pdf')])->assertJson(['status' => false]);

        config(['vulpload.upload_quota_bytes' => 1]);
        $this->actingAs($user)->postJson('/uploads/upload', ['file' => UploadedFile::fake()->image('big.png', 50, 50)])->assertJson(['status' => false]);
        $this->assertSame(0, Upload::count());
    }

    public function test_video_gets_a_thumbnail_and_dimensions_from_a_frame_and_deleting_removes_it()
    {
        if (trim((string) shell_exec('command -v ffmpeg')) === '') {
            $this->markTestSkipped('ffmpeg is not installed');
        }
        $user = $this->makeUser();
        $key = $this->enableUploads($user);

        $json = $this->postJson('/api/upload', [
            'upload_key' => $key->upload_key,
            'domain' => 'files.example',
            'file' => UploadedFile::fake()->createWithContent('clip.webm', file_get_contents(base_path('tests/Fixtures/test.webm'))),
        ])->assertOk()->json();
        $this->trackUploadFiles($json);

        $upload = Upload::findOrFail($json['id']);
        $preview = app(UploadStorage::class)->directory()."/{$upload->filename}p.png";
        $this->assertFileExists($preview);
        $this->assertStringEndsWith('p.png', $json['preview']);
        $this->assertNotNull($upload->width);
        $this->assertNotNull($upload->height);
        $this->assertTrue($upload->hasPreviewFile());
        $size = getimagesize($preview);
        $this->assertSame($size[0], $size[1], 'square, like every other thumbnail');
        $this->assertGreaterThan($upload->original_size, $upload->size, 'the thumbnail counts towards the size');

        $this->deleteJson('/api/upload/'.basename(parse_url($json['delete_url'], PHP_URL_PATH)))->assertOk();
        $this->assertFileDoesNotExist($preview);
    }

    public function test_a_folder_with_thumbnails_off_makes_no_video_thumbnail()
    {
        if (trim((string) shell_exec('command -v ffmpeg')) === '') {
            $this->markTestSkipped('ffmpeg is not installed');
        }
        $user = $this->makeUser();
        $folder = UploadFolder::create(['domain_id' => $this->uploadDomain()->id, 'user_id' => $user->id, 'name' => 'Raw', 'disable_thumbnails' => true]);
        $key = new ImageUploadKey(['user_id' => $user->id, 'folder_id' => $folder->id]);
        $key->generateUploadKey();
        $key->save();

        $json = $this->postJson('/api/upload/'.$key->upload_key, [
            'file' => UploadedFile::fake()->createWithContent('clip.webm', file_get_contents(base_path('tests/Fixtures/test.webm'))),
        ])->assertOk()->json();
        $this->trackUploadFiles($json);

        $this->assertFalse(Upload::findOrFail($json['id'])->hasPreviewFile());
        $this->assertSame($json['full'], $json['preview']);
    }

    public function test_the_list_marks_videos_with_or_without_a_thumbnail()
    {
        $user = $this->makeUser();
        config(['vulpload.ffmpeg_binary' => '/nonexistent/ffmpeg']);
        $folder = $this->domainFolder($user);
        $json = $this->actingAs($user)->postJson('/uploads/upload', [
            'file' => UploadedFile::fake()->createWithContent('clip.webm', file_get_contents(base_path('tests/Fixtures/test.webm'))),
            'folder' => $folder->id,
        ])->json('upload');
        $this->trackUploadFiles($json);

        $item = $this->getJson('/uploads/list?folder='.$folder->id)->assertOk()->json('uploads.0');
        $this->assertTrue($item['is_video']);
        $this->assertNull($item['preview_url']);
        $this->assertStringEndsWith('.webm', $item['url']);
    }
}
