@php
    $t = fn (string $k) => __('zid::zid.admin.'.$k, [], $lang);
    $other = $lang === 'ar' ? 'en' : 'ar';
    $when = fn ($d) => $d ? $d->copy()->utc()->format('Y-m-d H:i').' UTC' : '—';
    $err24 = array_sum((array) $health['errors']['last_24h']);
@endphp
<!DOCTYPE html>
<html lang="{{ $lang }}" dir="{{ $lang === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $t('title') }}</title>
    @include('zid::admin-style')
</head>
<body>
<main>
    {{-- Unofficial owner console: store id/name and states only — never tokens, emails or webhook credentials. --}}
    <header>
        <div><h1>{{ $t('title') }}</h1><span class="tag">{{ $t('unofficial') }}</span></div>
        <div class="row">
            <a href="{{ route('zid.admin', ['lang' => $other]) }}">{{ $t('other') }}</a>
            <form class="inline" method="post" action="{{ route('zid.admin.logout') }}">
                @csrf
                <input type="hidden" name="lang" value="{{ $lang }}">
                <button type="submit">{{ $t('logout') }}</button>
            </form>
        </div>
    </header>

    <div class="cards">
        <div class="card"><div class="muted">{{ $t('active') }}</div><div class="num"><bdi>{{ $health['stores']['installed'] }}</bdi></div></div>
        <div class="card"><div class="muted">{{ $t('uninstalled') }}</div><div class="num"><bdi>{{ $health['stores']['uninstalled'] }}</bdi></div></div>
        <div class="card"><div class="muted">{{ $t('pending') }}</div><div class="num"><bdi>{{ $health['events']['pending'] }}</bdi></div></div>
        <div class="card"><div class="muted">{{ $t('failed') }}</div><div class="num"><bdi>{{ $health['events']['failed'] }}</bdi></div></div>
        <div class="card"><div class="muted">{{ $t('errors24') }}</div><div class="num"><bdi>{{ $err24 }}</bdi></div></div>
    </div>

    @if ($health['last_refresh_failure'])
        <section>
            <h2>{{ $t('last_refresh') }}</h2>
            <p class="err"><bdi dir="ltr">{{ $health['last_refresh_failure']['at'] }}</bdi> · {{ $health['last_refresh_failure']['store_id'] }} · {{ $health['last_refresh_failure']['message'] }}</p>
        </section>
    @endif

    <section>
        <h2>{{ $t('stores') }}</h2>
        <table>
            <thead><tr><th>{{ $t('store_id') }}</th><th>{{ $t('name') }}</th><th>{{ $t('status') }}</th><th>{{ $t('subscription') }}</th><th>{{ $t('installed') }}</th><th>{{ $t('removed') }}</th></tr></thead>
            <tbody>
            @forelse ($stores as $s)
                <tr>
                    <td><bdi>{{ $s->store_id }}</bdi></td>
                    <td>{{ $s->name }}</td>
                    <td>{{ $s->status }}</td>
                    <td>{{ collect([$s->subscription_status, $s->plan_name])->filter()->implode(' · ') ?: '—' }}</td>
                    <td><bdi dir="ltr">{{ $when($s->installed_at) }}</bdi></td>
                    <td><bdi dir="ltr">{{ $when($s->uninstalled_at) }}</bdi></td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">{{ $t('none') }}</td></tr>
            @endforelse
            </tbody>
        </table>
        @if ($page > 1)<a href="{{ route('zid.admin', ['lang' => $lang, 'page' => $page - 1]) }}">{{ $t('prev') }}</a>@endif
        @if ($more)<a href="{{ route('zid.admin', ['lang' => $lang, 'page' => $page + 1]) }}">{{ $t('next') }}</a>@endif
    </section>

    <section>
        <h2>{{ $t('backlog') }}</h2>
        <table>
            <thead><tr><th>#</th><th>{{ $t('event') }}</th><th>{{ $t('store_id') }}</th><th>{{ $t('status') }}</th><th>{{ $t('error') }}</th><th>{{ $t('received') }}</th></tr></thead>
            <tbody>
            @forelse ($backlog as $e)
                <tr>
                    <td>{{ $e->id }}</td><td><bdi dir="ltr">{{ $e->event }}</bdi></td><td>{{ $e->store_id ?? '—' }}</td><td>{{ $e->status }}</td>
                    <td><span class="err">{{ \Illuminate\Support\Str::limit((string) $e->error, 300) }}</span></td>
                    <td><bdi dir="ltr">{{ $when($e->created_at) }}</bdi></td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">{{ $t('none') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </section>

    <section>
        <h2>{{ $t('recent') }}</h2>
        <table>
            <thead><tr><th>{{ $t('at') }}</th><th>{{ $t('kind') }}</th><th>{{ $t('store_id') }}</th><th>{{ $t('status') }}</th><th>{{ $t('endpoint') }}</th><th>{{ $t('message') }}</th></tr></thead>
            <tbody>
            @forelse ($errors as $e)
                <tr>
                    <td><bdi dir="ltr">{{ $when($e->created_at) }}</bdi></td><td>{{ $e->kind }}</td><td>{{ $e->store_id ?? '—' }}</td><td>{{ $e->status ?? '—' }}</td>
                    <td><bdi dir="ltr">{{ $e->endpoint }}</bdi></td><td><span class="err">{{ \Illuminate\Support\Str::limit((string) $e->message, 300) }}</span></td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">{{ $t('none') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </section>
</main>
</body>
</html>
