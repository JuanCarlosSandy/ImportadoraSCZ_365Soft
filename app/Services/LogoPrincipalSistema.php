<?php

namespace App\Services;

use App\Empresa;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Identidad visual GLOBAL. Ningún documento fiscal debe obtener su logo de aquí.
 * La ruta pública fija sigue siendo compatible con todos los reportes existentes.
 */
class LogoPrincipalSistema
{
    const RUTA = 'img/logoPrincipal.png';

    private static function configuracion($bloquear = false)
    {
        $query = DB::table('configuracion_trabajos')->orderBy('id');
        if ($bloquear) $query->lockForUpdate();
        $filas = $query->limit(2)->get();
        if ($filas->count() !== 1) {
            abort(409, 'Se requiere un único registro de configuración general para elegir el logo principal.');
        }
        return $filas->first();
    }

    /** Mientras no se haya publicado otro logo, el PNG general pertenece a la empresa original. */
    public static function usaLogoLegado()
    {
        // Una vez publicada una preferencia, el archivo general deja de ser un logo fiscal.
        return !DB::table('configuracion_trabajos')->whereNotNull('idempresa_logo_principal')->exists();
    }

    public static function idSeleccionado()
    {
        $config = self::configuracion();
        return $config->idempresa_logo_principal === null
            ? EmpresaInstalacion::idOriginal() : (int) $config->idempresa_logo_principal;
    }

    // Evita caché sin almacenar imágenes en BD. También funciona antes de iniciar sesión.
    public static function url()
    {
        $ruta = public_path(self::RUTA);
        $hash = is_file($ruta) ? @hash_file('sha256', $ruta) : false;
        return asset(self::RUTA) . ($hash ? '?v=' . substr($hash, 0, 16) : '');
    }

    public static function nombre()
    {
        try {
            $empresa = Empresa::find(self::idSeleccionado());
            return $empresa && trim((string) $empresa->nombre) !== '' ? $empresa->nombre : 'Sistema de Gestión';
        } catch (\Throwable $e) {
            return 'Sistema de Gestión';
        }
    }

    public static function estado()
    {
        $id = self::idSeleccionado();
        $empresa = Empresa::find($id);
        $origen = LogoEmpresa::rutaDisco($empresa);
        $destino = public_path(self::RUTA);
        $a = $origen && is_file($origen) ? @hash_file('sha256', $origen) : false;
        $b = is_file($destino) ? @hash_file('sha256', $destino) : false;
        return [
            'idempresa' => $id,
            'url' => self::url(),
            'sincronizado' => (bool) ($a && $b && $a === $b),
        ];
    }

    /** Serializar elección global y cambios de logos individuales, en el mismo servidor. */
    public static function conBloqueo(callable $accion)
    {
        $archivo = @fopen(storage_path('app/logo_principal.lock'), 'c');
        if (!$archivo) abort(500, 'No se pudo abrir el bloqueo de configuración de logos.');
        try {
            if (!flock($archivo, LOCK_EX)) abort(500, 'No se pudo bloquear la configuración de logos.');
            return $accion();
        } finally {
            flock($archivo, LOCK_UN);
            fclose($archivo);
        }
    }

    private static function esPng($ruta)
    {
        if (!$ruta || !is_file($ruta)) return false;
        $datos = @getimagesize($ruta);
        return $datos && !empty($datos[0]) && !empty($datos[1]) && $datos[2] === IMAGETYPE_PNG;
    }

    /**
     * Copiar el logo original antes de alterar la imagen compartida.
     * Se confirma esta copia en BD antes de publicar cualquier otro logo.
     */
    private static function preservarEmpresaOriginal()
    {
        DB::transaction(function () {
            $original = Empresa::where('id', EmpresaInstalacion::idOriginal())->lockForUpdate()->firstOrFail();
            $ruta = LogoEmpresa::rutaPublica($original);
            if (LogoEmpresa::esPropio($original->id, $ruta) && self::esPng(public_path($ruta))) return;

            if ($ruta !== LogoEmpresa::ARCHIVO_LEGADO) {
                abort(422, 'Registre primero un logo propio válido para la empresa original. No se reemplazará el principal.');
            }
            $nuevo = LogoEmpresa::adoptarLegado($original);
            $original->logo = $nuevo;
            $original->save();
        });
    }

    /** Copia temporal en la MISMA carpeta para reemplazo sin eliminar primero el destino. */
    private static function copiaTemporal($origen)
    {
        $directorio = public_path('img');
        $tmp = @tempnam($directorio, '.logo_');
        if (!$tmp || realpath(dirname($tmp)) !== realpath($directorio)) {
            if ($tmp && is_file($tmp)) @unlink($tmp);
            throw new \RuntimeException('No se pudo crear el archivo temporal del logo.');
        }
        try {
            if (!@copy($origen, $tmp)) throw new \RuntimeException('No se pudo copiar el logo.');
            $permisos = @fileperms(public_path(self::RUTA));
            @chmod($tmp, $permisos !== false ? ($permisos & 0777) : 0644);
            return $tmp;
        } catch (\Throwable $e) {
            @unlink($tmp);
            throw $e;
        }
    }

    /** Llamar bajo conBloqueo(). Solo recibe un ID de empresa, nunca una ruta del cliente. */
    public static function seleccionar($id)
    {
        $id = (int) $id;
        self::configuracion(); // fallar antes de modificar imágenes si la configuración no es única
        $empresa = Empresa::findOrFail($id);
        $ruta = LogoEmpresa::rutaPublica($empresa);
        if (!$ruta || ($id !== EmpresaInstalacion::idOriginal() && !self::esPng(public_path($ruta)))) {
            abort(422, 'La empresa seleccionada debe tener un logo registrado y válido.');
        }

        self::preservarEmpresaOriginal();
        $empresa = Empresa::findOrFail($id);
        $ruta = LogoEmpresa::rutaPublica($empresa);
        if (!LogoEmpresa::esPropio($id, $ruta) || !self::esPng(public_path($ruta))) {
            abort(422, 'La empresa seleccionada debe tener su propio logo PNG válido.');
        }

        $destino = public_path(self::RUTA);
        $nuevo = self::copiaTemporal(public_path($ruta));
        $respaldo = null;
        $publicado = false;

        try {
            if (is_file($destino)) $respaldo = self::copiaTemporal($destino);
            DB::transaction(function () use ($id, $destino, $nuevo, &$publicado) {
                $config = self::configuracion(true);
                // En ningún caso borrar primero el logo anterior.
                if (!@rename($nuevo, $destino)) {
                    throw new \RuntimeException('No se pudo reemplazar el logo principal.');
                }
                $publicado = true;
                DB::table('configuracion_trabajos')->where('id', $config->id)
                    ->update(['idempresa_logo_principal' => $id]);
            });
        } catch (\Throwable $e) {
            // La empresa 1 ya tiene una copia independiente confirmada.
            // Si la transacción falla, intentar restaurar la copia global anterior.
            if ($publicado) {
                if ($respaldo && !@rename($respaldo, $destino)) {
                    Log::error('No se pudo restaurar el logo principal; queda un respaldo local.', ['archivo' => basename($respaldo)]);
                    $respaldo = null; // no borrar el único respaldo
                } elseif (!$respaldo) {
                    @unlink($destino);
                }
            }
            throw $e;
        } finally {
            if (is_file($nuevo)) @unlink($nuevo);
            if ($respaldo && is_file($respaldo)) @unlink($respaldo);
        }
        clearstatcache(true, $destino);
        return self::estado();
    }
}
