<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Exception;
use App\Exports\ProductExport;
use Maatwebsite\Excel\Facades\Excel;
use FPDF;
use App\Inventario;
use App\Articulo;
use App\Imports\ArticuloImport;
use App\Imports\ArticuloActualizacionExcel;

use App\Precio;

class ArticuloController extends Controller
{
    private function columnasSiatArticuloVenta($empresa)
    {
        // Solo el NIT original puede recurrir a sus propios campos históricos si no
        // hay una fila en la tabla nueva (compatibilidad con importaciones antiguas).
        if ((string) $empresa->nit === \App\Services\CategoriaSiatCatalogo::esOriginal($empresa)) {
            return [
                DB::raw('COALESCE(ces.codigoProductoSin, categorias.codigoProductoSin) as codigoProductoSin'),
                DB::raw('COALESCE(ces.actividadEconomica, categorias.actividadEconomica) as actividadEconomica'),
            ];
        }

        return [
            'ces.codigoProductoSin as codigoProductoSin',
            'ces.actividadEconomica as actividadEconomica',
        ];
    }

    private function anotarConfiguracionSiatArticulo($articulo)
    {
        $actividad = trim((string) $articulo->actividadEconomica);
        $producto = trim((string) $articulo->codigoProductoSin);

        $articulo->siat_configurado =
            preg_match('/^[0-9]{1,32}$/', $actividad) &&
            preg_match('/^[0-9]{1,32}$/', $producto) &&
            ltrim($actividad, '0') !== '' &&
            ltrim($producto, '0') !== '';
    }
    public function index(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $buscar = $request->buscar;
        $usuario = \Auth::user();
        $idrol = $usuario->idrol;
        $criterio = $request->criterio;
        $num_comprobante = $request->num_comprobante;

        $query = Articulo::join('categorias', 'articulos.idcategoria', '=', 'categorias.id')
            ->join('proveedores', 'articulos.idproveedor', '=', 'proveedores.id')
            ->join('personas', 'proveedores.id', '=', 'personas.id')
            ->join('medidas', 'articulos.idmedida', '=', 'medidas.id')
            ->select(
                'articulos.id',
                'articulos.idcategoria',
                'articulos.idproveedor',
                'articulos.idmedida',
                'articulos.codigo',
                'articulos.nombre',
                'articulos.nombre_generico',
                'articulos.costo_compra',
                'articulos.vencimiento',
                'articulos.unidad_envase',
                'articulos.precio_list_unid',
                'articulos.precio_costo_unid',
                'articulos.precio_costo_paq',
                'categorias.nombre as nombre_categoria',
                'medidas.descripcion_medida',
                'articulos.precio_uno',
                'articulos.precio_dos',
                'articulos.precio_tres',
                'articulos.precio_cuatro',
                'articulos.precio_venta',
                'articulos.stock',
                'personas.nombre as nombre_proveedor',
                'articulos.descripcion',
                'articulos.condicion',
                'articulos.fotografia',
                'articulos.codigo_alfanumerico',
                'articulos.descripcion_fabrica',
                'articulos.descuento',
                'articulos.fecha_venc_descuento'
            )
            ->where('articulos.condicion', 1);

        // 🔵 FILTRO POR COMPROBANTE (DIM)
        if ($criterio === 'comprobante' && !empty($num_comprobante)) {

            $query->join('detalle_ingresos', 'articulos.id', '=', 'detalle_ingresos.idarticulo')
                ->join('ingresos', 'detalle_ingresos.idingreso', '=', 'ingresos.id')
                ->where('ingresos.tipo_comprobante', 'DIM')
                ->where('ingresos.num_comprobante', $num_comprobante);
        }

        // 🔍 BÚSQUEDA (FUNCIONA TAMBIÉN DENTRO DEL DIM)
        if (!empty($buscar)) {

            $palabras = explode(' ', $buscar);

            $query->where(function ($q) use ($palabras) {
                foreach ($palabras as $palabra) {
                    $q->where(function ($sub) use ($palabra) {
                        $sub->where('articulos.nombre', 'like', '%' . $palabra . '%')
                            ->orWhere('articulos.descripcion', 'like', '%' . $palabra . '%')
                            ->orWhere('articulos.codigo', 'like', '%' . $palabra . '%')
                            ->orWhere('personas.nombre', 'like', '%' . $palabra . '%')
                            ->orWhere('categorias.nombre', 'like', '%' . $palabra . '%');
                    });
                }
            });
        }

        $articulos = $query->distinct()
            ->orderBy('articulos.id', 'desc')
            ->paginate(10);

        // 💰 Formateo de precios
        $articulos->getCollection()->transform(function ($item) {
            // Conservar el importe real para la edición directa y la validación de concurrencia.
            $item->precio_costo_unid_raw = $item->precio_costo_unid;
            $item->precio_costo_paq_raw = $item->precio_costo_paq;
            $item->precio_costo_unid = number_format((float) $item->precio_costo_unid, 2, '.', '') . ' Bs';
            $item->precio_costo_paq = number_format((float) $item->precio_costo_paq, 2, '.', '') . ' Bs';
            return $item;
        });

        return [
            'pagination' => [
                'total' => $articulos->total(),
                'current_page' => $articulos->currentPage(),
                'per_page' => $articulos->perPage(),
                'last_page' => $articulos->lastPage(),
                'from' => $articulos->firstItem(),
                'to' => $articulos->lastItem(),
            ],
            'articulos' => $articulos,
            'idrol' => $idrol
        ];
    }
    public function detalle($id)
    {
        $articulo = Articulo::join('categorias', 'articulos.idcategoria', '=', 'categorias.id')
            ->join('proveedores', 'articulos.idproveedor', '=', 'proveedores.id')
            ->join('personas', 'proveedores.id', '=', 'personas.id')
            ->join('medidas', 'articulos.idmedida', '=', 'medidas.id')
            ->select(
                'articulos.*',
                'categorias.nombre as nombre_categoria',
                'personas.nombre as nombre_proveedor',
                'medidas.descripcion_medida'
            )
            ->where('articulos.id', $id)
            ->first();

        return response()->json($articulo);
    }

