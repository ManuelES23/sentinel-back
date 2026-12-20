<!doctype html>
<html lang="es">
<body style="font-family: Arial, sans-serif; color: #111827;">
    <h2>Solicitud de cotización {{ $folio }}</h2>
    <p style="white-space: pre-line;">{{ $mensaje }}</p>
    <p>
        <a href="{{ $enlace }}" style="display: inline-block; background: #4f46e5; color: #fff; padding: 10px 18px; border-radius: 6px; text-decoration: none;">
            Capturar mi cotización
        </a>
    </p>
    <p>Fecha límite: <strong>{{ $fechaLimite }}</strong>.</p>
    <p style="color: #6b7280; font-size: 12px;">Si el botón no funciona, copia este enlace en tu navegador:<br>{{ $enlace }}</p>
    <p style="color: #6b7280; font-size: 12px;">{{ $remitente }} · {{ $empresa }}</p>
</body>
</html>
