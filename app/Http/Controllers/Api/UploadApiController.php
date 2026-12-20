<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\NoUploadDomain;
use App\Http\Controllers\Controller;
use App\Models\ImageUploadKey;
use App\Models\Upload;
use App\Services\Domains;
use App\Services\UploadService;
use App\Services\UploadStorage;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class UploadApiController extends Controller
{
    public function __construct(
        private readonly UploadService $uploads,
        private readonly UploadStorage $storage,
        private readonly Domains $domains,
    ) {}

    #[BodyParameter('upload_key', 'Secret upload key from your account.', required: true, type: 'string')]
    #[BodyParameter('file', 'Image, WebM or MP4 video file to upload. GIFs, WebM and MP4 videos are kept as-is; all other formats are re-encoded as PNG.', required: true)]
    #[BodyParameter('domain', 'Optional custom domain (a verified one of this instance) to serve the file from. Without it, the file is served from the domain the request was sent to; a request to the app\'s own base URL uses the account\'s default domain, if one is set.', required: false, type: 'string')]
    #[ApiResponse(status: 200, type: 'array{id: string, full: string, full_png: string|null, full_jpg: string|null, preview: string, delete_url: string}', description: 'URLs for the uploaded file and its preview thumbnail. full_png is null for GIF and video uploads. full_jpg is null for video uploads; preview is a frame of the video, or the full file URL when no frame could be taken. delete_url is a one-time-secret URL - send it an HTTP DELETE request (no body/auth needed) to permanently remove this file.')]
    #[ApiResponse(status: 400, type: 'array<string, list<string>>', description: 'Validation errors keyed by field name.')]
    #[ApiResponse(status: 401, description: 'Invalid or missing upload key.')]
    #[ApiResponse(status: 422, description: 'Uploading the file would exceed the account\'s storage quota, or no verified domain can serve it (no default domain is set on the account: set one in your account settings, send the request to one of the domains, or name it with `domain`), or the domain is flagged misconfigured because it stopped reaching this instance (uploads resume once it works again).')]
    public function upload(Request $request): JsonResponse
    {
        $rules = [
            'upload_key' => 'bail|required|string',
            'domain' => 'nullable|string',
            'file' => 'bail|required|mimes:'.UploadService::ALLOWED_MIMES,
        ];
        $validator = Validator::make($request->all(array_keys($rules)), $rules);
        if ($validator->fails()) {
            return response()->json($validator->messages(), 400);
        }
        $validated = $validator->valid();

        // Only root-level keys work here - a folder's key is only valid on POST /api/upload/{key}.
        $key = ImageUploadKey::whereNull('folder_id')->where('upload_key', $validated['upload_key'])->with('user')->first();
        if ($key === null) {
            abort(401);
        }

        // The `domain` parameter names one of the verified custom domains; without it the file belongs to the domain the request
        // came in on, so uploading to https://<domain>/api/upload keeps the URLs there. A request that names none (or none that
        // works), such as one to the APP_URL host, falls back to the account's default domain.
        $domainId = $this->domains->idForHost($validated['domain'] ?? null)
            ?? $this->domains->idForHost($request->getHost())
            ?? $this->domains->usableId($key->user->default_domain_id);

        return $this->handle($key, null, $validated['file'], $domainId);
    }

    #[PathParameter('key', 'Secret upload key from your account, or from one of your folders. Uploading to a folder\'s key automatically places the file in that folder - no other parameters are needed, just POST the file to this URL (similar to an AWS pre-signed URL).', type: 'string')]
    #[BodyParameter('file', 'Image, WebM or MP4 video file to upload. GIFs, WebM and MP4 videos are kept as-is; all other formats are re-encoded as PNG unless the target folder has conversion disabled.', required: true)]
    #[ApiResponse(status: 200, type: 'array{id: string, full: string, full_png: string|null, full_jpg: string|null, preview: string, delete_url: string}', description: 'URLs for the uploaded file and its preview thumbnail. full_png is null for GIF and video uploads and for uploads into a folder with conversion disabled. full_jpg is null when the target folder has conversion disabled or the file is a video. preview falls back to the full file URL when the target folder has thumbnails disabled or no thumbnail could be made. delete_url is a one-time-secret URL - send it an HTTP DELETE request (no body/auth needed) to permanently remove this file.')]
    #[ApiResponse(status: 400, type: 'array<string, list<string>>', description: 'Validation errors keyed by field name.')]
    #[ApiResponse(status: 401, description: 'Invalid or unrecognized key.')]
    #[ApiResponse(status: 422, description: 'Uploading the file would exceed the account\'s storage quota, or no verified domain can serve it (no default domain is set on the account: set one in your account settings, send the request to one of the domains, or name it with `domain`), or the domain is flagged misconfigured because it stopped reaching this instance (uploads resume once it works again).')]
    public function uploadByKey(Request $request, string $key): JsonResponse
    {
        $uploadKey = ImageUploadKey::where('upload_key', $key)->with('folder')->first();
        if ($uploadKey === null) {
            abort(401);
        }

        $validator = Validator::make($request->all(['file']), ['file' => 'bail|required|mimes:'.UploadService::ALLOWED_MIMES]);
        if ($validator->fails()) {
            return response()->json($validator->messages(), 400);
        }

        // A folder's key puts the file on the folder's domain; a root key on the domain the request came in on, or else the account's default
        $domainId = $this->domains->idForHost($request->getHost()) ?? $this->domains->usableId($uploadKey->user->default_domain_id);

        return $this->handle($uploadKey, $uploadKey->folder, $validator->valid()['file'], $domainId);
    }

    private function handle(ImageUploadKey $key, $folder, $file, ?string $domainId = null): JsonResponse
    {
        $user = $key->user;

        if (! $this->storage->ensureDirectory()) {
            return response()->json(['message' => 'Could not create upload directory'], 500);
        }
        if ($this->uploads->wouldExceedQuota($user, $file->getSize())) {
            return response()->json(['message' => $this->uploads->quotaMessage()], 422);
        }

        try {
            return response()->json($this->uploads->store($file, $user, $folder, $domainId));
        } catch (NoUploadDomain $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    #[PathParameter('deleteKey', 'The delete_url secret returned when the file was uploaded.', type: 'string')]
    #[ApiResponse(status: 200, description: 'The file was permanently deleted.')]
    #[ApiResponse(status: 404, description: 'No file found for this delete key (already deleted, or the key is invalid).')]
    #[ApiResponse(status: 423, description: 'The file is protected from deletion. Clear its protection in the uploads page before deleting it.')]
    public function deleteByKey(string $deleteKey): JsonResponse
    {
        $upload = Upload::where('delete_key', $deleteKey)->first();
        if ($upload === null) {
            abort(404);
        }
        if ($upload->is_protected) {
            return response()->json(['message' => 'This file is protected and cannot be deleted until its protection is cleared.'], 423);
        }

        $upload->deleteFiles();
        $upload->delete();

        return response()->json(['message' => 'File deleted.']);
    }
}
