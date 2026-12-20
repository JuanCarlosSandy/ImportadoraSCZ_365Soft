<?php

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** Alta interactiva inicial; no contiene credenciales ni datos de clientes en el código. */
class InicializarClienteSeeder extends Seeder
{
    public function run()
    {
        $config = DB::table('configuracion_trabajos')->limit(2)->get();
        $empresas = DB::table('empresas')->limit(2)->get();
        if ($config->count() !== 1 || $empresas->count() !== 1 ||
            (int) $config->first()->idempresa_original !== (int) $empresas->first()->id) {
            throw new \RuntimeException('Este seeder solo inicializa una instalación nueva con una empresa original.');
        }
        $empresa = $empresas->first();
        if ($empresa->nit !== '00000' || $config->first()->codigo_ambiente_siat !== null) {
            throw new \RuntimeException('La empresa inicial ya fue configurada. No se sobrescribirá.');
        }
        $sucursales = DB::table('sucursales')->where('idempresa', $empresa->id)->limit(2)->get();
        if ($sucursales->count() !== 1) throw new \RuntimeException('Se requiere una única sucursal inicial.');
        $sucursal = $sucursales->first();
        $puntos = DB::table('punto_ventas')->where('idsucursal', $sucursal->id)->limit(2)->get();
        if ($puntos->count() !== 1) throw new \RuntimeException('Se requiere un único punto inicial.');
        $punto = $puntos->first();
        $this->sinOperaciones();

        $this->command->info('Inicialización de nueva instalación. Los datos se guardan en la base de datos.');
        $ambiente = trim((string) $this->command->ask('Ambiente SIAT autorizado (1=producción, 2=piloto)'));
        if (!in_array($ambiente, ['1','2'], true)) throw new \RuntimeException('Ambiente inválido.');
        $nombre = $this->texto('Nombre comercial (max. 50)', 50);
        $razon = $this->texto('Razón social', 255);
        $nit = trim((string) $this->command->ask('NIT de la empresa'));
        if (!preg_match('/^[0-9]{1,20}$/D', $nit) || ltrim($nit, '0') === '') {
            throw new \RuntimeException('Ingrese un NIT numérico válido, distinto de cero.');
        }
        $direccion = $this->texto('Dirección de la empresa (max. 150)', 150);
        $telefono = $this->texto('Teléfono de la empresa (max. 8)', 8);
        $email = $this->texto('Correo de la empresa (max. 50)', 50);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new \RuntimeException('Correo inválido.');
        $token = trim((string) $this->command->secret('Token SIAT de este NIT (opcional, Enter para registrar luego)'));
        if (strlen($token) > 1000) throw new \RuntimeException('El token supera la capacidad de la columna.');
        $nombreSucursal = $this->texto('Nombre de la sucursal inicial', 50, 'Casa Matriz');
        $direccionSucursal = $this->texto('Dirección de la sucursal (max. 100)', 100);
        $departamento = $this->texto('Departamento de la sucursal', 255);
        $codigoSucursal = $this->codigo('Código SIAT de sucursal', 0);
        $codigoPunto = $this->codigo('Código SIAT de punto de venta', 0);
        $admin = $this->clave('superadmin');
        $soporte = $this->clave('controlsistema');

        if (!$this->command->confirm('¿Guardar los datos y habilitar los dos usuarios iniciales?', false)) {
            $this->command->info('Sin cambios.');
            return;
        }

        DB::transaction(function () use ($empresa, $sucursal, $punto, $nombre, $razon, $nit, $direccion,
            $telefono, $email, $token, $nombreSucursal, $direccionSucursal, $departamento,
            $codigoSucursal, $codigoPunto, $admin, $soporte, $ambiente) {

            $cfg = DB::table('configuracion_trabajos')->lockForUpdate()->first();
            if (!$cfg || (int) $cfg->idempresa_original !== (int) $empresa->id ||
                DB::table('empresas')->count() !== 1 || $cfg->codigo_ambiente_siat !== null ||
                DB::table('empresas')->where('id',$empresa->id)->value('nit') !== '00000') {
                throw new \RuntimeException('La instalación ya no cumple las condiciones de alta inicial.');
            }
            $this->sinOperaciones();

            DB::table('empresas')->where('id', $empresa->id)->update([
                'nombre' => $nombre, 'razonSocial' => $razon, 'nit' => $nit,
                'direccion' => $direccion, 'telefono' => $telefono, 'email' => $email,
                'token_siat' => $token !== '' ? $token : null, 'updated_at' => now()
            ]);
            DB::table('sucursales')->where('id', $sucursal->id)->update([
                'nombre' => $nombreSucursal, 'direccion' => $direccionSucursal,
                'correo' => $email, 'telefono' => $telefono, 'departamento' => $departamento,
                'codigoSucursal' => $codigoSucursal, 'updated_at' => now()
            ]);
            DB::table('punto_ventas')->where('id', $punto->id)->update([
                'nit' => $nit, 'codigoPuntoVenta' => $codigoPunto, 'updated_at' => now()
            ]);
            DB::table('configuracion_trabajos')->where('id', $cfg->id)->update([
                'gestion' => date('Y'), 'legado_nit_original_confirmado' => false,
                'codigo_ambiente_siat' => (int) $ambiente,
                'updated_at' => now()
            ]);
            foreach (['superadmin' => $admin, 'controlsistema' => $soporte] as $usuario => $clave) {
                $cuenta = DB::table('users')->where('usuario', $usuario)->lockForUpdate()->first();
                if (!$cuenta || (int) $cuenta->idrol !== 4 || (int) $cuenta->condicion !== 0) throw new \RuntimeException('No se encontró un usuario inicial autorizado.');
                DB::table('users')->where('iduse', $cuenta->iduse)->update([
                    'password' => Hash::make($clave), 'condicion' => 1, 'remember_token' => null,
                    'idsucursal' => $sucursal->id, 'idpuntoventa' => $punto->id
                ]);
            }
        });
        $this->command->info('Instalación inicializada. Ingrese con las nuevas contraseñas.');
    }

    private function sinOperaciones()
    {
        foreach (['ventas', 'ingresos', 'facturas', 'factura_fuera_lineas', 'factura_institucionales',
            'ventas_institucionales', 'siat_intentos_factura', 'siat_codigos_venta',
            'siat_anulaciones_factura', 'categoria_empresa_siat'] as $tabla) {
            if (DB::table($tabla)->exists()) {
                throw new \RuntimeException('Esta base ya contiene operaciones/configuraciones. No corresponde inicializarla.');
            }
        }
    }

    private function texto($pregunta, $maximo, $predeterminado = null)
    {
        $valor = trim((string) $this->command->ask($pregunta, $predeterminado));
        if ($valor === '' || mb_strlen($valor) > $maximo) throw new \RuntimeException('Dato vacío o demasiado largo: ' . $pregunta);
        return $valor;
    }

    private function codigo($pregunta, $predeterminado)
    {
        $valor = trim((string) $this->command->ask($pregunta, $predeterminado));
        if (!ctype_digit($valor) || strlen($valor) > 9) throw new \RuntimeException('Código SIAT inválido.');
        return (int) $valor;
    }

    private function clave($usuario)
    {
        $clave = (string) $this->command->secret('Nueva contraseña de ' . $usuario . ' (mín. 12 caracteres)');
        $confirmacion = (string) $this->command->secret('Repita la contraseña de ' . $usuario);
        if (strlen($clave) < 12 || strlen($clave) > 72 || !hash_equals($clave, $confirmacion)) {
            throw new \RuntimeException('Contraseña inválida o confirmación distinta.');
        }
        return $clave;
    }
}
