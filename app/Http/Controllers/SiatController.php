<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use SoapFault;
use App\Factura;

class SiatController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        if (!$request->ajax())
            return redirect('/');

        $buscar = $request->buscar;
        $criterio = $request->criterio;

        if ($buscar == '') {
            $facturas = Factura::join('personas', 'facturas.idcliente', '=', 'personas.id')
                ->select('facturas.*', 'personas.nombre as razonSocial', 'personas.email as email', 'personas.num_documento as documentoid', 'personas.complemento_id as complementoid')
                ->orderBy('facturas.id', 'desc')->paginate(3);
        } else {
            $facturas = Factura::join('personas', 'facturas.idcliente', '=', 'personas.id')
                ->select('facturas.*', 'personas.nombre', 'personas.email', 'personas.num_documento', 'personas.complemento.id')
                ->orderBy('facturas.id', 'desc')->paginate(3);
        }


        return [
            'pagination' => [
                'total' => $facturas->total(),
                'current_page' => $facturas->currentPage(),
                'per_page' => $facturas->perPage(),
                'last_page' => $facturas->lastPage(),
                'from' => $facturas->firstItem(),
                'to' => $facturas->lastItem(),
            ],
            'facturas' => $facturas
        ];
    }

    public function getFactura($id)
    {
        $facturas = Factura::join('personas', 'facturas.idcliente', '=', 'personas.id')
            ->select('facturas.*', 'personas.nombre as razonSocial', 'personas.email as email', 'personas.num_documento as documentoid', 'personas.complemento_id as complementoid')
            ->where('facturas.id', '=', $id)
            ->orderBy('facturas.id', 'desc')->paginate(6);

        return [
            'facturas' => $facturas
        ];
    }

    public function verificarComunicacion($token)
    {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('FacturacionCodigos');

        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $token,
                'timeout' => 5
            )
        );

        $context = stream_context_create($options);

        try {

            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'compression' => SOAP_COMPRESSION_ACCEPT
                    | SOAP_COMPRESSION_GZIP
                    | SOAP_COMPRESSION_DEFLATE
            ]);

            $result = $client->verificarComunicacion();

        } catch (SoapFault $fault) {

            $result = false;
        }

        return $result;
    }

    public function cuis($puntoVenta, $codSucursal, $nit, $token)
    {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('FacturacionCodigos');

        $codigoAmbiente = \App\Services\AmbienteSiatInstalacion::codigo();
        $codigoModalidad = 2;
        $codigoPuntoVenta = $puntoVenta;

        // todavía hardcodeado
        // luego también deberías guardarlo en empresa
        $codigoSistema = "77535546B712DD409D7A387";

        $codigoSucursal = $codSucursal;

        $params = array(
            'SolicitudCuis' => array(
                'codigoAmbiente' => $codigoAmbiente,
                'codigoModalidad' => $codigoModalidad,
                'codigoPuntoVenta' => $codigoPuntoVenta,
                'codigoSistema' => $codigoSistema,
                'codigoSucursal' => $codigoSucursal,
                'nit' => $nit
            )
        );

        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $token,
                'timeout' => 5
            )
        );

        $context = stream_context_create($options);

        try {

            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'compression' =>
                    SOAP_COMPRESSION_ACCEPT |
                    SOAP_COMPRESSION_GZIP |
                    SOAP_COMPRESSION_DEFLATE
            ]);

            $result = $client->cuis($params);

        } catch (SoapFault $fault) {

            $result = "TOKEN NO VÁLIDO";
        }

        return $result;
    }

    public function cufd($puntoVenta, $codSucursal, $nit, $token)
    {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('FacturacionCodigos');

        $codigoAmbiente = \App\Services\AmbienteSiatInstalacion::codigo();
        $codigoModalidad = 2;
        $codigoPuntoVenta = $puntoVenta;
        $codigoSistema = "77535546B712DD409D7A387";
        $codigoSucursal = $codSucursal;

        $cuis = $_SESSION['scuis'];

        $params = array(
            'SolicitudCufd' => array(
                'codigoAmbiente' => $codigoAmbiente,
                'codigoModalidad' => $codigoModalidad,
                'codigoPuntoVenta' => $codigoPuntoVenta,
                'codigoSistema' => $codigoSistema,
                'codigoSucursal' => $codigoSucursal,
                'cuis' => $cuis,
                'nit' => $nit
            )
        );

        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $token,
                'timeout' => 5
            )
        );

        $context = stream_context_create($options);

        try {

            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'compression' =>
                    SOAP_COMPRESSION_ACCEPT |
                    SOAP_COMPRESSION_GZIP |
                    SOAP_COMPRESSION_DEFLATE
            ]);

            $result = $client->cufd($params);

        } catch (SoapFault $fault) {

            $result = "TOKEN NO VÁLIDO";
        }

        return $result;
    }

    public function sincronizarActividades(
        $puntoVenta,
        $codSucursal,
        $nit,
        $token,
        $cuisContexto = null
    ) {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('FacturacionSincronizacion');

        $codigoAmbiente = \App\Services\AmbienteSiatInstalacion::codigo();
        $codigoPuntoVenta = $puntoVenta;
        $codigoSistema = "77535546B712DD409D7A387";
        $codigoSucursal = $codSucursal;

        if ($cuisContexto === null) {
            $respuestaCuis = $this->cuis($puntoVenta, $codSucursal, $nit, $token);
            $cuisContexto = $respuestaCuis->RespuestaCuis->codigo ?? null;
        }
        if (!$cuisContexto) throw new \RuntimeException('No se obtuvo CUIS para el catálogo seleccionado.');
        $cuis = $cuisContexto;

        $params = array(
            'SolicitudSincronizacion' => array(
                'codigoAmbiente' => $codigoAmbiente,
                'codigoPuntoVenta' => $codigoPuntoVenta,
                'codigoSistema' => $codigoSistema,
                'codigoSucursal' => $codigoSucursal,
                'cuis' => $cuis,
                'nit' => $nit
            )
        );

        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $token,
                'timeout' => 5
            )
        );

        $context = stream_context_create($options);

        try {

            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'compression' =>
                    SOAP_COMPRESSION_ACCEPT |
                    SOAP_COMPRESSION_GZIP |
                    SOAP_COMPRESSION_DEFLATE
            ]);

            $result = $client->sincronizarActividades($params);

        } catch (SoapFault $fault) {

            $result = "TOKEN NO VÁLIDO";
        }

        return $result;
    }

    public function sincronizarParametricaTiposFactura(
        $puntoVenta,
        $codSucursal,
        $nit,
        $token
    ) {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('FacturacionSincronizacion');

        $codigoAmbiente = \App\Services\AmbienteSiatInstalacion::codigo();
        $codigoPuntoVenta = $puntoVenta;
        $codigoSistema = "77535546B712DD409D7A387";
        $codigoSucursal = $codSucursal;

        $cuis = $_SESSION['scuis'];

        $params = array(
            'SolicitudSincronizacion' => array(
                'codigoAmbiente' => $codigoAmbiente,
                'codigoPuntoVenta' => $codigoPuntoVenta,
                'codigoSistema' => $codigoSistema,
                'codigoSucursal' => $codigoSucursal,
                'cuis' => $cuis,
                'nit' => $nit
            )
        );

        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $token,
                'timeout' => 5
            )
        );

        $context = stream_context_create($options);

        try {

            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'compression' =>
                    SOAP_COMPRESSION_ACCEPT |
                    SOAP_COMPRESSION_GZIP |
                    SOAP_COMPRESSION_DEFLATE
            ]);

            $result = $client->sincronizarParametricaTiposFactura($params);

        } catch (SoapFault $fault) {

            $result = "TOKEN NO VÁLIDO";
        }

        return $result;
    }

    public function sincronizarListaProductosServicios(
        $puntoVenta,
        $codSucursal,
        $nit,
        $token,
        $cuisContexto = null
    ) {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('FacturacionSincronizacion');

        $codigoAmbiente = \App\Services\AmbienteSiatInstalacion::codigo();
        $codigoPuntoVenta = $puntoVenta;
        $codigoSistema = "77535546B712DD409D7A387";
        $codigoSucursal = $codSucursal;

        if ($cuisContexto === null) {
            $respuestaCuis = $this->cuis($puntoVenta, $codSucursal, $nit, $token);
            $cuisContexto = $respuestaCuis->RespuestaCuis->codigo ?? null;
        }
        if (!$cuisContexto) throw new \RuntimeException('No se obtuvo CUIS para el catálogo seleccionado.');
        $cuis = $cuisContexto;

        $params = array(
            'SolicitudSincronizacion' => array(
                'codigoAmbiente' => $codigoAmbiente,
                'codigoPuntoVenta' => $codigoPuntoVenta,
                'codigoSistema' => $codigoSistema,
                'codigoSucursal' => $codigoSucursal,
                'cuis' => $cuis,
                'nit' => $nit
            )
        );

        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $token,
                'timeout' => 5
            )
        );

        $context = stream_context_create($options);

        try {

            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'compression' =>
                    SOAP_COMPRESSION_ACCEPT |
                    SOAP_COMPRESSION_GZIP |
                    SOAP_COMPRESSION_DEFLATE
            ]);

            $result = $client->sincronizarListaProductosServicios($params);

        } catch (SoapFault $fault) {

            $result = "TOKEN NO VÁLIDO";
        }

        return $result;
    }



    public function sincronizarParametricaMotivoAnulacion(
        $puntoVenta,
        $codSucursal,
        $nit,
        $token
    ) {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('FacturacionSincronizacion');

        $codigoAmbiente = \App\Services\AmbienteSiatInstalacion::codigo();
        $codigoPuntoVenta = $puntoVenta;
        $codigoSistema = "77535546B712DD409D7A387";
        $codigoSucursal = $codSucursal;

        $cuis = $_SESSION['scuis'];

        $params = array(
            'SolicitudSincronizacion' => array(
                'codigoAmbiente' => $codigoAmbiente,
                'codigoPuntoVenta' => $codigoPuntoVenta,
                'codigoSistema' => $codigoSistema,
                'codigoSucursal' => $codigoSucursal,
                'cuis' => $cuis,
                'nit' => $nit
            )
        );

        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $token,
                'timeout' => 5
            )
        );

        $context = stream_context_create($options);

        try {

            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'compression' =>
                    SOAP_COMPRESSION_ACCEPT |
                    SOAP_COMPRESSION_GZIP |
                    SOAP_COMPRESSION_DEFLATE
            ]);

            $result = $client->sincronizarParametricaMotivoAnulacion($params);

        } catch (SoapFault $fault) {

            $result = "TOKEN NO VÁLIDO";
        }

        return $result;
    }

    public function sincronizarParametricaEventosSignificativos(
        $puntoVenta,
        $codSucursal,
        $nit,
        $token
    ) {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('FacturacionSincronizacion');

        $codigoAmbiente = \App\Services\AmbienteSiatInstalacion::codigo();
        $codigoPuntoVenta = $puntoVenta;
        $codigoSistema = "77535546B712DD409D7A387";
        $codigoSucursal = $codSucursal;

        $cuis = $_SESSION['scuis'];

        $params = array(
            'SolicitudSincronizacion' => array(
                'codigoAmbiente' => $codigoAmbiente,
                'codigoPuntoVenta' => $codigoPuntoVenta,
                'codigoSistema' => $codigoSistema,
                'codigoSucursal' => $codigoSucursal,
                'cuis' => $cuis,
                'nit' => $nit
            )
        );

        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $token,
                'timeout' => 5
            )
        );

        $context = stream_context_create($options);

        try {

            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'compression' =>
                    SOAP_COMPRESSION_ACCEPT |
                    SOAP_COMPRESSION_GZIP |
                    SOAP_COMPRESSION_DEFLATE
            ]);

            $result = $client->sincronizarParametricaEventosSignificativos($params);

        } catch (SoapFault $fault) {

            $result = "TOKEN NO VÁLIDO";
        }

        return $result;
    }

    public function sincronizarParametricaUnidadMedida(
        $puntoVenta,
        $codSucursal,
        $nit,
        $token
    ) {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('FacturacionSincronizacion');

        $codigoAmbiente = \App\Services\AmbienteSiatInstalacion::codigo();
        $codigoPuntoVenta = $puntoVenta;
        $codigoSistema = "77535546B712DD409D7A387";
        $codigoSucursal = $codSucursal;

        $cuis = $_SESSION['scuis'];

        $params = array(
            'SolicitudSincronizacion' => array(
                'codigoAmbiente' => $codigoAmbiente,
                'codigoPuntoVenta' => $codigoPuntoVenta,
                'codigoSistema' => $codigoSistema,
                'codigoSucursal' => $codigoSucursal,
                'cuis' => $cuis,
                'nit' => $nit
            )
        );

        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $token,
                'timeout' => 5
            )
        );

        $context = stream_context_create($options);

        try {

            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'compression' =>
                    SOAP_COMPRESSION_ACCEPT |
                    SOAP_COMPRESSION_GZIP |
                    SOAP_COMPRESSION_DEFLATE
            ]);

            $result = $client->sincronizarParametricaUnidadMedida($params);

        } catch (SoapFault $fault) {

            $result = "TOKEN NO VÁLIDO";
        }

        return $result;
    }

    public function verificarNit(
        $codSucursal,
        $numeroDocumento,
        $nit,
        $token
    ) {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('FacturacionCodigos');

        $codigoAmbiente = \App\Services\AmbienteSiatInstalacion::codigo();
        $codigoModalidad = 2;
        $codigoSistema = "77535546B712DD409D7A387";

        $codigoSucursal = $codSucursal;

        $cuis = $_SESSION['scuis'];

        $nitParaVerificacion = $numeroDocumento;

        $params = array(
            'SolicitudVerificarNit' => array(
                'codigoAmbiente' => $codigoAmbiente,
                'codigoModalidad' => $codigoModalidad,
                'codigoSistema' => $codigoSistema,
                'codigoSucursal' => $codigoSucursal,
                'cuis' => $cuis,
                'nit' => $nit,
                'nitParaVerificacion' => $nitParaVerificacion
            )
        );

        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $token,
                'timeout' => 5
            )
        );

        $context = stream_context_create($options);

        try {

            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'compression' =>
                    SOAP_COMPRESSION_ACCEPT |
                    SOAP_COMPRESSION_GZIP |
                    SOAP_COMPRESSION_DEFLATE
            ]);

            $result = $client->verificarNit($params);

        } catch (SoapFault $fault) {

            $result = "TOKEN NO VÁLIDO";
        }

        return $result;
    }

    public function recepcionFactura($archivo, $fechaEnvio, $hashArchivo, $puntoVenta, $codSucursal, $codnit, $token)
    {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('ServicioFacturacionCompraVenta');
        $codigoAmbiente = \App\Services\AmbienteSiatInstalacion::codigo();
        $codigoDocumentoSector = 1;
        $codigoEmision = 1;
        $codigoModalidad = 2;
        $codigoPuntoVenta = $puntoVenta;
        $codigoSistema = "77535546B712DD409D7A387";
        $codigoSucursal = $codSucursal;
        $cufd = $_SESSION['scufd'];
        $cuis = $_SESSION['scuis'];
        $nit = $codnit;
        $tipoFacturaDocumento = 1;
        $archivo = $archivo;
        $fechaEnvio = $fechaEnvio;
        $hashArchivo = $hashArchivo;

        $params = array(
            'SolicitudServicioRecepcionFactura' => array(
                'codigoAmbiente' => $codigoAmbiente,
                'codigoDocumentoSector' => $codigoDocumentoSector,
                'codigoEmision' => $codigoEmision,
                'codigoModalidad' => $codigoModalidad,
                'codigoPuntoVenta' => $codigoPuntoVenta,
                'codigoSistema' => $codigoSistema,
                'codigoSucursal' => $codigoSucursal,
                'cufd' => $cufd,
                'cuis' => $cuis,
                'nit' => $nit,
                'tipoFacturaDocumento' => $tipoFacturaDocumento,
                'archivo' => $archivo,
                'fechaEnvio' => $fechaEnvio,
                'hashArchivo' => $hashArchivo
            )
        );

        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $token,
                'timeout' => 5
            )
        );
        $context = stream_context_create($options);
        try {
            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'compression' => SOAP_COMPRESSION_ACCEPT | SOAP_COMPRESSION_GZIP | SOAP_COMPRESSION_DEFLATE
            ]);
            $result = $client->recepcionFactura($params);
        } catch (SoapFault $fault) {
            $result = "TOKEN NO VÁLIDO";
        }
        return $result;
    }

    public function anulacionFactura($cuf, $motivoSeleccionado, $puntoVenta, $codSucursal, $codnit, $token, $cuisFiscal = null, $cufdFiscal = null)
    {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('ServicioFacturacionCompraVenta');
        $codigoAmbiente = \App\Services\AmbienteSiatInstalacion::codigo();
        $codigoDocumentoSector = 1;
        $codigoEmision = 1;
        $codigoModalidad = 2;
        $codigoPuntoVenta = $puntoVenta;
        $codigoSistema = "77535546B712DD409D7A387";
        $codigoSucursal = $codSucursal;
        $cufd = $cufdFiscal ?? ($_SESSION['scufd'] ?? null);
        $cuis = $cuisFiscal ?? ($_SESSION['scuis'] ?? null);
        if (!$codnit) return null;
        if (!$cufd || !$cuis || !$token) return null;
        $nit = $codnit;
        $tipoFacturaDocumento = 1;
        $codigoMotivo = $motivoSeleccionado;
        $cuf = $cuf;

        $params = array(
            'SolicitudServicioAnulacionFactura' => array(
                'codigoAmbiente' => $codigoAmbiente,
                'codigoDocumentoSector' => $codigoDocumentoSector,
                'codigoEmision' => $codigoEmision,
                'codigoModalidad' => $codigoModalidad,
                'codigoPuntoVenta' => $codigoPuntoVenta,
                'codigoSistema' => $codigoSistema,
                'codigoSucursal' => $codigoSucursal,
                'cufd' => $cufd,
                'cuis' => $cuis,
                'nit' => $nit,
                'tipoFacturaDocumento' => $tipoFacturaDocumento,
                'codigoMotivo' => $codigoMotivo,
                'cuf' => $cuf
            )
        );

        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $token,
                'timeout' => 5
            )
        );

        //dd($params);

        $context = stream_context_create($options);
        try {
            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'connection_timeout' => 5,
                'compression' => SOAP_COMPRESSION_ACCEPT | SOAP_COMPRESSION_GZIP | SOAP_COMPRESSION_DEFLATE
            ]);
            $result = $client->anulacionFactura($params);
        } catch (\Throwable $fault) {
            // El servicio pudo recibir la solicitud aunque no se haya recibido respuesta.
            $result = null;
        }
        return $result;
    }

    public function recepcionPaqueteFactura($archivo, $fechaEnvio, $hashArchivo, $numeroFacturas, $puntoVenta, $codSucursal, $codnit, $token)
    {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('ServicioFacturacionCompraVenta');
        $codigoAmbiente = \App\Services\AmbienteSiatInstalacion::codigo();
        $codigoDocumentoSector = 1;
        $codigoEmision = 2;
        $codigoModalidad = 2;
        $codigoPuntoVenta = $puntoVenta;
        $codigoSistema = "77535546B712DD409D7A387";
        $codigoSucursal = $codSucursal;
        $cufd = $_SESSION['scufd'];
        $cuis = $_SESSION['scuis'];
        $nit = $codnit;
        $tipoFacturaDocumento = 1;
        $archivo = $archivo;
        $fechaEnvio = $fechaEnvio;
        $hashArchivo = $hashArchivo;
        $cafc = $_SESSION['scafc'];
        //$cafc = "c";
        $cantidadFacturas = $numeroFacturas;
        $codigoEvento = $_SESSION['scodigoevento'];
        ;
        $descripcion = "CORTE DEL SERVICIO DE INTERNET";
        $codigoRecepcionEvento = 1;
        $codigoRecepcion = 1;

        $params = array(
            'SolicitudServicioRecepcionPaquete' => array(
                'codigoAmbiente' => $codigoAmbiente,
                'codigoDocumentoSector' => $codigoDocumentoSector,
                'codigoEmision' => $codigoEmision,
                'codigoModalidad' => $codigoModalidad,
                'codigoPuntoVenta' => $codigoPuntoVenta,
                'codigoSistema' => $codigoSistema,
                'codigoSucursal' => $codigoSucursal,
                'cufd' => $cufd,
                'cuis' => $cuis,
                'nit' => $nit,
                'tipoFacturaDocumento' => $tipoFacturaDocumento,
                'archivo' => $archivo,
                'fechaEnvio' => $fechaEnvio,
                'hashArchivo' => $hashArchivo,
                'cafc' => $cafc,
                'cantidadFacturas' => $cantidadFacturas,
                'codigoEvento' => $codigoEvento
            )
        );

        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $token,
                'timeout' => 5
            )
        );

        //dd($params);

        $context = stream_context_create($options);
        try {
            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'compression' => SOAP_COMPRESSION_ACCEPT | SOAP_COMPRESSION_GZIP | SOAP_COMPRESSION_DEFLATE
            ]);
            $result = $client->recepcionPaqueteFactura($params);
        } catch (SoapFault $fault) {
            $result = "TOKEN NO VÁLIDO";
        }
        return $result;
    }

    public function registroEventoSignificativo($descripcion, $cufdEvento, $codigoMotivoEvento, $inicioEvento, $finEvento, $puntoVenta, $codSucursal, $codnit, $token)
    {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('FacturacionOperaciones');
        $codigoAmbiente = \App\Services\AmbienteSiatInstalacion::codigo();
        $codigoMotivoEvento = $codigoMotivoEvento;
        $codigoPuntoVenta = $puntoVenta;
        $codigoSistema = "77535546B712DD409D7A387";
        $codigoSucursal = $codSucursal;
        $cufd = $_SESSION['scufd'];
        $cufdEvento = $cufdEvento;
        $cuis = $_SESSION['scuis'];
        $descripcion = $descripcion;
        $fechaHoraFinEvento = $finEvento;
        $fechaHoraInicioEvento = $inicioEvento;
        $nit = $codnit;

        $params = array(
            'SolicitudEventoSignificativo' => array(
                'codigoAmbiente' => $codigoAmbiente,
                'codigoMotivoEvento' => $codigoMotivoEvento,
                'codigoPuntoVenta' => $codigoPuntoVenta,
                'codigoSistema' => $codigoSistema,
                'codigoSucursal' => $codigoSucursal,
                'cufd' => $cufd,
                'cufdEvento' => $cufdEvento,
                'cuis' => $cuis,
                'descripcion' => $descripcion,
                'fechaHoraFinEvento' => $fechaHoraFinEvento,
                'fechaHoraInicioEvento' => $fechaHoraInicioEvento,
                'nit' => $nit
            )
        );
        //dd($params);
        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $token,
                'timeout' => 5
            )
        );

        $context = stream_context_create($options);
        try {
            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'compression' => SOAP_COMPRESSION_ACCEPT | SOAP_COMPRESSION_GZIP | SOAP_COMPRESSION_DEFLATE
            ]);
            $result = $client->registroEventoSignificativo($params);
        } catch (SoapFault $fault) {
            $result = "TOKEN NO VÁLIDO";
        }
        return $result;
    }


    public function registroPuntoVenta(
        $nombre,
        $descripcion,
        $codnit,
        $idtipopuntoventa,
        $idsucursal,
        $puntoVenta,
        $codSucursal,
        $tokenDelegado
    ) {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('FacturacionOperaciones');
        $codigoAmbiente = \App\Services\AmbienteSiatInstalacion::codigo();
        $codigoModalidad = 2;
        $codigoSistema = "77535546B712DD409D7A387";
        $codigoSucursal = $codSucursal;
        $codigoTipoPuntoVenta = $idtipopuntoventa;
        $cuis = $_SESSION['scuis'];
        $descripcion = $descripcion;
        $nit = $codnit;
        $nombrePuntoVenta = $nombre;


        $params = array(
            'SolicitudRegistroPuntoVenta' => array(
                'codigoAmbiente' => $codigoAmbiente,
                'codigoModalidad' => $codigoModalidad,
                'codigoSistema' => $codigoSistema,
                'codigoSucursal' => $codigoSucursal,
                'codigoTipoPuntoVenta' => $codigoTipoPuntoVenta,
                'cuis' => $cuis,
                'descripcion' => $descripcion,
                'nit' => $nit,
                'nombrePuntoVenta' => $nombrePuntoVenta
            )
        );

        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $tokenDelegado,
                'timeout' => 5
            )
        );

        //dd($params);

        $context = stream_context_create($options);
        try {
            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'compression' => SOAP_COMPRESSION_ACCEPT | SOAP_COMPRESSION_GZIP | SOAP_COMPRESSION_DEFLATE
            ]);
            $result = $client->registroPuntoVenta($params);
        } catch (SoapFault $fault) {
            $result = "TOKEN NO VÁLIDO";
        }
        return $result;
    }

    public function cierrePuntoVenta($codigoPuntoVenta, $codnit, $codSucursal, $tokenDelegado)
    {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('FacturacionOperaciones');
        $codigoAmbiente = \App\Services\AmbienteSiatInstalacion::codigo();
        $codigoPuntoVenta = $codigoPuntoVenta;
        $codigoSistema = "77535546B712DD409D7A387";
        $codigoSucursal = $codSucursal;
        $cuis = $_SESSION['scuis'];
        $nit = $codnit;


        $params = array(
            'SolicitudCierrePuntoVenta' => array(
                'codigoAmbiente' => $codigoAmbiente,
                'codigoPuntoVenta' => $codigoPuntoVenta,
                'codigoSistema' => $codigoSistema,
                'codigoSucursal' => $codigoSucursal,
                'cuis' => $cuis,
                'nit' => $nit
            )
        );
        //dd($params);
        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $tokenDelegado,
                'timeout' => 5
            )
        );

        //dd($params);

        $context = stream_context_create($options);
        try {
            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'compression' => SOAP_COMPRESSION_ACCEPT | SOAP_COMPRESSION_GZIP | SOAP_COMPRESSION_DEFLATE
            ]);
            $result = $client->cierrePuntoVenta($params);
        } catch (SoapFault $fault) {
            $result = "TOKEN NO VÁLIDO";
        }
        return $result;
    }

    private function contextoFiscalAutenticado($puntoVenta = null, $codSucursal = null)
    {
        $usuario = auth()->user();
        if (!$usuario) abort(401, 'Usuario no autenticado.');
        $sucursal = \App\Sucursales::where('id', $usuario->idsucursal)->where('condicion', 1)->first();
        $empresa = $sucursal ? \App\Empresa::find($sucursal->idempresa) : null;
        $punto = $sucursal ? \App\PuntoVenta::where('id', $usuario->idpuntoventa)
            ->where('idsucursal', $sucursal->id)->where('estado', 1)->first() : null;
        if (!$empresa || !$punto || !\App\Services\EmpresaInstalacion::nitValido($empresa->nit) ||
            !$empresa->token_siat || $punto->codigoPuntoVenta === null || $punto->codigoPuntoVenta === '' ||
            $sucursal->codigoSucursal === null || $sucursal->codigoSucursal === '' ||
            ($puntoVenta !== null && (string) $puntoVenta !== (string) $punto->codigoPuntoVenta) ||
            ($codSucursal !== null && (string) $codSucursal !== (string) $sucursal->codigoSucursal)) {
            abort(422, 'No hay un contexto fiscal válido para el usuario, sucursal y punto de venta.');
        }
        return [$usuario, $sucursal, $empresa, $punto];
    }

    public function consultaPuntoVenta($codnit, $tokenDelegado, $codSucursal = null, $puntoVenta = null, $cuisFiscal = null)
    {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('FacturacionOperaciones');
        $codigoAmbiente = \App\Services\AmbienteSiatInstalacion::codigo();
        $codigoSistema = "77535546B712DD409D7A387";
        if ($codSucursal === null || $puntoVenta === null) {
            list($usuario, $sucursal, $empresa, $punto) = $this->contextoFiscalAutenticado($puntoVenta, $codSucursal);
            if ((string) $empresa->nit !== (string) $codnit ||
                !hash_equals((string) $empresa->token_siat, (string) $tokenDelegado)) {
                abort(422, 'La identidad fiscal no corresponde al contexto actual.');
            }
            $codSucursal = $sucursal->codigoSucursal;
            $puntoVenta = $punto->codigoPuntoVenta;
        }
        $codigoSucursal = $codSucursal;
        if (!$cuisFiscal) {
            $respuestaCuis = $this->cuis($puntoVenta, $codSucursal, $codnit, $tokenDelegado);
            $cuisFiscal = $respuestaCuis->RespuestaCuis->codigo ?? null;
        }
        if (!$cuisFiscal) abort(502, 'No se pudo obtener CUIS para consultar puntos de venta.');
        $cuis = $cuisFiscal;
        $nit = $codnit;

        $params = array(
            'SolicitudConsultaPuntoVenta' => array(
                'codigoAmbiente' => $codigoAmbiente,
                'codigoSistema' => $codigoSistema,
                'codigoSucursal' => $codigoSucursal,
                'cuis' => $cuis,
                'nit' => $nit
            )
        );
        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $tokenDelegado,
                'timeout' => 5
            )
        );

        $context = stream_context_create($options);
        try {
            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'compression' => SOAP_COMPRESSION_ACCEPT | SOAP_COMPRESSION_GZIP | SOAP_COMPRESSION_DEFLATE
            ]);
            $result = $client->consultaPuntoVenta($params);
        } catch (SoapFault $fault) {
            $result = "TOKEN NO VÁLIDO";
        }
        return $result;
    }

    public function sincronizarListaLeyendasFactura($puntoVenta, $codSucursal)
    {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('FacturacionSincronizacion');
        $codigoAmbiente = \App\Services\AmbienteSiatInstalacion::codigo();
        $codigoPuntoVenta = $puntoVenta;
        $codigoSistema = "77535546B712DD409D7A387";
        $codigoSucursal = $codSucursal;
        list($usuario, $sucursal, $empresa, $punto) = $this->contextoFiscalAutenticado($puntoVenta, $codSucursal);
        $nit = (string) $empresa->nit;
        $token = $empresa->token_siat;
        $respuestaCuis = $this->cuis($puntoVenta, $codSucursal, $nit, $token);
        $cuis = $respuestaCuis->RespuestaCuis->codigo ?? null;
        if (!$cuis) abort(502, 'No se pudo obtener CUIS para sincronizar leyendas.');

        $params = array(
            'SolicitudSincronizacion' => array(
                'codigoAmbiente' => $codigoAmbiente,
                'codigoPuntoVenta' => $codigoPuntoVenta,
                'codigoSistema' => $codigoSistema,
                'codigoSucursal' => $codigoSucursal,
                'cuis' => $cuis,
                'nit' => $nit
            )
        );

        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $token,
                'timeout' => 5
            )
        );

        $context = stream_context_create($options);
        try {
            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'compression' => SOAP_COMPRESSION_ACCEPT | SOAP_COMPRESSION_GZIP | SOAP_COMPRESSION_DEFLATE
            ]);
            $result = $client->sincronizarListaLeyendasFactura($params);
        } catch (SoapFault $fault) {
            $result = "TOKEN NO VÁLIDO";
        }
        return $result;
    }

    public function verificacionEstadoFactura($cuf, $puntoVenta, $codSucursal, $codnit = null, $token = null, $cuisFiscal = null, $cufdFiscal = null)
    {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('ServicioFacturacionCompraVenta');
        $codigoAmbiente = \App\Services\AmbienteSiatInstalacion::codigo();
        $codigoDocumentoSector = 1;
        $codigoEmision = 1;
        $codigoModalidad = 2;
        $codigoPuntoVenta = $puntoVenta;
        $codigoSistema = "77535546B712DD409D7A387";
        $codigoSucursal = $codSucursal;
        $cufd = $cufdFiscal ?? ($_SESSION['scufd'] ?? null);
        $cuis = $cuisFiscal ?? ($_SESSION['scuis'] ?? null);
        $nit = $codnit;
        if (!$nit || !$token || !$cuis || !$cufd) return null;
        $tipoFacturaDocumento = 1;
        $cuf = $cuf;

        $params = array(
            'SolicitudServicioVerificacionEstadoFactura' => array(
                'codigoAmbiente' => $codigoAmbiente,
                'codigoDocumentoSector' => $codigoDocumentoSector,
                'codigoEmision' => $codigoEmision,
                'codigoModalidad' => $codigoModalidad,
                'codigoPuntoVenta' => $codigoPuntoVenta,
                'codigoSistema' => $codigoSistema,
                'codigoSucursal' => $codigoSucursal,
                'cufd' => $cufd,
                'cuis' => $cuis,
                'nit' => $nit,
                'tipoFacturaDocumento' => $tipoFacturaDocumento,
                'cuf' => $cuf
            )
        );

        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $token,
                'timeout' => 5
            )
        );

        //dd($params);

        $context = stream_context_create($options);
        try {
            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'connection_timeout' => 5,
                'compression' => SOAP_COMPRESSION_ACCEPT | SOAP_COMPRESSION_GZIP | SOAP_COMPRESSION_DEFLATE
            ]);
            $result = $client->verificacionEstadoFactura($params);
        } catch (\Throwable $fault) {
            $result = null;
        }
        return $result;
    }

    public function validacionRecepcionPaqueteFactura($puntoVenta, $codSucursal)
    {
        $wsdl = \App\Services\AmbienteSiatInstalacion::wsdl('ServicioFacturacionCompraVenta');
        $codigoAmbiente = \App\Services\AmbienteSiatInstalacion::codigo();
        $codigoDocumentoSector = 1;
        $codigoEmision = 2;
        $codigoModalidad = 2;
        $codigoPuntoVenta = $puntoVenta;
        $codigoSistema = "77535546B712DD409D7A387";
        $codigoSucursal = $codSucursal;
        list($usuario, $sucursal, $empresa, $punto) = $this->contextoFiscalAutenticado($puntoVenta, $codSucursal);
        $firma = \App\Services\ContextoVentaTemporal::firma($usuario, $sucursal, $empresa, $punto);
        if (($_SESSION['venta_siat_contexto'] ?? null) !== $firma ||
            empty($_SESSION['scufd']) || empty($_SESSION['scuis']) || empty($_SESSION['scodigorecepcion'])) {
            abort(409, 'No se puede validar el paquete sin su contexto fiscal y código de recepción.');
        }
        $cufd = $_SESSION['scufd'];
        $cuis = $_SESSION['scuis'];
        $nit = (string) $empresa->nit;
        $token = $empresa->token_siat;
        $tipoFacturaDocumento = 1;
        $codigoRecepcion = $_SESSION['scodigorecepcion'];


        $params = array(
            'SolicitudServicioValidacionRecepcionPaquete' => array(
                'codigoAmbiente' => $codigoAmbiente,
                'codigoDocumentoSector' => $codigoDocumentoSector,
                'codigoEmision' => $codigoEmision,
                'codigoModalidad' => $codigoModalidad,
                'codigoPuntoVenta' => $codigoPuntoVenta,
                'codigoSistema' => $codigoSistema,
                'codigoSucursal' => $codigoSucursal,
                'cufd' => $cufd,
                'cuis' => $cuis,
                'nit' => $nit,
                'tipoFacturaDocumento' => $tipoFacturaDocumento,
                'codigoRecepcion' => $codigoRecepcion
            )
        );

        $options = array(
            'http' => array(
                'header' => "apikey: TokenApi " . $token,
                'timeout' => 5
            )
        );

        //dd($params);

        $context = stream_context_create($options);
        try {
            $client = new \SoapClient($wsdl, [
                'stream_context' => $context,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'compression' => SOAP_COMPRESSION_ACCEPT | SOAP_COMPRESSION_GZIP | SOAP_COMPRESSION_DEFLATE
            ]);
            $result = $client->validacionRecepcionPaqueteFactura($params);
        } catch (SoapFault $fault) {
            $result = "TOKEN NO VÁLIDO";
        }
        return $result;
    }
}
