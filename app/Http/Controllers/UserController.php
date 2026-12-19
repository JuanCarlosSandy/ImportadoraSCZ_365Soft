<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use App\User;
use App\Persona;
use App\Sucursales;
use App\Exports\UserExport;
use App\Services\ConsultaUsuariosEmpresa;
use Illuminate\Support\Facades\Auth;
use Maatwebsite\Excel\Facades\Excel;

class UserController extends Controller
{
    public function index(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $usuario = Auth::user();
        $personas = ConsultaUsuariosEmpresa::consulta($request, $usuario)
            ->select(
                'personas.id',
                'personas.nombre',
                'personas.tipo_documento',
                'personas.num_documento',
                'personas.direccion',
                'personas.telefono',
                'personas.email',
                'personas.fotografia',
                'users.usuario',
                'users.condicion',
                'users.idrol',
                'roles.nombre as rol',
                'users.idsucursal',
                'users.idpuntoventa',
                'sucursales.nombre as sucursal',
                'sucursales.idempresa',
                'empresas.nombre as nombre_empresa',
                'empresas.nit as nit_empresa',
                'punto_ventas.nombre as puntoventa'
            )
            ->orderBy('personas.id', 'desc')->get();

        $respuesta = [
            'personas' => $personas,
            'idrol' => $usuario->idrol,
            'idsucursal_auth' => $usuario->idsucursal
        ];

        // El listado inicial trae las opciones; búsquedas posteriores reutilizan las mismas.
        if ($request->input('incluir_filtros') == 1) {
            $respuesta['filtros'] = ConsultaUsuariosEmpresa::opciones($usuario);
        }
        return $respuesta;
    }


