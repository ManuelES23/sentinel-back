<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 32px 36px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #1f2937; }
    h1 { font-size: 15px; margin: 0 0 3px; color: #1f2937; }
    .empresa { font-size: 15px; font-weight: bold; color: #1e40af; margin: 0 0 3px; }
    .gris { color: #6b7280; }
    .cabecera { width: 100%; border-bottom: 2px solid #2563eb; padding-bottom: 10px; margin-bottom: 14px; }
    .cabecera td { vertical-align: top; }
    .derecha { text-align: right; }
    .folio { font-size: 12px; color: #2563eb; font-weight: bold; }
    .cajas { width: 100%; margin-bottom: 12px; border-spacing: 8px 0; margin-left: -8px; }
    .caja { width: 50%; border: 1px solid #e5e7eb; padding: 8px; vertical-align: top; }
    .caja h3 { margin: 0 0 5px; font-size: 9px; color: #2563eb; text-transform: uppercase; }
    .caja td { padding: 1px 0; }
    .et { color: #6b7280; width: 38%; }
    table.partidas { width: 100%; border-collapse: collapse; margin-top: 4px; }
    table.partidas th { background: #2563eb; color: #fff; padding: 5px 4px; text-align: left; font-size: 8px; }
    table.partidas td { padding: 5px 4px; border-bottom: 1px solid #e5e7eb; }
    table.partidas tr.alt td { background: #f9fafb; }
    .num { text-align: right; }
    table.totales { width: 38%; margin-left: 62%; margin-top: 10px; border-collapse: collapse; }
    table.totales td { padding: 3px 4px; }
    table.totales tr.principal td { font-size: 11px; font-weight: bold; border-top: 2px solid #2563eb; color: #1e40af; }
    .notas { margin-top: 12px; border: 1px solid #fde68a; background: #fffbeb; padding: 7px; }
    .firmas { margin-top: 34px; width: 100%; }
    .firmas td { width: 33%; text-align: center; padding: 0 12px; vertical-align: bottom; }
    .linea { border-top: 1px solid #6b7280; margin-top: 30px; padding-top: 4px; }
    .titulo-seccion { font-weight: bold; font-size: 10px; margin: 12px 0 4px; color: #1f2937; }
</style>
</head>
<body>
@php
    $dinero = fn ($v) => '$' . number_format((float) $v, 2);
    $fecha = fn ($f) => $f ? \Carbon\Carbon::parse($f)->locale('es')->translatedFormat('d \d\e F \d\e Y') : '-';
@endphp

<table class="cabecera">
    <tr>
        <td>
            <p class="empresa">{{ $empresa?->razon_social ?: $empresa?->name }}</p>
            @if ($empresa?->rfc)<div class="gris">RFC: {{ $empresa->rfc }}</div>@endif
            @if ($empresa?->direccion || $empresa?->ciudad)
                <div class="gris">{{ collect([$empresa->direccion, $empresa->ciudad])->filter()->implode(', ') }}</div>
            @endif
            @if ($empresa?->telefono)<div class="gris">Tel: {{ $empresa->telefono }}</div>@endif
        </td>
        <td class="derecha">
            <h1>ORDEN DE COMPRA</h1>
            <div class="folio">{{ $oc->order_number }}</div>
            <div class="gris">Fecha: {{ $fecha($oc->order_date) }}</div>
        </td>
    </tr>
</table>

<table class="cajas">
    <tr>
        <td class="caja">
            <h3>Proveedor</h3>
            <table>
                <tr><td class="et">Razón social:</td><td>{{ $proveedor?->business_name ?: '-' }}</td></tr>
                <tr><td class="et">Nombre com.:</td><td>{{ $proveedor?->trade_name ?: '-' }}</td></tr>
                <tr><td class="et">RFC:</td><td>{{ $proveedor?->tax_id ?: '-' }}</td></tr>
                <tr><td class="et">Teléfono:</td><td>{{ $proveedor?->phone ?: '-' }}</td></tr>
                <tr><td class="et">Email:</td><td>{{ $proveedor?->email ?: '-' }}</td></tr>
            </table>
        </td>
        <td class="caja">
            <h3>Detalles de la orden</h3>
            <table>
                <tr><td class="et">Fecha esperada:</td><td>{{ $fecha($oc->expected_date) }}</td></tr>
                <tr><td class="et">Días de crédito:</td><td>{{ $oc->payment_terms ?? 0 }} días</td></tr>
                <tr><td class="et">Moneda:</td><td>{{ $moneda }}</td></tr>
                <tr><td class="et">Método de envío:</td><td>{{ $oc->shipping_method ?: '-' }}</td></tr>
                <tr><td class="et">Condiciones:</td><td>{{ $oc->payment_conditions ?: '-' }}</td></tr>
            </table>
        </td>
    </tr>
</table>

@if ($oc->shipping_address)
    <div class="titulo-seccion">Dirección de entrega</div>
    <div>{{ $oc->shipping_address }}</div>
@endif

<div class="titulo-seccion">Detalle de productos</div>
<table class="partidas">
    <thead>
        <tr>
            <th>Producto</th><th class="num">Cantidad</th><th class="num">P. unitario</th>
            <th class="num">Desc. %</th><th class="num">IVA %</th><th class="num">Total</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($renglones as $i => $r)
            <tr class="{{ $i % 2 ? 'alt' : '' }}">
                <td>{{ $r['producto'] }}</td>
                <td class="num">{{ rtrim(rtrim(number_format($r['cantidad'], 4), '0'), '.') }} {{ $r['unidad'] }}</td>
                <td class="num">{{ $dinero($r['precio']) }}</td>
                <td class="num">{{ $r['descuento_pct'] }}%</td>
                <td class="num">{{ $r['iva_pct'] }}%</td>
                <td class="num">{{ $dinero($r['total']) }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<table class="totales">
    <tr><td>Subtotal:</td><td class="num">{{ $dinero($subtotal) }}</td></tr>
    <tr><td>Descuento:</td><td class="num">-{{ $dinero($descuento) }}</td></tr>
    <tr><td>IVA:</td><td class="num">{{ $dinero($iva) }}</td></tr>
    <tr class="principal"><td>TOTAL {{ $moneda }}:</td><td class="num">{{ $dinero($total) }}</td></tr>
</table>

@if ($oc->notes || $oc->delivery_instructions)
    <div class="notas">
        <strong>Notas / instrucciones de entrega</strong><br>
        {!! nl2br(e(trim($oc->notes . ($oc->notes && $oc->delivery_instructions ? "\n\n" : '') . $oc->delivery_instructions))) !!}
    </div>
@endif

<div class="titulo-seccion" style="margin-top: 22px; text-align: center;">AUTORIZACIONES</div>
<table class="firmas">
    <tr>
        <td><div class="linea">{{ $oc->requested_by ?: '________________' }}</div><div class="gris">Solicitado por</div></td>
        <td><div class="linea">{{ $oc->department_head ?: '________________' }}</div><div class="gris">Jefe de área / departamento</div></td>
        <td><div class="linea">{{ $oc->authorized_by_name ?: '________________' }}</div><div class="gris">Autorizado por</div></td>
    </tr>
</table>
</body>
</html>
