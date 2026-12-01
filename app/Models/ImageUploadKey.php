<?php

namespace App\Models;

use App\Models\Concerns\HasUuidKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $user_id
 * @property string|null $folder_id null for the account's root key
 * @property string $upload_key
 */
class ImageUploadKey extends Model
{
    use HasUuidKey;

    protected $fillable = ['user_id', 'folder_id', 'upload_key'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(UploadFolder::class, 'folder_id');
    }

    public function generateUploadKey(): void
    {
        // base64url (RFC 4648 §5): folder keys are used as a URL path segment (POST /api/upload/{key}),
        // where a raw base64 "/" would break routing.
        $this->upload_key = rtrim(strtr(base64_encode(random_bytes(40)), '+/', '-_'), '=');
    }

    public function isRoot(): bool
    {
        return $this->folder_id === null;
    }
}
