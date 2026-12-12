<?php

namespace App\Imports;

use App\Articulo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use InvalidArgumentException;

class ArticuloActualizacionExcel
{
    const MAX_FILAS = 50000;

    // Única lista permitida de columnas editables, nunca codigo ni stock.
    public static function campos()
    {
        return [
            'nombre' => ['Nombre', 'texto'],
            'idcategoria' => ['Categoria', 'categoria'],
            'precio_costo_unid' => ['Precio Costo Unidad', 'precio'],
            'precio_costo_paq' => ['Precio Costo Paquete', 'precio'],
            'precio_uno' => ['Precio Venta 1', 'precio'],
            'precio_dos' => ['Precio Venta 2', 'precio'],
            'codigo_alfanumerico' => ['Codigo de Barras', 'texto_opcional'],
        ];
    }

    private static function clave($usuario, $token)
    {
        return 'articulos_actualizacion_excel_v2:' . $usuario . ':' . $token;
    }

    private function normalizarNombre($valor)
    {
        return mb_strtolower(trim((string) $valor), 'UTF-8');
    }

    private function indiceNombres($registros)
    {
        $indice = [];
        $porId = [];
        foreach ($registros as $r) {
            $indice[$this->normalizarNombre($r->nombre)][] = $r->id;
            $porId[$r->id] = $r->nombre;
        }
        return ['indice' => $indice, 'porId' => $porId];
    }

    private function catalogos()
    {
        return [
            'categoria' => $this->indiceNombres(DB::table('categorias')->select('id', 'nombre')->get()),
        ];
    }

    private function leerCelda($hoja, $columna, $fila, $label)
    {
        $celda = $hoja->getCell(Coordinate::stringFromColumnIndex($columna) . $fila);
        if ($celda->getDataType() === DataType::TYPE_FORMULA || $celda->getDataType() === DataType::TYPE_ERROR) {
            throw new InvalidArgumentException($label . ': no se admiten fórmulas ni errores de Excel.');
        }
        return $celda->getValue();
    }

    private function leerCodigo($hoja, $columna, $fila)
    {
        $valor = $this->leerCelda($hoja, $columna, $fila, 'Codigo');
        if (!is_scalar($valor) || is_bool($valor) || trim((string) $valor) === '') {
            throw new InvalidArgumentException('Codigo obligatorio.');
        }

        if (is_float($valor)) {
            if (!is_finite($valor) || abs($valor) >= 1e15) {
                throw new InvalidArgumentException('Codigo inválido: conserve la columna como texto.');
            }

            // Excel admite códigos numéricos con decimales (965.4, 9918.5).
            // Convertir a texto con la precisión de Excel sin redondear a entero.
            $codigo = $valor == 0.0 ? '0' : str_replace(',', '.', sprintf('%.15g', $valor));

            // Expandir una posible notación científica sin alterar el código.
            if (preg_match('/^(-?)(\d+)(?:\.(\d+))?[eE]([+-]?\d+)$/D', $codigo, $partes)) {
                $entero = $partes[2];
                $digitos = $entero . rtrim($partes[3], '0');
                $posicion = strlen($entero) + (int) $partes[4];

                if ($posicion <= 0) {
                    $codigo = '0.' . str_repeat('0', -$posicion) . $digitos;
                } elseif ($posicion >= strlen($digitos)) {
                    $codigo = $digitos . str_repeat('0', $posicion - strlen($digitos));
                } else {
                    $codigo = substr($digitos, 0, $posicion) . '.' . substr($digitos, $posicion);
                }

                $codigo = $partes[1] . $codigo;
            }
            return $codigo;
        }

        if (is_int($valor) && abs($valor) >= 1e15) {
            throw new InvalidArgumentException('Codigo demasiado largo para una celda numérica; conserve el texto original.');
        }

        // Los códigos que llegan como texto se conservan, incluidos los ceros.
        return trim((string) $valor);
    }

