<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Intervention\Image\Facades\Image;

class LogoEmpresa
{
    // Broken: el archivo general existente pertenece a la empresa original (ID 1).
    // Nunca mostrar ese mismo logo como si fuera el de la nueva S.R.L.
    const EMPRESA_LEGADO = 1;
    const ARCHIVO_LEGADO = 'img/logoPrincipal.png';

    public static function esPropio($id, $ruta)
    {
        return is_string($ruta) && preg_match(
            '/\Aimg\/empresas\/logo_' . (int) $id . '_[a-f0-9]{32}\.png\z/',
            $ruta
        ) === 1;
    }

    public static function rutaPublica($empresa)
    {
        if (!$empresa) return null;

        $ruta = trim((string) $empresa->logo);

        if ($ruta !== '') {
            // Solo rutas internas que corresponden a la empresa, sin URL remota ni traversal.
            if (self::esPropio($empresa->id, $ruta) ||
                ((int) $empresa->id === self::EMPRESA_LEGADO && $ruta === self::ARCHIVO_LEGADO &&
                    LogoPrincipalSistema::usaLogoLegado())) {
                return File::isFile(public_path($ruta)) ? $ruta : null;
            }
            return null;
        }

        if ((int) $empresa->id === self::EMPRESA_LEGADO && LogoPrincipalSistema::usaLogoLegado() &&
            File::isFile(public_path(self::ARCHIVO_LEGADO))) {
            return self::ARCHIVO_LEGADO;
        }

        return null;
    }

    public static function rutaDisco($empresa)
    {
        $ruta = self::rutaPublica($empresa);
        return $ruta ? public_path($ruta) : null;
    }

    public static function url($empresa)
    {
        $ruta = self::rutaPublica($empresa);
        return $ruta ? '/' . $ruta : null;
    }

    // Un nombre nuevo en cada carga evita caché y no puede sobrescribir el logo de otra empresa.
    public static function guardar($id, $archivo)
    {
        return self::guardarDesdeArchivo($id, $archivo->getRealPath());
    }

    public static function adoptarLegado($empresa)
    {
        if ((int) $empresa->id !== self::EMPRESA_LEGADO ||
            self::rutaPublica($empresa) !== self::ARCHIVO_LEGADO) {
            throw new \InvalidArgumentException('No hay logo general que adoptar para esta empresa.');
        }
        return self::guardarDesdeArchivo($empresa->id, public_path(self::ARCHIVO_LEGADO));
    }

    private static function guardarDesdeArchivo($id, $archivo)
    {
        $directorio = public_path('img/empresas');
        if (!File::isDirectory($directorio)) {
            File::makeDirectory($directorio, 0755, true, true);
        }
        $ruta = 'img/empresas/logo_' . (int) $id . '_' . bin2hex(random_bytes(16)) . '.png';

        try {
            Image::make($archivo)
                ->resize(1600, 1600, function ($constraint) {
                    $constraint->aspectRatio();
                    $constraint->upsize();
                })
                ->encode('png')
                ->save(public_path($ruta));

            if (!File::isFile(public_path($ruta))) {
                throw new \RuntimeException('No se guardó la imagen.');
            }
        } catch (\Throwable $e) {
            self::eliminarPropio($id, $ruta);
            throw $e;
        }

        return $ruta;
    }

    public static function eliminarPropio($id, $ruta)
    {
        // No borrar archivos de otra empresa, rutas arbitrarias ni logoPrincipal.png.
        if (self::esPropio($id, $ruta) && File::isFile(public_path($ruta))) {
            File::delete(public_path($ruta));
        }
    }
}
