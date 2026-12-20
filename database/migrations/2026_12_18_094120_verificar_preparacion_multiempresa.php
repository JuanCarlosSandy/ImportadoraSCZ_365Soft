<?php

use App\Services\LegadoMultiempresa;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class VerificarPreparacionMultiempresa extends Migration
{
    public function up()
    {
        // En una instalación realmente vacía no hay legado que certificar.
        if (!DB::table('ventas')->exists() && !DB::table('ingresos')->exists() &&
            !DB::table('categorias')->exists()) return;

        // Una base local ya migrada con varios NIT conserva sus registros existentes;
        // la verificación posterior comprobará su identidad y la selección original.
        $migradas = DB::table('migrations')->whereIn('migration', [
            '2026_12_18_120000_create_categoria_empresa_siat_table',
            '2026_12_19_000100_completar_nit_historico_ventas',
            '2026_12_19_000200_add_identidad_empresa_to_ingresos_table',
        ])->count();
        if ($migradas === 3) return;
        if ($migradas !== 0) throw new \RuntimeException('Actualización parcial detectada; revise el estado de migraciones antes de continuar.');

        $config = LegadoMultiempresa::configuracion();
        if (!in_array((int) $config->codigo_ambiente_siat, [1,2], true)) {
            throw new \RuntimeException('Ejecute primero PrepararActualizacionMultiempresaSeeder.');
        }
        LegadoMultiempresa::exigirCorte('ventas');
        LegadoMultiempresa::exigirCorte('ingresos');
    }
    public function down() {}
}
