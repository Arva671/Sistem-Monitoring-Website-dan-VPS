<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Masuk — Ardata Monitor</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('ardata.svg') }}" />
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@400..800&family=JetBrains+Mono:wght@400;500;600&display=swap"
        rel="stylesheet"
    />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body style="min-height: 100dvh; display: grid; place-items: center; padding: 20px;">
    <main class="panel" style="width: min(410px, 100%); padding: 24px 22px; display: grid; gap: 16px;">
        <div style="display: flex; align-items: center; gap: 11px;">
            <span class="brand-symbol">
                <x-ardata-logo :width="36" :height="34" />
            </span>
            <div>
                <h1 style="font-size: 18px; font-weight: 800; letter-spacing: -0.5px; color: var(--brand);">Ardata Monitor</h1>
                <p style="font-size: 12px; color: var(--muted);">Masuk ke Dashboard Monitoring PT Ardata Media</p>
            </div>
        </div>

        @if(session('success'))
            <div class="badge tone-ok" style="padding: 9px 11px; font-size: 12px;">{{ session('success') }}</div>
        @endif

        @if($errors->any())
            <div class="form-error">{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ route('login.attempt') }}" style="display: grid; gap: 12px;">
            @csrf

            <label class="field">
                <span>Email</span>
                <input
                    type="email"
                    name="email"
                    value="{{ old('email') }}"
                    required
                    autofocus
                    autocomplete="email"
                    placeholder="admin@ardatamedia.com"
                />
            </label>

            <label class="field">
                <span>Kata Sandi</span>
                <input
                    type="password"
                    name="password"
                    required
                    autocomplete="current-password"
                    placeholder="••••••••"
                />
            </label>

            <label style="display: inline-flex; align-items: center; gap: 8px; font-size: 12px; color: var(--body); cursor: pointer;">
                <input type="checkbox" name="remember" value="1" style="accent-color: var(--brand);" @checked(old('remember')) />
                <span>Ingat sesi saya</span>
            </label>

            <button type="submit" class="button button-primary" style="width: 100%; min-height: 38px;">
                Masuk ke Dashboard
            </button>
        </form>

        <div style="text-align: center; border-top: 1px solid var(--line-soft); padding-top: 12px;">
            <a href="{{ route('dashboard') }}" class="text-link">Kembali ke Dashboard Overview &rarr;</a>
        </div>
    </main>
</body>
</html>

