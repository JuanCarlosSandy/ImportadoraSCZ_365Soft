<?php

namespace App\Services;

use App\Empresa;

/**
 * Selección histórica del logo para los documentos de ventas.
 * Nunca inferir la empresa a partir de la sucursal actual ni del usuario que imprime.
 */
class LogoDocumentoVenta
{
    private static function empresaPorNit($nit)
    {
        $nit = trim((string) $nit);
        if ($nit === '' || !ctype_digit($nit) || strlen($nit) > 32) return null;
        $empresas = Empresa::where('nit', $nit)->limit(2)->get();
        if ($empresas->count() !== 1) return null;
        $empresa = $empresas->first();
        // Comprobar la identidad de forma exacta, incluso si la columna nit es numérica.
        return (string) $empresa->nit === $nit ? $empresa : null;
    }

    public static function factura($nitXml)
    {
        // El NIT del XML fiscal es la identidad de emisión, incluso si la sucursal migró.
        return LogoEmpresa::rutaDisco(self::empresaPorNit($nitXml));
    }

    public static function nota($venta)
    {
        $nit = trim((string) $venta->nit_emisor);
        $raw = trim((string) $venta->contexto_emisor);
        $contexto = $raw !== '' ? json_decode($raw, true) : null;

        // Si hay un contexto explícito pero corrupto, no adivinar el NIT.
        if ($raw !== '' && $raw !== 'null' && !is_array($contexto)) return null;

        $idHistorico = null;
        if (is_array($contexto)) {
            $nitHistorico = trim((string) ($contexto['nit'] ?? ''));
            if ($nit !== '' && $nitHistorico !== '' && $nit !== $nitHistorico) return null;
            if ($nit === '') $nit = $nitHistorico;

            if (array_key_exists('idempresa', $contexto)) {
                $id = (string) $contexto['idempresa'];
                if (!ctype_digit($id) || (int) $id < 1) return null;
                $idHistorico = (int) $id;
            }
        }

        // Confirmado para Broken: las ventas anteriores sin NIT ni contexto
        // pertenecían al NIT original. Nunca usar la asociación actual de sucursales.
        if ($nit === '') {
            if ($idHistorico !== null) return null; // Hay identidad incompleta, no asumir.
            $nit = CorrelativoFacturaVenta::NIT_ORIGINAL;
        }

        $empresa = self::empresaPorNit($nit);
        if (!$empresa || ($idHistorico !== null && (int) $empresa->id !== $idHistorico)) return null;
        return LogoEmpresa::rutaDisco($empresa);
    }

    /** Ajusta el logo a una caja física en milímetros conservando la relación de aspecto. */
    public static function dimensiones($ruta, $anchoMaximo, $altoMaximo)
    {
        if (!is_string($ruta) || !is_file($ruta) || $anchoMaximo <= 0 || $altoMaximo <= 0) return null;
        $datos = @getimagesize($ruta);
        if (!$datos || empty($datos[0]) || empty($datos[1]) || $datos[2] !== IMAGETYPE_PNG) return null;
        $factor = min($anchoMaximo / $datos[0], $altoMaximo / $datos[1]);
        return [(float) ($datos[0] * $factor), (float) ($datos[1] * $factor)];
    }
}
