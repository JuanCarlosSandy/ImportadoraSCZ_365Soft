<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

class AddEmpresaOriginalAConfiguracionTrabajos extends Migration
{
    public function up()
    {
        Schema::table('configuracion_trabajos', function (Blueprint $table) {
            // Es la identidad de arranque de la instalación, no el logo principal.
            $table->unsignedInteger('idempresa_original')->nullable();
            $table->boolean('legado_nit_original_confirmado')->default(false);
        });
        $config = DB::table('configuracion_trabajos')->limit(2)->get();
        $empresas = DB::table('empresas')->select('id')->limit(2)->get();
        // En una BD nueva, la migración inicial ya registró la única empresa genérica.
        // Si hay varias, no adivinar la empresa original por su NIT, ID u orden.
        if ($config->count() === 1 && $empresas->count() === 1) {
            DB::table('configuracion_trabajos')->where('id', $config->first()->id)
                ->update(['idempresa_original' => $empresas->first()->id]);
        }
    }

    public function down()
    {
        Schema::table('configuracion_trabajos', function (Blueprint $table) {
            $table->dropColumn(['idempresa_original', 'legado_nit_original_confirmado']);
        });
    }
}
