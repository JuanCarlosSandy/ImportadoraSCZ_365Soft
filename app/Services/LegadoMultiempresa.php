<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Preflight de una instalación anterior a la separación de NIT. Solo lecturas. */
class LegadoMultiempresa
{
    public static function configuracion()
    {
        $filas = DB::table('configuracion_trabajos')->limit(2)->get();
        if ($filas->count() !== 1) throw new \RuntimeException('Se requiere una sola configuración global.');
        return $filas->first();
    }

    public static function auditoria($empresa)
    {
        $nit = trim((string) $empresa->nit);
        if (!EmpresaInstalacion::nitValido($nit) || DB::table('empresas')->count() !== 1) {
            throw new \RuntimeException('El legado previo requiere una única empresa y un NIT válido.');
        }
        if (!Schema::hasColumn('ventas', 'idsucursal')) {
            throw new \RuntimeException('Falta ventas.idsucursal. Revise las migraciones previas a multiempresa.');
        }
        if (DB::table('sucursales')->where('idempresa', '<>', $empresa->id)->orWhereNull('idempresa')->exists()) {
            throw new \RuntimeException('Hay sucursales que no pertenecen a la empresa original.');
        }
        $sinSucursal = DB::table('ventas as v')->leftJoin('sucursales as s', 's.id', '=', 'v.idsucursal')
            ->whereNull('s.id')->count();
        $sinAlmacen = DB::table('ingresos as i')->leftJoin('almacens as a', 'a.id', '=', 'i.idalmacen')
            ->leftJoin('sucursales as s', 's.id', '=', 'a.sucursal')->whereNull('s.id')->count();
        if ($sinSucursal || $sinAlmacen) {
            throw new \RuntimeException('Revise sucursales históricas: ventas sin sucursal válida=' .
                $sinSucursal . ', compras sin almacén/sucursal válida=' . $sinAlmacen . '. No se reasignarán automáticamente.');
        }

        foreach (['ventas'=>'nit_emisor', 'ingresos'=>'nit_empresa'] as $tabla => $columna) {
            if (Schema::hasColumn($tabla, $columna) && DB::table($tabla)->whereNotNull($columna)
                ->where($columna, '<>', '')->where($columna, '<>', $nit)->exists()) {
                throw new \RuntimeException('Existe un NIT histórico distinto en ' . $tabla . '. Revise antes de continuar.');
            }
        }
        if (Schema::hasColumn('ventas', 'contexto_emisor')) {
            DB::table('ventas')->whereNotNull('contexto_emisor')->where('contexto_emisor', '<>', '')
                ->select('id', 'contexto_emisor')->orderBy('id')->chunk(250, function ($filas) use ($nit) {
                    foreach ($filas as $fila) {
                        $snapshot = json_decode($fila->contexto_emisor, true);
                        if (!is_array($snapshot) || (string) ($snapshot['nit'] ?? '') !== $nit) {
                            throw new \RuntimeException('Revise el contexto emisor de venta ID ' . $fila->id . '.');
                        }
                    }
                });
        }
        // No se imprime ni modifica el XML (puede contener datos del cliente).
        foreach (['facturas', 'factura_fuera_lineas', 'factura_institucionales'] as $tabla) {
            if (!Schema::hasTable($tabla)) continue;
            DB::table($tabla)->select('id', 'productos')->orderBy('id')
                ->chunk(150, function ($filas) use ($nit, $tabla) {
                    foreach ($filas as $fila) {
                        $xml = @simplexml_load_string((string) $fila->productos, 'SimpleXMLElement', LIBXML_NONET);
                        $nits = $xml ? $xml->xpath('/*/*[local-name()="cabecera"]/*[local-name()="nitEmisor"]') : [];
                        if (!$nits || count($nits) !== 1 || trim((string) $nits[0]) !== $nit) {
                            throw new \RuntimeException('Revise XML/NIT de ' . $tabla . ', ID ' . $fila->id . '.');
                        }
                    }
                });
        }
        if (Schema::hasTable('siat_intentos_factura') &&
            DB::table('siat_intentos_factura')->where('nit','<>',$nit)->exists()) {
            throw new \RuntimeException('Existen intentos fiscales de otro NIT.');
        }
        return [
            'nit' => $nit,
            'idventa' => (int) DB::table('ventas')->max('id'),
            'idingreso' => (int) DB::table('ingresos')->max('id'),
            'ventas' => DB::table('ventas')->count(),
            'compras' => DB::table('ingresos')->count(),
            'total_ventas' => (string) DB::table('ventas')->sum('total'),
            'total_compras' => (string) DB::table('ingresos')->sum('total'),
        ];
    }

    public static function exigirCorte($tabla)
    {
        $config = self::configuracion();
        $nit = trim((string) $config->nit_legado_confirmado);
        $empresa = DB::table('empresas')->where('id',$config->idempresa_original)->first();
        $limite = $tabla === 'ventas' ? $config->idventa_legado_max : $config->idingreso_legado_max;
        if (!$config->legado_nit_original_confirmado || !$empresa || !EmpresaInstalacion::nitValido($nit)
            || $nit !== (string) $empresa->nit || $limite === null
            || (int) DB::table($tabla)->max('id') !== (int) $limite) {
            throw new \RuntimeException('Falta confirmar el corte de operaciones o se registraron operaciones nuevas. Detenga las operaciones y prepare la actualización.');
        }
        return $nit;
    }
}
