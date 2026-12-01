<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="{{ request()->cookie('appearance') === 'dark' ? 'dark' : '' }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        <title>@yield('title') - FVN.li</title>
        <style>
            :root {
                color-scheme: light;
                --error-background: #f4f4f8;
                --error-surface: #ffffff;
                --error-text: #141226;
                --error-muted: #43405c;
                --error-border: #141226;
                --error-shadow: #141226;
                --error-dot: rgb(20 18 38 / 0.075);
                --error-accent: #d9381c;
                --error-accent-fg: #bf2c13;
            }

            .dark {
                color-scheme: dark;
                --error-background: #121117;
                --error-surface: #1c1b23;
                --error-text: #f3f2f7;
                --error-muted: #bdbac8;
                --error-border: #3f3d4a;
                --error-shadow: #000000;
                --error-dot: rgb(255 255 255 / 0.05);
                --error-accent: #c2410c;
                --error-accent-fg: #fb923c;
            }

            * {
                box-sizing: border-box;
            }

            html,
            body {
                min-height: 100%;
                margin: 0;
            }

            body {
                display: grid;
                min-height: 100vh;
                place-items: center;
                padding: 1.5rem;
                background-color: var(--error-background);
                background-image: radial-gradient(var(--error-dot) 1.25px, transparent 1.25px);
                background-size: 18px 18px;
                color: var(--error-text);
                font-family: ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            }

            main {
                width: min(100%, 32rem);
                padding: clamp(2rem, 7vw, 4rem);
                border: 2px solid var(--error-border);
                border-radius: 0.625rem;
                background: var(--error-surface);
                box-shadow: 5px 5px 0 var(--error-shadow);
                text-align: center;
            }

            .code {
                margin: 0 0 0.75rem;
                color: var(--error-accent-fg);
                font-size: clamp(3rem, 14vw, 5rem);
                font-weight: 800;
                line-height: 1;
                letter-spacing: -0.06em;
            }

            h1 {
                margin: 0;
                font-size: clamp(1.5rem, 5vw, 2rem);
                line-height: 1.2;
            }

            p {
                margin: 1rem 0 0;
                color: var(--error-muted);
                line-height: 1.6;
            }

            a {
                display: inline-flex;
                margin-top: 1.75rem;
                color: var(--error-accent-fg);
                font-weight: 700;
                text-decoration-color: var(--error-accent);
                text-decoration-thickness: 2px;
                text-underline-offset: 0.2em;
            }

            a:hover {
                opacity: 0.85;
            }

            a:focus-visible {
                border-radius: 0.25rem;
                outline: 2px solid var(--error-accent-fg);
                outline-offset: 2px;
            }
        </style>
        @include('partials.appearance-script')
    </head>
    <body>
        <main>
            <p class="code">@yield('code')</p>
            <h1>@yield('title')</h1>
            <p>@yield('message')</p>
            <a href="{{ route('home') }}">Return to home</a>
        </main>
    </body>
</html>
