<?php

namespace App\Services;

use App\Empresa;
use App\PuntoVenta;
use App\Sucursales;
use Illuminate\Support\Facades\Crypt;

/**
 * Contexto efímero para una venta. No modifica users ni la sesión de Laravel.
 */
class ContextoVentaTemporal
{
    public static function datos($usuario, $idsucursal, $idpuntoventa)
    {
        if ((int) $usuario->idrol !== 4) {
            abort(403, 'Solo el superadministrador puede seleccionar otra sucursal.');
        }

        $sucursal = Sucursales::where('id', $idsucursal)->where('condicion', 1)->first();
        $empresa = $sucursal ? Empresa::find($sucursal->idempresa) : null;
        $punto = $sucursal ? PuntoVenta::where('id', $idpuntoventa)
            ->where('idsucursal', $sucursal->id)->where('estado', 1)->first() : null;

        if (!$sucursal || !$empresa || !$punto) {
            abort(422, 'Seleccione una sucursal y un punto de venta activos de la misma empresa.');
        }

        return [$sucursal, $empresa, $punto];
    }

    public static function firma($usuario, $sucursal, $empresa, $punto)
    {
        return hash('sha256', json_encode([
            (int) $usuario->id, (int) $sucursal->id, (int) $empresa->id,
            (string) $empresa->nit, (string) $sucursal->codigoSucursal,
            $punto ? (int) $punto->id : null,
            $punto ? (string) $punto->codigoPuntoVenta : null,
            hash('sha256', (string) $empresa->token_siat)
        ]));
    }

    public static function emitir($usuario, $sucursal, $empresa, $punto)
    {
        return Crypt::encrypt([
            'usuario' => (int) $usuario->id,
            'sucursal' => (int) $sucursal->id,
            'punto' => (int) $punto->id,
            'firma' => self::firma($usuario, $sucursal, $empresa, $punto),
            'nonce' => bin2hex(random_bytes(16)),
            'expira' => time() + 4 * 3600,
        ]);
    }

    public static function resolver($usuario, $token)
    {
        if ((int) $usuario->idrol !== 4) abort(403, 'No tiene permiso para cambiar de sucursal.');
        try {
            $datos = Crypt::decrypt($token);
        } catch (\Throwable $e) {
            abort(409, 'El contexto de venta es inválido. Pulse Nuevo otra vez.');
        }
        if (!is_array($datos) || !isset($datos['usuario'], $datos['sucursal'], $datos['punto'],
            $datos['firma'], $datos['nonce'], $datos['expira']) ||
            (int) $datos['usuario'] !== (int) $usuario->id ||
            (int) $datos['expira'] < time()) {
            abort(409, 'El contexto de venta expiró o no pertenece al usuario.');
        }

        list($sucursal, $empresa, $punto) = self::datos($usuario, $datos['sucursal'], $datos['punto']);
        if (!hash_equals(self::firma($usuario, $sucursal, $empresa, $punto), (string) $datos['firma'])) {
            abort(409, 'Cambió la configuración de la sucursal o del NIT. Seleccione nuevamente.');
        }
        return [$datos, $sucursal, $empresa, $punto];
    }

    public static function usuarioOperativo($usuario, $sucursal, $punto)
    {
        // Clonar para que el usuario original no se modifique en memoria.
        $operativo = clone $usuario;
        $operativo->idsucursal = $sucursal->id;
        $operativo->idpuntoventa = $punto->id;
        // No dejar estos atributos dirty: un save de otro campo no debe persistirlos.
        $operativo->syncOriginal();
        // Las relaciones deben reflejar la selección y no objetos previamente cargados.
        $operativo->setRelations([]);
        $operativo->setRelation('sucursal', $sucursal);

        return $operativo;
    }

    public static function aplicarSolicitud($usuario, $request)
    {
        $token = $request->header('X-Venta-Contexto');
        if (!$token) return $usuario;
        list($datos, $sucursal, $empresa, $punto) = self::resolver($usuario, $token);
        return self::usuarioOperativo($usuario, $sucursal, $punto);
    }
}
