<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateSiatCodigosVentaTable extends Migration
{
    public function up()
    {
        Schema::create('siat_codigos_venta', function (Blueprint $table) {
            $table->string('clave', 64)->primary();
            $table->string('nit', 32);
            $table->string('codigo_sucursal', 16);
            $table->string('codigo_punto_venta', 16);
            $table->longText('datos');
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('siat_codigos_venta');
    }
}
