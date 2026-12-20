<?php

namespace App\Services;

use App\Http\Controllers\SiatController;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Registro compartido de códigos del SIAT para ventas en línea.
 * No utiliza el usuario ni la sesión como clave fiscal.
 * El ambiente se obtiene de la configuración persistente de la instalación.
 */
class CodigosSiatVenta
{
    public static function ambiente() { return AmbienteSiatInstalacion::codigo(); }
    const MODALIDAD = 2;
    const SISTEMA = '77535546B712DD409D7A387';

    private static function clave($empresa, $sucursal, $punto)
    {
        return hash('sha256', implode('|', [
            self::ambiente(), self::MODALIDAD, self::SISTEMA,
            (string) $empresa->nit, (int) $sucursal->codigoSucursal, (int) $punto->codigoPuntoVenta
        ]));
    }

    // Un único emisor puede generar/renovar los códigos o enviar una factura
    // a la vez, por esta identidad fiscal y en la misma instancia MySQL.
    public static function conBloqueo($empresa, $sucursal, $punto, callable $accion)
    {
        $nombre = 'siat:' . substr(self::clave($empresa, $sucursal, $punto), 0, 59);
        $conexion = DB::connection();
        $resultado = $conexion->select('SELECT GET_LOCK(?, 15) AS adquirido', [$nombre], false);
        if ((int) ($resultado[0]->adquirido ?? 0) !== 1) {
            abort(503, 'Otra operación fiscal está en curso en este punto de venta. Aguarde un momento.');
        }
        try {
            return $accion();
        } finally {
            $conexion->select('SELECT RELEASE_LOCK(?) AS liberado', [$nombre], false);
        }
    }

    private static function leer($empresa, $sucursal, $punto)
    {
        $fila = DB::table('siat_codigos_venta')
            ->where('clave', self::clave($empresa, $sucursal, $punto))->first();
        $datos = $fila ? json_decode($fila->datos, true) : [];
        if (!is_array($datos) || ($datos['credencial'] ?? null) !== hash('sha256', (string) $empresa->token_siat)) {
            return ['credencial' => hash('sha256', (string) $empresa->token_siat)];
        }
        return $datos;
    }

