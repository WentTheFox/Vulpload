<?php

namespace App\Http\Controllers;

use App\Exceptions\NoUploadDomain;
use App\Models\Upload;
use App\Models\UploadFolder;
use App\Models\User;
use App\Services\CdnPurge;
use App\Services\Domains;
use App\Services\UploadService;
use App\Services\UploadStorage;
use App\Support\Format;
use App\Support\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/** The signed-in dashboard's upload endpoints (JSON for the Vue app). */
class UploadsController extends Controller
{
    public const ORDERING = ['uploaded_at', 'size'];

    public function __construct(
        private readonly UploadService $uploads,
        private readonly UploadStorage $storage,
    ) {}

    /** [field, direction] from ?orderby=uploaded_at+desc; newest first when missing or invalid. */
    public static function ordering(Request $request): array
    {
        $given = str_replace('+', ' ', strtolower((string) $request->query('orderby')));
        if (preg_match('/^('.implode('|', self::ORDERING).') (asc|desc)$/', $given, $m)) {
            return [$m[1], $m[2]];
        }

        return ['uploaded_at', 'desc'];
    }

    private function user(): User
    {
        /** @var User */
        return Auth::user();
    }

    private function ownedFolder(User $user, ?string $id): ?UploadFolder
    {
        return $id ? UploadFolder::where('id', $id)->where('user_id', $user->id)->first() : null;
    }

    private function uploadJson(Upload $upload): array
    {
        $names = $upload->getFilenames();
        $host = $upload->host;
        $domains = app(Domains::class);

        return [
            'id' => $upload->id,
            'name' => $upload->orig_filename,
            'width' => $upload->width,
            'height' => $upload->height,
            'size' => $upload->size,
            'original_size' => $upload->original_size,
            'additional_size' => $upload->additional_size,
            'readable_size' => Format::bytes($upload->size),
            'readable_original_size' => Format::bytes($upload->original_size),
            'readable_additional_size' => Format::bytes($upload->additional_size),
            'uploaded_at' => $upload->uploaded_at?->toIso8601String(),
            'is_video' => $upload->isVideo(),
            // The domain it is served from, and whether its folder decides that (so it cannot be moved on its own)
            'domain_id' => $domains->usableId($upload->effectiveDomainId()),
            'domain_locked' => $upload->isDomainLocked(),
            'is_protected' => $upload->is_protected,
            'url' => "$host/{$names['full']}",
            'preview_url' => $upload->hasPreviewFile() ? "$host/{$names['preview']}" : null,
        ];
    }

    /** One page of the files in a folder (root when `folder` is absent), plus the totals the page header shows. */
    private function listing(Request $request, User $user): array
    {
        $folderId = $request->query('folder');
        $folder = $this->ownedFolder($user, is_string($folderId) ? $folderId : null);
        if ($folderId && $folder === null) {
            abort(404);
        }

        [$field, $dir] = self::ordering($request);
        $page = $user->uploads()->with('folder', 'uploader')->where('folder_id', $folder?->id)->orderBy($field, $dir)->orderBy('id')->paginate(25);

        return [
            'uploads' => $page->getCollection()->map(fn (Upload $u) => $this->uploadJson($u))->values(),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'orderby' => "$field $dir",
            'used_bytes' => $this->uploads->usedBytes($user),
            'used_space' => Format::bytes($this->uploads->usedBytes($user)),
            'quota' => Format::bytes($this->uploads->quota()),
        ];
    }

    public function list(Request $request)
    {
        return Response::done($this->listing($request, $this->user()));
    }

    public function regen()
    {
        $key = $this->user()->rootImageUploadKey()->first();
        if ($key === null) {
            return Response::fail(__('uploads.key-missing'));
        }
        $key->generateUploadKey();
        $key->save();

        return Response::done(['upload_key' => $key->upload_key]);
    }

    /** Upload from the signed-in page (the session is the authorization): one file per request. */
    public function upload(Request $request)
    {
        $user = $this->user();

        $validator = Validator::make($request->all(['file', 'folder']), [
            'file' => 'bail|required|mimes:'.UploadService::ALLOWED_MIMES.'|max:'.intdiv(UploadStorage::maxFileBytes(), 1024),
            'folder' => 'nullable|string',
        ]);
        if ($validator->fails()) {
            return Response::fail($validator->errors()->first());
        }

        $folder = null;
        if ($request->filled('folder')) {
            $folder = $this->ownedFolder($user, (string) $request->input('folder'));
            if ($folder === null) {
                return Response::fail(__('uploads.folder-not-found'));
            }
        }
        if (! $this->storage->ensureDirectory()) {
            return Response::fail('Could not create upload directory');
        }

        $file = $request->file('file');
        if ($this->uploads->wouldExceedQuota($user, $file->getSize())) {
            return Response::fail(__('uploads.upload-over-quota', ['max' => Format::bytes($this->uploads->quota())]));
        }

        try {
            return Response::done(['upload' => $this->uploads->store($file, $user, $folder)]);
        } catch (NoUploadDomain $e) {
            return Response::fail($e->getMessage());
        }
    }

