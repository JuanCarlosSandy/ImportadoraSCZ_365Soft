<?php

namespace App\Http\Controllers;

use App\Empresa;
use Illuminate\Http\Request;
use App\PuntoVenta;
use App\Sucursales;
use Illuminate\Support\Facades\DB;

class SucursalController extends Controller
{
    private function esSuperAdministrador()
    {
        return \Auth::check() && (int) \Auth::user()->idrol === 4;
    }

    private function autorizarAdministracionSucursales()
    {
        if (!$this->esSuperAdministrador()) {
            abort(403, 'Solo el superadministrador puede administrar sucursales.');
        }
    }

    private function reglasSucursal()
    {
        return [
            'idempresa' => 'required|integer|exists:empresas,id',
            'nombre' => 'required',
            'direccion' => 'required',
            'correo' => 'required|email',
            'telefono' => 'required',
            'departamento' => 'required',
            'codigoSucursal' => 'required|integer|min:0',
        ];
    }

    private function codigoSucursalOcupado($idempresa, $codigoSucursal, $ignorarId = null)
    {
        $query = Sucursales::where('idempresa', $idempresa)
            ->where('codigoSucursal', $codigoSucursal);

        if ($ignorarId !== null) {
            $query->where('id', '<>', $ignorarId);
        }

        return $query->exists();
    }

    private function errorCodigoSucursal()
    {
        $mensaje = 'El código de sucursal ya está registrado en la empresa seleccionada.';

        return response()->json([
            'message' => $mensaje,
            'errors' => ['codigoSucursal' => [$mensaje]],
        ], 422);
    }

    //listar datos de sucursales
    public function index(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');
    
        $buscar = $request->buscar;
    
        $usuario = \Auth::user();
        if (!$usuario) {
            abort(403);
        }

        $esSuperAdministrador = $this->esSuperAdministrador();

        $query = Sucursales::join('empresas', 'sucursales.idempresa', '=', 'empresas.id')
            ->select(
                'sucursales.id',
                'sucursales.idempresa',
                'empresas.nombre as nombre_empresa',
                'empresas.nit as nit_empresa',
                'sucursales.nombre',
                'sucursales.direccion',
                'sucursales.correo',
                'sucursales.telefono',
                'sucursales.departamento',
                'sucursales.codigoSucursal',
                'sucursales.condicion'
            );
    
        // Los demás roles solamente consultan su sucursal asignada.
        if (!$esSuperAdministrador) {
            $query->where('sucursales.id', $usuario->idsucursal);
        }

        // Exponer únicamente los datos necesarios para el selector, nunca el token SIAT.
        $empresas = Empresa::select('id', 'nombre', 'nit', 'razonSocial');

        if (!$esSuperAdministrador) {
            $empresas->whereIn('id', function ($q) use ($usuario) {
                $q->select('idempresa')->from('sucursales')->where('id', $usuario->idsucursal);
            });
        }

        $empresas = $empresas->orderBy('nombre', 'asc')->get();

        // Búsqueda global en varias columnas
        if (!empty($buscar)) {
            $query->where(function($q) use ($buscar) {
                $q->where('sucursales.nombre', 'like', "%$buscar%")
                  ->orWhere('sucursales.direccion', 'like', "%$buscar%")
                  ->orWhere('sucursales.correo', 'like', "%$buscar%")
                  ->orWhere('sucursales.telefono', 'like', "%$buscar%")
                  ->orWhere('sucursales.departamento', 'like', "%$buscar%")
                  ->orWhere('empresas.nombre', 'like', "%$buscar%")
                  ->orWhere('empresas.nit', 'like', "%$buscar%")
                  ->orWhere('sucursales.codigoSucursal', 'like', "%$buscar%")
                ;
            });
        }
    
        $sucursales = $query->orderBy('sucursales.id', 'asc')->paginate(6);
    
        return [
            'pagination' => [
                'total' => $sucursales->total(),
                'current_page' => $sucursales->currentPage(),
                'per_page' => $sucursales->perPage(),
                'last_page' => $sucursales->lastPage(),
                'from' => $sucursales->firstItem(),
                'to' => $sucursales->lastItem(),
            ],
            'sucursales' => $sucursales,
            'empresas' => $empresas,
            'esSuperAdministrador' => $esSuperAdministrador,
        ];
    }
    
    // Se conserva el endpoint anterior. El máximo se consulta por empresa,
    // pero no sustituye el código de sucursal habilitado para ese NIT en SIAT.
    public function obtenerUltimoCodigoSucursal(Request $request)
    {
        $this->autorizarAdministracionSucursales();

        $idempresa = $request->idempresa;

        // Compatibilidad con llamadas anteriores que no enviaban idempresa.
        if ($idempresa === null || $idempresa === '') {
            $sucursal = Sucursales::findOrFail(\Auth::user()->idsucursal);
            $idempresa = $sucursal->idempresa;
        } else {
            $this->validate($request, [
                'idempresa' => 'required|integer|exists:empresas,id',
            ]);
        }

        $ultimoCodigo = DB::table('sucursales')
            ->where('idempresa', $idempresa)
            ->max('codigoSucursal');

        return response()->json([
            'ultimoCodigo' => $ultimoCodigo === null ? -1 : (int) $ultimoCodigo,
        ]);
    }

