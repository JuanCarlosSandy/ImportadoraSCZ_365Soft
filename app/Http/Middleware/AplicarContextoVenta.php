<?php

namespace App\Http\Middleware;

use App\Services\ContextoVentaTemporal;
use App\Almacen;
use Closure;
use Illuminate\Support\Facades\Auth;

/**
 * Solo se asigna a rutas operativas de ventas. El header nunca cambia el usuario en BD.
 * Compatibilidad con los métodos existentes que leen Auth y las claves SIAT en PHP session.
 */
class AplicarContextoVenta
{
    private $fiscales = [
        'scuis', 'scufd', 'scodigoControl', 'sdireccion', 'sfechaVigenciaCufd',
        'venta_siat_contexto', 'venta_cuis_respuesta'
    ];
    private $venta = ['sidAlmacen', 'sdetalle', 'sventaId', 'venta_registrada_id'];

    private function leer(array $claves)
    {
        $resultado = [];
        foreach ($claves as $clave) {
            if (array_key_exists($clave, $_SESSION)) $resultado[$clave] = $_SESSION[$clave];
        }
        return $resultado;
    }

    private function escribir(array $claves, array $valores)
    {
        foreach ($claves as $clave) {
            unset($_SESSION[$clave]);
            if (array_key_exists($clave, $valores)) $_SESSION[$clave] = $valores[$clave];
        }
    }

    public function handle($request, Closure $next)
    {
        $original = Auth::user();
        if (!$original) abort(401);
        $token = $request->header('X-Venta-Contexto');

        // Las solicitudes normales conservan el usuario habitual y la sesión fiscal habitual.
        if (!$token) return $next($request);

        list($scope, $sucursal, $empresa, $punto) = ContextoVentaTemporal::resolver($original, $token);
        $idAlmacen = $request->input('idAlmacen', $request->input('idalmacen'));
        if ($idAlmacen !== null && !Almacen::where('id', $idAlmacen)
            ->where('sucursal', $sucursal->id)->where('condicion', 1)->exists()) {
            abort(422, 'El almacén no pertenece a la sucursal de esta venta o está inactivo.');
        }

        if (session_status() !== PHP_SESSION_ACTIVE) session_start();
        $habitualFiscal = $this->leer($this->fiscales);
        $habitualVenta = $this->leer($this->venta);
        $firma = $scope['firma'];
        $nonce = $scope['nonce'];
        $id = (string) $original->id;

        // Cada formulario tiene su propio estado de registro. Los códigos se comparten solo
        // si tienen exactamente la misma identidad fiscal en esta sesión del navegador.
        if (!isset($_SESSION['venta_temporal_v2'][$id])) $_SESSION['venta_temporal_v2'][$id] = ['siat'=>[], 'ventas'=>[]];
        $estado = &$_SESSION['venta_temporal_v2'][$id];
        foreach ($estado['ventas'] as $key => $value) {
            if (($value['expira'] ?? 0) < time()) unset($estado['ventas'][$key]);
        }
        foreach ($estado['siat'] as $key => $value) {
            if (($value['expira'] ?? 0) < time()) unset($estado['siat'][$key]);
        }

        $mismaIdentidad = ($habitualFiscal['venta_siat_contexto'] ?? null) === $firma;
        $fiscal = $mismaIdentidad
            ? $habitualFiscal : ($estado['siat'][$firma]['datos'] ?? []);
        $venta = $estado['ventas'][$nonce]['datos'] ?? [];
        $this->escribir($this->fiscales, $fiscal);
        $this->escribir($this->venta, $venta);
        $operativo = ContextoVentaTemporal::usuarioOperativo($original, $sucursal, $punto);
        Auth::setUser($operativo);

        try {
            return $next($request);
        } finally {
            $fiscalActual = $this->leer($this->fiscales);
            $estado['siat'][$firma] = ['datos' => $fiscalActual, 'expira' => time() + 86400];
            $estado['ventas'][$nonce] = ['datos' => $this->leer($this->venta), 'expira' => $scope['expira']];
            // Restaurar otra identidad fiscal; si es la misma, conservar códigos vigentes.
            $this->escribir($this->fiscales, $mismaIdentidad ? $fiscalActual : $habitualFiscal);
            $this->escribir($this->venta, $habitualVenta);
            Auth::setUser($original);
        }
    }
}