    /**
     * Moves the signed-in user's own files to another verified domain (null = back to the account's default): their URLs change,
     * the old ones stop working and are purged from the CDN of the domain they leave. A file whose folder has a domain follows
     * the folder and stays where it is; the answer says how many moved.
     */
    public function move(Request $request, Domains $domains, CdnPurge $purge)
    {
        $data = $request->validate([
            'ids' => 'bail|required|array|min:1|max:200',
            'ids.*' => 'bail|required|uuid',
            'domain_id' => 'bail|nullable|uuid',
        ]);
        $domainId = $data['domain_id'] ?? null;
        if ($domainId !== null && $domains->usableId($domainId) === null) {
            return Response::fail(__('uploads.domain-not-found'));
        }
        $user = $this->user();

        $uploads = $user->uploads()->with('folder', 'uploader')->whereIn('id', $data['ids'])->get();
        if ($uploads->isEmpty()) {
            return Response::fail(__('uploads.wipe-notfound'), code: 404);
        }

        $movable = $uploads->reject(fn (Upload $u) => $u->isDomainLocked());
        if ($movable->isEmpty()) {
            return Response::fail(__('uploads.move-locked'));
        }
        foreach ($movable as $upload) {
            $before = $upload->effectiveDomainId();
            $upload->domain_id = $domainId;
            $upload->save();
            if ($before !== $upload->effectiveDomainId()) {
                $purge->forgetOn($upload, $before);
            }
        }

        return Response::done($this->listing($request, $user) + ['moved' => $movable->count(), 'skipped' => $uploads->count() - $movable->count()]);
    }

    /** Protects one of the signed-in user's files from deletion, or clears its protection. */
    public function protect(Request $request, string $id)
    {
        $data = $request->validate([
            'is_protected' => 'bail|required|boolean',
        ]);
        $upload = $this->user()->uploads()->where('id', $id)->first();
        if ($upload === null) {
            return Response::fail(__('uploads.file-not-found'), code: 404);
        }

        $upload->is_protected = (bool) $data['is_protected'];
        $upload->save();

        return Response::done(['upload' => $this->uploadJson($upload)]);
    }

    /** Protects the signed-in user's files among the given ids, or clears their protection; other people's ids are ignored. */
    public function protectMany(Request $request)
    {
        $data = $request->validate([
            'ids' => 'bail|required|array|min:1|max:200',
            'ids.*' => 'bail|required|uuid',
            'is_protected' => 'bail|required|boolean',
        ]);
        $uploads = $this->user()->uploads()->whereIn('id', $data['ids'])->get();
        if ($uploads->isEmpty()) {
            return Response::fail(__('uploads.wipe-notfound'), code: 404);
        }

        $protected = (bool) $data['is_protected'];
        $updated = 0;
        foreach ($uploads as $upload) {
            if ($upload->is_protected !== $protected) {
                $upload->is_protected = $protected;
                $upload->save();
                $updated++;
            }
        }

        return Response::done(['updated' => $updated]);
    }

    /** Deletes the signed-in user's own files among the given ids; other people's ids and protected files are ignored. */
    public function wipe(Request $request)
    {
        $request->validate([
            'ids' => 'bail|required|array|min:1|max:200',
            'ids.*' => 'bail|required|uuid',
        ]);
        $user = $this->user();

        $uploads = $user->uploads()->whereIn('id', $request->input('ids'))->get();
        if ($uploads->isEmpty()) {
            return Response::fail(__('uploads.wipe-notfound'), code: 404);
        }

        $deletable = $uploads->reject(fn (Upload $upload) => $upload->is_protected);
        if ($deletable->isEmpty()) {
            return Response::fail(__('uploads.files-protected'));
        }
        foreach ($deletable as $upload) {
            $upload->deleteFiles();
            $upload->delete();
        }

        return Response::done($this->listing($request, $user) + ['skipped' => $uploads->count() - $deletable->count()]);
    }
}