    private static function guardar($empresa, $sucursal, $punto, array $datos)
    {
        $clave = self::clave($empresa, $sucursal, $punto);
        $tabla = DB::table('siat_codigos_venta');
        $valores = [
            'nit' => (string) $empresa->nit,
            'codigo_sucursal' => (string) $sucursal->codigoSucursal,
            'codigo_punto_venta' => (string) $punto->codigoPuntoVenta,
            'datos' => json_encode($datos, JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ];
        if (DB::table('siat_codigos_venta')->where('clave', $clave)->exists()) {
            $tabla->where('clave', $clave)->update($valores);
        } else {
            $tabla->insert(array_merge($valores, ['clave' => $clave, 'created_at' => now()]));
        }
    }

    private static function vigente($fecha, $segundos = 0)
    {
        if (!$fecha) return false;
        try {
            return Carbon::parse($fecha, 'America/La_Paz')->gt(Carbon::now('America/La_Paz')->addSeconds($segundos));
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function aplicarCuis($firma, array $datos)
    {
        $codigoAnterior = $_SESSION['scuis'] ?? null;
        if (($_SESSION['venta_siat_contexto'] ?? null) !== $firma ||
            $codigoAnterior !== $datos['cuis']) {
            self::limpiarCufdSesion();
        }
        $_SESSION['scuis'] = $datos['cuis'];
        $_SESSION['venta_siat_contexto'] = $firma;
        $_SESSION['venta_cuis_respuesta'] = (object) [
            'RespuestaCuis' => (object) [
                'codigo' => $datos['cuis'],
                'fechaVigencia' => $datos['cuis_vigencia'],
                'transaccion' => $datos['cuis_transaccion'] ?? true,
            ]
        ];
    }

    private static function limpiarCufdSesion()
    {
        unset($_SESSION['scufd'], $_SESSION['scodigoControl'], $_SESSION['sdireccion'],
            $_SESSION['sfechaVigenciaCufd']);
    }

    // Llamar siempre desde conBloqueo; no usar un CUIS cacheado por navegador.
    public static function cuisBloqueado($empresa, $sucursal, $punto, $firma)
    {
        $datos = self::leer($empresa, $sucursal, $punto);
        if (empty($datos['cuis']) || !self::vigente($datos['cuis_vigencia'] ?? null, 60)) {
            $siat = new SiatController();
            $res = $siat->cuis($punto->codigoPuntoVenta, $sucursal->codigoSucursal,
                $empresa->nit, $empresa->token_siat);
            $respuesta = $res->RespuestaCuis ?? null;
            if (!$respuesta || empty($respuesta->codigo)) {
                self::limpiarCufdSesion();
                unset($_SESSION['scuis'], $_SESSION['venta_siat_contexto'], $_SESSION['venta_cuis_respuesta']);
                abort(502, 'No se pudo obtener CUIS del NIT y punto de venta seleccionados.');
            }
            // Sin fecha válida no se presume una vigencia de un año.
            $vigencia = $respuesta->fechaVigencia ?? null;
            if ($vigencia && !self::vigente($vigencia)) {
                self::limpiarCufdSesion();
                unset($_SESSION['scuis'], $_SESSION['venta_siat_contexto'], $_SESSION['venta_cuis_respuesta']);
                abort(502, 'El CUIS devuelto por SIAT no está vigente.');
            }
            $datos = [
                'credencial' => hash('sha256', (string) $empresa->token_siat),
                'cuis' => (string) $respuesta->codigo,
                'cuis_vigencia' => $vigencia ?: Carbon::now('America/La_Paz')->addHour()->toIso8601String(),
                'cuis_transaccion' => (bool) ($respuesta->transaccion ?? true),
            ];
            self::guardar($empresa, $sucursal, $punto, $datos);
        }
        self::aplicarCuis($firma, $datos);
        return $datos;
    }

    // Llamar siempre desde conBloqueo. CUFD, control y dirección son un conjunto indivisible.
    public static function cufdBloqueado($empresa, $sucursal, $punto, $firma)
    {
        $datos = self::cuisBloqueado($empresa, $sucursal, $punto, $firma);
        if (empty($datos['cufd']) || empty($datos['codigo_control']) ||
            !self::vigente($datos['cufd_vigencia'] ?? null, 60)) {
            self::limpiarCufdSesion();
            // Invalidar localmente antes de solicitar: si el servicio falla no usar un código obsoleto.
            unset($datos['cufd'], $datos['codigo_control'], $datos['direccion'], $datos['cufd_vigencia']);
            self::guardar($empresa, $sucursal, $punto, $datos);
            $siat = new SiatController();
            $res = $siat->cufd($punto->codigoPuntoVenta, $sucursal->codigoSucursal,
                $empresa->nit, $empresa->token_siat);
            $respuesta = $res->RespuestaCufd ?? null;
            if (!$respuesta || empty($respuesta->transaccion) || empty($respuesta->codigo) ||
                empty($respuesta->codigoControl) || !self::vigente($respuesta->fechaVigencia ?? null, 60)) {
                abort(502, 'No se pudo obtener CUFD vigente del NIT y punto de venta seleccionados.');
            }
            $datos['cufd'] = (string) $respuesta->codigo;
            $datos['codigo_control'] = (string) $respuesta->codigoControl;
            $datos['direccion'] = (string) ($respuesta->direccion ?? '');
            $datos['cufd_vigencia'] = (string) $respuesta->fechaVigencia;
            self::guardar($empresa, $sucursal, $punto, $datos);
            Log::info('SIAT: CUFD actualizado para identidad fiscal', [
                'nit' => (string) $empresa->nit,
                'codigoSucursal' => $sucursal->codigoSucursal,
                'codigoPuntoVenta' => $punto->codigoPuntoVenta,
                'huellaCufd' => substr(hash('sha256', $datos['cufd']), 0, 12),
                'vigencia' => $datos['cufd_vigencia']
            ]);
        }

        // Mantener compatibilidad con el SiatController que consume PHP session.
        $_SESSION['scufd'] = $datos['cufd'];
        $_SESSION['scodigoControl'] = $datos['codigo_control'];
        $_SESSION['sdireccion'] = $datos['direccion'] ?? '';
        $_SESSION['sfechaVigenciaCufd'] = $datos['cufd_vigencia'];
        return [
            'transaccion' => true,
            'codigo' => $datos['cufd'],
            'codigoControl' => $datos['codigo_control'],
            'direccion' => $datos['direccion'] ?? '',
            'fechaVigencia' => $datos['cufd_vigencia'],
        ];
    }

    // Sólo ante rechazo explícito por CUF/CUFD. No reenvía la venta.
    public static function invalidarCufdBloqueado($empresa, $sucursal, $punto, $cufdUsado)
    {
        $datos = self::leer($empresa, $sucursal, $punto);
        if (($datos['cufd'] ?? null) === $cufdUsado) {
            unset($datos['cufd'], $datos['codigo_control'], $datos['direccion'], $datos['cufd_vigencia']);
            self::guardar($empresa, $sucursal, $punto, $datos);
        }
        self::limpiarCufdSesion();
    }
}
