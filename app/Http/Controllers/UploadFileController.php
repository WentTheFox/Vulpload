<?php

namespace App\Http\Controllers;

use App\Models\Upload;
use App\Services\Domains;
use App\Services\UploadStorage;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\MimeTypes;

/**
 * Answers a request for a file in the uploads folder (`/{name}.{ext}`, on any host). The web server does not hand these out by
 * itself: it asks this first, and serves the file from disk when the answer is an X-Accel-Redirect (see docker/nginx.conf).
 *
 * A file Vulpload stored (an upload, its JPEG copy or its thumbnail) is answered only on the domain it belongs to
 * (Upload::effectiveDomainId), so no other domain can show it. A file that is in the folder but that no upload owns (put
 * there by hand) is not managed by anything and stays available on every host.
 */
class UploadFileController extends Controller
{
    public function __construct(private readonly UploadStorage $storage, private readonly Domains $domains) {}

    public function __invoke(Request $request, string $file): Response
    {
        abort_unless($this->storage->exists($file), 404);

        $upload = $this->owner($file);
        abort_if($upload !== null && ! $this->domains->servesFrom($upload->effectiveDomainId(), $request->getHost()), 404);

        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));

        // Only headers: the body comes from the web server. It keeps Content-Type and Cache-Control as given here (they are
        // set explicitly, since PHP would add its own text/html), and adds the nosniff and sandbox headers of its own.
        return response('', 200, [
            'X-Accel-Redirect' => '/_uploads/'.rawurlencode($file),
            'Content-Type' => MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? 'application/octet-stream',
            // As before: browsers keep the immutable name for a year, shared caches (a CDN) for an hour, so a deleted or moved file does not outlive that there
            'Cache-Control' => 'public, max-age=31536000, s-maxage=3600, immutable',
        ]);
    }

    /** The upload this stored name belongs to: `{filename}.{ext}`, `{filename}.jpg` or `{filename}p.png`; null for a file no upload has. */
    private function owner(string $file): ?Upload
    {
        $base = pathinfo($file, PATHINFO_FILENAME);
        $candidates = array_values(array_unique([$base, preg_replace('/p$/', '', $base)]));

        return Upload::whereIn('filename', $candidates)->with('folder', 'uploader')->get()
            ->first(fn (Upload $u) => in_array($file, $u->getFilenames(), true));
    }
}
