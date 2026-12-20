<?php

namespace App\Http\Controllers;
use App\Almacen;
use App\Categoria;
use App\Venta;
use NumberFormatter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;
use Carbon\Carbon;
use App\Persona;
use App\Articulo;
use App\Inventario;
use App\DetalleVenta;
use App\User;
use App\Ingreso;
use App\CreditoVenta;
use App\CuotasCredito;
use PDF;
use App\ItemCompuesto;
use App\Empresa;
use App\Autorizaciondescuento;
use App\Caja;
use App\TransaccionesCaja;
use App\Factura;
use App\FacturaFueraLinea;
use App\FacturaInstitucional;
use App\Helpers\CustomHelpers;
use App\Http\Controllers\CifrasEnLetrasController;
use Illuminate\Support\Facades\Log;
use App\Notifications\NotifyAdmin;
use FPDF;
use chillerlan\QRCode\{QRCode, QROptions};
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use SebastianBergmann\Environment\Console;
use SimpleXMLElement;
use SoapClient;
use TheSeer\Tokenizer\Exception;
use App\Medida;
use App\MotivoAnulacion;
use App\PuntoVenta;
use App\Rol;
use App\Sucursales;
use Illuminate\Support\Facades\File;
use Phar;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;
use App\MovimientoInventario;
use App\Services\MovimientoInventarioService;
use App\Services\CodigosSiatVenta;
use App\Services\ReintentosFacturaSiat;
use App\Services\FiltrosEmpresaVenta;
use App\Services\AnulacionFiscalVenta;
use App\Services\LogoDocumentoVenta;


use function Ramsey\Uuid\v1;

class VentaController extends Controller
{
    private function validarClienteActivoParaVenta($idCliente)
    {
        if (empty($idCliente)) {
            throw new \Exception('Seleccione un cliente activo para registrar la venta.');
        }

        $clienteActivo = Persona::where('id', $idCliente)
            ->where('estado', 1)
            ->first();

        if ($clienteActivo) {
            return $clienteActivo;
        }

        $cliente = Persona::find($idCliente);

        if ($cliente && (int) $cliente->estado !== 1) {
            throw new \Exception('El cliente seleccionado está inactivo y no puede usarse en ventas.');
        }

        throw new \Exception('El cliente seleccionado no existe.');
    }

    private $fecha_formato;
    private $ventasMontoColumnsCache = null;

    public function __construct()
    {
        if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
    }

    private function ventasTieneColumnasMonto()
    {
        if ($this->ventasMontoColumnsCache === null) {
            $this->ventasMontoColumnsCache =
                Schema::hasColumn('ventas', 'monto_efectivo') &&
                Schema::hasColumn('ventas', 'monto_qr');
        }

        return $this->ventasMontoColumnsCache;
    }
    // Contexto operativo de ventas: nunca se obtiene el NIT del navegador.
    private function contextoOperativo($usuario, $exigirPunto = false)
    {
        $sucursal = Sucursales::where('id', $usuario->idsucursal)
            ->where('condicion', 1)->first();
        if (!$sucursal || !$sucursal->idempresa) {
            abort(422, 'La sucursal no está activa o no tiene empresa asignada.');
        }
        $empresa = Empresa::find($sucursal->idempresa);
        if (!$empresa) abort(422, 'La sucursal no tiene una empresa válida.');
        if (!\App\Services\EmpresaInstalacion::nitValido($empresa->nit)) {
            abort(422, 'Configure el NIT de la empresa antes de registrar ventas.');
        }

        $punto = PuntoVenta::where('id', $usuario->idpuntoventa)
            ->where('idsucursal', $sucursal->id)->where('estado', 1)->first();
        if ($exigirPunto && (!$punto || $punto->codigoPuntoVenta === null ||
            $punto->codigoPuntoVenta === '' || $sucursal->codigoSucursal === null ||
            $sucursal->codigoSucursal === '' || !$empresa->nit || !$empresa->token_siat)) {
            abort(422, 'Configure el punto de venta y los datos SIAT de esta sucursal.');
        }
        return [$sucursal, $empresa, $punto];
    }

    private function firmaContextoVenta($usuario, $sucursal, $empresa, $punto)
    {
        return \App\Services\ContextoVentaTemporal::firma($usuario, $sucursal, $empresa, $punto);
    }

    private function limpiarSesionSiat()
    {
        unset($_SESSION['scuis'], $_SESSION['scufd'], $_SESSION['scodigoControl'],
            $_SESSION['sdireccion'], $_SESSION['sfechaVigenciaCufd'],
            $_SESSION['venta_siat_contexto'], $_SESSION['venta_cuis_respuesta']);
    }

    private function respuestaContextoVenta($usuario, $incluirSucursales = false)
    {
        list($sucursal, $empresa, $punto) = $this->contextoOperativo($usuario);
        $caja = Caja::where('idsucursal', $sucursal->id)->latest()->first();
        $datos = [
            'idrol' => (int) $usuario->idrol,
            'usuario' => $usuario->usuario,
            'idsucursal' => (int) $sucursal->id,
            'sucursal' => $sucursal->nombre,
            'idempresa' => (int) $empresa->id,
            'empresa' => $empresa->nombre,
            'nit' => (string) $empresa->nit,
            'idpuntoventa' => $punto ? (int) $punto->id : null,
            'codigoPuntoVenta' => $punto ? $punto->codigoPuntoVenta : null,
            'puntoVenta' => $punto ? $punto->nombre : null,
            'firma' => $this->firmaContextoVenta($usuario, $sucursal, $empresa, $punto),
            'cajaAbierta' => $caja && (int) $caja->estado === 1,
            'almacenes' => Almacen::where('sucursal', $sucursal->id)->where('condicion', 1)
                ->orderBy('id')->get(['id', 'nombre_almacen']),
        ];
        if ($incluirSucursales && (int) $usuario->idrol === 4) {
            $datos['sucursales'] = Sucursales::where('condicion', 1)
                ->whereNotNull('idempresa')->with([
                    'empresas' => function ($q) { $q->select('id', 'nombre', 'nit'); },
                    'puntosVenta' => function ($q) {
                        $q->where('estado', 1)->select('id', 'idsucursal', 'nombre', 'codigoPuntoVenta');
                    }
                ])->orderBy('nombre')->get(['id', 'idempresa', 'nombre'])
                ->filter(function ($s) { return (bool) $s->empresas; })
                ->map(function ($s) {
                    return [
                        'id' => (int) $s->id, 'nombre' => $s->nombre,
                        'empresa' => $s->empresas->nombre, 'nit' => (string) $s->empresas->nit,
                        'puntos' => $s->puntosVenta->values(),
                    ];
                })->values();
        }
        return $datos;
    }

    public function contextoVenta()
    {
        return response()->json($this->respuestaContextoVenta(Auth::user(), true));
    }

    public function cambiarContextoVenta(Request $request)
    {
        $usuario = Auth::user();
        if ((int) $usuario->idrol !== 4) abort(403, 'Solo el superadministrador puede seleccionar otra sucursal.');
        $request->validate([
            'idsucursal' => 'required|integer|min:1',
            'idpuntoventa' => 'required|integer|min:1',
        ]);
        list($sucursal, $empresa, $punto) = \App\Services\ContextoVentaTemporal::datos(
            $usuario, $request->idsucursal, $request->idpuntoventa
        );
        $operativo = \App\Services\ContextoVentaTemporal::usuarioOperativo($usuario, $sucursal, $punto);
        $datos = $this->respuestaContextoVenta($operativo, true);
        $datos['token_contexto'] = \App\Services\ContextoVentaTemporal::emitir(
            $usuario, $sucursal, $empresa, $punto
        );
        $datos['temporal'] = true;
        return response()->json($datos);
    }

    private function validarFirmaVenta(Request $request, $usuario, $sucursal, $empresa, $punto, $obligatoria = true)
    {
        $firma = $this->firmaContextoVenta($usuario, $sucursal, $empresa, $punto);
        // Obligatorio para superadmin; compatibilidad con otros formularios existentes.
        $enviada = $request->input('contexto_venta');
        if ((($obligatoria && (int) $usuario->idrol === 4) || $enviada !== null) &&
            (!is_string($enviada) || !hash_equals($firma, $enviada))) {
            abort(409, 'Cambió el contexto de venta. Cierre el formulario y vuelva a pulsar Nuevo.');
        }
        return $firma;
    }

    private function validarSesionSiatVenta($firma, $exigirCufd = true)
    {
        if (($_SESSION['venta_siat_contexto'] ?? null) !== $firma || empty($_SESSION['scuis'])) {
            abort(409, 'El CUIS no corresponde a la sucursal y empresa actuales. Actualice los códigos SIAT.');
        }
        if ($exigirCufd && (empty($_SESSION['scufd']) || empty($_SESSION['scodigoControl']) ||
            empty($_SESSION['sfechaVigenciaCufd']) ||
            Carbon::parse($_SESSION['sfechaVigenciaCufd'], 'America/La_Paz')->isPast())) {
            abort(409, 'No hay CUFD vigente para esta sucursal y punto de venta.');
        }
    }

    private function guardarContextoEnVenta(Venta $venta, $sucursal, $empresa, $punto)
    {
        $venta->nit_emisor = (string) $empresa->nit;
        $venta->contexto_emisor = json_encode([
            'idempresa' => (int) $empresa->id, 'nit' => (string) $empresa->nit,
            'razonSocial' => $empresa->razonSocial, 'telefono' => $empresa->telefono,
            'nombre' => $empresa->nombre, 'direccion' => $empresa->direccion,
            'codigoSucursal' => $sucursal->codigoSucursal,
            'idpuntoventa' => $punto ? (int) $punto->id : null,
            'codigoPuntoVenta' => $punto ? $punto->codigoPuntoVenta : null
        ], JSON_UNESCAPED_UNICODE);
    }

    private function validarVentaEnContexto(Venta $venta, $usuario, $sucursal, $empresa, $punto)
    {
        if ((int) $venta->idsucursal !== (int) $sucursal->id ||
            ((int) $usuario->idrol === 2 && (int) $venta->idusuario !== (int) $usuario->id)) {
            abort(409, 'Seleccione la sucursal original de la venta para realizar la operación.');
        }
        if ($venta->nit_emisor && (string) $venta->nit_emisor !== (string) $empresa->nit) {
            abort(409, 'El NIT emisor original de la venta no coincide con el contexto activo.');
        }
        $guardado = json_decode((string) $venta->contexto_emisor, true);
        if (is_array($guardado) &&
            ((int) $guardado['idempresa'] !== (int) $empresa->id ||
            (string) $guardado['nit'] !== (string) $empresa->nit ||
            (string) $guardado['codigoSucursal'] !== (string) $sucursal->codigoSucursal ||
            (string) $guardado['idpuntoventa'] !== (string) ($punto ? $punto->id : null) ||
            (string) $guardado['codigoPuntoVenta'] !== (string) ($punto ? $punto->codigoPuntoVenta : null))) {
            abort(409, 'La empresa o punto de venta original no coincide con el contexto activo.');
        }
        return $guardado;
    }

    public function filtrosEmpresaVentas()
    {
        return response()->json(FiltrosEmpresaVenta::opciones(Auth::user()));
    }

