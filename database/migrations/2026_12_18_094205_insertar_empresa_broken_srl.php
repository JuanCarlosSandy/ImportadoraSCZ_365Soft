<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class InsertarEmpresaBrokenSrl extends Migration
{
    public function up()
    {
        // Evitar registros duplicados por NIT.
        $existe = DB::table('empresas')
            ->where('nit', '713374029')
            ->exists();

        if ($existe) {
            return;
        }

        DB::table('empresas')->insert([
            'nombre'      => 'Broken S.R.L',
            'direccion'   => 'UNIDAD VECINAL: 81, AVENIDA: CUMAVI',
            'telefono'    => '64425506',
            'email'       => 'empresa@gmail.com',
            'nit'         => '713374029',
            'razonSocial' => 'Roto S.R.L.',
            'token_siat'  => 'eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzUxMiJ9.eyJzdWIiOiJjcmlzdGlhbnB1cmkyMDI2QGdtYWlsLmNvbSIsImNvZGlnb1Npc3RlbWEiOiI3NzUzNTU0NkI3MTJERDQwOUQ3QTM4NyIsIm5pdCI6Ikg0c0lBQUFBQUFBQUFETTNORFkyTnpFd3NnUUFFeElOQkFrQUFBQT0iLCJpZCI6NjM3Mjg1MCwiZXhwIjoxODI5MTE5NTkxLCJpYXQiOjE3OTc1OTc5NjEsIm5pdERlbGVnYWRvIjo1MTUzNjEwMDEyLCJzdWJzaXN0ZW1hIjoiU0ZFIn0.DHh70Q3zLoATc45VdltnFSm-p0ROdF6on13U969im_dde6RSodlIywYzjt2DgLW8YVvXOO0bHtS9Rb_nopQR8w',
            'logo'        => null,
            'licencia'    => 'si',
            'created_at'  => Carbon::now(),
            'updated_at'  => Carbon::now(),
        ]);
    }

    public function down()
    {
        // No eliminar automáticamente la empresa,
        // porque podría tener operaciones asociadas.
    }
}