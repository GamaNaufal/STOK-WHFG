<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockOpnameSession extends Model
{
    protected $guarded = ['id'];
    protected $attributes = ['scan_revision' => 0];
    protected $casts = ['started_at' => 'datetime', 'finished_at' => 'datetime', 'summary' => 'array', 'source_max_id' => 'integer', 'scan_revision' => 'integer'];
    public function starter() { return $this->belongsTo(User::class, 'started_by'); }
    public function finisher() { return $this->belongsTo(User::class, 'finished_by'); }
    public function items() { return $this->hasMany(StockOpnameItem::class); }
    public function scans() { return $this->hasMany(StockOpnameScan::class); }
    public function pendingResume()
    {
        return $this->hasOne(StockOpnameAnnouncement::class, 'resume_session_id')->whereNotNull('pending_scope');
    }

    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            'paused' => $this->pendingResume ? 'Menunggu mulai kembali' : 'Dijeda',
            'completed' => 'Selesai',
            default => 'Sesi aktif',
        };
    }
    public function getCodeAttribute(): string
    {
        return 'SO-'.($this->scope === 'export' ? 'EX' : 'LK').'-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }
    public function getScopeLabelAttribute(): string { return $this->scope === 'export' ? 'Ekspor' : 'Lokal'; }
}
