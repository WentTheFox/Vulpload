<?php

namespace App\Http\Controllers;

use App\Models\ImageUploadKey;
use App\Models\Upload;
use App\Models\UploadFolder;
use App\Models\User;
use App\Services\CdnPurge;
use App\Services\Domains;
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

    /** @param array{count: int, bytes: int}|null $stats Direct uploads in this folder, when already loaded for the whole tree. */
    private function folderJson(UploadFolder $folder, ?array $stats = null): array
    {
        $key = $folder->uploadKey?->upload_key;

        return [
            'id' => $folder->id,
            'parent_id' => $folder->parent_id,
            'name' => $folder->name,
            'disable_thumbnails' => $folder->disable_thumbnails,
            'disable_conversion' => $folder->disable_conversion,
            'protect_uploads' => $folder->protect_uploads,
            'domain_id' => $folder->domain_id,
            'upload_count' => $stats ? $stats['count'] : $folder->uploads()->count(),
            'upload_bytes' => $stats ? $stats['bytes'] : (int) $folder->uploads()->sum('size'),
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

    /** The id if it is null (the default domain) or a verified custom domain; false for anything else. */
    private function verifiedDomainId(?string $id): string|null|false
    {
        if ($id === null) {
            return null;
        }

        return array_key_exists($id, app(Domains::class)->verified()) ? $id : false;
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
        $user = $this->user();
        $folders = $user->uploadFolders()->with('uploadKey')->get();

        // One grouped query instead of per-folder queries: count and size of the files in each folder and in the root
        $rows = $user->uploads()
            ->selectRaw('folder_id, COUNT(*) as upload_count, COALESCE(SUM(size), 0) as upload_bytes')
            ->groupBy('folder_id')->get();
        $stats = $rows->filter(fn ($row) => $row->folder_id !== null)->keyBy('folder_id');
        $root = $rows->first(fn ($row) => $row->folder_id === null);

        return Response::done([
            'root' => [
                'upload_count' => (int) ($root->upload_count ?? 0),
                'upload_bytes' => (int) ($root->upload_bytes ?? 0),
            ],
            'folders' => $folders->map(function (UploadFolder $folder) use ($stats) {
                $row = $stats->get($folder->id);

                return $this->folderJson($folder, [
                    'count' => (int) ($row->upload_count ?? 0),
                    'bytes' => (int) ($row->upload_bytes ?? 0),
                ]);
            })->values(),
        ]);
    }

    public function store(Request $request)
    {
        $user = $this->user();
        $validated = $request->validate([
            'name' => 'bail|required|string|max:255',
            'parent_id' => 'bail|nullable|uuid',
            'domain_id' => 'bail|nullable|uuid',
        ]);
        $parentId = $validated['parent_id'] ?? null;
        $domainId = $this->verifiedDomainId($validated['domain_id'] ?? null);
        if ($domainId === false) {
            return Response::fail(__('uploads.domain-not-found'));
        }

        if ($parentId !== null && $this->findOwned($parentId) === null) {
            return Response::fail(__('uploads.folder-not-found'), code: 404);
        }
        if ($this->nameTaken($user, $parentId, $validated['name'])) {
            return Response::fail(__('uploads.folder-name-taken'));
        }

        $folder = DB::transaction(function () use ($user, $parentId, $domainId, $validated) {
            $folder = new UploadFolder([
                'user_id' => $user->id,
                'parent_id' => $parentId,
                'name' => $validated['name'],
                'domain_id' => $domainId,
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
            'protect_uploads' => 'bail|sometimes|boolean',
            'domain_id' => 'bail|sometimes|nullable|uuid',
        ]);

        if (isset($validated['name']) && $validated['name'] !== $folder->name) {
            if ($this->nameTaken($this->user(), $folder->parent_id, $validated['name'], $folder->id)) {
                return Response::fail(__('uploads.folder-name-taken'));
            }
            $folder->name = $validated['name'];
        }
        if (array_key_exists('domain_id', $validated)) {
            $domainId = $this->verifiedDomainId($validated['domain_id']);
            if ($domainId === false) {
                return Response::fail(__('uploads.domain-not-found'));
            }
            $folder->domain_id = $domainId;
        }
        $moved = $folder->isDirty('domain_id') ? $this->effectiveDomains($folder) : null;
        foreach (['disable_thumbnails', 'disable_conversion', 'protect_uploads'] as $flag) {
            if (array_key_exists($flag, $validated)) {
                $folder->$flag = $validated[$flag];
            }
        }
        $folder->save();
        if ($moved !== null) {
            $this->purgeMoved($folder, $moved);
        }

        return Response::done($this->folderJson($folder));
    }

    /** @return array<string, string|null> upload id => the domain it is served from now, for the files in this folder */
    private function effectiveDomains(UploadFolder $folder): array
    {
        return $folder->uploads()->with('folder', 'uploader')->get()->mapWithKeys(fn (Upload $u) => [$u->id => $u->effectiveDomainId()])->all();
    }

    /** The files whose domain changed with the folder's are no longer served on the old one: purge it from the CDN there. */
    private function purgeMoved(UploadFolder $folder, array $before): void
    {
        foreach ($folder->uploads()->with('folder', 'uploader')->get() as $upload) {
            if (array_key_exists($upload->id, $before) && $before[$upload->id] !== $upload->effectiveDomainId()) {
                app(CdnPurge::class)->forgetOn($upload, $before[$upload->id]);
            }
        }
    }

    public function destroy(string $id)
    {
        $user = $this->user();
        $folder = $this->findOwned($id);
        if ($folder === null) {
            return Response::fail(__('uploads.folder-not-found'), code: 404);
        }

        $subtreeIds = $folder->descendantIdsIncludingSelf($user->uploadFolders()->get());
        if (Upload::whereIn('folder_id', $subtreeIds)->where('is_protected', true)->exists()) {
            return Response::fail(__('uploads.folder-protected'));
        }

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

    /** Protects every upload in this folder and its subfolders. */
    public function protectFolder(string $id)
    {
        $user = $this->user();
        $folder = $this->findOwned($id);
        if ($folder === null) {
            return Response::fail(__('uploads.folder-not-found'), code: 404);
        }

        $subtreeIds = $folder->descendantIdsIncludingSelf($user->uploadFolders()->get());
        $query = Upload::whereIn('folder_id', $subtreeIds);
        $count = (clone $query)->count();
        if ($count > 0) {
            $query->where('is_protected', false)->update(['is_protected' => true]);
        }

        return Response::done(['protected' => $count]);
    }

    /** Deletes every unprotected upload in this folder and its subfolders, keeping the folders and protected files. */
    public function emptyFolder(string $id)
    {
        $user = $this->user();
        $folder = $this->findOwned($id);
        if ($folder === null) {
            return Response::fail(__('uploads.folder-not-found'), code: 404);
        }

        $subtreeIds = $folder->descendantIdsIncludingSelf($user->uploadFolders()->get());
        $uploads = Upload::whereIn('folder_id', $subtreeIds)->get();
        $deletable = $uploads->reject(fn (Upload $upload) => $upload->is_protected);
        if ($uploads->isNotEmpty() && $deletable->isEmpty()) {
            return Response::fail(__('uploads.files-protected'));
        }

        DB::transaction(function () use ($deletable) {
            foreach ($deletable as $upload) {
                $upload->deleteFiles();
                $upload->delete();
            }
        });

        return Response::done([
            'deleted' => $deletable->count(),
            'skipped' => $uploads->count() - $deletable->count(),
        ]);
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
