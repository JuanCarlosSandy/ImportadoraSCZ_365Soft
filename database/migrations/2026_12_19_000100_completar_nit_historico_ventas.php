<?php

use App\Services\LegadoMultiempresa;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

class CompletarNitHistoricoVentas extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('ventas','nit_emisor') || !Schema::hasColumn('ventas','contexto_emisor')) {
            throw new \RuntimeException('Instale primero las migraciones de contexto y NIT emisor.');
        }
        if (DB::table('ventas')->exists()) {
            // La auditoría previa verificó los XML, el NIT y las sucursales.
            // Conservar los emisores ya identificados y limitar el backfill al corte confirmado.
            $nit = LegadoMultiempresa::exigirCorte('ventas');
            $cfg = LegadoMultiempresa::configuracion();
            if (DB::table('ventas')->whereNotNull('nit_emisor')->where('nit_emisor','<>','')
                ->where('nit_emisor','<>',$nit)->exists()) {
                throw new \RuntimeException('Hay ventas con otro NIT. No se reasignará su emisor.');
            }
            DB::table('ventas')->where('id','<=',$cfg->idventa_legado_max)
                ->where(function ($q) { $q->whereNull('nit_emisor')->orWhere('nit_emisor',''); })
                ->update(['nit_emisor'=>$nit]);
        }

        Schema::table('ventas', function (Blueprint $table) {
            $table->index('nit_emisor', 'ventas_nit_emisor_filtro_idx');
        });
    }

    public function down()
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->dropIndex('ventas_nit_emisor_filtro_idx');
        });
        // No borrar el NIT histórico; revertir datos solo restaurando el respaldo.
    }
}
