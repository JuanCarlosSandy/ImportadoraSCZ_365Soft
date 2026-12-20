<?php

namespace App\Services;

use App\Empresa;
use App\Sucursales;
use App\PuntoVenta;
use App\Http\Controllers\SiatController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Resuelve el NIT para consultar/configurar una categoría.
 * No modifica la empresa, sucursal ni punto asignados al usuario.
 */
class CategoriaSiatCatalogo
{
    public static function esOriginal($empresa)
    {
        return EmpresaInstalacion::esOriginal($empresa);
    }

    public static function empresaUsuario()
    {
        $usuario = Auth::user();

        if (!$usuario) {
            abort(401, 'Usuario no autenticado.');
        }

        $sucursal = $usuario->sucursal;

        if (!$sucursal || !$sucursal->idempresa) {
            abort(422, 'El usuario no tiene una sucursal asociada a una empresa.');
        }

        $empresa = Empresa::find($sucursal->idempresa);

        if (!$empresa) {
            abort(422, 'No se encontró la empresa de la sucursal del usuario.');
        }

        return $empresa;
    }

    public static function autorizarConfiguracion()
    {
        $usuario = Auth::user();

        if (!$usuario || !in_array((int) $usuario->idrol, [1, 4], true)) {
            abort(403, 'Solo los administradores pueden configurar categorías.');
        }
    }

    public static function empresaSolicitada($request)
    {
        $propia = self::empresaUsuario();
        $idempresa = $request->idempresa;

        if ($idempresa === null || $idempresa === '') {
            return $propia;
        }

        if (!ctype_digit((string) $idempresa) || (int) $idempresa < 1) {
            abort(422, 'Seleccione una empresa válida.');
        }

        if ((int) Auth::user()->idrol !== 4 && (int) $idempresa !== (int) $propia->id) {
            abort(403, 'Solo el superadministrador puede seleccionar otra empresa.');
        }

        return Empresa::findOrFail($idempresa);
    }

    public static function listaEmpresas()
    {
        $propia = self::empresaUsuario();

        $query = Empresa::select('id', 'nombre', 'nit', 'razonSocial');

        if ((int) Auth::user()->idrol !== 4) {
            $query->where('id', $propia->id);
        }

        return $query->orderBy('nombre', 'asc')->get();
    }

