<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Licencia de AsoVec</title>
    <style>
        body { margin: 0; background: #f4f6f8; color: #172b3b; font: 16px/1.6 system-ui, sans-serif; }
        main { box-sizing: border-box; max-width: 620px; margin: 10vh auto; padding: 2rem; background: white; border: 1px solid #dfe5eb; border-radius: 1rem; }
        h1 { font-size: 1.65rem; line-height: 1.25; }
        button { border: 0; border-radius: .45rem; background: #075985; color: white; padding: .65rem 1rem; font: inherit; cursor: pointer; }
        a { color: #075985; }
        form { margin-top: 1.5rem; }
        @media (max-width: 660px) { main { margin: 2rem 1rem; } }
    </style>
</head>
<body>
    <main>
        <h1>AsoVec requiere una licencia válida</h1>
        <p>El acceso a los módulos de gestión está suspendido. Contacta con el administrador de la aplicación para activar o renovar la licencia.</p>
        <p>Los datos de la asociación se conservan.</p>
        <p><a href="{{ route('filament.admin.pages.dashboard') }}">Volver a intentar acceder</a></p>
        <form method="POST" action="{{ route('filament.admin.auth.logout') }}">
            @csrf
            <button type="submit">Cerrar sesión</button>
        </form>
    </main>
</body>
</html>
