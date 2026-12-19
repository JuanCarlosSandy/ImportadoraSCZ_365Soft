<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateSiatAnulacionesFacturaTable extends Migration
{
    public function up()
    {
        Schema::create('siat_anulaciones_factura', function (Blueprint $table) {
            $table->bigIncrements('id');
            // Una única máquina de estados por venta; no permite duplicar su reversión.
            $table->unsignedBigInteger('idventa')->unique();
            $table->unsignedBigInteger('idfactura')->unique();
            $table->unsignedBigInteger('idusuario');
            $table->string('nit', 32);
            $table->string('cuf', 128)->unique();
            $table->string('codigo_sucursal_emision', 16);
            $table->string('codigo_punto_emision', 16);
            $table->unsignedBigInteger('idsucursal_operacion');
            $table->unsignedBigInteger('idpuntoventa_operacion');
            $table->string('codigo_sucursal_operacion', 16);
            $table->string('codigo_punto_operacion', 16);
            $table->unsignedInteger('motivo');
            $table->string('reposicion', 16);
            $table->string('estado', 32);
            $table->unsignedInteger('intentos')->default(1);
            $table->unsignedInteger('codigo_siat')->nullable();
            $table->string('mensaje', 255)->nullable();
            $table->dateTime('enviado_at');
            $table->timestamps();
        });
    }

    public function down()
    {
        // Respaldar antes de revertir. No borrar evidencia de anulaciones en producción.
        Schema::dropIfExists('siat_anulaciones_factura');
    }
}
