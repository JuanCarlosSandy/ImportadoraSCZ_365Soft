<?php

namespace App\Services;

use App\Empresa;
use Illuminate\Support\Facades\DB;

/** Identidad persistente de la instalación. Nunca depende del usuario ni del logo elegido. */
class EmpresaInstalacion
{
    private static function configuracion()
    {
        $filas = DB::table('configuracion_trabajos')->limit(2)->get();
        if ($filas->count() !== 1 || !$filas->first()->idempresa_original) {
            abort(409, 'Configure la empresa original de esta instalación.');
        }
        return $filas->first();
    }

    public static function idOriginal()
    {
        return (int) self::configuracion()->idempresa_original;
    }

    public static function esOriginal($empresa)
    {
        return $empresa && (int) $empresa->id === self::idOriginal();
    }

    public static function nitValido($nit)
    {
        return preg_match('/^[0-9]{1,32}$/D', (string) $nit) === 1 && ltrim((string) $nit, '0') !== '';
    }

    public static function nitLegado($idventa)
    {
        $config = self::configuracion();
        if (!(bool) $config->legado_nit_original_confirmado || $config->idventa_legado_max === null ||
            !$idventa || (int) $idventa > (int) $config->idventa_legado_max) return null;
        $nit = trim((string) $config->nit_legado_confirmado);
        return self::nitValido($nit) ? $nit : null;
    }
}
