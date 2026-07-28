{{-- API host landing. Not a product page: the mark, the name, and a way out. --}}
<!DOCTYPE html>
<html lang="az">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        <title>Fermachi API</title>
        <link rel="icon" href="data:image/svg+xml,{{ rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48"><rect width="48" height="48" rx="8" fill="#ffffff"/><rect x="5.5" y="5.5" width="11" height="11" rx="3" fill="#1f5d3b"/><rect x="18.5" y="5.5" width="11" height="11" rx="3" fill="#3e8f63"/><rect x="31.5" y="5.5" width="11" height="11" rx="3" fill="#f0c552"/><rect x="5.5" y="18.5" width="11" height="11" rx="3" fill="#143a25"/><rect x="18.5" y="18.5" width="11" height="11" rx="3" fill="#1f5d3b"/><rect x="5.5" y="31.5" width="11" height="11" rx="3" fill="#3e8f63"/></svg>') }}">
        <style>
            :root { color-scheme: light; }
            * { box-sizing: border-box; }
            body {
                margin: 0;
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
                padding: 24px;
                background: #f7f8f5;
                color: #0e1410;
                font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
                text-align: center;
            }
            .mark { display: block; margin: 0 auto; }
            h1 { margin: 20px 0 0; font-size: 28px; font-weight: 800; letter-spacing: -0.5px; }
            p { margin: 8px 0 0; color: #5b6660; font-size: 15px; }
            a.cta {
                display: inline-block;
                margin-top: 24px;
                padding: 12px 22px;
                border-radius: 999px;
                background: #1f5d3b;
                color: #fff;
                font-size: 14px;
                font-weight: 600;
                text-decoration: none;
            }
            a.cta:hover { background: #17492e; }
        </style>
    </head>
    <body>
        <main>
            {{-- The six-plot field mark, same geometry as the clients' BrandMark. --}}
            <svg class="mark" width="72" height="72" viewBox="0 0 48 48" role="img" aria-label="Fermachi">
                <rect x="5.5" y="5.5" width="11" height="11" rx="3" fill="#1f5d3b"/>
                <rect x="18.5" y="5.5" width="11" height="11" rx="3" fill="#3e8f63"/>
                <rect x="31.5" y="5.5" width="11" height="11" rx="3" fill="#f0c552"/>
                <rect x="5.5" y="18.5" width="11" height="11" rx="3" fill="#143a25"/>
                <rect x="18.5" y="18.5" width="11" height="11" rx="3" fill="#1f5d3b"/>
                <rect x="5.5" y="31.5" width="11" height="11" rx="3" fill="#3e8f63"/>
            </svg>
            <h1>Fermachi API</h1>
            <p>Bu ünvan tətbiqin API-sidir.</p>
            <a class="cta" href="https://app.fermachi.com">Tətbiqə keç</a>
        </main>
    </body>
</html>
