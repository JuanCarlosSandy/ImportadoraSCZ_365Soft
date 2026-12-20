<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Mantiene el criterio original de una secuencia por sucursal, separada por NIT.
 * El NIT se registra en la venta, no se deduce de users ni de la asignación actual.
 */
class CorrelativoFacturaVenta
{
    public static function ultimo($sucursal, $empresa, $bloquear = false)
    {
        $nit = (string) $empresa->nit;

        if (!EmpresaInstalacion::nitValido($nit)) {
            abort(422, 'Configure un NIT válido para emitir comprobantes.');
        }

        // No atribuir automáticamente una factura sin emisor o sin sucursal.
        // Se debe corregir su identidad antes de reservar otro número.
        if (DB::table('ventas')->where('tipo_comprobante','FACTURA')
                ->whereNull('idsucursal')->exists() ||
            DB::table('ventas')->where('idsucursal',$sucursal->id)
                ->where('tipo_comprobante','FACTURA')
                ->where(function ($q) { $q->whereNull('nit_emisor')->orWhere('nit_emisor',''); })
                ->exists()) {
            abort(409, 'Existen facturas sin NIT o sucursal identificados. Audite antes de facturar.');
        }
        $consulta = DB::table('ventas')->where('ventas.idsucursal', $sucursal->id)
            ->where('ventas.tipo_comprobante', 'FACTURA')
            ->where('ventas.nit_emisor', $nit);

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
