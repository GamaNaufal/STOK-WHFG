<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ExportCustomer extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];
    protected $casts = ['is_active' => 'boolean', 'revision' => 'integer'];
    public function aliases() { return $this->hasMany(ExportCustomerAlias::class); }
}
