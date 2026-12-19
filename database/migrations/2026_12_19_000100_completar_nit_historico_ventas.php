<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CompletarNitHistoricoVentas extends Migration
{
    // Confirmado por el responsable: los registros antiguos sin evidencia de otro NIT
    // corresponden a la empresa original. No usar como valor automático en ventas futuras.
    const NIT_ORIGINAL = '8678007010';

    public function up()
    {
        if (!DB::table('empresas')->where('nit', self::NIT_ORIGINAL)->exists()) {
            throw new \RuntimeException('No existe el NIT original confirmado. No se modificaron las ventas.');
        }

        if (!Schema::hasColumn('ventas', 'nit_emisor') ||
            !Schema::hasColumn('ventas', 'contexto_emisor')) {
            throw new \RuntimeException('Instale primero las migraciones de contexto y NIT emisor de ventas.');
        }

        $ultimoId = 0;
        $asignados = 0;
        $conflictos = 0;
        $hayOffline = Schema::hasTable('factura_fuera_lineas');
        $colXmlOffline = $hayOffline && Schema::hasColumn('factura_fuera_lineas', 'productos');
        $hayIntentos = Schema::hasTable('siat_intentos_factura');

        // Avanzar por ID aunque el UPDATE elimine la fila de la condición de búsqueda.
        do {
            $ventas = DB::table('ventas')->where('id', '>', $ultimoId)
                ->where(function ($query) {
                    $query->whereNull('nit_emisor')->orWhere('nit_emisor', '');
                })->orderBy('id')->limit(250)->get(['id', 'nit_emisor', 'contexto_emisor']);
            if ($ventas->isEmpty()) break;
            $ids = $ventas->pluck('id')->all();

            $facturas = DB::table('facturas')->whereIn('idventa', $ids)
                ->get(['idventa', 'productos'])->groupBy('idventa');
            $offline = $hayOffline ? DB::table('factura_fuera_lineas')->whereIn('idventa', $ids)
                ->get($colXmlOffline ? ['idventa', 'productos'] : ['idventa'])->groupBy('idventa') : collect();
            $intentos = $hayIntentos ? DB::table('siat_intentos_factura')->whereIn('idventa', $ids)
                ->get(['idventa', 'nit'])->groupBy('idventa') : collect();

            foreach ($ventas as $venta) {
                $ultimoId = (int) $venta->id;
                $nits = [];
                $evidenciaIncompleta = false;
                $contexto = trim((string) $venta->contexto_emisor);
                if ($contexto !== '') {
                    $snapshot = json_decode($contexto, true);
                    $nit = is_array($snapshot) ? trim((string) ($snapshot['nit'] ?? '')) : '';
                    if ($this->nitValido($nit)) $nits[$nit] = true;
                    else $evidenciaIncompleta = true;
                }

                foreach ([$facturas->get($venta->id, []), $offline->get($venta->id, [])] as $documentos) {
                    foreach ($documentos as $documento) {
                        $xml = !empty($documento->productos)
                            ? @simplexml_load_string((string) $documento->productos, 'SimpleXMLElement', LIBXML_NONET)
                            : false;
                        $nit = $xml ? trim((string) $xml->cabecera->nitEmisor) : '';
                        if ($this->nitValido($nit)) $nits[$nit] = true;
                        else $evidenciaIncompleta = true;
                    }
                }
                foreach ($intentos->get($venta->id, []) as $intento) {
                    $nit = trim((string) $intento->nit);
                    if ($this->nitValido($nit)) $nits[$nit] = true;
                    else $evidenciaIncompleta = true;
                }

                // No inventar un emisor si el documento o los datos históricos son contradictorios.
                if (count($nits) > 1 || ($evidenciaIncompleta && !$nits)) {
                    $conflictos++;
                    continue;
                }

                $nit = $nits ? (string) key($nits) : self::NIT_ORIGINAL;
                $asignados += DB::table('ventas')->where('id', $venta->id)
                    ->where(function ($query) {
                        $query->whereNull('nit_emisor')->orWhere('nit_emisor', '');
                    })->update(['nit_emisor' => $nit]);
            }
        } while (true);

        Schema::table('ventas', function (Blueprint $table) {
            $table->index('nit_emisor', 'ventas_nit_emisor_filtro_idx');
        });

        Log::info('Backfill unico de NIT historico de ventas', [
            'asignados' => $asignados,
            'sin_identificar_por_revision' => $conflictos,
        ]);
    }

    private function nitValido($nit)
    {
        return is_string($nit) && preg_match('/^[0-9]{1,32}$/D', $nit) && ltrim($nit, '0') !== '';
    }

    public function down()
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->dropIndex('ventas_nit_emisor_filtro_idx');
        });
        // No borrar el NIT histórico: puede haber sido utilizado después de la migración.
        // La reversión de datos exige el respaldo previo, no un UPDATE masivo a NULL.
    }
}
