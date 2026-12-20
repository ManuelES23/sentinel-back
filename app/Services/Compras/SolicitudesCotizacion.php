<?php

namespace App\Services\Compras;

use App\Models\RequisicionCampo;
use App\Models\RequisicionCampoDetalle;
use App\Models\RequisicionCotizacion;
use App\Models\SolicitudCotizacionProveedor;
use App\Models\Supplier;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Enlaces para que un proveedor capture sus precios de una requisición.
 *
 * El token solo se guarda como sha256, así que «copiar enlace» y «mandar por correo»
 * lo rotan: el enlace anterior deja de servir.
 */
class SolicitudesCotizacion
{
    public function __construct(private CotizacionService $cotizaciones)
    {
    }

    /**
     * @return array{0: SolicitudCotizacionProveedor, 1: string} la solicitud y el token en claro (única vez que existe)
     */
    public function crear(RequisicionCampo $req, Supplier $supplier, Carbon $limite, User $user): array
    {
        if ($limite->copy()->startOfDay()->lt(now()->startOfDay())) {
            throw ValidationException::withMessages(['fecha_limite' => 'La fecha límite no puede ser anterior a hoy.']);
        }
        if (! $req->admiteCotizaciones()) {
            throw ValidationException::withMessages(['requisicion' => 'La requisición ya no admite cotizaciones.']);
        }

        return DB::transaction(function () use ($req, $supplier, $limite, $user) {
            RequisicionCampo::whereKey($req->id)->lockForUpdate()->first();

            $renglones = $req->detalles()->pendientes()->whereNotNull('product_id')->orderBy('id')->pluck('id')->all();
            if (! $renglones) {
                throw ValidationException::withMessages(['requisicion' => 'No hay productos pendientes de cotizar.']);
            }
            // Una solicitud vencida o cerrada no bloquea pedir otra al mismo proveedor.
            $abiertas = SolicitudCotizacionProveedor::vigentes()->where('requisicion_campo_id', $req->id)->where('supplier_id', $supplier->id)->get();
            if ($abiertas->contains(fn (SolicitudCotizacionProveedor $s) => $this->estado($s) === 'vigente')) {
                throw ValidationException::withMessages(['supplier_id' => 'Ya hay una solicitud vigente para ese proveedor. Reenvía el enlace o revócala.']);
            }

            $token = Str::random(40);
            $solicitud = SolicitudCotizacionProveedor::create([
                'requisicion_campo_id' => $req->id,
                'supplier_id' => $supplier->id,
                'token_hash' => hash('sha256', $token),
                'fecha_limite' => $limite->toDateString(),
                'renglones_ids' => $renglones,
                'created_by' => $user->id,
            ]);

            return [$solicitud, $token];
        });
    }

    /** Token nuevo: el anterior deja de servir. */
    public function rotar(SolicitudCotizacionProveedor $solicitud): string
    {
        $token = Str::random(40);
        $solicitud->update(['token_hash' => hash('sha256', $token)]);

        return $token;
    }

    public function revocar(SolicitudCotizacionProveedor $solicitud): void
    {
        $solicitud->update(['revocada_at' => now()]);
    }

    public function resolver(string $token): ?SolicitudCotizacionProveedor
    {
        if ($token === '' || strlen($token) > 100) {
            return null;
        }

        return SolicitudCotizacionProveedor::vigentes()
            ->whereHas('requisicion')->whereHas('supplier')
            ->where('token_hash', hash('sha256', $token))->first();
    }

    public function urlPublica(string $token): string
    {
        return rtrim((string) config('compras.frontend_url'), '/') . '/cotizar/' . $token;
    }

    /** @return 'vigente'|'vencida'|'revocada'|'cerrada' */
    public function estado(SolicitudCotizacionProveedor $s): string
    {
        if ($s->revocada_at) {
            return 'revocada';
        }

        $req = $s->requisicion;
        if (! $req || ! $req->admiteCotizaciones() || $this->cotizacionBloqueada($s)) {
            return 'cerrada';
        }

        return $s->fecha_limite->copy()->endOfDay()->lt(now()) ? 'vencida' : 'vigente';
    }

    /** Lo que ve el proveedor: solo la lista blanca. */
    public function vistaPublica(SolicitudCotizacionProveedor $s): array
    {
        $s->loadMissing(['requisicion.empresa', 'supplier', 'cotizacion.detalles']);
        $cot = $s->cotizacion;
        $renglones = $this->renglonesVisibles($s);

        return [
            'empresa' => $s->requisicion->empresa?->razon_social ?: $s->requisicion->empresa?->name,
            'folio' => $s->requisicion->numero_requisicion,
            'proveedor' => $s->supplier->trade_name ?: $s->supplier->business_name,
            'fecha_limite' => $s->fecha_limite->toDateString(),
            'estado' => $this->estado($s),
            'renglones' => $renglones->map(fn (RequisicionCampoDetalle $d) => [
                'id' => $d->id,
                'producto' => $d->product?->name ?: $d->nombre_producto,
                'cantidad' => (float) $d->cantidad,
                'unidad' => $d->unit?->abbreviation ?: $d->unit?->name,
            ])->values()->all(),
            'cotizacion' => $cot ? [
                'dias_entrega' => $cot->dias_entrega,
                'condiciones_pago' => $cot->condiciones_pago,
                'vigencia' => $cot->vigencia?->toDateString(),
                'notas' => $cot->notas,
                'tiene_archivo' => (bool) $cot->archivo_path,
                'detalles' => $cot->detalles->map(fn ($d) => [
                    'renglon_id' => $d->requisicion_detalle_id,
                    'disponible' => (bool) $d->disponible,
                    'precio_unitario' => (float) $d->precio_unitario,
                    'tax_rate' => (float) $d->tax_rate,
                ])->values()->all(),
            ] : null,
        ];
    }