    private function valorNuevo($campo, $valor, $actual, $catalogos)
    {
        list($label, $tipo) = self::campos()[$campo];
        $vacio = $valor === null || (is_string($valor) && trim($valor) === '');
        if ($vacio) {
            if ($tipo === 'texto_opcional') {
                return null;
            }
            // Precios opcionales originalmente nulos: no se convierten en cero.
            if ($tipo === 'precio' && $actual === null) {
                return null;
            }
            throw new InvalidArgumentException($label . ': valor obligatorio.');
        }
        if (!is_scalar($valor) || is_bool($valor)) {
            throw new InvalidArgumentException($label . ': valor inválido.');
        }

        if ($tipo === 'texto' || $tipo === 'texto_opcional') {
            $texto = trim((string) $valor);
            if (mb_strlen($texto, 'UTF-8') > 255) {
                throw new InvalidArgumentException($label . ': máximo 255 caracteres.');
            }
            return $texto;
        }

        if ($tipo === 'categoria') {
            $clave = $this->normalizarNombre($valor);
            $catalogo = $catalogos[$tipo];
            if (isset($catalogo['porId'][$actual]) &&
                $this->normalizarNombre($catalogo['porId'][$actual]) === $clave) {
                return $actual;
            }
            $ids = isset($catalogo['indice'][$clave]) ? $catalogo['indice'][$clave] : [];
            if (count($ids) !== 1) {
                throw new InvalidArgumentException($label . ': nombre inexistente o ambiguo (' . $valor . ').');
            }
            return $ids[0];
        }

        // Se aceptan decimales numéricos de Excel o texto con punto/coma decimal,
        // sin separadores de miles ni símbolos de moneda.
        $numero = str_replace(',', '.', trim((string) $valor));
        if (!preg_match('/^\d+(?:\.\d+)?$/D', $numero) || !is_numeric($numero)) {
            throw new InvalidArgumentException($label . ': debe ser un número no negativo.');
        }
        $n = (float) $numero;
        if (!is_finite($n) || $n > 99999999.99) {
            throw new InvalidArgumentException($label . ': número fuera del rango permitido.');
        }
        if (abs($n - round($n, 2)) > 0.0000001) {
            throw new InvalidArgumentException($label . ': máximo dos decimales.');
        }
        return number_format($n, 2, '.', '');
    }

    private function iguales($campo, $a, $b)
    {
        $tipo = self::campos()[$campo][1];
        if ($tipo === 'precio') {
            if ($a === null || $b === null) {
                return $a === $b;
            }
            return round((float) $a, 2) === round((float) $b, 2);
        }
        // No se cambia el texto sólo por espacios a los extremos.
        return trim((string) $a) === trim((string) $b);
    }

    private function mostrar($campo, $valor, $catalogos)
    {
        $tipo = self::campos()[$campo][1];
        if ($tipo === 'categoria') {
            return isset($catalogos[$tipo]['porId'][$valor])
                ? $catalogos[$tipo]['porId'][$valor] . ' (ID ' . $valor . ')'
                : $valor;
        }
        return $valor;
    }

    public function previsualizar($archivo, array $campos, $usuario)
    {
        $permitidos = self::campos();
        $campos = array_values(array_unique($campos));
        if (!$campos || array_diff($campos, array_keys($permitidos))) {
            throw new InvalidArgumentException('Seleccione únicamente campos permitidos.');
        }

        $reader = IOFactory::createReader('Xlsx');
        $info = $reader->listWorksheetInfo($archivo);
        if (count($info) !== 1 || $info[0]['totalRows'] > self::MAX_FILAS + 1 || $info[0]['totalColumns'] > 50) {
            throw new InvalidArgumentException('Use una sola hoja de la plantilla, con máximo 50.000 productos y 50 columnas.');
        }
        $libro = $reader->load($archivo);
        $hoja = $libro->getSheet(0);
        try {
            $columnas = [];
            for ($c = 1; $c <= $info[0]['totalColumns']; $c++) {
                $titulo = trim((string) $this->leerCelda($hoja, $c, 1, 'Encabezados'));
                if ($titulo === '') continue;
                if (isset($columnas[$titulo])) {
                    throw new InvalidArgumentException('Encabezado duplicado: ' . $titulo);
                }
                $columnas[$titulo] = $c;
            }
            if (!isset($columnas['Codigo'])) {
                throw new InvalidArgumentException('Falta la columna Codigo. Descargue la plantilla de actualización.');
            }
            foreach ($campos as $campo) {
                if (!isset($columnas[$permitidos[$campo][0]])) {
                    throw new InvalidArgumentException('Falta la columna ' . $permitidos[$campo][0] . '.');
                }
            }

            $filas = [];
            $repetidos = [];
            $errores = [];
            $ultimaFila = $hoja->getHighestDataRow();
            for ($f = 2; $f <= $ultimaFila; $f++) {
                $hayDatos = false;
                foreach ($columnas as $c) {
                    $valor = $hoja->getCell(Coordinate::stringFromColumnIndex($c) . $f)->getValue();
                    if ($valor !== null && trim((string) $valor) !== '') {
                        $hayDatos = true;
                        break;
                    }
                }
                if (!$hayDatos) continue;
                try {
                    $codigo = $this->leerCodigo($hoja, $columnas['Codigo'], $f);
                    $key = 'c:' . $codigo;
                    $repetidos[$key] = isset($repetidos[$key]) ? $repetidos[$key] + 1 : 1;
                    $filas[] = ['fila' => $f, 'codigo' => $codigo];
                } catch (InvalidArgumentException $e) {
                    $errores[] = ['fila' => $f, 'codigo' => '', 'motivo' => $e->getMessage()];
                }
            }

            $articulos = [];
            $codigos = array_unique(array_column($filas, 'codigo'), SORT_STRING);
            foreach (array_chunk($codigos, 500) as $lote) {
                foreach (Articulo::whereIn('codigo', $lote)->get() as $articulo) {
                    $articulos['c:' . (string) $articulo->codigo][] = $articulo;
                }
            }

            $catalogos = $this->catalogos();
            $cambios = [];
            $vista = [];
            $sinCambios = [];
            foreach ($filas as $fila) {
                $f = $fila['fila'];
                $codigo = $fila['codigo'];
                $key = 'c:' . $codigo;
                try {
                    if ($repetidos[$key] > 1) {
                        throw new InvalidArgumentException('Codigo repetido en el Excel; no se actualizará ninguna de sus filas.');
                    }
                    $encontrados = isset($articulos[$key]) ? $articulos[$key] : [];
                    if (count($encontrados) !== 1) {
                        throw new InvalidArgumentException(count($encontrados) ?
                            'Codigo ambiguo en la base de datos.' : 'Codigo no registrado (no se crearán productos).');
                    }
                    $articulo = $encontrados[0];
                    if ((int) $articulo->condicion !== 1) {
                        throw new InvalidArgumentException('Producto inactivo.');
                    }

                    $antes = [];
                    $despues = [];
                    $detalle = [];
                    foreach ($campos as $campo) {
                        $label = $permitidos[$campo][0];
                        $actual = $articulo->$campo;
                        $nuevo = $this->valorNuevo($campo,
                            $this->leerCelda($hoja, $columnas[$label], $f, $label), $actual, $catalogos);
                        if (!$this->iguales($campo, $actual, $nuevo)) {
                            $antes[$campo] = $actual;
                            $despues[$campo] = $nuevo;
                            $detalle[] = ['campo' => $label, 'anterior' => $this->mostrar($campo, $actual, $catalogos),
                                'nuevo' => $this->mostrar($campo, $nuevo, $catalogos)];
                        }
                    }

                    if (!$despues) {
                        $sinCambios[] = ['fila' => $f, 'codigo' => $codigo, 'nombre' => $articulo->nombre];
                        continue;
                    }
                    $cambios[] = ['id' => $articulo->id, 'fila' => $f, 'codigo' => $codigo,
                        'antes' => $antes, 'despues' => $despues];
                    $vista[] = ['fila' => $f, 'codigo' => $codigo, 'nombre' => $articulo->nombre, 'cambios' => $detalle];
                } catch (InvalidArgumentException $e) {
                    $errores[] = ['fila' => $f, 'codigo' => $codigo, 'motivo' => $e->getMessage()];
                }
            }

            $token = null;
            if ($cambios) {
                $token = bin2hex(random_bytes(32));
                Cache::put(self::clave($usuario, $token), ['cambios' => $cambios,
                    'sinCambios' => count($sinCambios), 'inconsistencias' => count($errores)], now()->addMinutes(30));
            }
            return ['token' => $token, 'total' => count($vista) + count($sinCambios) + count($errores),
                'cambios' => $vista, 'sinCambios' => $sinCambios, 'inconsistencias' => $errores];
        } finally {
            $libro->disconnectWorksheets();
        }
    }

