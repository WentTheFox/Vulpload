<?php

namespace App\Console\Commands;

use App\Models\Domain;
use App\Support\BlindIndex;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Moves the accounts, folders, keys and upload records of an earlier deployment into this one, keeping every id, key
 * and file name so existing image URLs, share links and the upload API keep working. The source database is only ever
 * read. Safe to run again (rows are matched by id), which is what the delta import before the cutover relies on.
 * Encrypted values (share tokens, 2FA secrets) are decrypted with the old APP_KEY and encrypted/indexed with this one.
 */
class ImportLegacy extends Command
{
    protected $signature = 'vulpload:import
        {--connection=import : Name of the (read-only) source database connection}
        {--old-app-key= : APP_KEY of the source application (base64:...), or set IMPORT_OLD_APP_KEY}
        {--secondary-domain= : Host the source served its secondary-domain folders and files from (its files lived on i.<host>); it becomes the verified domain i.<host> here, with <host> as an alias}
        {--dry-run : Do everything, then roll the changes back and just report}';

    protected $description = 'Import accounts, folders, upload keys and uploads from an earlier deployment';

    public function handle(): int
    {
        $source = DB::connection($this->option('connection'));
        $oldKey = $this->option('old-app-key') ?: env('IMPORT_OLD_APP_KEY');
        if (! $oldKey) {
            $this->error('The source APP_KEY is required to re-encrypt share tokens and 2FA secrets.');

            return self::FAILURE;
        }
        $oldKeyBytes = base64_decode(Str::after($oldKey, 'base64:'));
        $decrypter = new Encrypter($oldKeyBytes, config('app.cipher'));

        $secondaryHost = strtolower(trim((string) $this->option('secondary-domain')));
        $secondaryId = null;
        $counts = ['users' => 0, 'folders' => 0, 'keys' => 0, 'uploads' => 0];
        $dry = (bool) $this->option('dry-run');

        DB::beginTransaction();
        try {
            $userIds = $source->table('uploads')->pluck('uploaded_by')
                ->merge($source->table('upload_folders')->pluck('user_id'))
                ->merge($source->table('image_upload_keys')->pluck('user_id'))
                ->unique()->values();

            $domainFor = function (bool $secondary) use ($secondaryHost, &$secondaryId): ?string {
                if (! $secondary) {
                    return null;
                }
                if ($secondaryHost === '') {
                    throw new \RuntimeException('The source has secondary-domain rows; pass --secondary-domain=<host>.');
                }

                return $secondaryId ??= $this->secondaryDomainId($secondaryHost);
            };

            foreach ($source->table('users')->whereIn('id', $userIds)->get() as $row) {
                $secret = $row->two_factor_secret ?? null;
                $this->upsert('users', $row->id, [
                    'name' => $row->name,
                    'email' => $row->email,
                    'password' => $row->password,
                    'is_admin' => ($row->role ?? 'user') === 'developer',
                    'lang' => in_array($row->lang ?? 'en', array_keys(config('vulpload.languages')), true) ? $row->lang : 'en',
                    'two_factor_secret' => $secret ? Crypt::encryptString($decrypter->decryptString($secret)) : null,
                    'two_factor_confirmed_at' => $secret ? ($row->two_factor_confirmed_at ?? null) : null,
                    'remember_token' => null,
                ]);
                $counts['users']++;
            }

            // Parents first, so the foreign key holds
            $folders = $source->table('upload_folders')->get()->keyBy('id');
            $done = [];
            $import = function ($folder) use (&$import, $folders, &$done, $decrypter, &$counts, $domainFor) {
                if (isset($done[$folder->id])) {
                    return;
                }
                if ($folder->parent_id && isset($folders[$folder->parent_id])) {
                    $import($folders[$folder->parent_id]);
                }
                $token = $folder->share_token ? $decrypter->decryptString($folder->share_token) : null;
                $this->upsert('upload_folders', $folder->id, [
                    'user_id' => $folder->user_id,
                    'parent_id' => $folder->parent_id,
                    'name' => $folder->name,
                    'disable_thumbnails' => (bool) $folder->disable_thumbnails,
                    'disable_conversion' => (bool) $folder->disable_conversion,
                    'protect_uploads' => (bool) ($folder->protect_uploads ?? false),
                    'domain_id' => $domainFor((bool) $folder->secondary_domain),
                    'share_token' => $token ? Crypt::encryptString($token) : null,
                    'share_token_index' => BlindIndex::make($token),
                    'share_expires_at' => $folder->share_expires_at,
                    'share_lang' => $folder->share_lang ?? 'en',
                ]);
                $done[$folder->id] = true;
                $counts['folders']++;
            };
            foreach ($folders as $folder) {
                $import($folder);
            }

            foreach ($source->table('image_upload_keys')->get() as $key) {
                $this->upsert('image_upload_keys', $key->id, [
                    'user_id' => $key->user_id,
                    'folder_id' => $key->folder_id,
                    'upload_key' => $key->upload_key,
                ]);
                $counts['keys']++;
            }

            foreach ($source->table('uploads')->orderBy('id')->cursor() as $upload) {
                $this->upsert('uploads', $upload->id, [
                    'uploaded_by' => $upload->uploaded_by,
                    'folder_id' => $upload->folder_id ?? null,
                    'orig_filename' => $upload->orig_filename,
                    'filename' => $upload->filename,
                    'delete_key' => $upload->delete_key ?? null,
                    'extension' => $upload->extension,
                    'mimetype' => $upload->mimetype,
                    'size' => $upload->size,
                    'additional_size' => $upload->additional_size ?? 0,
                    'uploaded_at' => $upload->uploaded_at,
                    'width' => $upload->width,
                    'height' => $upload->height,
                    'domain_id' => $domainFor((bool) ($upload->secondary_domain ?? false)),
                ]);
                $counts['uploads']++;
            }

            $dry ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Import failed, nothing was changed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->table(['Kind', 'Rows'], collect($counts)->map(fn ($n, $k) => [$k, $n])->values()->all());
        $this->info($dry ? 'Dry run: nothing was written.' : 'Import finished. Now copy the uploads volume and run upload:recalculate.');

        return self::SUCCESS;
    }

    /** The imported secondary domain: carried over as already verified (it was serving before), unless it exists. */
    private function secondaryDomainId(string $host): string
    {
        // The source served this domain's files on i.<host> and its pages on <host>: the domain here is the files host, and the old name stays an alias
        $serving = str_starts_with($host, 'i.') ? $host : 'i.'.$host;
        $existing = DB::table('domains')->where('host', $serving)->value('id');
        if ($existing !== null) {
            return $existing;
        }
        $id = (string) Str::uuid();
        DB::table('domains')->insert([
            'id' => $id, 'host' => $serving, 'aliases' => $serving === $host ? null : json_encode([$host]), 'verification_token' => Str::random(40),
            'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        Cache::forget(Domain::CACHE_KEY);

        return $id;
    }

    /** Inserts the row, or updates it when its id is already here; the id is always kept. */
    private function upsert(string $table, string $id, array $values): void
    {
        $now = now();
        $existing = DB::table($table)->where('id', $id)->exists();
        $timestamps = in_array($table, ['users', 'upload_folders', 'image_upload_keys'], true)
            ? ($existing ? ['updated_at' => $now] : ['created_at' => $now, 'updated_at' => $now])
            : [];

        if ($existing) {
            DB::table($table)->where('id', $id)->update($values + $timestamps);
        } else {
            DB::table($table)->insert(['id' => $id] + $values + $timestamps);
        }
    }
}
