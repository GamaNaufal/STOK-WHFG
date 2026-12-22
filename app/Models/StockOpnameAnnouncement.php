<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockOpnameAnnouncement extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['announced_by' => 'integer', 'locks_at' => 'immutable_datetime'];

    public function getScopeLabelAttribute(): string
    {
        return $this->scope === 'export' ? 'Ekspor' : 'Lokal';
    }
}
