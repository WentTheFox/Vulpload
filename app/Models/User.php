<?php

namespace App\Models;

use App\Models\Concerns\HasUuidKey;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;

/**
 * @property string $id
 * @property string $name
 * @property string $email
 * @property bool $is_admin
 * @property string $lang
 * @property string|null $two_factor_secret
 * @property CarbonInterface|null $two_factor_confirmed_at
 */
class User extends Authenticatable implements HasLocalePreference, PasskeyUser
{
    use HasUuidKey, Notifiable, PasskeyAuthenticatable;

    protected $fillable = ['name', 'email', 'password', 'lang', 'is_admin', 'default_domain_id'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_admin' => 'bool',
            'two_factor_secret' => 'encrypted',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Every account can upload from the start: it gets its root key right away
        static::created(function (User $user) {
            if (! $user->imageUploadKeys()->whereNull('folder_id')->exists()) {
                $key = new ImageUploadKey(['user_id' => $user->id]);
                $key->generateUploadKey();
                $key->save();
            }
        });
    }

    public function imageUploadKeys(): HasMany
    {
        return $this->hasMany(ImageUploadKey::class);
    }

    public function rootImageUploadKey(): HasOne
    {
        return $this->hasOne(ImageUploadKey::class)->whereNull('folder_id');
    }

    public function uploadFolders(): HasMany
    {
        return $this->hasMany(UploadFolder::class);
    }

    public function uploads(): HasMany
    {
        return $this->hasMany(Upload::class, 'uploaded_by', 'id');
    }

    /** The language of the mails sent to this account. */
    public function preferredLocale(): string
    {
        return $this->lang;
    }

    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }
}