    private static function contextoCatalogo(Empresa $empresa)
    {
        $usuario = Auth::user();
        $sucursalUsuario = $usuario->sucursal;

        if ($sucursalUsuario &&
            (int) $sucursalUsuario->idempresa === (int) $empresa->id &&
            (int) $sucursalUsuario->condicion === 1) {
            $puntoUsuario = PuntoVenta::where('id', $usuario->idpuntoventa)
                ->where('idsucursal', $sucursalUsuario->id)
                ->where('estado', 1)
                ->first();

            if ($puntoUsuario && $puntoUsuario->codigoPuntoVenta !== null && $puntoUsuario->codigoPuntoVenta !== '') {
                return [$sucursalUsuario, $puntoUsuario];
            }
        }

        // Para consultar otro NIT, usar su propia sucursal y punto activo.
        // Nunca mezclar códigos de una empresa con el token de otra.
        $sucursales = Sucursales::where('idempresa', $empresa->id)
            ->where('condicion', 1)
            ->orderBy('codigoSucursal', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        foreach ($sucursales as $sucursal) {
            $punto = PuntoVenta::where('idsucursal', $sucursal->id)
                ->where('estado', 1)
                ->whereNotNull('codigoPuntoVenta')
                ->orderBy('codigoPuntoVenta', 'asc')
                ->first();

            if ($punto && $punto->codigoPuntoVenta !== '') {
                return [$sucursal, $punto];
            }
        }

        abort(422, 'La empresa seleccionada no tiene una sucursal y punto de venta activos para consultar al SIAT.');
    }

    private static function consultar(Empresa $empresa, $metodo, $raiz, $claveLista, $claveItem)
    {
        if (!$empresa->nit || !$empresa->token_siat) {
            abort(422, 'La empresa seleccionada no tiene sus credenciales SIAT configuradas.');
        }

        list($sucursal, $punto) = self::contextoCatalogo($empresa);

        if ($sucursal->codigoSucursal === null || $sucursal->codigoSucursal === '') {
            abort(422, 'La sucursal seleccionada no tiene un código SIAT configurado.');
        }

        // Laravel 5: cinco minutos de caché. La clave no contiene el token.
        // Cambios de token/códigos hacen que se consulte un catálogo nuevo.
        $clave = 'categoria_siat:' . hash('sha256', implode('|', [
            $empresa->id, $empresa->nit, hash('sha256', $empresa->token_siat),
            $sucursal->codigoSucursal, $punto->codigoPuntoVenta, $metodo,
        ]));

        return Cache::remember($clave, 5, function () use (
            $empresa, $sucursal, $punto, $metodo, $raiz, $claveLista, $claveItem
        ) {
            try {
                // El controlador existente conserva la lógica de sincronización.
                if (!class_exists(SiatController::class)) {
                    require_once app_path('Http/Controllers/SiatController.php');
                }
                $siat = new SiatController();

                $resultado = $siat->{$metodo}(
                    $punto->codigoPuntoVenta,
                    $sucursal->codigoSucursal,
                    $empresa->nit,
                    $empresa->token_siat
                );

                $datos = is_string($resultado)
                    ? json_decode($resultado, true)
                    : json_decode(json_encode($resultado), true);

                $respuesta = isset($datos[$raiz]) && is_array($datos[$raiz]) ? $datos[$raiz] : null;

                if (!$respuesta || !array_key_exists($claveLista, $respuesta) ||
                    (isset($respuesta['transaccion']) &&
                        in_array($respuesta['transaccion'], [false, 0, '0', 'false'], true))) {
                    throw new \RuntimeException('Respuesta SIAT sin catálogo válido.');
                }

                $lista = $respuesta[$claveLista];
                if ($lista === null) $lista = [];

                // SOAP puede convertir una colección de un solo elemento en objeto.
                if (is_array($lista) && array_key_exists($claveItem, $lista)) {
                    $lista = [$lista];
                }

                if (!is_array($lista)) {
                    throw new \RuntimeException('Formato inesperado del catálogo SIAT.');
                }

                foreach ($lista as $item) {
                    if (!is_array($item) || !array_key_exists($claveItem, $item)) {
                        throw new \RuntimeException('Elemento inválido en el catálogo SIAT.');
                    }
                }

                // Misma estructura consumida por el frontend. No devolver credenciales.
                $salida = [$claveLista => array_values($lista)];
                if (array_key_exists('transaccion', $respuesta)) {
                    $salida['transaccion'] = $respuesta['transaccion'];
                }
                return [$raiz => $salida];
            } catch (\Exception $e) {
                // No devolver ni registrar información de la excepción que pueda contener el token.
                abort(502, 'No se pudo sincronizar el catálogo SIAT de la empresa seleccionada.');
            }
        });
    }

    public static function actividades(Empresa $empresa)
    {
        return self::consultar(
            $empresa, 'sincronizarActividades',
            'RespuestaListaActividades', 'listaActividades', 'codigoCaeb'
        );
    }

    public static function productos(Empresa $empresa)
    {
        return self::consultar(
            $empresa, 'sincronizarListaProductosServicios',
            'RespuestaListaProductos', 'listaCodigos', 'codigoProducto'
        );
    }

    public static function paresValidos(Empresa $empresa)
    {
        $actividades = self::actividades($empresa)['RespuestaListaActividades']['listaActividades'];
        $productos = self::productos($empresa)['RespuestaListaProductos']['listaCodigos'];
        $permitidas = [];

        foreach ($actividades as $actividad) {
            $permitidas[(string) $actividad['codigoCaeb']] = true;
        }

        $pares = [];
        foreach ($productos as $producto) {
            if (!isset($producto['codigoActividad'])) continue;

            $codigoActividad = (string) $producto['codigoActividad'];
            $codigoProducto = (string) $producto['codigoProducto'];

            if (isset($permitidas[$codigoActividad]) && $codigoProducto !== '') {
                $pares[$codigoActividad . '|' . $codigoProducto] = true;
            }
        }

        return $pares;
    }

    public static function validarPar(Empresa $empresa, $actividad, $producto)
    {
        $pares = self::paresValidos($empresa);

        if (!isset($pares[(string) $actividad . '|' . (string) $producto])) {
            abort(422, 'La actividad o el código de producto SIN no corresponde al catálogo de la empresa seleccionada.');
        }
    }
    /**
     * Usar en el registro de una VENTA CON FACTURA antes de actualizar stock,
     * emitir XML o persistir datos. No confiar en códigos recibidos del navegador.
     * Devuelve el par de cada artículo según el NIT de la sucursal autenticada.
     */
    public static function homologacionesFactura(array $idsArticulos)
    {
        $empresa = self::empresaUsuario();
        $ids = array_values(array_unique(array_map('intval', $idsArticulos)));

        if (empty($ids) || in_array(0, $ids, true) || min($ids) < 1) {
            abort(422, 'No se recibieron artículos válidos para facturar.');
        }

        $query = DB::table('articulos')
            ->join('categorias', 'articulos.idcategoria', '=', 'categorias.id')
            ->leftJoin('categoria_empresa_siat as ces', function ($join) use ($empresa) {
                $join->on('ces.idcategoria', '=', 'categorias.id')
                    ->where('ces.idempresa', '=', $empresa->id);
            })
            ->whereIn('articulos.id', $ids)
            ->select('articulos.id', 'articulos.nombre', 'categorias.nombre as nombre_categoria');

        if (self::esOriginal($empresa)) {
            $query->addSelect(
                DB::raw('COALESCE(ces.actividadEconomica, categorias.actividadEconomica) as actividadEconomica'),
                DB::raw('COALESCE(ces.codigoProductoSin, categorias.codigoProductoSin) as codigoProductoSin')
            );
        } else {
            $query->addSelect('ces.actividadEconomica', 'ces.codigoProductoSin');
        }

        $filas = $query->get()->keyBy('id');

        foreach ($ids as $id) {
            $fila = $filas->get($id);
            if (!$fila) abort(422, 'No se encontró un artículo o su categoría para facturar.');

            $actividad = trim((string) $fila->actividadEconomica);
            $producto = trim((string) $fila->codigoProductoSin);

            if (!preg_match('/^[0-9]{1,32}$/', $actividad) ||
                !preg_match('/^[0-9]{1,32}$/', $producto) ||
                ltrim($actividad, '0') === '' || ltrim($producto, '0') === '') {
                abort(422, 'La categoría ' . $fila->nombre_categoria .
                    ' no tiene una configuración SIAT completa para la empresa de esta venta.');
            }
        }

        return $filas;
    }

}
