<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

class CreateCategoriaEmpresaSiatTable extends Migration
{
    public function up()
    {
        // Una instalación nueva no tiene categorías ni homologaciones históricas.
        // Crear la estructura aunque el NIT definitivo aún no se haya configurado.
        $hayCategorias = DB::table('categorias')->exists();
        $idempresa = null;
        if ($hayCategorias) {
            $idempresa = DB::table('configuracion_trabajos')->value('idempresa_original');
            if (!$idempresa || !DB::table('empresas')->where('id', $idempresa)->exists()) {
                throw new \RuntimeException('Identifique la empresa original antes de migrar categorías existentes.');
            }
        }

        $tipoCategoria = $this->tipoId('categorias');
        $tipoEmpresa = $this->tipoId('empresas');

        Schema::create('categoria_empresa_siat', function (Blueprint $table) use ($tipoCategoria, $tipoEmpresa) {
            $table->increments('id');

            // Coincidir con el tamaño y signo de las PK existentes de MySQL.
            $colCategoria = $table->{$tipoCategoria['metodo']}('idcategoria');
            $colEmpresa = $table->{$tipoEmpresa['metodo']}('idempresa');
            if ($tipoCategoria['unsigned']) $colCategoria->unsigned();
            if ($tipoEmpresa['unsigned']) $colEmpresa->unsigned();

            $table->string('actividadEconomica', 32);
            $table->string('codigoProductoSin', 32);
            $table->timestamps();

            $table->unique(['idcategoria', 'idempresa'], 'categoria_empresa_siat_unica');
            $table->index('idempresa');
            $table->foreign('idcategoria', 'categoria_empresa_siat_categoria_fk')
                ->references('id')->on('categorias')->onDelete('restrict');
            $table->foreign('idempresa', 'categoria_empresa_siat_empresa_fk')
                ->references('id')->on('empresas')->onDelete('restrict');
        });

        if (!$hayCategorias) return;

        try {
            // Conservar la configuración de la empresa antigua.
            DB::transaction(function () use ($idempresa) {
                DB::table('categorias')->select('id', 'actividadEconomica', 'codigoProductoSin')
                    ->orderBy('id')
                    ->chunk(200, function ($categorias) use ($idempresa) {
                        $datos = [];
                        $fecha = date('Y-m-d H:i:s');

                        foreach ($categorias as $categoria) {
                            $actividad = trim((string) $categoria->actividadEconomica);
                            $producto = trim((string) $categoria->codigoProductoSin);

                            // No inventar códigos donde no existe homologación completa.
                            if (!preg_match('/^[0-9]{1,32}$/', $actividad) ||
                                !preg_match('/^[0-9]{1,32}$/', $producto) ||
                                ltrim($actividad, '0') === '' || ltrim($producto, '0') === '') {
                                continue;
                            }

                            $datos[] = [
                                'idcategoria' => $categoria->id,
                                'idempresa' => $idempresa,
                                'actividadEconomica' => $actividad,
                                'codigoProductoSin' => $producto,
                                'created_at' => $fecha,
                                'updated_at' => $fecha,
                            ];
                        }

                        if (!empty($datos)) {
                            DB::table('categoria_empresa_siat')->insert($datos);
                        }
                    });
            });
        } catch (\Exception $e) {
            // MySQL no revierte automáticamente el DDL al revertir los datos.
            Schema::dropIfExists('categoria_empresa_siat');
            throw $e;
        }
    }

    private function tipoId($tabla)
    {
        // Los únicos nombres provienen de las constantes en up(), nunca de la petición.
        $columna = DB::selectOne("SHOW COLUMNS FROM `{$tabla}` LIKE 'id'");
        $tipo = $columna ? strtolower($columna->Type) : '';

        $metodos = [
            'bigint' => 'bigInteger',
            'int' => 'integer',
            'mediumint' => 'mediumInteger',
            'smallint' => 'smallInteger',
            'tinyint' => 'tinyInteger',
        ];

        foreach ($metodos as $mysql => $metodo) {
            if (preg_match('/^' . $mysql . '(?:\(|\s|$)/', $tipo)) {
                return ['metodo' => $metodo, 'unsigned' => strpos($tipo, 'unsigned') !== false];
            }
        }

        throw new \RuntimeException("No se pudo determinar el tipo de clave de {$tabla}.id.");
    }

    public function down()
    {
        // Evitar eliminar configuraciones por NIT ya registradas en producción.
        if (Schema::hasTable('categoria_empresa_siat') && DB::table('categoria_empresa_siat')->exists()) {
            throw new \RuntimeException('La tabla contiene configuraciones fiscales. Respaldarlas y planificar la reversión antes de eliminarla.');
        }

        Schema::dropIfExists('categoria_empresa_siat');
    }
}
