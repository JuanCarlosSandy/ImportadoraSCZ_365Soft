<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Empresa;
use Illuminate\Support\Facades\File;
use Intervention\Image\Facades\Image;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use App\Services\LogoEmpresa;
use App\Services\LogoPrincipalSistema;
class EmpresaController extends Controller
{

    protected $empresas;

    public function __construct(Empresa $empresas)
    {
        $this->empresas = $empresas;
    }
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        if (!$request->ajax()) return redirect('/');

        $empresa = Empresa::first();

        $esControlSistema = Auth::check() &&
            Auth::user()->usuario === 'controlsistema';

        // /empresa es una ruta histórica usada también fuera de este formulario.
        // Conservar la empresa predeterminada y no exponer el token a usuarios no autorizados.
        if ($empresa) {
            $empresa->logo_url = LogoEmpresa::url($empresa);
            if (!$esControlSistema) $empresa->makeHidden('token_siat');
        }

        return [
            'empresa' => $empresa,
            'esControlSistema' => $esControlSistema
        ];
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    // Rol 4: todas las empresas. Rol 1: únicamente la empresa de su propia sucursal.
    private function empresasAdministrables($usuario)
    {
        $query = Empresa::query();
        if (!$usuario || !in_array((int) $usuario->idrol, [1, 4], true)) {
            abort(403, 'No tiene permiso para administrar empresas.');
        }
        if ((int) $usuario->idrol !== 4) {
            $idempresa = DB::table('sucursales')
                ->where('id', $usuario->idsucursal)->value('idempresa');
            if (!$idempresa) abort(403, 'No tiene una empresa asignada.');
            $query->where('id', $idempresa);
        }
        return $query;
    }

    private function datosEmpresaFormulario(Empresa $empresa, $esControlSistema)
    {
        $datos = [
            'id' => $empresa->id,
            'nombre' => $empresa->nombre,
            'direccion' => $empresa->direccion,
            'telefono' => $empresa->telefono,
            'email' => $empresa->email,
            'nit' => (string) $empresa->nit,
            'licencia' => $empresa->licencia,
            'razonSocial' => $empresa->razonSocial,
            'logo' => $empresa->logo,
            'logo_url' => LogoEmpresa::url($empresa),
            'logo_legacy' => LogoEmpresa::rutaPublica($empresa) === LogoEmpresa::ARCHIVO_LEGADO,
        ];
        // Los campos fiscales restringidos ya estaban ocultos en Vue.
        // No devolver el token a usuarios que no pueden editarlo.
        if ($esControlSistema) $datos['token_siat'] = $empresa->token_siat;
        return $datos;
    }

    public function update(Request $request)
    {
        if (!$request->ajax()) return redirect('/');
        // Bloquear las modificaciones de logos para no cruzarse con otra elección global.
        $this->empresasAdministrables(Auth::user());
        return LogoPrincipalSistema::conBloqueo(function () use ($request) {
            return $this->actualizarEmpresa($request);
        });
    }

    public function actualizarLogoPrincipal(Request $request)
    {
        if (!$request->ajax()) return redirect('/');
        $usuario = Auth::user();
        if (!$usuario || (int) $usuario->idrol !== 4) {
            abort(403, 'Solo el superadministrador puede elegir el logo principal.');
        }
        $request->validate(['idempresa' => 'required|integer|min:1|exists:empresas,id']);
        try {
            $estado = LogoPrincipalSistema::conBloqueo(function () use ($request) {
                return LogoPrincipalSistema::seleccionar((int) $request->idempresa);
            });
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('No se pudo actualizar el logo principal.', ['tipo' => get_class($e)]);
            abort(500, 'No se pudo actualizar el logo principal. Revise los permisos de public/img y vuelva a intentarlo.');
        }
        return response()->json(['success' => true, 'logo_principal' => $estado]);
    }

