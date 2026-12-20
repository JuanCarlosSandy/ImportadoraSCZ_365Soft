<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class RemoveSiatLegacyDefaultsEmpresas extends Migration
{
    public function up()
    {
        // Quitar los defaults antiguos, NO los valores ya guardados de las empresas.
        DB::statement('ALTER TABLE `empresas` ALTER COLUMN `razonSocial` DROP DEFAULT, ALTER COLUMN `token_siat` DROP DEFAULT');
    }

    public function down()
    {
        // No restaurar valores predeterminados antiguos de credenciales.
    }
}
