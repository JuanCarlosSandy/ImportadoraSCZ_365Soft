<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Mantiene el criterio original de una secuencia por sucursal, separada por NIT.
 * El NIT se registra en la venta, no se deduce de users ni de la asignación actual.
 */
class CorrelativoFacturaVenta
{
    const NIT_ORIGINAL = '8678007010';

    public static function ultimo($sucursal, $empresa, $bloquear = false)
    {
        $nit = (string) $empresa->nit;

        // Una venta histórica sin emisor podría ser una reserva del nuevo NIT.
        // No empezar desde 1 sin que el responsable haya comprobado esos registros.
        if ($nit !== self::NIT_ORIGINAL &&
            !config('broken_ventas.legacy_facturas_nit_original', false) &&
            DB::table('ventas')->where('idsucursal', $sucursal->id)
                ->where('tipo_comprobante', 'FACTURA')->whereNull('nit_emisor')->exists()) {
            abort(409, 'Existen facturas históricas sin NIT identificado en esta sucursal. Audite su emisor antes de habilitar la numeración del nuevo NIT.');
        }
        $consulta = DB::table('ventas')->where('ventas.idsucursal', $sucursal->id)
            ->where('ventas.tipo_comprobante', 'FACTURA')
            ->where(function ($q) use ($nit) {
                $q->where('ventas.nit_emisor', $nit);
                // Registros anteriores a la separación de NIT, sin XML ni snapshot.
                // Solo se incluyen si pertenecían al sistema original; auditar antes de facturar.
                if ($nit === self::NIT_ORIGINAL) $q->orWhereNull('ventas.nit_emisor');
            });

        $ventas = (clone $consulta)->orderByRaw('CAST(ventas.num_comprobante AS UNSIGNED) DESC');
        $facturas = (clone $consulta)->join('facturas','facturas.idventa','=','ventas.id')
            ->orderByRaw('CAST(facturas.numeroFactura AS UNSIGNED) DESC');
        if ($bloquear) {
            $ventas->lockForUpdate();
            $facturas->lockForUpdate();
        }
        // Incluir reservas de ventas pendientes y números realmente facturados.
        return max((int) $ventas->value('ventas.num_comprobante'),
                   (int) $facturas->value('facturas.numeroFactura'));
    }
}