    private function actualizarEmpresa(Request $request)
    {
        if (!$request->ajax()) return redirect('/');

        $usuario = Auth::user();
        $esControlSistema = $usuario && $usuario->usuario === 'controlsistema';
        $query = $this->empresasAdministrables($usuario);

        $reglas = [
            'id' => 'required|integer|min:1',
            'nombre' => 'required|string|max:255',
            'direccion' => 'required|string|max:255',
            'telefono' => 'required|string|max:50',
            'email' => 'required|string|max:255',
            'nit' => 'required|digits_between:1,20',
            'adoptar_logo_actual' => 'nullable|boolean',
            'logo' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:5120|dimensions:max_width=3000,max_height=3000',
            'backLoginFarma' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:10240|dimensions:max_width=5000,max_height=5000',
        ];
        if ($esControlSistema) {
            // Si no se envían, se conservan los valores vigentes.
            $reglas['razonSocial'] = 'sometimes|required|string|max:255';
            $reglas['token_siat'] = 'sometimes|required|string|max:8192';
        }
        $request->validate($reglas, [
            'logo.mimes' => 'El logo debe ser PNG, JPG o WebP.',
            'logo.max' => 'El logo no puede superar los 5 MB.',
            'logo.dimensions' => 'El logo no puede superar 3000 x 3000 píxeles.',
        ]);

        $id = (int) $request->id;
        $empresaInicial = $query->where('id', $id)->firstOrFail();
        $adoptarLogo = (string) $request->input('adoptar_logo_actual', '0') === '1';
        if ($adoptarLogo && ($request->hasFile('logo') ||
            LogoEmpresa::rutaPublica($empresaInicial) !== LogoEmpresa::ARCHIVO_LEGADO)) {
            abort(422, 'No se puede adoptar el logo anterior para esta empresa.');
        }
        // El fondo del login sigue siendo una configuración general del sistema.
        // No permitir que un administrador de una sola empresa cambie el aspecto global.
        if ($request->hasFile('backLoginFarma') && (int) $usuario->idrol !== 4) {
            abort(403, 'Solo el superadministrador puede cambiar el fondo general del login.');
        }

        $logoNuevo = null;
        $fondoTemporal = null;

        try {
            if ($request->hasFile('logo')) {
                $logoNuevo = LogoEmpresa::guardar($id, $request->file('logo'));
            } elseif ($adoptarLogo) {
                $logoNuevo = LogoEmpresa::adoptarLegado($empresaInicial);
            }
            if ($request->hasFile('backLoginFarma')) {
                $fondoTemporal = public_path('img/fondo_login_' . bin2hex(random_bytes(16)) . '.jpg');
                Image::make($request->file('backLoginFarma')->getRealPath())
                    ->encode('jpg', 90)->save($fondoTemporal);
                if (!File::isFile($fondoTemporal)) throw new \RuntimeException('No se guardó el fondo.');
            }
        } catch (\Throwable $e) {
            if ($logoNuevo) LogoEmpresa::eliminarPropio($id, $logoNuevo);
            if ($fondoTemporal && File::isFile($fondoTemporal)) File::delete($fondoTemporal);
            Log::warning('No se pudo procesar la imagen de empresa.', ['idempresa' => $id, 'tipo' => get_class($e)]);
            return response()->json(['message' => 'No se pudo procesar la imagen. Compruebe el formato, tamaño y permisos de public/img.'], 422);
        }

        try {
            list($empresa, $logoAnterior) = DB::transaction(function () use ($request, $usuario, $id, $logoNuevo, $esControlSistema, $adoptarLogo) {
                $empresa = $this->empresasAdministrables($usuario)->where('id', $id)->lockForUpdate()->firstOrFail();
                $logoAnterior = $empresa->logo;
                if ($adoptarLogo && LogoEmpresa::rutaPublica($empresa) !== LogoEmpresa::ARCHIVO_LEGADO) {
                    abort(409, 'Ya cambió el logo de esta empresa. Recargue antes de continuar.');
                }
                $nitNuevo = trim((string) $request->nit);
                $nitAnterior = trim((string) $empresa->nit);
                if (!\App\Services\EmpresaInstalacion::nitValido($nitNuevo)) {
                    abort(422, 'Ingrese un NIT válido.');
                }
                if (Empresa::where('nit', $nitNuevo)->where('id', '<>', $empresa->id)->exists()) {
                    abort(422, 'El NIT ya pertenece a otra empresa.');
                }
                if ($nitAnterior !== $nitNuevo) {
                    if (DB::table('ventas')->where('nit_emisor', $nitAnterior)->exists() ||
                        DB::table('ingresos')->where('nit_empresa', $nitAnterior)->exists() ||
                        DB::table('categoria_empresa_siat')->where('idempresa', $empresa->id)->exists() ||
                        DB::table('siat_codigos_venta')->where('nit', $nitAnterior)->exists() ||
                        DB::table('siat_intentos_factura')->where('nit', $nitAnterior)->exists()) {
                        abort(422, 'El NIT de esta empresa ya tiene operaciones o configuración fiscal. Registre una nueva empresa para otro NIT.');
                    }
                }
                $empresa->nombre = $request->nombre;
                $empresa->direccion = $request->direccion;
                $empresa->telefono = $request->telefono;
                $empresa->email = $request->email;
                $empresa->nit = $nitNuevo;

                // Un cambio de logo de un usuario ordinario no debe borrar ni cambiar
                // la razón social o el token SIAT.
                if ($esControlSistema) {
                    if ($request->has('razonSocial')) $empresa->razonSocial = $request->razonSocial;
                    if ($request->has('token_siat')) $empresa->token_siat = $request->token_siat;
                }

                if ($logoNuevo) $empresa->logo = $logoNuevo;
                $empresa->save();

                return [$empresa, $logoAnterior];
            });
        } catch (\Throwable $e) {
            // Si falla la BD se conserva el logo viejo; solo borrar el nuevo no vinculado.
            // Si no podemos comprobar el estado de la BD, conservar el archivo por seguridad.
            try {
                if ($logoNuevo && !Empresa::where('logo', $logoNuevo)->exists()) {
                    LogoEmpresa::eliminarPropio($id, $logoNuevo);
                }
            } catch (\Throwable $ignorado) {
                Log::warning('Se conservó un archivo de logo pendiente de conciliación.', ['idempresa' => $id]);
            }
            if ($fondoTemporal && File::isFile($fondoTemporal)) File::delete($fondoTemporal);
            throw $e;
        }

        // Borrar únicamente un logo generado para ESTA empresa y que ya no tenga referencias.
        // La copia general logoPrincipal.png nunca se elimina como logo individual.
        if ($logoNuevo && $logoAnterior !== $logoNuevo) {
            try {
                if (LogoEmpresa::esPropio($id, $logoAnterior) && !Empresa::where('logo', $logoAnterior)->exists()) {
                    LogoEmpresa::eliminarPropio($id, $logoAnterior);
                }
            } catch (\Throwable $e) {
                Log::warning('No se pudo limpiar el logo anterior.', ['idempresa' => $id]);
            }
        }

        $fondoActualizado = false;
        $advertencia = null;
        if ($fondoTemporal) {
            try {
                // Sustituir solo después de generar correctamente la imagen y guardar la empresa.
                // No eliminar primero el fondo existente.
                $fondoActualizado = File::move($fondoTemporal, public_path('img/BackLoginFarma.jpg'));
            } catch (\Throwable $e) {
                $fondoActualizado = false;
            }
            if (!$fondoActualizado) {
                $advertencia = 'La empresa se guardó correctamente, pero no se pudo actualizar el fondo general del login.';
                if (File::isFile($fondoTemporal)) File::delete($fondoTemporal);
            }
        }

        // La preferencia sigue apuntando a la misma empresa cuando se edita su logo.
        // Solo se actualiza la copia pública si realmente cambió el archivo seleccionado.
        $estadoPrincipal = null;
        try {
            if ($logoNuevo && LogoPrincipalSistema::idSeleccionado() === $id) {
                $estadoPrincipal = LogoPrincipalSistema::seleccionar($id);
            } else {
                $estadoPrincipal = LogoPrincipalSistema::estado();
            }
        } catch (\Throwable $e) {
            Log::warning('Empresa guardada; no se pudo sincronizar el logo global.', ['idempresa' => $id, 'tipo' => get_class($e)]);
            $mensaje = 'Los datos de la empresa se guardaron. Revise el logo principal y vuelva a aplicarlo si corresponde.';
            $advertencia = $advertencia ? $advertencia . ' ' . $mensaje : $mensaje;
        }

        return response()->json([
            'success' => true,
            'empresa' => $this->datosEmpresaFormulario($empresa, $esControlSistema),
            'fondo_actualizado' => (bool) $fondoActualizado,
            'logo_principal' => $estadoPrincipal,
            'advertencia' => $advertencia,
        ]);
    }