    public function index(Request $request)
    {
        if (!$request->ajax()) {
            return redirect('/');
        }

        $buscar = $request->buscar;
        $usuario = \Auth::user();
        $idrol = $usuario->idrol;
        $idsucursal = $usuario->idsucursal;

        // Obtener codigoPuntoVenta
        $codigoPuntoVenta = '';
        if (!empty($usuario->idpuntoventa)) {
            $puntoVenta = PuntoVenta::find($usuario->idpuntoventa);
            if ($puntoVenta) {
                $codigoPuntoVenta = $puntoVenta->codigoPuntoVenta;
            }
        }

        // Obtener codigoSucursal
        $codigoSucursal = '';
        $sucursal = Sucursales::find($idsucursal);
        if ($sucursal) {
            $codigoSucursal = $sucursal->codigoSucursal;
        }

        // =====================================
        // CONSULTA PRINCIPAL INCLUYENDO TODOS LOS CLIENTES
        // =====================================
        $query = Persona::leftJoin('ventas', 'personas.id', '=', 'ventas.idcliente')
            ->leftJoin('users', 'ventas.idusuario', '=', 'users.id')
            ->leftJoin('sucursales', 'ventas.idsucursal', '=', 'sucursales.id')
            ->leftJoin('facturas', 'ventas.id', '=', 'facturas.idventa')

            ->select(
                'ventas.tipo_comprobante',
                DB::raw('COALESCE(ventas.idcliente, personas.id) as idcliente'),
                'ventas.idtipo_venta',
                'ventas.idtipo_pago', // <-- opcional dejarlo
                DB::raw("
                    CASE 
                        WHEN ventas.idtipo_pago = 1 THEN 'EFECTIVO'
                        WHEN ventas.idtipo_pago = 7 THEN 'QR'
                        WHEN ventas.idtipo_pago = 13 THEN 'COMPUESTO'
                        ELSE 'OTRO'
                    END as tipo_pago_texto
                "),
                'ventas.id',
                'ventas.idsucursal',
                'ventas.nit_emisor',
                'ventas.serie_comprobante',
                'ventas.num_comprobante',
                'ventas.fecha_hora',
                'ventas.impuesto',
                'ventas.total',
                'ventas.descuento_total',
                'ventas.estado',
                'users.usuario',
                'personas.nombre as razonSocial',
                'personas.num_documento as documentoid',
                'personas.telefono as telefonoCliente',
                'facturas.id as idFactura',
                'facturas.numeroFactura',
                'facturas.cuf',
                'facturas.cufd',
                'facturas.codigoControl',
                'facturas.correo',
                'facturas.fechaEmision',
                'sucursales.nombre as nombre_sucursal'
            )
            ->selectRaw("
                CASE 
                WHEN ventas.idtipo_venta = 2 THEN 
                    COALESCE(
                        (
                            SELECT cc.saldo_restante
                            FROM cuotas_credito cc
                            WHERE cc.idcredito = ventas.id
                            ORDER BY cc.numero_cuota DESC
                            LIMIT 1
                        ),
                        ventas.total
                    )
                ELSE 0
            END as saldo_restante
            ")

            ->where(function ($q) {
                $q->whereNotNull('ventas.id') // Si hay venta, la muestra (sea estado 1 o 0)
                    ->orWhereNull('ventas.id'); // Si no hay venta (null), también
            });

        // 🔹 FILTROS ESTRICTOS POR ROL Y FECHA
        $hoy = \Carbon\Carbon::today();

        if ($idrol == 4) {
            // Filtro por Sucursal
            if ($request->filled('sucursal_id')) {
                $query->where('ventas.idsucursal', $request->sucursal_id);
            }
            // Filtro por Fechas
            if ($request->filled('fecha_inicio') && $request->filled('fecha_fin')) {
                $query->whereDate('ventas.fecha_hora', '>=', $request->fecha_inicio)
                    ->whereDate('ventas.fecha_hora', '<=', $request->fecha_fin);
            } elseif ($request->filled('fecha_inicio')) {
                $query->whereDate('ventas.fecha_hora', '>=', $request->fecha_inicio);
            } elseif ($request->filled('fecha_fin')) {
                $query->whereDate('ventas.fecha_hora', '<=', $request->fecha_fin);
            }

        } elseif ($idrol == 1) {
            // Ventas de su sucursal y SOLO del día actual.
            $query->where('ventas.idsucursal', $idsucursal)
                ->whereDate('ventas.fecha_hora', $hoy);
        } elseif ($idrol == 2) {
            // Solo su sucursal y SOLO del día actual.
            $query->where('ventas.idsucursal', $idsucursal)
                ->whereDate('ventas.fecha_hora', $hoy)
                ->where(function ($q) use ($usuario) {
                    $q->where('ventas.idusuario', $usuario->id)
                        ->orWhere('users.idrol', 1);
                });
        } else {
            $query->where('ventas.idusuario', $usuario->id);
        }

        // 🔍 FILTRO BÚSQUEDA
        if (!empty($buscar)) {
            $query->where(function ($q) use ($buscar) {
                $q->where('ventas.num_comprobante', 'like', "%$buscar%")
                    ->orWhere('personas.num_documento', 'like', "%$buscar%")
                    ->orWhere('personas.nombre', 'like', "%$buscar%")
                    ->orWhere('ventas.fecha_hora', 'like', "%$buscar%")
                    ->orWhere('users.usuario', 'like', "%$buscar%");
            });
        }

        if ($request->filled('tipo_venta')) {
            $query->where('ventas.idtipo_venta', $request->tipo_venta);
        }

        $query->orderBy('ventas.fecha_hora', 'desc');

        FiltrosEmpresaVenta::aplicar($query, $request, $usuario);

        // Calcular totales conservando los filtros aplicados
        $totalesQuery = clone $query;

        // Limpiar las columnas del listado
        $totalesQuery->getQuery()->columns = null;

        // Eliminar el ordenamiento de la consulta clonada
        $totalesQuery->getQuery()->orders = null;

        // Calcular los totales por estado
        $totales = $totalesQuery
            ->selectRaw("
        COALESCE(SUM(
            CASE WHEN ventas.estado = 1
            THEN ventas.total ELSE 0 END
        ), 0) as total_ventas_activas,

        COALESCE(SUM(
            CASE WHEN ventas.estado = 0
            THEN ventas.total ELSE 0 END
        ), 0) as total_ventas_anuladas
    ")
            ->first();

        // ✅ SIN PAGINACIÓN
        $ventas = FiltrosEmpresaVenta::etiquetar($query->get());

        return [
            'ventas' => $ventas,
            'usuario' => $usuario,
            'codigoPuntoVenta' => $codigoPuntoVenta,
            'codigoSucursal' => $codigoSucursal,
            // Totales por estado
            'total_ventas_activas' => (float) $totales->total_ventas_activas,
            'total_ventas_anuladas' => (float) $totales->total_ventas_anuladas,
        ];
    }
    public function indexFactura(Request $request)
    {
        if (!$request->ajax()) {
            return redirect('/');
        }

        $buscar = $request->buscar;
        $usuario = \Auth::user();
        $idrol = $usuario->idrol;
        $idsucursal = $usuario->idsucursal;

        // Obtener el codigoPuntoVenta
        $codigoPuntoVenta = '';
        if (!empty($usuario->idpuntoventa)) {
            $puntoVenta = PuntoVenta::find($usuario->idpuntoventa);
            if ($puntoVenta) {
                $codigoPuntoVenta = $puntoVenta->codigoPuntoVenta;
            }
        }

        // Obtener el codigoSucursal
        $codigoSucursal = '';
        $sucursal = Sucursales::find($idsucursal);
        if ($sucursal) {
            $codigoSucursal = $sucursal->codigoSucursal;
        }

        $query = Venta::leftJoin('facturas', 'ventas.id', '=', 'facturas.idventa')
            ->join('users', 'ventas.idusuario', '=', 'users.id')
            ->join('personas', 'ventas.idcliente', '=', 'personas.id')
            ->join('sucursales', 'ventas.idsucursal', '=', 'sucursales.id')
            ->select(
                'ventas.tipo_comprobante as tipo_comprobante',
                'ventas.idcliente',
                'ventas.id',
                'ventas.idsucursal',
                'ventas.nit_emisor',
                'ventas.serie_comprobante',
                'ventas.num_comprobante',
                'ventas.fecha_hora',
                'ventas.impuesto',
                'ventas.total',
                'ventas.estado',
                'ventas.descuento_total',
                'ventas.idtipo_venta',
                'users.usuario',
                'personas.nombre as razonSocial',
                'personas.num_documento as documentoid',
                'personas.telefono as telefonoCliente',
                'facturas.id as idFactura',
                'facturas.numeroFactura',
                'facturas.cuf',
                'facturas.cufd',
                'facturas.codigoControl',
                'facturas.correo',
                'facturas.fechaEmision',
                'sucursales.nombre as nombre_sucursal',
                DB::raw("
                    CASE 
                        WHEN ventas.idtipo_pago = 1 THEN 'EFECTIVO'
                        WHEN ventas.idtipo_pago = 7 THEN 'QR'
                        WHEN ventas.idtipo_pago = 13 THEN 'COMPUESTO'
                        ELSE 'OTRO'
                    END as tipo_pago_texto
                "),
                // 👇 Campo adicional: facturaValidada
                \DB::raw("
                CASE 
                    WHEN facturas.id IS NOT NULL THEN 1
                    ELSE 0
                END as facturaValidada
            ")
            )
            ->where('ventas.tipo_comprobante', '=', 'FACTURA')
            ->orderBy('ventas.fecha_hora', 'desc');

        // 🔹 FILTROS ESTRICTOS POR ROL Y FECHA
        $hoy = \Carbon\Carbon::today();

        if ($idrol == 4) {
            // Filtro por Sucursal
            if ($request->filled('sucursal_id')) {
                $query->where('ventas.idsucursal', $request->sucursal_id);
            }
            // Filtro por Fechas
            if ($request->filled('fecha_inicio') && $request->filled('fecha_fin')) {
                $query->whereDate('ventas.fecha_hora', '>=', $request->fecha_inicio)
                    ->whereDate('ventas.fecha_hora', '<=', $request->fecha_fin);
            } elseif ($request->filled('fecha_inicio')) {
                $query->whereDate('ventas.fecha_hora', '>=', $request->fecha_inicio);
            } elseif ($request->filled('fecha_fin')) {
                $query->whereDate('ventas.fecha_hora', '<=', $request->fecha_fin);
            }

        } elseif ($idrol == 1) {
            // Ventas de su sucursal y SOLO del día actual.
            $query->where('ventas.idsucursal', $idsucursal)
                ->whereDate('ventas.fecha_hora', $hoy);
        } elseif ($idrol == 2) {
            // Solo su sucursal y SOLO del día actual.
            $query->where('ventas.idsucursal', $idsucursal)
                ->whereDate('ventas.fecha_hora', $hoy)
                ->where(function ($q) use ($usuario) {
                    $q->where('ventas.idusuario', $usuario->id)
                        ->orWhere('users.idrol', 1);
                });
        } else {
            $query->where('ventas.idusuario', $usuario->id);
        }

        // 🔍 FILTRO DE BÚSQUEDA
        if (!empty($buscar)) {
            $query->where(function ($q) use ($buscar) {
                $q->where('ventas.num_comprobante', 'like', '%' . $buscar . '%')
                    ->orWhere('personas.num_documento', 'like', '%' . $buscar . '%')
                    ->orWhere('personas.nombre', 'like', '%' . $buscar . '%')
                    ->orWhere('ventas.fecha_hora', 'like', '%' . $buscar . '%')
                    ->orWhere('users.usuario', 'like', '%' . $buscar . '%');
            });
        }

        if ($request->filled('tipo_venta')) {
            $query->where('ventas.idtipo_venta', $request->tipo_venta);
        }

        FiltrosEmpresaVenta::aplicar($query, $request, $usuario);

        // Calcular totales conservando los filtros aplicados
        $totalesQuery = clone $query;

        // Limpiar las columnas del listado
        $totalesQuery->getQuery()->columns = null;

        // Eliminar el ordenamiento de la consulta clonada
        $totalesQuery->getQuery()->orders = null;

        // Calcular los totales por estado
        $totales = $totalesQuery
            ->selectRaw("
        COALESCE(SUM(
            CASE WHEN ventas.estado = 1
            THEN ventas.total ELSE 0 END
        ), 0) as total_ventas_activas,

        COALESCE(SUM(
            CASE WHEN ventas.estado = 0
            THEN ventas.total ELSE 0 END
        ), 0) as total_ventas_anuladas
    ")
            ->first();

        $ventas = FiltrosEmpresaVenta::etiquetar($query->get());

        return [
            'ventas' => $ventas,
            'usuario' => $usuario,
            'codigoPuntoVenta' => $codigoPuntoVenta,
            'codigoSucursal' => $codigoSucursal,
            // Totales por estado
            'total_ventas_activas' => (float) $totales->total_ventas_activas,
            'total_ventas_anuladas' => (float) $totales->total_ventas_anuladas,
        ];
    }


    public function indexRecibo(Request $request)
    {
        if (!$request->ajax()) {
            return redirect('/');
        }

        $buscar = $request->buscar;
        $usuario = \Auth::user();
        $idrol = $usuario->idrol;
        $idsucursal = $usuario->idsucursal;

        // Obtener el codigoPuntoVenta
        $codigoPuntoVenta = '';
        if (!empty($usuario->idpuntoventa)) {
            $puntoVenta = PuntoVenta::find($usuario->idpuntoventa);
            if ($puntoVenta) {
                $codigoPuntoVenta = $puntoVenta->codigoPuntoVenta;
            }
        }

        // Obtener el codigoSucursal
        $codigoSucursal = '';
        $sucursal = Sucursales::find($idsucursal);
        if ($sucursal) {
            $codigoSucursal = $sucursal->codigoSucursal;
        }

        $query = Venta::join('users', 'ventas.idusuario', '=', 'users.id')
            ->join('personas', 'ventas.idcliente', '=', 'personas.id')
            ->join('sucursales', 'ventas.idsucursal', '=', 'sucursales.id')
            ->select(
                'ventas.tipo_comprobante as tipo_comprobante',
                'ventas.idcliente',
                'ventas.id',
                'ventas.idsucursal',
                'ventas.nit_emisor',
                'ventas.tipo_comprobante',
                'ventas.serie_comprobante',
                'ventas.num_comprobante',
                'ventas.fecha_hora',
                'ventas.impuesto',
                'ventas.total',
                'ventas.descuento_total',
                'ventas.estado',
                'ventas.idtipo_venta',
                'users.usuario',
                'personas.nombre as razonSocial',
                'personas.num_documento as documentoid',
                'personas.telefono as telefonoCliente',
                'sucursales.nombre as nombre_sucursal',
                DB::raw("
                    CASE 
                        WHEN ventas.idtipo_pago = 1 THEN 'EFECTIVO'
                        WHEN ventas.idtipo_pago = 7 THEN 'QR'
                        WHEN ventas.idtipo_pago = 13 THEN 'COMPUESTO'
                        ELSE 'OTRO'
                    END as tipo_pago_texto
                "),
            )
            ->where('ventas.tipo_comprobante', '=', 'RESIVO')
            ->orderBy('ventas.fecha_hora', 'desc');

        // 🔹 FILTROS ESTRICTOS POR ROL Y FECHA
        $hoy = \Carbon\Carbon::today();

        if ($idrol == 4) {
            // Filtro por Sucursal
            if ($request->filled('sucursal_id')) {
                $query->where('ventas.idsucursal', $request->sucursal_id);
            }
            // Filtro por Fechas
            if ($request->filled('fecha_inicio') && $request->filled('fecha_fin')) {
                $query->whereDate('ventas.fecha_hora', '>=', $request->fecha_inicio)
                    ->whereDate('ventas.fecha_hora', '<=', $request->fecha_fin);
            } elseif ($request->filled('fecha_inicio')) {
                $query->whereDate('ventas.fecha_hora', '>=', $request->fecha_inicio);
            } elseif ($request->filled('fecha_fin')) {
                $query->whereDate('ventas.fecha_hora', '<=', $request->fecha_fin);
            }

        } elseif ($idrol == 1) {
            // Ventas de su sucursal y SOLO del día actual.
            $query->where('ventas.idsucursal', $idsucursal)
                ->whereDate('ventas.fecha_hora', $hoy);
        } elseif ($idrol == 2) {
            // Solo su sucursal y SOLO del día actual.
            $query->where('ventas.idsucursal', $idsucursal)
                ->whereDate('ventas.fecha_hora', $hoy)
                ->where(function ($q) use ($usuario) {
                    $q->where('ventas.idusuario', $usuario->id)
                        ->orWhere('users.idrol', 1);
                });
        } else {
            $query->where('ventas.idusuario', $usuario->id);
        }

        // 🔍 FILTRO DE BÚSQUEDA
        if (!empty($buscar)) {
            $query->where(function ($q) use ($buscar) {
                $q->where('ventas.num_comprobante', 'like', '%' . $buscar . '%')
                    ->orWhere('personas.num_documento', 'like', '%' . $buscar . '%')
                    ->orWhere('personas.nombre', 'like', '%' . $buscar . '%')
                    ->orWhere('ventas.fecha_hora', 'like', '%' . $buscar . '%')
                    ->orWhere('users.usuario', 'like', '%' . $buscar . '%');
            });
        }

        if ($request->filled('tipo_venta')) {
            $query->where('ventas.idtipo_venta', $request->tipo_venta);
        }

        FiltrosEmpresaVenta::aplicar($query, $request, $usuario);

        // Calcular totales conservando los filtros aplicados
        $totalesQuery = clone $query;

        // Limpiar las columnas del listado
        $totalesQuery->getQuery()->columns = null;

        // Eliminar el ordenamiento de la consulta clonada
        $totalesQuery->getQuery()->orders = null;

        // Calcular los totales por estado
        $totales = $totalesQuery
            ->selectRaw("
        COALESCE(SUM(
            CASE WHEN ventas.estado = 1
            THEN ventas.total ELSE 0 END
        ), 0) as total_ventas_activas,

        COALESCE(SUM(
            CASE WHEN ventas.estado = 0
            THEN ventas.total ELSE 0 END
        ), 0) as total_ventas_anuladas
    ")
            ->first();

        $ventas = FiltrosEmpresaVenta::etiquetar($query->get());

        return [
            'ventas' => $ventas,
            'usuario' => $usuario,
            'codigoPuntoVenta' => $codigoPuntoVenta,
            'codigoSucursal' => $codigoSucursal,
            // Totales por estado
            'total_ventas_activas' => (float) $totales->total_ventas_activas,
            'total_ventas_anuladas' => (float) $totales->total_ventas_anuladas,
        ];
    }

    public function ventaOffline(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');
        $idtipoventa = $request->idtipo_venta;

        $buscar = $request->buscar;
        $criterio = $request->criterio;
        $usuario = \Auth::user();

        if ($buscar == '') {
            $facturasOffline = FacturaFueraLinea::join('ventas', 'factura_fuera_lineas.idventa', '=', 'ventas.id')
                ->join('personas', 'factura_fuera_lineas.idcliente', '=', 'personas.id')
                ->join('users', 'ventas.idusuario', '=', 'users.id')
                ->select(
                    'factura_fuera_lineas.*',
                    'ventas.tipo_comprobante as tipo_comprobante',
                    'ventas.serie_comprobante',
                    'ventas.num_comprobante as num_comprobante',
                    'ventas.fecha_hora as fecha_hora',
                    'ventas.impuesto as impuesto',
                    'ventas.total as total',
                    'ventas.estado as estado',
                    'personas.nombre as razonSocial',
                    'personas.email as email',
                    'personas.num_documento as documentoid',
                    'personas.complemento_id as complementoid',
                    'users.usuario as usuario'
                )
                ->orderBy('factura_fuera_lineas.id', 'desc')->paginate(3);
        } else {
            $facturasOffline = FacturaFueraLinea::join('ventas', 'factura_fuera_lineas.idventa', '=', 'ventas.id')
                ->join('personas', 'factura_fuera_lineas.idcliente', '=', 'personas.id')
                ->join('users', 'ventas.idusuario', '=', 'users.id')
                ->select(
                    'factura_fuera_lineas.*',
                    'ventas.tipo_comprobante as tipo_comprobante',
                    'ventas.serie_comprobante',
                    'ventas.num_comprobante as num_comprobante',
                    'ventas.fecha_hora as fecha_hora',
                    'ventas.impuesto as impuesto',
                    'ventas.total as total',
                    'ventas.estado as estado',
                    'personas.nombre as razonSocial',
                    'personas.email as email',
                    'personas.num_documento as documentoid',
                    'personas.complemento_id as complementoid',
                    'users.usuario as usuario'
                )
                ->where('factura_fuera_lineas.' . $criterio, 'like', '%' . $buscar . '%')
                ->orderBy('factura_fuera_lineas.id', 'desc')->paginate(3);
        }

        return [
            'pagination' => [
                'total' => $facturasOffline->total(),
                'current_page' => $facturasOffline->currentPage(),
                'per_page' => $facturasOffline->perPage(),
                'last_page' => $facturasOffline->lastPage(),
                'from' => $facturasOffline->firstItem(),
                'to' => $facturasOffline->lastItem(),
            ],
            'facturasOffline' => $facturasOffline,
            'usuario' => $usuario
        ];
    }

    public function indexBuscar(Request $request)
    {
        if (!$request->ajax()) {
            return redirect('/');
        }

        $buscar = $request->buscar;
        $criterio = $request->criterio;
        $usuario = \Auth::user();
        $idRoles = $request->idRoles;
        $idAlmacen = $request->idAlmacen;
        $fechaInicio = $request->fechaInicio;
        $fechaFin = $request->fechaFin;
        $idRoles = ($idRoles == 0) ? null : $idRoles;
        $idAlmacen = ($idAlmacen == 0) ? null : $idAlmacen;

        if ($buscar == '') {
            $ventas = Venta::join('personas', 'ventas.idcliente', '=', 'personas.id')
                ->join('users', 'ventas.idusuario', '=', 'users.id')
                ->join('detalle_ventas', 'ventas.id', '=', 'detalle_ventas.idventa')
                ->join('articulos', 'detalle_ventas.idarticulo', '=', 'articulos.id')
                ->join('inventarios', 'articulos.id', '=', 'inventarios.idarticulo')
                ->select(
                    'ventas.id',
                    'ventas.tipo_comprobante',
                    'ventas.serie_comprobante',
                    'ventas.num_comprobante',
                    'ventas.fecha_hora',
                    'ventas.impuesto',
                    'ventas.total',
                    'ventas.estado',
                    'personas.nombre as cliente',
                    'users.usuario',
                    'users.idrol',
                    'detalle_ventas.idarticulo'
                )
                ->distinct()
                ->where(function ($query) use ($idRoles) {
                    if ($idRoles !== null) {
                        $query->where('users.idrol', $idRoles);
                    }
                })
                ->where(function ($query) use ($idAlmacen) {
                    if ($idAlmacen !== null) {
                        $query->where('inventarios.idalmacen', $idAlmacen);
                    }
                });

            // Filtrar por fechas solo si se proporcionan fechas distintas de la actual
            if ($fechaInicio !== now()->toDateString() || $fechaFin !== now()->addDay()->toDateString()) {
                $ventas->whereBetween('ventas.fecha_hora', [$fechaInicio, $fechaFin]);
            }

            $ventas = $ventas->orderBy('ventas.id', 'desc')->paginate(6);
        } else {
            $ventas = Venta::join('personas', 'ventas.idcliente', '=', 'personas.id')
                ->join('users', 'ventas.idusuario', '=', 'users.id')
                ->join('detalle_ventas', 'ventas.id', '=', 'detalle_ventas.idventa')
                ->join('articulos', 'detalle_ventas.idarticulo', '=', 'articulos.id')
                ->join('inventarios', 'articulos.id', '=', 'inventarios.idarticulo')
                ->select(
                    'ventas.id',
                    'ventas.tipo_comprobante',
                    'ventas.serie_comprobante',
                    'ventas.num_comprobante',
                    'ventas.fecha_hora',
                    'ventas.impuesto',
                    'ventas.total',
                    'ventas.estado',
                    'personas.nombre as cliente',
                    'users.usuario',
                    'users.idrol',
                    'detalle_ventas.idarticulo'
                )
                ->distinct()
                ->where(function ($query) use ($idRoles) {
                    if ($idRoles !== null) {
                        $query->where('users.idrol', $idRoles);
                    }
                })
                ->where(function ($query) use ($idAlmacen) {
                    if ($idAlmacen !== null) {
                        $query->where('inventarios.idalmacen', $idAlmacen);
                    }
                })
                ->where('personas.' . $criterio, 'like', '%' . $buscar . '%');

            // Filtrar por fechas
            if ($fechaInicio !== now()->toDateString() || $fechaFin !== now()->addDay()->toDateString()) {
                $ventas->whereBetween('ventas.fecha_hora', [$fechaInicio, $fechaFin]);
            }

            $ventas = $ventas->orderBy('ventas.id', 'desc')->paginate(6);
        }

        return [
            'pagination' => [
                'total' => $ventas->total(),
                'current_page' => $ventas->currentPage(),
                'per_page' => $ventas->perPage(),
                'last_page' => $ventas->lastPage(),
                'from' => $ventas->firstItem(),
                'to' => $ventas->lastItem(),
            ],
            'ventas' => $ventas,
            'usuario' => $usuario
        ];
    }



    public function obtenerCabecera(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $id = $request->id;
        $venta = Venta::join('personas', 'ventas.idcliente', '=', 'personas.id')
            ->join('users', 'ventas.idusuario', '=', 'users.id')
            ->leftJoin('facturas', 'ventas.id', '=', 'facturas.idventa') // 👈 LEFT JOIN CON FACTURAS
            ->select(
                'ventas.id',
                'ventas.tipo_comprobante',
                'ventas.serie_comprobante',
                'ventas.num_comprobante',
                'ventas.fecha_hora',
                'ventas.impuesto',
                'ventas.total',
                'ventas.estado',
                'ventas.idtipo_venta',
                'personas.nombre',
                'users.usuario',
                'ventas.descuento_total',
                'facturas.descuentoAdicional' // 👈 TRAER EL DESCUENTO ADICIONAL
            )
            ->where('ventas.id', '=', $id)
            ->orderBy('ventas.id', 'desc')
            ->take(1)
            ->get();

        return ['venta' => $venta];
    }
    public function obtenerDetalles(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $id = $request->id;

        $detalles = DetalleVenta::join('articulos', 'detalle_ventas.idarticulo', '=', 'articulos.id')
            ->select(
                'detalle_ventas.cantidad',
                'detalle_ventas.precio',
                'detalle_ventas.descuento', // porcentaje
                'detalle_ventas.modo_venta',
                'articulos.nombre as articulo',
                'articulos.unidad_envase',
                'articulos.codigo',

                // 🔹 Subtotal sin descuento (2 decimales)
                DB::raw("
                    ROUND(
                        CASE 
                            WHEN detalle_ventas.modo_venta = 'caja' 
                                THEN detalle_ventas.precio * articulos.unidad_envase * detalle_ventas.cantidad
                            WHEN detalle_ventas.modo_venta = 'docena'
                                THEN detalle_ventas.precio * 12 * detalle_ventas.cantidad
                            ELSE 
                                detalle_ventas.precio * detalle_ventas.cantidad
                        END
                    , 2) as subtotal_sin_descuento
                "),
                // 🔹 Descuento en monto (2 decimales)
                DB::raw("
                    ROUND(
                        CASE 
                            WHEN detalle_ventas.modo_venta = 'caja' 
                                THEN detalle_ventas.descuento
                            WHEN detalle_ventas.modo_venta = 'docena'
                                THEN detalle_ventas.descuento
                            ELSE 
                                detalle_ventas.descuento
                        END
                    , 2) as descuento_monto
                "),
                // 🔹 Descuento total por producto (descuento por unidad * cantidad)
                DB::raw("
                    ROUND(
                        CASE 
                            WHEN detalle_ventas.modo_venta = 'caja' 
                                THEN detalle_ventas.descuento * detalle_ventas.cantidad
                            WHEN detalle_ventas.modo_venta = 'docena'
                                THEN detalle_ventas.descuento * detalle_ventas.cantidad
                            ELSE 
                                detalle_ventas.descuento * detalle_ventas.cantidad
                        END
                    , 2) as descuento_total_producto
                "),
                // 🔹 Subtotal con descuento aplicado (2 decimales)
                DB::raw("
                    ROUND(
                        CASE 
                            WHEN detalle_ventas.modo_venta = 'caja' 
                                THEN (detalle_ventas.precio * articulos.unidad_envase * detalle_ventas.cantidad) 
                                    - (detalle_ventas.descuento * detalle_ventas.cantidad)
                            WHEN detalle_ventas.modo_venta = 'docena'
                                THEN (detalle_ventas.precio * 12 * detalle_ventas.cantidad) 
                                    - (detalle_ventas.descuento * detalle_ventas.cantidad)
                            ELSE 
                                (detalle_ventas.precio * detalle_ventas.cantidad) 
                                    - (detalle_ventas.descuento * detalle_ventas.cantidad)
                        END
                    , 2) as subtotal
                ")
            )
            ->where('detalle_ventas.idventa', '=', $id)
            ->orderBy('detalle_ventas.id', 'asc')
            ->get();

        return ['detalles' => $detalles];
    }


    public function pdf(Request $request, $id)
    {
        $venta = Venta::join('personas', 'ventas.idcliente', '=', 'personas.id')
            ->join('users', 'ventas.idusuario', '=', 'users.id')
            ->select(
                'ventas.id',
                'ventas.tipo_comprobante',
                'ventas.serie_comprobante',
                'ventas.num_comprobante',
                'ventas.created_at',
                'ventas.impuesto',
                'ventas.total',
                'ventas.estado',
                'personas.nombre',
                'personas.tipo_documento',
                'personas.num_documento',
                'personas.direccion',
                'personas.email',
                'personas.telefono',
                'users.usuario'
            )
            ->where('ventas.id', '=', $id)
            ->orderBy('ventas.id', 'desc')->take(1)->get();

        $detalles = DetalleVenta::join('articulos', 'detalle_ventas.idarticulo', '=', 'articulos.id')
            ->select(
                'detalle_ventas.cantidad',
                'detalle_ventas.precio',
                'detalle_ventas.descuento',
                'articulos.nombre as articulo'
            )
            ->where('detalle_ventas.idventa', '=', $id)
            ->orderBy('detalle_ventas.id', 'desc')->get();

        $numventa = Venta::select('num_comprobante')->where('id', $id)->get();

        $pdf = \PDF::loadView('pdf.venta', ['venta' => $venta, 'detalles' => $detalles]);
        return $pdf->setPaper('a4', 'landscape')->download('venta-' . $numventa[0]->num_comprobante . '.pdf');
    }

    public function store(Request $request)
    {
        if (!$request->ajax()) {
            return redirect('/');
        }

        $idtipoventa = (int) $request->idtipo_venta;

        try {

            $this->validarClienteActivoParaVenta($request->idcliente);

            DB::beginTransaction();

            $usuario = User::where('id', Auth::id())->lockForUpdate()->firstOrFail();
            $usuario = \App\Services\ContextoVentaTemporal::aplicarSolicitud($usuario, $request);
            Auth::setUser($usuario);
            list($sucursal, $empresa, $punto) = $this->contextoOperativo(
                $usuario, $request->tipo_comprobante === 'FACTURA'
            );
            if ((int) $usuario->idrol === 4 && !$request->header('X-Venta-Contexto')) {
                abort(409, 'Seleccione la sucursal para esta venta antes de registrarla.');
            }
            if ($request->header('X-Venta-Contexto') && !empty($_SESSION['venta_registrada_id'])) {
                abort(409, 'Este formulario ya registró una venta. Pulse Nuevo para iniciar otra.');
            }
            // Serializar la asignación de números por sucursal, también para usuarios habituales.
            $sucursalBloqueada = Sucursales::where('id', $sucursal->id)->lockForUpdate()->firstOrFail();
            if ((int) $sucursalBloqueada->condicion !== 1 ||
                (int) $sucursalBloqueada->idempresa !== (int) $sucursal->idempresa ||
                (string) $sucursalBloqueada->codigoSucursal !== (string) $sucursal->codigoSucursal) {
                abort(409, 'Cambió la configuración de la sucursal. Pulse Nuevo nuevamente.');
            }
            $firma = $this->validarFirmaVenta($request, $usuario, $sucursal, $empresa, $punto);
            if (!Almacen::where('id', $request->idAlmacen)->where('sucursal', $sucursal->id)->where('condicion', 1)->exists()) {
                abort(422, 'El almacén no pertenece a la sucursal de la venta.');
            }
            if ($request->tipo_comprobante === 'FACTURA') {
                $this->validarSesionSiatVenta($firma);
                \App\Services\CategoriaSiatCatalogo::homologacionesFactura(
                    collect($request->data)->pluck('idarticulo')->all()
                );
            }

            // Validar caja abierta.
            if (!$this->validarCajaAbierta()) {

                DB::rollBack();

                return [
                    'id' => -1,
                    'caja_validado' => 'Debe tener una caja abierta'
                ];
            }

            // El número definitivo lo decide el servidor, dentro de la transacción.
            if ($request->tipo_comprobante === 'FACTURA') {
                $request->merge(['num_comprobante' =>
                    \App\Services\CorrelativoFacturaVenta::ultimo($sucursal, $empresa, true) + 1]);
            }

            // Registrar cabecera de venta.
            if ($request->tipo_comprobante === "RESIVO") {
                $venta = $this->crearVentaResivo($request);
            } else {
                $venta = $this->crearVenta($request);
            }

            $this->guardarContextoEnVenta($venta, $sucursal, $empresa, $punto);
            $venta->save();

            $this->actualizarDescuentoUsuarioLogueado();

            //$this->actualizarPrecios($request->data);

            $this->actualizarCaja($request, $venta);

            // Registrar detalles, inventario e historial.
            $this->registrarDetallesVenta(
                $venta,
                $request->data,
                $request->idAlmacen
            );

            // Registrar abono inicial si es venta a crédito.
            if ($idtipoventa === 2) {
                $this->registrarAbonoInicial($venta, $request);
            }

            DB::commit();
            if ($request->header('X-Venta-Contexto')) {
                $_SESSION['venta_registrada_id'] = $venta->id;
            }

        } catch (\Throwable $e) {

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                return response()->json(['id' => 0, 'message' => $e->getMessage()], $e->getStatusCode());
            }

            \Log::error('Error al registrar venta', [
                'error' => $e->getMessage(),
                'line' => $e->getLine()
            ]);

            return response()->json([
                'id' => 0,
                'message' => 'Error al registrar venta',
                'error' => $e->getMessage()
            ], 500);
        }

        // Notificar únicamente después de confirmar la venta.
        try {

            $this->notificarAdministradores();

        } catch (\Throwable $e) {

            \Log::warning('Error al notificar venta registrada', [
                'idventa' => $venta->id,
                'error' => $e->getMessage()
            ]);
        }

        return [
            'id' => $venta->id,
            'num_comprobante' => $venta->num_comprobante
        ];
    }

    private function calcularCantidadRealVenta($detalle)
    {
        $cantidad = $detalle['cantidad'] ?? 0;

        if (
            !is_numeric($cantidad) ||
            $cantidad <= 0 ||
            (int) $cantidad != $cantidad
        ) {
            throw new \Exception(
                'Cantidad de venta inválida para el artículo ID: '
                . ($detalle['idarticulo'] ?? '')
            );
        }

        $cantidad = (int) $cantidad;

        $modoVenta = strtolower(
            trim($detalle['modoVenta'] ?? 'unidad')
        );

        switch ($modoVenta) {

            case 'caja':

                $unidadEnvase = $detalle['unidad_envase'] ?? 1;

                if (
                    !is_numeric($unidadEnvase) ||
                    $unidadEnvase <= 0 ||
                    (int) $unidadEnvase != $unidadEnvase
                ) {
                    throw new \Exception(
                        'Cantidad de unidades por caja inválida.'
                    );
                }

                return $cantidad * (int) $unidadEnvase;

            case 'docena':

                return $cantidad * 12;

            default:

                return $cantidad;
        }
    }

    protected function registrarAbonoInicial($venta, Request $request)
    {
        $cuotas = $request->input('cuotas_credito', []);

        if (!is_array($cuotas) || empty($cuotas)) {
            return;
        }

        $primeraCuota = $cuotas[0];
        $usuario = \Auth::user();

        $montoPagado = $primeraCuota['precio_cuota'] ?? 0;
        $saldoRestante = $primeraCuota['saldo_restante'] ?? 0;
        $idcobrador = $usuario->id;
        $numeroCuota = $primeraCuota['numero_cuota'] ?? 1;
        $idtipo_pago = $primeraCuota['idtipo_pago'] ?? $venta->idtipo_pago;
        $idbanco = $request->idbanco ?? null;
        if ($montoPagado <= 0) {
            return;
        }

        // 🔹 Obtener la última caja de la sucursal del usuario
        $ultimaCaja = Caja::where('id', $venta->idcaja)->where('idsucursal', $venta->idsucursal)
            ->where('estado', 1)->lockForUpdate()->first();

        if (!$ultimaCaja) {
            throw new \Exception("No se encontró una caja para registrar el abono.");
        }

        // 🔥 ACTUALIZAR CAJA SOLO SI EL PAGO ES EFECTIVO
        if ($idtipo_pago == 1) {
            $ultimaCaja->ventasContado += $montoPagado;
            $ultimaCaja->saldototalventas += $montoPagado;
            $ultimaCaja->save();
        }

        // 🔥 REGISTRAR LA CUOTA
        CuotasCredito::create([
            'idcredito' => $venta->id,
            'idcaja' => $ultimaCaja->id,
            'idcobrador' => $idcobrador,
            'numero_cuota' => $numeroCuota,
            'fecha_pago' => isset($primeraCuota['fecha_pago'])
                ? Carbon::parse($primeraCuota['fecha_pago'])
                    ->setTimeFrom(Carbon::now())
                : now(),

            'fecha_cancelado' => isset($primeraCuota['fecha_cancelado'])
                ? Carbon::parse($primeraCuota['fecha_cancelado'])
                    ->setTimeFrom(Carbon::now())
                : now(),
            'precio_cuota' => $montoPagado,
            'saldo_restante' => $saldoRestante,
            'estado' => $primeraCuota['estado'] ?? 'Pagado',
            'idtipo_pago' => $idtipo_pago,
            'idbanco' => $idbanco,
        ]);
        if ($saldoRestante <= 0) {
            $venta->estado = 1;
        } else {
            $venta->estado = 2;
        }

        $venta->save();
    }


    public function abonarCuota(Request $request)
    {
        DB::beginTransaction();

        try {
            $venta = Venta::find($request->idventa);
            $usuario = \Auth::user();
            $montoIngresado = floatval($request->monto);
            $tipoPago = intval($request->idtipo_pago);
            // caja actual
            $caja = Caja::where('idsucursal', $usuario->idsucursal)->latest()->first();
            if (!$caja) {
                throw new \Exception("No existe caja abierta.");
            }
            if ($tipoPago === 7 && empty($request->idbanco)) {
                return ['error' => 'Debe seleccionar un banco antes de registrar el pago.'];
            }

            $idbanco = ($tipoPago === 7) ? ($request->idbanco ?: null) : null;

            // Si no existe venta, registrar directamente como saldo a favor del cliente
            if (!$venta) {
                $persona = Persona::where('num_documento', $request->idcliente)->first();

                if (!$persona) {
                    return ['error' => 'Cliente no encontrado.'];
                }

                // Registrar saldo a favor en persona
                $persona->saldo_favor = ($persona->saldo_favor ?? 0) + $request->monto;
                $persona->save();

                // Registrar en CuotasCredito con idcredito nulo
                CuotasCredito::create([
                    'idcredito' => null,
                    'idcaja' => $caja->id, // si quieres puedes asignar caja abierta, o dejar null
                    'idcobrador' => $usuario->id,
                    'numero_cuota' => 0,
                    'fecha_pago' => now(),
                    'fecha_cancelado' => now(),
                    'precio_cuota' => $request->monto,
                    'descuento' => 0,
                    'saldo_restante' => 0 - $request->monto,
                    'estado' => 'Saldo a Favor',
                    'idtipo_pago' => $tipoPago,
                    'idbanco' => ($tipoPago === 7) ? ($request->idbanco ?: null) : null,
                    'idcliente' => $persona->id,
                ]);
                // Actualizar caja
                if ($tipoPago == 1) {
                    $caja->ventasContado += $request->monto;
                    $caja->saldototalventas += $request->monto;
                    $caja->saldoCaja += $request->monto;
                }
                if ($tipoPago == 7) {
                    $caja->ventasQR += $request->monto;
                    $caja->saldototalventas += $request->monto;
                }
                $caja->save();
                DB::commit();

                return [
                    'success' => true,
                    'tipo' => 'saldo_favor',
                    'montoRegistrado' => $request->monto,
                    'mensaje' => 'Monto registrado directamente como saldo a favor del cliente y en CuotasCredito.'
                ];
            }


            // ============================
            // Si la venta existe, se mantiene la lógica original
            // ============================


            $ultimaCuota = CuotasCredito::where('idcredito', $venta->id)
                ->orderByDesc('numero_cuota')
                ->first();

            $saldoActual = $ultimaCuota ? floatval($ultimaCuota->saldo_restante) : floatval($venta->total);
            $numeroCuota = $ultimaCuota ? $ultimaCuota->numero_cuota + 1 : 1;

            $montoRegistrado = $montoIngresado;
            $nuevoSaldo = $saldoActual - $montoRegistrado;
            $estadoCuota = ($nuevoSaldo < 0) ? 'Saldo a Favor' : 'Cancelado';

            if ($tipoPago === 5) { // descuento
                CuotasCredito::create([
                    'idcredito' => $venta->id,
                    'idcaja' => $caja->id,
                    'idcobrador' => $usuario->id,
                    'numero_cuota' => $numeroCuota,
                    'fecha_pago' => now(),
                    'fecha_cancelado' => now(),
                    'precio_cuota' => 0,
                    'descuento' => $montoRegistrado,
                    'saldo_restante' => $nuevoSaldo,
                    'estado' => $estadoCuota,
                    'idtipo_pago' => 5,
                    'idbanco' => null,
                ]);

                $venta->descuento_total = ($venta->descuento_total ?? 0) + $montoRegistrado;
                $venta->total = max(($venta->total - $montoRegistrado), 0);
                $venta->estado = ($nuevoSaldo == 0) ? 1 : 2;
                $venta->save();

                DB::commit();

                return [
                    'success' => true,
                    'tipo' => 'descuento',
                    'montoRegistrado' => $montoRegistrado,
                    'nuevoSaldo' => $nuevoSaldo
                ];
            }

            // Cuota normal
            CuotasCredito::create([
                'idcredito' => $venta->id,
                'idcaja' => $caja->id,
                'idcobrador' => $usuario->id,
                'numero_cuota' => $numeroCuota,
                'fecha_pago' => now(),
                'fecha_cancelado' => now(),
                'precio_cuota' => $montoRegistrado,
                'descuento' => 0,
                'saldo_restante' => $nuevoSaldo,
                'estado' => $estadoCuota,
                'idtipo_pago' => $tipoPago,
                'idbanco' => $idbanco,
            ]);

            // Actualizar caja
            if ($tipoPago == 1) {
                $caja->ventasContado += $montoRegistrado;
                $caja->saldototalventas += $montoRegistrado;
                $caja->saldoCaja += $montoRegistrado;
            }
            if ($tipoPago == 7) {
                $caja->ventasQR += $montoRegistrado;
                $caja->saldototalventas += $montoRegistrado;
            }
            $caja->save();

            $venta->estado = ($nuevoSaldo == 0) ? 1 : 2;
            $venta->save();
            $this->actualizarSaldoFavorPersona($venta, $nuevoSaldo);

            DB::commit();

            return ['success' => true];

        } catch (\Exception $e) {
            DB::rollBack();
            return ['error' => $e->getMessage()];
        }
    }

    private function actualizarSaldoFavorPersona($venta, $saldo)
    {
        if ($saldo < 0) {
            $persona = Persona::find($venta->idcliente);
            if ($persona) {
                $persona->saldo_favor = ($persona->saldo_favor ?? 0) + abs($saldo);
                $persona->save();
            }
        }
    }



    public function indexFiltrar(Request $request)
    {
        $buscar = $request->buscar;
        $criterio = $request->criterio;

        $tipoVenta = $request->tipo_venta;  // 👈 llega desde Vue

        $query = Venta::join('clientes', 'ventas.idcliente', '=', 'clientes.id')
            ->select('ventas.*', 'clientes.nombre')
            ->orderBy('ventas.id', 'desc');

        // 🔥 FILTRO DE TIPO DE VENTA
        if ($tipoVenta == 1) {
            $query->where('ventas.idtipo_venta', 1); // Contado
        } else if ($tipoVenta == 2) {
            $query->where('ventas.idtipo_venta', 2); // Crédito
        }

        // tu filtro normal
        if ($buscar != '') {
            $query->where("ventas.$criterio", 'like', "%$buscar%");
        }

        $ventas = $query->paginate(10);

        return [
            'pagination' => [
                'total' => $ventas->total(),
                'current_page' => $ventas->currentPage(),
                'per_page' => $ventas->perPage(),
                'last_page' => $ventas->lastPage(),
                'from' => $ventas->firstItem(),
                'to' => $ventas->lastItem(),
            ],
            'ventas' => $ventas
        ];
    }



    public function store2(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');
        $idtipoventa = $request->idtipo_venta;

        dd($request->data); // <-- Muestra los datos recibidos


        try {
            $this->validarClienteActivoParaVenta($request->idcliente);
            DB::beginTransaction();

            if (!$this->validarCajaAbierta()) {
                return ['id' => -1, 'caja_validado' => 'Debe tener una caja abierta'];
            }

            if ($request->tipo_comprobante === "RESIVO") {
                // Crear venta con RESIVO
                $venta = $this->crearVentaResivo2($request);
            } else {
                // Crear venta regular (con factura)
                $venta = $this->crearVenta2($request);
            }

            //$this->actualizarCaja($request);
            $this->actualizarDescuentoUsuarioLogueado();
            $this->actualizarPrecios($request->data);
            $this->registrarDetallesVenta($venta, $request->data, $request->idAlmacen);
            $this->notificarAdministradores();

            DB::commit();
            return ['id' => $venta->id];
        } catch (Exception $e) {
            DB::rollBack();
        }
    }

    private function validarCajaAbierta()
    {
        $usuario = auth()->user(); // Obtener el usuario logueado
        $ultimaCaja = Caja::where('idsucursal', $usuario->idsucursal) // Filtrar por sucursal del usuario
            ->latest()
            ->lockForUpdate()->first();
        return $ultimaCaja && $ultimaCaja->estado == '1'; // Verificar si la última caja está abierta
    }

    private function actualizarPrecios($detalles)
    {
        foreach ($detalles as $det) {

            if (!isset($det['idarticulo']) || !isset($det['precioseleccionado'])) {
                continue; // Evita errores si faltan datos
            }

            // Si el artículo es el 4648, no actualizar su precio
            if ($det['idarticulo'] == 4648) {
                continue;
            }

            // Convertir precio a decimal (float) con 4 decimales
            $precio = number_format((float) $det['precioseleccionado'], 4, '.', '');

            $articulo = Articulo::find($det['idarticulo']); // Buscar artículo por ID

            if ($articulo) {

                // 🔹 GUARDAR PRECIO ANTERIOR
                $precioOriginal = round(floatval($articulo->precio_uno), 4);
                $precioNuevo = round(floatval($precio), 4);

                // 🔹 SI EL PRECIO CAMBIA, ACTUALIZAR FECHA
                if ($precioOriginal !== $precioNuevo) {
                    $articulo->precio_actualizado_en = now();
                }

                // 🔹 ACTUALIZAR PRECIO
                $articulo->precio_uno = $precio;

                $articulo->save(); // Guardar cambios
            }
        }
    }

    private function calcularDescuentoMaximo($detalles)
    {
        $descuento = 0;
        foreach ($detalles as $ep => $det) {
            $descuento = $det['descuento'];
        }
        return $descuento;
    }

    private function crearVenta($request)
    {
        $venta = new Venta();
        $venta->fill($request->only([
            'idcliente',
            'idtipo_pago',
            'idtipo_venta',
            'tipo_comprobante',
            'serie_comprobante',
            'num_comprobante',
            'descuento_total',
            'impuesto',
            'total',
            'idbanco'
        ]));

        // ✅ Validar que idtipo_venta sea solo 1 o 2, si no, asignar 1
        if (empty($venta->idtipo_venta) || ($venta->idtipo_venta !== 1 && $venta->idtipo_venta !== 2)) {
            $venta->idtipo_venta = 1;
        }

        // Usuario logueado
        $usuario = \Auth::user();


        // Asignar manualmente campos adicionales
        $venta->idusuario = $usuario->id;
        $venta->idsucursal = $usuario->idsucursal; // ✅ Nuevo: guardar la sucursal del usuario logueado
        $venta->fecha_hora = now()->setTimezone('America/La_Paz');

        // Asignar idalmacen desde el request (llega como idAlmacen)
        $venta->idalmacen = $request->idAlmacen;

        // Estado: 2 si es crédito, 1 si es contado
        $venta->estado = $request->idtipo_venta == 2 ? 2 : 1;

        // Obtener la última caja abierta de la sucursal del usuario logueado
        $ultimaCajaAbierta = Caja::where('idsucursal', $usuario->idsucursal)
            ->where('estado', '1') // Caja abierta
            ->latest()
            ->first();

        if (!$ultimaCajaAbierta) {
            throw new \Exception('No hay una caja abierta para la sucursal del usuario.');
        }

        $venta->idcaja = $ultimaCajaAbierta->id;
        if ($request->idtipo_venta == 1 && $request->idtipo_pago == 7) {
            // Pago contado por banco
            $venta->idbanco = $request->idbanco;  // Debe venir desde el frontend
        } else {
            // Cualquier otro caso NO lleva banco
            $venta->idbanco = null;
        }

        // 🔥 GUARDAR MONTOS SEGÚN TIPO DE PAGO
        if ($this->ventasTieneColumnasMonto()) {
            if ($request->idtipo_pago == 1) {
                $venta->monto_efectivo = floatval($request->total);
                $venta->monto_qr = 0;
            } elseif ($request->idtipo_pago == 7) {
                $venta->monto_qr = floatval($request->total);
                $venta->monto_efectivo = 0;
            } elseif ($request->idtipo_pago == 13) {
                $venta->monto_qr = floatval($request->input('qr_pago', 0));
                $venta->monto_efectivo = floatval($request->input('efectivo_pago', 0));
            } else {
                $venta->monto_efectivo = 0;
                $venta->monto_qr = 0;
            }
        }

        // Guardar la venta
        $venta->save();

        // 🔹 Si se usó saldo a favor del cliente, vaciarlo
        $saldoFavorUsado = $request->input('saldo_favor_usado', 0);
        if ($saldoFavorUsado > 0 && $request->idcliente) {
            $persona = \App\Persona::find($request->idcliente);
            if ($persona) {
                $persona->saldo_favor = 0;
                $persona->save();
            }
        }
        /*
                // Si es crédito, registrar crédito y cuotas
                if ($request->idtipo_venta == 2) {
                    $creditoventa = $this->crearCreditoVenta($venta, $request);
                    $this->registrarCuotasCredito($creditoventa, $request->cuotaspago);
                }*/

        return $venta;
    }

    private function crearVenta2($request)
    {
        $venta = new Venta();
        $venta->fill($request->only([
            'idcliente',
            'idtipo_pago',
            'idtipo_venta',
            'tipo_comprobante',
            'serie_comprobante',
            'num_comprobante',
            'descuento_total',
            'impuesto',
            'total'
        ]));

        // ✅ Validar que idtipo_venta sea solo 1 o 2, si no, asignar 1
        if (empty($venta->idtipo_venta) || ($venta->idtipo_venta !== 1 && $venta->idtipo_venta !== 2)) {
            $venta->idtipo_venta = 1;
        }

        // Usuario logueado
        $usuario = \Auth::user();

        // Asignar manualmente campos adicionales
        $venta->idusuario = $usuario->id;
        $venta->idsucursal = $usuario->idsucursal; // ✅ Nuevo: guardar la sucursal del usuario
        $venta->fecha_hora = now()->setTimezone('America/La_Paz');

        // Asignar idalmacen desde el request (llega como idAlmacen)
        $venta->idalmacen = $request->idAlmacen;

        // Estado: 2 si es crédito, 1 si es contado
        $venta->estado = $venta->idtipo_venta == 2 ? 2 : 1;

        // Obtener la última caja abierta de la sucursal del usuario logueado
        $ultimaCajaAbierta = Caja::where('idsucursal', $usuario->idsucursal)
            ->where('estado', '1') // Caja abierta
            ->latest()
            ->first();

        if (!$ultimaCajaAbierta) {
            throw new \Exception('No hay una caja abierta para la sucursal del usuario.');
        }

        $venta->idcaja = $ultimaCajaAbierta->id;

        // 🔥 GUARDAR MONTOS SEGÚN TIPO DE PAGO
        if ($this->ventasTieneColumnasMonto()) {
            if ($request->idtipo_pago == 1) {
                $venta->monto_efectivo = floatval($request->total);
                $venta->monto_qr = 0;
            } elseif ($request->idtipo_pago == 7) {
                $venta->monto_qr = floatval($request->total);
                $venta->monto_efectivo = 0;
            } elseif ($request->idtipo_pago == 13) {
                $venta->monto_qr = floatval($request->input('qr_pago', 0));
                $venta->monto_efectivo = floatval($request->input('efectivo_pago', 0));
            } else {
                $venta->monto_efectivo = 0;
                $venta->monto_qr = 0;
            }
        }

        // Guardar la venta
        $venta->save();

        // Si es crédito, registrar crédito y cuotas
        if ($request->idtipo_venta == 2) {
            $creditoventa = $this->crearCreditoVenta($venta, $request);
            $this->registrarCuotasCredito($creditoventa, $request->cuotaspago);
        }

        return $venta;
    }

    private function actualizarCaja($request, Venta $venta)
    {
        $usuario = \Auth::user(); // Obtener el usuario logueado

        // Obtener la última caja de la sucursal del usuario logueado
        $ultimaCaja = Caja::where('id', $venta->idcaja)->where('idsucursal', $venta->idsucursal)
            ->where('estado', 1)->lockForUpdate()->first();

        if (!$ultimaCaja) {
            throw new \Exception('No se encontró una caja en la sucursal del usuario.');
        }

        if ($request->idtipo_pago == 1) {
            // Actualizar caja en ventas y ventas efectivo
            if ($request->idtipo_venta == 2) {
                // Sumar a ventas crédito
                $ultimaCaja->saldoCaja += $request->primer_precio_cuota;
            } else {
                // Sumar a ventas contado
                $ultimaCaja->ventasContado += $request->total;
                $ultimaCaja->saldoCaja += $request->total;
                $ultimaCaja->saldototalventas += $request->total;
            }
        } elseif ($request->idtipo_pago == 7) {
            if ($request->idtipo_venta == 2) {
                // Sumar a ventas crédito
                $ultimaCaja->ventasQR += $request->primer_precio_cuota;
                $ultimaCaja->saldototalventas += $request->primer_precio_cuota;
            } else {
                // Sumar a ventas contado
                $ultimaCaja->ventasQR += $request->total;
                $ultimaCaja->saldototalventas += $request->total;
            }
        } elseif ($request->idtipo_pago == 13) {
            // 🔥 PAGO COMPUESTO: dividir entre QR y efectivo
            $montoQR = floatval($request->input('qr_pago', 0));
            $montoEfectivo = floatval($request->input('efectivo_pago', 0));

            if ($request->idtipo_venta == 2) {
                // Sumar a ventas crédito (dividir entre QR y efectivo)
                $ultimaCaja->ventasQR += $montoQR;
                $ultimaCaja->ventasContado += $montoEfectivo;
                $ultimaCaja->saldototalventas += ($montoQR + $montoEfectivo);
            } else {
                // Sumar a ventas contado (dividir entre QR y efectivo)
                $ultimaCaja->ventasQR += $montoQR;
                $ultimaCaja->ventasContado += $montoEfectivo;
                $ultimaCaja->saldoCaja += $montoEfectivo;
                $ultimaCaja->saldototalventas += ($montoQR + $montoEfectivo);
            }
        }

        $ultimaCaja->save();
    }

    private function registrarDetallesVenta($venta, $detalles, $idAlmacen)
    {
        $idAlmacen = (int) $idAlmacen;

        if ($idAlmacen !== (int) $venta->idalmacen) {
            throw new \Exception(
                'El almacén de la venta no coincide con el almacén del inventario.'
            );
        }

        if (empty($detalles)) {
            throw new \Exception(
                'La venta no contiene productos.'
            );
        }

        $detallesAgrupados = [];

        // ==========================================
        // 1. AGRUPAR DETALLES PARA LA SESIÓN
        // ==========================================

        foreach ($detalles as $det) {

            $id = $det['idarticulo'];
            $numLote = $det['num_lote'] ?? null;

            $key = $id . '_' . $numLote;

            if (!isset($detallesAgrupados[$key])) {

                $detallesAgrupados[$key] = [
                    'idarticulo' => $id,
                    'cantidad' => $det['cantidad'],
                    'precio' => $det['precioseleccionado'],
                    'descuento' => $det['descuento'],
                    'num_lote' => $numLote,
                    'modoVenta' => $det['modoVenta'],
                    'unidad_envase' => $det['unidad_envase']
                ];

            } else {

                $detallesAgrupados[$key]['cantidad'] += $det['cantidad'];

                $detallesAgrupados[$key]['descuento'] += $det['descuento'];
            }
        }

        // ==========================================
        // 2. IDENTIFICAR ARTÍCULOS INVOLUCRADOS
        // ==========================================

        $idsArticulos = collect($detalles)
            ->pluck('idarticulo')
            ->map(function ($id) {
                return (int) $id;
            })
            ->unique()
            ->values();

        $idsComponentes = ItemCompuesto::whereIn(
            'idarticulo',
            $idsArticulos->all()
        )
            ->pluck('iditem');

        // Incluir productos normales, compuestos y sus hijos.
        $idsArticulosBloquear = $idsArticulos
            ->merge($idsComponentes)
            ->map(function ($id) {
                return (int) $id;
            })
            ->unique()
            ->sort()
            ->values();

        // Bloquear artículos en orden consistente.
        foreach ($idsArticulosBloquear as $idArticulo) {

            Articulo::where('id', $idArticulo)
                ->lockForUpdate()
                ->firstOrFail();
        }

        // Fecha efectiva del movimiento.
        $fechaMovimiento = now()->setTimezone("America/La_Paz");

        // ==========================================
        // 3. REGISTRAR DETALLES DE VENTA
        // ==========================================

        foreach ($detalles as $det) {

            $idarticulo = (int) $det['idarticulo'];

            $articulo = Articulo::where('id', $idarticulo)
                ->lockForUpdate()
                ->firstOrFail();

            // Calcular cantidad real de la venta.
            $cantidadReal = $this->calcularCantidadRealVenta([
                'idarticulo' => $idarticulo,
                'cantidad' => $det['cantidad'],
                'modoVenta' => $det['modoVenta'],
                'unidad_envase' => $det['unidad_envase'] ?? 1
            ]);

            // Registrar detalle comercial.
            $detalleVenta = new DetalleVenta();
            $detalleVenta->idventa = $venta->id;
            $detalleVenta->idarticulo = $idarticulo;
            $detalleVenta->cantidad = $det['cantidad'];
            $detalleVenta->precio = $det['precioseleccionado'];
            $detalleVenta->descuento = $det['descuento'];

            if (isset($det['num_lote'])) {
                $detalleVenta->num_lote = $det['num_lote'];
            }

            $detalleVenta->modo_venta = $det['modoVenta'];
            $detalleVenta->save();

            // ==========================================
            // 4. PRODUCTOS COMPUESTOS
            // ==========================================

            if ($articulo->tipo_producto === 'C') {

                $itemsHijos = ItemCompuesto::where(
                    'idarticulo',
                    $articulo->id
                )
                    ->orderBy('iditem')
                    ->lockForUpdate()
                    ->get();

                if ($itemsHijos->isEmpty()) {

                    throw new \Exception(
                        'El producto compuesto ID: ' . $articulo->id
                        . ' no tiene componentes registrados.'
                    );
                }

                foreach ($itemsHijos as $itemHijo) {

                    $cantidadComponente = $itemHijo->cantidad ?? 1;

                    if (
                        !is_numeric($cantidadComponente) ||
                        $cantidadComponente <= 0 ||
                        (int) $cantidadComponente != $cantidadComponente
                    ) {
                        throw new \Exception(
                            'Cantidad inválida en el componente ID: '
                            . $itemHijo->iditem
                        );
                    }

                    // Cantidad real del componente.
                    $cantidadRealHijo = $cantidadReal
                        * (int) $cantidadComponente;

                    $this->actualizarInventario($idAlmacen, [

                        'idarticulo' => $itemHijo->iditem,

                        'cantidad' => $cantidadRealHijo,

                        // Ya se realizó la conversión a unidades.
                        'modoVenta' => 'unidad',
                        'unidad_envase' => 1,

                        'idventa' => $venta->id,
                        'iddetalle_venta' => $detalleVenta->id,
                        'idusuario' => auth()->id(),
                        'fecha_movimiento' => $fechaMovimiento,

                        'observacion' =>
                            'Salida por venta de producto compuesto ID: '
                            . $articulo->id
                    ]);
                }

                // No descontar stock del producto compuesto.

            } else {

                // ==========================================
                // 5. PRODUCTOS NORMALES
                // ==========================================

                $this->actualizarInventario($idAlmacen, [

                    'idarticulo' => $idarticulo,
                    'cantidad' => $cantidadReal,

                    // La cantidad ya está expresada en unidades.
                    'modoVenta' => 'unidad',
                    'unidad_envase' => 1,

                    'lote_id' => $det['lote_id'] ?? null,

                    'idventa' => $venta->id,
                    'iddetalle_venta' => $detalleVenta->id,
                    'idusuario' => auth()->id(),
                    'fecha_movimiento' => $fechaMovimiento,

                    'observacion' =>
                        'Salida de inventario por venta. Modo: '
                        . $det['modoVenta']
                ]);
            }
        }

        // ==========================================
        // 6. CONSERVAR DATOS DE SESIÓN
        // ==========================================

        $_SESSION['sventaId'] = $venta->id;
        $_SESSION['sidAlmacen'] = $idAlmacen;
        $_SESSION['sdetalle'] = $detallesAgrupados;
    }

    private function actualizarInventario($idAlmacen, $detalle)
    {
        $idAlmacen = (int) $idAlmacen;
        $idarticulo = (int) $detalle['idarticulo'];

        // Validar referencias del movimiento.
        if (
            empty($detalle['idventa']) ||
            empty($detalle['iddetalle_venta'])
        ) {
            throw new \Exception(
                'No se proporcionaron las referencias de la venta.'
            );
        }

        // ==========================================
        // 1. CALCULAR CANTIDAD REAL
        // ==========================================

        $cantidadReal = $this->calcularCantidadRealVenta($detalle);

        $cantidadRestante = $cantidadReal;

        // ==========================================
        // 2. BLOQUEAR ARTÍCULO
        // ==========================================

        Articulo::where('id', $idarticulo)
            ->lockForUpdate()
            ->firstOrFail();

        // ==========================================
        // 3. BLOQUEAR INVENTARIOS
        // ==========================================

        $inventariosBloqueados = Inventario::where(
            'idalmacen',
            $idAlmacen
        )
            ->where('idarticulo', $idarticulo)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        // Stock total anterior del producto en el almacén.
        $stockAnterior = (int) $inventariosBloqueados
            ->sum('saldo_stock');

        // Validar stock total disponible.
        if ($stockAnterior < $cantidadReal) {

            throw new \Exception(
                'Stock insuficiente para el artículo ID: '
                . $idarticulo
                . '. Disponible: ' . $stockAnterior
                . '. Requerido: ' . $cantidadReal
            );
        }

        // ==========================================
        // 4. DESCONTAR POR LOTE SELECCIONADO
        // ==========================================

        if (!empty($detalle['lote_id'])) {

            $inventario = $inventariosBloqueados
                ->firstWhere('id', $detalle['lote_id']);

            if (!$inventario) {

                throw new \Exception(
                    'No se encontró el lote seleccionado '
                    . 'para el artículo ID: ' . $idarticulo
                );
            }

            if ($inventario->saldo_stock < $cantidadReal) {

                throw new \Exception(
                    'Stock insuficiente en el lote seleccionado '
                    . 'del artículo ID: ' . $idarticulo
                    . '. Disponible: ' . $inventario->saldo_stock
                    . '. Requerido: ' . $cantidadReal
                );
            }

            $inventario->saldo_stock -= $cantidadReal;
            $inventario->save();

            $cantidadRestante = 0;

        } else {

            // ==========================================
            // 5. DESCONTAR POR FECHA DE VENCIMIENTO
            // ==========================================

            $inventarios = Inventario::where(
                'idalmacen',
                $idAlmacen
            )
                ->where('idarticulo', $idarticulo)
                ->where('saldo_stock', '>', 0)
                ->orderBy('fecha_vencimiento', 'asc')
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->get();

            foreach ($inventarios as $inventario) {

                if ($cantidadRestante <= 0) {
                    break;
                }

                $cantidadADescontar = min(
                    $cantidadRestante,
                    (int) $inventario->saldo_stock
                );

                $inventario->saldo_stock -= $cantidadADescontar;
                $inventario->save();

                $cantidadRestante -= $cantidadADescontar;
            }
        }

        // Verificar que se descontó toda la cantidad.
        if ($cantidadRestante > 0) {

            throw new \Exception(
                'No se pudo descontar completamente el inventario '
                . 'del artículo ID: ' . $idarticulo
            );
        }

        // ==========================================
        // 6. OBTENER STOCK POSTERIOR
        // ==========================================

        $stockActual = (int) Inventario::where(
            'idalmacen',
            $idAlmacen
        )
            ->where('idarticulo', $idarticulo)
            ->lockForUpdate()
            ->get()
            ->sum('saldo_stock');

        // Validar consistencia del movimiento.
        if (($stockAnterior - $stockActual) !== $cantidadReal) {

            throw new \Exception(
                'Inconsistencia en la salida de inventario '
                . 'del artículo ID: ' . $idarticulo
            );
        }

        // ==========================================
        // 7. REGISTRAR MOVIMIENTO HISTÓRICO
        // ==========================================

        $observacion = $detalle['observacion']
            ?? 'Salida de inventario por venta';

        if (!empty($detalle['lote_id'])) {

            $observacion .= '. Lote ID: ' . $detalle['lote_id'];
        }

        MovimientoInventarioService::registrar(
            $idarticulo,
            $idAlmacen,
            MovimientoInventario::VENTA,
            $stockAnterior,
            $stockActual,
            'VENTA',
            $detalle['idventa'],
            $detalle['iddetalle_venta'],
            $observacion,
            $detalle['idusuario'] ?? auth()->id(),
            $detalle['fecha_movimiento']
            ?? now()->setTimezone("America/La_Paz")
        );
    }


    private function revertirInventario()
    {
        $idAlmacen = $_SESSION['sidAlmacen'];
        $detalles = $_SESSION['sdetalle'];

        foreach ($detalles as $detalle) {
            $inventario = Inventario::where('idalmacen', $idAlmacen)
                ->where('idarticulo', $detalle['idarticulo'])
                ->firstOrFail();

            // Calcular cantidad real según modo de venta
            if ($detalle['modoVenta'] === 'caja') {
                $cantidadReal = $detalle['cantidad'] * $detalle['unidad_envase'];
            } elseif ($detalle['modoVenta'] === 'docena') {
                $cantidadReal = $detalle['cantidad'] * 12;
            } else {
                $cantidadReal = $detalle['cantidad'];
            }

            $inventario->saldo_stock += $cantidadReal;
            $inventario->save();
        }
    }


    public function eliminarVenta($id)
    {
        $venta = Venta::findOrFail($id);
        if ((int) $venta->idsucursal !== (int) Auth::user()->idsucursal ||
            (int) ($_SESSION['sventaId'] ?? 0) !== (int) $venta->id ||
            (int) ($_SESSION['sidAlmacen'] ?? 0) !== (int) $venta->idalmacen ||
            Factura::where('idventa', $venta->id)->exists()) {
            abort(409, 'No se puede revertir esta venta con la sesión actual.');
        }
        if ($venta->tipo_comprobante === 'FACTURA') {
            $intento = ReintentosFacturaSiat::ultimo($venta->id);
            if ($intento && !in_array($intento->estado, ['RECHAZADA', 'NO_ENCONTRADA'], true)) {
                abort(409, 'Existe un envío fiscal que debe resolverse antes de revertir esta venta.');
            }
        }
        $ultimaCaja = Caja::where('id', $venta->idcaja)->where('idsucursal', $venta->idsucursal)->firstOrFail();

        try {
            $idTipoPago = $venta->idtipo_pago;

            // Disminuir el saldo de la caja dependiendo del tipo de pago
            switch ($idTipoPago) {
                case 1: // Efectivo
                    $ultimaCaja->ventasContado -= $venta->total;
                    $ultimaCaja->saldototalventas -= ($venta->total);
                    $ultimaCaja->saldoCaja -= $venta->total;
                    break;
                case 7: // QR
                    $ultimaCaja->ventasQR -= ($venta->total);
                    $ultimaCaja->saldototalventas -= ($venta->total);
                    break;
                case 2: // Tarjeta
                    $ultimaCaja->ventasTarjeta -= ($venta->total);
                    $ultimaCaja->saldototalventas -= ($venta->total);
                    break;
                default:
                    // Manejo de otros tipos de pago si es necesario
                    break;
            }

            $ultimaCaja->save();
            $venta->delete();
            $this->revertirInventario();
            return response()->json('Venta eliminada correctamente', 200);
        } catch (\Exception $e) {
            return response()->json('Error al eliminar la venta: ' . $e->getMessage(), 500);
        }
    }

    public function eliminarVentaFalloSiat($id)
    {
        $venta = Venta::findOrFail($id);
        if ((int) $venta->idsucursal !== (int) Auth::user()->idsucursal ||
            (int) ($_SESSION['sventaId'] ?? 0) !== (int) $venta->id ||
            (int) ($_SESSION['sidAlmacen'] ?? 0) !== (int) $venta->idalmacen ||
            Factura::where('idventa', $venta->id)->exists()) {
            abort(409, 'No se puede revertir esta venta con la sesión actual.');
        }
        if ($venta->tipo_comprobante === 'FACTURA') {
            $intento = ReintentosFacturaSiat::ultimo($venta->id);
            if ($intento && !in_array($intento->estado, ['RECHAZADA', 'NO_ENCONTRADA'], true)) {
                abort(409, 'Existe un envío fiscal que debe resolverse antes de revertir esta venta.');
            }
        }
        $ultimaCaja = Caja::where('id', $venta->idcaja)->where('idsucursal', $venta->idsucursal)->firstOrFail();

        // Verificar que las variables de sesión estén definidas
        if (!isset($_SESSION['sidAlmacen']) || !isset($_SESSION['sdetalle'])) {
            return response()->json('Error: Variables de sesión no definidas.', 400);
        }

        // Obtener el ID del almacén y los detalles de la venta de la sesión
        $idAlmacen = $_SESSION['sidAlmacen'];
        $detalles = $_SESSION['sdetalle'];

        try {
            DB::beginTransaction();

            // Revertir el inventario
            foreach ($detalles as $det) {
                // Si el código de comida está en la tabla Inventario, aumentar el stock
                $disminuirStock = Inventario::join('articulos', 'inventarios.idarticulo', '=', 'articulos.id')
                    ->where('inventarios.idalmacen', $idAlmacen)
                    ->where('articulos.id', $det['idarticulo'])
                    ->firstOrFail();

                // Calcular cantidad real según modo de venta
                if ($det['modoVenta'] === 'caja') {
                    $cantidadReal = $det['cantidad'] * $det['unidad_envase'];
                } elseif ($det['modoVenta'] === 'docena') {
                    $cantidadReal = $det['cantidad'] * 12;
                } else {
                    $cantidadReal = $det['cantidad'];
                }

                $disminuirStock->saldo_stock += $cantidadReal;
                $disminuirStock->save();
            }

            // Eliminar todas las facturas relacionadas con la venta
            $facturas = Factura::where('idventa', $id)->get();
            foreach ($facturas as $factura) {
                $factura->delete();
            }

            // Eliminar todos los detalles de la venta
            $detallesVenta = DetalleVenta::where('idventa', $id)->get();
            foreach ($detallesVenta as $detalle) {
                $detalle->delete();
            }

            // Obtener el tipo de pago de la venta
            $venta = Venta::findOrFail($id);
            $idTipoPago = $venta->idtipo_pago;

            // Disminuir el saldo de la caja dependiendo del tipo de pago
            switch ($idTipoPago) {
                case 1: // Efectivo
                    $ultimaCaja->ventasContado -= $venta->total;
                    $ultimaCaja->saldototalventas -= ($venta->total - $venta->tarifaDelivery);
                    $ultimaCaja->saldoCaja -= $venta->total;
                    break;
                case 7: // QR
                    $ultimaCaja->ventasQR -= ($venta->total - $venta->tarifaDelivery);
                    $ultimaCaja->saldototalventas -= ($venta->total - $venta->tarifaDelivery);
                    break;
                case 2: // Tarjeta
                    $ultimaCaja->ventasTarjeta -= ($venta->total - $venta->tarifaDelivery);
                    $ultimaCaja->saldototalventas -= ($venta->total - $venta->tarifaDelivery);
                    break;
                default:
                    // Manejo de otros tipos de pago si es necesario
                    break;
            }

            $ultimaCaja->save();
            $venta->delete();

            DB::commit();
            return response()->json('Venta eliminada correctamente', 200);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json('Error al eliminar la venta: ' . $e->getMessage(), 500);
        }
    }

    private function notificarAdministradores()
    {
        $fechaActual = date('Y-m-d');
        $numVentas = Venta::whereDate('created_at', $fechaActual)->count();
        $numIngresos = Ingreso::whereDate('created_at', $fechaActual)->count();

        $arreglosDatos = [
            'ventas' => ['numero' => $numVentas, 'msj' => 'Ventas'],
            'ingresos' => ['numero' => $numIngresos, 'msj' => 'Ingresos']
        ];

        $allUsers = User::all();

        foreach ($allUsers as $notificar) {
            $user = User::findOrFail($notificar->id);
            $user->notify(new NotifyAdmin($arreglosDatos));
        }
    }


    public function desactivar(Request $request)
    {
        if (!$request->ajax()) {
            return redirect('/');
        }

        $request->validate([
            'id' => 'required|integer|exists:ventas,id'
        ]);

        try {

            DB::beginTransaction();

            // ==========================================
            // 1. OBTENER Y BLOQUEAR VENTA
            // ==========================================

            $venta = Venta::where('id', $request->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($venta->tipo_comprobante === 'FACTURA' || Factura::where('idventa', $venta->id)->exists()) {
                DB::rollBack();
                return response()->json(['error' => 'Las facturas deben anularse mediante el SIAT.'], 409);
            }

            // Evitar doble anulación.
            if ((string) $venta->estado === '0') {

                DB::rollBack();

                return response()->json([
                    'error' => 'La venta ya fue anulada previamente.'
                ], 400);
            }

            $tipoReposicion = $request->filled('tipo_reposicion')
                ? $request->tipo_reposicion
                : 'efectivo';
            $usuario = Auth::user();

            // ==========================================
            // 2. OBTENER Y BLOQUEAR CAJA ORIGINAL
            // ==========================================

            $ultimaCaja = Caja::where('id', $venta->idcaja)
                ->lockForUpdate()
                ->first();

            if (!$ultimaCaja) {

                throw new \Exception(
                    'No se encontró la caja asociada a la venta.'
                );
            }

            // ==========================================
            // 3. REPONER INVENTARIO Y REGISTRAR HISTORIAL
            // ==========================================

            $this->reponerInventarioPorAnulacion($venta);

            // ==========================================
            // 4. REVERTIR CAJA
            // ==========================================

            $this->revertirCajaPorAnulacion(
                $venta,
                $ultimaCaja,
                $usuario,
                $tipoReposicion,
                'recibo'
            );

            // ==========================================
            // 5. MARCAR VENTA COMO ANULADA
            // ==========================================

            $venta->estado = '0';
            $venta->save();

            $ultimaCaja->save();

            DB::commit();

            return response()->json([
                'mensaje' => 'Venta anulada correctamente.'
            ]);

        } catch (\Throwable $e) {

            DB::rollBack();

            \Log::error('Error al anular venta', [
                'idventa' => $request->id,
                'error' => $e->getMessage(),
                'line' => $e->getLine()
            ]);

            return response()->json([
                'error' => $e->getMessage()
            ], 500);
        }
    }

    private function calcularUnidadesPorModo(
        $cantidad,
        $modoVenta,
        $unidadEnvase = 1
    ) {
        $cantidad = (float) $cantidad;

        $unidadEnvase = max(1, (int) $unidadEnvase);

        $modo = strtolower((string) $modoVenta);

        if ($modo === 'caja') {

            return (int) round($cantidad * $unidadEnvase);
        }

        if ($modo === 'docena') {

            return (int) round($cantidad * 12);
        }

        return (int) round($cantidad);
    }

    private function sumarStockArticulo(
        $idAlmacen,
        $idArticulo,
        $unidades,
        $idVenta,
        $idDetalleVenta,
        $observacion = null,
        $fechaMovimiento = null
    ) {
        $idAlmacen = (int) $idAlmacen;
        $idArticulo = (int) $idArticulo;
        $unidades = (int) $unidades;

        if ($unidades <= 0) {

            throw new \Exception(
                'Cantidad inválida para reponer el artículo ID: '
                . $idArticulo
            );
        }

        // ==========================================
        // 1. BLOQUEAR ARTÍCULO
        // ==========================================

        Articulo::where('id', $idArticulo)
            ->lockForUpdate()
            ->firstOrFail();

        // ==========================================
        // 2. OBTENER STOCK ANTERIOR
        // ==========================================

        $inventarios = Inventario::where(
            'idarticulo',
            $idArticulo
        )
            ->where('idalmacen', $idAlmacen)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $stockAnterior = (int) $inventarios->sum('saldo_stock');

        // ==========================================
        // 3. OBTENER INVENTARIO PARA REPOSICIÓN
        // ==========================================

        $inventario = Inventario::where(
            'idarticulo',
            $idArticulo
        )
            ->where('idalmacen', $idAlmacen)
            ->orderBy('fecha_vencimiento', 'asc')
            ->orderBy('id', 'asc')
            ->lockForUpdate()
            ->first();

        if (!$inventario) {

            throw new \Exception(
                'Inventario no encontrado para artículo ID: '
                . $idArticulo
            );
        }

        // ==========================================
        // 4. REPONER STOCK
        // ==========================================

        $inventario->saldo_stock += $unidades;
        $inventario->save();

        // ==========================================
        // 5. OBTENER STOCK POSTERIOR
        // ==========================================

        $stockActual = (int) Inventario::where(
            'idarticulo',
            $idArticulo
        )
            ->where('idalmacen', $idAlmacen)
            ->lockForUpdate()
            ->get()
            ->sum('saldo_stock');

        // Validar consistencia de la reposición.
        if (($stockActual - $stockAnterior) !== $unidades) {

            throw new \Exception(
                'Inconsistencia al reponer el inventario '
                . 'del artículo ID: ' . $idArticulo
            );
        }

        // ==========================================
        // 6. REGISTRAR MOVIMIENTO HISTÓRICO
        // ==========================================

        MovimientoInventarioService::registrar(
            $idArticulo,
            $idAlmacen,
            MovimientoInventario::ANULACION_VENTA,
            $stockAnterior,
            $stockActual,
            'VENTA',
            $idVenta,
            $idDetalleVenta,
            $observacion ?? 'Reposición por anulación de venta',
            auth()->id(),
            $fechaMovimiento
            ?? now()->setTimezone("America/La_Paz")
        );
    }

    private function prepararReposicionesAnulacion(Venta $venta)
    {
        $idAlmacen = (int) $venta->idalmacen;

        // ==========================================
        // 1. OBTENER DETALLES DE LA VENTA
        // ==========================================

        $detalles = DetalleVenta::where('idventa', $venta->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($detalles->isEmpty()) {

            throw new \Exception(
                'La venta no contiene detalles registrados.'
            );
        }

        // ==========================================
        // 2. VERIFICAR SI YA EXISTE UNA REPOSICIÓN
        // ==========================================

        $anulacionExistente = MovimientoInventario::where(
            'tipo_referencia',
            'VENTA'
        )
            ->where('idreferencia', $venta->id)
            ->where(
                'tipo_movimiento',
                MovimientoInventario::ANULACION_VENTA
            )
            ->exists();

        if ($anulacionExistente) {

            throw new \Exception(
                'La venta ya contiene movimientos de anulación.'
            );
        }

        // ==========================================
        // 3. BUSCAR MOVIMIENTOS ORIGINALES
        // ==========================================

        $movimientosOriginales = MovimientoInventario::where(
            'tipo_referencia',
            'VENTA'
        )
            ->where('idreferencia', $venta->id)
            ->where('tipo_movimiento', MovimientoInventario::VENTA)
            ->orderBy('id')
            ->get();

        $reposiciones = [];

        // ==========================================
        // 4. VENTAS NUEVAS CON HISTORIAL
        // ==========================================

        if ($movimientosOriginales->isNotEmpty()) {

            $idsDetalles = $detalles->pluck('id')
                ->map(function ($id) {
                    return (int) $id;
                })
                ->all();

            $idsDetallesConHistorial = [];

            foreach ($movimientosOriginales as $movimiento) {

                if (
                    (int) $movimiento->cantidad >= 0 ||
                    (int) $movimiento->idalmacen !== $idAlmacen ||
                    !in_array(
                        (int) $movimiento->iddetalle_referencia,
                        $idsDetalles,
                        true
                    )
                ) {

                    throw new \Exception(
                        'Movimiento original de venta inconsistente. ID: '
                        . $movimiento->id
                    );
                }

                $idsDetallesConHistorial[] =
                    (int) $movimiento->iddetalle_referencia;

                $reposiciones[] = [
                    'idarticulo' => (int) $movimiento->idarticulo,
                    'idalmacen' => (int) $movimiento->idalmacen,

                    // Convertir la salida negativa en entrada positiva.
                    'cantidad' => abs((int) $movimiento->cantidad),

                    'iddetalle_venta' =>
                        $movimiento->iddetalle_referencia,

                    'observacion' =>
                        'Reposición por anulación de venta. '
                        . 'Movimiento original ID: '
                        . $movimiento->id
                ];
            }

            // Verificar que todos los detalles tengan historial.
            $detallesSinHistorial = array_diff(
                $idsDetalles,
                array_unique($idsDetallesConHistorial)
            );

            if (!empty($detallesSinHistorial)) {

                throw new \Exception(
                    'La venta contiene un historial de inventario incompleto.'
                );
            }

        } else {

            // ==========================================
            // 5. VENTAS ANTIGUAS SIN HISTORIAL
            // ==========================================

            foreach ($detalles as $detalle) {

                $articulo = Articulo::findOrFail(
                    $detalle->idarticulo
                );

                // Producto compuesto.
                if ($articulo->tipo_producto === 'C') {

                    $itemsHijos = ItemCompuesto::where(
                        'idarticulo',
                        $articulo->id
                    )->get();

                    if ($itemsHijos->isEmpty()) {

                        throw new \Exception(
                            'No se puede determinar la composición original '
                            . 'del artículo ID: ' . $articulo->id
                        );
                    }

                    foreach ($itemsHijos as $itemHijo) {

                        $articuloHijo = Articulo::findOrFail(
                            $itemHijo->iditem
                        );

                        $cantidadBase = (float) $detalle->cantidad
                            * (float) ($itemHijo->cantidad ?: 1);

                        $unidadesHijo = $this->calcularUnidadesPorModo(
                            $cantidadBase,
                            $detalle->modo_venta,
                            $articuloHijo->unidad_envase
                        );

                        $reposiciones[] = [
                            'idarticulo' => (int) $itemHijo->iditem,
                            'idalmacen' => $idAlmacen,
                            'cantidad' => $unidadesHijo,
                            'iddetalle_venta' => $detalle->id,

                            'observacion' =>
                                'Reposición estimada por anulación '
                                . 'de venta antigua de producto compuesto ID: '
                                . $articulo->id
                        ];
                    }

                    continue;
                }

                // Producto individual.
                $unidades = $this->calcularUnidadesPorModo(
                    $detalle->cantidad,
                    $detalle->modo_venta,
                    $articulo->unidad_envase
                );

                $reposiciones[] = [
                    'idarticulo' => (int) $detalle->idarticulo,
                    'idalmacen' => $idAlmacen,
                    'cantidad' => $unidades,
                    'iddetalle_venta' => $detalle->id,

                    'observacion' =>
                        'Reposición por anulación de venta antigua '
                        . 'sin historial original'
                ];
            }
        }

        // ==========================================
        // 6. BLOQUEAR ARTÍCULOS INVOLUCRADOS
        // ==========================================

        $idsArticulos = collect($reposiciones)
            ->pluck('idarticulo')
            ->map(function ($id) {
                return (int) $id;
            })
            ->unique()
            ->sort()
            ->values();

        foreach ($idsArticulos as $idArticulo) {

            Articulo::where('id', $idArticulo)
                ->lockForUpdate()
                ->firstOrFail();
        }

        // Comprobar que cada artículo y su almacén tienen inventario reponible
        // antes de realizar cualquier envío fiscal. No escribir aquí.
        if (!$reposiciones) {
            throw new \Exception('No se encontraron reposiciones de inventario.');
        }
        foreach ($reposiciones as $reposicion) {
            if ((int) $reposicion['cantidad'] <= 0 ||
                !Inventario::where('idarticulo', $reposicion['idarticulo'])
                    ->where('idalmacen', $reposicion['idalmacen'])->lockForUpdate()->first()) {
                throw new \Exception('No existe un inventario válido para la reposición original.');
            }
        }
        return $reposiciones;
    }

    private function reponerInventarioPorAnulacion(Venta $venta)
    {
        $reposiciones = $this->prepararReposicionesAnulacion($venta);
        $fechaMovimiento = now()->setTimezone("America/La_Paz");

        // ==========================================
        // 7. EJECUTAR REPOSICIONES
        // ==========================================

        foreach ($reposiciones as $reposicion) {

            $this->sumarStockArticulo(
                $reposicion['idalmacen'],
                $reposicion['idarticulo'],
                $reposicion['cantidad'],
                $venta->id,
                $reposicion['iddetalle_venta'],
                $reposicion['observacion'],
                $fechaMovimiento
            );
        }
    }

    private function revertirCajaPorAnulacion(Venta $venta, Caja $caja, $usuario, $tipoReposicion = null, $origen = 'venta')
    {
        // Venta a crédito: revertir montos realmente cobrados
        if ((int) $venta->idtipo_venta === 2) {
            $cuotas = CuotasCredito::where('idcredito', $venta->id)
                ->where('idcaja', $caja->id)
                ->get();

            $montoEfectivo = 0;
            $montoQR = 0;

            foreach ($cuotas as $cuota) {
                $monto = (float) ($cuota->precio_cuota ?? 0);
                if ($monto <= 0) {
                    continue;
                }

                if ((int) $cuota->idtipo_pago === 1) {
                    $montoEfectivo += $monto;
                } elseif ((int) $cuota->idtipo_pago === 7) {
                    $montoQR += $monto;
                }
            }

            $totalPagado = $montoEfectivo + $montoQR;

            if ($totalPagado > 0) {
                $caja->ventasContado -= $montoEfectivo;
                $caja->ventasQR -= $montoQR;
                $caja->saldototalventas -= $totalPagado;
                $caja->saldoCaja -= $montoEfectivo;

                TransaccionesCaja::create([
                    'idcaja' => $caja->id,
                    'idusuario' => $usuario->id,
                    'fecha' => now()->setTimezone('America/La_Paz'),
                    'transaccion' => 'Anulación de venta crédito (' . $origen . ')',
                    'importe' => $totalPagado,
                    'idventa' => $venta->id,
                ]);
            }

            return;
        }

        $total = (float) $venta->total;
        $tipoPago = (int) $venta->idtipo_pago;

        if ($total <= 0) {
            return;
        }

        if ($tipoPago === 1) {
            $caja->ventasContado -= $total;
        } elseif ($tipoPago === 7) {
            $caja->ventasQR -= $total;
        } elseif ($tipoPago === 2) {
            $caja->ventasTarjeta -= $total;
        } elseif ($tipoPago === 13) {
            // 🔥 PAGO COMPUESTO: revertir montos de QR y efectivo
            $montoQR = floatval($venta->monto_qr ?? 0);
            $montoEfectivo = floatval($venta->monto_efectivo ?? 0);

            $caja->ventasQR -= $montoQR;
            $caja->ventasContado -= $montoEfectivo;
            // El saldo físico se ajusta una sola vez según la devolución elegida.
        }

        $caja->saldototalventas -= $total;

        $reposicion = strtolower((string) $tipoReposicion);
        if ($reposicion === 'efectivo') {
            $caja->saldoCaja -= $total;
        } elseif ($reposicion === 'qr') {
            // No afecta saldo físico
        } else {
            // Comportamiento por defecto según tipo de pago original
            if ($tipoPago === 1) {
                $caja->saldoCaja -= $total;
            } elseif ($tipoPago === 13) {
                $caja->saldoCaja -= $montoEfectivo;
            }
        }

        TransaccionesCaja::create([
            'idcaja' => $caja->id,
            'idusuario' => $usuario->id,
            'fecha' => now()->setTimezone('America/La_Paz'),
            'transaccion' => 'Anulación de venta (' . $origen . ')',
            'importe' => $total,
            'idventa' => $venta->id,
        ]);
    }



    public function verificarComunicacion()
    {
        require_once "SiatController.php";

        // Usuario logueado
        $usuario = auth()->user();

        // Buscar sucursal
        $sucursal = Sucursales::find($usuario->idsucursal);

        if (!$sucursal) {

            return response()->json([
                'message' => 'Sucursal no encontrada'
            ], 404);
        }

        // Buscar empresa
        $empresa = Empresa::find($sucursal->idempresa);

        if (!$empresa) {

            return response()->json([
                'message' => 'Empresa no encontrada'
            ], 404);
        }

        // Token SIAT
        $token = $empresa->token_siat;

        if (!$token) {

            return response()->json([
                'message' => 'La empresa no tiene token SIAT configurado'
            ], 400);
        }

        // SIAT
        $siat = new SiatController();

        $res = $siat->verificarComunicacion($token);

        if ($res && $res->RespuestaComunicacion->transaccion == true) {

            return response()->json($res);

        } else {

            return response()->json([
                'message' => 'Falló la comunicación'
            ], 500);
        }
    }


    public function cuis(Request $request)
    {
        $usuario = Auth::user();
        list($sucursal, $empresa, $punto) = $this->contextoOperativo($usuario, true);
        $firma = $this->validarFirmaVenta($request, $usuario, $sucursal, $empresa, $punto, false);
        return CodigosSiatVenta::conBloqueo($empresa, $sucursal, $punto,
            function () use ($empresa, $sucursal, $punto, $firma) {
                CodigosSiatVenta::cuisBloqueado($empresa, $sucursal, $punto, $firma);
                return response()->json($_SESSION['venta_cuis_respuesta']);
            });
    }

    public function nuevoCufd(Request $request)
    {
        $usuario = Auth::user();
        list($sucursal, $empresa, $punto) = $this->contextoOperativo($usuario, true);
        $firma = $this->validarFirmaVenta($request, $usuario, $sucursal, $empresa, $punto, false);
        return CodigosSiatVenta::conBloqueo($empresa, $sucursal, $punto,
            function () use ($empresa, $sucursal, $punto, $firma) {
                return response()->json(CodigosSiatVenta::cufdBloqueado($empresa, $sucursal, $punto, $firma));
            });
    }


    public function cufd(Request $request)
    {
        return $this->nuevoCufd($request);
    }


    public function sincronizarActividades(\Illuminate\Http\Request $request)
    {
        $empresa = \App\Services\CategoriaSiatCatalogo::empresaSolicitada($request);

        return response()->json(
            \App\Services\CategoriaSiatCatalogo::actividades($empresa)
        );
    }

    public function sincronizarParametricaTiposFactura()
    {
        $user = Auth::user();

        $codigoPuntoVenta = '';

        if (!empty($user->idpuntoventa)) {

            $puntoVenta = PuntoVenta::find($user->idpuntoventa);

            if ($puntoVenta) {
                $codigoPuntoVenta = $puntoVenta->codigoPuntoVenta;
            }
        }

        $puntoVenta = $codigoPuntoVenta;

        // sucursal
        $sucursal = $user->sucursal;

        // empresa
        $empresa = $sucursal->empresas;

        // datos empresa
        $codnit = $empresa->nit;
        $token = $empresa->token_siat;

        // datos sucursal
        $codSucursal = $sucursal->codigoSucursal;

        require_once "SiatController.php";

        $siat = new SiatController();

        $res = $siat->sincronizarParametricaTiposFactura(
            $puntoVenta,
            $codSucursal,
            $codnit,
            $token
        );

        echo json_encode($res, JSON_UNESCAPED_UNICODE);
    }

    public function sincronizarParametricaMotivoAnulacion()
    {
        $user = Auth::user();

        $codigoPuntoVenta = '';

        if (!empty($user->idpuntoventa)) {

            $puntoVenta = PuntoVenta::find($user->idpuntoventa);

            if ($puntoVenta) {
                $codigoPuntoVenta = $puntoVenta->codigoPuntoVenta;
            }
        }

        $puntoVenta = $codigoPuntoVenta;

        // sucursal
        $sucursal = $user->sucursal;

        // empresa
        $empresa = $sucursal->empresas;

        // datos empresa
        $codnit = $empresa->nit;
        $token = $empresa->token_siat;

        // datos sucursal
        $codSucursal = $sucursal->codigoSucursal;

        require_once "SiatController.php";

        $siat = new SiatController();

        $res = $siat->sincronizarParametricaMotivoAnulacion(
            $puntoVenta,
            $codSucursal,
            $codnit,
            $token
        );

        echo json_encode($res, JSON_UNESCAPED_UNICODE);
    }

    public function sincronizarParametricaEventosSignificativos()
    {
        $user = Auth::user();

        $codigoPuntoVenta = '';

        if (!empty($user->idpuntoventa)) {

            $puntoVenta = PuntoVenta::find($user->idpuntoventa);

            if ($puntoVenta) {
                $codigoPuntoVenta = $puntoVenta->codigoPuntoVenta;
            }
        }

        $puntoVenta = $codigoPuntoVenta;

        // sucursal
        $sucursal = $user->sucursal;

        // empresa
        $empresa = $sucursal->empresas;

        // datos empresa
        $codnit = $empresa->nit;
        $token = $empresa->token_siat;

        // datos sucursal
        $codSucursal = $sucursal->codigoSucursal;

        require_once "SiatController.php";

        $siat = new SiatController();

        $res = $siat->sincronizarParametricaEventosSignificativos(
            $puntoVenta,
            $codSucursal,
            $codnit,
            $token
        );

        echo json_encode($res, JSON_UNESCAPED_UNICODE);
    }



    public function sincronizarParametricaUnidadMedida()
    {
        $user = Auth::user();

        $codigoPuntoVenta = '';

        if (!empty($user->idpuntoventa)) {

            $puntoVenta = PuntoVenta::find($user->idpuntoventa);

            if ($puntoVenta) {
                $codigoPuntoVenta = $puntoVenta->codigoPuntoVenta;
            }
        }

        $puntoVenta = $codigoPuntoVenta;

        // sucursal
        $sucursal = $user->sucursal;

        // empresa
        $empresa = $sucursal->empresas;

        // datos empresa
        $codnit = $empresa->nit;
        $token = $empresa->token_siat;

        // datos sucursal
        $codSucursal = $sucursal->codigoSucursal;

        require_once 'SiatController.php';

        $siat = new SiatController();

        $res = $siat->sincronizarParametricaUnidadMedida(
            $puntoVenta,
            $codSucursal,
            $codnit,
            $token
        );

        echo json_encode($res, JSON_UNESCAPED_UNICODE);
    }

    public function verificarNit($numeroDocumento)
    {
        $user = Auth::user();

        // sucursal
        $sucursal = $user->sucursal;

        // empresa
        $empresa = $sucursal->empresas;

        // datos empresa
        $codnit = $empresa->nit;
        $token = $empresa->token_siat;

        // datos sucursal
        $codSucursal = $sucursal->codigoSucursal;

        require_once "SiatController.php";

        $siat = new SiatController();

        $res = $siat->verificarNit(
            $codSucursal,
            $numeroDocumento,
            $codnit,
            $token
        );

        if (
            isset($res->RespuestaVerificarNit->transaccion)
            && $res->RespuestaVerificarNit->transaccion === true
        ) {

            $mensaje = $res->RespuestaVerificarNit
                ->mensajesList
                ->descripcion;

        } else if (
            isset($res->RespuestaVerificarNit->transaccion)
            && $res->RespuestaVerificarNit->transaccion === false
        ) {

            $mensaje = $res->RespuestaVerificarNit->transaccion;

        } else {

            $mensaje = "Error al verificar NIT";
        }

        echo json_encode($mensaje, JSON_UNESCAPED_UNICODE);
    }

    // Deshabilitar la antigua mutación por GET, que dependía del usuario activo.
    public function anulacionFactura($cuf, $motivoSeleccionado, $opcionReposicionCaja, $id, $total)
    {
        abort(405, 'Use el nuevo diálogo de anulación de factura. Recargue el sistema.');
    }

    public function datosAnulacionFactura($id)
    {
        $usuario = Auth::user();
        $identidad = AnulacionFiscalVenta::identidad($id, $usuario);
        $venta = $identidad['venta'];
        $factura = $identidad['factura'];
        $registro = AnulacionFiscalVenta::registro($id);
        AnulacionFiscalVenta::comprobarRegistro($registro, $identidad);
        $opciones = AnulacionFiscalVenta::opciones($identidad, $usuario);
        $seleccion = null;
        foreach ($opciones as $opcion) {
            if ($registro && (int) $registro->idpuntoventa_operacion === $opcion['idpuntoventa'] &&
                (int) $registro->idsucursal_operacion === $opcion['idsucursal']) {
                $seleccion = $opcion;
                break;
            }
            if (!$seleccion && $opcion['original']) $seleccion = $opcion;
        }

        return response()->json([
            'id' => (int) $venta->id,
            'numero' => $factura->numeroFactura,
            'nit' => $identidad['nit'],
            'empresa' => $identidad['empresa']->razonSocial ?: $identidad['empresa']->nombre,
            'sucursal_original' => Sucursales::where('id', $venta->idsucursal)->value('nombre'),
            'codigo_sucursal_original' => $identidad['codigo_sucursal'],
            'codigo_punto_original' => $identidad['codigo_punto'],
            'almacen' => DB::table('almacens')->where('id', $venta->idalmacen)->value('nombre_almacen'),
            'idcaja' => $venta->idcaja,
            'total' => $venta->total,
            'idtipo_pago' => (int) $venta->idtipo_pago,
            'idtipo_venta' => (int) $venta->idtipo_venta,
            'monto_efectivo' => (int) $venta->idtipo_pago === 1 ? $venta->total : ($venta->monto_efectivo ?? 0),
            'monto_qr' => (int) $venta->idtipo_pago === 7 ? $venta->total : ($venta->monto_qr ?? 0),
            'opciones' => $opciones,
            'seleccion' => $seleccion ? $seleccion['idpuntoventa'] : null,
            'estado' => $registro ? $registro->estado : null,
            'motivo' => $registro ? (int) $registro->motivo : null,
            'reposicion' => $registro ? $registro->reposicion : null,
            'motivos' => MotivoAnulacion::select('codigo', 'descripcion')->orderBy('codigo')->get(),
        ]);
    }

    private function validarClaveFacturaAnulacion(Request $request, $usuario)
    {
        if ((int) $usuario->idrol === 4) return;
        $clave = $request->input('clave');
        if (!is_string($clave) || $clave === '') abort(403, 'Ingrese la clave administrativa para autorizar la anulación.');
        // Reutilizar la validación de clave del sistema, ahora también dentro
        // de la operación real. No confiar en una validación hecha en Vue.
        $respuesta = app(\App\Http\Controllers\ClaveAdministrativaController::class)->validar($request);
        $datos = is_array($respuesta) ? $respuesta :
            (is_object($respuesta) && method_exists($respuesta, 'getData') ? $respuesta->getData(true) : null);
        if (!is_array($datos) || !in_array($datos['valido'] ?? false, [true, 1, '1'], true)) {
            abort(403, 'La clave administrativa no es válida.');
        }
    }

    public function anularFacturaMultiempresa(Request $request, $id)
    {
        if (!$request->ajax()) abort(401, 'Acceso no autorizado.');
        if ($request->header('X-Venta-Contexto')) abort(400, 'Cierre la venta nueva antes de anular.');
        $request->validate([
            'accion' => 'required|in:enviar,consultar',
            'idsucursal_fiscal' => 'required|integer|min:1',
            'idpuntoventa_fiscal' => 'required|integer|min:1',
            'motivo' => 'nullable|integer|min:1',
            'tipo_reposicion' => 'nullable|in:efectivo,qr',
            'clave' => 'nullable|string',
        ]);

        $usuario = Auth::user();
        // Validar el alcance antes de comprobar una clave o acceder a otro NIT.
        AnulacionFiscalVenta::identidad($id, $usuario);
        $this->validarClaveFacturaAnulacion($request, $usuario);

        return AnulacionFiscalVenta::conBloqueoVenta($id, function () use ($request, $id, $usuario) {
            $identidad = AnulacionFiscalVenta::identidad($id, $usuario);
            $registro = AnulacionFiscalVenta::registro($id);
            AnulacionFiscalVenta::comprobarRegistro($registro, $identidad);
            if ((int) $identidad['venta']->estado === 0) {
                if ($registro && $registro->estado === 'APLICADA') {
                    return response()->json(['success' => true, 'estado' => 'APLICADA', 'mensaje' => 'La factura ya está anulada. No se repitió la reposición.']);
                }
                abort(409, 'La venta ya figura anulada. Revise su estado fiscal antes de modificarla.');
            }
            if ((int) $identidad['factura']->estado === 0) abort(409, 'Factura local anulada con venta activa; requiere revisión.');
            list($sucursal, $punto) = AnulacionFiscalVenta::elegir($identidad, $usuario,
                $request->idsucursal_fiscal, $request->idpuntoventa_fiscal);
            $empresa = $identidad['empresa'];
            $firma = $this->firmaContextoVenta($usuario, $sucursal, $empresa, $punto);
            $claves = ['scuis', 'scufd', 'scodigoControl', 'sdireccion', 'sfechaVigenciaCufd',
                'venta_siat_contexto', 'venta_cuis_respuesta'];
            $habitual = [];
            foreach ($claves as $clave) {
                if (array_key_exists($clave, $_SESSION)) $habitual[$clave] = $_SESSION[$clave];
            }
            try {
                return CodigosSiatVenta::conBloqueo($empresa, $sucursal, $punto,
                    function () use ($request, $id, $usuario, $identidad, $empresa, $sucursal, $punto, $firma) {
                        AnulacionFiscalVenta::asegurarBloqueoVenta($id);
                        // Comprobar nuevamente que la configuración no cambió durante la espera.
                        $actual = AnulacionFiscalVenta::identidad($id, $usuario);
                        list($sucActual, $pvActual) = AnulacionFiscalVenta::elegir($actual, $usuario,
                            $request->idsucursal_fiscal, $request->idpuntoventa_fiscal);
                        if ($actual['cuf'] !== $identidad['cuf'] ||
                            !hash_equals($firma, $this->firmaContextoVenta($usuario, $sucActual, $actual['empresa'], $pvActual))) {
                            abort(409, 'Cambió la identidad fiscal. Abra nuevamente la anulación.');
                        }
                        $registro = AnulacionFiscalVenta::registro($id);
                        AnulacionFiscalVenta::comprobarRegistro($registro, $actual);
                        if ((int) $actual['venta']->estado === 0) abort(409, 'La venta ya fue anulada.');
                        if ((int) $actual['factura']->estado === 0) abort(409, 'Factura local anulada; requiere revisión.');

                        $pendiente = $registro && in_array($registro->estado, ['ENVIANDO', 'INCIERTA', 'CONFIRMADA'], true);
                        if ($request->accion === 'consultar' && !$registro) abort(409, 'No hay una solicitud anterior registrada.');
                        if ($registro && $registro->estado === 'APLICADA') abort(409, 'La anulación ya fue aplicada; revise el estado local.');

                        CodigosSiatVenta::cufdBloqueado($empresa, $sucursal, $punto, $firma);
                        // Consultar siempre antes de enviar; una consulta incierta nunca genera una solicitud.
                        list($situacion, $codigoConsulta) = AnulacionFiscalVenta::consultar($actual, $sucursal, $punto);

                        if ($pendiente) {
                            if ($situacion === 'ANULADA') {
                                AnulacionFiscalVenta::estado($id, 'CONFIRMADA', $codigoConsulta, 'SIAT confirmó la anulación.');
                                return $this->aplicarAnulacionFiscalLocal($actual, $usuario);
                            }
                            if ($registro->estado === 'CONFIRMADA') {
                                return response()->json(['success' => false, 'estado' => 'CONFIRMADA',
                                    'mensaje' => 'La anulación anterior fue confirmada, pero la consulta actual no la confirma. Revise el SIAT antes de aplicar movimientos.']);
                            }
                            // Si no se confirmó la anulación, solo permitir un nuevo envío tras
                            // una consulta explícita que confirme que sigue validada y una pausa de seguridad.
                            if ($situacion === 'VALIDADA' &&
                                Carbon::parse($registro->enviado_at, 'America/La_Paz')
                                    ->lte(Carbon::now('America/La_Paz')->subSeconds(60))) {
                                AnulacionFiscalVenta::estado($id, 'VALIDADA_SIN_ANULAR', $codigoConsulta,
                                    'SIAT informa que la factura sigue válida. No se reenvió la anulación.');
                                return response()->json(['success' => false, 'estado' => 'VALIDADA_SIN_ANULAR',
                                    'mensaje' => 'SIAT indica que la factura sigue válida. No se envió otra solicitud. Confirme de nuevo si aún desea anular.']);
                            }
                            AnulacionFiscalVenta::estado($id, 'INCIERTA', $codigoConsulta,
                                'Anulación pendiente de confirmación del SIAT.');
                            return response()->json(['success' => false, 'estado' => 'INCIERTA',
                                'mensaje' => 'No se pudo confirmar la anulación. Espere y consulte nuevamente; no se modificaron caja ni inventario.']);
                        }

                        if ($situacion === 'ANULADA') {
                            abort(409, 'Esta factura ya figura anulada en el SIAT sin una solicitud pendiente registrada. Revise la conciliación manual, no duplique la devolución.');
                        }
                        if ($situacion !== 'VALIDADA') {
                            abort(409, 'No se pudo verificar que la factura esté válida. No se envió la anulación.');
                        }
                        if ($request->accion === 'consultar') {
                            return response()->json(['success' => false, 'estado' => $registro->estado,
                                'mensaje' => 'La factura sigue válida en el SIAT. No se envió una solicitud nueva.']);
                        }
                        if (!$request->filled('motivo') || !MotivoAnulacion::where('codigo', $request->motivo)->exists() ||
                            !in_array($request->tipo_reposicion, ['efectivo', 'qr'], true)) {
                            abort(422, 'Seleccione motivo de anulación válido y forma de devolución.');
                        }

                        // Verificar primero caja e inventario, SIN escribir movimientos.
                        $this->prevalidarAnulacionFiscalLocal($actual, $request->tipo_reposicion);
                        // Guardar la intención ANTES de la llamada remota. El registro se confirma
                        // de forma independiente de los movimientos comerciales.
                        AnulacionFiscalVenta::registrarEnvio($actual, $usuario, $sucursal, $punto,
                            $request->motivo, $request->tipo_reposicion);
                        try {
                            list($estado, $codigo) = AnulacionFiscalVenta::enviar($actual, $sucursal, $punto, $request->motivo);
                        } catch (\Throwable $e) {
                            list($estado, $codigo) = ['INCIERTA', 0];
                        }

                        if ($estado === 'CONFIRMADA') {
                            AnulacionFiscalVenta::estado($id, 'CONFIRMADA', $codigo, 'SIAT confirmó la anulación.');
                            return $this->aplicarAnulacionFiscalLocal($actual, $usuario);
                        }
                        if ($estado === 'RECHAZADA') {
                            AnulacionFiscalVenta::estado($id, 'RECHAZADA', $codigo,
                                'SIAT rechazó la solicitud. No se aplicaron movimientos.');
                            return response()->json(['success' => false, 'estado' => 'RECHAZADA',
                                'mensaje' => 'SIAT rechazó la anulación (código ' . $codigo . '). No se afectaron caja ni inventario.']);
                        }
                        AnulacionFiscalVenta::estado($id, 'INCIERTA', $codigo, 'Respuesta fiscal no concluyente.');
                        return response()->json(['success' => false, 'estado' => 'INCIERTA',
                            'mensaje' => 'No se confirmó la respuesta de SIAT. Consulte la anulación antes de reintentar; no se modificaron caja ni inventario.']);
                    });
            } finally {
                // El usuario habitual y la sesión de ventas quedan intactos.
                foreach ($claves as $clave) {
                    unset($_SESSION[$clave]);
                    if (array_key_exists($clave, $habitual)) $_SESSION[$clave] = $habitual[$clave];
                }
            }
        });
    }

    private function validarCajaAnulacionFiscal(Venta $venta, $reposicion)
    {
        $caja = Caja::where('id', $venta->idcaja)->lockForUpdate()->first();
        if (!$caja || (int) $caja->idsucursal !== (int) $venta->idsucursal) {
            abort(422, 'No se pudo identificar la caja original de la sucursal de la venta.');
        }
        $almacen = DB::table('almacens')->where('id', $venta->idalmacen)->first();
        if (!$almacen || (int) $almacen->sucursal !== (int) $venta->idsucursal) {
            abort(422, 'No se pudo identificar el almacén original de la sucursal de la venta.');
        }
        if (!in_array($reposicion, ['efectivo', 'qr'], true)) abort(422, 'Forma de devolución inválida.');
        if ((int) $venta->idtipo_venta === 2) {
            // La lógica anterior solo revierte cuotas de la caja original.
            // No anular automáticamente créditos con cuotas en otras cajas.
            if (CuotasCredito::where('idcredito', $venta->id)->whereNotNull('idcaja')
                ->where('idcaja', '<>', $caja->id)->exists()) {
                abort(422, 'La venta a crédito tiene cuotas en otras cajas. Requiere revisión antes de anular.');
            }
        } elseif ((int) $venta->idtipo_pago === 13) {
            $efectivo = (float) ($venta->monto_efectivo ?? 0);
            $qr = (float) ($venta->monto_qr ?? 0);
            if ($efectivo < 0 || $qr < 0 || abs($efectivo + $qr - (float) $venta->total) > 0.011) {
                abort(422, 'Los montos originales del pago compuesto no coinciden. Revise la venta antes de anular.');
            }
        } elseif (!in_array((int) $venta->idtipo_pago, [1, 2, 7], true)) {
            abort(422, 'El medio de pago original requiere revisión antes de anular.');
        }
        return $caja;
    }

    private function prevalidarAnulacionFiscalLocal(array $identidad, $reposicion)
    {
        try {
            DB::transaction(function () use ($identidad, $reposicion) {
                $venta = Venta::where('id', $identidad['venta']->id)->lockForUpdate()->firstOrFail();
                $factura = Factura::where('id', $identidad['factura']->id)->lockForUpdate()->firstOrFail();
                if (!in_array((int) $venta->estado, [1, 2], true) || (int) $factura->estado === 0 ||
                    (int) $factura->idventa !== (int) $venta->id || (string) $factura->cuf !== $identidad['cuf']) {
                    abort(409, 'Cambió el estado de la venta o factura.');
                }
                $this->validarCajaAnulacionFiscal($venta, $reposicion);
                $this->prepararReposicionesAnulacion($venta);
            });
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::warning('Anulación: prevalidación local incompleta', ['idventa' => $identidad['venta']->id, 'tipo' => get_class($e)]);
            abort(422, 'No se pudo validar el historial de inventario original. Revise sus detalles antes de anular.');
        }
    }

    private function aplicarAnulacionFiscalLocal(array $identidad, $usuario)
    {
        $id = $identidad['venta']->id;
        try {
            DB::transaction(function () use ($identidad, $usuario, $id) {
                $venta = Venta::where('id', $id)->lockForUpdate()->firstOrFail();
                $registro = DB::table('siat_anulaciones_factura')->where('idventa', $id)->lockForUpdate()->first();
                AnulacionFiscalVenta::comprobarRegistro($registro, $identidad);
                if ($registro && $registro->estado === 'APLICADA' && (int) $venta->estado === 0) return;
                if (!$registro || $registro->estado !== 'CONFIRMADA' || !in_array((int) $venta->estado, [1, 2], true)) {
                    abort(409, 'La venta no puede conciliarse automáticamente.');
                }
                $factura = Factura::where('id', $identidad['factura']->id)->lockForUpdate()->firstOrFail();
                if ((int) $factura->idventa !== (int) $venta->id || (string) $factura->cuf !== $identidad['cuf'] ||
                    (int) $factura->estado === 0) abort(409, 'Cambió el documento local.');
                $caja = $this->validarCajaAnulacionFiscal($venta, $registro->reposicion);
                $this->reponerInventarioPorAnulacion($venta);
                $this->revertirCajaPorAnulacion($venta, $caja, $usuario, $registro->reposicion, 'factura');
                $caja->save();
                $venta->estado = '0';
                $venta->save();
                $factura->estado = 0;
                $factura->save();
                AnulacionFiscalVenta::estado($id, 'APLICADA', 905, 'Anulación fiscal aplicada a venta, inventario y caja originales.');
            });
            return response()->json(['success' => true, 'estado' => 'APLICADA', 'mensaje' => 'ANULACION CONFIRMADA']);
        } catch (\Throwable $e) {
            // El SIAT ya la anuló. La transacción local se revierte completa.
            // Mantener CONFIRMADA para consultar y completar, nunca volver a enviar.
            Log::error('Anulación fiscal confirmada pendiente de conciliación local', ['idventa' => $id, 'tipo' => get_class($e)]);
            return response()->json(['success' => false, 'estado' => 'CONFIRMADA',
                'mensaje' => 'SIAT confirmó la anulación, pero faltó conciliar la base local. No vuelva a enviar la anulación; revise caja/inventario y use Consultar anulación.']);
        }
    }

    /**
     * Operación exclusiva sobre la venta existente. El navegador solo indica su ID.
     * No acepta sucursal, NIT, punto de venta, monto o número enviados por el cliente.
     */
    private function contextoRefacturacion(Venta $venta, $usuario)
    {
        $rol = (int) $usuario->idrol;
        if (!in_array($rol, [1, 2, 4], true)) abort(403, 'No tiene permiso para refacturar.');
        if ($rol !== 4 && ((int) $usuario->idsucursal !== (int) $venta->idsucursal ||
            ($rol === 2 && (int) $venta->idusuario !== (int) $usuario->id))) {
            abort(403, 'No tiene permiso para facturar esta venta.');
        }
        if ($rol !== 4 && Carbon::parse($venta->fecha_hora, 'America/La_Paz')->toDateString() !==
            Carbon::now('America/La_Paz')->toDateString()) {
            abort(403, 'Solicite al superadministrador la revisión de ventas de fechas anteriores.');
        }
        if ($venta->tipo_comprobante !== 'FACTURA' || !in_array((int) $venta->estado, [1, 2, 4, 7], true)) {
            abort(409, 'La venta no es una factura pendiente o se encuentra anulada.');
        }
        if (!ctype_digit((string) $venta->num_comprobante) || (int) $venta->num_comprobante <= 0 ||
            strlen(ltrim((string) $venta->num_comprobante, '0')) > 10) {
            abort(422, 'La venta no tiene un número fiscal original válido.');
        }
        if (FacturaFueraLinea::where('idventa', $venta->id)->exists()) {
            abort(409, 'Existe un documento fuera de línea para esta venta. Revise su paquete de contingencia.');
        }
        $snapshot = json_decode((string) $venta->contexto_emisor, true);
        if (!is_array($snapshot) || !$venta->nit_emisor ||
            !isset($snapshot['idempresa'], $snapshot['nit'], $snapshot['codigoSucursal'],
                $snapshot['idpuntoventa'], $snapshot['codigoPuntoVenta']) ||
            (string) $snapshot['nit'] !== (string) $venta->nit_emisor) {
            abort(409, 'La venta no contiene una identidad fiscal original verificable. Revise su NIT y punto de venta históricos antes de emitir.');
        }
        if ($rol !== 4 && (int) $usuario->idpuntoventa !== (int) $snapshot['idpuntoventa']) {
            abort(403, 'Solicite al superadministrador la refacturación desde el punto de venta original.');
        }
        $sucursal = Sucursales::where('id', $venta->idsucursal)->where('condicion', 1)->first();
        $empresa = Empresa::find($snapshot['idempresa']);
        $pv = PuntoVenta::where('id', $snapshot['idpuntoventa'])->where('idsucursal', $venta->idsucursal)
            ->where('estado', 1)->first();
        if (!$sucursal || !$empresa || !$pv || !$empresa->token_siat ||
            (int) $sucursal->idempresa !== (int) $empresa->id ||
            (string) $snapshot['nit'] !== (string) $empresa->nit ||
            (string) $snapshot['codigoSucursal'] !== (string) $sucursal->codigoSucursal ||
            (string) $snapshot['codigoPuntoVenta'] !== (string) $pv->codigoPuntoVenta) {
            abort(409, 'Cambió la configuración fiscal original de la venta. No se puede facturar con otro NIT o punto de venta.');
        }
        // El usuario operativo es un clon en memoria; su asignación habitual nunca se guarda.
        $operativo = \App\Services\ContextoVentaTemporal::usuarioOperativo($usuario, $sucursal, $pv);
        $this->validarVentaEnContexto($venta, $operativo, $sucursal, $empresa, $pv);
        return [$operativo, $sucursal, $empresa, $pv];
    }

    public function enlaceFactura($id)
    {
        $usuario = Auth::user();
        $venta = Venta::findOrFail($id);
        $rol = (int) $usuario->idrol;
        if (!in_array($rol, [1, 2, 4], true) ||
            ($rol !== 4 && (int) $usuario->idsucursal !== (int) $venta->idsucursal) ||
            ($rol === 2 && (int) $venta->idusuario !== (int) $usuario->id)) {
            abort(403, 'No tiene permiso para consultar esta factura.');
        }
        $factura = Factura::where('idventa', $venta->id)->firstOrFail();
        $xml = @simplexml_load_string((string) $factura->productos, 'SimpleXMLElement', LIBXML_NONET);
        $nit = $xml ? trim((string) $xml->cabecera->nitEmisor) : '';
        if ($nit === '' || !ctype_digit($nit) || !$factura->cuf || !$factura->numeroFactura ||
            (string) $xml->cabecera->cuf !== (string) $factura->cuf ||
            (int) $xml->cabecera->numeroFactura !== (int) $factura->numeroFactura) {
            abort(409, 'No se pudo identificar el documento fiscal original.');
        }
        $host = CodigosSiatVenta::ambiente() === 1 ? 'https://siat.impuestos.gob.bo' : 'https://pilotosiat.impuestos.gob.bo';
        return response()->json(['url' => $host . '/consulta/QR?' . http_build_query([
            'nit' => $nit, 'cuf' => $factura->cuf, 'numero' => $factura->numeroFactura, 't' => 2,
        ])]);
    }

    public function datosRefacturacion($id)
    {
        $venta = Venta::findOrFail($id);
        list($operativo, $sucursal, $empresa, $pv) = $this->contextoRefacturacion($venta, Auth::user());
        if (Factura::where('idventa', $venta->id)->exists()) {
            abort(409, 'Esta venta ya tiene una factura registrada. Utilice Verificar o Imprimir.');
        }
        $intento = ReintentosFacturaSiat::ultimo($venta->id);
        $cliente = Persona::findOrFail($venta->idcliente);
        return response()->json([
            'id' => (int) $venta->id,
            'num_comprobante' => $venta->num_comprobante,
            'total' => $venta->total,
            'cliente' => $cliente->nombre,
            'documento' => $cliente->num_documento,
            'sucursal' => $sucursal->nombre,
            'empresa' => $empresa->razonSocial,
            'nit' => (string) $empresa->nit,
            'punto_venta' => $pv->nombre,
            'codigo_punto_venta' => $pv->codigoPuntoVenta,
            'estado_intento' => $intento ? $intento->estado : null,
            'requiere_confirmacion' => !$intento,
        ]);
    }

    public function refacturarVenta(Request $request, $id)
    {
        if (!$request->ajax()) abort(401, 'Acceso no autorizado.');
        // No utilizar un header de contexto de un formulario de venta nueva para esta operación.
        if ($request->header('X-Venta-Contexto')) abort(400, 'Cierre la venta nueva antes de refacturar.');
        $original = Auth::user();
        $venta = Venta::findOrFail($id);
        list($operativo, $sucursal, $empresa, $pv) = $this->contextoRefacturacion($venta, $original);
        $firma = $this->firmaContextoVenta($operativo, $sucursal, $empresa, $pv);
        $fiscales = ['scuis', 'scufd', 'scodigoControl', 'sdireccion', 'sfechaVigenciaCufd',
            'venta_siat_contexto', 'venta_cuis_respuesta'];
        $habitual = [];
        foreach ($fiscales as $clave) {
            if (array_key_exists($clave, $_SESSION)) $habitual[$clave] = $_SESSION[$clave];
        }
        Auth::setUser($operativo);
        try {
            return CodigosSiatVenta::conBloqueo($empresa, $sucursal, $pv,
                function () use ($request, $id, $original, $operativo, $sucursal, $empresa, $pv, $firma) {
                    // Revalidar tras adquirir el bloqueo (un segundo clic puede haber esperado).
                    $venta = Venta::findOrFail($id);
                    list($opActual, $sucActual, $empActual, $pvActual) = $this->contextoRefacturacion($venta, $original);
                    if (!hash_equals($firma, $this->firmaContextoVenta($opActual, $sucActual, $empActual, $pvActual))) {
                        abort(409, 'Cambió el contexto fiscal. Abra de nuevo la refacturación.');
                    }
                    $factura = Factura::where('idventa', $venta->id)->first();
                    if ($factura) {
                        if ((int) $factura->estado === 0) abort(409, 'La factura registrada se encuentra anulada.');
                        return response()->json(['mensaje' => 'VALIDADA', 'idFactura' => $factura->id, 'ya_registrada' => true]);
                    }
                    $intento = ReintentosFacturaSiat::ultimo($venta->id);
                    if (!$intento && !in_array($request->input('confirmar_ausencia_siat'), [true, 1, '1'], true)) {
                        abort(409, 'Confirme en el portal SIAT del NIT original que esta factura no fue recibida antes de reintentar.');
                    }
                    if ($intento && !in_array($intento->estado, ['RECHAZADA', 'NO_ENCONTRADA'], true)) {
                        // Resuelve un envío previo; nunca genera un CUF nuevo en la misma solicitud.
                        return $this->resolverIntentoFactura($request, $venta, $intento, $empresa, $sucursal, $pv, $firma);
                    }
                    CodigosSiatVenta::cufdBloqueado($empresa, $sucursal, $pv, $firma);
                    if ($intento && $intento->estado === 'NO_ENCONTRADA') {
                        // Volver a comprobar al momento de un posible nuevo envío.
                        if (Carbon::parse($intento->created_at)->diffInSeconds(Carbon::now()) < 60) {
                            abort(409, 'Espere un minuto desde el intento original antes de solicitar una nueva emisión.');
                        }
                        $estadoActual = ReintentosFacturaSiat::consultar($intento->cuf, $empresa, $sucursal, $pv);
                        if ($estadoActual === 'VALIDADA') {
                            $facturaId = $this->guardarIntentoValidado($request, $venta, $intento->id);
                            return response()->json(['mensaje' => 'VALIDADA', 'idFactura' => $facturaId, 'recuperada' => true]);
                        }
                        if ($estadoActual !== 'NO_ENCONTRADA') {
                            ReintentosFacturaSiat::estado($intento->id, $estadoActual, 'No se confirmó la ausencia del CUF anterior.');
                            abort(409, 'El estado del CUF anterior cambió o no es concluyente. No se envió una nueva factura.');
                        }
                    }
                    if ($intento) {
                        $previo = json_decode((string) $intento->datos, true);
                        $xmlPrevio = is_array($previo) && isset($previo['productos'])
                            ? @simplexml_load_string($previo['productos'], 'SimpleXMLElement', LIBXML_NONET) : false;
                        if (!$xmlPrevio || (float) $xmlPrevio->cabecera->montoGiftCard > 0 ||
                            trim((string) $xmlPrevio->cabecera->numeroTarjeta) !== '') {
                            abort(422, 'El envío anterior contiene datos fiscales especiales o incompletos. Requiere revisión antes de refacturar.');
                        }
                    }
                    $datos = $this->construirFacturaRecuperada($venta, $operativo, $sucursal, $empresa, $pv);
                    $request->merge([
                        'factura' => $datos,
                        'idventa' => $venta->id,
                        'id_cliente' => $venta->idcliente,
                        'correo' => (Persona::findOrFail($venta->idcliente)->email ?? null),
                    ]);
                    return $this->emitirFacturaBloqueada($request, $operativo, $sucursal, $empresa, $pv, $firma, true);
                });
        } finally {
            foreach ($fiscales as $clave) {
                unset($_SESSION[$clave]);
                if (array_key_exists($clave, $habitual)) $_SESSION[$clave] = $habitual[$clave];
            }
            Auth::setUser($original);
        }
    }

    private function construirFacturaRecuperada(Venta $venta, $operativo, $sucursal, $empresa, $pv)
    {
        $cliente = Persona::findOrFail($venta->idcliente);
        $detalles = DetalleVenta::where('idventa', $venta->id)->orderBy('id')->get();
        $pares = \App\Services\CategoriaSiatCatalogo::homologacionesFactura($detalles->pluck('idarticulo')->all());
        $articulos = Articulo::whereIn('id', $detalles->pluck('idarticulo')->all())->get()->keyBy('id');
        $filas = [];
        $actividades = [];
        $subtotalCentavos = 0;
        foreach ($detalles as $detalle) {
            $articulo = $articulos->get($detalle->idarticulo);
            $par = $pares->get($detalle->idarticulo);
            $medida = $articulo ? Medida::where('id', $articulo->idmedida)->value('codigoClasificador') : null;
            if (!$articulo || !$par || !is_numeric($medida) || (int) $medida <= 0 ||
                trim((string) $articulo->codigo) === '') abort(422, 'Revise la configuración de los productos originales.');
            // La venta guarda cantidad comercial, precio unitario y descuento en Bs por unidad.
            // No agrupar ítems con distinto precio o descuento y no asumir que el descuento es porcentaje.
            $modo = strtolower(trim((string) ($detalle->modo_venta ?: 'unidad')));
            $factor = $modo === 'caja' ? (int) $articulo->unidad_envase : ($modo === 'docena' ? 12 : 1);
            $cantidad = (float) $detalle->cantidad * $factor;
            $precio = (float) $detalle->precio;
            $descuento = (float) $detalle->descuento;
            if ($factor <= 0 || $cantidad <= 0 || $precio < 0 || $descuento < 0 || $descuento > $precio ||
                !in_array($modo, ['unidad', 'caja', 'docena', 'vip'], true)) {
                abort(422, 'El detalle original no puede convertirse de forma segura en un detalle fiscal.');
            }
            $precioFiscal = round($precio, 2);
            if (abs($precioFiscal - $precio) > 0.000001) {
                abort(422, 'El precio original requiere más precisión. Revise la venta antes de emitir.');
            }
            $montoDescuento = (int) round($descuento * $cantidad * 100);
            $base = (int) round($precioFiscal * $cantidad * 100);
            $subtotal = $base - $montoDescuento;
            $subtotalCentavos += $subtotal;
            $actividades[] = $par->actividadEconomica;
            $filas[] = ['detalle' => [
                'actividadEconomica' => $par->actividadEconomica,
                'codigoProductoSin' => $par->codigoProductoSin,
                'codigoProducto' => (string) $articulo->codigo,
                'descripcion' => (string) $articulo->nombre,
                'cantidad' => $cantidad,
                'unidadMedida' => $medida,
                'precioUnitario' => number_format($precioFiscal, 2, '.', ''),
                'montoDescuento' => number_format($montoDescuento / 100, 2, '.', ''),
                'subTotal' => number_format($subtotal / 100, 2, '.', ''),
                'numeroSerie' => null,
                'numeroImei' => null,
            ]];
        }
        $totalCentavos = (int) round((float) $venta->total * 100);
        $adicional = $subtotalCentavos - $totalCentavos;
        if (!$filas || $totalCentavos <= 0 || $adicional < 0) {
            abort(422, 'Los importes de la venta original no cuadran. No se enviará un importe diferente.');
        }
        // Reconciliar también el descuento guardado por Venta.vue (Bs/unidad × cantidad comercial).
        // En cajas/docenas el original no multiplica ese campo por el envase, pero sí calcula el total así.
        $descuentoComercial = 0;
        foreach ($detalles as $detalle) {
            $descuentoComercial += (float) $detalle->descuento * (float) $detalle->cantidad;
        }
        $adicionalGuardado = (int) round(((float) $venta->descuento_total - $descuentoComercial) * 100);
        if (abs($adicionalGuardado - $adicional) > 2) {
            abort(422, 'El detalle, descuento o presentación original no coincide con el total registrado. Revise los datos antes de facturar.');
        }

        $tipoDocumento = (int) $cliente->tipo_documento;
        $documento = trim((string) $cliente->num_documento);
        $nombre = trim((string) $cliente->nombre);
        if (!in_array($tipoDocumento, [1, 2, 3, 4, 5], true) || $documento === '' || $nombre === '') {
            abort(422, 'El cliente original no tiene datos de facturación completos.');
        }
        $codigoExcepcion = 0;
        if ($tipoDocumento === 5) {
            if (in_array($documento, ['99001', '99002', '99003'], true)) {
                $codigoExcepcion = 1;
            } else {
                $res = (new SiatController())->verificarNit($sucursal->codigoSucursal, $documento, $empresa->nit, $empresa->token_siat);
                if (empty($res->RespuestaVerificarNit->transaccion)) {
                    abort(422, 'No se pudo confirmar el NIT del cliente original. Revise sus datos con SIAT.');
                }
            }
        }
        $codigoPago = ReintentosFacturaSiat::metodoPago($venta, $empresa, $sucursal, $pv);
        $leyenda = ReintentosFacturaSiat::leyenda($actividades, $empresa, $sucursal, $pv);
        $total = number_format($totalCentavos / 100, 2, '.', '');
        $cabecera = [
            'nitEmisor' => (string) $empresa->nit,
            'razonSocialEmisor' => $empresa->razonSocial,
            'municipio' => $sucursal->departamento,
            'telefono' => $empresa->telefono,
            'numeroFactura' => str_pad((string) (int) $venta->num_comprobante, 5, '0', STR_PAD_LEFT),
            'cuf' => '',
            'cufd' => '',
            'codigoSucursal' => $sucursal->codigoSucursal,
            'direccion' => $sucursal->direccion,
            'codigoPuntoVenta' => $pv->codigoPuntoVenta,
            'fechaEmision' => '',
            'nombreRazonSocial' => $nombre,
            'codigoTipoDocumentoIdentidad' => $tipoDocumento,
            'numeroDocumento' => $documento,
            'complemento' => $tipoDocumento === 1 ? ($cliente->complemento_id ?: null) : null,
            'codigoCliente' => $documento,
            'codigoMetodoPago' => $codigoPago,
            'numeroTarjeta' => null,
            'montoTotal' => $total,
            'montoTotalSujetoIva' => $total,
            'codigoMoneda' => 1,
            'tipoCambio' => 1,
            'montoTotalMoneda' => $total,
            'montoGiftCard' => null,
            'descuentoAdicional' => number_format($adicional / 100, 2, '.', ''),
            'codigoExcepcion' => $codigoExcepcion,
            'cafc' => null,
            'leyenda' => $leyenda,
            'usuario' => $operativo->usuario,
            'codigoDocumentoSector' => 1,
        ];
        return ['factura' => array_merge([['cabecera' => $cabecera]], $filas)];
    }

    private function resolverIntentoFactura(Request $request, Venta $venta, $intento, $empresa, $sucursal, $pv, $firma)
    {
        if ((string) $intento->nit !== (string) $empresa->nit ||
            (string) $intento->codigo_sucursal !== (string) $sucursal->codigoSucursal ||
            (string) $intento->codigo_punto_venta !== (string) $pv->codigoPuntoVenta) {
            abort(409, 'El intento anterior tiene otra identidad fiscal. Revise su estado con la empresa original.');
        }
        if ($intento->estado === 'ANULADA') abort(409, 'SIAT informó que el documento anterior está anulado. Requiere revisión.');
        CodigosSiatVenta::cufdBloqueado($empresa, $sucursal, $pv, $firma);
        $estado = ReintentosFacturaSiat::consultar($intento->cuf, $empresa, $sucursal, $pv);
        if ($estado === 'VALIDADA') {
            $id = $this->guardarIntentoValidado($request, $venta, $intento->id);
            return response()->json(['mensaje' => 'VALIDADA', 'idFactura' => $id, 'recuperada' => true]);
        }
        if ($estado === 'NO_ENCONTRADA') {
            // Una consulta negativa no genera otra factura automáticamente.
            ReintentosFacturaSiat::estado($intento->id, 'NO_ENCONTRADA', 'SIAT: CUF no encontrado');
            return response()->json([
                'mensaje' => 'SIAT no encontró el CUF anterior. Confirme nuevamente para generar una nueva solicitud de la misma venta.',
                'estado' => 'NO_ENCONTRADA',
            ]);
        }
        ReintentosFacturaSiat::estado($intento->id, $estado, 'Estado del CUF anterior: ' . $estado);
        return response()->json([
            'mensaje' => 'El estado de la factura anterior no permite un nuevo envío. No se creó otra factura.',
            'estado' => $estado,
        ], 409);
    }

    private function guardarIntentoValidado(Request $request, Venta $venta, $intentoId)
    {
        return DB::transaction(function () use ($request, $venta, $intentoId) {
            $actual = Venta::where('id', $venta->id)->lockForUpdate()->firstOrFail();
            if ((int) $actual->estado === 0) abort(409, 'La venta se anuló durante el envío. Revise el CUF conservado.');
            $intento = DB::table('siat_intentos_factura')->where('id', $intentoId)
                ->where('idventa', $actual->id)->first();
            $p = $intento ? json_decode($intento->datos, true) : null;
            if (!is_array($p) || !isset($p['productos'], $p['numeroFactura'], $p['cufd'], $p['codigoControl'],
                $p['fechaEmision'], $p['montoTotal'], $p['montoTotalSujetoIva'], $p['codigoMetodoPago'])) {
                abort(500, 'El CUF fue validado pero faltan datos locales. Revise el intento; no vuelva a emitir.');
            }
            if ((int) ($p['idcliente'] ?? 0) !== (int) $actual->idcliente ||
                (int) $p['numeroFactura'] !== (int) $actual->num_comprobante ||
                (string) $intento->nit !== (string) $actual->nit_emisor) {
                abort(409, 'La venta cambió después del envío. El CUF está conservado para revisión; no vuelva a emitir.');
            }
            $existente = Factura::where('idventa', $actual->id)->first();
            if ($existente) {
                if ((string) $existente->cuf !== (string) $intento->cuf) abort(409, 'Hay otra factura registrada para esta venta. Revise ambos CUF.');
                ReintentosFacturaSiat::estado($intentoId, 'VALIDADA');
                return $existente->id;
            }
            $respuesta = $this->insertarFactura($request, $actual->idcliente, $actual->id, $p['numeroFactura'],
                $intento->cuf, $p['cufd'], $p['codigoControl'], $p['correo'] ?? null, $p['fechaEmision'],
                $p['codigoMetodoPago'], $p['montoTotal'], $p['montoTotalSujetoIva'], $p['descuentoAdicional'] ?? 0, $p['productos']);
            if (!$respuesta->getData()->success) abort(500, 'SIAT validó la factura pero no se pudo registrar localmente. No reenvíe la factura.');
            // Recuperar solo el estado comercial pendiente de facturación, nunca cobrar de nuevo.
            if (in_array((int) $actual->estado, [4, 7], true)) {
                if ((int) $actual->idtipo_venta === 2) {
                    $saldo = CuotasCredito::where('idcredito', $actual->id)->orderBy('numero_cuota', 'desc')->value('saldo_restante');
                    $actual->estado = (float) ($saldo === null ? $actual->total : $saldo) <= 0 ? 1 : 2;
                } else {
                    $actual->estado = 1;
                }
                $actual->save();
            }
            ReintentosFacturaSiat::estado($intentoId, 'VALIDADA');
            return $respuesta->getData()->id;
        });
    }

    private function marcarFacturaPendiente(Venta $venta)
    {
        // No modificar una venta anulada ni una venta con una factura ya registrada.
        if (!Factura::where('idventa', $venta->id)->exists()) {
            Venta::where('id', $venta->id)->whereIn('estado', [1, 2, 4, 7])
                ->update(['estado' => (int) $venta->idtipo_venta === 2 ? 7 : 4]);
        }
    }

    public function emitirFactura(Request $request)
    {
        $user = Auth::user();
        list($sucursal, $empresa, $pv) = $this->contextoOperativo($user, true);
        $firma = $this->validarFirmaVenta($request, $user, $sucursal, $empresa, $pv);
        return CodigosSiatVenta::conBloqueo($empresa, $sucursal, $pv,
            function () use ($request, $user, $sucursal, $empresa, $pv, $firma) {
                return $this->emitirFacturaBloqueada($request, $user, $sucursal, $empresa, $pv, $firma);
            });
    }

    private function emitirFacturaBloqueada(Request $request, $user, $sucursal, $empresa, $pv, $firma, $refacturacion = false)
    {
        $puntoVenta = $pv->codigoPuntoVenta;
        $codnit = $empresa->nit;
        $token = $empresa->token_siat;
        $codSucursal = $sucursal->codigoSucursal;

        $datos = $request->input('factura');
        $id_cliente = $request->input('id_cliente');
        $idventa = $request->input('idventa');
        $correo = $request->input('correo');

        $venta = Venta::findOrFail($idventa);
        if ($request->header('X-Venta-Contexto') &&
            (int) ($_SESSION['venta_registrada_id'] ?? 0) !== (int) $venta->id) {
            abort(409, 'La factura no corresponde a la venta de este formulario.');
        }
        $this->validarVentaEnContexto($venta, $user, $sucursal, $empresa, $pv);
        if ($venta->tipo_comprobante !== 'FACTURA' || (int) $venta->estado === 0 ||
            Factura::where('idventa', $venta->id)->exists()) {
            abort(409, 'La venta no está disponible para emitir una nueva factura.');
        }
        if (FacturaFueraLinea::where('idventa', $venta->id)->exists()) {
            abort(409, 'Existe una factura fuera de línea para esta venta. Revise la contingencia.');
        }
        $intentoAnterior = ReintentosFacturaSiat::ultimo($venta->id);
        if ($intentoAnterior && (!$refacturacion ||
            !in_array($intentoAnterior->estado, ['RECHAZADA', 'NO_ENCONTRADA'], true))) {
            abort(409, 'Ya existe un intento fiscal de esta venta. Use Facturar nuevamente para revisar su estado.');
        }
        $valores = $datos['factura'][0]['cabecera'] ?? null;
        if (!is_array($valores) ||
            (string) ($valores['nitEmisor'] ?? '') !== (string) $codnit ||
            (string) ($valores['codigoSucursal'] ?? '') !== (string) $codSucursal ||
            (string) ($valores['codigoPuntoVenta'] ?? '') !== (string) $puntoVenta ||
            (int) ($valores['numeroFactura'] ?? 0) !== (int) $venta->num_comprobante ||
            (int) $id_cliente !== (int) $venta->idcliente) {
            abort(409, 'La cabecera fiscal no coincide con la venta o el contexto activo.');
        }

        // Volver a resolver los códigos usando artículos reales de la venta (etapa 3).
        $articulos = Articulo::whereIn('id', DetalleVenta::where('idventa', $venta->id)
            ->pluck('idarticulo')->all())->get(['id', 'codigo']);
        $homologaciones = \App\Services\CategoriaSiatCatalogo::homologacionesFactura(
            $articulos->pluck('id')->all()
        );
        $idsXml = [];
        foreach ($datos['factura'] as &$fila) {
            if (!isset($fila['detalle'])) continue;
            $codigo = (string) ($fila['detalle']['codigoProducto'] ?? '');
            $coincidencias = $articulos->filter(function ($articulo) use ($codigo) {
                return (string) $articulo->codigo === $codigo;
            });
            if ($coincidencias->count() !== 1) {
                abort(422, 'No se pudo identificar de forma única un artículo del XML de la venta.');
            }
            $idArticulo = $coincidencias->first()->id;
            $idsXml[] = (int) $idArticulo;
            $par = $homologaciones->get($idArticulo);
            $fila['detalle']['actividadEconomica'] = $par->actividadEconomica;
            $fila['detalle']['codigoProductoSin'] = $par->codigoProductoSin;
        }
        unset($fila);
        if (array_diff($articulos->pluck('id')->all(), $idsXml)) {
            abort(422, 'Faltan artículos registrados en el detalle de la factura.');
        }
        // Resolver CUIS, CUFD y control vigentes de la identidad fiscal bajo el mismo bloqueo.
        // No usar el CUFD ni la hora enviados por el navegador para emitir en línea.
        $codigos = CodigosSiatVenta::cufdBloqueado($empresa, $sucursal, $pv, $firma);
        $cufd = $codigos['codigo'];
        $codigoControl = $codigos['codigoControl'];
        $fechaEmision = Carbon::now('America/La_Paz')->format('Y-m-d\TH:i:s.v');
        $datos['factura'][0]['cabecera']['razonSocialEmisor'] = $empresa->razonSocial;
        $datos['factura'][0]['cabecera']['direccion'] = $codigos['direccion'];
        $datos['factura'][0]['cabecera']['cufd'] = $cufd;
        $datos['factura'][0]['cabecera']['fechaEmision'] = $fechaEmision;
        $nitEmisor = str_pad($codnit, 13, "0", STR_PAD_LEFT);

        $fecha_formato = str_replace("T", "", $fechaEmision);
        $fecha_formato = str_replace("-", "", $fecha_formato);
        $fecha_formato = str_replace(":", "", $fecha_formato);
        $fecha_formato = str_replace(".", "", $fecha_formato);
        $codigoSucursalCuf = str_pad($codSucursal, 4, "0", STR_PAD_LEFT);
        $modalidad = 2;
        $tipoEmision = 1;
        $tipoFactura = 1;
        $tipoDocSector = str_pad(1, 2, "0", STR_PAD_LEFT);
        $numeroFactura = str_pad($valores['numeroFactura'], 10, "0", STR_PAD_LEFT);
        $puntoVentaCuf = str_pad($puntoVenta, 4, "0", STR_PAD_LEFT);
        $cadena = $nitEmisor . $fecha_formato . $codigoSucursalCuf . $modalidad . $tipoEmision . $tipoFactura . $tipoDocSector . $numeroFactura . $puntoVentaCuf;
        $numDig = 1;
        $limMult = 9;
        $x10 = false;
        $mod11 = CustomHelpers::calculaDigitoMod11($cadena, $numDig, $limMult, $x10);
        $cadena2 = $cadena . $mod11;

        $pString = $cadena2;
        $bas16 = CustomHelpers::base16($pString);

        $cuf = strtoupper($bas16) . $codigoControl;

        $datos['factura'][0]['cabecera']['cuf'] = $cuf;

        $temporal = $datos['factura'];
        //dd($temporal);
        $xml_temporal = new SimpleXMLElement("<?xml version=\"1.0\" encoding=\"UTF-8\" standalone=\"yes\"?><facturaComputarizadaCompraVenta xsi:noNamespaceSchemaLocation=\"facturaComputarizadaCompraVenta.xsd\" xmlns:xsi=\"http://www.w3.org/2001/XMLSchema-instance\"></facturaComputarizadaCompraVenta>");

        $this->formato_xml($temporal, $xml_temporal);
        $productos = $xml_temporal->asXML();
        $archivo = gzencode($productos, 9);
        $hashArchivo = hash('sha256', $productos);

        $numeroFactura = $valores['numeroFactura'];
        $codigoMetodoPago = $valores['codigoMetodoPago'];
        $montoTotal = $valores['montoTotal'];
        $montoTotalSujetoIva = $valores['montoTotalSujetoIva'];
        $descuentoAdicional = $valores['descuentoAdicional'];

        // Conservar el CUF y el XML exactos ANTES del envío. Si se pierde la respuesta,
        // la refacturación consultará este CUF y podrá recuperar la factura sin duplicarla.
        $intentoId = ReintentosFacturaSiat::registrar($venta, $user, $empresa, $sucursal, $pv, $cuf, [
            'idcliente' => $id_cliente,
            'numeroFactura' => $numeroFactura,
            'cufd' => $cufd,
            'codigoControl' => $codigoControl,
            'correo' => $correo,
            'fechaEmision' => $fechaEmision,
            'codigoMetodoPago' => $codigoMetodoPago,
            'montoTotal' => $montoTotal,
            'montoTotalSujetoIva' => $montoTotalSujetoIva,
            'descuentoAdicional' => $descuentoAdicional,
            'productos' => $productos,
        ]);

        $siat = new SiatController();
        try {
            $resFactura = $siat->recepcionFactura($archivo, $fechaEmision, $hashArchivo,
                $puntoVenta, $codSucursal, $codnit, $token);
        } catch (\Throwable $e) {
            ReintentosFacturaSiat::estado($intentoId, 'INCIERTA', 'No se recibió respuesta concluyente.');
            $this->marcarFacturaPendiente($venta);
            return response()->json(['mensaje' => 'No se confirmó el envío. Use Facturar nuevamente para consultar el CUF anterior.',
                'idFactura' => null, 'estado' => 'INCIERTA'], 502);
        }

        $r = $resFactura->RespuestaServicioFacturacion ?? null;
        $idFactura = null;
        $esDuplicado = false;
        $mensaje = 'SIAT no devolvió una respuesta concluyente. Consulte el CUF anterior desde Facturar nuevamente.';
        if (!$r || !isset($r->codigoDescripcion)) {
            ReintentosFacturaSiat::estado($intentoId, 'INCIERTA', $mensaje);
            $this->marcarFacturaPendiente($venta);
            return response()->json(['mensaje' => $mensaje, 'idFactura' => null, 'estado' => 'INCIERTA'], 502);
        }

        if ($r->codigoDescripcion === "VALIDADA" && !empty($r->transaccion)) {
            // Si falla el almacenamiento local el intento queda ENVIANDO y puede recuperarse consultando.
            $mensaje = "VALIDADA";
            $idFactura = $this->guardarIntentoValidado($request, $venta, $intentoId);
        } else if ($resFactura->RespuestaServicioFacturacion->codigoDescripcion === "RECHAZADA") {
            $lista = $resFactura->RespuestaServicioFacturacion->mensajesList ?? [];
            if (!is_array($lista) || isset($lista['descripcion'])) {
                $lista = [$lista];
            }
            $mensajes = [];
            $codigosError = [];
            foreach ($lista as $item) {
                $item = (array) $item;
                $codigo = (string) ($item['codigo'] ?? '');
                $descripcion = (string) ($item['descripcion'] ?? '');
                if ($codigo !== '') $codigosError[] = $codigo;
                if ($descripcion !== '') {
                    $mensajes[] = ($codigo !== '' ? '[' . $codigo . '] ' : '') . $descripcion;
                }
            }
            $mensaje = $mensajes ? implode(' | ', $mensajes) : 'FACTURA RECHAZADA POR SIAT';
            Log::warning('SIAT: factura rechazada', [
                'idventa' => $idventa,
                'nit' => (string) $codnit,
                'codigoSucursal' => $codSucursal,
                'codigoPuntoVenta' => $puntoVenta,
                'huellaCufd' => substr(hash('sha256', $cufd), 0, 12),
                'fechaEmision' => $fechaEmision,
                'codigos' => $codigosError,
            ]);
            // Un mensaje de factura/CUF duplicado debe verificarse en SIAT antes de otro envío.
            $esDuplicado = !$mensajes || preg_match('/DUPLIC|YA EXISTE|YA SE ENCUENTRA|YA HA SIDO|YA FUE|REGISTRAD[OA] PREVIAMENTE|REPETID/i', $mensaje);
            ReintentosFacturaSiat::estado($intentoId, $esDuplicado ? 'INCIERTA' : 'RECHAZADA', $mensaje);
            $this->marcarFacturaPendiente($venta);
            if (array_intersect(['1002', '1003'], $codigosError)) {
                // Invalidar para la próxima operación, nunca reenviar automáticamente.
                CodigosSiatVenta::invalidarCufdBloqueado($empresa, $sucursal, $pv, $cufd);
            }
        } else {
            ReintentosFacturaSiat::estado($intentoId, 'INCIERTA', $mensaje);
            $this->marcarFacturaPendiente($venta);
            return response()->json(['mensaje' => $mensaje, 'idFactura' => null, 'estado' => 'INCIERTA'], 502);
        }

        return response()->json(['mensaje' => $mensaje, 'idFactura' => $idFactura,
            'estado' => $idFactura ? 'VALIDADA' : ($esDuplicado ? 'INCIERTA' : 'RECHAZADA')]);

    }

    public function insertarFactura(Request $request, $id_cliente, $idventa, $numeroFactura, $cuf, $cufd, $codigoControl, $correo, $fechaEmision, $codigoMetodoPago, $montoTotal, $montoTotalSujetoIva, $descuentoAdicional, $productos)
    {
        if (!$request->ajax()) {
            return response()->json(['error' => 'Acceso no autorizado'], 401);
        }

        $factura = new Factura();
        $factura->idventa = $idventa;
        $factura->idcliente = $id_cliente;
        $factura->numeroFactura = $numeroFactura;
        $factura->cuf = $cuf;
        $factura->cufd = $cufd;
        $factura->codigoControl = $codigoControl;
        $factura->correo = $correo;
        $factura->fechaEmision = $fechaEmision;
        $factura->codigoMetodoPago = $codigoMetodoPago;
        $factura->montoTotal = $montoTotal;
        $factura->montoTotalSujetoIva = $montoTotalSujetoIva;
        $factura->descuentoAdicional = $descuentoAdicional;
        $factura->productos = $productos;
        $factura->estado = 1;

        $success = $factura->save();

        if ($success) {
            return response()->json(['success' => true, 'id' => $factura->id]);
        } else {
            return response()->json(['success' => false, 'error' => 'No se pudo guardar la factura']);
        }
    }

    public function enviarPaquete(Request $request)
    {
        $user = Auth::user();
        $codigoPuntoVenta = '';
        if (!empty($user->idpuntoventa)) {
            $puntoVenta = PuntoVenta::find($user->idpuntoventa);
            if ($puntoVenta) {
                $codigoPuntoVenta = $puntoVenta->codigoPuntoVenta;
            }
        }
        //$puntoVenta = $user->idpuntoventa;
        $puntoVenta = $codigoPuntoVenta;
        $sucursal = $user->sucursal;
        $codSucursal = $sucursal->codigoSucursal;
        $empresa = $sucursal->empresas;
        $codnit = $empresa->nit;
        $token = $empresa->token_siat;
        // Ruta al directorio que deseas comprimir en el archivo TAR
        $carpetaFuente = public_path("docs/temporal");
        // Nombre del archivo TAR resultante
        $nombreArchivoTAR = 'docs/temporal.tar';

        try {
            // Obtener la lista de archivos en el directorio
            $archivosEnDirectorio = scandir($carpetaFuente);

            $archivos = array_diff($archivosEnDirectorio, array('.', '..'));

            // Obtener el número de archivos en la carpeta
            $numeroFacturas = count($archivos);

            // Verificar si la cantidad de archivos excede 500
            if ($numeroFacturas > 500) {
                // Si supera el límite, muestra un mensaje de error
                echo 'La cantidad de archivos excede el límite de 500.';
                return;
            }

            // Crear un objeto PharData para el archivo TAR
            $tar = new PharData($nombreArchivoTAR);

            // Agregar el contenido del directorio al archivo TAR
            $tar->buildFromDirectory($carpetaFuente);

            // Comprimir el archivo TAR utilizando Gzip
            $gzdata = gzencode(file_get_contents(public_path($nombreArchivoTAR)), 9);
            $fp = fopen(public_path("docs/temporal.tar.zip"), "w");
            fwrite($fp, $gzdata);
            fclose($fp);
            $archivo = $gzdata;
            $hashArchivo = hash("sha256", file_get_contents(public_path("docs/temporal.tar.zip")));
            $nombreArchivoZIP = public_path("docs/temporal.tar.zip");

            require_once "SiatController.php";
            $siat = new SiatController();
            $res = $siat->recepcionPaqueteFactura($archivo, $request->fechaEmision, $hashArchivo, $numeroFacturas, $puntoVenta, $codSucursal, $token);
            // Verificar el valor de transacción y asignar el mensaje correspondiente
            if ($res->RespuestaServicioFacturacion->codigoDescripcion === "PENDIENTE") {
                $mensaje = $res->RespuestaServicioFacturacion->codigoDescripcion;
                $_SESSION['scodigorecepcion'] = $res->RespuestaServicioFacturacion->codigoRecepcion;

                // Eliminar el archivo TAR si existe
                if (file_exists($nombreArchivoTAR)) {
                    unlink($nombreArchivoTAR);
                }
                // Eliminar el archivo ZIP si existe
                if (file_exists($nombreArchivoZIP)) {
                    unlink($nombreArchivoZIP);
                }
                // Eliminar la carpeta temporal si existe y está vacía
                if (is_dir($carpetaFuente)) {
                    $this->eliminarDirectorio($carpetaFuente);
                }
            } else if ($res->RespuestaServicioFacturacion->codigoDescripcion === "RECHAZADA") {
                $mensajes = $res->RespuestaServicioFacturacion->mensajesList;

                if (is_array($mensajes)) {
                    $descripciones = array_map(function ($mensaje) {
                        return $mensaje->descripcion;
                    }, $mensajes);
                    $mensaje = $descripciones;
                }
            }
            echo json_encode($mensaje, JSON_UNESCAPED_UNICODE);
            //var_dump($res);

        } catch (Exception $e) {
            echo "Error al crear el archivo TAR comprimido o al enviarlo al servicio: " . $e->getMessage();
        }
    }



    public function eliminarDirectorio($directorio)
    {
        if (!is_dir($directorio)) {
            return;
        }

        $archivos = glob($directorio . '/*');
        foreach ($archivos as $archivo) {
            is_dir($archivo) ? $this->eliminarDirectorio($archivo) : unlink($archivo);
        }

        rmdir($directorio);
    }





    public function formato_xml($temporal, $xml_temporal)
    {
        $ns_xsi = "http://www.w3.org/2001/XMLSchema-instance";

        foreach ($temporal as $key => $value) {

            if (is_array($value)) {

                if (!is_numeric($key)) {
                    $subnodo = $xml_temporal->addChild("$key");
                    $this->formato_xml($value, $subnodo);
                } else {
                    $this->formato_xml($value, $xml_temporal);
                }

            } else {

                if ($value == null && $value <> '0') {

                    $hijo = $xml_temporal->addChild("$key");
                    $hijo->addAttribute('xsi:nil', 'true', $ns_xsi);

                } else {

                    $xml_temporal->addChild(
                        "$key",
                        htmlspecialchars((string) $value, ENT_XML1, 'UTF-8')
                    );
                }
            }
        }
    }


    public function registroEventoSignificativo(Request $request)
    {
        $user = Auth::user();

        $codigoPuntoVenta = '';

        if (!empty($user->idpuntoventa)) {

            $puntoVenta = PuntoVenta::find($user->idpuntoventa);

            if ($puntoVenta) {
                $codigoPuntoVenta = $puntoVenta->codigoPuntoVenta;
            }
        }

        $puntoVenta = $codigoPuntoVenta;

        // sucursal
        $sucursal = $user->sucursal;

        // empresa
        $empresa = $sucursal->empresas;

        // datos empresa
        $codnit = $empresa->nit;
        $token = $empresa->token_siat;

        // datos sucursal
        $codSucursal = $sucursal->codigoSucursal;

        $descripcion = $request->descripcion;
        $cufdEvento = $request->cufdEvento;
        $codigoMotivoEvento = $request->codigoMotivoEvento;
        $inicioEvento = $request->inicioEvento;
        $finEvento = $request->finEvento;

        require_once "SiatController.php";

        $siat = new SiatController();

        $res = $siat->registroEventoSignificativo(
            $descripcion,
            $cufdEvento,
            $codigoMotivoEvento,
            $inicioEvento,
            $finEvento,
            $puntoVenta,
            $codSucursal,
            $codnit,
            $token
        );

        if ($res->RespuestaListaEventos->transaccion === true) {

            $mensaje =
                $res->RespuestaListaEventos
                    ->codigoRecepcionEventoSignificativo;

            $_SESSION['scodigoevento'] =
                $res->RespuestaListaEventos
                    ->codigoRecepcionEventoSignificativo;

        } else {

            $mensaje =
                $res->RespuestaListaEventos
                    ->mensajesList
                    ->descripcion;
        }

        echo json_encode($mensaje, JSON_UNESCAPED_UNICODE);
    }

    public function registroPuntoVenta(Request $request)
    {
        $user = Auth::user();
        $codigoPuntoVenta = '';
        if (!empty($user->idpuntoventa)) {
            $puntoVenta = PuntoVenta::find($user->idpuntoventa);
            if ($puntoVenta) {
                $codigoPuntoVenta = $puntoVenta->codigoPuntoVenta;
            }
        }

        $puntoVenta = $codigoPuntoVenta;
        $sucursal = $user->sucursal;
        $codSucursal = $sucursal->codigoSucursal;

        $nombre = $request->nombre;
        $descripcion = $request->descripcion;
        $nit = $request->nit;
        $idtipopuntoventa = $request->idtipopuntoventa;
        $idsucursal = $request->idsucursal;

        require_once 'SiatController.php';
        $siat = new SiatController();
        $res = $siat->registroPuntoVenta($nombre, $descripcion, $nit, $idtipopuntoventa, $idsucursal, $puntoVenta, $codSucursal);
        // Verificar el valor de transacción y asignar el mensaje correspondiente
        if ($res->RespuestaRegistroPuntoVenta->transaccion === true) {
            $mensaje = $res->RespuestaRegistroPuntoVenta->codigoPuntoVenta;
        } else {
            $mensaje = $res->RespuestaRegistroPuntoVenta->mensajesList->descripcion;
        }

        // Imprimir o retornar el mensaje, o realizar otras acciones según tu necesidad
        echo json_encode($mensaje, JSON_UNESCAPED_UNICODE);
        // var_dump($res);
    }

    public function cierrePuntoVenta(Request $request)
    {
        $user = Auth::user();
        $sucursal = $user->sucursal;
        $codSucursal = $sucursal->codigoSucursal;
        $codigoPuntoVenta = $request->codigoPuntoVenta;
        $codigoSucursal = $request->codigoSucursal;
        $nit = $request->nit;

        require_once 'SiatController.php';
        $siat = new SiatController();
        $res = $siat->cierrePuntoVenta($codigoPuntoVenta, $nit, $codSucursal);
        // Verificar el valor de transacción y asignar el mensaje correspondiente
        if ($res->RespuestaCierrePuntoVenta->transaccion === true) {
            $mensaje = $res->RespuestaCierrePuntoVenta->codigoPuntoVenta;
        } else {
            $mensaje = $res->RespuestaCierrePuntoVenta->mensajesList->descripcion;
        }

        echo json_encode($mensaje, JSON_UNESCAPED_UNICODE);
        // var_dump($res);
    }



    private function crearVentaResivo($request)
    {
        $ventaResivo = new Venta();
        $ventaResivo->fill($request->only([
            'idcliente',
            'idtipo_pago',
            'idtipo_venta',
            'tipo_comprobante',
            'serie_comprobante',
            'num_comprobante',
            'descuento_total',
            'impuesto',
            'total',
            'idbanco'
        ]));

        // ✅ Validar que idtipo_venta sea solo 1 o 2, si no, asignar 1
        if (empty($ventaResivo->idtipo_venta) || ($ventaResivo->idtipo_venta !== 1 && $ventaResivo->idtipo_venta !== 2)) {
            $ventaResivo->idtipo_venta = 1;
        }

        // Usuario logueado
        $usuario = \Auth::user();

        // Asignar campos adicionales
        $ventaResivo->idusuario = $usuario->id;
        $ventaResivo->idsucursal = $usuario->idsucursal; // ✅ nuevo: guardar la sucursal del usuario
        $ventaResivo->fecha_hora = now()->setTimezone('America/La_Paz');
        $ventaResivo->idalmacen = $request->idAlmacen;
        $ventaResivo->estado = $ventaResivo->idtipo_venta == 2 ? 2 : 1;

        // Obtener la última caja abierta de la sucursal del usuario logueado
        $ultimaCajaAbierta = Caja::where('idsucursal', $usuario->idsucursal)
            ->where('estado', '1')
            ->latest()
            ->first();

        if (!$ultimaCajaAbierta) {
            throw new \Exception('No hay una caja abierta para la sucursal del usuario.');
        }

        $ventaResivo->idcaja = $ultimaCajaAbierta->id;
        if ($request->idtipo_venta == 1 && $request->idtipo_pago == 7) {
            // Pago contado por banco
            $ventaResivo->idbanco = $request->idbanco;  // Debe venir desde el frontend
        } else {
            // Cualquier otro caso NO lleva banco
            $ventaResivo->idbanco = null;
        }

        // 🔥 GUARDAR MONTOS SEGÚN TIPO DE PAGO (RESIVO)
        if ($this->ventasTieneColumnasMonto()) {
            if ($request->idtipo_pago == 1) {
                $ventaResivo->monto_efectivo = floatval($request->total);
                $ventaResivo->monto_qr = 0;
            } elseif ($request->idtipo_pago == 7) {
                $ventaResivo->monto_qr = floatval($request->total);
                $ventaResivo->monto_efectivo = 0;
            } elseif ($request->idtipo_pago == 13) {
                $ventaResivo->monto_qr = floatval($request->input('qr_pago', 0));
                $ventaResivo->monto_efectivo = floatval($request->input('efectivo_pago', 0));
            } else {
                $ventaResivo->monto_efectivo = 0;
                $ventaResivo->monto_qr = 0;
            }
        }

        // La numeración del recibo se asigna en backend, bajo el bloqueo de caja.
        $ultimo = Venta::where('idsucursal', $usuario->idsucursal)
            ->where('tipo_comprobante', 'RESIVO')->orderByRaw('CAST(num_comprobante AS UNSIGNED) DESC')
            ->lockForUpdate()->value('num_comprobante');
        $ventaResivo->num_comprobante = str_pad((string) ((int) $ultimo + 1), 5, '0', STR_PAD_LEFT);

        // Guardar la venta
        $ventaResivo->save();

        // 🔹 Si se usó saldo a favor del cliente, vaciarlo
        $saldoFavorUsado = $request->input('saldo_favor_usado', 0);
        if ($saldoFavorUsado > 0 && $request->idcliente) {
            $persona = \App\Persona::find($request->idcliente);
            if ($persona) {
                $persona->saldo_favor = 0;
                $persona->save();
            }
        }
        /*
        // Si es crédito, registrar crédito y cuotas
        if ($request->idtipo_venta == 2) {
            $creditoventa = $this->crearCreditoVenta($ventaResivo, $request);
            $this->registrarCuotasCredito($creditoventa, $request->cuotaspago);
        }*/

        return $ventaResivo;
    }



    private function crearVentaResivo2($request)
    {
        $ventaResivo = new Venta();
        $ventaResivo->fill($request->only([
            'idcliente',
            'idtipo_pago',
            'idtipo_venta',
            'tipo_comprobante',
            'serie_comprobante',
            'num_comprobante',
            'impuesto',
            'descuento_total',
            'total'
        ]));

        // ✅ Validar que idtipo_venta sea solo 1 o 2, si no, asignar 1
        if (empty($ventaResivo->idtipo_venta) || ($ventaResivo->idtipo_venta !== 1 && $ventaResivo->idtipo_venta !== 2)) {
            $ventaResivo->idtipo_venta = 1;
        }

        // Usuario logueado
        $usuario = \Auth::user();

        // Asignar manualmente campos adicionales
        $ventaResivo->idusuario = $usuario->id;
        $ventaResivo->idsucursal = $usuario->idsucursal; // ✅ Nuevo: guardar la sucursal del usuario logueado
        $ventaResivo->fecha_hora = now()->setTimezone('America/La_Paz');
        $ventaResivo->estado = 'Pendiente';

        // Asignar idalmacen desde el request (llega como idAlmacen)
        $ventaResivo->idalmacen = $request->idAlmacen;

        // Obtener la última caja abierta de la sucursal del usuario
        $ultimaCajaAbierta = Caja::where('idsucursal', $usuario->idsucursal)
            ->where('estado', '1')
            ->latest()
            ->first();

        if (!$ultimaCajaAbierta) {
            throw new \Exception('No hay una caja abierta para la sucursal del usuario.');
        }

        $ventaResivo->idcaja = $ultimaCajaAbierta->id;

        // 🔥 GUARDAR MONTOS SEGÚN TIPO DE PAGO (RESIVO2)
        if ($this->ventasTieneColumnasMonto()) {
            if ($request->idtipo_pago == 1) {
                $ventaResivo->monto_efectivo = floatval($request->total);
                $ventaResivo->monto_qr = 0;
            } elseif ($request->idtipo_pago == 7) {
                $ventaResivo->monto_qr = floatval($request->total);
                $ventaResivo->monto_efectivo = 0;
            } elseif ($request->idtipo_pago == 13) {
                $ventaResivo->monto_qr = floatval($request->input('qr_pago', 0));
                $ventaResivo->monto_efectivo = floatval($request->input('efectivo_pago', 0));
            } else {
                $ventaResivo->monto_efectivo = 0;
                $ventaResivo->monto_qr = 0;
            }
        }

        // Guardar la venta
        $ventaResivo->save();

        // Registrar crédito si es venta a crédito
        if ($request->idtipo_venta == 2) {
            $creditoventa = $this->crearCreditoVenta($ventaResivo, $request);
            $this->registrarCuotasCredito($creditoventa, $request->cuotaspago);
        }

        return $ventaResivo;
    }


    private function validarAccesoImpresionRollo(Venta $venta)
    {
        $usuario = Auth::user();
        $rol = $usuario ? (int) $usuario->idrol : 0;
        if (!in_array($rol, [1, 2, 4], true) ||
            ($rol !== 4 && (int) $usuario->idsucursal !== (int) $venta->idsucursal) ||
            ($rol === 2 && (int) $usuario->id !== (int) $venta->idusuario)) {
            abort(403, 'No tiene permiso para imprimir esta venta.');
        }
    }

    public function imprimirFacturaRollo($id)
    {
        $factura = Factura::findOrFail($id);
        $venta = Venta::findOrFail($factura->idventa);
        $this->validarAccesoImpresionRollo($venta);

        // Todos los datos fiscales de la representación original provienen del XML.
        $archivoXML = @simplexml_load_string((string) $factura->productos, 'SimpleXMLElement', LIBXML_NONET);
        if (!$archivoXML || !isset($archivoXML->cabecera) ||
            !ctype_digit(trim((string) $archivoXML->cabecera->nitEmisor)) ||
            (string) $archivoXML->cabecera->cuf !== (string) $factura->cuf ||
            (int) $archivoXML->cabecera->numeroFactura !== (int) $factura->numeroFactura) {
            abort(409, 'No se pudo identificar la factura original.');
        }
        $nitEmisor = trim((string) $archivoXML->cabecera->nitEmisor);

        // Mantener el contrato JSON que consume Venta.vue. La URL apunta a esta
        // misma ruta autenticada, pero devuelve el PDF directamente sin archivo compartido.
        if ((string) request()->query('pdf', '') !== '1') {
            return response()->json([
                'url' => url('factura/imprimirRollo/' . $factura->id) . '?pdf=1',
            ])->header('Cache-Control', 'private, no-store, max-age=0');
        }

        $numeroFactura = str_pad($archivoXML->cabecera[0]->numeroFactura, 5, "0", STR_PAD_LEFT);
        $cuf = $archivoXML->cabecera[0]->cuf;
        $direccion = $archivoXML->cabecera[0]->direccion;
        $telefono = $archivoXML->cabecera[0]->telefono;
        $municipio = $archivoXML->cabecera[0]->municipio;
        $fechaEmision = $archivoXML->cabecera[0]->fechaEmision;
        $fechaFormateada = date("d/m/Y h:i A", strtotime($fechaEmision));
        $documentoid = $archivoXML->cabecera[0]->numeroDocumento;
        $razonSocial = $archivoXML->cabecera[0]->nombreRazonSocial;
        $codigoCliente = $archivoXML->cabecera[0]->codigoCliente;
        $montoTotal1 = $archivoXML->cabecera[0]->montoTotal;
        $montoGiftCard = $archivoXML->cabecera[0]->montoGiftCard;
        $descuentoAdicional = $archivoXML->cabecera[0]->descuentoAdicional;
        $leyenda = $archivoXML->cabecera[0]->leyenda;
        $complementoid = $archivoXML->cabecera[0]->complemento;

        $montoTotal = ($montoTotal1 - $montoGiftCard);
        $totalpagar = number_format(floatval($montoTotal), 2);
        $totalpagar = str_replace(',', '', $totalpagar);
        $totalpagar = str_replace('.', ',', $totalpagar);
        $cifrasEnLetras = new CifrasEnLetrasController();
        $letra = ($cifrasEnLetras->convertirBolivianosEnLetras($totalpagar));
        $razonSocialEmpresa = (string) $archivoXML->cabecera[0]->razonSocialEmisor;
        $puntoVenta = (string) $archivoXML->cabecera[0]->codigoPuntoVenta;

        $url = 'https://siat.impuestos.gob.bo/consulta/QR?nit=' . $nitEmisor . '&cuf=' . $cuf . '&numero=' . $numeroFactura . '&t=2';
        $options = new QROptions([
            'outputType' => QRCode::OUTPUT_IMAGE_PNG,
            'imageBase64' => false,
            'scale' => 10,
        ]);
        //$pdf = new FPDF('P', 'mm', array(80, 0));
        $pdf = new FPDF('P', 'mm', array(80, 250));
        //$pdf = new FPDF();
        $nombreSucursal = (string) $archivoXML->cabecera[0]->codigoSucursal;

        $pdf->SetAutoPageBreak(true, 10);
        $pdf->SetMargins(4, 4);
        $pdf->AddPage();
        $pdf->SetFont('Arial', 'B', 7);
        $pdf->Cell(0, 3.5, 'FACTURA', 0, 1, 'C');
        $pdf->SetFont('Arial', 'B', 7);
        $pdf->Cell(0, 3.5, utf8_decode('CON DERECHO A CRÉDITO FISCAL'), 0, 1, 'C');
        $pdf->SetFont('Arial', '', 7);
        $pdf->Cell(0, 4, utf8_decode($razonSocialEmpresa), 0, 1, 'C');
        $pdf->Cell(0, 3.5, utf8_decode('Sucursal No. ' . $nombreSucursal), 0, 1, 'C');
        $pdf->Cell(0, 3.5, utf8_decode('No. Punto de Venta ' . $puntoVenta), 0, 1, 'C');

        $pdf->SetFont('Arial', '', 7);
        $pdf->MultiCell(0, 3.5, utf8_decode($direccion), 0, 'C');

        $pdf->SetFont('Arial', '', 7);
        //$pdf->Cell(0, 4, utf8_decode('Tel. ' . $telefono), 0, 1, 'C');
        $pdf->Cell(0, 3.5, utf8_decode($municipio), 0, 1, 'C');

        $y = $pdf->GetY();
        $pdf->SetY($y + 2);
        $pdf->SetLineWidth(0.2);
        $pdf->SetDrawColor(0, 0, 0);
        $pdf->Cell(0, 4, '', 'T', 1, 'C');

        $pdf->SetFont('Arial', 'B', 7);
        $pdf->Cell(0, 3.5, 'NIT', 0, 1, 'C');
        $pdf->SetFont('Arial', '', 7);
        //$pdf->Cell(0, 3, utf8_decode($documentoid."-".$complementoid), 0, 1, 'C');
        $pdf->Cell(0, 3.5, utf8_decode($nitEmisor), 0, 1, 'C');
        $pdf->SetFont('Arial', 'B', 7);
        $pdf->Cell(0, 3.5, utf8_decode('FACTURA N°'), 0, 1, 'C');
        $pdf->SetFont('Arial', '', 7);
        $pdf->Cell(0, 3.5, utf8_decode($numeroFactura), 0, 1, 'C');
        $pdf->SetFont('Arial', 'B', 7);
        $pdf->Cell(0, 3.5, utf8_decode('CÓD. AUTORIZACIÓN'), 0, 1, 'C');
        $pdf->SetFont('Arial', '', 7);
        $pdf->MultiCell(0, 3.5, utf8_decode($cuf), 0, 'C');

        $y = $pdf->GetY();
        $pdf->SetY($y + 2);
        $pdf->SetLineWidth(0.2);
        $pdf->SetDrawColor(0, 0, 0);
        $pdf->Cell(0, 4, '', 'T', 1, 'C');

        $spacing = 8;

        // Definir margen izquierdo
        $marginLeft = 4;
        $spacing = 33; // Espaciado entre el título y el dato

        // NOMBRE/RAZON SOCIAL
        $pdf->SetX($marginLeft);
        $pdf->SetFont('Arial', 'B', 7);
        $pdf->Cell($spacing, 3.5, utf8_decode('NOMBRE/RAZON SOCIAL:'), 0, 0, 'L'); // Título
        $pdf->SetFont('Arial', '', 7);
        $pdf->MultiCell(0, 3.5, utf8_decode($razonSocial), 0, 'L'); // Dato (permite saltos si es largo)

        $spacing = 17; // Espaciado entre el título y el dato

        // NIT/CI/CEX
        $pdf->SetX($marginLeft);
        $pdf->SetFont('Arial', 'B', 7);
        $pdf->Cell($spacing, 3.5, utf8_decode('NIT/CI/CEX:'), 0, 0, 'L'); // Título
        $pdf->SetFont('Arial', '', 7);
        $pdf->Cell(0, 3.5, utf8_decode($documentoid), 0, 1, 'L'); // Dato en la misma línea

        $spacing = 22; // Espaciado entre el título y el dato

        // COD. CLIENTE
        $pdf->SetX($marginLeft);
        $pdf->SetFont('Arial', 'B', 7);
        $pdf->Cell($spacing, 3.5, utf8_decode('COD. CLIENTE:'), 0, 0, 'L'); // Título
        $pdf->SetFont('Arial', '', 7);
        $pdf->Cell(0, 3.5, utf8_decode($codigoCliente), 0, 1, 'L'); // Dato en la misma línea

        $spacing = 29; // Espaciado entre el título y el dato

        // FECHA DE EMISIÓN
        $pdf->SetX($marginLeft);
        $pdf->SetFont('Arial', 'B', 7);
        $pdf->Cell($spacing, 3.5, utf8_decode('FECHA DE EMISIÓN:'), 0, 0, 'L'); // Título
        $pdf->SetFont('Arial', '', 7);
        $pdf->Cell(0, 3.5, utf8_decode($fechaFormateada), 0, 1, 'L'); // Dato en la misma línea

        $y = $pdf->GetY();
        $pdf->SetY($y + 2);
        $pdf->SetLineWidth(0.2);
        $pdf->SetDrawColor(0, 0, 0);
        $pdf->Cell(0, 4, '', 'T', 1, 'C');

        $pdf->SetFont('Arial', 'B', 7);
        $pdf->Cell(0, 5, 'DETALLE', 0, 1, 'C');

        $detalle = $archivoXML->detalle;
        $sumaSubTotales = 0.0;
        foreach ($detalle as $p) {
            $producto = utf8_decode($p->codigoProducto . " - " . $p->descripcion);

            $pdf->SetFont('Arial', 'B', 7);
            $pdf->MultiCell(0, 3.5, $producto, 0, 'L');

            $medida = $p->unidadMedida;
            $nombreMedida = Medida::where('codigoClasificador', $medida)->value('descripcion_medida');

            $pdf->SetFont('Arial', '', 7);
            //$pdf->Cell(0, 4, "Unidad de Medida: " . $nombreMedida, 0, 1, 'L');
            $pdf->Cell(0, 3.5, number_format(floatval($p->cantidad), 2) . " X " . number_format(floatval($p->precioUnitario), 2) . " - " . number_format(floatval($p->montoDescuento), 2), 0, 0, 'L');
            $pdf->Cell(0, 3.5, number_format(floatval($p->subTotal), 2), 0, 1, 'R');

            $sumaSubTotales += floatval($p->subTotal);
        }

        $y = $pdf->GetY();
        $pdf->SetY($y + 2);
        $pdf->SetLineWidth(0.2);
        $pdf->SetDrawColor(0, 0, 0);
        $pdf->Cell(0, 4, '', 'T', 1, 'C');

        $pdf->SetFont('Arial', '', 7);
        $pdf->Cell(0, 3.5, 'SUBTOTAL Bs', 0, 0, 'C');
        $pdf->Cell(0, 3.5, number_format(floatval($sumaSubTotales), 2), 0, 1, 'R');
        $pdf->Cell(0, 3.5, 'DESCUENTO Bs', 0, 0, 'C');
        $pdf->Cell(0, 3.5, number_format(floatval($descuentoAdicional), 2), 0, 1, 'R');
        $pdf->Cell(0, 3.5, 'TOTAL Bs', 0, 0, 'C');
        $pdf->Cell(0, 3.5, number_format(floatval($montoTotal), 2), 0, 1, 'R');
        $pdf->Cell(0, 3.5, 'MONTO GIFT CARD Bs', 0, 0, 'C');
        $pdf->Cell(0, 3.5, number_format(floatval($montoGiftCard), 2), 0, 1, 'R');
        $pdf->SetFont('Arial', 'B', 7);
        $pdf->Cell(0, 3.5, 'MONTO A PAGAR Bs', 0, 0, 'C');
        $pdf->Cell(0, 3.5, number_format(floatval($montoTotal), 2), 0, 1, 'R');
        $pdf->SetFont('Arial', 'B', 7);
        $pdf->Cell(0, 3.5, utf8_decode('IMPORTE BASE CRÉDITO FISCAL Bs'), 0, 0, 'C');
        $pdf->SetFont('Arial', 'B', 7);
        $pdf->Cell(0, 3.5, number_format(floatval($montoTotal), 2), 0, 1, 'R');
        $pdf->Ln(6);
        $pdf->SetFont('Arial', '', 7);
        $pdf->MultiCell(0, 3.5, 'Son: ' . $letra, 0, 'L');

        $y = $pdf->GetY();
        $pdf->SetY($y + 2);
        $pdf->SetLineWidth(0.2);
        $pdf->SetDrawColor(0, 0, 0);
        $pdf->Cell(0, 4, '', 'T', 1, 'C');

        $pdf->SetFont('Arial', '', 7);
        $pdf->Cell(0, 3.5, utf8_decode('ESTA FACTURA CONTRIBUYE AL DESARROLLO DEL PAÍS,'), 0, 1, 'C');
        $pdf->Cell(0, 3.5, utf8_decode('EL USO ILÍCITO SERÁ SANCIONADO PENALMENTE DE'), 0, 1, 'C');
        $pdf->Cell(0, 3.5, utf8_decode('ACUERDO A LA LEY'), 0, 1, 'C');
        $pdf->Ln(3);
        $pdf->SetFont('Arial', '', 7.5);
        $pdf->MultiCell(0, 3.5, utf8_decode($leyenda), 0, 'C');
        $pdf->Ln(3);
        $pdf->Cell(0, 3.5, utf8_decode('Este documento es la Representación Gráfica de un'), 0, 1, 'C');
        $pdf->Cell(0, 3.5, utf8_decode('Documento Fiscal Digital emitido en una modalidad de'), 0, 1, 'C');
        $pdf->Cell(0, 3.5, utf8_decode('facturación en línea'), 0, 1, 'C');
        $pdf->Ln(3);
        // Ubicar el logo histórico al lado del QR. Si falta o no se puede
        // identificar, imprimir únicamente el QR centrado, nunca el logo de otro NIT.
        $logoPath = LogoDocumentoVenta::factura($nitEmisor);
        $medidasLogo = LogoDocumentoVenta::dimensiones($logoPath, 25, 25);
        $qrWidth = 25;
        $qrHeight = 25;
        $pageWidth = $pdf->GetPageWidth();
        $pageHeight = $pdf->GetPageHeight();
        $imageY = $pdf->GetY() + 5;

        if ($imageY + $qrHeight + 10 > $pageHeight) {
            $pdf->AddPage();
            $imageY = $pdf->GetY() + 5;
        }

        $qrX = ($pageWidth - $qrWidth) / 2;
        if ($medidasLogo) {
            list($logoWidth, $logoHeight) = $medidasLogo;
            $espacio = 5;
            // Mantener la distribución del formato original: logo a la izquierda
            // y QR a la derecha, en dos cajas de 25 mm.
            $startX = ($pageWidth - (25 + $espacio + $qrWidth)) / 2;
            try {
                $pdf->Image($logoPath, $startX + (25 - $logoWidth) / 2,
                    $imageY + (25 - $logoHeight) / 2, $logoWidth, $logoHeight, 'PNG');
                $qrX = $startX + 25 + $espacio;
            } catch (\Throwable $e) {
                // Si el logo fue reemplazado o se dañó, el QR fiscal no debe desaparecer.
                Log::warning('No se pudo dibujar el logo de la factura.', ['idfactura' => $factura->id]);
            }
        }

        // Generar un QR privado por solicitud, para que dos impresiones simultáneas
        // no compartan la imagen ni un PDF global.
        $qrPath = tempnam(sys_get_temp_dir(), 'qr_factura_');
        if ($qrPath === false) abort(500, 'No se pudo preparar la imagen QR.');
        try {
            $qrCode = new QRCode($options);
            $qrCode->render($url, $qrPath);
            $pdf->Image($qrPath, $qrX, $imageY, $qrWidth, $qrHeight, 'PNG');
            $contenido = $pdf->Output('S');
        } finally {
            if (is_file($qrPath)) @unlink($qrPath);
        }

        return response($contenido, 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'inline; filename="factura_rollo_' . (int) $factura->id . '.pdf"')
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    private function empresaDocumentoVenta(Venta $venta)
    {
        $contexto = json_decode((string) $venta->contexto_emisor, true);
        if (is_array($contexto) && !empty($contexto['idempresa'])) {
            $empresa = Empresa::find($contexto['idempresa']);
            // Preserve historical display data if later edited. No fiscal secrets exposed.
            return (object) [
                'nombre' => $contexto['nombre'] ?? ($empresa ? $empresa->nombre : ($contexto['razonSocial'] ?? '')),
                'telefono' => $contexto['telefono'] ?? ($empresa ? $empresa->telefono : ''),
                'direccion' => $contexto['direccion'] ?? ($empresa ? $empresa->direccion : ''),
            ];
        }
        // Legacy receipts without a snapshot belong to the original deployment, not the current branch association.
        $nit = $venta->nit_emisor ?: \App\Services\EmpresaInstalacion::nitLegado($venta->id);
        return $nit ? Empresa::where('nit', $nit)->first() : null;
    }

    public function imprimirResivoRollo($id)
    {
        $venta = Venta::with('detalles.producto')->find($id);
        if (!$venta) {
            return response()->json(['error' => 'NO SE ENCONTRÓ LA VENTA'], 404);
        }
        $this->validarAccesoImpresionRollo($venta);

        try {
            $persona = Persona::find($venta->idcliente);
            if (!$persona) {
                return response()->json(['error' => 'NO SE ENCONTRÓ EL CLIENTE'], 404);
            }

            $empresa = $this->empresaDocumentoVenta($venta);
            if (!$empresa) {
                return response()->json(['error' => 'NO SE ENCONTRÓ LA EMPRESA'], 404);
            }

            if ($venta->detalles->isNotEmpty()) {
                // Configuración para recibo de rollo
                $pdf = new FPDF('P', 'mm', array(80, 297)); // Ancho de 80mm, alto variable
                $pdf->SetAutoPageBreak(true, 10);
                $pdf->SetMargins(5, 10, 5);
                $pdf->AddPage();

                // Logo de la empresa histórica de esta nota de venta.
                $logoPath = LogoDocumentoVenta::nota($venta);
                $medidasLogo = LogoDocumentoVenta::dimensiones($logoPath, 20, 20);
                if ($medidasLogo) {
                    list($logoWidth, $logoHeight) = $medidasLogo;
                    $x = ($pdf->GetPageWidth() - $logoWidth) / 2;
                    try {
                        $pdf->Image($logoPath, $x, 2, $logoWidth, $logoHeight, 'PNG');
                        // Evitar que el título se superponga a logos cuadrados o verticales.
                        $pdf->SetY(max($pdf->GetY() + 10, 2 + $logoHeight + 2));
                    } catch (\Throwable $e) {
                        Log::warning('No se pudo dibujar el logo de la nota de venta.', ['idventa' => $venta->id]);
                    }
                }

                $pdf->SetFont('Courier', 'B', 10);
                $pdf->Cell(0, 5, utf8_decode(strtoupper('NOTA DE VENTA')), 0, 1, 'C');
                $pdf->SetFont('Arial', '', 7);
                $pdf->Cell(0, 4, utf8_decode(strtoupper('N. ' . $venta->num_comprobante)), 0, 1, 'C');
                $pdf->SetFont('Arial', 'B', 7);
                $pdf->Cell(0, 4, utf8_decode(strtoupper($empresa->nombre)), 0, 1, 'C');
                $pdf->SetFont('Arial', '', 7);
                $pdf->Cell(0, 4, utf8_decode(strtoupper('TELÉFONO: ' . $empresa->telefono)), 0, 1, 'C');
                $pdf->Ln(2);
                // FECHA Y HORA EN UNA SOLA LÍNEA CON ESTILOS DIFERENTES
                $pdf->SetFont('Arial', 'B', 7);
                $pdf->Write(5, 'FECHA: ');
                $pdf->SetFont('Arial', '', 7);
                $pdf->Write(5, date('d/m/Y', strtotime($venta->created_at)));

                $pdf->Write(5, '   |   ');

                $pdf->SetFont('Arial', 'B', 7);
                $pdf->Write(5, 'HORA: ');
                $pdf->SetFont('Arial', '', 7);
                $pdf->Write(5, date('H:i:s', strtotime($venta->created_at)));

                $pdf->Ln(5); // salto de línea
                // CLIENTE en negrita + dato normal
                $pdf->SetFont('Arial', 'B', 7);
                $pdf->Write(5, 'CLIENTE: ');
                $pdf->SetFont('Arial', '', 7);
                $pdf->Write(5, utf8_decode(strtoupper($persona->nombre)));
                $pdf->Ln(5);

                // DOC en negrita + dato normal
                $pdf->SetFont('Arial', 'B', 7);
                $pdf->Write(5, 'DOC: ');
                $pdf->SetFont('Arial', '', 7);
                $pdf->Write(5, utf8_decode(strtoupper($persona->num_documento)));
                $pdf->Ln(5);

                $pdf->SetFont('Arial', 'B', 7);
                $pdf->Write(5, 'TELEFONO: ');
                $pdf->SetFont('Arial', '', 7);
                $telefono = !empty($persona->telefono) ? $persona->telefono : '0';
                $pdf->Write(5, utf8_decode(strtoupper($telefono)));
                $pdf->Ln(5);

                $pdf->Cell(0, 2, '', 'T', 1);
                $pdf->SetFont('Arial', 'B', 8);
                $pdf->Cell(15, 5, 'Cant', 0, 0, 'L');
                $pdf->Cell(40, 5, 'Producto', 0, 0, 'L');
                $pdf->Cell(15, 5, 'Subtotal', 0, 1, 'R');
                $pdf->SetFont('Arial', '', 8);

                // 🔹 1. Calcular descuento total de detalles
                $descuentoTotalDetalle = $venta->detalles->sum(function ($detalle) {
                    $descuentoUnidad = $detalle->descuento ?? 0; // monto en Bs por unidad
                    return $descuentoUnidad * $detalle->cantidad; // multiplicamos por cantidad
                });

                // 🔹 2. Calcular descuento adicional que realmente se puede aplicar
                $descuentoAdicional = $venta->descuento_total ?? 0; // descuento adicional de la venta
                $descuentoAdicionalAplicado = $descuentoAdicional - $descuentoTotalDetalle;
                if ($descuentoAdicionalAplicado < 0) {
                    $descuentoAdicionalAplicado = 0; // no puede ser negativo
                }

                // 🔹 3. Inicializar total
                $total = 0;
                foreach ($venta->detalles as $detalle) {

                    if ($detalle->modo_venta === 'caja') {
                        $montoBase = $detalle->cantidad * $detalle->producto->unidad_envase * $detalle->precio;
                    } elseif ($detalle->modo_venta === 'docena') {
                        $montoBase = $detalle->cantidad * 12 * $detalle->precio;
                    } else {
                        $montoBase = $detalle->cantidad * $detalle->precio;
                    }

                    // 🔹 Descuento total por detalle
                    $descuentoUnidad = $detalle->descuento ?? 0;
                    $montoDescuento = $descuentoUnidad * $detalle->cantidad;

                    // 🔹 Subtotal por detalle
                    $subtotal = $montoBase - $montoDescuento;
                    $total += $subtotal;

                    $pdf->SetFont('Arial', 'B', 8);

                    $modo = strtolower($detalle->modo_venta);
                    $etiqueta = 'Unidad';

                    if ($modo === 'caja') {
                        $etiqueta = 'Caja';
                    } elseif ($modo === 'docena') {
                        $etiqueta = 'Doc';
                    }

                    $cantidadTexto = $detalle->cantidad . ' ' . $etiqueta;

                    $pdf->SetFont('Arial', 'B', 8);
                    // Usamos ancho 15 (igual que en el encabezado)
                    $pdf->Cell(15, 5, $cantidadTexto, 0, 0, 'L');

                    // Preparar nombre y código
                    $nombre = strtoupper(substr($detalle->producto->nombre, 0, 28)); // 28 chars para que quepa en 40mm
                    $codigo = strtoupper($detalle->producto->codigo);

                    // Guardar posición de inicio
                    $x = $pdf->GetX();
                    $y = $pdf->GetY();

                    // Imprimir SOLO NOMBRE en la celda de 40 (igual que en el encabezado)
                    $pdf->SetFont('Arial', '', 8);
                    $pdf->Cell(40, 5, utf8_decode($nombre), 0, 0, 'L');


                    // Calcular posición exacta donde termina el nombre
                    $pdf->SetXY($x + $pdf->GetStringWidth($nombre . ' '), $y);

                    // Imprimir CÓDIGO en negrita justo al lado
                    $pdf->SetFont('Arial', 'B', 8);
                    $pdf->Write(5, utf8_decode($codigo));

                    // Saltar de línea
                    $pdf->Ln(5);

                    // ---------------------------
                    // LÍNEA 2: Cant x Precio | Subtotal
                    // ---------------------------
                    $pdf->SetFont('Arial', '', 8);

                    if ($detalle->modo_venta === 'caja') {
                        $linea2 = $detalle->producto->unidad_envase . ' x ' . number_format($detalle->precio, 2);
                    } elseif ($detalle->modo_venta === 'docena') {
                        $linea2 = '12 x ' . number_format($detalle->precio, 2);
                    } else {
                        $linea2 = $detalle->cantidad . ' x ' . number_format($detalle->precio, 2);
                    }

                    // Agregar descuento SOLO si existe
                    if ($descuentoUnidad > 0) {
                        $linea2 .= '  -  Bs ' . number_format($montoDescuento, 2);
                    }

                    $pdf->Cell(50, 5, $linea2, 0, 0, 'L');
                    $pdf->Cell(20, 5, number_format($subtotal, 2), 0, 1, 'R');
                }
                // 🔹 Subtotal antes del descuento adicional
                $subtotalSinDescuentoAdicional = $total;
                // 🔹 Aplicar descuento adicional restante al total
                $total -= $descuentoAdicionalAplicado;
                if ($total < 0)
                    $total = 0;

                $pdf->Cell(0, 2, '', 'T', 1);
                $pdf->Ln(2);
                $pdf->SetFont('Arial', 'B', 8);
                // Subtotal antes del descuento adicional
                $pdf->Cell(50, 5, 'SUBTOTAL:', 0, 0);
                $pdf->Cell(20, 5, number_format($subtotalSinDescuentoAdicional, 2), 0, 1, 'R');
                $pdf->Cell(50, 5, 'DESCUENTO ADICIONAL:', 0, 0);
                $pdf->Cell(20, 5, number_format($descuentoAdicionalAplicado, 2), 0, 1, 'R');

                $pdf->Cell(50, 6, utf8_decode(strtoupper('TOTAL')), 0, 0);
                $pdf->Cell(20, 6, number_format($total, 2), 0, 1, 'R');

                $formatter = new NumberFormatter("es", NumberFormatter::SPELLOUT);
                $totalTexto = strtoupper($formatter->format($total)) . ' BOLIVIANOS';
                $pdf->SetFont('Arial', 'B', 8);
                $pdf->MultiCell(0, 5, 'SON: ' . $totalTexto, 0, 'L');
                $pdf->Ln(3);
                $pdf->SetFont('Arial', 'I', 8);
                $pdf->Cell(0, 5, utf8_decode(strtoupper('¡GRACIAS POR SU COMPRA!')), 0, 1, 'C');

                // Enviar el archivo PDF al navegador
                return response($pdf->Output('S'), 200)
                    ->header('Content-Type', 'application/pdf')
                    ->header('Content-Disposition', 'inline; filename="recibo_rollo.pdf"')
                    ->header('Cache-Control', 'private, no-store, max-age=0');
            } else {
                return response()->json(['error' => 'NO HAY DETALLES PARA ESTA VENTA'], 404);
            }
        } catch (\Exception $e) {
            \Log::error('Error al imprimir el recibo en rollo: ' . $e->getMessage());
            // Devuelve el error real en la respuesta
            return response()->json([
                'error' => 'OCURRIÓ UN ERROR AL IMPRIMIR EL RECIBO EN ROLLO',
                'detalle' => $e->getMessage(),
                'linea' => $e->getLine(),
                'archivo' => $e->getFile()
            ], 500);
        }
    }

    public function imprimirResivoCarta($id)
    {
        try {
            $venta = Venta::with('detalles.producto')->find($id);
            if (!$venta) {
                return response()->json(['error' => 'NO SE ENCONTRÓ LA VENTA'], 500);
            }

            $persona = Persona::find($venta->idcliente);
            if (!$persona) {
                return response()->json(['error' => 'NO SE ENCONTRÓ EL CLIENTE'], 500);
            }

            $empresa = $this->empresaDocumentoVenta($venta);
            if (!$empresa) {
                return response()->json(['error' => 'NO SE ENCONTRÓ LA EMPRESA'], 404);
            }

            if ($venta->detalles->isNotEmpty()) {
                $pdf = new FPDF('P', 'mm', 'Letter');
                $pdf->SetMargins(10, 10, 10);
                $pdf->SetAutoPageBreak(true, 15);
                $pdf->AddPage();

                // ================= CONFIGURACIÓN PÁGINA =================
                $pageWidth = $pdf->GetPageWidth();
                $margin = 10;
                $usableWidth = $pageWidth - ($margin * 2);

                // ================= HEADER =================
                $pdf->SetDrawColor(0, 0, 0);
                $pdf->SetLineWidth(0.8);
                $pdf->Line($margin, 8, $pageWidth - $margin, 8);

                // Logo de la empresa emisora original de esta nota de venta.
                $logoPath = LogoDocumentoVenta::nota($venta);
                $medidasLogo = LogoDocumentoVenta::dimensiones($logoPath, 20, 20);

                if ($medidasLogo) {
                    list($logoWidth, $logoHeight) = $medidasLogo;
                    try {
                        $pdf->Image($logoPath, $margin + (20 - $logoWidth) / 2, 10,
                            $logoWidth, $logoHeight, 'PNG');
                    } catch (\Throwable $e) {
                        Log::warning('No se pudo dibujar el logo de la nota de venta en carta.', [
                            'idventa' => $venta->id
                        ]);
                    }
                }

                $pdf->SetXY($margin, 12);
                $pdf->SetFont('Arial', 'B', 12);
                $pdf->Cell($usableWidth, 5, 'NOTA DE VENTA', 0, 1, 'C');

                $pdf->SetFont('Arial', '', 8);
                $pdf->Cell($usableWidth, 4, utf8_decode('SUCURSAL: Casa Matriz'), 0, 1, 'C');
                $pdf->Cell($usableWidth, 4, utf8_decode('TELÉFONO: ' . $empresa->telefono), 0, 1, 'C');
                $pdf->Cell($usableWidth, 4, utf8_decode('DIRECCIÓN: ' . $empresa->direccion), 0, 1, 'C');

                // ================= FECHAS =================
                $fecha = date('d/m/Y', strtotime($venta->created_at));
                $hora = date('H:i:s', strtotime($venta->created_at));

                $posY_Fila = 32;
                $pdf->SetY($posY_Fila);

                $pdf->SetDrawColor(150, 150, 150);
                $pdf->SetLineWidth(0.3);
                $pdf->Line($margin, $posY_Fila, $pageWidth - $margin, $posY_Fila);
                $pdf->Line($margin, $posY_Fila + 7, $pageWidth - $margin, $posY_Fila + 7);

                $anchoCol = $usableWidth / 3;

                // FECHA
                $pdf->SetXY($margin, $posY_Fila + 1.5);
                $pdf->SetFont('Arial', 'B', 8);
                $pdf->Cell(12, 4, 'FECHA:', 0, 0, 'L');
                $pdf->SetFont('Arial', '', 8);
                $pdf->Cell($anchoCol - 12, 4, $fecha, 0, 0, 'L');

                // HORA
                $pdf->SetXY($margin + $anchoCol, $posY_Fila + 1.5);
                $pdf->SetFont('Arial', 'B', 8);
                $pdf->Cell(12, 4, 'HORA:', 0, 0, 'L');
                $pdf->SetFont('Arial', '', 8);
                $pdf->Cell($anchoCol - 12, 4, $hora, 0, 0, 'L');

                // NUMERO
                $pdf->SetXY($margin + ($anchoCol * 2), $posY_Fila + 1.5);
                $pdf->SetFont('Arial', 'B', 8);
                $pdf->Cell(20, 4, utf8_decode('N° COMPR:'), 0, 0, 'L');
                $pdf->SetFont('Arial', 'B', 10);
                $pdf->Cell($anchoCol - 20, 4, $venta->num_comprobante, 0, 1, 'R');

                // ================= DATOS DEL CLIENTE (AJUSTADO) =================
                $posY_Cliente = 44;
                $pdf->SetY($posY_Cliente);

                $pdf->SetFillColor(245, 245, 245);
                $pdf->SetDrawColor(100, 100, 100);
                $pdf->SetLineWidth(0.3);

                // CAMBIO 1: Cambié el 16 por 11 (Esta es la altura del cuadro gris)
                $pdf->Rect($margin, $posY_Cliente, $usableWidth, 11, 'FD');

                // --- LÍNEA 1: CLIENTE ---
                $pdf->SetXY($margin + 2, $posY_Cliente + 1.5); // Margen interno superior

                $pdf->SetFont('Arial', 'B', 8);
                $pdf->Cell(18, 4, 'CLIENTE:', 0, 0, 'L'); // Bajé altura de celda a 4
                $pdf->SetFont('Arial', '', 8);
                $pdf->Cell(0, 4, utf8_decode(strtoupper($persona->nombre)), 0, 1, 'L');

                // --- LÍNEA 2: TELÉFONO ---
                // CAMBIO 2: Ajusté la posición Y manualmente para que quede pegadito
                // (posY_Cliente + 1.5 + 4 de la línea anterior = + 5.5)
                $pdf->SetXY($margin + 2, $posY_Cliente + 5.5);

                $pdf->SetFont('Arial', 'B', 8);
                $pdf->Cell(22, 4, utf8_decode('TELÉFONO:'), 0, 0, 'L');
                $pdf->SetFont('Arial', '', 8);
                $telefono = (!empty($persona->telefono)) ? $persona->telefono : 'S/N';
                $pdf->Cell(0, 4, $telefono, 0, 1, 'L');

                // Salto de línea para separarse de la tabla de productos
                $pdf->Ln(4);

                // ================= CABECERA TABLA =================
                $pdf->SetFont('Arial', 'B', 8);
                $pdf->SetFillColor(230, 230, 230);
                $pdf->SetDrawColor(100, 100, 100);

                $pdf->Cell(21, 7, 'Cant', 1, 0, 'C', true);
                $pdf->Cell(80, 7, utf8_decode('Descripción'), 1, 0, 'C', true);
                $pdf->Cell(20, 7, 'U/Cj', 1, 0, 'C', true);
                $pdf->Cell(20, 7, 'P.Unit', 1, 0, 'C', true);
                $pdf->Cell(35, 7, 'Desc Total', 1, 0, 'C', true);
                $pdf->Cell(20, 7, 'Subtotal', 1, 1, 'C', true);

                // ================= DETALLES =================
                $pdf->SetFont('Arial', '', 7.5);
                $pdf->SetDrawColor(180, 180, 180);

                $total = 0;
                $descuentoTotalDetalle = 0;

                // Guardamos subtotal sin descuento adicional
                $subtotalSinDescuentoAdicional = 0;

                $fill = false;

                foreach ($venta->detalles as $detalle) {
                    $modo = strtolower($detalle->modo_venta ?? 'unidad');

                    if ($modo === 'caja') {
                        $factorCantidad = $detalle->producto->unidad_envase;
                        $abreviacion = 'CJS';
                        $cantXCajaVisual = $factorCantidad;
                    } elseif ($modo === 'docena') {
                        $factorCantidad = 12;
                        $abreviacion = 'DOC';
                        $cantXCajaVisual = 12;
                    } else {
                        $factorCantidad = 1;
                        $abreviacion = 'UND';
                        $cantXCajaVisual = '-';
                    }

                    // 🔹 Cálculo del monto y descuento total por producto
                    $monto = $detalle->cantidad * $factorCantidad * $detalle->precio;
                    $descuentoUnidad = $detalle->descuento ?? 0; // monto en Bs por unidad
                    $descuentoMonto = $descuentoUnidad * $detalle->cantidad; // multiplicar por cantidad
                    $subtotal = $monto - $descuentoMonto;

                    $total += $subtotal;
                    $descuentoTotalDetalle += $descuentoMonto;

                    $subtotalSinDescuentoAdicional += $subtotal; // 🔹 Aquí sumamos subtotal ya con descuento por producto

                    if ($fill) {
                        $pdf->SetFillColor(250, 250, 250);
                    } else {
                        $pdf->SetFillColor(255, 255, 255);
                    }

                    $cantidadTexto = $detalle->cantidad . ' ' . $abreviacion;
                    $productoTexto = strtoupper($detalle->producto->codigo . ' - ' . $detalle->producto->nombre);
                    $textoDescuento = 'Bs ' . number_format($descuentoMonto, 2);

                    $pdf->Cell(21, 6, $cantidadTexto, 1, 0, 'C', true);
                    $pdf->Cell(80, 6, mb_strimwidth($productoTexto, 0, 35, '...'), 1, 0, 'L', true);
                    $pdf->Cell(20, 6, $cantXCajaVisual, 1, 0, 'C', true);
                    $pdf->Cell(20, 6, number_format($detalle->precio, 2), 1, 0, 'R', true);
                    $pdf->Cell(35, 6, $textoDescuento, 1, 0, 'C', true);
                    $pdf->Cell(20, 6, number_format($subtotal, 2), 1, 1, 'R', true);

                    $fill = !$fill;

                }

                // 🔹 Calcular descuento adicional restante
                $descuentoAdicionalAplicado = max(0, ($venta->descuento_total ?? 0) - $descuentoTotalDetalle);

                // ================= TOTALES =================
                $pdf->Ln(2);
                $pdf->SetFont('Arial', 'B', 9);
                $pdf->SetFillColor(230, 230, 230);
                $pdf->SetDrawColor(100, 100, 100);

                // Subtotal sin descuento adicional
                $pdf->Cell(171, 7, 'SUBTOTAL SIN DESC. ADICIONAL', 1, 0, 'R', true);
                $pdf->Cell(25, 7, number_format($subtotalSinDescuentoAdicional, 2), 1, 1, 'R', true);

                // Descuento adicional aplicado
                $pdf->Cell(171, 7, 'DESCUENTO ADICIONAL', 1, 0, 'R', true);
                $pdf->Cell(25, 7, number_format($descuentoAdicionalAplicado, 2), 1, 1, 'R', true);

                // Total final
                $totalFinal = $total - $descuentoAdicionalAplicado;
                $pdf->Cell(171, 7, 'TOTAL A PAGAR', 1, 0, 'R', true);
                $pdf->Cell(25, 7, number_format($totalFinal, 2), 1, 1, 'R', true);

                // Conversión a literal
                $formatter = new NumberFormatter("es", NumberFormatter::SPELLOUT);
                $totalTexto = strtoupper($formatter->format($totalFinal)) . ' BOLIVIANOS';
                $pdf->Ln(2);
                $pdf->SetFont('Arial', 'B', 8);
                $pdf->Cell(0, 5, 'SON: ' . $totalTexto, 0, 1, 'L');

                $pdf->Ln(8);
                $pdf->SetFont('Arial', 'I', 10);
                $pdf->Cell(0, 7, utf8_decode('¡GRACIAS POR SU COMPRA!'), 0, 1, 'C');

                $nombreLimpio = preg_replace('/[^A-Za-z0-9\-]/', '_', $persona->nombre);
                $nombreArchivo = 'recibo_carta_' . $nombreLimpio . '_' . $id . '.pdf';

                return response($pdf->Output('S')) // 'S' genera PDF en memoria
                    ->header('Content-Type', 'application/pdf')
                    ->header('Content-Disposition', 'inline; filename="' . $nombreArchivo . '"');

            } else {
                return response()->json(['error' => 'NO HAY DETALLES PARA ESTA VENTA'], 404);
            }
        } catch (\Exception $e) {
            \Log::error('Error al imprimir el recibo en carta: ' . $e->getMessage());

            return response()->json([
                'error' => 'OCURRIÓ UN ERROR AL IMPRIMIR EL RECIBO EN CARTA',
                'detalle' => $e->getMessage(),
                'linea' => $e->getLine(),
                'archivo' => $e->getFile()
            ], 500);
        }
    }

    public function imprimirRemisionRollo($id)
    {
        try {
            $venta = Venta::with('detalles.producto')->find($id);
            if (!$venta) {
                return response()->json(['error' => 'NO SE ENCONTRÓ LA VENTA'], 404);
            }

            $persona = Persona::find($venta->idcliente);
            if (!$persona) {
                return response()->json(['error' => 'NO SE ENCONTRÓ EL CLIENTE'], 404);
            }

            $empresa = $this->empresaDocumentoVenta($venta);
            if (!$empresa) {
                return response()->json(['error' => 'NO SE ENCONTRÓ LA EMPRESA'], 404);
            }

            if ($venta->detalles->isNotEmpty()) {
                // Configuración para recibo de rollo
                $pdf = new FPDF('P', 'mm', array(80, 297)); // Ancho de 80mm, alto variable
                $pdf->SetAutoPageBreak(true, 10);
                $pdf->SetMargins(5, 10, 5);
                $pdf->AddPage();

                // LOGO FIJO DESDE PUBLIC/IMG/logoPrincipal.png
                $logoPath = public_path('img/logoPrincipal.png');

                if (file_exists($logoPath)) {
                    $logoWidth = 20; // ancho en mm
                    $xPosition = (80 - $logoWidth) / 2; // centrar en papel de 80mm
                    $pdf->Image($logoPath, $xPosition, 2, $logoWidth);
                    $pdf->Ln(10);
                }

                $pdf->SetFont('Courier', 'B', 10);
                $pdf->Cell(0, 5, utf8_decode(strtoupper('NOTA DE REMISIÓN')), 0, 1, 'C');
                $pdf->SetFont('Arial', '', 7);
                $pdf->Cell(0, 4, utf8_decode(strtoupper('N. ' . $venta->num_comprobante)), 0, 1, 'C');
                $pdf->SetFont('Arial', 'B', 7);
                $pdf->Cell(0, 4, utf8_decode(strtoupper($empresa->nombre)), 0, 1, 'C');
                $pdf->Ln(2);
                // FECHA Y HORA EN UNA SOLA LÍNEA CON ESTILOS DIFERENTES
                $pdf->Write(5, 'FECHA: ');
                $pdf->SetFont('Arial', '', 7);
                $pdf->Write(5, date('d/m/Y', strtotime($venta->created_at)));

                $pdf->Write(5, '   |   ');

                $pdf->SetFont('Arial', 'B', 7);
                $pdf->Write(5, 'HORA: ');
                $pdf->SetFont('Arial', '', 7);
                $pdf->Write(5, date('H:i:s', strtotime($venta->created_at)));

                $pdf->Ln(5); // salto de línea
                // CLIENTE en negrita + dato normal
                $pdf->SetFont('Arial', 'B', 7);
                $pdf->Write(5, 'CLIENTE: ');
                $pdf->SetFont('Arial', '', 7);
                $pdf->Write(5, utf8_decode(strtoupper($persona->nombre)));
                $pdf->Ln(5);

                // DOC en negrita + dato normal
                $pdf->SetFont('Arial', 'B', 7);
                $pdf->Write(5, 'DOC: ');
                $pdf->SetFont('Arial', '', 7);
                $pdf->Write(5, utf8_decode(strtoupper($persona->num_documento)));
                $pdf->Ln(5);

                $pdf->SetFont('Arial', 'B', 7);
                $pdf->Write(5, 'TELEFONO: ');
                $pdf->SetFont('Arial', '', 7);
                $telefono = !empty($persona->telefono) ? $persona->telefono : '0';
                $pdf->Write(5, utf8_decode(strtoupper($telefono)));
                $pdf->Ln(5);
                $pdf->Cell(0, 2, '', 'T', 1);
                $pdf->SetFont('Arial', 'B', 8);
                $pdf->Cell(15, 5, 'Cant', 0, 0, 'L');
                $pdf->Cell(40, 5, 'Producto', 0, 1, 'L');
                $pdf->SetFont('Arial', '', 8);

                $total = 0;

                foreach ($venta->detalles as $detalle) {

                    // ---------------------------
                    // LÍNEA 1: Cantidad + Unidad | Producto + Código
                    // ---------------------------

                    // 1. Definir la etiqueta correcta (Unidad, Doc, Caja)
                    $modo = strtolower($detalle->modo_venta);
                    $etiqueta = 'Unidad'; // Valor por defecto

                    if ($modo === 'caja') {
                        $etiqueta = 'Caja';
                    } elseif ($modo === 'docena') {
                        $etiqueta = 'Doc';
                    }

                    // Concatenamos: "3 Doc" o "5 Unidad"
                    $cantidadTexto = $detalle->cantidad . ' ' . $etiqueta;

                    $pdf->SetFont('Arial', 'B', 8);
                    // Usamos ancho 15
                    $pdf->Cell(15, 5, utf8_decode($cantidadTexto), 0, 0, 'L');

                    // Preparar nombre y código
                    $nombre = strtoupper(substr($detalle->producto->nombre, 0, 28)); // Ajustado a 28 caracteres
                    $codigo = strtoupper($detalle->producto->codigo);

                    // Guardar posición
                    $x = $pdf->GetX();
                    $y = $pdf->GetY();

                    // Imprimir nombre en celda de 40
                    $pdf->SetFont('Arial', '', 8);
                    $pdf->Cell(40, 5, utf8_decode($nombre), 0, 0, 'L');

                    // Posicionar para escribir el código al final del nombre
                    $pdf->SetXY($x + $pdf->GetStringWidth($nombre . ' '), $y);

                    // Código en negrita
                    $pdf->SetFont('Arial', 'B', 8);
                    $pdf->Write(5, utf8_decode($codigo));

                    // Saltar línea
                    $pdf->Ln(5);
                }

                $pdf->Cell(0, 2, '', 'T', 1);
                $pdf->SetFont('Arial', 'I', 8);

                // Enviar el archivo PDF al navegador
                return response($pdf->Output('S'), 200)
                    ->header('Content-Type', 'application/pdf')
                    ->header('Content-Disposition', 'inline; filename="recibo_rollo.pdf"');
            } else {
                return response()->json(['error' => 'NO HAY DETALLES PARA ESTA VENTA'], 404);
            }
        } catch (\Exception $e) {
            \Log::error('Error al imprimir el recibo en rollo: ' . $e->getMessage());
            return response()->json(['error' => 'OCURRIÓ UN ERROR AL IMPRIMIR EL RECIBO EN ROLLO'], 500);
        }
    }

    public function imprimirRemisionCarta($id)
    {
        try {
            $venta = Venta::with('detalles.producto')->find($id);
            if (!$venta) {
                return response()->json(['error' => 'NO SE ENCONTRÓ LA VENTA'], 500);
            }

            $persona = Persona::find($venta->idcliente);
            if (!$persona) {
                return response()->json(['error' => 'NO SE ENCONTRÓ EL CLIENTE'], 500);
            }

            $empresa = $this->empresaDocumentoVenta($venta);
            if (!$empresa) {
                return response()->json(['error' => 'NO SE ENCONTRÓ LA EMPRESA'], 404);
            }

            if ($venta->detalles->isNotEmpty()) {
                $pdf = new FPDF('P', 'mm', [139.7, 215.9]); // MEDIA CARTA
                $pdf->SetMargins(10, 10, 10);
                $pdf->SetAutoPageBreak(true, 15);
                $pdf->AddPage();

                // ================= MEDIDAS =================
                $pageWidth = $pdf->GetPageWidth();
                $margin = 10;
                $usableWidth = $pageWidth - ($margin * 2);

                // ================= LÍNEA SUPERIOR DECORATIVA =================
                $pdf->SetDrawColor(0, 0, 0);
                $pdf->SetLineWidth(0.8);
                $pdf->Line($margin, 8, $pageWidth - $margin, 8);

                // ================= LOGO =================
                $logoPath = public_path('img/logoPrincipal.png');
                $logoWidth = 20;
                if (file_exists($logoPath)) {
                    $pdf->Image($logoPath, $margin, 10, $logoWidth);
                }

                // ================= DATOS EMPRESA =================
                $pdf->SetXY($margin, 12);
                $pdf->SetFont('Arial', 'B', 12);
                $pdf->Cell($usableWidth, 5, utf8_decode('NOTA DE REMISIÓN'), 0, 1, 'C');

                $pdf->SetFont('Arial', '', 8);
                $pdf->Cell($usableWidth, 4, utf8_decode('SUCURSAL: Casa Matriz'), 0, 1, 'C');
                $pdf->Cell($usableWidth, 4, utf8_decode('TELÉFONO: ' . $empresa->telefono), 0, 1, 'C');
                $pdf->Cell($usableWidth, 4, utf8_decode('DIRECCIÓN: ' . $empresa->direccion), 0, 1, 'C');

                // ================= FECHA, HORA Y N° =================
                $fecha = date('d/m/Y', strtotime($venta->created_at));
                $hora = date('H:i:s', strtotime($venta->created_at));

                $posY_Fila = 32;
                $pdf->SetY($posY_Fila);

                $pdf->SetDrawColor(150, 150, 150);
                $pdf->SetLineWidth(0.3);
                $pdf->Line($margin, $posY_Fila, $pageWidth - $margin, $posY_Fila);
                $pdf->Line($margin, $posY_Fila + 7, $pageWidth - $margin, $posY_Fila + 7);

                $anchoCol = $usableWidth / 3;

                // 1. FECHA
                $pdf->SetXY($margin, $posY_Fila + 1.5);
                $pdf->SetFont('Arial', 'B', 8);
                $pdf->Cell(12, 4, 'FECHA:', 0, 0, 'L');
                $pdf->SetFont('Arial', '', 8);
                $pdf->Cell($anchoCol - 12, 4, $fecha, 0, 0, 'L');

                // 2. HORA
                $pdf->SetXY($margin + $anchoCol, $posY_Fila + 1.5);
                $pdf->SetFont('Arial', 'B', 8);
                $pdf->Cell(12, 4, 'HORA:', 0, 0, 'L');
                $pdf->SetFont('Arial', '', 8);
                $pdf->Cell($anchoCol - 12, 4, $hora, 0, 0, 'L');

                // 3. NÚMERO
                $pdf->SetXY($margin + ($anchoCol * 2), $posY_Fila + 1.5);
                $pdf->SetFont('Arial', 'B', 8);
                $pdf->Cell(20, 4, utf8_decode('N° COMPR:'), 0, 0, 'L');
                $pdf->SetFont('Arial', 'B', 10);
                $pdf->Cell($anchoCol - 20, 4, $venta->num_comprobante, 0, 1, 'R');

                // ================= DATOS DEL CLIENTE =================
                $posY_Cliente = 44;
                $pdf->SetY($posY_Cliente);

                $pdf->SetFillColor(245, 245, 245);
                $pdf->SetDrawColor(100, 100, 100);
                $pdf->SetLineWidth(0.3);
                $pdf->Rect($margin, $posY_Cliente, $usableWidth, 12, 'FD');

                $pdf->SetXY($margin + 2, $posY_Cliente + 1.5);
                $pdf->SetFont('Arial', 'B', 8);
                $pdf->Cell(16, 4, 'CLIENTE:', 0, 0, 'L');
                $pdf->SetFont('Arial', '', 8);
                $pdf->Cell(0, 4, utf8_decode(strtoupper($persona->nombre)), 0, 1, 'L');

                $pdf->SetX($margin + 2);
                $pdf->SetFont('Arial', 'B', 8);
                $pdf->Cell(16, 4, utf8_decode('TELÉFONO:'), 0, 0, 'L');
                $pdf->SetFont('Arial', '', 8);
                $pdf->Cell(0, 4, (!empty($persona->telefono)) ? $persona->telefono : 'S/N', 0, 1, 'L');

                $pdf->Ln(6);

                // ================= TABLA DE PRODUCTOS =================
                $w_cant = 15;
                $w_cod = 20;
                $w_nom = $usableWidth - ($w_cant + $w_cod + 15);
                $w_caja = 15;

                $pdf->SetFont('Arial', 'B', 8);
                $pdf->SetFillColor(230, 230, 230);
                $pdf->SetDrawColor(100, 100, 100);

                $pdf->Cell($w_cant, 7, 'Cant', 1, 0, 'C', true);
                $pdf->Cell($w_cod, 7, utf8_decode('Cód'), 1, 0, 'C', true);
                $pdf->Cell($w_nom, 7, 'Producto', 1, 0, 'C', true);
                $pdf->Cell($w_caja, 7, 'U/Caja', 1, 1, 'C', true);

                // ================= CONTENIDO =================
                $pdf->SetFont('Arial', '', 7.5);
                $pdf->SetDrawColor(180, 180, 180);

                $totalCajas = 0;
                $totalDocenas = 0; // <--- NUEVO CONTADOR
                $totalUnidades = 0;
                $fill = false;

                foreach ($venta->detalles as $detalle) {
                    $modo = strtolower($detalle->modo_venta ?? 'unidad'); // Normalizamos

                    // --- INICIO DE LÓGICA MODIFICADA ---
                    if ($modo === 'caja') {
                        $cantXCaja = $detalle->producto->unidad_envase; // Cantidad del envase
                        $totalCajas += $detalle->cantidad;
                        $abreviacion = 'CJS';
                    } elseif ($modo === 'docena') {
                        $cantXCaja = 12; // La docena siempre son 12
                        $totalDocenas += $detalle->cantidad;
                        $abreviacion = 'DOC';
                    } else {
                        $cantXCaja = '-';
                        $totalUnidades += $detalle->cantidad;
                        $abreviacion = 'UND';
                    }
                    // --- FIN DE LÓGICA MODIFICADA ---

                    $cantidadTexto = strtoupper($detalle->cantidad . ' ' . $abreviacion);

                    $codigo = strtoupper($detalle->producto->codigo);
                    $nombre = strtoupper($detalle->producto->nombre);

                    // Nota: Asegúrate de tener la función cortarTexto en tu clase o trait
                    if (method_exists($this, 'cortarTexto')) {
                        $nombre = $this->cortarTexto($pdf, utf8_decode($nombre), $w_nom - 2);
                    } else {
                        $nombre = mb_strimwidth(utf8_decode($nombre), 0, 35, '...');
                    }

                    if ($fill) {
                        $pdf->SetFillColor(250, 250, 250);
                    } else {
                        $pdf->SetFillColor(255, 255, 255);
                    }

                    $pdf->Cell($w_cant, 6, $cantidadTexto, 1, 0, 'C', $fill);

                    $pdf->SetFont('Arial', 'B', 7.5);
                    $pdf->Cell($w_cod, 6, utf8_decode($codigo), 1, 0, 'C', $fill);

                    $pdf->SetFont('Arial', '', 7.5);
                    $pdf->Cell($w_nom, 6, utf8_decode($nombre), 1, 0, 'L', $fill);
                    $pdf->Cell($w_caja, 6, $cantXCaja, 1, 1, 'C', $fill);

                    $fill = !$fill;
                }

                // ================= TOTALES (RESUMEN) =================
                $pdf->Ln(2);

                $pdf->SetFont('Arial', 'B', 9);
                $pdf->SetFillColor(240, 240, 240);
                $pdf->SetDrawColor(100, 100, 100);

                $anchoTotales = 80;
                $xStart = $pageWidth - $margin - $anchoTotales;

                // 1. Cajas
                if ($totalCajas > 0) {
                    $pdf->SetX($xStart);
                    $pdf->Cell($anchoTotales, 6, "TOTAL CAJAS: " . $totalCajas, 1, 1, 'R', true);
                }

                // 2. Docenas (Nuevo)
                if ($totalDocenas > 0) {
                    $pdf->SetX($xStart);
                    $pdf->Cell($anchoTotales, 6, "TOTAL DOCENAS: " . $totalDocenas, 1, 1, 'R', true);
                }

                // 3. Unidades
                if ($totalUnidades > 0) {
                    $pdf->SetX($xStart);
                    $pdf->Cell($anchoTotales, 6, "TOTAL UNIDADES SUELTAS: " . $totalUnidades, 1, 1, 'R', true);
                }

                // ================= PIE DE PÁGINA =================
                $pdf->Ln(5);
                $pdf->SetDrawColor(100, 100, 100);
                $pdf->Line($margin, $pdf->GetY(), $pageWidth - $margin, $pdf->GetY());

                $pdf->Ln(2);
                $pdf->SetFont('Arial', 'I', 7);
                $pdf->SetTextColor(80, 80, 80);
                $pdf->Cell(0, 4, utf8_decode('Documento de Remisión - Control Interno'), 0, 1, 'C');

                $nombreLimpio = preg_replace('/[^A-Za-z0-9\-]/', '_', $persona->nombre);
                $nombreArchivo = 'remision_carta_' . $nombreLimpio . '_' . $id . '.pdf';

                // Enviar el PDF directamente al navegador
                return response($pdf->Output('S')) // 'S' genera PDF en memoria
                    ->header('Content-Type', 'application/pdf')
                    ->header('Content-Disposition', 'inline; filename="' . $nombreArchivo . '"');

            } else {
                return response()->json(['error' => 'NO HAY DETALLES PARA ESTA VENTA'], 404);
            }
        } catch (\Exception $e) {
            \Log::error('Error al imprimir el recibo en carta: ' . $e->getMessage());
            return response()->json([
                'error' => 'OCURRIÓ UN ERROR AL IMPRIMIR EL RECIBO EN CARTA',
                'detalle' => $e->getMessage(),
                'linea' => $e->getLine(),
                'archivo' => $e->getFile()
            ], 500);
        }
    }

    public function selectRoles(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');
        $roles = Rol::where('condicion', '=', '1')
            ->select('id', 'nombre')->orderBy('nombre', 'asc')->get();
        return ['roles' => $roles];
    }

    private function cortarTexto($pdf, $texto, $anchoMax)
    {
        if ($pdf->GetStringWidth($texto) <= $anchoMax) {
            return $texto;
        }

        while ($pdf->GetStringWidth($texto . '...') > $anchoMax) {
            $texto = mb_substr($texto, 0, -1);
        }

        return $texto . '...';
    }

    public function reporteVentasDiarias(Request $request)
    {
        $request->validate([
            'fecha' => 'required|date',
        ]);

        $idUsuario = $request->input('idUsuario');

        $query = DetalleVenta::join('ventas', 'detalle_ventas.idventa', '=', 'ventas.id')
            ->join('articulos', 'detalle_ventas.idarticulo', '=', 'articulos.id')
            ->join('users', 'ventas.idusuario', '=', 'users.id')
            ->select(
                'ventas.id',

                'ventas.num_comprobante',
                DB::raw('GROUP_CONCAT(DISTINCT articulos.nombre SEPARATOR ", ") as articulo'),
                DB::raw('SUM(detalle_ventas.cantidad) as cantidad'),
                DB::raw('SUM(detalle_ventas.precio * detalle_ventas.cantidad) as total'),
                DB::raw('MAX(detalle_ventas.precio) as precio')
            )
            ->whereDate('ventas.created_at', $request->input('fecha'))
            ->groupBy('ventas.id', 'ventas.num_comprobante');

        if ($request->has('idCategoria') && $request->input('idCategoria') !== 'all') {
            $query->where('articulos.idcategoria', $request->input('idCategoria'));
        }

        if ($idUsuario !== 'all') {
            $query->where('ventas.idusuario', $idUsuario);
        }

        $ventas = $query->get();

        if ($ventas->isEmpty()) {
            return response()->json(['mensaje' => 'Ninguna Venta Realizada en la Fecha Indicada']);
        }

        return response()->json(['ventas' => $ventas]);
    }
    public function selectUsuarios()
    {
        $usuario = \Auth::user();

        $esControlSistema = $usuario &&
            $usuario->usuario === 'controlsistema';

        $query = User::select('id', 'usuario');

        if (!$esControlSistema) {
            $query->where('usuario', '!=', 'controlsistema');
        }

        $usuarios = $query->get();

        return response()->json(['usuarios' => $usuarios]);
    }

    public function topVendedores(Request $request)
    {
        $fechaInicio = $request->input('fecha_inicio');
        $fechaFin = $request->input('fecha_fin');

        $usuario = \Auth::user();

        $query = Venta::join('personas', 'ventas.idusuario', '=', 'personas.id')
            ->select(
                'ventas.idusuario',
                'personas.nombre as nombreUsuario',
                DB::raw('COUNT(*) as cantidadVentas'),
                DB::raw('SUM(ventas.total) as totalVentas')
            )
            ->whereBetween('ventas.fecha_hora', [$fechaInicio, $fechaFin]);

        // ✅ Si el usuario no tiene rol 4, filtrar por su sucursal
        if ($usuario->idrol != 4) {
            $query->where('ventas.idsucursal', $usuario->idsucursal);
        }

        $topVendedores = $query
            ->groupBy('ventas.idusuario', 'personas.nombre')
            ->orderByDesc('cantidadVentas')
            ->limit(10)
            ->get();

        return response()->json(['topVendedores' => $topVendedores]);
    }

    public function topClientes(Request $request)
    {
        $fechaInicio = $request->input('fecha_inicio');
        $fechaFin = $request->input('fecha_fin');

        $usuario = \Auth::user();

        $query = Venta::join('personas', 'ventas.idcliente', '=', 'personas.id')
            ->select(
                'ventas.idcliente',
                'personas.nombre as nombreCliente',
                DB::raw('COUNT(*) as cantidadCompras'),
                DB::raw('SUM(ventas.total) as totalGastado')
            )
            ->whereBetween('ventas.fecha_hora', [$fechaInicio, $fechaFin]);

        // ✅ Si el usuario no es rol 4, filtrar por su sucursal
        if ($usuario->idrol != 4) {
            $query->where('ventas.idsucursal', $usuario->idsucursal);
        }

        $topClientes = $query
            ->groupBy('ventas.idcliente', 'personas.nombre')
            ->orderByDesc('cantidadCompras')
            ->limit(10)
            ->get();

        return response()->json(['topClientes' => $topClientes]);
    }


    public function topProductos(Request $request)
    {
        $fechaInicio = $request->input('fecha_inicio');
        $fechaFin = $request->input('fecha_fin');

        $usuario = \Auth::user();

        $query = DetalleVenta::join('articulos', 'detalle_ventas.idarticulo', '=', 'articulos.id')
            ->join('ventas', 'detalle_ventas.idventa', '=', 'ventas.id')
            ->select(
                'detalle_ventas.idarticulo',
                'articulos.nombre as nombreArticulo',
                DB::raw('SUM(detalle_ventas.cantidad) as cantidadTotal'),
                DB::raw('COUNT(*) as vecesVendido')
            )
            ->whereBetween('ventas.fecha_hora', [$fechaInicio, $fechaFin]);

        // ✅ Filtrar por sucursal si el usuario no es rol 4
        if ($usuario->idrol != 4) {
            $query->where('ventas.idsucursal', $usuario->idsucursal);
        }

        $topProductos = $query
            ->groupBy('detalle_ventas.idarticulo', 'articulos.nombre')
            ->orderByDesc('cantidadTotal')
            ->limit(10)
            ->get();

        return response()->json(['topProductos' => $topProductos]);
    }

    // Conserva el contrato JSON de FacturaController@obtenerUltimoNumero.
    public function obtenerUltimoNumeroFactura(Request $request)
    {
        list($sucursal, $empresa, $punto) = $this->contextoOperativo(Auth::user());
        $ultimo = \App\Services\CorrelativoFacturaVenta::ultimo($sucursal, $empresa);
        return response()->json(['ultimoNumero' => $ultimo, 'siguienteNumero' => $ultimo + 1]);
    }

    public function obtenerUltimoComprobante(Request $request)
    {
        $ultimo = Venta::where('idsucursal', Auth::user()->idsucursal)
            ->where('tipo_comprobante', 'RESIVO')
            ->max(DB::raw('CAST(num_comprobante AS UNSIGNED)'));
        return response()->json(['last_comprobante' => (int) $ultimo]);
    }


    private function crearCreditoVenta($venta, $request)
    {
        $creditoventa = new CreditoVenta();
        $creditoventa->idventa = $venta->id;
        $creditoventa->idcliente = $request->idcliente;
        $creditoventa->numero_cuotas = $request->numero_cuotasCredito;
        $creditoventa->tiempo_dias_cuota = $request->tiempo_dias_cuotaCredito;
        $creditoventa->total = $request->totalCredito;
        $creditoventa->estado = $request->estadoCredito;

        $primerCuotaNoPagada = null;
        /*
        foreach ($request->cuotaspago as $cuota) {
            if ($cuota['estado'] !== 'Pagado') {
                $primerCuotaNoPagada = $cuota;
                break;
            }
        }
        $creditoventa->proximo_pago = $primerCuotaNoPagada['fecha_pago'];*/

        $creditoventa->save();

        return $creditoventa;
    }
    public function obtenerCuotas(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $id = $request->id;

        $cuotas = DB::table('cuotas_credito')
            ->where('idcredito', $id)
            ->orderBy('numero_cuota', 'asc')
            ->get();

        return ['cuotas' => $cuotas];
    }


    private function registrarCuotasCredito($creditoventa, $cuotas)
    {
        $numeroCuota = 1; // Inicializamos el número de cuota en 1

        foreach ($cuotas as $detalle) {
            $cuota = new CuotasCredito();
            $cuota->idcredito = $creditoventa->id;
            if ($detalle['estado'] == "Pagado") {
                $cuota->idcobrador = \Auth::user()->id;
                $cuota->fecha_cancelado = $detalle['fecha_cancelado']; // Podrías ajustar esto según tus necesidades

            } else {
                $cuota->idcobrador = null;
                $cuota->fecha_cancelado = null; // Podrías ajustar esto según tus necesidades


            }

            $cuota->numero_cuota = $numeroCuota++; // Asignamos el número de cuota y luego incrementamos
            $cuota->fecha_pago = $detalle['fecha_pago'];
            $cuota->precio_cuota = $detalle['precio_cuota'];
            $cuota->saldo_restante = $detalle['saldo_restante'];
            $cuota->estado = $detalle['estado'];
            $cuota->save();
        }
    }

    public function ventaSelecionada($id)
    {
        // Encuentra la venta
        $venta = Venta::find($id);

        if (!$venta) {
            return response()->json(['message' => 'Venta no encontrada'], 404);
        }

        // 🔹 Obtener los detalles de esa venta
        $detalles = \App\DetalleVenta::where('idventa', $id)->get();

        // 🔸 Calcular el monto total de descuentos (en Bs)
        $totalDescuentoDetalles = 0;

        foreach ($detalles as $detalle) {
            $precioUnitario = (float) $detalle->precio;
            $cantidad = (float) $detalle->cantidad;
            $descuentoPorcentaje = (float) $detalle->descuento; // está en %

            // 💰 Convertir a monto real
            $montoDescuento = $precioUnitario * $cantidad * ($descuentoPorcentaje / 100);
            $totalDescuentoDetalles += $montoDescuento;
        }

        // 🔹 Descuento total real: el registrado menos lo calculado por detalle
        $descuentoFinal = (float) $venta->descuento_total - $totalDescuentoDetalles;
        if ($descuentoFinal < 0)
            $descuentoFinal = 0;

        // 🔹 Devolver la respuesta
        return response()->json([
            'id' => $venta->id,
            'num_comprobante' => $venta->num_comprobante,
            'total' => $venta->total,
            'descuento' => number_format($descuentoFinal, 2, '.', ''),
        ]);
    }


    /*public function cerrarVenta(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        try {
            DB::beginTransaction();

            $venta = Venta::findOrFail($request->id);
            $venta->idtipo_pago = $request->idtipo_pago;
            $venta->estado = $request->estado;

            // Buscar la caja asociada a la venta
            $ultimaCaja = Caja::find($venta->idcaja);

            if ($ultimaCaja) {
                // Actualizar las ventas y el saldo de la caja dependiendo del tipo de pago
                if ($venta->idtipo_pago == 1) {
                    $ultimaCaja->ventasContado += $venta->total;
                    $ultimaCaja->saldoCaja += $venta->total;
                    $ultimaCaja->saldototalventas += $venta->total;
                } elseif ($venta->idtipo_pago == 7) {
                    $ultimaCaja->ventasQR += $venta->total;
                    $ultimaCaja->saldototalventas += $venta->total;
                } elseif ($venta->idtipo_pago == 2) {
                    $ultimaCaja->ventasTarjeta += $venta->total;
                    $ultimaCaja->saldototalventas += $venta->total;
                }

                // Guardar la caja
                $ultimaCaja->save();
            } else {
                return response()->json([
                    'id' => -1,
                    'error' => 'No se encontró la caja asociada a esta venta'
                ]);
            }

            $venta->save();

            DB::commit();

            return response()->json(['id' => $venta->id]);

        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'id' => -1,
                'error' => 'Ha ocurrido un error al cerrar la venta'
            ]);
        }
    }*/

    public function cerrarVenta(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        try {
            DB::beginTransaction();

            $venta = Venta::findOrFail($request->id);
            $usuario = User::where('id', Auth::id())->lockForUpdate()->firstOrFail();
            $usuario = \App\Services\ContextoVentaTemporal::aplicarSolicitud($usuario, $request);
            Auth::setUser($usuario);
            list($sucursal, $empresa, $punto) = $this->contextoOperativo($usuario, $venta->tipo_comprobante === 'FACTURA');
            $this->validarVentaEnContexto($venta, $usuario, $sucursal, $empresa, $punto);
            if ($venta->tipo_comprobante === 'FACTURA' &&
                (in_array((int) $venta->estado, [4, 7], true) || ReintentosFacturaSiat::ultimo($venta->id))) {
                abort(409, 'Use Facturar nuevamente. El pago y los datos de la venta original no deben modificarse.');
            }
            $estadoAnterior = $venta->estado;
            $venta->idtipo_pago = $request->idtipo_pago;

            // Si es venta a crédito (idtipo_venta = 2) dejar estado en 2
            if ($venta->idtipo_venta == 2) {
                $venta->estado = 2;
            } else {
                $venta->estado = $request->estado;
            }

            // Obtener tipo_comprobante de la venta
            $tipo_comprobante = $venta->tipo_comprobante;
            $idtipo_venta = $venta->idtipo_venta;

            $user = \Auth::user();
            $ultimaCaja = null;

            // ======================
            //   DETALLES DE VENTA
            // ======================
            $detallesVenta = DetalleVenta::where('idventa', $venta->id)->get();
            $pares = $venta->tipo_comprobante === 'FACTURA'
                ? \App\Services\CategoriaSiatCatalogo::homologacionesFactura($detallesVenta->pluck('idarticulo')->all())
                : collect();

            //$idsucursal = $venta->usuario->sucursal->id;
            /*$almacen = Almacen::where('sucursal', $idsucursal)
                ->where('id', '<>', 1) // excluir almacén id=1
                ->first();

            if (!$almacen) {
                return response()->json([
                    'id' => -1,
                    'error' => 'No existe un almacén válido para la sucursal asociada al usuario de la venta'
                ]);
            }

            $idalmacen = $almacen->id;*/

            $venta->save();

            // ======================
            //   AGRUPAR DETALLES
            // ======================
            $detallesAgrupados = $detallesVenta->groupBy('idarticulo')->map(function ($grupo) use ($pares) {
                $detalleEjemplo = $grupo->first();

                $articulo = Articulo::where('id', $detalleEjemplo->idarticulo)->first();

                if ($articulo) {
                    $par = $pares->get($articulo->id);
                    $actividadEconomica = $par ? $par->actividadEconomica : null;
                    $codigoProductoSin = $par ? $par->codigoProductoSin : null;
                    $codigo = $articulo->codigo;
                    $nombre = $articulo->nombre;
                    $precio_venta = $detalleEjemplo->precio;
                    $unidadMedida = Medida::where('id', $articulo->idmedida)->value('codigoClasificador');
                } else {
                    $actividadEconomica = null;
                    $codigoProductoSin = null;
                    $codigo = null;
                    $nombre = null;
                    $precio_venta = null;
                    $unidadMedida = null;
                }

                $cantidadTotal = $grupo->sum('cantidad');
                $descuentoTotal = $grupo->sum('descuento');

                return [
                    'actividadEconomica' => $actividadEconomica,
                    'codigoProductoSin' => $codigoProductoSin,
                    'codigo' => $codigo,
                    'nombre' => $nombre,
                    'cantidad' => $cantidadTotal,
                    'precio_venta' => $precio_venta,
                    'montoDescuento' => $descuentoTotal,
                    'unidadMedida' => $unidadMedida
                ];
            });

            DB::commit();

            return response()->json([
                'id' => $venta->id,
                'tipo_comprobante' => $tipo_comprobante,
                'idtipo_venta' => $idtipo_venta,
                'detalles' => $detallesAgrupados->values()
            ]);

        } catch (\Throwable $e) {
            DB::rollBack();
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
            }
            return response()->json([
                'id' => -1,
                'error' => 'Ha ocurrido un error al cerrar la venta: ' . $e->getMessage()
            ]);
        }
    }

    public function autorizarDescuento(Request $request)
    {

        $autorizacion = Autorizaciondescuento::updateOrCreate(
            ['idusuario' => $request->idusuario],
            ['puede_descontar' => $request->puede_descontar]
        );

        return response()->json([
            'message' => 'Autorización actualizada correctamente.',
            'autorizacion' => $autorizacion
        ]);
    }

    public function verificarDescuento()
    {
        $usuarioId = \Auth::user()->id;

        $autorizacion = Autorizaciondescuento::where('idusuario', $usuarioId)->first();

        return response()->json([
            'puedeDescontar' => $autorizacion ? (bool) $autorizacion->puede_descontar : false
        ]);
    }

    private function actualizarDescuentoUsuarioLogueado()
    {
        $usuarioId = \Auth::user()->id;
        $autorizacionDescuento = Autorizaciondescuento::where('idusuario', $usuarioId)->first(); // Buscar la autorización

        // Si el usuario tiene autorización para descontar, desactivarlo
        if ($autorizacionDescuento && $autorizacionDescuento->puede_descontar) {
            $autorizacionDescuento->puede_descontar = 0; // Cambiar el valor a 0
            $autorizacionDescuento->save(); // Guardar los cambios
        }
    }

    public function actualizarEstado(Request $request)
    {
        $venta = Venta::find($request->idventa);

        if ($venta) {
            if ((int) $venta->idsucursal !== (int) Auth::user()->idsucursal ||
                ((int) Auth::user()->idrol === 2 && (int) $venta->idusuario !== (int) Auth::id())) {
                abort(409, 'Cambió la sucursal de la sesión. La venta no se modificó.');
            }
            if (Factura::where('idventa', $venta->id)->exists()) {
                abort(409, 'La venta ya tiene una factura registrada.');
            }
            // Si es venta a crédito (idtipo_venta = 2) → estado 6
            if ($venta->idtipo_venta == 2) {
                $venta->estado = 7;
            }
            // Si es contado (idtipo_venta = 1) → el estado que viene en el request
            else if ($venta->idtipo_venta == 1) {
                $venta->estado = $request->nuevoEstado;
            }

            $venta->save();
            return response()->json(['message' => 'Estado actualizado'], 200);
        }

        return response()->json(['message' => 'Venta no encontrada'], 404);
    }

    public function consultaPuntoVenta(Request $request)
    {
        $usuario = Auth::user();
        list($sucursal, $empresa, $punto) = $this->contextoOperativo($usuario, true);
        $firma = $this->firmaContextoVenta($usuario, $sucursal, $empresa, $punto);

        $res = CodigosSiatVenta::conBloqueo($empresa, $sucursal, $punto, function () use ($empresa, $sucursal, $punto, $firma) {
            $datos = CodigosSiatVenta::cuisBloqueado($empresa, $sucursal, $punto, $firma);
            $siat = new SiatController();
            return $siat->consultaPuntoVenta($empresa->nit, $empresa->token_siat,
                $sucursal->codigoSucursal, $punto->codigoPuntoVenta, $datos['cuis']);
        });

        $respuesta = $res->RespuestaConsultaPuntoVenta ?? null;
        if (!$respuesta || empty($respuesta->transaccion)) {
            abort(502, 'No se pudo consultar los puntos de venta del NIT seleccionado.');
        }

        return response()->json([
            'mensaje' => $res,
            'codSucursal' => $sucursal->codigoSucursal,
            'nombreSucursal' => $sucursal->nombre,
            'nit2' => (string) $empresa->nit
        ]);
    }

    public function sincronizarListaProductosServicios(\Illuminate\Http\Request $request)
    {
        $empresa = \App\Services\CategoriaSiatCatalogo::empresaSolicitada($request);

        return response()->json(
            \App\Services\CategoriaSiatCatalogo::productos($empresa)
        );
    }
    public function obtenerVenta($idventa)
    {
        $usuario = Auth::user();
        list($sucursal, $empresa, $punto) = $this->contextoOperativo($usuario, true);
        $venta = Venta::findOrFail((int) $idventa);
        $this->validarVentaEnContexto($venta, $usuario, $sucursal, $empresa, $punto);
        return response()->json([
            'venta' => $venta,
            'codigoSucursal' => $sucursal->codigoSucursal,
            'codigoPuntoVenta' => $punto->codigoPuntoVenta,
            'nit' => $empresa->nit,
            'razonSocial' => $empresa->razonSocial,
            'telefono' => $empresa->telefono,
            'municipio' => $sucursal->departamento,
            'direccion' => $sucursal->direccion,
        ]);
    }


    public function generarReporteCreditoPDF($clienteId)
    {
        try {

            // Cliente
            $cliente = Persona::findOrFail($clienteId);

            // Empresa
            $empresa = Empresa::first();
            if (!$empresa) {
                return response()->json(['error' => 'NO SE ENCONTRÓ LA EMPRESA'], 404);
            }

            $movimientos = [];
            $inicio = request('inicio');
            $fin = request('fin');

            $filtrarFechas = $inicio && $fin;

            /* ------------------------------------------------------
            1. VENTAS AL CONTADO
            ------------------------------------------------------ */
            $ventasContado = Venta::where('idcliente', $clienteId)
                ->where('idtipo_venta', 1)
                ->where('estado', '!=', '0') // crédito
                ->when($filtrarFechas, function ($q) use ($inicio, $fin) {
                    $q->whereBetween('fecha_hora', [
                        Carbon::parse($inicio)->startOfDay(),
                        Carbon::parse($fin)->endOfDay()
                    ]);
                })
                ->orderBy('fecha_hora', 'asc')
                ->get();

            foreach ($ventasContado as $venta) {
                $tipoPago = $venta->idtipo_pago == 1 ? "EFECTIVO" : "BANCO";

                $movimientos[] = [
                    'fecha' => Carbon::parse($venta->fecha_hora)->format('Y-m-d H:i:s'),
                    'tipo' => 'VENTAS',
                    'descripcion' => "CLIENTES\n AL CONTADO - {$tipoPago}",
                    'num_comprobante' => $venta->num_comprobante,
                    'cuenta' => '',
                    'banco' => '',
                    'importe' => $venta->total,
                    'saldo' => 0,
                    'color' => null
                ];
            }

            /* ------------------------------------------------------
            2. VENTAS A CRÉDITO
            ------------------------------------------------------ */
            $ventasCredito = Venta::where('idcliente', $clienteId)
                ->where('idtipo_venta', 2)
                ->where('estado', '!=', '0') // crédito
                ->when($filtrarFechas, function ($q) use ($inicio, $fin) {
                    $q->whereBetween('fecha_hora', [
                        Carbon::parse($inicio)->startOfDay(),
                        Carbon::parse($fin)->endOfDay()
                    ]);
                })
                ->orderBy('fecha_hora', 'asc')
                ->get();


            foreach ($ventasCredito as $venta) {
                $fechaVenta = Carbon::parse($venta->fecha_hora)->subSecond();

                // 🔥 Buscar si esta venta tiene descuento de liquidación
                $cuotaLiquidacion = DB::table('cuotas_credito')
                    ->where('idcredito', $venta->id)
                    ->where('idtipo_pago', 5)
                    ->where('descuento', '>', 0)
                    ->first();

                $descuentoLiquidacion = $cuotaLiquidacion ? (float) $cuotaLiquidacion->descuento : 0;
                $montoOriginalVenta = (float) $venta->total + $descuentoLiquidacion;

                $movimientos[] = [
                    'fecha' => $fechaVenta->format('Y-m-d H:i:s'),
                    'tipo' => 'VENTAS',
                    'descripcion' => "CLIENTES\nCRÉDITO",
                    'num_comprobante' => $venta->num_comprobante,
                    'cuenta' => '',
                    'banco' => '',
                    'importe' => $montoOriginalVenta,
                    'saldo' => $montoOriginalVenta,
                    'color' => null,
                    // 🔥 NUEVO: Agregar info de liquidación si existe
                    'descuento_liquidacion' => $descuentoLiquidacion,
                    'monto_original_liquidacion' => $descuentoLiquidacion > 0 ? $montoOriginalVenta : null
                ];

                // Sus cuotas
                $cuotas = DB::table('cuotas_credito')
                    ->where('idcredito', $venta->id)
                    ->when($filtrarFechas, function ($q) use ($inicio, $fin) {
                        $q->whereBetween('fecha_pago', [
                            Carbon::parse($inicio)->startOfDay(),
                            Carbon::parse($fin)->endOfDay()
                        ]);
                    })
                    ->orderBy('fecha_pago', 'asc')
                    ->get();
                $numeroComprobanteVenta = $venta->num_comprobante;

                foreach ($cuotas as $cuota) {
                    $tipoPago = '';
                    $nombreCuenta = '';
                    $nombreBanco = '';
                    $colorFila = null;

                    if ($cuota->idtipo_pago == 5 && $cuota->descuento > 0) {
                        $movimientos[] = [
                            'fecha' => $cuota->fecha_pago,
                            'tipo' => 'COBRAR',
                            'descripcion' => "CLIENTES\nLIQUIDACIÓN",
                            'num_comprobante' => $numeroComprobanteVenta,
                            'cuenta' => '',
                            'banco' => '',
                            'importe' => $cuota->descuento,
                            'saldo' => $cuota->saldo_restante,
                            'color' => 'yellow'
                        ];
                        continue;
                    }
                    if ($cuota->idtipo_pago == 4) {
                        $transaccion = DB::table('transacciones_cajas')
                            ->where('transaccion', 'like', '%' . $numeroComprobanteVenta . '%')
                            ->orderByDesc('id')
                            ->first();

                        $movimientos[] = [
                            'fecha' => $cuota->fecha_pago,
                            'tipo' => 'PAGO', // 👈 IMPORTANTE
                            'descripcion' => $transaccion
                                ? $transaccion->transaccion
                                : 'PAGO DE GASTO',
                            'num_comprobante' => $numeroComprobanteVenta,
                            'cuenta' => '',
                            'banco' => '',
                            'importe' => abs($cuota->precio_cuota), // 👈 SIEMPRE POSITIVO
                            'saldo' => $cuota->saldo_restante,
                            'color' => null // 👈 NEGRO
                        ];

                        continue;
                    }
                    if ($cuota->idtipo_pago == 1) {
                        $tipoPago = 'EFECTIVO';
                        $cobrador = DB::table('users')->where('id', $cuota->idcobrador)->first();
                        $nombreCuenta = $cobrador ? $cobrador->usuario : 'Desconocido';
                    } elseif ($cuota->idtipo_pago == 7) {
                        $tipoPago = 'BANCO';
                        $banco = DB::table('bancos')->where('id', $cuota->idbanco)->first();

                        if ($banco) {
                            $bancoArray = (array) $banco;

                            $nombreCuenta = trim(
                                ($bancoArray['nombre_cuenta'] ?? '') . '-' .
                                ($bancoArray['numero_cuenta'] ?? '')
                            );

                            if ($nombreCuenta == '-')
                                $nombreCuenta = 'Cuenta no registrada';
                            $nombreBanco = $bancoArray['nombre_banco'] ?? $bancoArray['nombre'] ?? 'Banco desconocido';
                        }
                    }

                    $movimientos[] = [
                        'fecha' => $cuota->fecha_pago,
                        'tipo' => 'COBRAR',
                        'descripcion' => "CLIENTES\n{$tipoPago}",
                        'num_comprobante' => $numeroComprobanteVenta,
                        'cuenta' => $nombreCuenta,
                        'banco' => $nombreBanco,
                        'importe' => $cuota->precio_cuota,
                        'saldo' => $cuota->saldo_restante,
                        'color' => null
                    ];
                }
            }
            // 🔹 Saldos a favor registrados en cuotas_credito (numero_cuota = 0)
            $cuotasSaldoFavor = DB::table('cuotas_credito')
                ->where('idcredito', null)          // No tienen venta asociada
                ->where('numero_cuota', 0)         // Indica que es saldo a favor
                ->where('idcobrador', '!=', null)  // Opcional: filtrar si quieres solo pagos válidos
                ->where('idtipo_pago', '!=', 5)    // No incluir descuentos si quieres solo saldo a favor
                ->where('idcliente', $clienteId)   // Solo para este cliente
                ->get();
            foreach ($cuotasSaldoFavor as $cuota) {
                $movimientos[] = [
                    'fecha' => $cuota->fecha_pago,
                    'tipo' => 'SALDO_FAVOR',
                    'descripcion' => 'SALDO A FAVOR REGISTRADO',
                    'num_comprobante' => '',
                    'cuenta' => '',
                    'banco' => '',
                    'importe' => $cuota->precio_cuota,
                    'saldo' => $cuota->saldo_restante,
                    'color' => 'green',
                    'numero_cuota' => 0,
                    'idcredito' => null,
                ];
            }

            /* ------------------------------------------------------
            ORDENAR TODOS LOS MOVIMIENTOS POR FECHA
            ------------------------------------------------------ */
            usort($movimientos, function ($a, $b) {
                return strtotime($a['fecha']) <=> strtotime($b['fecha']);
            });
            /* ------------------------------------------------------
            TOTAL ACUMULADO POR MOVIMIENTO (ESTADO DE CUENTA REAL)
            ------------------------------------------------------ */
            $totalAcumulado = 0;

            foreach ($movimientos as &$mov) {

                $importe = (float) $mov['importe'];

                // 🔵 VENTAS SUMAN
                if ($mov['tipo'] === 'VENTAS') {
                    $totalAcumulado += $importe;
                }

                // 🔴 COBROS RESTAN
                if ($mov['tipo'] === 'COBRAR') {
                    $totalAcumulado -= abs($importe);
                }

                // 🟠 PAGOS SUMAN (gastos / cargos)
                if ($mov['tipo'] === 'PAGO') {
                    $totalAcumulado += abs($importe);
                }

                // 🔥 TOTAL ACUMULADO REAL
                $mov['total_acumulado'] = round($totalAcumulado, 2);
            }
            unset($mov);

            /* ------------------------------------------------------
            AGRUPACIÓN POR MES
            ------------------------------------------------------ */
            $agrupado = collect($movimientos)
                ->groupBy(function ($item) {
                    return \Carbon\Carbon::parse($item['fecha'])->format('F Y');
                });

            $mesesEs = [
                'January' => 'Enero',
                'February' => 'Febrero',
                'March' => 'Marzo',
                'April' => 'Abril',
                'May' => 'Mayo',
                'June' => 'Junio',
                'July' => 'Julio',
                'August' => 'Agosto',
                'September' => 'Septiembre',
                'October' => 'Octubre',
                'November' => 'Noviembre',
                'December' => 'Diciembre',
            ];

            $movimientos_por_mes = [];
            $saldoAcumulado = 0;
            $saldoAFavor = 0; // 🔥 NUEVO: Track saldo a favor por separado

            foreach ($agrupado as $mesIngles => $items) {
                [$mesEng, $anio] = explode(' ', $mesIngles);
                $mesEsp = $mesesEs[$mesEng] . ' ' . $anio;

                $saldoAnterior = $saldoAcumulado;
                $saldoAFavorAnterior = $saldoAFavor;
                $totalVenta = 0;
                $totalCobros = 0;
                $itemsModificados = [];
                $inicioMes = Carbon::createFromFormat('F Y', $mesIngles)->startOfMonth();
                $finMes = Carbon::createFromFormat('F Y', $mesIngles)->endOfMonth();
                // 🔥 TOTAL VENTAS = SUMA REAL DE LA TABLA ventas.total
                $totalVenta = Venta::where('idcliente', $clienteId)
                    ->where('estado', '!=', '0') // crédito
                    ->whereBetween('fecha_hora', [$inicioMes, $finMes])
                    ->sum('total');

                // 🔥 TOTAL COBROS (opcional, si lo sigues usando)
                $totalCobros = DB::table('ventas as v')
                    ->leftJoin(DB::raw("
                (
                    SELECT cc1.idcredito, cc1.saldo_restante
                    FROM cuotas_credito cc1
                    INNER JOIN (
                        SELECT idcredito, MAX(numero_cuota) AS max_cuota
                        FROM cuotas_credito
                        GROUP BY idcredito
                    ) cc2
                    ON cc2.idcredito = cc1.idcredito AND cc2.max_cuota = cc1.numero_cuota
                ) ult
            "), 'ult.idcredito', '=', 'v.id')
                    ->where('v.idcliente', $clienteId)
                    ->where('v.idtipo_venta', 2)
                    ->where('v.estado', '!=', '0') // crédito
                    ->whereBetween('v.fecha_hora', [$inicioMes, $finMes])
                    ->selectRaw("
                SUM(
                    CASE
                        WHEN ult.idcredito IS NULL THEN v.total
                        WHEN ult.saldo_restante > 0 THEN ult.saldo_restante
                        ELSE 0
                    END
                ) AS total
            ")
                    ->value('total');


                foreach ($items as $i) {
                    $itemMod = $i; // Copia para modificar

                    // 🔥 LIQUIDACIÓN: El descuento se suma a la venta (porque ya fue descontado del total)
                    if (!empty($i['color']) && $i['color'] === 'yellow') {

                        $itemsModificados[] = $itemMod;
                        continue;
                    }
                    if ($i['tipo'] === 'VENTAS' && str_contains($i['descripcion'], 'AL CONTADO')) {
                        $itemsModificados[] = $itemMod;
                        continue;
                    }

                    if ($i['tipo'] === 'VENTAS') {
                        $importeVenta = (float) $i['importe'];

                        // 🔥 Si hay saldo a favor, el importe ya viene con el descuento aplicado
                        // Entonces: monto_original = importe + saldo_favor
                        if ($saldoAFavor > 0) {
                            $descuentoAplicado = min($saldoAFavor, $importeVenta + $saldoAFavor);
                            // El monto original es el importe actual + el saldo a favor que se aplicó
                            $montoOriginal = $importeVenta + $descuentoAplicado;
                            $itemMod['saldo_favor_aplicado'] = $descuentoAplicado;
                            $itemMod['saldo_original'] = $montoOriginal; // 🔥 Monto original = importe + saldo aplicado
                            $saldoAFavor -= $descuentoAplicado;
                            // El importeVenta ya viene con el descuento, no lo modificamos
                        }
                    }

                    if ($i['tipo'] === 'COBRAR') {
                        $cobro = (float) $i['importe'];
                        $saldoRestante = (float) $i['saldo'];



                        // 🔥 Si el saldo restante es negativo, es saldo a favor
                        if ($saldoRestante < 0) {
                            $saldoAFavor = abs($saldoRestante);
                            $itemMod['es_saldo_favor'] = true;
                        }
                    }

                    $itemsModificados[] = $itemMod;
                }

                $saldoMes = $totalVenta - $totalCobros;

                $saldoAcumulado = max(0, $saldoAnterior + $saldoMes);

                $movimientos_por_mes[$mesEsp] = [
                    'items' => $itemsModificados,
                    'totalVenta' => $totalVenta,   // 👈 SUM(ventas.total)
                    'totalCobros' => $totalCobros,  // 👈 saldo pendiente real
                    'saldoMes' => $totalVenta - $totalCobros,
                    'saldoAnterior' => max(0, $saldoAnterior),
                    'saldoAcumulado' => $saldoAcumulado,
                    'saldoAFavor' => $saldoAFavor,
                ];

            }

            /* ------------------------------------------------------
            GENERAR PDF
            ------------------------------------------------------ */

            // 🔥 Calcular totales como en Cobros.vue
            $totalVentasSuma = 0;
            $saldoRestanteSuma = 0;

            // Sumar totales de ventas a crédito
            foreach ($ventasCredito as $venta) {
                // Total de venta + descuento_total (liquidación ya descontada del total)
                $totalVentasSuma += (float) $venta->total + (float) ($venta->descuento_total ?? 0);

                // Buscar si tiene liquidación y sumar ese importe
                $cuotaLiquidacion = DB::table('cuotas_credito')
                    ->where('idcredito', $venta->id)
                    ->where('idtipo_pago', 5)
                    ->where('descuento', '>', 0)
                    ->first();
                if ($cuotaLiquidacion) {
                    $totalVentasSuma += (float) $cuotaLiquidacion->descuento;
                }

                $saldoRestante = (float) $venta->saldo_restante;
                if ($saldoRestante > 0) {
                    $saldoRestanteSuma += $saldoRestante;
                }
            }

            // Sumar totales de ventas al contado
            foreach ($ventasContado as $venta) {
                $totalVentasSuma += (float) $venta->total;
            }

            $data = [
                'empresa' => $empresa,       // <-- Aquí pasamos la empresa
                'cliente' => $cliente,
                'movimientos' => $movimientos_por_mes,
                'fecha_generacion' => Carbon::now()->format('d/m/Y H:i'),
                'saldoFavorCliente' => (float) ($cliente->saldo_favor ?? 0), // 🔥 Saldo a favor desde tabla personas
                'totalVentasSuma' => $totalVentasSuma, // 🔥 Total de ventas como en Cobros.vue
                'saldoRestanteSuma' => $saldoRestanteSuma, // 🔥 Saldo restante (solo positivos de crédito)
            ];

            $pdf = PDF::loadView('pdf.reporte-credito', $data)->setPaper('A4', 'portrait');

            return $pdf->stream("estado_cuenta_{$cliente->id}.pdf");

        } catch (\Exception $e) {
            return "Error generando PDF: " . $e->getMessage();
        }
    }

    public function obtenerCuotasid($idcredito)
    {
        try {
            $cuotas = CuotasCredito::select(
                'cuotas_credito.*',
                'tipos_pago.nombre as tipo_pago_nombre',
                'bancos.nombre_cuenta as nombre_cuenta'
            )
                ->leftJoin('tipos_pago', 'tipos_pago.id', '=', 'cuotas_credito.idtipo_pago')
                ->leftJoin('bancos', 'bancos.id', '=', 'cuotas_credito.idbanco')
                ->where('cuotas_credito.idcredito', $idcredito)
                ->orderBy('cuotas_credito.numero_cuota', 'asc')
                ->get();

            return response()->json([
                'success' => true,
                'cuotas' => $cuotas
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener cuotas.',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    public function obtenerVentaCompleta($idventa)
    {
        try {
            // 🔹 Buscar venta principal
            $venta = Venta::findOrFail($idventa);

            // -----------------------------------------------------------
            // 🔹 Obtener datos del cliente
            // -----------------------------------------------------------
            $cliente = null;

            if (!empty($venta->idcliente)) {
                $cliente = Persona::where('id', $venta->idcliente)
                    ->select(
                        'id',
                        'nombre',
                        'num_documento',
                        'telefono',
                        'tipo_documento'
                    )
                    ->first();
            }

            // -----------------------------------------------------------
            // 🔹 Recuperar detalles con stock actual
            // -----------------------------------------------------------
            $detalles = DetalleVenta::join('articulos', 'detalle_ventas.idarticulo', '=', 'articulos.id')
                ->leftJoin('inventarios', function ($join) use ($venta) {
                    $join->on('inventarios.idarticulo', '=', 'detalle_ventas.idarticulo')
                        ->where('inventarios.idalmacen', '=', $venta->idalmacen);
                })
                ->select(
                    'detalle_ventas.id',
                    'detalle_ventas.idarticulo',
                    'articulos.nombre as articulo',
                    'articulos.unidad_envase',
                    'articulos.descripcion_fabrica',
                    'detalle_ventas.cantidad',
                    'detalle_ventas.precio',
                    'detalle_ventas.descuento',
                    'detalle_ventas.modo_venta',
                    'articulos.codigo',
                    'articulos.precio_uno',
                    'articulos.precio_dos',

                    // 🔸 Stock actual
                    DB::raw("IFNULL(SUM(inventarios.saldo_stock), 0) as saldo_stock"),
                    DB::raw("ROUND(IFNULL(SUM(inventarios.saldo_stock) / NULLIF(articulos.unidad_envase, 0), 0), 2) as saldo_stock_cajas"),

                    // 🔸 Precio seleccionado en la venta
                    DB::raw("
                    ROUND(
                        CASE 
                            WHEN detalle_ventas.modo_venta = 'caja' 
                                THEN detalle_ventas.precio * articulos.unidad_envase
                            ELSE 
                                detalle_ventas.precio
                        END
                    , 2) as precioseleccionado
                "),

                    // 🔸 Subtotal sin descuento
                    DB::raw("
                    ROUND(
                        CASE 
                            WHEN detalle_ventas.modo_venta = 'caja' 
                                THEN detalle_ventas.precio * articulos.unidad_envase * detalle_ventas.cantidad
                            ELSE 
                                detalle_ventas.precio * detalle_ventas.cantidad
                        END
                    , 2) as subtotal_sin_descuento
                "),

                    // 🔸 Descuento aplicado
                    DB::raw("
                    ROUND(
                        CASE 
                            WHEN detalle_ventas.modo_venta = 'caja' 
                                THEN (detalle_ventas.precio * articulos.unidad_envase * detalle_ventas.cantidad) * (detalle_ventas.descuento / 100)
                            ELSE 
                                (detalle_ventas.precio * detalle_ventas.cantidad) * (detalle_ventas.descuento / 100)
                        END
                    , 2) as descuento_monto
                "),

                    // 🔸 Subtotal final
                    DB::raw("
                    ROUND(
                        CASE 
                            WHEN detalle_ventas.modo_venta = 'caja' 
                                THEN (detalle_ventas.precio * articulos.unidad_envase * detalle_ventas.cantidad) 
                                    - ((detalle_ventas.precio * articulos.unidad_envase * detalle_ventas.cantidad) * (detalle_ventas.descuento / 100))
                            ELSE 
                                (detalle_ventas.precio * detalle_ventas.cantidad) 
                                    - ((detalle_ventas.precio * detalle_ventas.cantidad) * (detalle_ventas.descuento / 100))
                        END
                    , 2) as subtotal
                ")
                )
                ->where('detalle_ventas.idventa', $idventa)
                ->groupBy(
                    'detalle_ventas.id',
                    'detalle_ventas.idarticulo',
                    'articulos.nombre',
                    'articulos.unidad_envase',
                    'articulos.descripcion_fabrica',
                    'detalle_ventas.cantidad',
                    'detalle_ventas.precio',
                    'detalle_ventas.descuento',
                    'detalle_ventas.modo_venta',
                    'articulos.codigo',
                    'articulos.precio_uno',
                    'articulos.precio_dos'
                )
                ->orderBy('detalle_ventas.id', 'asc')
                ->get();

            // 🔹 Respuesta final
            return response()->json([
                'venta' => $venta,
                'cliente' => $cliente,
                'detalles' => $detalles
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['error' => 'Venta no encontrada'], 404);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Error al obtener la venta completa'], 500);
        }
    }

    public function actualizarVenta(Request $request)
    {
        try {
            DB::beginTransaction();

            $venta = Venta::findOrFail($request->idventa);

            // ----------------------------------------------------------
            // 🟦 GUARDAR DETALLES ORIGINALES ANTES DE MODIFICAR NADA
            // ----------------------------------------------------------
            $detallesOriginales = DetalleVenta::where('idventa', $venta->id)->get();

            // ----------------------------------------------------------
            // 🟦 ACTUALIZAR CLIENTE
            // ----------------------------------------------------------
            if ($venta->idcliente) {
                $cliente = Persona::find($venta->idcliente);
                if ($cliente) {
                    $cliente->num_documento = $request->cliente['num_documento'];
                    $cliente->nombre = $request->cliente['nombre'];
                    $cliente->telefono = $request->cliente['telefono'];
                    $cliente->tipo_documento = $request->cliente['tipo_documento'];
                    $cliente->save();
                }
            }

            // ----------------------------------------------------------
            // 🟦 ACTUALIZAR DETALLES (BORRAR LOS QUE YA NO EXISTEN)
            // ----------------------------------------------------------
            $idsEnviados = collect($request->detalles)->pluck('iddetalle')->filter();

            DetalleVenta::where('idventa', $venta->id)
                ->whereNotIn('id', $idsEnviados)
                ->delete();

            foreach ($request->detalles as $item) {

                $detalle = null;

                if (!empty($item['iddetalle'])) {
                    $detalle = DetalleVenta::find($item['iddetalle']);
                }

                // 👉 Si NO existe en BD, se crea nuevo
                if (!$detalle) {
                    $detalle = new DetalleVenta();
                    $detalle->idventa = $venta->id;
                }

                $detalle->idarticulo = $item['idarticulo'];
                $detalle->cantidad = $item['cantidad'];
                $detalle->precio = $item['precio'];
                $detalle->descuento = $item['descuento'];
                $detalle->modo_venta = $item['modo_venta'];
                $detalle->save();
            }

            // ----------------------------------------------------------
            // 🟦 AJUSTAR INVENTARIO (REVERTIR → APLICAR NUEVO)
            // ----------------------------------------------------------

            // 🔄 Revertir inventario original
            foreach ($detallesOriginales as $det) {

                $articulo = Articulo::find($det->idarticulo);
                $unidadEnvase = $articulo->unidad_envase ?? 1;

                $unidades = $det->modo_venta === 'caja'
                    ? $det->cantidad * $unidadEnvase
                    : $det->cantidad;

                DB::table('inventarios')
                    ->where('idalmacen', $venta->idalmacen)
                    ->where('idarticulo', $det->idarticulo)
                    ->increment('saldo_stock', $unidades);
            }

            // 🔄 Aplicar inventario nuevo
            foreach ($request->detalles as $item) {

                $articulo = Articulo::find($item['idarticulo']);
                $unidadEnvase = $articulo->unidad_envase ?? 1;

                $unidades = $item['modo_venta'] === 'caja'
                    ? $item['cantidad'] * $unidadEnvase
                    : $item['cantidad'];

                DB::table('inventarios')
                    ->where('idalmacen', $venta->idalmacen)
                    ->where('idarticulo', $item['idarticulo'])
                    ->decrement('saldo_stock', $unidades);
            }

            // ----------------------------------------------------------
            // 🟦 ACTUALIZAR TOTAL DE LA VENTA
            // ----------------------------------------------------------
            $totalAnterior = (float) $venta->total;

            $venta->total = $request->total;

            // ----------------------------------------------------------
            // 🟦 ASIGNAR CAJA A LA VENTA (si no tiene o si deseas actualizarla)
            // ----------------------------------------------------------
            $caja = Caja::where('idusuario', $venta->idusuario)
                ->where('estado', '!=', 'CERRADO')
                ->orderBy('id', 'desc')
                ->first();

            if ($caja) {
                $venta->idcaja = $caja->id; // 🔥 se actualiza idcaja
            }

            $venta->save();

            // ----------------------------------------------------------
            // 🟦 ACTUALIZAR CUOTAS DE CRÉDITO
            // ----------------------------------------------------------
            $cuotas = CuotasCredito::where('idcredito', $venta->id)
                ->orderBy('numero_cuota', 'asc')
                ->get();

            if ($cuotas->count() > 0) {

                $totalNuevo = (float) $request->total;
                $diferencia = $totalNuevo - $totalAnterior;

                foreach ($cuotas as $cuota) {

                    $nuevoSaldo = (float) $cuota->saldo_restante + $diferencia;

                    if ($nuevoSaldo < 0)
                        $nuevoSaldo = 0;

                    $cuota->saldo_restante = $nuevoSaldo;
                    $cuota->save();
                }
            }

            // ----------------------------------------------------------
            // 🟦 ACTUALIZAR CAJA (SOLO SI VENTA AL CONTADO)
            // ----------------------------------------------------------
            if ($venta->idtipo_venta == 1 && $caja) {

                $diferencia = (float) $request->total - (float) $totalAnterior;

                // ventas globales
                $caja->ventas += $diferencia;

                // efectivo
                if ($venta->idtipo_pago == 1) {
                    $caja->ventasContado += $diferencia;
                    $caja->saldoCaja += $diferencia; // entra/sale efectivo físico
                }

                // QR
                if ($venta->idtipo_pago == 7) {
                    $caja->ventasQR += $diferencia;
                    // QR no afecta saldo físico de caja
                }

                // total de ventas
                $caja->saldototalventas += $diferencia;

                $caja->save();
            }

            // ----------------------------------------------------------
            // 🟦 FIN — GUARDADO EXITOSO
            // ----------------------------------------------------------
            DB::commit();
            return response()->json(['message' => 'Venta actualizada correctamente']);

        } catch (\Exception $e) {

            DB::rollBack();

            \Log::error("Error al actualizar venta", [
                'exception' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'request' => $request->all()
            ]);

            return response()->json([
                'error' => 'Error al actualizar venta',
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile()
            ], 500);
        }
    }
    public function actualizarDetallePrecio(Request $request)
    {
        try {
            $request->validate([
                'idventa' => 'required|integer|exists:ventas,id',
                'iddetalle' => 'required|integer|exists:detalle_ventas,id',
                'precio' => 'required|numeric|min:0',
                'modo_venta' => 'required|string|in:unidad,docena,caja',
                'cantidad' => 'required|numeric|min:1',
                'descuento' => 'required|numeric|min:0|max:100'
            ]);

            DB::beginTransaction();

            // 🔹 Obtener la venta
            $venta = Venta::findOrFail($request->idventa);

            // 🔹 Obtener el detalle
            $detalle = DetalleVenta::findOrFail($request->iddetalle);

            // 🔹 Guardar inventario original
            $articulo = Articulo::find($detalle->idarticulo);
            $unidadEnvase = $articulo->unidad_envase ?? 1;

            // 🔹 Calcular unidades originales
            $unidadesOriginales = $detalle->modo_venta === 'caja'
                ? $detalle->cantidad * $unidadEnvase
                : $detalle->cantidad;

            // 🔹 Calcular unidades nuevas
            $unidadesNuevas = $request->modo_venta === 'caja'
                ? $request->cantidad * $unidadEnvase
                : $request->cantidad;

            // 🔹 Actualizar detalle
            $precioAnterior = $detalle->precio;
            $detalle->precio = $request->precio;
            $detalle->modo_venta = $request->modo_venta;
            $detalle->cantidad = $request->cantidad;
            $detalle->descuento = $request->descuento;
            $detalle->save();

            // 🔹 AJUSTAR INVENTARIO (revertir original + aplicar nuevo)
            // Revertir unidades originales
            if ($unidadesOriginales > 0) {
                DB::table('inventarios')
                    ->where('idalmacen', $venta->idalmacen)
                    ->where('idarticulo', $detalle->idarticulo)
                    ->increment('saldo_stock', $unidadesOriginales);
            }

            // Aplicar unidades nuevas
            if ($unidadesNuevas > 0) {
                DB::table('inventarios')
                    ->where('idalmacen', $venta->idalmacen)
                    ->where('idarticulo', $detalle->idarticulo)
                    ->decrement('saldo_stock', $unidadesNuevas);
            }

            // 🔹 RECALCULAR TOTAL DE LA VENTA
            $nuevoTotal = DetalleVenta::where('idventa', $venta->id)
                ->get()
                ->sum(function ($item) {
                    $cantidadReal = $item->modo_venta === 'caja'
                        ? $item->cantidad * ($item->articulo->unidad_envase ?? 1)
                        : $item->cantidad;

                    $subtotal = $item->precio * $cantidadReal;
                    $descuento = $subtotal * ($item->descuento / 100);
                    return $subtotal - $descuento;
                });

            $totalAnterior = (float) $venta->total;
            $venta->total = $nuevoTotal;
            $venta->save();

            // 🔹 ACTUALIZAR CUOTAS DE CRÉDITO (si existen)
            if ($venta->idtipo_venta == 2) {
                $cuotas = CuotasCredito::where('idcredito', $venta->id)
                    ->orderBy('numero_cuota', 'asc')
                    ->get();

                if ($cuotas->count() > 0) {
                    $diferencia = $nuevoTotal - $totalAnterior;

                    foreach ($cuotas as $cuota) {
                        $nuevoSaldo = (float) $cuota->saldo_restante + $diferencia;
                        if ($nuevoSaldo < 0)
                            $nuevoSaldo = 0;

                        $cuota->saldo_restante = $nuevoSaldo;
                        $cuota->save();
                    }
                }
            }

            // 🔹 ACTUALIZAR CAJA (si venta al contado)
            if ($venta->idtipo_venta == 1) {
                $caja = Caja::find($venta->idcaja);
                if ($caja) {
                    $diferencia = $nuevoTotal - $totalAnterior;

                    $caja->ventas += $diferencia;
                    $caja->saldototalventas += $diferencia;

                    if ($venta->idtipo_pago == 1) {
                        $caja->ventasContado += $diferencia;
                        $caja->saldoCaja += $diferencia;
                    } elseif ($venta->idtipo_pago == 7) {
                        $caja->ventasQR += $diferencia;
                    }

                    $caja->save();
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Precio actualizado correctamente',
                'nuevoTotal' => $nuevoTotal
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Datos inválidos',
                'errors' => $e->errors()
            ], 422);

        } catch (\Exception $e) {
            DB::rollBack();

            \Log::error("Error al actualizar precio del detalle", [
                'exception' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'request' => $request->all()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar el precio',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function registrarGastoCredito(Request $request)
    {
        DB::beginTransaction();

        try {
            $request->validate([
                'idventa' => 'required|integer|exists:ventas,id',
                'monto' => 'required|numeric|min:0.01',
                'descripcion' => 'required|string|max:255',
                'idbanco' => 'nullable|integer|exists:bancos,id'
            ]);

            $venta = Venta::findOrFail($request->idventa);
            $usuario = Auth::user();

            // Caja actual
            $caja = Caja::where('idsucursal', $usuario->idsucursal)
                ->latest()
                ->first();

            if (!$caja) {
                throw new \Exception('No existe caja abierta.');
            }

            // Última cuota
            $ultimaCuota = CuotasCredito::where('idcredito', $venta->id)
                ->orderByDesc('numero_cuota')
                ->first();

            $saldoAnterior = $ultimaCuota
                ? floatval($ultimaCuota->saldo_restante)
                : floatval($venta->total);

            // 🔥 El gasto AUMENTA la deuda
            $nuevoSaldo = $saldoAnterior + floatval($request->monto);

            $numeroCuota = $ultimaCuota
                ? $ultimaCuota->numero_cuota + 1
                : 1;

            // =========================
            // REGISTRAR GASTO COMO CUOTA
            // =========================
            $cuota = CuotasCredito::create([
                'idcredito' => $venta->id,
                'idcaja' => $caja->id,
                'idcobrador' => $usuario->id,
                'numero_cuota' => $numeroCuota,
                'fecha_pago' => now(),
                'fecha_cancelado' => now(),
                'precio_cuota' => floatval($request->monto),
                'descuento' => 0,
                'saldo_restante' => $nuevoSaldo,
                'estado' => 'Pendiente',
                'idtipo_pago' => 4, // GASTO
                'idbanco' => $request->filled('idbanco') ? $request->idbanco : null,
            ]);

            // =========================
            // REGISTRAR TRANSACCIÓN CAJA
            // =========================
            $venta = Venta::with('cliente')->findOrFail($request->idventa);

            $clienteNombre = DB::table('personas')
                ->where('id', $venta->idcliente)
                ->value('nombre');

            $descripcionTransaccion =
                'Gasto | NºComprobante: ' . ($venta->num_comprobante ?? 'S/N') .
                ' | Cliente: ' . ($clienteNombre ?? 'N/A') .
                ' | ' . trim($request->descripcion);
            $tipoPagoCaja = $request->filled('idbanco') ? 7 : 1;

            TransaccionesCaja::create([
                'idcaja' => $caja->id,
                'idusuario' => $usuario->id,
                'fecha' => now(),
                'transaccion' => $descripcionTransaccion,
                'importe' => floatval($request->monto),
                'tipo_pago' => $tipoPagoCaja,
                'idbanco' => $request->filled('idbanco') ? $request->idbanco : null,
                'idcuota_credito' => $cuota->id, // <-- aquí va el ID de la cuota creada
            ]);
            // =========================
            // AFECTAR CAJA (SALE DINERO)
            // =========================
            $caja->salidas += floatval($request->monto);
            $caja->saldoCaja -= floatval($request->monto);
            $caja->saldototalventas -= floatval($request->monto);
            $caja->save();

            // Venta vuelve a crédito activo
            $venta->estado = 2;
            $venta->save();

            DB::commit();

            return [
                'success' => true,
                'message' => 'Gasto registrado correctamente.',
                'nuevo_saldo' => $nuevoSaldo
            ];

        } catch (\Exception $e) {
            DB::rollBack();
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }
    public function obtenerCuotasPorCliente($clienteId)
    {
        try {

            // 🔎 Ventas a crédito del cliente
            $ventas = Venta::where('idcliente', $clienteId)
                ->where('idtipo_venta', 2)
                ->orderBy('fecha_hora', 'asc')
                ->get();

            // ❗ Si no hay ventas
            if ($ventas->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'El cliente no tiene ventas a crédito registradas.',
                    'data' => []
                ]);
            }

            $resultado = [];
            $totalSaldoPendiente = 0;
            $totalSaldoFavor = 0;

            foreach ($ventas as $venta) {

                // 🔎 Cuotas de la venta
                $cuotas = DB::table('cuotas_credito')
                    ->where('idcredito', $venta->id)
                    ->orderBy('numero_cuota', 'asc')
                    ->get();

                // 🔥 Calcular saldo restante real de la venta
                $ultimaCuota = $cuotas->last();
                $saldoRestanteVenta = $ultimaCuota ? (float) $ultimaCuota->saldo_restante : (float) $venta->total;

                if ($saldoRestanteVenta > 0) {
                    $totalSaldoPendiente += $saldoRestanteVenta;
                } elseif ($saldoRestanteVenta < 0) {
                    $totalSaldoFavor += abs($saldoRestanteVenta);
                }

                $resultado[] = [
                    'idventa' => $venta->id,
                    'num_comprobante' => $venta->num_comprobante,
                    'fecha' => $venta->fecha_hora,
                    'total' => (float) $venta->total,
                    'saldo_restante' => $saldoRestanteVenta,
                    'cuotas' => $cuotas
                ];
            }

            return response()->json([
                'success' => true,
                'message' => 'Cuotas del cliente obtenidas correctamente.',
                'resumen' => [
                    'total_ventas_credito' => count($resultado),
                    'saldo_pendiente' => $totalSaldoPendiente,
                    'saldo_favor' => $totalSaldoFavor
                ],
                'data' => $resultado
            ]);

        } catch (\Exception $e) {

            return response()->json([
                'success' => false,
                'message' => 'Error al obtener las cuotas del cliente.',
                'error' => $e->getMessage()
            ], 500);
        }
    }
}
