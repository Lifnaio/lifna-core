{{-- Pre-rendered by `php artisan down --render` and served before the framework boots, so it must stay self-contained: no CDN assets, no session, no auth. The logo is inlined as a data URI for the same reason. --}}
<!DOCTYPE html>
<html data-theme="light" lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="refresh" content="15">
    <title>Updating Lifna — back in a moment</title>
    <style>
        *,
        *::before,
        *::after {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
            background: #f9fafb;
            color: #111827;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
        }

        .card {
            width: 100%;
            max-width: 440px;
            padding: 40px 32px;
            background: #fff;
            border: 1px solid #e5e7eb;
            border-radius: 16px;
            box-shadow: 0 1px 2px rgba(0, 0, 0, .04);
            text-align: center;
        }

        .brand {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 20px;
            font-weight: 700;
            letter-spacing: -.01em;
        }

        .mark {
            display: block;
            width: 32px;
            height: 32px;
            border-radius: 8px;
        }

        .spinner {
            width: 36px;
            height: 36px;
            margin: 32px auto 24px;
            border: 3px solid #e9d5ff;
            border-top-color: #7c3aed;
            border-radius: 50%;
            animation: spin 1s linear infinite;
        }

        @keyframes spin {
            to {
                transform: rotate(360deg);
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .spinner {
                animation: none;
            }
        }

        h1 {
            margin: 0 0 8px;
            font-size: 22px;
            font-weight: 700;
        }

        p {
            margin: 0;
            color: #4b5563;
            font-size: 15px;
            line-height: 1.6;
        }

        .hint {
            margin-top: 20px;
            font-size: 13px;
            color: #9ca3af;
        }
    </style>
</head>

<body>
    <main class="card">
        <div class="brand"><img class="mark" alt="" aria-hidden="true"
                src="data:image/png;base64,{{ base64_encode((string) file_get_contents(public_path('images/lifna-icon-512.png'))) }}">Lifna</div>
        <div class="spinner" role="status" aria-label="Updating"></div>
        <h1>We're shipping an update</h1>
        <p>Lifna will be back in a minute or two. Your sites and data are safe.</p>
        <p class="hint">This page refreshes itself.</p>
    </main>
</body>

</html>
