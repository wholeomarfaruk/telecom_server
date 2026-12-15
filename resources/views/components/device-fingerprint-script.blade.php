{{--
    Device tracking helper (App\Http\Middleware\DeviceTracker).
    1. Keeps the device cookie and localStorage in sync, so clearing one
       doesn't silently turn a returning visitor into a "new device".
    2. Sends screen size / density / timezone at most once a day.
--}}
@if (config('devices.enabled'))
<script>
    (function () {
        var COOKIE = @js(config('devices.cookie', 'device_fingerprint'));
        var TEN_YEARS = 60 * 60 * 24 * 365 * 10;
        var UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

        function readCookie(name) {
            var match = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]+)'));
            return match ? decodeURIComponent(match[1]) : null;
        }

        function writeCookie(name, value) {
            document.cookie = name + '=' + encodeURIComponent(value) + '; max-age=' + TEN_YEARS + '; path=/; SameSite=Lax'
                + (location.protocol === 'https:' ? '; Secure' : '');
        }

        var cookieValue = readCookie(COOKIE);
        var storedValue = null;
        try { storedValue = localStorage.getItem(COOKIE); } catch (e) {}

        if (cookieValue && UUID.test(cookieValue) && cookieValue !== storedValue) {
            try { localStorage.setItem(COOKIE, cookieValue); } catch (e) {}
        } else if (!cookieValue && storedValue && UUID.test(storedValue)) {
            writeCookie(COOKIE, storedValue);
        }

        var SIGNAL_KEY = 'device_signal_sent_at';
        var lastSent = 0;
        try { lastSent = parseInt(localStorage.getItem(SIGNAL_KEY) || '0', 10); } catch (e) {}

        if (Date.now() - lastSent > 24 * 60 * 60 * 1000 && window.fetch) {
            var payload = {
                screen_resolution: window.screen ? (window.screen.width + 'x' + window.screen.height) : null,
                screen_density: window.devicePixelRatio ? String(Math.round(window.devicePixelRatio * 100) / 100) : null,
                timezone: (window.Intl && Intl.DateTimeFormat) ? Intl.DateTimeFormat().resolvedOptions().timeZone : null,
            };

            fetch(@js(route('device-signal')), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': @js(csrf_token()),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(payload),
                keepalive: true,
            }).then(function (r) {
                if (r.ok) { try { localStorage.setItem(SIGNAL_KEY, String(Date.now())); } catch (e) {} }
            }).catch(function () {});
        }
    })();
</script>
@endif
