<?php

namespace App\Exports;

use App\Articulo;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ProductExport extends DefaultValueBinder implements FromQuery, WithHeadings, WithColumnWidths, WithStyles, WithCustomValueBinder, WithStrictNullComparison
{
    protected $buscar;
    protected $paraActualizar;

    public function __construct($buscar = '', $paraActualizar = false)
    {
        $this->buscar = $buscar;
        $this->paraActualizar = $paraActualizar;
    }

    public function bindValue(Cell $cell, $value): bool
    {
        // Conservar ceros iniciales y evitar que el texto sea interpretado como fórmula.
        if ($this->paraActualizar && $value !== null &&
            in_array($cell->getColumn(), ['A', 'B', 'C', 'I'], true)) {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);
            return true;
        }
        return parent::bindValue($cell, $value);
    }

    public function query()
    {
        if ($this->paraActualizar) {
            // Plantilla de actualización: exactamente nueve columnas.
            return Articulo::leftJoin('categorias', 'articulos.idcategoria', '=', 'categorias.id')
                ->where('articulos.condicion', 1)
                ->select(
                    'articulos.codigo',
                    'articulos.nombre',
                    'categorias.nombre as nombre_categoria',
                    'articulos.precio_costo_unid',
                    'articulos.precio_costo_paq',
                    'articulos.precio_uno',
                    'articulos.precio_dos',
                    'articulos.stock',
                    'articulos.codigo_alfanumerico'
                )
                ->orderBy('articulos.nombre', 'asc');
        }

        $query = Articulo::join('categorias', 'articulos.idcategoria', '=', 'categorias.id');
        $query = $query
            ->leftJoin('proveedores', 'articulos.idproveedor', '=', 'proveedores.id')
            ->leftJoin('personas', 'proveedores.id', '=', 'personas.id')
            ->select(
                'articulos.codigo',
                'articulos.nombre',
                'articulos.descripcion',
                'categorias.nombre as nombre_categoria',
                'personas.nombre as nombre_proveedor',
                'articulos.unidad_envase',
                'articulos.precio_costo_unid',
                'articulos.precio_costo_paq',
                'articulos.precio_uno',
                'articulos.precio_dos',
                'articulos.stock',
            );

        if (!empty($this->buscar)) {
            $palabras = explode(' ', $this->buscar);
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

        return $query->orderBy('articulos.nombre', 'asc');
    }

    public function headings(): array
    {
        $encabezados = [
            'Codigo',
            'Nombre',
            'Descripcion',
            'Categoria',
            'Proveedor',
            'Unidades por Paquete',
            'Precio Costo Unidad',
            'Precio Costo Paquete',
            'Precio Venta 1',
            'Precio Venta 2',
            'Stock Minimo',
        ];
        if ($this->paraActualizar) {
            return [
                'Codigo',
                'Nombre',
                'Categoria',
                'Precio Costo Unidad',
                'Precio Costo Paquete',
                'Precio Venta 1',
                'Precio Venta 2',
                'Stock Minimo',
                'Codigo de Barras',
            ];
        }
        return $encabezados;
    }

    public function columnWidths(): array
    {
        $anchos = [
            'A' => 15,
            'B' => 25,
            'C' => 30,
            'D' => 20,
            'E' => 20,
            'F' => 15,
            'G' => 18,
            'H' => 18,
            'I' => 18,
            'J' => 18,
            'K' => 15,
        ];
        if ($this->paraActualizar) {
            return [
                'A' => 18, 'B' => 30, 'C' => 24,
                'D' => 22, 'E' => 22, 'F' => 18,
                'G' => 18, 'H' => 16, 'I' => 23,
            ];
        }
        return $anchos;
    }

    public function styles(Worksheet $sheet)
    {
        if ($this->paraActualizar) {
            // Los identificadores y sus ceros iniciales deben conservarse al editar.
            $ultimaFila = max(2, $sheet->getHighestRow());
            $sheet->getStyle('A2:A' . $ultimaFila)->getNumberFormat()->setFormatCode('@');
            $sheet->getStyle('I2:I' . $ultimaFila)->getNumberFormat()->setFormatCode('@');
        }
        return [
            1 => ['font' => ['bold' => true, 'size' => 12]],
        ];
    }
}