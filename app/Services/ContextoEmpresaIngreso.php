<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * La empresa de una compra se determina al registrarla por el almacén elegido.
 * El listado consulta la identidad conservada en el ingreso, no la asociación
 * actual del almacén ni la sucursal del usuario que registró la compra.
 */
class ContextoEmpresaIngreso
{
    const SIN_IDENTIFICAR = 'sin_identificar';

    // Invocar dentro de la transacción de registro/actualización de la compra.
    public static function porAlmacen($idAlmacen, $usuario)
    {
        if (!filter_var($idAlmacen, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
            abort(422, 'Seleccione un almacén válido para la compra.');
        }
        $almacen = DB::table('almacens')->where('id', $idAlmacen)->lockForUpdate()->first();
        $sucursal = $almacen
            ? DB::table('sucursales')->where('id', $almacen->sucursal)->lockForUpdate()->first()
            : null;
        $empresa = $sucursal
            ? DB::table('empresas')->where('id', $sucursal->idempresa)->lockForUpdate()->first()
            : null;

        $nit = $empresa ? trim((string) $empresa->nit) : '';
        if (!$almacen || !$sucursal || !preg_match('/^[0-9]{1,32}$/D', $nit) || ltrim($nit, '0') === '') {
            abort(422, 'El almacén seleccionado no tiene una sucursal y empresa válidas.');
        }
        if ((int) $usuario->idrol !== 4 && (int) $usuario->idsucursal !== (int) $sucursal->id) {
            abort(403, 'Solo puede registrar compras en almacenes de su sucursal.');
        }

        return ['idsucursal' => (int) $sucursal->id, 'nit' => $nit];
    }

    private static function nitUsuario($usuario)
    {
        return DB::table('sucursales')
            ->join('empresas', 'sucursales.idempresa', '=', 'empresas.id')
            ->where('sucursales.id', $usuario->idsucursal)
            ->value('empresas.nit');
    }

    public static function aplicarFiltros($query, $request, $usuario)
    {
        $nit = $request->input('empresa_nit');
        $sucursal = $request->input('sucursal_id');
        $almacen = $request->input('almacen_id');
        if ((int) $usuario->idrol !== 4) {
            foreach ([$nit, $sucursal, $almacen] as $filtro) {
                if ($filtro !== null && $filtro !== '') {
                    abort(403, 'Solo el superadministrador puede utilizar estos filtros.');
                }
            }
            $nitHabitual = self::nitUsuario($usuario);
            if (!$usuario->idsucursal || !$nitHabitual) {
                $query->whereRaw('1 = 0');
                return;
            }
            $query->where('ingresos.idsucursal', $usuario->idsucursal)
                ->where('ingresos.nit_empresa', (string) $nitHabitual);
            return;
        }

        if ($nit !== null && $nit !== '') {
            if ($nit === self::SIN_IDENTIFICAR) {
                $query->where(function ($q) {
                    $q->whereNull('ingresos.nit_empresa')->orWhere('ingresos.nit_empresa', '');
                });
            } elseif (is_string($nit) && preg_match('/^[0-9]{1,32}$/D', $nit)) {
                $query->where('ingresos.nit_empresa', $nit);
            } else {
                abort(422, 'Filtro de empresa inválido.');
            }
        }

        foreach (['idsucursal' => $sucursal, 'idalmacen' => $almacen] as $campo => $valor) {
            if ($valor === null || $valor === '') continue;
            if (!filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                abort(422, 'Filtro de sucursal o almacén inválido.');
            }
            $query->where('ingresos.' . $campo, (int) $valor);
        }
    }

    public static function autorizarIngreso($ingreso, $usuario)
    {
        if ((int) $usuario->idrol === 4) return;
        $nitHabitual = self::nitUsuario($usuario);
        if (!$ingreso->idsucursal || !$ingreso->nit_empresa || !$nitHabitual ||
            (int) $ingreso->idsucursal !== (int) $usuario->idsucursal ||
            (string) $ingreso->nit_empresa !== (string) $nitHabitual) {
            abort(403, 'La compra no pertenece a su sucursal y empresa.');
        }
    }

    private static function empresasPorNit()
    {
        $empresas = [];
        foreach (DB::table('empresas')->select('id', 'nit', 'nombre', 'razonSocial')->orderBy('id')->get() as $empresa) {
            $nit = trim((string) $empresa->nit);
            if ($nit === '' || isset($empresas[$nit])) continue;
            $empresas[$nit] = ['nit' => $nit, 'nombre' => $empresa->nombre ?: ($empresa->razonSocial ?: 'Empresa')];
        }
        return $empresas;
    }

    public static function etiquetar($ingresos)
    {
        $empresas = self::empresasPorNit();
        foreach ($ingresos as $ingreso) {
            $nit = trim((string) $ingreso->nit_empresa);
            $ingreso->nombre_empresa = $nit === '' ? 'Sin identificar' : ($empresas[$nit]['nombre'] ?? 'Empresa histórica');
            $ingreso->nombre_sucursal = $ingreso->nombre_sucursal ?: ($ingreso->idsucursal ? 'Sucursal histórica #' . $ingreso->idsucursal : 'Sin identificar');
            $ingreso->nombre_almacen = $ingreso->nombre_almacen ?: ($ingreso->idalmacen ? 'Almacén histórico #' . $ingreso->idalmacen : 'Sin identificar');
        }
    }

    public static function opciones($usuario)
    {
        if ((int) $usuario->idrol !== 4) {
            abort(403, 'Solo el superadministrador puede consultar todas las empresas.');
        }

        $empresas = self::empresasPorNit();
        $sucursales = [];
        $almacenes = [];
        $haySinIdentificar = false;

        $actuales = DB::table('sucursales as s')
            ->leftJoin('empresas as e', 's.idempresa', '=', 'e.id')
            ->select('s.id', 's.nombre', 'e.nit')->orderBy('s.nombre')->get();

        foreach ($actuales as $sucursal) {
            $nit = trim((string) $sucursal->nit);
            $sucursales[(int) $sucursal->id] = [
                'id' => (int) $sucursal->id, 'nombre' => $sucursal->nombre,
                'nits' => $nit === '' ? [] : [$nit], 'sin_identificar' => false
            ];
        }

        $almacenesActuales = DB::table('almacens as a')
            ->leftJoin('sucursales as s', 'a.sucursal', '=', 's.id')
            ->leftJoin('empresas as e', 's.idempresa', '=', 'e.id')
            ->select('a.id', 'a.nombre_almacen', 's.id as idsucursal', 'e.nit')
            ->orderBy('a.nombre_almacen')->get();

        foreach ($almacenesActuales as $almacen) {
            $nit = trim((string) $almacen->nit);
            $almacenes[(int) $almacen->id] = [
                'id' => (int) $almacen->id, 'nombre' => $almacen->nombre_almacen,
                'contextos' => [[
                    'idsucursal' => $almacen->idsucursal ? (int) $almacen->idsucursal : null,
                    'nit' => $nit
                ]]
            ];
        }

        // Añadir combinaciones históricas sin deducir el NIT desde sucursal actual.
        $historico = DB::table('ingresos')->select('idsucursal', 'idalmacen', 'nit_empresa')->distinct()->get();
        foreach ($historico as $fila) {
            $nit = trim((string) $fila->nit_empresa);
            $idsucursal = $fila->idsucursal ? (int) $fila->idsucursal : null;
            $idalmacen = $fila->idalmacen ? (int) $fila->idalmacen : null;

            if ($nit === '') $haySinIdentificar = true;
            elseif (!isset($empresas[$nit])) $empresas[$nit] = ['nit' => $nit, 'nombre' => 'Empresa histórica'];

            if ($idsucursal) {
                if (!isset($sucursales[$idsucursal])) {
                    $sucursales[$idsucursal] = [
                        'id' => $idsucursal, 'nombre' => 'Sucursal histórica #' . $idsucursal,
                        'nits' => [], 'sin_identificar' => false
                    ];
                }
                if ($nit === '') $sucursales[$idsucursal]['sin_identificar'] = true;
                elseif (!in_array($nit, $sucursales[$idsucursal]['nits'], true)) $sucursales[$idsucursal]['nits'][] = $nit;
            }

            if ($idalmacen) {
                if (!isset($almacenes[$idalmacen])) {
                    $almacenes[$idalmacen] = [
                        'id' => $idalmacen, 'nombre' => 'Almacén histórico #' . $idalmacen, 'contextos' => []
                    ];
                }
                $contexto = ['idsucursal' => $idsucursal, 'nit' => $nit];
                if (!in_array($contexto, $almacenes[$idalmacen]['contextos'], true)) {
                    $almacenes[$idalmacen]['contextos'][] = $contexto;
                }
            }
        }

        $empresas = array_values($empresas);
        usort($empresas, function ($a, $b) {
            return strcasecmp($a['nombre'], $b['nombre']) ?: strcmp($a['nit'], $b['nit']);
        });

        return [
            'empresas' => $empresas,
            'sucursales' => array_values($sucursales),
            'almacenes' => array_values($almacenes),
            'hay_sin_identificar' => $haySinIdentificar
        ];
    }
}
