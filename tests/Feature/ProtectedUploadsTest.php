<?php

namespace Tests\Feature;

use App\Models\Upload;
use App\Models\UploadFolder;
use App\Models\User;
use App\Services\UploadStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProtectedUploadsTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $name = 'owner'): User
    {
        $this->uploadDomain();

        return User::create(['name' => $name, 'email' => "$name@example.com", 'password' => bcrypt('password'), 'lang' => 'en']);
    }

    private function folder(User $user, string $name = 'Files', ?UploadFolder $parent = null): UploadFolder
    {
        return UploadFolder::create([
            'domain_id' => $this->uploadDomain()->id, 'user_id' => $user->id, 'name' => $name, 'parent_id' => $parent?->id,
        ]);
    }

    private function upload(User $user, ?UploadFolder $folder = null): Upload
    {
        $json = $this->actingAs($user)->postJson('/uploads/upload', [
            'file' => UploadedFile::fake()->image(Str::random(6).'.png', 10, 10),
            'folder' => $folder?->id,
        ])->assertJson(['status' => true])->json('upload');

        return Upload::findOrFail($json['id']);
    }

    private function setProtected(User $user, Upload $upload, bool $protected): void
    {
        $this->actingAs($user)->putJson("/uploads/{$upload->id}/protect", ['is_protected' => $protected])->assertOk();
    }

    public function test_a_folder_can_protect_its_uploads_by_default(): void
    {
        $user = $this->makeUser();
        $folder = $this->folder($user);

        $this->actingAs($user)->putJson("/uploads/folders/{$folder->id}", ['protect_uploads' => true])
            ->assertOk()
            ->assertJsonPath('protect_uploads', true);
        $this->assertTrue($folder->fresh()->protect_uploads);

        $upload = $this->upload($user, $folder);
        $this->assertTrue($upload->is_protected);
        $this->actingAs($user)->postJson('/uploads/wipe', ['ids' => [$upload->id]])->assertStatus(422);
        $this->assertNotNull(Upload::find($upload->id));

        $this->actingAs($user)->putJson("/uploads/folders/{$folder->id}", ['protect_uploads' => false])
            ->assertOk()
            ->assertJsonPath('protect_uploads', false);
        $normal = $this->upload($user, $folder);
        $this->assertFalse($normal->is_protected);
        $this->actingAs($user)->postJson('/uploads/wipe', ['ids' => [$normal->id]])->assertOk();
        $this->assertNull(Upload::find($normal->id));
    }

    public function test_protection_is_listed_and_can_be_set_and_cleared_only_by_the_owner(): void
    {
        $user = $this->makeUser();
        $folder = $this->folder($user);
        $upload = $this->upload($user, $folder);

        $this->actingAs($user)->getJson("/uploads/list?folder={$folder->id}")
            ->assertOk()
            ->assertJsonPath('uploads.0.is_protected', false);

        $this->actingAs($user)->putJson("/uploads/{$upload->id}/protect", ['is_protected' => true])
            ->assertOk()
            ->assertJsonPath('upload.is_protected', true);
        $this->assertTrue($upload->fresh()->is_protected);

        $other = $this->makeUser('other');
        $this->actingAs($other)->putJson("/uploads/{$upload->id}/protect", ['is_protected' => false])
            ->assertStatus(404)
            ->assertJson(['status' => false]);
        $this->assertTrue($upload->fresh()->is_protected);

        $this->setProtected($user, $upload, false);
        $this->assertFalse($upload->fresh()->is_protected);
        $this->actingAs($user)->getJson("/uploads/list?folder={$folder->id}")
            ->assertOk()
            ->assertJsonPath('uploads.0.is_protected', false);
    }

    public function test_protected_files_are_never_deleted_by_the_dashboard_wipe(): void
    {
        $user = $this->makeUser();
        $folder = $this->folder($user);
        $protected = $this->upload($user, $folder);
        $normal = $this->upload($user, $folder);
        $this->setProtected($user, $protected, true);
        $storagePath = app(UploadStorage::class)->path($protected->getFilenames()['full']);

        // Asking for a protected file alone is refused
        $this->actingAs($user)->postJson('/uploads/wipe', ['ids' => [$protected->id]])
            ->assertStatus(422)
            ->assertJson(['status' => false]);
        $this->assertNotNull(Upload::find($protected->id));
        $this->assertFileExists($storagePath);

        // In a mixed bulk delete the protected file is skipped and the rest is deleted
        $this->actingAs($user)->postJson('/uploads/wipe', ['ids' => [$protected->id, $normal->id]])
            ->assertOk()
            ->assertJsonPath('skipped', 1);
        $this->assertNotNull(Upload::find($protected->id));
        $this->assertFileExists($storagePath);
        $this->assertNull(Upload::find($normal->id));

        // Once the flag is cleared it can be deleted normally
        $this->setProtected($user, $protected, false);
        $this->actingAs($user)->postJson('/uploads/wipe', ['ids' => [$protected->id]])->assertOk();
        $this->assertNull(Upload::find($protected->id));
        $this->assertFileDoesNotExist($storagePath);
    }

    public function test_protected_files_can_be_set_and_cleared_in_bulk_for_owned_files_only(): void
    {
        $user = $this->makeUser();
        $folder = $this->folder($user);
        $one = $this->upload($user, $folder);
        $two = $this->upload($user, $folder);
        $other = $this->makeUser('other');
        $foreign = $this->upload($other, $this->folder($other));

        $this->actingAs($user)->postJson('/uploads/protect', [
            'ids' => [$one->id, $two->id, $foreign->id], 'is_protected' => true,
        ])->assertOk()->assertJsonPath('updated', 2);

        $this->assertTrue($one->fresh()->is_protected);
        $this->assertTrue($two->fresh()->is_protected);
        $this->assertFalse($foreign->fresh()->is_protected);

        $this->actingAs($user)->postJson('/uploads/protect', ['ids' => [$one->id], 'is_protected' => false])
            ->assertOk()
            ->assertJsonPath('updated', 1);
        $this->assertFalse($one->fresh()->is_protected);
        $this->assertTrue($two->fresh()->is_protected);

        $this->actingAs($user)->postJson('/uploads/protect', ['ids' => [$foreign->id], 'is_protected' => true])
            ->assertStatus(404)
            ->assertJson(['status' => false]);
        $this->assertFalse($foreign->fresh()->is_protected);
    }

    public function test_the_delete_url_refuses_protected_files_until_the_flag_is_cleared(): void
    {
        $user = $this->makeUser();
        $key = $user->rootImageUploadKey()->firstOrFail();
        $json = $this->postJson('/api/upload', [
            'upload_key' => $key->upload_key,
            'domain' => 'files.example',
            'file' => UploadedFile::fake()->image('keep.png', 10, 10),
        ])->assertOk()->json();
        $upload = Upload::findOrFail($json['id']);
        $deleteKey = basename(parse_url($json['delete_url'], PHP_URL_PATH));
        $storagePath = app(UploadStorage::class)->path($upload->getFilenames()['full']);

        $this->setProtected($user, $upload, true);
        $this->deleteJson("/api/upload/{$deleteKey}")->assertStatus(423);
        $this->assertNotNull(Upload::find($upload->id));
        $this->assertFileExists($storagePath);

        $this->setProtected($user, $upload, false);
        $this->deleteJson("/api/upload/{$deleteKey}")->assertOk();
        $this->assertNull(Upload::find($upload->id));
        $this->assertFileDoesNotExist($storagePath);
    }

    public function test_a_folder_containing_protected_files_cannot_be_deleted(): void
    {
        $user = $this->makeUser();
        $root = $this->folder($user, 'Root');
        $sub = $this->folder($user, 'Sub', $root);
        $protected = $this->upload($user, $sub);
        $normal = $this->upload($user, $root);
        $this->setProtected($user, $protected, true);
        $storagePath = app(UploadStorage::class)->path($protected->getFilenames()['full']);

        $this->actingAs($user)->deleteJson("/uploads/folders/{$root->id}")
            ->assertStatus(422)
            ->assertJson(['status' => false]);
        $this->assertNotNull(UploadFolder::find($root->id));
        $this->assertNotNull(UploadFolder::find($sub->id));
        $this->assertNotNull(Upload::find($protected->id));
        $this->assertNotNull(Upload::find($normal->id));
        $this->assertFileExists($storagePath);

        $this->setProtected($user, $protected, false);
        $this->actingAs($user)->deleteJson("/uploads/folders/{$root->id}")->assertOk();
        $this->assertNull(UploadFolder::find($root->id));
        $this->assertNull(UploadFolder::find($sub->id));
        $this->assertNull(Upload::find($protected->id));
        $this->assertNull(Upload::find($normal->id));
        $this->assertFileDoesNotExist($storagePath);
    }

    public function test_a_folder_and_its_subfolders_can_be_protected_in_one_action(): void
    {
        $user = $this->makeUser();
        $root = $this->folder($user, 'Root');
        $sub = $this->folder($user, 'Sub', $root);
        $sibling = $this->folder($user, 'Sibling');
        $top = $this->upload($user, $root);
        $nested = $this->upload($user, $sub);
        $elsewhere = $this->upload($user, $sibling);

        $this->actingAs($user)->postJson("/uploads/folders/{$root->id}/protect")
            ->assertOk()
            ->assertJsonPath('protected', 2);
        $this->assertTrue($top->fresh()->is_protected);
        $this->assertTrue($nested->fresh()->is_protected);
        $this->assertFalse($elsewhere->fresh()->is_protected);

        $this->actingAs($user)->deleteJson("/uploads/folders/{$root->id}/files")
            ->assertStatus(422)
            ->assertJson(['status' => false]);
    }

    public function test_emptying_a_folder_deletes_its_unprotected_files_and_keeps_folders(): void
    {
        $user = $this->makeUser();
        $root = $this->folder($user, 'Root');
        $sub = $this->folder($user, 'Sub', $root);
        $sibling = $this->folder($user, 'Sibling');
        $protected = $this->upload($user, $sub);
        $top = $this->upload($user, $root);
        $nested = $this->upload($user, $sub);
        $elsewhere = $this->upload($user, $sibling);
        $this->setProtected($user, $protected, true);
        $protectedPath = app(UploadStorage::class)->path($protected->getFilenames()['full']);

        $this->actingAs($user)->deleteJson("/uploads/folders/{$root->id}/files")
            ->assertOk()
            ->assertJson(['deleted' => 2, 'skipped' => 1]);
        $this->assertNotNull(UploadFolder::find($root->id));
        $this->assertNotNull(UploadFolder::find($sub->id));
        $this->assertNotNull(Upload::find($protected->id));
        $this->assertFileExists($protectedPath);
        $this->assertNull(Upload::find($top->id));
        $this->assertNull(Upload::find($nested->id));
        $this->assertNotNull(Upload::find($elsewhere->id));

        // With only protected files left, emptying is refused
        $this->actingAs($user)->deleteJson("/uploads/folders/{$root->id}/files")
            ->assertStatus(422)
            ->assertJson(['status' => false]);
        $this->assertNotNull(Upload::find($protected->id));

        $this->setProtected($user, $protected, false);
        $this->actingAs($user)->deleteJson("/uploads/folders/{$root->id}/files")
            ->assertOk()
            ->assertJson(['deleted' => 1, 'skipped' => 0]);
        $this->assertNull(Upload::find($protected->id));
        $this->assertFileDoesNotExist($protectedPath);
        $this->assertNotNull(Upload::find($elsewhere->id));
        $this->assertNotNull(UploadFolder::find($root->id));
        $this->assertNotNull(UploadFolder::find($sub->id));
    }

    public function test_the_model_refuses_to_delete_a_protected_upload(): void
    {
        $user = $this->makeUser();
        $upload = $this->upload($user, $this->folder($user));
        $this->setProtected($user, $upload, true);

        $this->expectException(\RuntimeException::class);
        $upload->refresh()->delete();
    }
}