    public function confirmar($token, $usuario)
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
            throw new InvalidArgumentException('Vista previa inválida.');
        }
        $clave = self::clave($usuario, $token);
        $plan = Cache::get($clave);
        if (!$plan) {
            throw new InvalidArgumentException('La vista previa venció o ya fue aplicada. Genere una nueva.');
        }

        $resultado = DB::transaction(function () use ($plan) {
            $actualizados = 0;
            $omitidos = [];
            $cambios = $plan['cambios'];
            usort($cambios, function ($a, $b) { return $a['id'] <=> $b['id']; });
            $permitidos = self::campos();
            foreach ($cambios as $cambio) {
                $articulo = Articulo::where('id', $cambio['id'])->lockForUpdate()->first();
                $motivo = null;
                if (!$articulo || (int) $articulo->condicion !== 1 || (string) $articulo->codigo !== $cambio['codigo']) {
                    $motivo = 'El producto dejó de estar activo o cambió su identificador.';
                } else {
                    foreach ($cambio['antes'] as $campo => $anterior) {
                        if (!isset($permitidos[$campo]) || !$this->iguales($campo, $articulo->$campo, $anterior)) {
                            $motivo = 'Los datos cambiaron después de la vista previa. Revise el producto nuevamente.';
                            break;
                        }
                    }
                }
                if ($motivo) {
                    $omitidos[] = ['fila' => $cambio['fila'], 'codigo' => $cambio['codigo'], 'motivo' => $motivo];
                    continue;
                }

                $precioCambio = false;
                foreach ($cambio['despues'] as $campo => $valor) {
                    if (!isset($permitidos[$campo])) {
                        throw new InvalidArgumentException('Campo no permitido.');
                    }
                    $articulo->$campo = $valor;
                    if ($permitidos[$campo][1] === 'precio') $precioCambio = true;
                }
                if ($precioCambio) $articulo->precio_actualizado_en = now();
                $articulo->save();
                $actualizados++;
            }
            return ['actualizados' => $actualizados, 'sinCambios' => $plan['sinCambios'],
                'inconsistencias' => $plan['inconsistencias'], 'omitidos' => $omitidos];
        });
        Cache::forget($clave);
        return $resultado;
    }
}
