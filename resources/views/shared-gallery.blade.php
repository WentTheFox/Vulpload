@php
    // Relative on purpose: the page may be served from the primary or the secondary domain (proxied), and the files must come from the same host (CSP is 'self')
    $base = '/s/'.$folder->share_token;
    $langQuery = request()->query('lang') ? '?lang='.$lang : '';
    $all = $sections->flatten();
@endphp
<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <meta name="referrer" content="no-referrer">
    <title>{{ $folder->name }}</title>
    @vite(['resources/js/share.ts'])
</head>
<body>
<main class="container py-4">
    <div class="d-flex justify-content-between align-items-start gap-3">
        <div>
            <h1 class="h3 mb-1">{{ $folder->name }}</h1>
            <div class="text-body-secondary">
                {{ trans_choice('shared.public-count', $all->count(), ['count' => $all->count(), 'size' => \App\Support\Format::bytes((int) $all->sum('size'))]) }}
                @if($expiresAt) · {{ __('shared.works-until', ['date' => $expiresAt]) }} @endif
            </div>
        </div>
        @include('partials.theme-toggle')
    </div>

    @if($all->isEmpty())
        <p class="mt-4 text-body-secondary">{{ __('shared.public-empty') }}</p>
    @else
        @if($all->count() > 1)
            <p class="mt-3"><a class="btn btn-primary" href="{{ $base.'/zip'.$langQuery }}">{{ __('shared.download-all') }}</a></p>
            {{-- The same options as the uploads page; plain links, so it works without scripts --}}
            <div class="d-flex align-items-center gap-2 flex-wrap mt-3">
                <strong>{{ __('shared.sorting') }}:</strong>
                <div class="btn-group" role="group">
                    @foreach(\App\Http\Controllers\PublicSharedFolderController::ORDERINGS as $field)
                        @foreach(['asc', 'desc'] as $dir)
                            @php $query = array_filter(['lang' => request()->query('lang') ? $lang : null, 'orderby' => "$field $dir"]); @endphp
                            <a href="{{ $base.'?'.http_build_query($query) }}" class="btn btn-sm btn-outline-secondary{{ $ordering === [$field, $dir] ? ' active' : '' }}"
                               @if($ordering === [$field, $dir]) aria-current="true" @endif>{{ __("shared.sort-$dir-$field") }}</a>
                        @endforeach
                    @endforeach
                </div>
            </div>
        @endif
        <div id="gallery"
             data-label-close="{{ __('shared.viewer-close') }}" data-label-prev="{{ __('shared.viewer-prev') }}"
             data-label-next="{{ __('shared.viewer-next') }}" data-label-download="{{ __('shared.viewer-download') }}"
             data-label-error="{{ __('shared.viewer-error') }}">
        @foreach($sections as $section => $uploads)
            @if($section !== '')<h2 class="h5 mt-4">{{ $section }}</h2>@endif
            <div class="row g-3 mt-0">
                @foreach($uploads as $upload)
                    @php
                        $name = \App\Http\Controllers\PublicSharedFolderController::downloadName($upload);
                        $url = $base.'/'.$upload->id;
                    @endphp
                    <div class="col-6 col-md-4 col-lg-3">
                        <div class="card h-100">
                            {{-- Opens the viewer when scripts run; otherwise the file itself opens in the browser --}}
                            <a class="gallery-item" href="{{ $url.'/view'.$langQuery }}" data-kind="{{ $upload->isVideo() ? 'video' : 'image' }}"
                               data-src="{{ $url.'/view'.$langQuery }}" data-download="{{ $url.$langQuery }}" data-name="{{ $name }}"
                               aria-label="{{ __('shared.viewer-open', ['name' => $name]) }}">
                                @if($upload->hasPreviewFile())
                                    <img class="card-img-top" src="{{ $url.'/thumb'.$langQuery }}" alt="" loading="lazy">
                                @else
                                    <span class="gallery-placeholder bg-body-secondary"></span>
                                @endif
                                @if($upload->isVideo())
                                    <span class="gallery-badge" title="{{ __('shared.viewer-video') }}"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16" aria-hidden="true"><path d="M0 5a2 2 0 0 1 2-2h7.5a2 2 0 0 1 1.983 1.738l3.11-1.382A1 1 0 0 1 16 4.269v7.462a1 1 0 0 1-1.406.913l-3.111-1.382A2 2 0 0 1 9.5 13H2a2 2 0 0 1-2-2z"/></svg></span>
                                @endif
                            </a>
                            <div class="card-body p-2 small">
                                <a href="{{ $url.$langQuery }}" download class="text-break d-block">{{ $name }}</a>
                                <span class="text-body-secondary">{{ \App\Support\Format::bytes($upload->size - $upload->additional_size) }}</span>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endforeach
        </div>
    @endif
</main>
</body>
</html>
