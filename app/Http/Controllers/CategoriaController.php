<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\CategoriaEmpresaSiat;
use App\Empresa;
use App\Services\CategoriaSiatCatalogo;
use App\Services\EmpresaInstalacion;
use App\Categoria;
use App\Exports\LineaExport;
use Maatwebsite\Excel\Facades\Excel;
use Carbon\Carbon; // Agrega la clase Carbon para manejar fechas
use Illuminate\Support\Str;


class CategoriaController extends Controller
{
    /**
     * Guardar únicamente una homologación validada para la empresa seleccionada.
     * Los campos originales de categorias se mantienen sincronizados SOLO para el NIT anterior.
     */
    private function configuracionSolicitada(Request $request, Empresa $empresa)
    {
        $actividad = trim((string) $request->actividadEconomica);
        $producto = trim((string) $request->codigoProductoSin);

        // Compatibilidad con otras vistas que crean categorías solo por nombre.
        if ($actividad === '' && $producto === '') {
            return null;
        }

        if (!preg_match('/^[0-9]{1,32}$/', $actividad) ||
            !preg_match('/^[0-9]{1,32}$/', $producto) ||
            ltrim($actividad, '0') === '' || ltrim($producto, '0') === '') {
            abort(422, 'Ingrese una actividad y un código de producto SIN válidos.');
        }

        CategoriaSiatCatalogo::validarPar($empresa, $actividad, $producto);

        return ['actividadEconomica' => $actividad, 'codigoProductoSin' => $producto];
    }

    private function guardarConfiguracion(Categoria $categoria, Empresa $empresa, $configuracion)
    {
        if (!$configuracion) return;

        CategoriaEmpresaSiat::updateOrCreate(
            ['idcategoria' => $categoria->id, 'idempresa' => $empresa->id],
            $configuracion
        );

        if (CategoriaSiatCatalogo::esOriginal($empresa)) {
            $categoria->actividadEconomica = $configuracion['actividadEconomica'];
            $categoria->codigoProductoSin = $configuracion['codigoProductoSin'];
            $categoria->save();
        }
    }

    private function crearCategoria(Request $request, $tipo)
    {
        CategoriaSiatCatalogo::autorizarConfiguracion();
        $empresa = CategoriaSiatCatalogo::empresaSolicitada($request);
        $this->validate($request, ['nombre' => 'required|string|max:255']);

        $nombre = Str::upper(Str::ascii($request->nombre));

        $existente = Categoria::all()->first(function ($item) use ($nombre) {
            return Str::upper(Str::ascii($item->nombre)) === $nombre;
        });

        // Conservar la respuesta original cuando ya existe una categoría con ese nombre.
        // No sobrescribir su homologación sin una edición explícita.
        if ($existente) {
            $existente->ya_existia = true;
            return response()->json($existente);
        }

        $configuracion = $this->configuracionSolicitada($request, $empresa);

        return DB::transaction(function () use ($request, $tipo, $empresa, $configuracion, $nombre) {
            Empresa::where('id', EmpresaInstalacion::idOriginal())->lockForUpdate()->firstOrFail();
            Empresa::where('id', $empresa->id)->lockForUpdate()->firstOrFail();

            // Serializar registros y evitar duplicados cuando se registre simultáneamente
            // en las dos empresas; la categoría sigue siendo global.
            $existente = Categoria::all()->first(function ($item) use ($nombre) {
                return Str::upper(Str::ascii($item->nombre)) === $nombre;
            });
            if ($existente) {
                $existente->ya_existia = true;
                return response()->json($existente);
            }

            $categoria = new Categoria();
            $categoria->nombre = $nombre;
            $categoria->descripcion = $request->descripcion ?? null;
            $categoria->tipo_categoria = $tipo;
            $categoria->condicion = '1';
            $categoria->save();

            $this->guardarConfiguracion($categoria, $empresa, $configuracion);

            return response()->json($categoria);
        });
    }

    private function consultaCategoriasEmpresa(Empresa $empresa)
    {
        $idempresa = $empresa->id;
        $categorias = Categoria::leftJoin('categoria_empresa_siat as ces', function ($join) use ($idempresa) {
                $join->on('ces.idcategoria', '=', 'categorias.id')->where('ces.idempresa', '=', $idempresa);
            })
            ->select('categorias.*');

        // No usar jamás códigos fiscales de otra empresa. Los códigos anteriores
        // solo se usan como compatibilidad si la empresa ES la anterior y no hay fila.
        if (CategoriaSiatCatalogo::esOriginal($empresa)) {
            $categorias->addSelect(
                DB::raw('COALESCE(ces.actividadEconomica, categorias.actividadEconomica) as siat_actividad'),
                DB::raw('COALESCE(ces.codigoProductoSin, categorias.codigoProductoSin) as siat_producto')
            );
        } else {
            $categorias->addSelect('ces.actividadEconomica as siat_actividad', 'ces.codigoProductoSin as siat_producto');
        }

        return $categorias;
    }

