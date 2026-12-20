<?php

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Alta voluntaria de otro NIT en la misma instalación. No cambia la empresa original. */
class RegistrarEmpresaSeeder extends Seeder
{
    public function run()
    {
        $this->command->info('Registrar una empresa adicional. No se trasladan sucursales, compras ni ventas.');
        $nombre = $this->texto('Nombre comercial (max. 50)', 50);
        $razon = $this->texto('Razón social', 255);
        $nit = trim((string) $this->command->ask('NIT de la empresa adicional'));
        if (!preg_match('/^[0-9]{1,20}$/D', $nit) || ltrim($nit, '0') === '') {
            throw new \RuntimeException('NIT inválido.');
        }
        $direccion = $this->texto('Dirección (max. 150)', 150);
        $telefono = $this->texto('Teléfono (max. 8)', 8);
        $email = $this->texto('Correo (max. 50)', 50);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new \RuntimeException('Correo inválido.');
        $token = trim((string) $this->command->secret('Token SIAT de este NIT (opcional; Enter para registrar luego)'));
        if (strlen($token) > 1000) throw new \RuntimeException('El token supera la capacidad de la columna.');
        if (!$this->command->confirm('¿Registrar la empresa adicional?', false)) return;

        $id = DB::transaction(function () use ($nombre, $razon, $nit, $direccion, $telefono, $email, $token) {
            $filas = DB::table('configuracion_trabajos')->lockForUpdate()->limit(2)->get();
            if ($filas->count() !== 1 || !$filas->first()->idempresa_original ||
                !in_array((int) $filas->first()->codigo_ambiente_siat,[1,2],true)) {
                throw new \RuntimeException('Inicialice primero la instalación.');
            }
            $original = DB::table('empresas')->where('id', $filas->first()->idempresa_original)->first();
            if (!$original || !preg_match('/^[0-9]{1,20}$/D', (string) $original->nit) ||
                ltrim((string) $original->nit, '0') === '') {
                throw new \RuntimeException('Configure primero el NIT original.');
            }
            if (DB::table('empresas')->where('nit', $nit)->orWhere('nombre', $nombre)->exists()) {
                throw new \RuntimeException('Ya existe una empresa con ese NIT o nombre.');
            }
            return DB::table('empresas')->insertGetId([
                'nombre' => $nombre, 'razonSocial' => $razon, 'nit' => $nit,
                'direccion' => $direccion, 'telefono' => $telefono, 'email' => $email,
                'token_siat' => $token !== '' ? $token : null,
                'logo' => null, 'licencia' => 'si', 'created_at' => now(), 'updated_at' => now()
            ]);
        });
        $this->command->info('Empresa registrada con ID ' . $id . '. Configure sus sucursales, puntos de venta, logo y homologaciones antes de facturar.');
    }

    private function texto($pregunta, $maximo)
    {
        $valor = trim((string) $this->command->ask($pregunta));
        if ($valor === '' || mb_strlen($valor) > $maximo) throw new \RuntimeException('Dato vacío o demasiado largo: ' . $pregunta);
        return $valor;
    }
}
