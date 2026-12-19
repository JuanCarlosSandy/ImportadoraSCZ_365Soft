<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateSiatIntentosFacturaTable extends Migration
{
    public function up()
    {
        Schema::create('siat_intentos_factura', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('idventa')->index();
            $table->unsignedBigInteger('idusuario');
            $table->string('nit', 32);
            $table->string('codigo_sucursal', 16);
            $table->string('codigo_punto_venta', 16);
            $table->string('cuf', 128)->unique();
            $table->string('estado', 24);
            $table->longText('datos'); // XML y metadatos fiscales para recuperar una respuesta perdida
            $table->text('mensaje')->nullable();
            $table->timestamps();
        });
    }

    public function down()
    {
        // No eliminar en producción sin respaldar: contiene evidencia de envíos fiscales.
        Schema::dropIfExists('siat_intentos_factura');
    }
}
