<?php

use App\Services\LegadoMultiempresa;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PrepararActualizacionMultiempresaSeeder extends Seeder
{
    public function run()
    {
        if (DB::table('migrations')->whereIn('migration', [
            '2026_12_18_120000_create_categoria_empresa_siat_table',
            '2026_12_19_000100_completar_nit_historico_ventas',
            '2026_12_19_000200_add_identidad_empresa_to_ingresos_table',
        ])->exists()) {
            throw new \RuntimeException('Ya comenzó la migración de identidad. No recalcule el corte histórico.');
        }
        $config = LegadoMultiempresa::configuracion();
        $empresas = DB::table('empresas')->limit(2)->get();
        if ($empresas->count() !== 1) {
            throw new \RuntimeException('Este paso es solo para la base anterior a multiempresa. No aplique a una base con varios NIT.');
        }
        $empresa = $empresas->first();
        if ($config->idempresa_original && (int) $config->idempresa_original !== (int) $empresa->id) {
            throw new \RuntimeException('La identidad original previamente configurada es diferente.');
        }
        $this->command->info('Ejecute con la aplicación en mantenimiento y sin procesos de ventas/compras.');
        $nit = trim((string) $this->command->ask('Confirme el NIT de la única empresa histórica'));
        if ($nit !== (string) $empresa->nit) throw new \RuntimeException('El NIT no coincide con la base.');
        $ambiente = trim((string) $this->command->ask('Ambiente SIAT confirmado en el código anterior (1=producción, 2=piloto)'));
        if (!in_array($ambiente, ['1','2'], true)) throw new \RuntimeException('Ambiente inválido.');
        if ($config->codigo_ambiente_siat && (int) $config->codigo_ambiente_siat !== (int) $ambiente) {
            throw new \RuntimeException('No se permite cambiar el ambiente fiscal existente.');
        }
        $a = LegadoMultiempresa::auditoria($empresa);
        $this->command->info('Ventas: ' . $a['ventas'] . ' | compras: ' . $a['compras']);
        $this->command->info('Suma ventas: ' . $a['total_ventas'] . ' | suma compras: ' . $a['total_compras']);
        $this->command->info('Últimos IDs: ventas ' . $a['idventa'] . ' / ingresos ' . $a['idingreso']);
        if (!$this->command->confirm('¿Confirma respaldo, mantenimiento y que TODAS estas operaciones pertenecen al NIT original?', false)) {
            throw new \RuntimeException('Actualización no confirmada.');
        }
        DB::transaction(function () use ($config, $empresa, $nit, $ambiente, $a) {
            DB::table('configuracion_trabajos')->where('id',$config->id)->lockForUpdate()->first();
            if ((int) DB::table('ventas')->max('id') !== $a['idventa'] ||
                (int) DB::table('ingresos')->max('id') !== $a['idingreso'] ||
                DB::table('ventas')->count() !== $a['ventas'] || DB::table('ingresos')->count() !== $a['compras']) {
                throw new \RuntimeException('Las operaciones cambiaron. Requiere mantenimiento efectivo.');
            }
            DB::table('configuracion_trabajos')->where('id', $config->id)->update([
                'idempresa_original' => $empresa->id,
                'legado_nit_original_confirmado' => true,
                'nit_legado_confirmado' => $nit,
                'idventa_legado_max' => $a['idventa'],
                'idingreso_legado_max' => $a['idingreso'],
                'codigo_ambiente_siat' => (int) $ambiente,
            ]);
        });
        $this->command->info('Corte registrado. Mantenga el sistema en mantenimiento y ejecute las migraciones pendientes.');
    }
}