    public function capturar(SolicitudCotizacionProveedor $s, array $datos, ?UploadedFile $archivo = null): RequisicionCotizacion
    {
        return DB::transaction(function () use ($s, $datos, $archivo) {
            RequisicionCampo::whereKey($s->requisicion_campo_id)->lockForUpdate()->first();
            $s = $s->fresh(['requisicion', 'cotizacion', 'creador']);

            $estado = $this->estado($s);
            if ($estado !== 'vigente') {
                throw ValidationException::withMessages(['solicitud' => match ($estado) {
                    'vencida' => 'La fecha límite ya pasó.',
                    'revocada' => 'Este enlace ya no está disponible.',
                    default => 'Compras ya trabajó con estos productos; esta cotización ya no se puede cambiar.',
                }]);
            }

            $renglones = $this->renglonesVisibles($s);
            $enviados = collect($datos['detalles'] ?? [])->keyBy(fn ($d) => (int) ($d['requisicion_detalle_id'] ?? 0));
            if ($enviados->isEmpty() || $enviados->keys()->diff($renglones->pluck('id'))->isNotEmpty()) {
                throw ValidationException::withMessages(['detalles' => 'Cotiza solo los productos de la solicitud.']);
            }
            foreach ($enviados as $d) {
                $precio = $d['precio_unitario'] ?? null;
                $iva = $d['tax_rate'] ?? 16;
                if (! is_numeric($precio) || (float) $precio < 0 || ! is_numeric($iva) || (float) $iva < 0 || (float) $iva > 100) {
                    throw ValidationException::withMessages(['detalles' => 'Revisa los precios y el IVA: no pueden ser negativos.']);
                }
            }
            if (! $enviados->contains(fn ($d) => (bool) ($d['disponible'] ?? true))) {
                throw ValidationException::withMessages(['detalles' => 'Cotiza al menos un producto disponible.']);
            }

            $detalles = $renglones->map(function (RequisicionCampoDetalle $r) use ($enviados) {
                $d = $enviados->get($r->id);
                $surte = $d !== null && (bool) ($d['disponible'] ?? true);

                return [
                    'requisicion_detalle_id' => $r->id,
                    'disponible' => $surte,
                    'cantidad' => (float) $r->cantidad,
                    'precio_unitario' => $surte ? (float) $d['precio_unitario'] : 0,
                    'tax_rate' => $surte ? (float) ($d['tax_rate'] ?? 16) : 16,
                ];
            })->values()->all();

            $cot = $this->cotizaciones->guardar($s->requisicion, [
                'supplier_id' => $s->supplier_id,
                'fecha' => now()->toDateString(),
                'vigencia' => $datos['vigencia'] ?? null,
                'dias_entrega' => $datos['dias_entrega'] ?? null,
                'condiciones_pago' => $datos['condiciones_pago'] ?? null,
                'notas' => $datos['notas'] ?? null,
                'detalles' => $detalles,
            ], $s->creador, $s->cotizacion);

            $cot->update(['solicitud_id' => $s->id]);
            if ($archivo) {
                $this->guardarArchivo($cot, $archivo);
            }
            $s->update(['respondida_at' => now(), 'cotizacion_id' => $cot->id]);

            return $cot->fresh(['supplier', 'detalles']);
        });
    }

    /** Adjunta (o reemplaza) el archivo de una cotización ya capturada. */
    public function adjuntar(SolicitudCotizacionProveedor $s, UploadedFile $archivo): RequisicionCotizacion
    {
        return DB::transaction(function () use ($s, $archivo) {
            RequisicionCampo::whereKey($s->requisicion_campo_id)->lockForUpdate()->first();
            $s = $s->fresh(['requisicion', 'cotizacion']);

            if ($this->estado($s) !== 'vigente') {
                throw ValidationException::withMessages(['solicitud' => 'Esta solicitud ya no admite cambios.']);
            }
            if (! $s->cotizacion) {
                throw ValidationException::withMessages(['archivo' => 'Primero envía tus precios y después adjunta el archivo.']);
            }
            $this->guardarArchivo($s->cotizacion, $archivo);

            return $s->cotizacion->fresh();
        });
    }

    private function guardarArchivo(RequisicionCotizacion $cot, UploadedFile $archivo): void
    {
        if ($cot->archivo_path) {
            Storage::disk('public')->delete($cot->archivo_path);
        }
        $cot->update(['archivo_path' => $archivo->store('cotizaciones', 'public')]);
    }

    /** Renglones de la solicitud que siguen pendientes. */
    private function renglonesVisibles(SolicitudCotizacionProveedor $s)
    {
        return RequisicionCampoDetalle::with(['product:id,name', 'unit:id,name,abbreviation'])
            ->where('requisicion_campo_id', $s->requisicion_campo_id)
            ->whereIn('id', $s->renglones_ids ?? [])
            ->pendientes()
            ->orderBy('id')
            ->get();
    }

    /** Algún renglón que ya cotizó tiene ganador, está en OC o se marcó «no comprado». */
    private function cotizacionBloqueada(SolicitudCotizacionProveedor $s): bool
    {
        $cot = $s->cotizacion;
        if (! $cot) {
            return false;
        }

        return RequisicionCampoDetalle::whereIn('id', $cot->detalles()->pluck('requisicion_detalle_id'))
            ->where(fn ($q) => $q->whereNotNull('cotizacion_ganadora_id')->orWhereNotNull('purchase_order_id')->orWhereNotNull('no_comprado_at'))
            ->exists();
    }
}