    public function index2(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $buscar = $request->buscar;
        $criterio = $request->criterio;

        if ($buscar == '') {
            $articulos = Articulo::join('categorias', 'articulos.idcategoria', '=', 'categorias.id')
                ->join('proveedores', 'articulos.idproveedor', '=', 'proveedores.id')
                ->join('personas', 'proveedores.id', '=', 'personas.id')
                ->join('medidas', 'articulos.idmedida', '=', 'medidas.id')

                ->select(
                    'articulos.id',
                    'articulos.idcategoria',
                    'articulos.idproveedor',
                    //aumente 7 julio
                    'articulos.idmedida',
                    'articulos.codigo',
                    'articulos.nombre',
                    'articulos.nombre_generico',
                    'articulos.costo_compra',
                    //aumente12julio
                    'articulos.vencimiento',
                    'articulos.unidad_envase',
                    'articulos.precio_list_unid',
                    'articulos.precio_costo_unid',
                    'articulos.precio_costo_paq',

                    'categorias.nombre as nombre_categoria',
                    'medidas.descripcion_medida',
                    //aumente 5 julio

                    'articulos.precio_uno',
                    'articulos.precio_dos',
                    'articulos.precio_tres',
                    'articulos.precio_cuatro',

                    'articulos.precio_venta',
                    'articulos.stock',
                    'personas.nombre as nombre_proveedor',
                    'articulos.descripcion',
                    'articulos.condicion',
                    'articulos.fotografia',
                    // agregado el 26.01,2024

                    'articulos.codigo_alfanumerico',
                    'articulos.descripcion_fabrica'
                )
                ->distinct()
                ->orderBy('articulos.id', 'desc');
        } else {
            $articulos = Articulo::join('proveedores', 'articulos.idproveedor', '=', 'proveedores.id')
                ->join('personas', 'proveedores.id', '=', 'personas.id')
                ->join('categorias', 'articulos.idcategoria', '=', 'categorias.id')
                ->select(
                    'articulos.id',
                    'articulos.idcategoria',
                    'articulos.codigo',
                    'articulos.nombre',

                    'articulos.unidad_envase',
                    'articulos.precio_list_unid',
                    'articulos.precio_costo_unid',
                    'articulos.precio_costo_paq',

                    'categorias.nombre as nombre_categoria',
                    //aumente 5 julio

                    'articulos.precio_uno',
                    'articulos.precio_dos',
                    'articulos.precio_tres',
                    'articulos.precio_cuatro',

                    'articulos.precio_venta',
                    'articulos.stock',
                    'personas.nombre as nombre_proveedor',
                    'articulos.descripcion',
                    'articulos.condicion',
                    'articulos.fotografia',
                    // agregado el 26.01,2024

                    'articulos.codigo_alfanumerico',
                    'articulos.descripcion_fabrica'
                )
                ->where('articulos.' . $criterio, 'like', '%' . $buscar . '%')
                ->distinct()
                ->orderBy('articulos.id', 'desc');
        }
        $articulos = $articulos->get();

        return [
            'articulos' => $articulos
        ];
    }

    public function buscadorGlobal(Request $request)
    {
        if (!$request->ajax()) {
            return redirect('/');
        }

        $idProveedor = $request->input('idProveedor');
        $filtro = $request->input('buscar');

        $campos = [
            'articulos.id',
            'articulos.codigo',
            'articulos.nombre',
            'articulos.precio_costo_unid',
            'articulos.precio_costo_paq',
            'articulos.unidad_envase',
            'personas.nombre as nombre_proveedor',
            'categorias.nombre as nombre_categoria'
        ];

        $query = Articulo::select($campos)
            ->join('categorias', 'articulos.idcategoria', '=', 'categorias.id')
            ->join('proveedores', 'articulos.idproveedor', '=', 'proveedores.id')
            ->join('personas', 'proveedores.id', '=', 'personas.id')
            ->where('idproveedor', $idProveedor)
            ->orderBy('articulos.id', 'desc');

        if ($filtro) {
            $query->where(function ($q) use ($filtro) {
                $q->where('articulos.nombre', 'like', '%' . $filtro . '%')
                    ->orWhere('articulos.codigo', 'like', '%' . $filtro . '%');
            });
        }

        $productos = $query->paginate(10);

        return response()->json(["articulos" => $productos]);
    }
    public function updateDescuento(Request $request, $id)
    {
        try {
            $articulo = Articulo::findOrFail($id);

            // 🔹 Limpiar la fecha si viene con formato ISO (ej: 2025-04-05T04:00:00.000Z)
            $fecha = $request->input('fecha_venc_descuento');
            if ($fecha) {
                // Si contiene una "T", recortamos solo la parte de fecha
                $fecha = strpos($fecha, 'T') !== false ? substr($fecha, 0, 10) : $fecha;
            }

            // 🔹 Actualizar los campos
            $articulo->descuento = $request->input('descuento');
            $articulo->fecha_venc_descuento = $fecha;
            $articulo->updated_at = now();
            $articulo->save();

            return response()->json([
                'message' => 'Descuento actualizado correctamente',
                'data' => [
                    'id' => $articulo->id,
                    'descuento' => $articulo->descuento,
                    'fecha_venc_descuento' => $articulo->fecha_venc_descuento,
                    'updated_at' => $articulo->updated_at,
                ]
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Error al actualizar el descuento',
                'details' => $e->getMessage()
            ], 500);
        }
    }



    public function listarArticulo(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $buscar = $request->buscar;
        $idProveedor = $request->idProveedor;

        $query = Articulo::join('categorias', 'articulos.idcategoria', '=', 'categorias.id')
            ->join('proveedores', 'articulos.idproveedor', '=', 'proveedores.id')
            ->join('personas', 'proveedores.id', '=', 'personas.id')
            ->select(
                'articulos.id',
                'articulos.idcategoria',
                'articulos.codigo',
                'articulos.nombre',
                'categorias.nombre as nombre_categoria',
                'articulos.precio_costo_unid',
                'articulos.stock',
                'personas.nombre as nombre_proveedor',
                'articulos.descripcion',
                'articulos.condicion',
                'articulos.unidad_envase',
                'articulos.fotografia',
                'articulos.precio_costo_paq',
                'articulos.vencimiento',
                'articulos.codigo_alfanumerico',
                'articulos.descripcion_fabrica',
                'articulos.precio_uno',
            )
            ->where('articulos.condicion', '=', 1);

        // Aplicar búsqueda global si hay texto
        if (!empty($buscar)) {
            $palabras = explode(' ', $buscar); // Dividir el texto en palabras
            $query->where(function ($q) use ($palabras) {
                foreach ($palabras as $palabra) {
                    $q->where(function ($sub) use ($palabra) {
                        $sub->where('articulos.nombre', 'like', '%' . $palabra . '%')
                            ->orWhere('articulos.descripcion', 'like', '%' . $palabra . '%')
                            ->orWhere('articulos.codigo', 'like', '%' . $palabra . '%')
                            ->orWhere('articulos.codigo_alfanumerico', 'like', '%' . $palabra . '%')
                            ->orWhere('articulos.descripcion_fabrica', 'like', '%' . $palabra . '%')
                            ->orWhere('personas.nombre', 'like', '%' . $palabra . '%');
                    });
                }
            });
        }


        $articulos = $query->orderBy('articulos.id', 'desc')->get();

        return ['articulos' => $articulos];
    }
    public function actualizarPrecioVenta(Request $request)
    {
        try {
            $articulo = Articulo::findOrFail($request->id);

            // Validar campos
            if ($request->precio_uno === null) {
                return response()->json([
                    "status" => "error",
                    "message" => "El precio de venta es requerido"
                ], 400);
            }

            $articulo->precio_uno = $request->precio_uno;
            $articulo->save();

            return response()->json([
                "status" => "success",
                "message" => "Precio de venta actualizado correctamente"
            ]);

        } catch (\Exception $e) {
            return response()->json([
                "status" => "error",
                "message" => "Error al actualizar precio de venta: " . $e->getMessage()
            ], 500);
        }
    }

