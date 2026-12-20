<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class AmbienteSiatInstalacion
{
    public static function codigo()
    {
        $filas = DB::table('configuracion_trabajos')->limit(2)->get();
        $codigo = $filas->count() === 1 ? (int) $filas->first()->codigo_ambiente_siat : 0;
        if (!in_array($codigo, [1, 2], true)) {
            abort(409, 'Configure el ambiente SIAT de la instalación antes de emitir.');
        }
        return $codigo;
    }

    public static function wsdl($servicio)
    {
        if (!in_array($servicio, ['FacturacionCodigos', 'FacturacionSincronizacion',
            'ServicioFacturacionCompraVenta', 'FacturacionOperaciones'], true)) {
            throw new \InvalidArgumentException('Servicio SIAT no reconocido.');
        }
        $host = self::codigo() === 1
    ? 'siatrest.impuestos.gob.bo'
    : 'pilotosiatservicios.impuestos.gob.bo';
        return 'https://' . $host . '/v2/' . $servicio . '?wsdl';
    }
}
