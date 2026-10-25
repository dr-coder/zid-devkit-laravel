@php($other = $lang === 'ar' ? 'en' : 'ar')
<!DOCTYPE html>
<html lang="{{ $lang }}" dir="{{ $lang === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('zid::zid.admin.title', [], $lang) }}</title>
    @include('zid::admin-style')
</head>
<body>
<main>
    <div class="login card">
        <h1>{{ __('zid::zid.admin.title', [], $lang) }}</h1>
        <p class="tag">{{ __('zid::zid.admin.unofficial', [], $lang) }}</p>
        @if ($message)
            <p class="err" role="alert">{{ __('zid::zid.admin.'.$message, [], $lang) }}</p>
        @endif
        <form method="post" action="{{ route('zid.admin.login') }}">
            @csrf
            <input type="hidden" name="lang" value="{{ $lang }}">
            <label for="t">{{ __('zid::zid.admin.token', [], $lang) }}</label>
            <p><input id="t" name="token" type="password" autocomplete="current-password" required></p>
            <button type="submit">{{ __('zid::zid.admin.login', [], $lang) }}</button>
        </form>
        <p><a href="{{ route('zid.admin', ['lang' => $other]) }}">{{ __('zid::zid.admin.other', [], $lang) }}</a></p>
    </div>
</main>
</body>
</html>