    public function verificarLotes(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');
        $articuloId = $request->articuloId;
        $idAlmacen = $request->idalmacen;
        $lotes = Inventario::where('idarticulo', $articuloId)
            ->where('idalmacen', $idAlmacen)
            ->where('saldo_stock', '>', 0)
            ->orderBy('fecha_vencimiento', 'asc')
            ->get();
        return ['lotes' => $lotes];
    }


    public function listarArticuloVenta(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $empresa = \App\Services\CategoriaSiatCatalogo::empresaUsuario();
        $idempresa = $empresa->id;
        $columnasSiat = $this->columnasSiatArticuloVenta($empresa);
        $buscar = $request->buscar;
        $idAlmacen = $request->idAlmacen;

        if (empty($buscar))
            return ['articulos' => []];

        $palabrasBuscar = array_filter(explode(" ", $buscar));

        $articulos = DB::table('articulos')
            ->leftJoin('inventarios', function ($join) use ($idAlmacen) {
                $join->on('articulos.id', '=', 'inventarios.idarticulo')
                    ->where('inventarios.idalmacen', '=', $idAlmacen);
            })
            ->leftJoin('almacens', 'inventarios.idalmacen', '=', 'almacens.id')
            ->leftJoin('proveedores', 'articulos.idproveedor', '=', 'proveedores.id')
            ->leftJoin('personas', 'proveedores.id', '=', 'personas.id')
            ->leftJoin('categorias', 'articulos.idcategoria', '=', 'categorias.id')
            ->leftJoin('categoria_empresa_siat as ces', function ($join) use ($idempresa) {
                $join->on('ces.idcategoria', '=', 'categorias.id')
                    ->where('ces.idempresa', '=', $idempresa);
            })
            ->leftJoin('medidas', 'articulos.idmedida', '=', 'medidas.id')
            ->select(
                'articulos.id',
                'articulos.idcategoria',
                'articulos.codigo',
                'articulos.nombre',
                'articulos.precio_venta',
                'articulos.precio_uno',
                'articulos.precio_dos',
                'articulos.precio_tres',
                'articulos.precio_cuatro',
                'articulos.unidad_envase',
                'articulos.stock',
                'articulos.fotografia',
                'articulos.descripcion_fabrica',
                'articulos.condicion',
                'articulos.descuento',
                'articulos.fecha_venc_descuento',
                DB::raw("IFNULL(almacens.nombre_almacen, 'Sin asignar') as nombre_almacen"),
                DB::raw('IFNULL(SUM(inventarios.saldo_stock), 0) as saldo_stock'),
                'personas.nombre as contacto',
                'categorias.nombre as nombre_categoria',
                $columnasSiat[0],
                $columnasSiat[1],
                'medidas.descripcion_medida as medida',
                'medidas.codigoClasificador as codigoClasificador'
            )
            ->where('articulos.condicion', '=', 1);

        if (!empty($palabrasBuscar)) {
            $articulos->where(function ($query) use ($palabrasBuscar, $buscar) {
                foreach ($palabrasBuscar as $palabra) {
                    $query->where(function ($sub) use ($palabra) {
                        $sub->where('articulos.nombre', 'like', '%' . $palabra . '%')
                            ->orWhere('articulos.codigo', 'like', '%' . $palabra . '%')
                            ->orWhere('articulos.codigo_alfanumerico', 'like', '%' . $palabra . '%');
                    });
                }
            });
        }

        $articulos->groupBy(
            'articulos.id',
            'articulos.idcategoria',
            'articulos.codigo',
            'articulos.nombre',
            'articulos.nombre_generico',
            'articulos.precio_venta',
            'articulos.precio_uno',
            'articulos.precio_dos',
            'articulos.precio_tres',
            'articulos.precio_cuatro',
            'articulos.unidad_envase',
            'articulos.stock',
            'articulos.fotografia',
            'articulos.descripcion_fabrica',
            'articulos.condicion',
            'articulos.descuento',
            'articulos.fecha_venc_descuento',
            'almacens.nombre_almacen',
            'personas.nombre',
            'categorias.nombre',
            'ces.codigoProductoSin',
            'ces.actividadEconomica',
            'categorias.codigoProductoSin',
            'categorias.actividadEconomica',
            'medidas.descripcion_medida',
            'medidas.codigoClasificador'
        );

        $articulos->orderByRaw("
        CASE
            WHEN articulos.nombre LIKE ? THEN 1
            WHEN articulos.codigo LIKE ? THEN 1
            ELSE 3
        END
    ", ["{$buscar}%", "{$buscar}%"]);

        $articulos = $articulos->orderBy('articulos.nombre', 'asc')->get();

        foreach ($articulos as $art) {
            $this->anotarConfiguracionSiatArticulo($art);
        }

        return ['articulos' => $articulos];
    }

    public function descargarExcel(Request $request)
    {
        set_time_limit(300);
        ini_set('memory_limit', '1024M');

        $user = auth()->user();
        if (!$user || !in_array($user->idrol, [1, 4])) {
            return response()->json([
                'error' => true,
                'message' => 'Acceso denegado. Esta acción solo está permitida para Administradores.'
            ], 403);
        }

        if ($request->input('actualizacion') == '1') {
            // Todos los activos, sin aplicar filtros de la pantalla.
            return Excel::download(new ProductExport('', true), 'articulos_activos_actualizacion.xlsx');
        }

        $buscar = $request->buscar;
        return Excel::download(new ProductExport($buscar), 'articulos.xlsx');
    }

    public function descargarPDF(Request $request)
    {
        $user = auth()->user();
        if (!$user || !in_array($user->idrol, [1, 4])) {
            return response()->json([
                'error' => true,
                'message' => 'Acceso denegado. Esta acción solo está permitida para Administradores.'
            ], 403);
        }

        $buscar = $request->buscar;

        $query = Articulo::join('categorias', 'articulos.idcategoria', '=', 'categorias.id')
            ->join('proveedores', 'articulos.idproveedor', '=', 'proveedores.id')
            ->join('personas', 'proveedores.id', '=', 'personas.id')
            ->join('medidas', 'articulos.idmedida', '=', 'medidas.id')
            ->select(
                'articulos.id',
                'articulos.codigo',
                'articulos.nombre',
                'articulos.nombre_generico',
                'articulos.precio_venta',
                'articulos.stock',
                'categorias.nombre as nombre_categoria',
                'personas.nombre as nombre_proveedor',
                'medidas.descripcion_medida',
                'articulos.precio_costo_unid',
                'articulos.precio_uno',
                'articulos.precio_dos',
                'articulos.precio_tres'
            )
            ->where('articulos.condicion', '=', 1);

        if (!empty($buscar)) {
            $palabras = explode(' ', $buscar);
            $query->where(function ($q) use ($palabras) {
                foreach ($palabras as $palabra) {
                    $q->where(function ($sub) use ($palabra) {
                        $sub->where('articulos.nombre', 'like', '%' . $palabra . '%')
                            ->orWhere('articulos.descripcion', 'like', '%' . $palabra . '%')
                            ->orWhere('articulos.codigo', 'like', '%' . $palabra . '%')
                            ->orWhere('personas.nombre', 'like', '%' . $palabra . '%')
                            ->orWhere('categorias.nombre', 'like', '%' . $palabra . '%');
                    });
                }
            });
        }

        $articulos = $query->orderBy('articulos.nombre', 'asc')->get();

        $pdf = new ArticuloPDFConFooter('L', 'mm', 'A4');
        $pdf->AliasNbPages();
        $pdf->SetMargins(10, 10, 10);
        $pdf->SetAutoPageBreak(true, 15);
        $pdf->AddPage();

        // --- ENCABEZADO ---
        $rutaLogo = public_path('img/logoPrincipal.png');
        if (file_exists($rutaLogo)) {
            $pdf->Image($rutaLogo, 10, 5, 20);
        }

        $pdf->SetFont('Arial', 'B', 16);
        $pdf->SetTextColor(44, 62, 80);
        $pdf->Cell(0, 10, utf8_decode('REPORTE GENERAL DE ARTÍCULOS'), 0, 1, 'C');

        $pdf->SetFont('Arial', '', 10);
        $pdf->Cell(0, 6, utf8_decode('Fecha de emisión: ' . date('d/m/Y H:i:s') . ' | Usuario: ' . ($user->usuario ?? 'Sistema')), 0, 1, 'C');
        $pdf->Ln(5);

        // --- CAJA DE FILTROS ---
        $pdf->SetFillColor(236, 240, 241);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Rect(10, $pdf->GetY(), 277, 10, 'F');

        $pdf->SetX(12);
        $pdf->Cell(25, 10, utf8_decode('Búsqueda:'), 0, 0, 'L');
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(120, 10, utf8_decode($buscar ?: 'Ninguna'), 0, 0, 'L');

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(25, 10, utf8_decode('Total Registros:'), 0, 0, 'L');
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(50, 10, $articulos->count(), 0, 1, 'L');
        $pdf->Ln(5);

        // --- CABECERA DE TABLA ---
        $pdf->SetFont('Arial', 'B', 8);
        $pdf->SetFillColor(52, 73, 94); // Azul oscuro corporativo
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetDrawColor(180, 180, 180);

        $pdf->Cell(22, 8, utf8_decode('CÓDIGO'), 1, 0, 'C', true);
        $pdf->Cell(85, 8, 'NOMBRE', 1, 0, 'L', true);
        $pdf->Cell(45, 8, utf8_decode('CATEGORÍA'), 1, 0, 'L', true);
        $pdf->Cell(35, 8, 'PROVEEDOR', 1, 0, 'L', true);
        $pdf->Cell(22, 8, 'C. COMPRA', 1, 0, 'R', true);
        $pdf->Cell(22, 8, 'P. UNIDAD', 1, 0, 'R', true);
        $pdf->Cell(23, 8, 'P. DOCENA', 1, 0, 'R', true);
        $pdf->Cell(23, 8, 'P. PAQUETE', 1, 1, 'R', true);

        // --- CUERPO DE TABLA ---
        $pdf->SetFont('Arial', '', 7);
        $pdf->SetTextColor(0, 0, 0);

        if ($articulos->count() == 0) {
            $pdf->Cell(277, 10, utf8_decode('No hay registros para mostrar.'), 1, 1, 'C');
        }

        $fill = false;
        foreach ($articulos as $row) {
            $pdf->SetFillColor($fill ? 245 : 255, $fill ? 245 : 255, $fill ? 245 : 255);

            $pdf->Cell(22, 7, utf8_decode(substr($row->codigo, 0, 15)), 1, 0, 'C', true);
            $pdf->SetFont('Arial', 'B', 7);
            $pdf->Cell(85, 7, utf8_decode(substr($row->nombre, 0, 55)), 1, 0, 'L', true);
            $pdf->SetFont('Arial', '', 7);
            $pdf->Cell(45, 7, utf8_decode(substr($row->nombre_categoria, 0, 30)), 1, 0, 'L', true);
            $pdf->Cell(35, 7, utf8_decode(substr($row->nombre_proveedor, 0, 22)), 1, 0, 'L', true);
            $pdf->Cell(22, 7, number_format((float) $row->precio_costo_unid, 2) . ' Bs', 1, 0, 'R', true);
            $pdf->Cell(22, 7, number_format((float) $row->precio_uno, 2) . ' Bs', 1, 0, 'R', true);
            $pdf->Cell(23, 7, number_format((float) $row->precio_dos, 2) . ' Bs', 1, 0, 'R', true);
            $pdf->Cell(23, 7, number_format((float) $row->precio_tres, 2) . ' Bs', 1, 1, 'R', true);
            $fill = !$fill;
        }

        $fecha = now()->format('Ymd_His');
        $nombreArchivo = "MisProductos_{$fecha}.pdf";

        return response($pdf->Output('S'), 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', "attachment; filename=\"$nombreArchivo\"");
    }

    public function buscarArticulo(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $filtro = $request->filtro;
        $articulos = Articulo::where('codigo', '=', $filtro)
            ->select('id', 'codigo', 'nombre', 'precio_costo_unid', 'fotografia', 'unidad_envase', 'descripcion')->orderBy('nombre', 'asc')->take(1)->get();

        return ['articulos' => $articulos];
    }
    public function buscarArticuloVenta(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $empresa = \App\Services\CategoriaSiatCatalogo::empresaUsuario();
        $idempresa = $empresa->id;
        $columnasSiat = $this->columnasSiatArticuloVenta($empresa);
        $filtro = trim($request->filtro);
        $idAlmacen = $request->idalmacen;

        $config = DB::table('configuracion_trabajos')->first();
        $permitir_ofertas = $config->permitir_ofertas ?? 0;

        $articulos = Articulo::join('medidas', 'articulos.idmedida', '=', 'medidas.id')
            ->join('categorias', 'articulos.idcategoria', '=', 'categorias.id')
            ->leftJoin('categoria_empresa_siat as ces', function ($join) use ($idempresa) {
                $join->on('ces.idcategoria', '=', 'categorias.id')
                    ->where('ces.idempresa', '=', $idempresa);
            })
            ->join('proveedores', 'articulos.idproveedor', '=', 'proveedores.id')
            ->join('personas', 'proveedores.id', '=', 'personas.id')
            ->leftJoin('inventarios', function ($join) use ($idAlmacen) {
                $join->on('inventarios.idarticulo', '=', 'articulos.id')
                    ->where('inventarios.idalmacen', '=', $idAlmacen);
            })
            ->select(
                'articulos.id',
                'articulos.idcategoria',
                'articulos.nombre',
                'articulos.codigo',
                'articulos.codigo_alfanumerico',
                'articulos.descripcion',
                'articulos.precio_uno',
                'articulos.precio_dos',
                'articulos.precio_tres',
                'articulos.precio_cuatro',
                'articulos.precio_costo_unid',
                'articulos.precio_costo_paq',
                'articulos.fotografia',
                'articulos.condicion',
                'categorias.nombre as nombre_categoria',
                'medidas.descripcion_medida as medida',
                'medidas.codigoClasificador as codigoClasificador',
                $columnasSiat[0],
                $columnasSiat[1],
                'articulos.unidad_envase',
                'articulos.descripcion_fabrica',
                'personas.nombre as nombre_proveedor',
                'articulos.descuento',
                'articulos.fecha_venc_descuento',
                DB::raw('IFNULL(SUM(inventarios.saldo_stock), 0) as saldo_stock'),
                DB::raw('ROUND(IFNULL(SUM(inventarios.saldo_stock) / NULLIF(articulos.unidad_envase, 0), 0), 2) as saldo_stock_cajas')
            )
            ->where('articulos.condicion', '=', 1)
            ->where(function ($query) use ($filtro) {
                $palabras = preg_split('/\s+/', $filtro);
                foreach ($palabras as $palabra) {
                    $query->where(function ($sub) use ($palabra) {
                        $sub->where('articulos.nombre', 'LIKE', "%{$palabra}%")
                            ->orWhere('articulos.codigo', 'LIKE', "%{$palabra}%")
                            ->orWhere('articulos.descripcion', 'LIKE', "%{$palabra}%")
                            ->orWhere('articulos.codigo_alfanumerico', 'LIKE', "%{$palabra}%");
                    });
                }
            })
            ->groupBy(
                'articulos.id',
                'articulos.idcategoria',
                'articulos.nombre',
                'articulos.codigo',
                'articulos.codigo_alfanumerico',
                'articulos.descripcion',
                'articulos.precio_uno',
                'articulos.precio_dos',
                'articulos.precio_tres',
                'articulos.precio_cuatro',
                'articulos.precio_costo_unid',
                'articulos.precio_costo_paq',
                'articulos.fotografia',
                'articulos.condicion',
                'categorias.nombre',
                'medidas.descripcion_medida',
                'medidas.codigoClasificador',
                'ces.codigoProductoSin',
                'ces.actividadEconomica',
                'categorias.codigoProductoSin',
                'categorias.actividadEconomica',
                'articulos.unidad_envase',
                'articulos.descripcion_fabrica',
                'personas.nombre',
                'articulos.descuento',
                'articulos.fecha_venc_descuento'
            )
            ->orderByRaw("
            CASE
                WHEN articulos.nombre LIKE ? THEN 1
                WHEN articulos.nombre LIKE ? THEN 2
                ELSE 3
            END
        ", ["{$filtro}%", "%{$filtro}%"])
            ->orderBy('articulos.nombre', 'asc')
            ->take(10)
            ->get();

        foreach ($articulos as $art) {
            if ($permitir_ofertas == 0) {
                $art->descuento = "0.00";
            }
            $this->anotarConfiguracionSiatArticulo($art);
        }

        return ['articulos' => $articulos];
    }


    public function store(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $user = auth()->user();
        if (!$user || !in_array($user->idrol, [1, 4])) {
            return response()->json([
                'error' => true,
                'message' => 'Acceso denegado. Esta acción solo está permitida para Administradores.'
            ], 403);
        }

        $articuloExistente = Articulo::where('codigo', $request->codigo)->first();
        if ($articuloExistente) {
            return response()->json([
                'error' => true,
                'message' => 'Ya existe un medicamento con el mismo código: ' . $articuloExistente->nombre
            ], 409);
        }

        $articulo = new Articulo();
        $articulo->idcategoria = $request->idcategoria;
        $articulo->vencimiento = $request->fechaVencimientoSeleccion;

        if ($request->idmedida && $request->idmedida !== 'undefined') {
            $articulo->idmedida = $request->idmedida;
        } else {
            $articulo->idmedida = 1;
        }

        $articulo->codigo = $request->codigo;
        $articulo->nombre = $request->nombre;
        $articulo->nombre_generico = $request->nombre;
        $articulo->unidad_envase = $request->unidad_envase;

        $articulo->precio_venta = $request->precio_uno;
        $articulo->precio_uno = $request->precio_uno;
        $articulo->precio_dos = $request->precio_dos;

        $articulo->precio_tres = $request->precio_tres;
        $articulo->precio_cuatro = $request->precio_cuatro;

        $articulo->costo_compra = $request->costo_compra;
        $articulo->stock = $request->stock;
        $articulo->idproveedor = $request->idproveedor;

        $articulo->precio_costo_unid = $request->precio_costo_unid;
        $articulo->precio_costo_paq = $request->precio_costo_paq;

        $articulo->descripcion = $request->descripcion;
        $articulo->codigo_alfanumerico = $request->codigo_alfanumerico;
        $articulo->descripcion_fabrica = $request->descripcion_fabrica;
        $articulo->condicion = '1';

        // Imagen
        if ($request->hasFile('fotografia')) {
            $imagen = $request->file("fotografia");
            $nombreimagen = Str::slug($request->nombre) . "." . $imagen->guessExtension();

            $ruta = public_path("img/articulo/");
            if (!File::isDirectory($ruta)) {
                File::makeDirectory($ruta, 0755, true);
            }

            copy($imagen->getRealPath(), $ruta . $nombreimagen);
            $articulo->fotografia = $nombreimagen;
        }

        $articulo->save();

        return ['idArticulo' => $articulo->id];
    }
    public function update(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $user = auth()->user();
        if (!$user || !in_array($user->idrol, [1, 4])) {
            return response()->json([
                'error' => true,
                'message' => 'Acceso denegado. Esta acción solo está permitida para Administradores.'
            ], 403);
        }

        // Reutilizar la ruta POST /articulo/actualizar sin tocar el formulario existente.
        if ($request->input('modo') === 'precios_tabla') {
            return $this->actualizarPreciosDesdeTabla($request);
        }

        try {
            DB::beginTransaction();

            $articulo = Articulo::findOrFail($request->id);

            $originalPrices = $articulo->only([
                'precio_venta',
                'precio_uno',
                'precio_dos',
                'precio_tres',
                'precio_cuatro',
                'precio_costo_paq',
                'precio_costo_unid',
                'costo_compra'
            ]);

            $articulo->idcategoria = $request->idcategoria;
            $articulo->codigo = $request->codigo;
            $articulo->nombre = $request->nombre;
            $articulo->unidad_envase = $request->unidad_envase;

            $articulo->precio_venta = $request->precio_venta;
            $articulo->precio_uno = $request->precio_uno;
            $articulo->precio_dos = $request->precio_dos;

            $articulo->precio_tres = $request->precio_tres;
            $articulo->precio_cuatro = $request->precio_cuatro;

            $articulo->precio_costo_unid = $request->precio_costo_unid;
            $articulo->precio_costo_paq = $request->precio_costo_paq;
            $articulo->costo_compra = $request->costo_compra;

            $articulo->stock = $request->stock;
            $articulo->descripcion = $request->descripcion;
            $articulo->vencimiento = $request->fechaVencimientoSeleccion;

            $articulo->idproveedor = $request->idproveedor;
            $articulo->idmedida = $request->idmedida ? $request->idmedida : $articulo->idmedida;

            $articulo->codigo_alfanumerico = $request->codigo_alfanumerico;
            $articulo->descripcion_fabrica = $request->descripcion_fabrica;

            if ($request->hasFile('fotografia')) {
                if ($articulo->fotografia != '') {
                    $rutaAnterior = public_path("img/articulo/" . $articulo->fotografia);
                    if (file_exists($rutaAnterior)) {
                        @unlink($rutaAnterior);
                    }
                }

                $imagen = $request->file("fotografia");
                $nombreimagen = Str::slug($request->nombre) . "." . $imagen->guessExtension();
                $ruta = public_path("img/articulo/");

                if (!File::isDirectory($ruta))
                    File::makeDirectory($ruta, 0755, true);

                copy($imagen->getRealPath(), $ruta . $nombreimagen);
                $articulo->fotografia = $nombreimagen;
            }

            $precioCambio = false;
            foreach ($originalPrices as $key => $originalValue) {
                $nuevoValor = $articulo->$key;
                if (round(floatval($originalValue), 2) !== round(floatval($nuevoValor), 2)) {
                    $precioCambio = true;
                    break;
                }
            }

            if ($precioCambio) {
                $articulo->precio_actualizado_en = now();
            }

            $articulo->save();
            DB::commit();

            return response()->json(['status' => 'success']);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }



    public function desactivar(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $user = auth()->user();
        if (!$user || !in_array($user->idrol, [1, 4])) {
            return response()->json([
                'error' => true,
                'message' => 'Acceso denegado. Esta acción solo está permitida para Administradores.'
            ], 403);
        }

        $articulo = Articulo::findOrFail($request->id);
        $articulo->condicion = '0';
        $articulo->save();
    }

    public function activar(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $user = auth()->user();
        if (!$user || !in_array($user->idrol, [1, 4])) {
            return response()->json([
                'error' => true,
                'message' => 'Acceso denegado. Esta acción solo está permitida para Administradores.'
            ], 403);
        }

        $articulo = Articulo::findOrFail($request->id);
        $articulo->condicion = '1';
        $articulo->save();
    }
    //--------LISTADO PARA PEDIDO PROVEEDOR---------------
    public function listPedProve(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        Log::info('Data', [
            'idProveedor' => $request->idProveedor,
            'buscar' => $request->buscar,
            'criterio' => $request->criterio,
        ]);

        $buscar = $request->buscar;
        $criterio = $request->criterio;
        $idProveedor = $request->idProveedor;

        $articulos = Articulo::join('categorias', 'articulos.idcategoria', '=', 'categorias.id')
            ->join('proveedores', 'articulos.idproveedor', '=', 'proveedores.id')
            ->join('personas', 'proveedores.id', '=', 'personas.id')
            ->select(
                'articulos.id',
                //'articulos.idcategoria', 
                'articulos.codigo',
                'articulos.nombre as articulo',
                //'categorias.nombre as nombre_categoria', 
                'articulos.precio_costo_unid as precio',
                'articulos.precio_costo_paq',
                //'articulos.stock', 
                'personas.nombre as nombre_proveedor',
                'articulos.fotografia',
                'articulos.descripcion',
                //'articulos.fecha_vencimiento', 
                //'articulos.condicion', 
                'articulos.unidad_envase as unidad_x_paquete',
            )
            ->where('proveedores.id', '=', $idProveedor);
        //->orderBy('articulos.id', 'desc')->paginate(10);
        if (!empty($buscar)) {
            $articulos = $articulos->where(function ($query) use ($criterio, $buscar) {
                $query->where('articulos.' . $criterio, 'like', '%' . $buscar . '%');
            });
        }
        $articulos = $articulos->orderBy('articulos.id', 'desc')->paginate(6);
        return [
            'pagination' => [
                'total' => $articulos->total(),
                'current_page' => $articulos->currentPage(),
                'per_page' => $articulos->perPage(),
                'last_page' => $articulos->lastPage(),
                'from' => $articulos->firstItem(),
                'to' => $articulos->lastItem(),
            ],
            'articulos' => $articulos
        ];
    }

    public function importar(Request $request)
    {
        $user = auth()->user();

        if (!$user || !in_array($user->idrol, [1, 4])) {
            return response()->json([
                'error' => 'Acceso Restringido',
                'mensaje' => 'No tienes permisos para realizar importaciones masivas.'
            ], 403);
        }

        $modo = $request->input('modo', 'nuevo');
        if (in_array($modo, ['previsualizar_actualizacion', 'confirmar_actualizacion'], true)) {
            return $this->procesarActualizacionExcel($request, $user->id, $modo);
        }
        if ($modo !== 'nuevo') {
            return response()->json(['mensaje' => 'Modo de importación inválido.'], 422);
        }

        try {
            $request->validate([
                'archivo' => 'required|mimes:xlsx,xls',
            ]);

            $archivo = $request->file('archivo');

            $import = new ArticuloImport();
            Excel::import($import, $archivo);

            $errors = $import->getErrors();

            if (!empty($errors)) {
                return response()->json(['errors' => $errors], 422);
            } else {
                return response()->json(['mensaje' => 'Importación exitosa'], 200);
            }
        } catch (Exception $e) {
            Log::error('Error en la importación: ' . $e->getMessage());

            return response()->json(['error' => 'Error en la importación', 'mensaje' => $e->getMessage()], 500);
        }
    }

    private function procesarActualizacionExcel(Request $request, $usuario, $modo)
    {
        set_time_limit(300);
        ini_set('memory_limit', '1024M');

        $actualizacion = new ArticuloActualizacionExcel();
        if ($modo === 'previsualizar_actualizacion') {
            $request->validate([
                'archivo' => 'required|file|mimes:xlsx|max:20480',
                'campos' => 'required|array',
                'campos.*' => 'required|string',
            ]);
        } else {
            $request->validate(['token' => 'required|string|max:64']);
        }

        try {
            if ($modo === 'previsualizar_actualizacion') {
                $resultado = $actualizacion->previsualizar(
                    $request->file('archivo')->getRealPath(),
                    $request->input('campos'),
                    $usuario
                );
            } else {
                $resultado = $actualizacion->confirmar($request->input('token'), $usuario);
            }
            return response()->json($resultado);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['mensaje' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('Error en actualización masiva de artículos: ' . $e->getMessage());
            return response()->json([
                'mensaje' => 'No se pudo completar la operación. Verifique el archivo y genere una nueva vista previa para comprobar el estado de los productos.'
            ], 500);
        }
    }

    /**
     * Edición masiva de importes desde la tabla.
     * Solo se guardan campos de precio/costo explícitamente permitidos.
     */
    private function actualizarPreciosDesdeTabla(Request $request)
    {
        $permitidos = [
            'precio_costo_unid',
            'precio_costo_paq',
            'precio_uno',
            'precio_dos',
            'precio_tres',
            'precio_cuatro',
        ];
        $cambios = $request->input('cambios');
        if (!is_array($cambios) || count($cambios) === 0 || count($cambios) > 1000) {
            return response()->json([
                'status' => 'error',
                'mensaje' => 'Envíe entre 1 y 1000 productos para actualizar.'
            ], 422);
        }

        $plan = [];
        foreach ($cambios as $fila) {
            if (
                !is_array($fila) || !isset($fila['id'], $fila['campos'], $fila['anteriores']) ||
                !is_scalar($fila['id']) || is_bool($fila['id']) || !ctype_digit((string) $fila['id']) ||
                (int) $fila['id'] <= 0 || !is_array($fila['campos']) ||
                !is_array($fila['anteriores']) || empty($fila['campos'])
            ) {
                return response()->json(['status' => 'error', 'mensaje' => 'Datos de actualización inválidos.'], 422);
            }

            $id = (int) $fila['id'];
            if (isset($plan[$id])) {
                return response()->json(['status' => 'error', 'mensaje' => 'Producto repetido en la solicitud.'], 422);
            }

            $campos = $fila['campos'];
            $anteriores = $fila['anteriores'];
            if (
                array_diff(array_keys($campos), $permitidos) ||
                array_diff(array_keys($campos), array_keys($anteriores)) ||
                array_diff(array_keys($anteriores), array_keys($campos))
            ) {
                return response()->json(['status' => 'error', 'mensaje' => 'Se recibió un campo no permitido o incompleto.'], 422);
            }

            foreach ($campos as $campo => $valor) {
                // Decimales no negativos con un máximo de dos decimales.
                if (
                    !is_scalar($valor) || is_bool($valor) ||
                    !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', (string) $valor) ||
                    (float) $valor > 99999999.99
                ) {
                    return response()->json([
                        'status' => 'error',
                        'mensaje' => 'Importe inválido en el producto ID ' . $id . ', campo ' . $campo . '.'
                    ], 422);
                }
                $original = $anteriores[$campo];
                if ($original !== null && (!is_numeric($original) || !is_finite((float) $original))) {
                    return response()->json(['status' => 'error', 'mensaje' => 'Valor anterior inválido.'], 422);
                }
                $campos[$campo] = number_format((float) $valor, 2, '.', '');
            }
            $plan[$id] = ['campos' => $campos, 'anteriores' => $anteriores];
        }

        try {
            $actualizados = DB::transaction(function () use ($plan) {
                // Bloquear todos los productos antes de comprobar y actualizar.
                $articulos = Articulo::whereIn('id', array_keys($plan))
                    ->orderBy('id', 'asc')->lockForUpdate()->get()->keyBy('id');

                $actualizados = 0;
                foreach ($plan as $id => $fila) {
                    $articulo = $articulos->get($id);
                    if (!$articulo || (int) $articulo->condicion !== 1) {
                        throw new \DomainException('El producto ID ' . $id . ' ya no está activo. Ningún cambio fue guardado.');
                    }
                    $cambioReal = false;
                    foreach ($fila['campos'] as $campo => $nuevo) {
                        $actual = $articulo->$campo;
                        $anterior = $fila['anteriores'][$campo];

                        $coincide = ($actual === null || $anterior === null)
                            ? $actual === $anterior
                            : round((float) $actual, 2) === round((float) $anterior, 2);
                        if (!$coincide) {
                            throw new \DomainException('El producto ' . $articulo->codigo .
                                ' cambió en el campo ' . $campo . ' desde que comenzó la edición. Ningún cambio fue guardado. Cancele y vuelva a consultar.');
                        }

                        if ($actual === null || round((float) $actual, 2) !== round((float) $nuevo, 2)) {
                            $articulo->$campo = $nuevo;
                            $cambioReal = true;
                        }
                    }
                    if ($cambioReal) {
                        $articulo->precio_actualizado_en = now();
                        if (!$articulo->save()) {
                            throw new \RuntimeException('No se pudo guardar el artículo.');
                        }
                        $actualizados++;
                    }
                }
                return $actualizados;
            });

            return response()->json(['status' => 'success', 'actualizados' => $actualizados], 200);
        } catch (\DomainException $e) {
            return response()->json(['status' => 'error', 'mensaje' => $e->getMessage()], 409);
        } catch (\Throwable $e) {
            Log::error('Error al actualizar precios desde la tabla: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'mensaje' => 'No se pudo completar la actualización de precios. Verifique los valores e intente nuevamente.'
            ], 500);
        }
    }

    public function editarCostoUnidadPaquete(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        try {
            DB::beginTransaction();

            $articulo = Articulo::findOrFail($request->id);
            $articulo->precio_costo_unid = $request->precio_costo_unidad;
            $articulo->precio_costo_paq = $request->precio_costo_paquete;
            $articulo->save();

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Articulo actualizado correctamente',
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Error al actualizar articulo: ' . $e->getMessage()
            ], 500);
        }
    }

    public function editarPrecioCompraVenta(Request $request)
    {
        $articulo = Articulo::findOrFail($request->id);
        $articulo->precio_costo_unid = $request->precio_costo_unidad;
        $articulo->precio_costo_paq = $request->precio_costo_paquete;
        $articulo->precio_uno = $request->precio_uno;
        $articulo->precio_dos = $request->precio_dos;
        $articulo->precio_tres = $request->precio_tres;
        $articulo->precio_cuatro = $request->precio_cuatro;
        $articulo->save();
    }

    public function indexAjusteInven(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $buscar = trim($request->buscar);
        $idAlmacen = $request->idAlmacen;
        $idProveedor = $request->idProveedor;

        $query = Articulo::join('categorias', 'articulos.idcategoria', '=', 'categorias.id')
            ->join('proveedores', 'articulos.idproveedor', '=', 'proveedores.id')
            ->join('personas', 'proveedores.id', '=', 'personas.id')
            ->join('medidas', 'articulos.idmedida', '=', 'medidas.id')
            ->leftJoin('inventarios', function ($join) use ($idAlmacen) {
                $join->on('articulos.id', '=', 'inventarios.idarticulo')
                    ->where('inventarios.idalmacen', '=', $idAlmacen);
            })
            ->select(
                'articulos.id',
                'articulos.idcategoria',
                'articulos.idproveedor',
                'articulos.idmedida',
                'articulos.codigo',
                'articulos.nombre',
                'articulos.unidad_envase',
                'articulos.precio_costo_unid',
                'articulos.precio_costo_paq',
                'articulos.fotografia',
                'articulos.condicion',
                'categorias.nombre as nombre_categoria',
                'medidas.descripcion_medida',
                'personas.nombre as nombre_proveedor',

                DB::raw('IFNULL(SUM(inventarios.saldo_stock), 0) as stock_total_unidades'),

                DB::raw('FLOOR(IFNULL(SUM(inventarios.saldo_stock), 0) / NULLIF(articulos.unidad_envase, 0)) as stock_total_cajas'),

                DB::raw('(IFNULL(SUM(inventarios.saldo_stock), 0) % articulos.unidad_envase) as stock_total_unidades_sueltas'),

                DB::raw("CONCAT(
                    FLOOR(IFNULL(SUM(inventarios.saldo_stock), 0) / NULLIF(articulos.unidad_envase, 0)),
                    ' cajas y ',
                    (IFNULL(SUM(inventarios.saldo_stock), 0) % articulos.unidad_envase),
                    ' unidades'
                ) as stock_formateado")
            )
            ->where('articulos.condicion', '=', 1)
            ->groupBy(
                'articulos.id',
                'articulos.idcategoria',
                'articulos.idproveedor',
                'articulos.idmedida',
                'articulos.codigo',
                'articulos.nombre',
                'articulos.unidad_envase',
                'articulos.precio_costo_unid',
                'articulos.precio_costo_paq',
                'articulos.fotografia',
                'articulos.condicion',
                'categorias.nombre',
                'medidas.descripcion_medida',
                'personas.nombre'
            );

        if ($idProveedor) {
            $query->where('articulos.idproveedor', $idProveedor);
        }
        if (!empty($buscar)) {
            $palabrasBuscar = array_filter(explode(" ", $buscar));
            $query->where(function ($query) use ($palabrasBuscar, $buscar) {
                foreach ($palabrasBuscar as $palabra) {
                    $query->where('articulos.nombre', 'like', '%' . $palabra . '%');
                }
                $query->orWhere('articulos.codigo', 'like', '%' . $buscar . '%');
            });
        }

        $articulos = $query->orderBy('articulos.id', 'desc')->paginate(12);

        foreach ($articulos as $articulo) {
            $lotes = \DB::table('inventarios')
                ->select('id', 'fecha_vencimiento', 'saldo_stock')
                ->where('idarticulo', $articulo->id)
                ->where('idalmacen', $idAlmacen)
                ->where('saldo_stock', '>', 0)
                ->orderBy('fecha_vencimiento', 'asc')
                ->get();

            $articulo->lotes = $lotes;
        }

        return [
            'pagination' => [
                'total' => $articulos->total(),
                'current_page' => $articulos->currentPage(),
                'per_page' => $articulos->perPage(),
                'last_page' => $articulos->lastPage(),
                'from' => $articulos->firstItem(),
                'to' => $articulos->lastItem(),
            ],
            'articulos' => $articulos
        ];
    }

    public function listarTodos()
    {
        if (!request()->ajax()) {
            return redirect('/');
        }

        $articulos = Articulo::select(
            'id',
            'codigo',
            'nombre'
        )
            ->where('condicion', 1)
            ->orderBy('nombre')
            ->get();

        return [
            'articulos' => $articulos
        ];
    }

}

class ArticuloPDFConFooter extends FPDF
{
    public function Footer()
    {
        // Posición a 1.5 cm del final
        $this->SetY(-15);
        $this->SetFont('Arial', '', 8);
        $this->SetTextColor(0, 0, 0);
        // Número de página
        $this->Cell(0, 10, utf8_decode('Reporte Generado por el sistema - Página ' . $this->PageNo() . ' de {nb}'), 0, 0, 'C');
    }
}