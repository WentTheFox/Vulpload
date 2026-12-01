<?php

namespace App\Http\Controllers;

use App\Models\ImageUploadKey;
use App\Models\UploadFolder;
use App\Models\User;
use App\Support\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class UploadFoldersController extends Controller
{
    private function user(): User
    {
        /** @var User */
        return Auth::user();
    }

    private function folderJson(UploadFolder $folder): array
    {
        $key = $folder->uploadKey?->upload_key;

        return [
            'id' => $folder->id,
            'parent_id' => $folder->parent_id,
            'name' => $folder->name,
            'disable_thumbnails' => $folder->disable_thumbnails,
            'disable_conversion' => $folder->disable_conversion,
            'secondary_domain' => $folder->secondary_domain,
            'upload_count' => $folder->uploads()->count(),
            'upload_key' => $key,
            'upload_url' => $key ? route('uploads.uploadByKey', ['key' => $key]) : null,
            'share_url' => $folder->shareUrl(),
            'share_expires_at' => $folder->share_expires_at?->toDateString(),
            'share_lang' => $folder->share_lang,
            'share_expired' => $folder->isShared() && $folder->isShareExpired(),
        ];
    }

    private function findOwned(string $id): ?UploadFolder
    {
        return UploadFolder::where('id', $id)->where('user_id', $this->user()->id)->first();
    }

    private function nameTaken(User $user, ?string $parentId, string $name, ?string $exceptId = null): bool
    {
        return UploadFolder::where('user_id', $user->id)
            ->where('parent_id', $parentId)
            ->where('name', $name)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();
    }

    public function tree()
    {
        $folders = $this->user()->uploadFolders()->with('uploadKey')->get();

        return Response::done(['folders' => $folders->map(fn (UploadFolder $f) => $this->folderJson($f))->values()]);
    }

    public function store(Request $request)
    {
        $user = $this->user();
        $validated = $request->validate([
            'name' => 'bail|required|string|max:255',
            'parent_id' => 'bail|nullable|uuid',
            'secondary_domain' => 'bail|sometimes|boolean',
        ]);
        $parentId = $validated['parent_id'] ?? null;

        if ($parentId !== null && $this->findOwned($parentId) === null) {
            return Response::fail(__('uploads.folder-not-found'), code: 404);
        }
        if ($this->nameTaken($user, $parentId, $validated['name'])) {
            return Response::fail(__('uploads.folder-name-taken'));
        }

        $folder = DB::transaction(function () use ($user, $parentId, $validated) {
            $folder = new UploadFolder([
                'user_id' => $user->id,
                'parent_id' => $parentId,
                'name' => $validated['name'],
                'secondary_domain' => $validated['secondary_domain'] ?? false,
            ]);
            $folder->save();

            $key = new ImageUploadKey(['user_id' => $user->id, 'folder_id' => $folder->id]);
            $key->generateUploadKey();
            $key->save();

            return $folder->setRelation('uploadKey', $key);
        });

        return Response::done($this->folderJson($folder));
    }

    public function update(Request $request, string $id)
    {
        $folder = $this->findOwned($id);
        if ($folder === null) {
            return Response::fail(__('uploads.folder-not-found'), code: 404);
        }

        $validated = $request->validate([
            'name' => 'bail|sometimes|required|string|max:255',
            'disable_thumbnails' => 'bail|sometimes|boolean',
            'disable_conversion' => 'bail|sometimes|boolean',
            'secondary_domain' => 'bail|sometimes|boolean',
        ]);

        if (isset($validated['name']) && $validated['name'] !== $folder->name) {
            if ($this->nameTaken($this->user(), $folder->parent_id, $validated['name'], $folder->id)) {
                return Response::fail(__('uploads.folder-name-taken'));
            }
            $folder->name = $validated['name'];
        }
        foreach (['disable_thumbnails', 'disable_conversion', 'secondary_domain'] as $flag) {
            if (array_key_exists($flag, $validated)) {
                $folder->$flag = $validated[$flag];
            }
        }
        $folder->save();

        return Response::done($this->folderJson($folder));
    }

    public function destroy(string $id)
    {
        $user = $this->user();
        $folder = $this->findOwned($id);
        if ($folder === null) {
            return Response::fail(__('uploads.folder-not-found'), code: 404);
        }

        $subtreeIds = $folder->descendantIdsIncludingSelf($user->uploadFolders()->get());

        DB::transaction(function () use ($user, $subtreeIds, $folder) {
            foreach ($user->uploads()->whereIn('folder_id', $subtreeIds)->get() as $upload) {
                $upload->deleteFiles();
                $upload->delete();
            }
            // Subfolders and upload keys go with it through the foreign keys
            $folder->delete();
        });

        return Response::done();
    }

    public function regenKey(string $id)
    {
        $folder = $this->findOwned($id);
        $key = $folder?->uploadKey()->first();
        if ($key === null) {
            return Response::fail(__('uploads.folder-not-found'), code: 404);
        }
        $key->generateUploadKey();
        $key->save();

        return Response::done(['upload_key' => $key->upload_key, 'upload_url' => route('uploads.uploadByKey', ['key' => $key->upload_key])]);
    }

    /** Starts sharing the folder (and its subfolders) through a secret link, or replaces the link and its expiry. */
    public function share(Request $request, string $id)
    {
        $folder = $this->findOwned($id);
        if ($folder === null) {
            return Response::fail(__('uploads.folder-not-found'), code: 404);
        }
        $validated = $request->validate(['expires_in_days' => 'nullable|integer|in:7,30,90,365']);

        $folder->share_token = UploadFolder::makeShareToken();
        $folder->share_expires_at = ! empty($validated['expires_in_days']) ? now()->addDays((int) $validated['expires_in_days'])->startOfDay() : null;
        $folder->save();

        return Response::done($this->folderJson($folder));
    }

    public function shareLang(Request $request, string $id)
    {
        $folder = $this->findOwned($id);
        if ($folder === null) {
            return Response::fail(__('uploads.folder-not-found'), code: 404);
        }
        $validated = $request->validate(['lang' => 'required|in:'.implode(',', array_keys(config('vulpload.languages')))]);

        $folder->share_lang = $validated['lang'];
        $folder->save();

        return Response::done($this->folderJson($folder));
    }

    public function unshare(string $id)
    {
        $folder = $this->findOwned($id);
        if ($folder === null) {
            return Response::fail(__('uploads.folder-not-found'), code: 404);
        }
        $folder->share_token = null;
        $folder->share_expires_at = null;
        $folder->save();

        return Response::done($this->folderJson($folder));
    }
}