    public function store(Request $request)
    {
        if (!$request->ajax()) {
            return redirect('/');
        }

        $this->autorizarAdministracionSucursales();
        $reglas = $this->reglasSucursal();
        $reglas['direccion'] = 'nullable';
        $reglas['correo'] = 'nullable|email';
        $this->validate($request, $reglas);

        return DB::transaction(function () use ($request) {
            // Bloquear la empresa para serializar el alta de sucursales de este NIT.
            $empresa = Empresa::where('id', $request->idempresa)->lockForUpdate()->firstOrFail();

            if ($this->codigoSucursalOcupado($empresa->id, $request->codigoSucursal)) {
                return $this->errorCodigoSucursal();
            }

            $sucursal = new Sucursales();
            $sucursal->idempresa = $empresa->id;
            $sucursal->nombre = $request->nombre;
            $sucursal->direccion = $request->direccion ?? '';
            $sucursal->correo = $request->correo ?? '';
            $sucursal->telefono = $request->telefono;
            $sucursal->departamento = $request->departamento;
            $sucursal->codigoSucursal = $request->codigoSucursal;
            $sucursal->condicion = 1;
            $sucursal->save();

            // Mantener el alta automática existente para una sucursal NUEVA.
            // Su NIT se obtiene de la empresa seleccionada, no de Empresa::first().
            $puntoVenta = new PuntoVenta();
            $puntoVenta->idtipopuntoventa = 5;
            $puntoVenta->idsucursal = $sucursal->id;
            $puntoVenta->codigoPuntoVenta = 0;
            $puntoVenta->nombre = 'Punto de venta ' . $sucursal->nombre;
            $puntoVenta->descripcion = 'Punto de venta ' . $sucursal->nombre;
            $puntoVenta->nit = $empresa->nit;
            $puntoVenta->estado = 1;
            $puntoVenta->save();

            return response()->json([
                'message' => 'Sucursal y punto de venta creados correctamente',
                'id' => $sucursal->id,
            ]);
        });
    }

    public function update(Request $request)
    {
        if (!$request->ajax()) {
            return redirect('/');
        }

        $this->autorizarAdministracionSucursales();

        $reglas = $this->reglasSucursal();
        $reglas['id'] = 'required|integer|exists:sucursales,id';
        $this->validate($request, $reglas);

        return DB::transaction(function () use ($request) {
            $sucursal = Sucursales::where('id', $request->id)->lockForUpdate()->firstOrFail();
            $empresa = Empresa::where('id', $request->idempresa)->lockForUpdate()->firstOrFail();

            $cambioEmpresa = (int) $sucursal->idempresa !== (int) $empresa->id;

            // El punto de venta conserva su ID, su sucursal y su código.
            // La empresa de las nuevas operaciones se determina por sucursales.idempresa.
            // El campo nit del punto de venta NO se utiliza para validar esta reasignación
            // ni se modifica, ya que el backend obtiene las credenciales desde la sucursal.
            if (!$cambioEmpresa && (int) $request->codigoSucursal !== (int) $sucursal->codigoSucursal) {
                $mensaje = 'El código de una sucursal existente no se puede modificar desde la edición normal.';

                return response()->json([
                    'message' => $mensaje,
                    'errors' => ['codigoSucursal' => [$mensaje]],
                ], 422);
            }

            if ($this->codigoSucursalOcupado($empresa->id, $request->codigoSucursal, $sucursal->id)) {
                return $this->errorCodigoSucursal();
            }

            $sucursal->idempresa = $empresa->id;
            $sucursal->nombre = $request->nombre;
            $sucursal->direccion = $request->direccion;
            $sucursal->correo = $request->correo;
            $sucursal->telefono = $request->telefono;
            $sucursal->departamento = $request->departamento;
            $sucursal->codigoSucursal = $request->codigoSucursal;
            // Conservar el estado actual en lugar de reactivar una sucursal al editarla.
            $sucursal->save();

            return response()->json(['message' => 'Sucursal actualizada con éxito'], 200);
        });
    }
    //-----------hasta aqui
    //---desactivar registro

    public function desactivar(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $this->autorizarAdministracionSucursales();
        $sucursal = Sucursales::findOrFail($request->id);
        $sucursal->condicion = '0';
        $sucursal->save();
    }

    public function activar(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $this->autorizarAdministracionSucursales();
        $sucursal = Sucursales::findOrFail($request->id);
        $sucursal->condicion = '1';
        $sucursal->save();
    }
    //--------hasta aqui

    public function selectSucursal(Request $request)
    {
        $sucursales = Sucursales::where('condicion', '=', '1')
        ->select('id','nombre')
        ->orderBy('nombre', 'asc')->get();

        return ['sucursales' => $sucursales];
    } 


    public function selectedSucursal(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');
    
        $usuario = \Auth::user();
        $idrol = $usuario->idrol;
        $idsucursal = $usuario->idsucursal;
        $filtro = $request->filtro;
    
        $query = Sucursales::query();
    
        // Si el usuario NO es de rol 4, filtrar por su sucursal
        /*if ($idrol != 4) {
            $query->where('id', $idsucursal);
        }*/
    
        // Aplicar filtro de búsqueda si viene texto
        if (!empty($filtro)) {
            $query->where(function ($q) use ($filtro) {
                $q->where('nombre', 'like', '%' . $filtro . '%')
                  ->orWhere('codigoSucursal', 'like', '%' . $filtro . '%');
            });
        }
    
        $sucursales = $query->orderBy('nombre', 'asc')->get();
    
        return ['sucursales' => $sucursales];
    }
    public function selectSucursalFiltro(Request $request)
    {
        $idempresa = $request->idempresa;

        $query = Sucursales::where('condicion', 1);

        // FILTRAR POR EMPRESA SI EXISTE
        if (!empty($idempresa)) {
            $query->where('idempresa', $idempresa);
        }

        $sucursales = $query
            ->select('id', 'nombre')
            ->orderBy('nombre', 'asc')
            ->get();

        return [
            'sucursales' => $sucursales
        ];
    }
}
