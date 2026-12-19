<?php

namespace App\Services;

use App\Venta;
use App\Factura;
use App\FacturaFueraLinea;
use App\Empresa;
use App\PuntoVenta;
use App\Sucursales;
use App\Http\Controllers\SiatController;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Anulación de facturas computarizadas en línea del documento sector 1.
 * Los datos de emisión vienen del XML confirmado, no de la empresa actual
 * del usuario. El punto de operación puede ser otro del MISMO NIT.
 */
class AnulacionFiscalVenta
{
    public static function identidad($id, $usuario)
    {
        $venta = Venta::findOrFail($id);
        $rol = (int) $usuario->idrol;
        if (!in_array($rol, [1, 2, 4], true))
            abort(403, 'No tiene permiso para anular esta factura.');
        if (
            $rol !== 4 && ((int) $venta->idsucursal !== (int) $usuario->idsucursal ||
                ($rol === 2 && (int) $venta->idusuario !== (int) $usuario->id) ||
                Carbon::parse($venta->fecha_hora, 'America/La_Paz')->toDateString() !==
                Carbon::now('America/La_Paz')->toDateString())
        ) {
            abort(403, 'Solicite al superadministrador la anulación de esta factura.');
        }
        if ($venta->tipo_comprobante !== 'FACTURA')
            abort(422, 'La venta no es una factura.');
        if (!in_array((int) $venta->estado, [0, 1, 2], true))
            abort(409, 'El estado de la venta requiere revisión antes de anular.');
        if (FacturaFueraLinea::where('idventa', $venta->id)->exists()) {
            abort(409, 'Esta etapa no anula facturas emitidas fuera de línea.');
        }
        $facturas = Factura::where('idventa', $venta->id)->limit(2)->get();
        if ($facturas->count() !== 1)
            abort(409, 'La venta no tiene una única factura fiscal identificable.');
        $factura = $facturas->first();
        $xml = @simplexml_load_string((string) $factura->productos, 'SimpleXMLElement', LIBXML_NONET);
        if (!$xml || !isset($xml->cabecera))
            abort(409, 'No se pudo leer el XML de la factura original.');
        $cab = $xml->cabecera;
        $nit = trim((string) $cab->nitEmisor);
        $codigoSucursal = trim((string) $cab->codigoSucursal);
        $codigoPunto = trim((string) $cab->codigoPuntoVenta);
        $cuf = trim((string) $cab->cuf);
        if (
            !preg_match('/^[0-9]{1,32}$/D', $nit) || ltrim($nit, '0') === '' ||
            !self::codigoValido($codigoSucursal) || !self::codigoValido($codigoPunto) ||
            $cuf === '' || strlen($cuf) > 128 || $cuf !== (string) $factura->cuf ||
            !ctype_digit((string) $cab->numeroFactura) ||
            (int) $cab->numeroFactura !== (int) $factura->numeroFactura ||
            (int) $cab->codigoDocumentoSector !== 1 ||
            ($venta->nit_emisor && (string) $venta->nit_emisor !== $nit)
        ) {
            abort(409, 'El XML no coincide con la identidad fiscal registrada. Revise la factura.');
        }
        $snapshot = json_decode((string) $venta->contexto_emisor, true);
        if (
            is_array($snapshot) && (
                (isset($snapshot['nit']) && (string) $snapshot['nit'] !== $nit) ||
                (isset($snapshot['codigoSucursal']) && (string) $snapshot['codigoSucursal'] !== $codigoSucursal) ||
                (isset($snapshot['codigoPuntoVenta']) && (string) $snapshot['codigoPuntoVenta'] !== $codigoPunto)
            )
        )
            abort(409, 'La identidad del XML contradice el contexto histórico de la venta.');

        $empresas = Empresa::where('nit', $nit)->limit(2)->get();
        if ($empresas->count() !== 1 || !$empresas->first()->token_siat) {
            abort(409, 'Conserve la empresa del NIT emisor y sus credenciales SIAT vigentes.');
        }
        $empresa = $empresas->first();

        // Los demás roles no pueden usar otra empresa ni otro punto fiscal.
        if ($rol !== 4) {
            $sucursal = Sucursales::find($usuario->idsucursal);
            $punto = PuntoVenta::where('id', $usuario->idpuntoventa)->where('idsucursal', $usuario->idsucursal)->first();
            if (
                !$sucursal || (int) $sucursal->idempresa !== (int) $empresa->id ||
                (string) $sucursal->codigoSucursal !== $codigoSucursal ||
                !$punto || (string) $punto->codigoPuntoVenta !== $codigoPunto
            ) {
                abort(403, 'Solicite al superadministrador la anulación con el NIT y punto fiscal originales.');
            }
        }

        return [
            'venta' => $venta,
            'factura' => $factura,
            'empresa' => $empresa,
            'nit' => $nit,
            'cuf' => $cuf,
            'codigo_sucursal' => $codigoSucursal,
            'codigo_punto' => $codigoPunto
        ];
    }

