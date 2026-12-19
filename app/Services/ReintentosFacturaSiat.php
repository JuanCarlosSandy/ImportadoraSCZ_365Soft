<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Historial de envíos de FACTURA computarizada en línea.
 * Usar dentro del bloqueo fiscal de CodigosSiatVenta.
 */
class ReintentosFacturaSiat
{
    public static function ultimo($idventa)
    {
        return DB::table('siat_intentos_factura')->where('idventa', $idventa)
            ->orderBy('id', 'desc')->first();
    }

    public static function registrar($venta, $usuario, $empresa, $sucursal, $punto, $cuf, array $datos)
    {
        $json = json_encode($datos, JSON_UNESCAPED_UNICODE);
        if ($json === false) abort(500, 'No se pudo preservar el envío fiscal antes de enviarlo.');
        return DB::table('siat_intentos_factura')->insertGetId([
            'idventa' => $venta->id,
            'idusuario' => $usuario->id,
            'nit' => (string) $empresa->nit,
            'codigo_sucursal' => (string) $sucursal->codigoSucursal,
            'codigo_punto_venta' => (string) $punto->codigoPuntoVenta,
            'cuf' => $cuf,
            'estado' => 'ENVIANDO',
            'datos' => $json,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function estado($id, $estado, $mensaje = null)
    {
        DB::table('siat_intentos_factura')->where('id', $id)->update([
            'estado' => $estado,
            'mensaje' => $mensaje,
            'updated_at' => now(),
        ]);
    }

    private static function soap($servicio, $metodo, $parametros, $empresa)
    {
        $host = CodigosSiatVenta::AMBIENTE === 1
            ? 'https://siatservicios.impuestos.gob.bo'
            : 'https://pilotosiatservicios.impuestos.gob.bo';
        try {
            $cliente = new \SoapClient($host . '/v2/' . $servicio . '?wsdl', [
                'stream_context' => stream_context_create([
                    'http' => [
                        'header' => 'apikey: TokenApi ' . $empresa->token_siat,
                        'timeout' => 10,
                    ],
                ]),
                'connection_timeout' => 10,
                'cache_wsdl' => WSDL_CACHE_NONE,
            ]);
            return $cliente->{$metodo}($parametros);
        } catch (\Throwable $e) {
            // No registrar requests, credenciales ni XML del cliente en el log.
            Log::warning('SIAT: consulta fiscal no concluyente', ['metodo' => $metodo, 'nit' => (string) $empresa->nit]);
            abort(502, 'SIAT no respondió a la consulta de ' . $metodo . '. No se envió una nueva factura.');
        }
    }

    private static function identidad($empresa, $sucursal, $punto)
    {
        return [
            'codigoAmbiente' => CodigosSiatVenta::AMBIENTE,
            'codigoSistema' => CodigosSiatVenta::SISTEMA,
            'nit' => $empresa->nit,
            'codigoSucursal' => $sucursal->codigoSucursal,
            'codigoPuntoVenta' => $punto->codigoPuntoVenta,
            'cuis' => $_SESSION['scuis'],
        ];
    }

    public static function consultar($cuf, $empresa, $sucursal, $punto)
    {
        $params = array_merge(self::identidad($empresa, $sucursal, $punto), [
            'codigoDocumentoSector' => 1,
            'codigoEmision' => 1,
            'codigoModalidad' => CodigosSiatVenta::MODALIDAD,
            'cufd' => $_SESSION['scufd'],
            'tipoFacturaDocumento' => 1,
            'cuf' => $cuf,
        ]);
        $res = self::soap('ServicioFacturacionCompraVenta', 'verificacionEstadoFactura',
            ['SolicitudServicioVerificacionEstadoFactura' => $params], $empresa);
        $r = $res->RespuestaServicioFacturacion ?? null;
        if (!$r) return 'INCIERTA';
        $codigo = (int) ($r->codigoEstado ?? 0);
        if (
            in_array($codigo, [690, 908], true) &&
            ($r->transaccion ?? false) === true
        ) {
            return 'VALIDADA';
        }
        // 924: la factura no existe. Exigir resultado explícito, no inferir de una excepción.
        $codigos = self::codigosMensajes($r);
        if (($codigo === 924 || in_array(924, $codigos, true)) &&
            !array_diff($codigos, [924]) && in_array($codigo, [0, 902, 904, 924], true)) {
            return 'NO_ENCONTRADA';
        }
        if ($codigo === 905 || in_array(936, $codigos, true)) return 'ANULADA';
        return 'INCIERTA';
    }

    public static function codigosMensajes($r)
    {
        $lista = $r->mensajesList ?? $r->codigosRespuestas ?? [];
        if (!is_array($lista) || isset($lista['codigo'])) $lista = [$lista];
        $codigos = [];
        foreach ($lista as $fila) {
            $fila = (array) $fila;
            if (isset($fila['codigo'])) $codigos[] = (int) $fila['codigo'];
        }
        return $codigos;
    }

    private static function catalogo($metodo, $clave, $empresa, $sucursal, $punto)
    {
        $res = self::soap('FacturacionSincronizacion', $metodo,
            ['SolicitudSincronizacion' => self::identidad($empresa, $sucursal, $punto)], $empresa);
        foreach ((array) $res as $respuesta) {
            if (!is_object($respuesta) || empty($respuesta->transaccion) || !isset($respuesta->{$clave})) continue;
            $lista = $respuesta->{$clave};
            return is_array($lista) ? $lista : [$lista];
        }
        abort(502, 'No se obtuvo el catálogo SIAT de ' . $metodo . ' para el NIT emisor.');
    }

    public static function leyenda(array $actividades, $empresa, $sucursal, $punto)
    {
        $lista = self::catalogo('sincronizarListaLeyendasFactura', 'listaLeyendas', $empresa, $sucursal, $punto);
        $actividades = array_map('strval', $actividades);
        $leyendas = [];
        foreach ($lista as $fila) {
            if (in_array((string) ($fila->codigoActividad ?? ''), $actividades, true) &&
                !empty($fila->descripcionLeyenda)) {
                $leyendas[] = (string) $fila->descripcionLeyenda;
            }
        }
        if (!$leyendas) abort(422, 'No hay leyendas del SIAT asociadas a las actividades de esta factura.');
        return $leyendas[array_rand($leyendas)];
    }

    // No equiparar idtipo_pago interno al clasificador fiscal SIAT.
    // Para QR y compuesto se selecciona únicamente una coincidencia inequívoca de su catálogo.
    public static function metodoPago($venta, $empresa, $sucursal, $punto)
    {
        $tipo = (int) $venta->idtipo_pago;
        if ((int) $venta->idtipo_venta === 1 && $tipo === 1) return 1;
        if (!in_array($tipo, [1, 7, 13], true)) {
            abort(422, 'El medio de pago original requiere revisión fiscal especializada (tarjeta, gift card u otro).');
        }
        $lista = self::catalogo('sincronizarParametricaTipoMetodoPago', 'listaCodigos', $empresa, $sucursal, $punto);
        $posibles = [];
        $alternativos = [];
        foreach ($lista as $fila) {
            $descripcion = strtoupper(strtr(trim((string) ($fila->descripcion ?? '')), [
                'É' => 'E', 'é' => 'E', 'Á' => 'A', 'á' => 'A', 'Í' => 'I', 'í' => 'I',
                'Ó' => 'O', 'ó' => 'O', 'Ú' => 'U', 'ú' => 'U',
            ]));
            $descripcion = preg_replace('/[^A-Z0-9]+/', ' ', $descripcion);
            $descripcion = trim($descripcion);
            $coincide = false;
            if ((int) $venta->idtipo_venta === 2) {
                $coincide = in_array($descripcion, ['CREDITO', 'VENTA A CREDITO', 'A CREDITO', 'PAGO POSTERIOR'], true);
            } elseif ($tipo === 7) {
                $coincide = in_array($descripcion, ['QR', 'PAGO QR', 'PAGO POR QR', 'PAGO MEDIANTE QR', 'PAGO CON QR'], true);
            } elseif ($tipo === 13) {
                $coincide = in_array($descripcion, ['EFECTIVO QR', 'QR EFECTIVO', 'EFECTIVO PAGO QR', 'PAGO QR EFECTIVO', 'EFECTIVO PAGO POR QR', 'PAGO POR QR EFECTIVO', 'EFECTIVO PAGO CON QR', 'PAGO CON QR EFECTIVO'], true);
            }
            if ($coincide && isset($fila->codigoClasificador)) $posibles[] = (int) $fila->codigoClasificador;
            // En Broken el tipo 7 representa Transferencia / QR; el 13 efectivo + transferencia / QR.
            if ((int) $venta->idtipo_venta === 1 && isset($fila->codigoClasificador) &&
                (($tipo === 7 && in_array($descripcion, ['TRANSFERENCIA BANCARIA', 'TRANSFERENCIA'], true)) ||
                ($tipo === 13 && in_array($descripcion, ['EFECTIVO TRANSFERENCIA BANCARIA', 'TRANSFERENCIA BANCARIA EFECTIVO', 'EFECTIVO TRANSFERENCIA', 'TRANSFERENCIA EFECTIVO'], true)))) {
                $alternativos[] = (int) $fila->codigoClasificador;
            }
        }
        $posibles = array_values(array_unique($posibles ?: $alternativos));
        if (count($posibles) !== 1 || $posibles[0] <= 0) {
            abort(422, 'No se pudo identificar inequívocamente el método de pago original en SIAT. No se emitió la factura.');
        }
        return $posibles[0];
    }
}
