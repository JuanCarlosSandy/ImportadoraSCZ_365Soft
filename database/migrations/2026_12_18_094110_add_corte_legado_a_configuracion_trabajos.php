<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCorteLegadoAConfiguracionTrabajos extends Migration
{
    public function up()
    {
        Schema::table('configuracion_trabajos', function (Blueprint $table) {
            $table->string('nit_legado_confirmado', 32)->nullable();
            $table->unsignedBigInteger('idventa_legado_max')->nullable();
            $table->unsignedBigInteger('idingreso_legado_max')->nullable();
            $table->unsignedTinyInteger('codigo_ambiente_siat')->nullable();
        });
    }

    public function down()
    {
        throw new \RuntimeException('Conserve la identidad fiscal y el corte histórico; use el respaldo para revertir.');
    }
}