    private static function codigoValido($codigo)
    {
        return preg_match('/^[0-9]{1,16}$/D', (string) $codigo);
    }

    public static function opciones(array $identidad, $usuario)
    {
        $query = DB::table('punto_ventas as p')
            ->join('sucursales as s', 'p.idsucursal', '=', 's.id')
            ->where('s.idempresa', $identidad['empresa']->id)
            ->where('s.condicion', 1)->where('p.estado', 1)
            ->select(
                's.id as idsucursal',
                's.nombre as sucursal',
                's.codigoSucursal',
                'p.id as idpuntoventa',
                'p.nombre as punto',
                'p.codigoPuntoVenta'
            )
            ->orderBy('s.nombre')->orderBy('p.id');
        if ((int) $usuario->idrol !== 4) {
            $query->where('s.id', $usuario->idsucursal)->where('p.id', $usuario->idpuntoventa);
        }
        $opciones = [];
        foreach ($query->get() as $fila) {
            if (!self::codigoValido($fila->codigoSucursal) || !self::codigoValido($fila->codigoPuntoVenta))
                continue;
            $opciones[] = [
                'idsucursal' => (int) $fila->idsucursal,
                'idpuntoventa' => (int) $fila->idpuntoventa,
                'sucursal' => $fila->sucursal,
                'punto' => $fila->punto,
                'codigoSucursal' => (string) $fila->codigoSucursal,
                'codigoPuntoVenta' => (string) $fila->codigoPuntoVenta,
                'original' => (int) $fila->idsucursal === (int) $identidad['venta']->idsucursal &&
                    (string) $fila->codigoSucursal === $identidad['codigo_sucursal'] &&
                    (string) $fila->codigoPuntoVenta === $identidad['codigo_punto'],
            ];
        }
        return $opciones;
    }

    public static function elegir(array $identidad, $usuario, $idsucursal, $idpuntoventa)
    {
        foreach (self::opciones($identidad, $usuario) as $opcion) {
            if ($opcion['idsucursal'] !== (int) $idsucursal || $opcion['idpuntoventa'] !== (int) $idpuntoventa)
                continue;
            $sucursal = Sucursales::where('id', $idsucursal)->where('idempresa', $identidad['empresa']->id)
                ->where('condicion', 1)->first();
            $punto = PuntoVenta::where('id', $idpuntoventa)->where('idsucursal', $idsucursal)
                ->where('estado', 1)->first();
            if (
                $sucursal && $punto &&
                (string) $sucursal->codigoSucursal === $opcion['codigoSucursal'] &&
                (string) $punto->codigoPuntoVenta === $opcion['codigoPuntoVenta']
            ) {
                return [$sucursal, $punto];
            }
        }
        abort(422, 'Seleccione un punto de venta activo del NIT emisor de la factura.');
    }

    private static function nombreBloqueo($id)
    {
        return 'anulacion:venta:' . (int) $id;
    }

    public static function conBloqueoVenta($id, callable $accion)
    {
        $nombre = self::nombreBloqueo($id);
        $conexion = DB::connection();
        $r = $conexion->select('SELECT GET_LOCK(?, 15) AS adquirido', [$nombre], false);
        if ((int) ($r[0]->adquirido ?? 0) !== 1)
            abort(503, 'Ya existe una anulación en curso para esta venta.');
        try {
            return $accion();
        } finally {
            $conexion->select('SELECT RELEASE_LOCK(?) AS liberado', [$nombre], false);
        }
    }

    // Verifica que el servidor pueda sostener simultáneamente el bloqueo por venta
    // y el bloqueo fiscal del punto de operación (MySQL 5.7+ / MariaDB compatible).
    public static function asegurarBloqueoVenta($id)
    {
        $r = DB::connection()->select('SELECT IS_USED_LOCK(?) = CONNECTION_ID() AS propio', [self::nombreBloqueo($id)], false);
        if ((int) ($r[0]->propio ?? 0) !== 1)
            abort(503, 'No se pudo asegurar el bloqueo de esta venta.');
    }

    public static function registro($id)
    {
        return DB::table('siat_anulaciones_factura')->where('idventa', $id)->first();
    }

    public static function comprobarRegistro($registro, array $identidad)
    {
        if (!$registro)
            return;
        if (
            (int) $registro->idfactura !== (int) $identidad['factura']->id ||
            (string) $registro->cuf !== $identidad['cuf'] || (string) $registro->nit !== $identidad['nit'] ||
            (string) $registro->codigo_sucursal_emision !== $identidad['codigo_sucursal'] ||
            (string) $registro->codigo_punto_emision !== $identidad['codigo_punto']
        ) {
            abort(409, 'Cambió la identidad fiscal de la factura. Revise el registro de anulación.');
        }
    }

