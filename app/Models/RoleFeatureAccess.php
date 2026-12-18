<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RoleFeatureAccess extends Model
{
    public const DASHBOARD_ANALYTICS = 'analytics';

    public const DASHBOARD_BY_ROLE = 'role';

    public const DASHBOARD_MODES = [
        self::DASHBOARD_ANALYTICS => 'Dashboard Analitik',
        self::DASHBOARD_BY_ROLE => 'Dashboard per Role',
    ];

    protected $table = 'role_feature_access';

    protected $fillable = ['role', 'permissions', 'permissions_version', 'dashboard_mode'];

    protected $casts = ['permissions' => 'array', 'permissions_version' => 'integer'];

    public static function defaultDashboardMode(string $role): string
    {
        return in_array($role, ['admin', 'supervisi'], true)
            ? self::DASHBOARD_ANALYTICS
            : self::DASHBOARD_BY_ROLE;
    }

    public function effectiveDashboardMode(): string
    {
        return $this->role !== 'admin' && isset(self::DASHBOARD_MODES[$this->dashboard_mode ?? ''])
            ? $this->dashboard_mode
            : self::defaultDashboardMode($this->role);
    }
}
