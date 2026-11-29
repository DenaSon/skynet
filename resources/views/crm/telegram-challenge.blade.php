<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>تأیید هویت — DenaGate</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px; background: #f5f7fa; color: #172033; font-family: Tahoma, sans-serif; }
        main { box-sizing: border-box; width: min(100%, 420px); padding: 32px; border: 1px solid #e2e8f0; border-radius: 16px; background: #fff; box-shadow: 0 12px 32px rgb(15 23 42 / 6%); }
        h1 { margin: 0 0 20px; font-size: 20px; }
        .error { margin: 0 0 16px; color: #b91c1c; }
        button { width: 100%; margin-top: 12px; padding: 12px 16px; border: 0; border-radius: 9px; background: #0f766e; color: #fff; font: inherit; cursor: pointer; }
        button.secondary { background: #e2e8f0; color: #334155; }
    </style>
</head>
<body>
<main>
    <h1>تأیید هویت تلگرام</h1>

    @if (session('telegram_auth_error'))
        <p class="error" role="alert">{{ session('telegram_auth_error') }}</p>
    @endif

    <form id="telegram-login-form" method="post" action="{{ route('crm.telegram.start') }}" rel="noopener">
        @csrf
        <button type="submit">ادامه با تلگرام</button>
        <button class="secondary" type="submit" formtarget="_blank">باز کردن در زبانه جدید</button>
    </form>

    <form method="post" action="{{ route('logout') }}">
        @csrf
        <button class="secondary" type="submit">خروج</button>
    </form>
</main>
<script>
    (() => {
        const statusUrl = @json(route('crm.telegram.status'));
        let checking = false;
        let redirecting = false;
        let interval;

        const checkStatus = async () => {
            if (checking || redirecting || document.visibilityState === 'hidden') return;

            checking = true;

            try {
                const response = await fetch(statusUrl, {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                    cache: 'no-store',
                });

                if (!response.ok) return;

                const status = await response.json();

                if (status.verified === true && typeof status.redirect === 'string') {
                    redirecting = true;
                    window.clearInterval(interval);
                    window.location.replace(status.redirect);
                }
            } catch {
                // A temporary network error is retried on the next check.
            } finally {
                checking = false;
            }
        };

        interval = window.setInterval(checkStatus, 2500);

        document.addEventListener('visibilitychange', checkStatus);
        window.addEventListener('pagehide', () => window.clearInterval(interval), { once: true });

        checkStatus();
    })();
</script>
</body>
</html>