    private function listarPorTipo(Request $request, $tipo)
    {
        $empresa = CategoriaSiatCatalogo::empresaSolicitada($request);
        $buscar = trim((string) $request->buscar);
        $categorias = $this->consultaCategoriasEmpresa($empresa)->where('categorias.tipo_categoria', $tipo);

        if ($buscar !== '') {
            $categorias->where(function ($q) use ($buscar, $empresa) {
                $q->where('categorias.nombre', 'like', '%' . $buscar . '%')
                    ->orWhere('categorias.descripcion', 'like', '%' . $buscar . '%');
                if (CategoriaSiatCatalogo::esOriginal($empresa)) {
                    $q->orWhereRaw('COALESCE(ces.codigoProductoSin, categorias.codigoProductoSin) LIKE ?', ['%' . $buscar . '%']);
                } else {
                    $q->orWhere('ces.codigoProductoSin', 'like', '%' . $buscar . '%');
                }
            });
        }

        $datos = $categorias->orderBy('categorias.id', 'desc')->get();

        // Preservar las claves usadas por vistas anteriores sin mezclar NITs.
        foreach ($datos as $categoria) {
            $categoria->actividadEconomica = $categoria->siat_actividad;
            $categoria->codigoProductoSin = $categoria->siat_producto;
        }

        return [
            'categorias' => $datos,
            'idrol' => auth()->user()->idrol,
            'idempresa' => $empresa->id,
            'nit_empresa' => (string) $empresa->nit,
            'idempresa_original' => EmpresaInstalacion::idOriginal(),
            'empresas' => CategoriaSiatCatalogo::listaEmpresas(),
        ];
    }

    public function copiarConfiguracionSiat(Request $request)
    {
        if (!$request->ajax()) return redirect('/');
        if (!auth()->user() || (int) auth()->user()->idrol !== 4) {
            abort(403, 'Solo el superadministrador puede copiar homologaciones.');
        }

        $destino = CategoriaSiatCatalogo::empresaSolicitada($request);
        $origen = Empresa::where('id', EmpresaInstalacion::idOriginal())->firstOrFail();

        if ((int) $destino->id === (int) $origen->id) {
            abort(422, 'Seleccione una empresa diferente de la empresa original.');
        }

        // Solo copiar si el par completo existe en el catálogo del NIT destino.
        $validos = CategoriaSiatCatalogo::paresValidos($destino);

        return DB::transaction(function () use ($origen, $destino, $validos) {
            Empresa::where('id', $destino->id)->lockForUpdate()->firstOrFail();

            $categorias = DB::table('categorias')
                ->leftJoin('categoria_empresa_siat as src', function ($join) use ($origen) {
                    $join->on('src.idcategoria', '=', 'categorias.id')->where('src.idempresa', '=', $origen->id);
                })
                ->leftJoin('categoria_empresa_siat as dst', function ($join) use ($destino) {
                    $join->on('dst.idcategoria', '=', 'categorias.id')->where('dst.idempresa', '=', $destino->id);
                })
                ->where('categorias.tipo_categoria', 'M')
                ->where('categorias.condicion', 1)
                ->select(
                    'categorias.id', 'dst.id as configurada',
                    DB::raw('COALESCE(src.actividadEconomica, categorias.actividadEconomica) as actividadEconomica'),
                    DB::raw('COALESCE(src.codigoProductoSin, categorias.codigoProductoSin) as codigoProductoSin')
                )->get();

            $copiadas = 0;
            $omitidas = 0;
            $pendientes = 0;

            foreach ($categorias as $categoria) {
                if ($categoria->configurada !== null) {
                    $omitidas++;
                    continue;
                }

                $actividad = (string) $categoria->actividadEconomica;
                $producto = (string) $categoria->codigoProductoSin;

                if (!isset($validos[$actividad . '|' . $producto])) {
                    $pendientes++;
                    continue;
                }

                CategoriaEmpresaSiat::create([
                    'idcategoria' => $categoria->id,
                    'idempresa' => $destino->id,
                    'actividadEconomica' => $actividad,
                    'codigoProductoSin' => $producto,
                ]);
                $copiadas++;
            }

            return response()->json([
                'copiadas' => $copiadas,
                'ya_configuradas' => $omitidas,
                'pendientes' => $pendientes,
            ]);
        });
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        if (!$request->ajax()) return redirect('/');

        $empresa = CategoriaSiatCatalogo::empresaSolicitada($request);
        $buscar = trim((string) $request->buscar);
        $criterio = in_array($request->criterio, ['nombre', 'descripcion', 'codigoProductoSin', 'actividadEconomica'], true)
            ? $request->criterio : 'nombre';

        $query = $this->consultaCategoriasEmpresa($empresa);

        if ($buscar !== '') {
            if (in_array($criterio, ['codigoProductoSin', 'actividadEconomica'], true)) {
                if (CategoriaSiatCatalogo::esOriginal($empresa)) {
                    $query->whereRaw('COALESCE(ces.' . $criterio . ', categorias.' . $criterio . ') LIKE ?', ['%' . $buscar . '%']);
                } else {
                    $query->where('ces.' . $criterio, 'like', '%' . $buscar . '%');
                }
            } else {
                $query->where('categorias.' . $criterio, 'like', '%' . $buscar . '%');
            }
        }

        $categorias = $query->orderBy('categorias.id', 'desc')->paginate($buscar === '' ? 10 : 6);

        foreach ($categorias->items() as $categoria) {
            $categoria->actividadEconomica = $categoria->siat_actividad;
            $categoria->codigoProductoSin = $categoria->siat_producto;
        }

        return [
            'pagination' => [
                'total' => $categorias->total(),
                'current_page' => $categorias->currentPage(),
                'per_page' => $categorias->perPage(),
                'last_page' => $categorias->lastPage(),
                'from' => $categorias->firstItem(),
                'to' => $categorias->lastItem(),
            ],
            'categorias' => $categorias,
        ];
    }
    public function index2(Request $request)
    {
        if (!$request->ajax()) return redirect('/');
        return $this->listarPorTipo($request, 'M');
    }
    public function selectCategoria(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');
        $categorias = Categoria::where('condicion', '=', '1')
            ->select('id', 'nombre')->orderBy('nombre', 'asc')->get();
        return ['categorias' => $categorias];
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        if (!$request->ajax()) return redirect('/');
        return $this->crearCategoria($request, $request->tipo_categoria ?? 'M');
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request)
    {
        if (!$request->ajax()) return redirect('/');

        CategoriaSiatCatalogo::autorizarConfiguracion();
        $empresa = CategoriaSiatCatalogo::empresaSolicitada($request);
        $this->validate($request, [
            'id' => 'required|integer|exists:categorias,id',
            'nombre' => 'required|string|max:255',
        ]);

        $configuracion = $this->configuracionSolicitada($request, $empresa);

        return DB::transaction(function () use ($request, $empresa, $configuracion) {
            Empresa::where('id', $empresa->id)->lockForUpdate()->firstOrFail();
            $categoria = Categoria::findOrFail($request->id);
            $categoria->nombre = Str::upper(Str::ascii($request->nombre));
            $categoria->descripcion = $request->descripcion;
            // La edición de datos generales no reactiva una categoría desactivada.
            $categoria->save();
            $this->guardarConfiguracion($categoria, $empresa, $configuracion);

            return response()->json(['message' => 'Categoría actualizada correctamente.']);
        });
    }

