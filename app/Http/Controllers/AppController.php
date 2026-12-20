<?php

namespace App\Http\Controllers;

use App\Services\Domains;
use App\Services\UploadStorage;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/** The Vue single-page app shell and the health check. */
class AppController extends Controller
{
    public function shell(Domains $domains)
    {
        $user = Auth::user();

        return view('app', ['boot' => [
            'app_name' => config('app.name'),
            'user' => ['name' => $user->name, 'email' => $user->email, 'lang' => $user->lang, 'is_admin' => $user->is_admin],
            'root_key' => $user->rootImageUploadKey()->value('upload_key'),
            'max_file_bytes' => UploadStorage::maxFileBytes(),
            'default_domain' => $domains->appHost(),
            'domains' => collect($domains->verified())->map(fn ($host, $id) => ['id' => $id, 'host' => $host, 'misconfigured' => $domains->blocksUploads($id)])->values(),
            'languages' => config('vulpload.languages'),
            'api_docs_url' => url('/docs/api'),
            'locale' => app()->getLocale(),
            'messages' => trans('ui'),
        ]]);
    }

    public function health()
    {
        try {
            DB::select('select 1');
            if (config('cache.default') === 'redis' || config('session.driver') === 'redis') {
                Redis::ping();
            }
        } catch (\Throwable) {
            return response('unavailable', 503)->header('Content-Type', 'text/plain');
        }

        return response('ok')->header('Content-Type', 'text/plain');
    }
}
