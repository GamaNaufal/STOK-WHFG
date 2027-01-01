<?php

namespace App\Services;

use App\Models\{AuditLog, DeliveryIssue, DeliveryOrder, ExportCustomer, ExportCustomerAlias,
    ExportMasterLocation, ExportNotFullRequest, ExportPickingIssue, MasterLocation, PartDocumentNumber,
    PartSetting, StockOpnameAnnouncement, StockOpnameSession, User};
use Illuminate\Support\Facades\Event;

final class ReadCacheInvalidation
{
    public static function register(): void
    {
        foreach ([
            PartSetting::class => ['parts'],
            PartDocumentNumber::class => ['parts'],
            ExportCustomer::class => ['customers', 'dashboard'],
            ExportCustomerAlias::class => ['customers'],
            StockOpnameAnnouncement::class => ['notices'],
            StockOpnameSession::class => ['notices', 'expiry'],
            DeliveryOrder::class => ['dashboard', 'sidebar'],
            DeliveryIssue::class => ['dashboard', 'sidebar'],
            ExportPickingIssue::class => ['dashboard', 'sidebar'],
            ExportNotFullRequest::class => ['sidebar'],
        ] as $class => $groups) {
            Event::listen(["eloquent.saved: $class", "eloquent.deleted: $class"],
                fn () => app(ReadCache::class)->invalidate(...$groups));
        }

        foreach ([MasterLocation::class, ExportMasterLocation::class] as $class) {
            Event::listen(["eloquent.created: $class", "eloquent.deleted: $class"],
                fn () => app(ReadCache::class)->invalidate('locations'));
            Event::listen("eloquent.updated: $class", function ($location) {
                if ($location->wasChanged('code')) app(ReadCache::class)->invalidate('locations');
            });
        }
        User::updated(function (User $user) {
            if ($user->wasChanged('name')) app(ReadCache::class)->invalidate('operators');
        });

        // Covers bulk writes that don't dispatch individual model events.
        AuditLog::created(function (AuditLog $log) {
            $cache = app(ReadCache::class);
            if ($log->type === 'master_part') $cache->invalidate('parts');
            if ($log->type === 'export_customer') $cache->invalidate('customers');
            if ($log->type === 'stock_withdrawal' || $log->type === 'delivery_redo'
                || ($log->type === 'export_fulfillment' && $log->action === 'completed')) {
                $cache->invalidate('shipments', 'operators');
            }
            if (in_array($log->type, ['delivery_issue', 'export_picking_issue', 'export_not_full'], true)) {
                $cache->invalidate('sidebar');
            }
            if (! in_array($log->type, ['profile', 'user_management', 'role_feature_access', 'stock_opname', 'export_stock_opname', 'export_picking'], true)
                && $log->action !== 'scanned') {
                $cache->invalidate('dashboard');
            }
        });
    }
}
