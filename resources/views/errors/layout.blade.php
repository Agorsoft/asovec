<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>@yield('title') - ASOVEC</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
            font-family: system-ui, -apple-system, sans-serif;
            background: #f3f4f6;
            color: #1f2937;
        }

        .card {
            width: 100%;
            max-width: 560px;
            padding: 40px;
            background: #ffffff;
            border: 1px solid #e5e7eb;
            border-radius: 16px;
            text-align: center;
            box-shadow: 0 8px 30px rgba(0, 0, 0, 0.06);
        }

        .icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 76px;
            height: 76px;
            margin: 0 auto 20px;
            background: @yield('icon-background', '#f3f4f6');
            color: @yield('icon-color', '#6b7280');
            border-radius: 50%;
        }

        .error-code {
            font-size: 48px;
            font-weight: 700;
            color: #9ca3af;
        }

        h1 {
            font-size: 26px;
            margin: 12px 0 20px;
        }

        p {
            font-size: 16px;
            line-height: 1.6;
        }

        .help {
            color: #6b7280;
            font-size: 14px;
        }

        .buttons {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            gap: 12px;
            margin-top: 28px;
        }

        .button {
            padding: 12px 18px;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            background: #ffffff;
            color: #374151;
            text-decoration: none;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
        }

        .button:hover {
            filter: brightness(0.95);
        }

        .button:focus-visible {
            outline: 3px solid #93c5fd;
            outline-offset: 3px;
        }

        .primary {
            color: #ffffff;
            background: #2563eb;
            border-color: #2563eb;
        }

        .footer {
            margin-top: 32px;
            font-size: 12px;
            color: #9ca3af;
        }

        @media (max-width: 480px) {
            .card {
                padding: 28px 20px;
            }

            h1 {
                font-size: 22px;
            }

            .buttons .button {
                width: 100%;
            }
        }

        @media (prefers-color-scheme: dark) {
            body {
                background: #111827;
                color: #f3f4f6;
            }

            .card {
                background: #1f2937;
                border-color: #374151;
            }

            .help {
                color: #d1d5db;
            }

            .button:not(.primary) {
                background: #374151;
                color: #f3f4f6;
                border-color: #4b5563;
            }
        }
    </style>
</head>

<body>
    <main class="card">

        <div class="icon">
            <svg width="40" height="40"
                 viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="1.5"
                 stroke-linecap="round"
                 stroke-linejoin="round"
                 aria-hidden="true">
                @yield('icon')
            </svg>
        </div>

        <div class="error-code">@yield('code')</div>

        <h1>@yield('title')</h1>

        <p>
            @yield('message')
        </p>

        <p class="help">
            @yield('help')
        </p>

        <div class="buttons">

            @section('buttons')

                <button type="button"
                        class="button"
                        onclick="window.history.back()">
                    Volver atrás
                </button>

                <a href="{{ url('/') }}"
                   class="button primary">
                    Volver a ASOVEC
                </a>

            @show

        </div>

        <div class="footer">
            ASOVEC · Gestión de asociaciones
        </div>

    </main>
</body>
</html>
