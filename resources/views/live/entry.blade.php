@php
    $demo = $demo ?? false;
    $configuredBot = config('telegram.sales.bot_username');
    $bot = is_string($configuredBot) ? ltrim(trim($configuredBot), '@') : '';
    $botUrl = config('telegram.sales.enabled') === true && preg_match('/\A[A-Za-z][A-Za-z0-9_]{4,31}\z/D', $bot) === 1 ? 'https://t.me/'.$bot : null;
@endphp
<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#F6F8FA">
    <link rel="preload" href="/fonts/vazirmatn-variable.woff2" as="font" type="font/woff2" crossorigin>
    <title>DenaGate | {{ $demo ? 'پیش‌نمایش نمایندگی' : 'پنل نمایندگی' }}</title>
    <meta name="referrer" content="no-referrer">
    <style>
        @font-face { font-family: Vazirmatn; src: url('/fonts/vazirmatn-variable.woff2') format('woff2'); font-weight: 100 900; font-display: swap; }
        body { margin: 0; min-height: 100dvh; display: grid; place-items: center; font: 15px/1.9 Vazirmatn, system-ui, sans-serif; background: #F6F8FA; color: #1B2935; }
        main { width: min(90vw, 440px); box-sizing: border-box; border: 1px solid #E7ECEF; border-radius: 28px; padding: 32px; background: #fff; text-align: center; box-shadow: 0 16px 48px rgba(14,34,44,.05); }
        h1 { font-size: 24px; margin: 0 0 10px; } p { color: #687887; margin: 8px 0; }
        .brand { display: flex; align-items: center; justify-content: center; gap: 10px; color: #087F73; font-weight: 800; letter-spacing: .2px; direction: ltr; }
        .brand img { display: block; width: 48px; height: 48px; border-radius: 14px; object-fit: contain; }
        .notice { padding: 12px; border-radius: 14px; margin-top: 20px; background: #EAF8F4; color: #087F73; }
        .notice[data-error] { background: #FFF6E8; color: #80551F; }
        .recovery-link { display: block; margin-top: 16px; padding: 12px; background: #087F73; color: #fff; border-radius: 12px; text-decoration: none; }
        [hidden] { display: none !important; }
    </style>
</head>
<body>
<main id="entry" data-demo="{{ $demo ? '1' : '0' }}" data-closed="{{ $demo && request()->query('closed') === '1' ? '1' : '0' }}">
    <div class="brand"><img src="/images/denagate-logo.png" alt="لوگوی دناگیت" width="48" height="48"> <span>DenaGate</span></div>
    <h1>{{ $demo ? 'پیش‌نمایش نمایندگی' : 'پنل نمایندگی' }}</h1>
    <p>ورود از طریق بات فروش دناگیت</p>
    <p class="notice" id="status" role="status">{{ $demo && request()->query('closed') === '1' ? 'پیش‌نمایش بسته شد.' : 'در حال ورود به پنل…' }}</p>
    <form id="telegram-login" method="POST" action="{{ route($demo ? 'denagate-live.demo.login' : 'denagate-live.telegram.login') }}">
        @csrf
        <input name="init_data" type="hidden" value="">
    </form>
    <div id="entry-recovery" hidden>
        <p>پنل را ببندید و برای تلاش مجدد، آن را از بات فروش باز کنید.</p>
        @if ($botUrl !== null)
            <a class="recovery-link" id="entry-return" href="{{ $botUrl }}" rel="noopener noreferrer">بازگشت به بات فروش</a>
        @endif
    </div>
    <noscript><p>برای ورود، جاوااسکریپت باید فعال باشد. پنل را از بات فروش دوباره باز کنید.</p></noscript>
</main>
<script>
    (function () {
        var entry = document.getElementById('entry');
        var status = document.getElementById('status');
        var recovery = document.getElementById('entry-recovery');
        var back = document.getElementById('entry-return');
        var form = document.getElementById('telegram-login');
        var demo = entry.getAttribute('data-demo') === '1';
        var closed = entry.getAttribute('data-closed') === '1';
        var submitted = false;
        var stopped = false;
        var deadline;
        var fallbackTimer;

        function telegramApp() {
            return window.Telegram && window.Telegram.WebApp;
        }

        // Read only the raw signed launch payload, never identity claims or stored
        // credentials. Decode the outer fragment exactly once; Laravel still
        // validates the complete original HMAC, timestamp and reseller role.
        function launchData() {
            var fields = window.location.hash.slice(1).split('&');
            var found = null;
            try {
                for (var i = 0; i < fields.length; i++) {
                    var pair = fields[i];
                    var equals = pair.indexOf('=');
                    if (equals < 0 || decodeURIComponent(pair.slice(0, equals)) !== 'tgWebAppData') {
                        continue;
                    }
                    if (found !== null) {
                        return '';
                    }
                    found = decodeURIComponent(pair.slice(equals + 1).replace(/\+/g, ' '));
                }
            } catch (error) {
                return '';
            }
            return found && found.length <= 8192 ? found : '';
        }

        var rawLaunchData = closed ? '' : launchData();

        function fail(message) {
            stopped = true;
            rawLaunchData = '';
            window.clearTimeout(deadline);
            window.clearTimeout(fallbackTimer);
            form.elements.init_data.value = '';
            status.textContent = message;
            status.setAttribute('data-error', '');
            recovery.hidden = false;
        }

        function notifyReady(app) {
            if (app && typeof app.ready === 'function') {
                try { app.ready(); } catch (error) { /* Native bridge is optional for auth. */ }
            }
        }

        function submit(raw) {
            if (closed || stopped || submitted || typeof raw !== 'string' || !raw || raw.length > 8192) {
                return false;
            }
            submitted = true;
            rawLaunchData = '';
            window.clearTimeout(fallbackTimer);
            notifyReady(telegramApp());
            status.textContent = 'در حال ورود به پنل…';
            form.elements.init_data.value = raw;
            try {
                if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit();
                } else {
                    form.submit();
                }
            } catch (error) {
                // A failed/uncertain submission must not be automatically replayed.
                fail('ورود به پنل انجام نشد. لطفاً دوباره از بات فروش وارد شوید.');
            }
            return true;
        }

        function sdkLoaded() {
            var app = telegramApp();
            if (closed) {
                if (app && app.platform !== 'unknown' && typeof app.close === 'function') {
                    try { app.close(); } catch (error) { /* Keep the closed page visible. */ }
                }
                return;
            }
            if (stopped || submitted) {
                return;
            }
            if (app && submit(app.initData)) {
                return;
            }
            if (!submit(rawLaunchData)) {
                fail(demo
                    ? 'برای مشاهده پیش‌نمایش، آن را از بات فروش دناگیت باز کنید.'
                    : 'برای ورود، پنل را از بات فروش دناگیت باز کنید.');
            }
        }

        if (back) {
            back.addEventListener('click', function (event) {
                var app = telegramApp();
                if (app && app.platform !== 'unknown' && typeof app.close === 'function') {
                    try {
                        app.close();
                        event.preventDefault();
                    } catch (error) { /* Keep the normal bot link as a fallback. */ }
                }
            });
        }

        if (!closed) {
            // This watchdog applies while the entry document remains active.
            // It never replays the POST or claims to cancel browser navigation.
            deadline = window.setTimeout(function () {
                fail('ورود به پنل بیش از حد طول کشید. اتصال اینترنت خود را بررسی کنید.');
            }, 15000);
            if (rawLaunchData) {
                fallbackTimer = window.setTimeout(function () {
                    submit(rawLaunchData);
                }, 2000);
            }
            window.addEventListener('pageshow', function (event) {
                if (event.persisted) {
                    fail('برای ورود مجدد، پنل را دوباره از بات فروش باز کنید.');
                }
            });
        }

        // Never block rendering or the watchdog on a third-party script.
        var sdk = document.createElement('script');
        sdk.src = 'https://telegram.org/js/telegram-web-app.js?64';
        sdk.async = true;
        sdk.onload = sdkLoaded;
        sdk.onerror = function () {
            if (!closed && !submitted && !stopped && !submit(rawLaunchData)) {
                fail('ارتباط با تلگرام برقرار نشد. اتصال اینترنت خود را بررسی کنید.');
            }
        };
        document.head.appendChild(sdk);
    })();
</script>
</body>
</html>
