<?php

namespace App\Services;

use App\User;
use Illuminate\Support\Facades\DB;

/**
 * El usuario pertenece a la empresa actual de su sucursal.
 * Centraliza el alcance de consulta y los filtros del listado/Excel.
 */
class ConsultaUsuariosEmpresa
{
    public static function esSuper($usuario)
    {
        return $usuario && (int) $usuario->idrol === 4;
    }

    private static function esControl($usuario)
    {
        return $usuario && strcasecmp((string) $usuario->usuario, 'controlsistema') === 0;
    }

    public static function aplicarAlcance($query, $usuario)
    {
        if (!$usuario) abort(403);
        if (!self::esControl($usuario)) {
            $query->where('users.usuario', '!=', 'controlsistema');
        }
        if (!self::esSuper($usuario)) {
            if (!(int) $usuario->idsucursal) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('users.idsucursal', $usuario->idsucursal)
                    ->where('users.idrol', '<>', 4);
            }
        }
        return $query;
    }

    public static function consulta($request, $usuario)
    {
        $query = User::join('personas', 'users.id', '=', 'personas.id')
            ->join('roles', 'users.idrol', '=', 'roles.id')
            ->leftJoin('sucursales', 'users.idsucursal', '=', 'sucursales.id')
            ->leftJoin('empresas', 'sucursales.idempresa', '=', 'empresas.id')
            ->leftJoin('punto_ventas', function ($join) {
                $join->on('users.idpuntoventa', '=', 'punto_ventas.id')
                    ->on('users.idsucursal', '=', 'punto_ventas.idsucursal');
            });

        self::aplicarAlcance($query, $usuario);

        // No se acepta ningún filtro multiempresa de roles ordinarios.
        foreach (['empresa_id' => 'sucursales.idempresa', 'sucursal_id' => 'users.idsucursal'] as $param => $campo) {
            $valor = $request->input($param);
            if ($valor === null || $valor === '') continue;
            if (!self::esSuper($usuario)) abort(403, 'Solo el superadministrador puede utilizar estos filtros.');
            if (!filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                abort(422, 'El filtro de empresa o sucursal es inválido.');
            }
            $query->where($campo, (int) $valor);
        }

        $buscar = $request->input('buscar', '');
        if ($buscar !== null && !is_string($buscar)) abort(422, 'Búsqueda inválida.');
        if ($buscar !== null && trim($buscar) !== '') {
            $buscar = trim($buscar);
            $query->where(function ($q) use ($buscar) {
                $patron = '%' . $buscar . '%';
                $q->where('personas.nombre', 'like', $patron)
                    ->orWhere('personas.tipo_documento', 'like', $patron)
                    ->orWhere('personas.num_documento', 'like', $patron)
                    ->orWhere('personas.direccion', 'like', $patron)
                    ->orWhere('personas.telefono', 'like', $patron)
                    ->orWhere('personas.email', 'like', $patron)
                    ->orWhere('users.usuario', 'like', $patron)
                    ->orWhere('roles.nombre', 'like', $patron)
                    ->orWhere('sucursales.nombre', 'like', $patron)
                    ->orWhere('empresas.nombre', 'like', $patron)
                    ->orWhere('empresas.nit', 'like', $patron)
                    ->orWhere('punto_ventas.nombre', 'like', $patron);
            });
        }
        return $query;
    }

    public static function opciones($usuario)
    {
        if (!$usuario) abort(403);
        // Solo metadatos de los filtros; nunca credenciales fiscales.
        $empresas = DB::table('empresas')->select('id', 'nombre', 'nit');
        $sucursales = DB::table('sucursales')
            ->leftJoin('empresas', 'sucursales.idempresa', '=', 'empresas.id')
            ->select('sucursales.id', 'sucursales.nombre', 'sucursales.idempresa',
                'sucursales.condicion', 'empresas.nombre as nombre_empresa', 'empresas.nit as nit_empresa');

        if (!self::esSuper($usuario)) {
            $empresas->whereIn('id', function ($q) use ($usuario) {
                $q->select('idempresa')->from('sucursales')->where('id', $usuario->idsucursal);
            });
            $sucursales->where('sucursales.id', $usuario->idsucursal);
        }

        return [
            'empresas' => $empresas->orderBy('nombre')->get(),
            'sucursales' => $sucursales->orderBy('sucursales.nombre')->get()
        ];
    }

    // Autoriza el registro objetivo antes de tocar sus datos personales.
    public static function autorizarGestion($objetivo, $usuario)
    {
        if (!$usuario) abort(403);
        if (self::esControl($objetivo) && !self::esControl($usuario)) {
            abort(403, 'No tiene permiso para gestionar este usuario.');
        }
        if (!self::esSuper($usuario) &&
            (!(int) $usuario->idsucursal ||
                (int) $objetivo->idsucursal !== (int) $usuario->idsucursal ||
                (int) $objetivo->idrol === 4)) {
            abort(403, 'Solo puede gestionar usuarios de su sucursal que no sean superadministradores.');
        }
    }

    /**
     * La sucursal indicada determina la empresa del nuevo usuario.
     * Validar el punto de venta por su sucursal, no por el campo NIT
     * de punto_ventas (que en los datos históricos puede no corresponder).
     */
    public static function validarAsignacion($idrol, $idsucursal, $idpuntoventa, $usuario, $nombreUsuario)
    {
        if (!$usuario) abort(403);
        foreach ([$idrol, $idsucursal, $idpuntoventa] as $valor) {
            if (!filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                abort(422, 'Seleccione un rol, una sucursal y un punto de venta válidos.');
            }
        }
        if (!self::esSuper($usuario) &&
            ((int) $idrol === 4 || (int) $idsucursal !== (int) $usuario->idsucursal)) {
            abort(403, 'No puede asignar un superadministrador ni otra sucursal.');
        }
        if (!self::esControl($usuario) && is_string($nombreUsuario) &&
            strcasecmp(trim($nombreUsuario), 'controlsistema') === 0) {
            abort(403, 'No puede utilizar ese nombre de usuario.');
        }
        if (!DB::table('roles')->where('id', $idrol)->exists()) {
            abort(422, 'El rol seleccionado no existe.');
        }
        if (!DB::table('sucursales')
            ->join('empresas', 'sucursales.idempresa', '=', 'empresas.id')
            ->where('sucursales.id', $idsucursal)->exists()) {
            abort(422, 'La sucursal seleccionada no tiene una empresa válida.');
        }
        if (!DB::table('punto_ventas')->where('id', $idpuntoventa)
            ->where('idsucursal', $idsucursal)->exists()) {
            abort(422, 'El punto de venta no pertenece a la sucursal seleccionada.');
        }
    }
}
