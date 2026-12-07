<!DOCTYPE html>
{{--
    Pantalla de mantenimiento (503) de Finisher Legacy.
    Autocontenida: no usa Vite ni el bundle, para que funcione mientras se
    despliega (`php artisan down --render="errors::503" --refresh=60`).
    Identidad: papel cálido, tinta y oro; el Tag octagonal y la onda NFC.
--}}
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#F8F7F3">
    <title>Volvemos en un momento · Finisher Legacy</title>
    <link rel="icon" href="/favicon.ico">
    <style>
        :root {
            --paper: #F8F7F3;
            --ink: #171714;
            --stone: #6B675E;
            --line: #E4DFD3;
            --gold: #C9A45C;
            --gold-soft: #E6D1B5;
            --gold-ink: #85662B;
            --serif: "Fraunces", "Iowan Old Style", "Palatino Linotype", Georgia, serif;
            --sans: "Instrument Sans", "Segoe UI", system-ui, -apple-system, sans-serif;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        html, body { height: 100%; }
        body {
            background: var(--paper);
            color: var(--ink);
            font-family: var(--sans);
            -webkit-font-smoothing: antialiased;
            overflow: hidden;
            display: grid;
            place-items: center;
            padding: max(24px, env(safe-area-inset-top)) 24px max(24px, env(safe-area-inset-bottom));
        }

        /* Luz cálida que respira detrás de todo. */
        .glow {
            position: fixed; inset: -20%;
            background:
                radial-gradient(40% 35% at 50% 38%, rgba(201,164,92,.18), transparent 70%),
                radial-gradient(30% 30% at 20% 80%, rgba(230,209,181,.35), transparent 70%),
                radial-gradient(30% 30% at 85% 15%, rgba(230,209,181,.30), transparent 70%);
            animation: breathe 9s ease-in-out infinite;
            pointer-events: none;
        }
        /* Grano de papel. */
        .grain {
            position: fixed; inset: 0; pointer-events: none; opacity: .35; mix-blend-mode: multiply;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='160' height='160'%3E%3Cfilter id='n'%3E%3CfeTurbulence baseFrequency='.85' numOctaves='2' stitchTiles='stitch'/%3E%3CfeColorMatrix values='0 0 0 0 .45 0 0 0 0 .4 0 0 0 0 .3 0 0 0 .08 0'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E");
        }
        /* Líneas de meta que cruzan en diagonal, como las franjas del Tag. */
        .lanes { position: fixed; inset: 0; pointer-events: none; overflow: hidden; }
        .lanes span {
            position: absolute; left: -40%; width: 180%; height: 1px;
            background: linear-gradient(90deg, transparent, var(--gold) 45%, var(--gold-soft) 55%, transparent);
            opacity: .35; transform: rotate(-18deg);
            animation: lane 7s linear infinite;
        }
        .lanes span:nth-child(1) { top: 22%; animation-delay: -1s; }
        .lanes span:nth-child(2) { top: 58%; animation-delay: -3.5s; opacity: .22; }
        .lanes span:nth-child(3) { top: 86%; animation-delay: -5.5s; opacity: .28; }

        main {
            position: relative; z-index: 1;
            width: min(560px, 100%);
            text-align: center;
            display: flex; flex-direction: column; align-items: center;
        }

        /* El Tag: octágono que se dibuja, con la onda NFC latiendo. */
        .tag { position: relative; width: 132px; height: 214px; margin-bottom: 36px; animation: float 6s ease-in-out infinite; }
        .tag > svg:not(.nfc) { position: absolute; inset: 0; width: 100%; height: 100%; overflow: visible; }
        .tag .body { fill: #121211; }
        .tag .rim {
            fill: none; stroke: url(#rim); stroke-width: 3;
            stroke-dasharray: 640; stroke-dashoffset: 640;
            animation: draw 2.4s cubic-bezier(.65,0,.35,1) .2s forwards;
        }
        .tag .weave { opacity: .5; }
        .tag .slot { fill: var(--paper); }
        .tag .strap { fill: #1f1f1d; }
        .tag .mono { position: absolute; left: 50%; top: 58px; width: 80px; transform: translateX(-50%); filter: drop-shadow(0 1px 1px rgba(0,0,0,.5)); }
        .tag .shine {
            position: absolute; inset: 0; pointer-events: none;
            clip-path: polygon(16.7% 0.9%, 83.3% 0.9%, 98.5% 10.3%, 98.5% 89.7%, 83.3% 99.1%, 16.7% 99.1%, 1.5% 89.7%, 1.5% 10.3%);
            background: linear-gradient(105deg, transparent 35%, rgba(255,246,230,.28) 48%, rgba(255,246,230,.05) 56%, transparent 62%);
            background-size: 300% 100%;
            animation: sheen 4.5s ease-in-out infinite 1.4s;
        }
        .tag .nfc { position: absolute; left: 50%; bottom: 20px; transform: translateX(-50%); width: 26px; height: 26px; }
        .tag .nfc path { fill: none; stroke: var(--gold); stroke-width: 2; stroke-linecap: round; opacity: .15; animation: wave 2.4s ease-in-out infinite; }
        .tag .nfc path:nth-child(2) { animation-delay: .25s; }
        .tag .nfc path:nth-child(3) { animation-delay: .5s; }
        .tag .shadow {
            position: absolute; left: 50%; bottom: -26px; width: 96px; height: 12px; transform: translateX(-50%);
            background: radial-gradient(closest-side, rgba(23,23,20,.22), transparent);
            animation: shadow 6s ease-in-out infinite;
        }

        .eyebrow {
            font-size: 11px; letter-spacing: .32em; text-transform: uppercase;
            color: var(--gold-ink); font-weight: 600; margin-bottom: 18px;
            opacity: 0; animation: rise .9s ease forwards .5s;
        }
        h1 {
            font-family: var(--serif); font-weight: 500;
            font-size: clamp(32px, 7vw, 48px); line-height: 1.08; letter-spacing: -.01em;
            opacity: 0; animation: rise .9s ease forwards .65s;
        }
        h1 em { font-style: italic; color: var(--gold-ink); }
        p.lead {
            margin-top: 16px; max-width: 420px; font-size: 16px; line-height: 1.6; color: var(--stone);
            opacity: 0; animation: rise .9s ease forwards .8s;
        }

        /* Barra de progreso indeterminada: un corredor dorado en la pista. */
        .track {
            margin-top: 32px; width: min(280px, 80%); height: 2px; border-radius: 2px;
            background: var(--line); position: relative; overflow: hidden;
            opacity: 0; animation: rise .9s ease forwards .95s;
        }
        .track::after {
            content: ""; position: absolute; top: 0; left: 0; height: 100%; width: 34%;
            background: linear-gradient(90deg, transparent, var(--gold), var(--gold-soft));
            border-radius: 2px; animation: run 1.9s cubic-bezier(.45,0,.2,1) infinite;
        }
        .meta {
            margin-top: 18px; font-size: 12px; color: var(--stone); letter-spacing: .02em;
            opacity: 0; animation: rise .9s ease forwards 1.1s;
        }
        .meta button {
            margin-left: 6px; font: inherit; color: var(--ink); background: none; border: 0;
            border-bottom: 1px solid var(--gold); padding: 0 0 1px; cursor: pointer;
        }
        .meta button:focus-visible { outline: 2px solid var(--gold); outline-offset: 3px; border-radius: 2px; }
        .en { margin-top: 28px; font-size: 12px; color: #9a958a; font-style: italic; opacity: 0; animation: rise .9s ease forwards 1.25s; }

        footer {
            position: fixed; bottom: max(20px, env(safe-area-inset-bottom)); left: 0; right: 0;
            text-align: center; font-size: 10px; letter-spacing: .38em; text-transform: uppercase; color: #9a958a;
        }

        @keyframes draw { to { stroke-dashoffset: 0; } }
        @keyframes float { 0%,100% { transform: translateY(0) rotate(-2deg); } 50% { transform: translateY(-10px) rotate(2deg); } }
        @keyframes shadow { 0%,100% { transform: translateX(-50%) scale(1); opacity: 1; } 50% { transform: translateX(-50%) scale(.82); opacity: .6; } }
        @keyframes sheen { 0% { background-position: 100% 0; } 60%,100% { background-position: 0 0; } }
        @keyframes wave { 0%,100% { opacity: .15; } 40% { opacity: 1; } }
        @keyframes rise { from { opacity: 0; transform: translateY(12px); } to { opacity: 1; transform: none; } }
        @keyframes run { from { transform: translateX(-110%); } to { transform: translateX(310%); } }
        @keyframes lane { from { transform: translateX(-30%) rotate(-18deg); } to { transform: translateX(30%) rotate(-18deg); } }
        @keyframes breathe { 0%,100% { opacity: .85; transform: scale(1); } 50% { opacity: 1; transform: scale(1.04); } }

        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after { animation-duration: .01ms !important; animation-iteration-count: 1 !important; animation-delay: 0s !important; }
            .tag .rim { stroke-dashoffset: 0; }
            .tag .nfc path { opacity: 1; }
        }
    </style>
</head>
<body>
    <div class="glow" aria-hidden="true"></div>
    <div class="grain" aria-hidden="true"></div>
    <div class="lanes" aria-hidden="true"><span></span><span></span><span></span></div>

    <main>
        <div class="tag" aria-hidden="true">
            <svg viewBox="0 0 132 214">
                <defs>
                    <linearGradient id="rim" x1="0" y1="0" x2="1" y2="1">
                        <stop offset="0" stop-color="#b98f4c"/>
                        <stop offset=".45" stop-color="#f3e2c3"/>
                        <stop offset=".55" stop-color="#d9b27a"/>
                        <stop offset="1" stop-color="#9c7438"/>
                    </linearGradient>
                    <pattern id="weave" width="6" height="6" patternUnits="userSpaceOnUse" patternTransform="rotate(45)">
                        <rect width="3" height="6" fill="#1c1c1a"/>
                    </pattern>
                    <clipPath id="face"><path d="M22 2 H110 L130 22 V192 L110 212 H22 L2 192 V22 Z"/></clipPath>
                </defs>
                <rect class="strap" x="50" y="-46" width="32" height="68" rx="2"/>
                <path class="body" d="M22 2 H110 L130 22 V192 L110 212 H22 L2 192 V22 Z"/>
                <g clip-path="url(#face)">
                    <rect class="weave" width="132" height="214" fill="url(#weave)"/>
                    <path d="M2 150 L130 112 L130 122 L2 160 Z" fill="#C9A45C" opacity=".75"/>
                </g>
                <rect class="slot" x="46" y="12" width="40" height="11" rx="5.5"/>
                <path class="rim" d="M22 2 H110 L130 22 V192 L110 212 H22 L2 192 V22 Z"/>
            </svg>
            <div class="shine"></div>
            <img class="mono" src="{{ asset('images/brand/logo/fl-monograma.png') }}" alt="" width="80" height="36">
            <svg class="nfc" viewBox="0 0 26 26">
                <path d="M8 9 a6 6 0 0 1 0 8"/>
                <path d="M12 6 a10 10 0 0 1 0 14"/>
                <path d="M16 3 a14 14 0 0 1 0 20"/>
            </svg>
            <div class="shadow"></div>
        </div>

        <div class="eyebrow">Finisher Legacy</div>
        <h1>Estamos afinando<br>la <em>línea de meta</em>.</h1>
        <p class="lead">Hacemos mejoras para que tus recuerdos se vean y se sientan mejor. Volvemos en unos minutos; tus datos y tus historias están a salvo.</p>

        <div class="track" role="progressbar" aria-label="Mantenimiento en curso"></div>
        <p class="meta">Esta página se actualiza sola. <button type="button" onclick="location.reload()">Reintentar ahora</button></p>
        <p class="en">We're making a few improvements. We'll be right back.</p>
    </main>

    <footer>Make it last</footer>
</body>
</html>
