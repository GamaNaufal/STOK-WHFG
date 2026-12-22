<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ReportExport extends Model
{
    use HasUuids;

    protected $fillable = ['user_id', 'kind', 'filters', 'status', 'attempt', 'expires_at'];

    protected $attributes = ['attempt' => 1];

    protected $casts = ['filters' => 'array', 'expires_at' => 'datetime', 'attempt' => 'integer'];

    public function filename(): string
    {
        $label = $this->kind === 'audit' ? 'audit-trail' :
            'laporan_pengiriman_'.($this->filters['scope'] === 'export' ? 'ekspor' : 'lokal');

        return $label.'_'.$this->created_at->format('Ymd_His').'.xlsx';
    }
}
