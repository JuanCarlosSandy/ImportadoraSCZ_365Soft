<?php

use App\Services\EmpresaInstalacion;
use App\Services\LegadoMultiempresa;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class VerificarActualizacionMultiempresaSeeder extends Seeder
{
    public function run()
    {
        $cfg = LegadoMultiempresa::configuracion();
        $emp = DB::table('empresas')->where('id', $cfg->idempresa_original)->first();
        if (!$emp || !EmpresaInstalacion::nitValido($emp->nit) ||
            !in_array((int) $cfg->codigo_ambiente_siat,[1,2],true)) {
            throw new \RuntimeException('La instalación no tiene identidad original/ambiente válidos.');
        }

        $errores = 0;
        foreach (['ventas'=>'nit_emisor','ingresos'=>'nit_empresa'] as $tabla => $campo) {
            $sinNit = DB::table($tabla)->where(function ($q) use ($campo) {
                $q->whereNull($campo)->orWhere($campo,'');
            })->count();
            $sinEmpresa = DB::table($tabla . ' as o')->leftJoin('empresas as e','e.nit','=','o.'.$campo)
                ->whereNull('e.id')->count();
            $sinSucursal = DB::table($tabla . ' as o')->leftJoin('sucursales as s','s.id','=','o.idsucursal')
                ->whereNull('s.id')->count();
            $this->command->info($tabla.': '.DB::table($tabla)->count().' | suma total '.DB::table($tabla)->sum('total'));
            $this->command->info('Sin NIT: '.$sinNit.' | sin empresa registrada: '.$sinEmpresa.' | sin sucursal: '.$sinSucursal);
            $errores += $sinNit + $sinEmpresa + $sinSucursal;
        }
        $this->command->info('Homologaciones por empresa: '.DB::table('categoria_empresa_siat')->count());
        $this->command->info('Ambiente SIAT: '.(int)$cfg->codigo_ambiente_siat.' | Empresa original ID: '.(int)$emp->id);
        if ($errores) throw new \RuntimeException('Existen operaciones sin identidad completa. No habilite el sistema.');
        $this->command->info('Identidad de registros verificada. Compare conteos y sumas con el respaldo; aún faltan las pruebas funcionales.');
    }
}
