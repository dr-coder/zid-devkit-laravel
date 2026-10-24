<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('zid::zid.install_failed.title') }}</title>
    <style>
        body { margin:0; font-family: system-ui, 'IBM Plex Sans Arabic', sans-serif; background:#f7f7f9; color:#1f1d2b; }
        .card { max-width:520px; margin:64px auto; background:#fff; border-radius:8px; padding:24px; box-shadow:0 1px 2px rgba(0,0,0,.06); }
    </style>
</head>
<body>
<div class="card">
    <h1>{{ __('zid::zid.install_failed.title') }}</h1>
    <p>{{ __('zid::zid.install_failed.body') }}</p>
</div>
</body>
</html>
