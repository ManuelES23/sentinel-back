<!doctype html>
<html lang="es">
<body style="font-family: Arial, sans-serif; color: #111827;">
    <h2>Orden de compra {{ $folio }}</h2>
    <p style="white-space: pre-line;">{{ $mensaje }}</p>
    @if ($nombreArchivo)
        <p>Adjuntamos la orden de compra en PDF: <strong>{{ $nombreArchivo }}</strong>.</p>
    @endif
    <p style="color: #6b7280; font-size: 12px;">{{ $remitente }} · {{ $empresa }}</p>
</body>
</html>
