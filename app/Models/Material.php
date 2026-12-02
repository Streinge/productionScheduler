<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Material extends Model
{
    use HasFactory;

    protected $fillable = ["nomenclature_id", "material_characteristic_name"];

    public function nomenclature()
    {
        return $this->belongsTo(Nomenclature::class);
    }
   
}
