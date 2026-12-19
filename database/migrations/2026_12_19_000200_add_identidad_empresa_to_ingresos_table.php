<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

class AddIdentidadEmpresaToIngresosTable extends Migration
{
    // Confirmado por el responsable antes de habilitar el nuevo NIT en Compras:
    // todas las compras existentes pertenecen al NIT original.
    const NIT_ORIGINAL = '8678007010';

    public function up()
    {
        if (!DB::table('empresas')->where('nit', self::NIT_ORIGINAL)->exists()) {
            throw new \RuntimeException('No existe el NIT original de las compras. No se modificó la tabla ingresos.');
        }

        Schema::table('ingresos', function (Blueprint $table) {
            // Sin FK ni valor predeterminado: conservar el identificador histórico
            // aunque luego cambie o se retire una empresa/sucursal.
            $table->unsignedInteger('idsucursal')->nullable();
            $table->string('nit_empresa', 32)->nullable();
            $table->index(['nit_empresa', 'idsucursal', 'idalmacen'], 'ingresos_empresa_sucursal_almacen_idx');
        });

        // La sucursal histórica se recupera del almacén, NO del vendedor
        // ni de la caja (la caja anterior pudo pertenecer a otra sucursal).
        // Se asume que los almacenes históricos conservan su sucursal.
        // Si no existe esa relación, se deja idsucursal NULL para revisar.
        // No alterar compras ya identificadas, montos, existencias ni caja.
        DB::update(
            'UPDATE ingresos i
             LEFT JOIN almacens a ON i.idalmacen = a.id
             LEFT JOIN sucursales s ON a.sucursal = s.id
             SET i.idsucursal = COALESCE(i.idsucursal, s.id),
                 i.nit_empresa = ?
             WHERE i.nit_empresa IS NULL OR i.nit_empresa = ?',
            [self::NIT_ORIGINAL, '']
        );
    }

    public function down()
    {
        // El rollback elimina los nuevos campos de identidad histórica.
        // Respaldar los datos antes de revertir la migración.
        Schema::table('ingresos', function (Blueprint $table) {
            $table->dropIndex('ingresos_empresa_sucursal_almacen_idx');
            $table->dropColumn(['idsucursal', 'nit_empresa']);
        });
    }
}
