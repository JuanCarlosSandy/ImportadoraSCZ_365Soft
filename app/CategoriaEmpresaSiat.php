<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class CategoriaEmpresaSiat extends Model
{
    protected $table = 'categoria_empresa_siat';

    protected $fillable = [
        'idcategoria',
        'idempresa',
        'actividadEconomica',
        'codigoProductoSin',
    ];

    public function categoria()
    {
        return $this->belongsTo(Categoria::class, 'idcategoria');
    }

    public function empresa()
    {
        return $this->belongsTo(Empresa::class, 'idempresa');
    }
}
