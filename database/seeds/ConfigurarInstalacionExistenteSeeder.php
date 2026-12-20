<?php

use App\Services\EmpresaInstalacion;
use App\Services\LegadoMultiempresa;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Actualiza solamente la configuración de una instalación ya migrada a multiempresa. */
class ConfigurarInstalacionExistenteSeeder extends Seeder
{
    public function run()
    {
        $cfg = LegadoMultiempresa::configuracion();
        foreach (['ventas'=>'nit_emisor','ingresos'=>'nit_empresa'] as $tabla=>$campo) {
            if (!Schema::hasColumn($tabla,$campo) || !Schema::hasColumn($tabla,'idsucursal') ||
                DB::table($tabla)->where(function ($q) use ($campo) {
                    $q->whereNull($campo)->orWhere($campo,'')->orWhereNull('idsucursal');
                })->exists()) {
                throw new \RuntimeException('La base ya migrada tiene operaciones sin identidad. Audite antes de seleccionar empresa original.');
            }
        }
        $nit = trim((string) $this->command->ask('NIT de la empresa ORIGINAL de esta instalación (no la empresa del logo)'));
        $emp = DB::table('empresas')->where('nit',$nit)->limit(2)->get();
        if (!EmpresaInstalacion::nitValido($nit) || $emp->count() !== 1 ||
            (string) $emp->first()->nit !== $nit ||
            ($cfg->idempresa_original && (int) $cfg->idempresa_original !== (int) $emp->first()->id)) {
            throw new \RuntimeException('Empresa original inválida o diferente de una identidad ya registrada.');
        }
        $ambiente = trim((string)$this->command->ask('Ambiente SIAT actualmente utilizado (1=producción, 2=piloto)'));
        if (!in_array($ambiente,['1','2'],true) ||
            ($cfg->codigo_ambiente_siat && (int)$cfg->codigo_ambiente_siat !== (int)$ambiente)) {
            throw new \RuntimeException('Ambiente inválido o diferente de la configuración actual.');
        }
        if (!$this->command->confirm('¿Guardar la configuración sin modificar las operaciones existentes?',false)) {
            throw new \RuntimeException('Configuración cancelada.');
        }
        DB::table('configuracion_trabajos')->where('id',$cfg->id)->update([
            'idempresa_original'=>$emp->first()->id,
            'codigo_ambiente_siat'=>(int)$ambiente,
        ]);
        $this->command->info('Configuración actualizada. Ejecute el verificador.');
    }
}