    public function desactivar(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');
        CategoriaSiatCatalogo::autorizarConfiguracion();
        $categoria = Categoria::findOrFail($request->id);
        $categoria->condicion = '0';
        $categoria->save();
    }

    public function activar(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');
        CategoriaSiatCatalogo::autorizarConfiguracion();
        $categoria = Categoria::findOrFail($request->id);
        $categoria->condicion = '1';
        $categoria->save();
    }
    //---importacion--
    public function importsaveExecelUser(Request $request)
    {
        CategoriaSiatCatalogo::autorizarConfiguracion();
        $empresa = CategoriaSiatCatalogo::empresaSolicitada($request);
        if (!CategoriaSiatCatalogo::esOriginal($empresa)) {
            abort(422, 'La importación antigua de categorías no permite cambiar configuraciones de otro NIT.');
        }
        // El importador antiguo no fue compartido. Se bloquea temporalmente para
        // no dejar homologaciones de categorías desactualizadas frente a la tabla nueva.
        abort(422, 'La importación de categorías debe actualizarse para la configuración multiempresa antes de utilizarse.');
    }
    //---exportar---
    public function excelLinea()
    {
        $fechaActual = Carbon::now()->format('Y-m-d_H-i-s'); // Obtiene la fecha actual en el formato deseado
        $nombreArchivo = 'linea_' . $fechaActual;

        // Puedes elegir entre 'xlsx' o 'csv' según el formato deseado
        return Excel::download(new LineaExport, $nombreArchivo . '.xlsx');
        //return Excel::download(new LineaExport, $nombreArchivo . '.csv');
    }

    public function storeServicio(Request $request)
    {
        if (!$request->ajax()) return redirect('/');
        return $this->crearCategoria($request, 'S');
    }

    public function indexServicio(Request $request)
    {
        if (!$request->ajax()) return redirect('/');
        return $this->listarPorTipo($request, 'S');
    }
}
