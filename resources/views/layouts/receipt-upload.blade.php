<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <meta name="theme-color" content="#052F60">
    <title>Comprobante de entrega · Tu Doctor en Casa</title>
    <link rel="icon" href="{{ asset('image/ico_Android_IOS.png') }}">
    @livewireStyles
    <style>
        :root {
            --brand: #052F60;
            --accent: #2563eb;
            --bg: #eef2f7;
            --card: #ffffff;
            --text: #0f172a;
            --muted: #64748b;
            --border: #e2e8f0;
            --ok: #16a34a;
            --ok-bg: #dcfce7;
            --warn: #b45309;
            --warn-bg: #fef3c7;
            --err: #b91c1c;
            --err-bg: #fee2e2;
        }

        @media (prefers-color-scheme: dark) {
            :root {
                --bg: #0b1220;
                --card: #111a2e;
                --text: #e2e8f0;
                --muted: #94a3b8;
                --border: #1f2a44;
                --ok-bg: rgba(22, 163, 74, .18);
                --warn-bg: rgba(180, 83, 9, .2);
                --err-bg: rgba(185, 28, 28, .2);
            }
        }

        [x-cloak] { display: none !important; }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; background: var(--bg); color: var(--text); font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; -webkit-text-size-adjust: 100%; }
        .shell { max-width: 640px; margin: 0 auto; padding: max(16px, env(safe-area-inset-top)) 16px max(24px, env(safe-area-inset-bottom)); }
        .brand { display: flex; align-items: center; gap: 10px; padding: 6px 2px 14px; }
        .brand img { height: 34px; }
        .brand span { font-weight: 700; color: var(--brand); font-size: 15px; }
        @media (prefers-color-scheme: dark) { .brand span { color: #93c5fd; } }
        .card { background: var(--card); border: 1px solid var(--border); border-radius: 20px; padding: 18px; box-shadow: 0 10px 30px -18px rgba(15, 23, 42, .35); margin-bottom: 14px; }
        h1 { font-size: 21px; line-height: 1.25; margin: 0 0 6px; }
        .muted { color: var(--muted); font-size: 14px; line-height: 1.45; margin: 0; }
        .meta { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-top: 12px; }
        .meta div { background: var(--bg); border-radius: 12px; padding: 8px 10px; font-size: 13px; }
        .meta b { display: block; font-size: 11px; color: var(--muted); font-weight: 600; text-transform: uppercase; letter-spacing: .03em; }
        .step { display: flex; align-items: center; gap: 8px; font-weight: 700; font-size: 15px; margin: 0 0 10px; }
        .step i { font-style: normal; background: var(--accent); color: #fff; width: 24px; height: 24px; border-radius: 999px; display: inline-flex; align-items: center; justify-content: center; font-size: 13px; }
        .med { display: flex; align-items: center; gap: 12px; padding: 12px; border: 1.5px solid var(--border); border-radius: 14px; margin-bottom: 8px; cursor: pointer; min-height: 56px; }
        .med input { width: 24px; height: 24px; accent-color: var(--accent); flex-shrink: 0; }
        .med.checked { border-color: var(--accent); background: rgba(37, 99, 235, .06); }
        .med .name { font-weight: 600; font-size: 15px; }
        .med .qty { color: var(--muted); font-size: 13px; }
        .med.done { cursor: default; opacity: .75; }
        .badge { margin-left: auto; font-size: 12px; font-weight: 700; padding: 4px 10px; border-radius: 999px; white-space: nowrap; }
        .badge.ok { background: var(--ok-bg); color: var(--ok); }
        .badge.closed { background: var(--bg); color: var(--muted); }
        .btn { display: flex; width: 100%; align-items: center; justify-content: center; gap: 10px; border: 0; border-radius: 16px; font-size: 17px; font-weight: 700; padding: 17px 18px; cursor: pointer; text-decoration: none; min-height: 58px; -webkit-tap-highlight-color: transparent; }
        .btn:active { transform: scale(.985); }
        .btn-primary { background: var(--accent); color: #fff; }
        .btn-camera { background: var(--brand); color: #fff; font-size: 19px; min-height: 72px; }
        .btn-light { background: var(--bg); color: var(--text); border: 1.5px solid var(--border); }
        .btn-ok { background: var(--ok); color: #fff; }
        .btn[disabled] { opacity: .55; cursor: not-allowed; }
        .row { display: grid; gap: 10px; }
        .preview { position: relative; border-radius: 16px; overflow: hidden; border: 1px solid var(--border); background: var(--bg); }
        .preview img { display: block; width: 100%; max-height: 420px; object-fit: contain; }
        .file-chip { display: flex; align-items: center; gap: 10px; padding: 14px; font-weight: 600; }
        .progress { height: 10px; background: var(--bg); border-radius: 999px; overflow: hidden; }
        .progress > div { height: 100%; background: var(--accent); transition: width .2s; }
        .alert { border-radius: 14px; padding: 12px 14px; font-size: 14px; line-height: 1.45; margin-bottom: 12px; }
        .alert.err { background: var(--err-bg); color: var(--err); }
        .alert.warn { background: var(--warn-bg); color: var(--warn); }
        .hero { text-align: center; padding: 26px 18px; }
        .hero .icon { width: 86px; height: 86px; border-radius: 999px; display: inline-flex; align-items: center; justify-content: center; font-size: 46px; margin-bottom: 12px; }
        .hero .icon.ok { background: var(--ok-bg); color: var(--ok); animation: pop .45s ease-out; }
        .hero .icon.warn { background: var(--warn-bg); color: var(--warn); }
        .hero .icon.err { background: var(--err-bg); color: var(--err); }
        .hero h1 { font-size: 24px; }
        .list { text-align: left; margin: 14px 0 0; padding: 0; list-style: none; }
        .list li { padding: 8px 0; border-top: 1px solid var(--border); font-size: 14px; }
        .hidden-input { position: absolute; width: 1px; height: 1px; opacity: 0; pointer-events: none; }
        .foot { text-align: center; color: var(--muted); font-size: 12px; margin-top: 16px; }
        @keyframes pop { 0% { transform: scale(.4); opacity: 0; } 70% { transform: scale(1.08); } 100% { transform: scale(1); opacity: 1; } }
        @media (min-width: 768px) { .shell { padding-top: 32px; } h1 { font-size: 24px; } }
    </style>
</head>
<body>
    <main class="shell">
        <div class="brand">
            <img src="{{ asset('image/logoNewTDG.png') }}" alt="Tu Doctor en Casa">
            <span>Comprobante de entrega</span>
        </div>
        {{ $slot }}
        <p class="foot">Link seguro y personal. No lo comparta. · Tu Doctor en Casa</p>
    </main>
    @livewireScripts
</body>
</html>