    public static function registrarEnvio(array $identidad, $usuario, $sucursal, $punto, $motivo, $reposicion)
    {
        $id = $identidad['venta']->id;
        $previo = self::registro($id);
        self::comprobarRegistro($previo, $identidad);
        if ($previo && !in_array($previo->estado, ['RECHAZADA', 'VALIDADA_SIN_ANULAR'], true)) {
            abort(409, 'Resuelva primero la solicitud de anulación anterior.');
        }
        $ahora = Carbon::now('America/La_Paz');
        $datos = [
            'idusuario' => $usuario->id,
            'nit' => $identidad['nit'],
            'cuf' => $identidad['cuf'],
            'idfactura' => $identidad['factura']->id,
            'codigo_sucursal_emision' => $identidad['codigo_sucursal'],
            'codigo_punto_emision' => $identidad['codigo_punto'],
            'idsucursal_operacion' => $sucursal->id,
            'idpuntoventa_operacion' => $punto->id,
            'codigo_sucursal_operacion' => (string) $sucursal->codigoSucursal,
            'codigo_punto_operacion' => (string) $punto->codigoPuntoVenta,
            'motivo' => (int) $motivo,
            'reposicion' => $reposicion,
            'estado' => 'ENVIANDO',
            'intentos' => $previo ? ((int) $previo->intentos + 1) : 1,
            'codigo_siat' => null,
            'mensaje' => 'Solicitud de anulación preparada.',
            'enviado_at' => $ahora,
            'updated_at' => $ahora,
        ];
        if ($previo) {
            DB::table('siat_anulaciones_factura')->where('idventa', $id)->update($datos);
        } else {
            DB::table('siat_anulaciones_factura')->insert(array_merge($datos, ['idventa' => $id, 'created_at' => $ahora]));
        }
    }

    public static function estado($id, $estado, $codigo, $mensaje)
    {
        DB::table('siat_anulaciones_factura')->where('idventa', $id)->update([
            'estado' => $estado,
            'codigo_siat' => $codigo ?: null,
            'mensaje' => $mensaje,
            'updated_at' => Carbon::now('America/La_Paz')
        ]);
    }

    private static function respuesta($res)
    {
        $r = is_object($res) ? ($res->RespuestaServicioFacturacion ?? null) : null;
        if (!is_object($r))
            return [null, 0, []];
        return [$r, (int) ($r->codigoEstado ?? 0), ReintentosFacturaSiat::codigosMensajes($r)];
    }

    public static function clasificarConsulta($res)
    {
        list($r, $codigo, $mensajes) = self::respuesta($res);
        if (!$r)
            return ['INCIERTA', 0];
        if (
            in_array($codigo, [690, 908], true) &&
            ($r->transaccion ?? false) === true &&
            !array_diff($mensajes, [690, 908])
        ) {
            return ['VALIDADA', $codigo];
        }
        if (
            ($codigo === 905 && ($r->transaccion ?? false) === true && !array_diff($mensajes, [905, 936])) ||
            ($codigo === 936 && !array_diff($mensajes, [936])) ||
            (in_array(936, $mensajes, true) && !array_diff($mensajes, [936]) &&
                in_array($codigo, [0, 902, 904, 906, 936], true))
        ) {
            return ['ANULADA', $codigo ?: 936];
        }
        return ['INCIERTA', $codigo];
    }

    public static function clasificarEnvio($res)
    {
        list($r, $codigo, $mensajes) = self::respuesta($res);
        if ($r && ($r->transaccion ?? null) === true && $codigo === 905 && !array_diff($mensajes, [905, 936])) {
            return ['CONFIRMADA', 905];
        }
        if (
            $r && ($r->transaccion ?? null) === false && ($codigo || $mensajes) &&
            !in_array($codigo, [905, 936, 967, 991, 992, 995, 999], true) &&
            !array_intersect($mensajes, [905, 936, 967, 991, 992, 995, 999])
        ) {
            return ['RECHAZADA', $mensajes[0] ?? $codigo];
        }
        // 936, una excepción de red o cualquier resultado contradictorio necesita consulta.
        return ['INCIERTA', $codigo ?: ($mensajes[0] ?? 0)];
    }

    public static function consultar(array $identidad, $sucursal, $punto)
    {
        $siat = new SiatController();
        return self::clasificarConsulta($siat->verificacionEstadoFactura(
            $identidad['cuf'],
            $punto->codigoPuntoVenta,
            $sucursal->codigoSucursal,
            $identidad['nit'],
            $identidad['empresa']->token_siat,
            $_SESSION['scuis'],
            $_SESSION['scufd']
        ));
    }

    public static function enviar(array $identidad, $sucursal, $punto, $motivo)
    {
        $siat = new SiatController();
        return self::clasificarEnvio($siat->anulacionFactura(
            $identidad['cuf'],
            $motivo,
            $punto->codigoPuntoVenta,
            $sucursal->codigoSucursal,
            $identidad['nit'],
            $identidad['empresa']->token_siat,
            $_SESSION['scuis'],
            $_SESSION['scufd']
        ));
    }
}
