<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in — {{ config('app.name') }}</title>
    @if ($showTurnstile)
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
    @endif
</head>
<body>
    <main>
        <h1>{{ config('app.name') }} sign in</h1>
        <form method="post" action="{{ route('identity.login') }}">
            @csrf
            <div>
                <label for="email">Email</label>
                <input id="email" type="email" name="email" value="{{ old('email') }}" autocomplete="username" required autofocus>
            </div>
            <div>
                <label for="password">Password</label>
                <input id="password" type="password" name="password" autocomplete="current-password" required>
            </div>
            @if ($showTurnstile)
                <div>
                    <div class="cf-turnstile" data-sitekey="{{ $turnstileSiteKey }}" data-action="crm_login"></div>
                    @error('cf-turnstile-response')
                        <p role="alert">{{ $message }}</p>
                    @enderror
                </div>
            @endif
            @error('email')
                <p role="alert">{{ $message }}</p>
            @enderror
            <button type="submit">Sign in</button>
        </form>
    </main>
</body>
</html>
