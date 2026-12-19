<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

class AddNitEmisorToVentasTable extends Migration
{
    public function up()
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->string('nit_emisor', 32)->nullable();
            $table->index(['idsucursal', 'tipo_comprobante', 'nit_emisor'], 'ventas_correlativo_nit_idx');
        });

        // Recuperar identidad fiscal únicamente de evidencia histórica (snapshot o XML).
        // No se modifica idsucursal, num_comprobante ni ningún documento fiscal.
        DB::table('ventas')->select('id', 'contexto_emisor')
            ->where('tipo_comprobante', 'FACTURA')->orderBy('id')
            ->chunk(200, function ($ventas) {
                $ids = $ventas->pluck('id')->all();
                $facturas = DB::table('facturas')->whereIn('idventa', $ids)->get(['idventa','productos'])
                    ->groupBy('idventa');
                foreach ($ventas as $venta) {
                    $snapshot = json_decode((string) $venta->contexto_emisor, true);
                    $nit = is_array($snapshot) ? trim((string) ($snapshot['nit'] ?? '')) : '';
                    $nitsXml = [];
                    foreach ($facturas->get($venta->id, []) as $factura) {
                        $xml = @simplexml_load_string((string) $factura->productos, 'SimpleXMLElement', LIBXML_NONET);
                        $nitXml = $xml ? trim((string) $xml->cabecera->nitEmisor) : '';
                        if (preg_match('/^[0-9]{1,32}$/', $nitXml)) $nitsXml[$nitXml] = true;
                    }
                    // El XML fiscal es evidencia de mayor prioridad. Si hay conflicto, no adivinar.
                    if (count($nitsXml) > 1) continue;
                    if (count($nitsXml) === 1) {
                        $nitXml = (string) key($nitsXml);
                        if ($nit !== '' && $nit !== $nitXml) continue;
                        $nit = $nitXml;
                    }
                    if (preg_match('/^[0-9]{1,32}$/', $nit)) {
                        DB::table('ventas')->where('id', $venta->id)->update(['nit_emisor' => $nit]);
                    }
                }
            });
    }

    public function down()
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->dropIndex('ventas_correlativo_nit_idx');
            $table->dropColumn('nit_emisor');
        });
    }
}
