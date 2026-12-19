<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddIdempresaLogoPrincipalToConfiguracionTrabajos extends Migration
{
    public function up()
    {
        Schema::table('configuracion_trabajos', function (Blueprint $table) {
            // NULL = aún no se ha elegido explícitamente, conservar el logo legado.
            $table->unsignedInteger('idempresa_logo_principal')->nullable();
        });
    }

    public function down()
    {
        Schema::table('configuracion_trabajos', function (Blueprint $table) {
            $table->dropColumn('idempresa_logo_principal');
        });
    }
}
