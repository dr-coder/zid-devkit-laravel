<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $dir }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('zid::zid.app_name') }}</title>
    @isset($ctx)<meta name="zid-context" content="{{ $ctx }}">@endisset
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@400;500;600&display=swap">
    <style>
        /* Close to Zid dashboard look (zidmui): neutral surfaces, 8px radius, purple primary. */
        :root { --primary:#7b4dff; --bg:#f7f7f9; --card:#fff; --text:#1f1d2b; --muted:#6b6880; --warn:#fff4e5; --warn-text:#8a5300; --danger:#fdecec; --danger-text:#9b1c1c; }
        * { box-sizing: border-box; }
        a { display:inline-block; min-height:24px; padding:4px 0; }
        body { margin:0; font-family:'IBM Plex Sans Arabic', system-ui, sans-serif; background:var(--bg); color:var(--text); }
        .wrap { max-width: 960px; margin: 0 auto; padding: 24px 16px; }
        .card { background:var(--card); border-radius:8px; padding:20px; box-shadow:0 1px 2px rgba(0,0,0,.06); margin-block-end:16px; }
        .muted { color:var(--muted); }
        .banner { border-radius:8px; padding:12px 16px; margin-block-end:16px; }
        .banner.warn { background:var(--warn); color:var(--warn-text); }
        .banner.danger { background:var(--danger); color:var(--danger-text); }
        h1 { font-size:20px; margin:0 0 4px; }
    </style>
</head>
<body>
<main class="wrap">
    @if ($store->subscription_status === 'warning')
        <div class="banner warn" role="status">{{ __('zid::zid.subscription.warning') }}</div>
    @elseif (in_array($store->subscription_status, ['suspended', 'expired', 'refunded'], true))
        <div class="banner danger" role="alert">{{ __('zid::zid.subscription.'.($store->subscription_status === 'refunded' ? 'expired' : $store->subscription_status)) }}</div>
    @endif

    <section class="card">
        <h1>{{ __('zid::zid.welcome', ['store' => $store->name]) }}</h1>
        <p class="muted">{{ __('zid::zid.connected') }}</p>
        @if ($store->plan_name)
            <p>{{ __('zid::zid.plan', ['plan' => $store->plan_name]) }}</p>
        @endif
    </section>

    <section class="card">
        <h2 style="font-size:16px;margin:0 0 6px">{{ __('zid::zid.support.title') }}</h2>
        @if (config('zid.support_url'))
            <a href="{{ config('zid.support_url') }}" target="_blank" rel="noopener">{{ __('zid::zid.support.link') }}</a>
        @else
            <p class="muted">{{ __('zid::zid.support.missing') }}</p>
        @endif
    </section>

    {{-- PDPL data portability: the merchant downloads what the app holds about the store (a new tab: downloads can be blocked inside the iframe). --}}
    @isset($ctx)
        <section class="card">
            <a href="{{ route('zid.embedded.export', ['_ctx' => $ctx]) }}" target="_blank" rel="noopener noreferrer">{{ __('zid::zid.export') }}</a>
        </section>
    @endisset

    {{-- Your app UI goes here. For a React UI use @zidsa/zidmui to match the Zid dashboard.
         Forms: <input type="hidden" name="_ctx" value="{{ $ctx ?? '' }}">
         fetch(): headers: {'X-Zid-Context': document.querySelector('meta[name=zid-context]').content} --}}
</main>
</body>
</html>