    public function selectEmpresa(Request $request){
        
        if (!$request->ajax()) return redirect('/');
        $empresas = Empresa::select('id','nombre')->orderBy('nombre', 'asc')->get();
        return ['empresas' => $empresas];
    }

    public function selectEmpresas()
    {
        $empresas = Empresa::select(
            'id',
            'razonSocial',
            'nit',
            'nombre'
        )
        ->orderBy('razonSocial', 'asc')
        ->get();

        return response()->json($empresas);
    }

    public function listarEmpresas()
    {
        $usuario = Auth::user();
        $esControlSistema = $usuario && $usuario->usuario === 'controlsistema';

        $columnas = ['id', 'nombre', 'direccion', 'telefono', 'email', 'nit',
            'licencia', 'razonSocial', 'logo'];
        if ($esControlSistema) $columnas[] = 'token_siat';

        $empresas = $this->empresasAdministrables($usuario)
            ->select($columnas)
            ->orderBy('nombre', 'asc')
            ->get()
            ->map(function ($empresa) use ($esControlSistema) {
                return $this->datosEmpresaFormulario($empresa, $esControlSistema);
            });

        $estadoPrincipal = null;
        $errorPrincipal = null;
        if ((int) $usuario->idrol === 4) {
            try {
                $estadoPrincipal = LogoPrincipalSistema::estado();
            } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
                $errorPrincipal = $e->getMessage();
            }
        }

        return response()->json([
            'empresas' => $empresas,
            'esControlSistema' => $esControlSistema,
            'puedeEditarFondoGlobal' => (int) $usuario->idrol === 4,
            'logo_principal' => $estadoPrincipal,
            'logo_principal_error' => $errorPrincipal,
        ]);
    }
}