    public function store(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        ConsultaUsuariosEmpresa::validarAsignacion(
            $request->idrol, $request->idsucursal, $request->idpuntoventa,
            Auth::user(), $request->usuario
        );

        try {
            DB::beginTransaction();

            $persona = new Persona();
            $persona->nombre = $request->nombre;
            $persona->usuario = Auth::user()->id;
            $persona->tipo_documento = $request->tipo_documento;
            $persona->num_documento = $request->num_documento;
            $persona->direccion = $request->direccion;
            $persona->telefono = $request->telefono;
            $persona->email = $request->email;

            if ($request->hasFile('fotografia')) {
                if ($request->hasFile('fotografia')) {
                    $imagen = $request->file("fotografia");
                    $nombreimagen = Str::slug($request->nombre) . "." . $imagen->guessExtension();
                    $ruta = public_path("img/usuarios/");

                    // Crear el directorio si no existe
                    if (!File::isDirectory($ruta)) {
                        File::makeDirectory($ruta, 0755, true);
                    }

                    // Copiar la imagen al directorio
                    copy($imagen->getRealPath(), $ruta . $nombreimagen);

                    $persona->fotografia = $nombreimagen;
                }
            }

            $persona->save();

            $user = new User();
            $user->id = $persona->id;
            $user->idrol = $request->idrol;
            $user->idsucursal = $request->idsucursal;
            $user->usuario = $request->usuario;
            $user->password = bcrypt($request->password);
            $user->condicion = '1';
            $user->idpuntoventa = $request->idpuntoventa;
            $user->save();

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function update(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        try {
            DB::beginTransaction();

            $user = User::where('id', $request->id)->lockForUpdate()->firstOrFail();
            ConsultaUsuariosEmpresa::autorizarGestion($user, Auth::user());
            ConsultaUsuariosEmpresa::validarAsignacion(
                $request->filled('idrol') ? $request->idrol : $user->idrol,
                $request->filled('idsucursal') ? $request->idsucursal : $user->idsucursal,
                $request->filled('idpuntoventa') ? $request->idpuntoventa : $user->idpuntoventa,
                Auth::user(), $request->usuario
            );
            $persona = Persona::findOrFail($user->id);
            $persona->nombre = $request->nombre;
            $persona->tipo_documento = $request->tipo_documento;
            $persona->num_documento = $request->num_documento;
            $persona->direccion = $request->direccion;
            $persona->telefono = $request->telefono;
            $persona->email = $request->email;


            $nombreimagen = $persona->fotografia;
            if ($request->hasFile('fotografia')) {
                // Eliminar imagen anterior si existe
                if ($persona->fotografia != '' && File::exists(public_path('img/usuarios/' . $persona->fotografia))) {
                    File::delete(public_path('img/usuarios/' . $persona->fotografia));
                }

                $imagen = $request->file("fotografia");
                $nombreimagen = Str::slug($request->nombre) . "." . $imagen->guessExtension();
                $ruta = public_path("img/usuarios/");

                // Crear el directorio si no existe
                if (!File::isDirectory($ruta)) {
                    File::makeDirectory($ruta, 0755, true);
                }

                // Copiar la imagen al directorio
                copy($imagen->getRealPath(), $ruta . $nombreimagen);

                $persona->fotografia = $nombreimagen;
            }

            Log::info('Datos actualizados', [
                'nombre' => $request->nombre,
                'tipo_documento' => $request->tipo_documento,
                'num_documento' => $request->num_documento,
                'direccion' => $request->direccion,
                'telefono' => $request->telefono,
                'email' => $request->email,
                'fotografia' => $nombreimagen,
                'usuario' => $request->usuario,
                'idrol' => $request->idrol,
                'id' => $request->id

            ]);


            $persona->save();

            $user->usuario = $request->usuario;
            $user->password = bcrypt($request->password);
            $user->condicion = '1';

            if ($request->idrol != '') {
                $user->idrol = $request->idrol;
            }

            if ($request->idsucursal != '') {
                $user->idsucursal = $request->idsucursal;
            }

            if ($request->idpuntoventa != '') {
                $user->idpuntoventa = $request->idpuntoventa;
            }

            $user->save();

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function desactivar(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');
        DB::transaction(function () use ($request) {
            $user = User::where('id', $request->id)->lockForUpdate()->firstOrFail();
            ConsultaUsuariosEmpresa::autorizarGestion($user, Auth::user());
            $user->condicion = '0';
            $user->save();
        });
    }

    public function activar(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');
        DB::transaction(function () use ($request) {
            $user = User::where('id', $request->id)->lockForUpdate()->firstOrFail();
            ConsultaUsuariosEmpresa::autorizarGestion($user, Auth::user());
            $user->condicion = '1';
            $user->save();
        });
    }

    public function listarReporteUsuariosExcel(Request $request)
    {
        $consulta = ConsultaUsuariosEmpresa::consulta($request, Auth::user());
        $fechaGeneracion = now()->format('Ymd_His');
        $nombreArchivo = "MisUsuarios_{$fechaGeneracion}.xlsx";

        return Excel::download(new UserExport($consulta), $nombreArchivo);
    }

    public function editarPersona(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        ConsultaUsuariosEmpresa::autorizarGestion(User::findOrFail($request->id), Auth::user());

        $persona = User::join('personas', 'users.id', '=', 'personas.id')
            ->join('roles', 'users.idrol', '=', 'roles.id')
            ->join('sucursales', 'users.idsucursal', '=', 'sucursales.id')
            ->select('personas.id', 'personas.nombre', 'personas.tipo_documento', 'personas.num_documento', 'personas.direccion', 'personas.telefono', 'personas.email', 'personas.fotografia', 'users.usuario', 'users.condicion', 'users.idrol', 'roles.nombre as rol', 'users.idsucursal', 'sucursales.nombre as sucursal')
            ->where('personas.id', $request->id);

        return ['persona' => $persona->first()];
    }
    public function selectUsuarios(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $filtro = $request->filtro;

        $usuario = \Auth::user();

        $query = User::join('personas', 'users.id', '=', 'personas.id')
            ->where('personas.nombre', 'like', '%' . $filtro . '%')
            ->select('users.id', 'personas.nombre as nombre');

        ConsultaUsuariosEmpresa::aplicarAlcance($query, $usuario);

        $usuarios = $query->orderBy('personas.nombre', 'asc')->get();

        return ['usuarios' => $usuarios];
    }
    

    public function selectUsuariosPorRol(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $filtro = $request->filtro;

        $query = User::join('personas', 'users.id', '=', 'personas.id')
            ->where('users.idrol', '=', $filtro)
            ->select('personas.nombre as nombre', 'personas.id', 'users.condicion');
        ConsultaUsuariosEmpresa::aplicarAlcance($query, Auth::user());
        $usuarios = $query->orderBy('personas.nombre', 'asc')
            ->get();

        return ['usuarios' => $usuarios];
    }
    public function getUsuarioAutenticado(Request $request)
    {
        $usuario = Auth::user();
        $sucursal = Sucursales::find($usuario->idsucursal);

        if (!$sucursal) {
            return response()->json(['error' => 'Sucursal no encontrada'], 404);
        }

        // AHORA SÍ, devolvemos los datos del usuario + los de la sucursal
        return response()->json([
            // --- Datos del Usuario (ESTO ES LO QUE FALTABA) ---
            'id' => $usuario->id,
            'nombre' => $usuario->nombre, // Asegúrate que en tu BD la columna sea 'nombre' (o usa 'name')
            'usuario' => $usuario->usuario, // Opcional, por si usas este campo
            'idrol' => $usuario->idrol, // Rol del usuario

            // --- Datos de la Sucursal ---
            'idsucursal' => $sucursal->id,
            'sucursal_nombre' => $sucursal->nombre
        ]);
    }


    
}
