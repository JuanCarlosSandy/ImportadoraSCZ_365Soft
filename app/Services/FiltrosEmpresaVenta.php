<?php

namespace App\Services;

use App\Empresa;
use App\Sucursales;
use Illuminate\Support\Facades\DB;

/**
 * Filtros del listado comercial. Nunca deduce el emisor de una venta
 * a partir de la empresa actual de la sucursal o del usuario vendedor.
 */
class FiltrosEmpresaVenta
{
    const SIN_IDENTIFICAR = 'sin_identificar';

    public static function aplicar($query, $request, $usuario)
    {
        $filtro = $request->input('empresa_nit');
        if ((int) $usuario->idrol !== 4) {
            if ($filtro !== null && $filtro !== '') {
                abort(403, 'Solo el superadministrador puede filtrar por empresa.');
            }

            // Mantener los filtros existentes de sucursal, fecha y vendedor; además
            // no mostrar ventas del NIT anterior si la sucursal cambió de empresa.
            $sucursal = Sucursales::find($usuario->idsucursal);
            $empresa = $sucursal ? Empresa::find($sucursal->idempresa) : null;
            if (!$empresa || trim((string) $empresa->nit) === '') {
                // Ninguna identidad comercial comprobada: nunca abrir el alcance a otros NIT.
                $query->whereRaw('1 = 0');
                return;
            }
            $query->where('ventas.nit_emisor', (string) $empresa->nit);
            return;
        }

        if ($filtro === null || $filtro === '') return;
        if (!is_string($filtro)) abort(422, 'El filtro de empresa es inválido.');
        if ($filtro === self::SIN_IDENTIFICAR) {
            $query->whereNotNull('ventas.id')->where(function ($q) {
                $q->whereNull('ventas.nit_emisor')->orWhere('ventas.nit_emisor', '');
            });
            return;
        }
        if (!preg_match('/^[0-9]{1,32}$/D', $filtro)) {
            abort(422, 'Seleccione un NIT válido para el filtro de empresa.');
        }
        $query->where('ventas.nit_emisor', $filtro);
    }

    private static function empresasPorNit()
    {
        $resultado = [];
        foreach (Empresa::select('id', 'nombre', 'razonSocial', 'nit')->orderBy('id')->get() as $empresa) {
            $nit = trim((string) $empresa->nit);
            if ($nit === '' || isset($resultado[$nit])) continue;
            $resultado[$nit] = [
                'nit' => $nit,
                'nombre' => $empresa->nombre ?: ($empresa->razonSocial ?: 'Empresa'),
            ];
        }
        return $resultado;
    }

    public static function etiquetar($ventas)
    {
        $empresas = self::empresasPorNit();
        foreach ($ventas as $venta) {
            $nit = trim((string) $venta->nit_emisor);
            $venta->nombre_empresa = !$venta->id ? '—' : ($nit === ''
                ? 'Sin identificar'
                : ($empresas[$nit]['nombre'] ?? 'Empresa histórica'));
        }
        return $ventas;
    }

    public static function opciones($usuario)
    {
        if ((int) $usuario->idrol !== 4) abort(403, 'Solo el superadministrador puede consultar todas las empresas.');

        $empresas = self::empresasPorNit();
        $sucursales = [];
        // Incluye desactivadas y las que cambiaron de empresa, para reportes históricos.
        $nitPorEmpresa = Empresa::select('id', 'nit')->get()->keyBy('id');
        foreach (Sucursales::select('id', 'nombre', 'idempresa')->orderBy('nombre')->get() as $sucursal) {
            $sucursales[(int) $sucursal->id] = [
                'id' => (int) $sucursal->id,
                'nombre' => $sucursal->nombre,
                'nits' => [],
                'sin_identificar' => false,
            ];
            $empresaActual = $nitPorEmpresa->get($sucursal->idempresa);
            if ($empresaActual && trim((string) $empresaActual->nit) !== '') {
                $sucursales[(int) $sucursal->id]['nits'][] = (string) $empresaActual->nit;
            }
        }

        $haySinIdentificar = false;
        // No unir a facturas ni inventarios: solo las asociaciones históricas reales de la venta.
        $historico = DB::table('ventas')->select('idsucursal', 'nit_emisor')->distinct()->get();
        foreach ($historico as $fila) {
            $nit = trim((string) $fila->nit_emisor);
            $id = (int) $fila->idsucursal;
            if ($nit === '') {
                $haySinIdentificar = true;
                if (isset($sucursales[$id])) $sucursales[$id]['sin_identificar'] = true;
                continue;
            }
            if (!isset($empresas[$nit])) {
                // Si una empresa histórica se dio de baja o eliminó, su NIT sigue disponible.
                $empresas[$nit] = ['nit' => $nit, 'nombre' => 'Empresa histórica'];
            }
            if (isset($sucursales[$id]) && !in_array($nit, $sucursales[$id]['nits'], true)) {
                $sucursales[$id]['nits'][] = $nit;
            }
        }
        $lista = array_values($empresas);
        usort($lista, function ($a, $b) {
            return strcasecmp($a['nombre'], $b['nombre']) ?: strcmp($a['nit'], $b['nit']);
        });

        return [
            'empresas' => $lista,
            'sucursales' => array_values($sucursales),
            'hay_sin_identificar' => $haySinIdentificar,
        ];
    }
}
