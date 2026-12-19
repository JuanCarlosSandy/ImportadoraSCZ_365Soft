<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class Categoria extends Model
{
    //protected $table = 'categorias';
    //protected $primaryKey = 'id';
    protected $fillable = ['nombre','descripcion','codigoProductoSin','actividadEconomica','condicion','tipo_categoria'];

    public function configuracionesSiat()
    {
        return $this->hasMany(CategoriaEmpresaSiat::class, 'idcategoria');
    }

    public function articulos()
    {
        return $this->hasMany('App\Articulo');
    }
}
