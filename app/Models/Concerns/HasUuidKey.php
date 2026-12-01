<?php

namespace App\Models\Concerns;

use Illuminate\Support\Str;

/**
 * UUID v4 primary keys. An id set beforehand is kept, which is what lets the importer preserve existing ids (and so
 * every URL and link built from them).
 */
trait HasUuidKey
{
    public function getIncrementing(): bool
    {
        return false;
    }

    public function getKeyType(): string
    {
        return 'string';
    }

    protected static function bootHasUuidKey(): void
    {
        static::creating(function ($model) {
            if (empty($model->{$model->getKeyName()})) {
                $model->{$model->getKeyName()} = (string) Str::uuid();
            }
        });
    }
}
