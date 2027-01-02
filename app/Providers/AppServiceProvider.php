<?php

namespace App\Providers;

use App\Models\DeliveryIssue;
use App\Models\DeliveryOrder;
use App\Models\StockLocation;
use App\Observers\StockLocationObserver;
use App\Services\ReadCache;
use App\Services\ReadCacheInvalidation;
use Illuminate\Cache\RedisStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(ReadCache::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Cache::extend('read_redis', function ($app, array $config) {
            $connection = $config['connection'];
            if (trim((string) $config['prefix']) === '' || $connection['timeout'] <= 0 || $connection['read_write_timeout'] <= 0) {
                throw new \InvalidArgumentException('Redis tampilan memerlukan prefix dan batas waktu positif.');
            }

            $redis = new RedisManager($app, 'predis', ['default' => $connection]);
            $store = new RedisStore($redis, $config['prefix'], 'default', config('cache.serializable_classes'));

            return Cache::repository($store, $config);
        });

        if (app()->environment('testing')) {
            Model::preventLazyLoading(true);
        } elseif (! app()->isProduction()) {
            Model::preventLazyLoading(false);
            Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation): void {
                $request = request();
                $route = $request?->route();

                Log::warning('Lazy loading detected', [
                    'model' => $model::class,
                    'model_id' => $model->getKey(),
                    'relation' => $relation,
                    'url' => $request?->fullUrl(),
                    'method' => $request?->method(),
                    'route_name' => $route?->getName(),
                    'route_uri' => $route?->uri(),
                    'user_id' => Auth::id(),
                ]);
            });
        }

        StockLocation::observe(StockLocationObserver::class);
        ReadCacheInvalidation::register();

        View::composer('warehouse.expired-box.*', function ($view) {
            $export = request()->routeIs('export.expired-box.*');
            $view->with('expiredRoutePrefix', $export ? 'export.expired-box.' : 'expired-box.')
                ->with('scope', $export ? 'export' : 'domestic')->with('scopeLabel', $export ? 'Ekspor' : 'Lokal');
        });

        // Share notification counts for sidebar badges
        View::composer('shared.layouts.app', function ($view) {
            $avatarInitials = 'UU';
            $globalSearchFeatures = [];

            if (Auth::check()) {
                $displayName = Auth::user()?->name ?? 'User';
                $nameParts = preg_split('/\s+/', trim($displayName));
                $firstInitial = isset($nameParts[0]) ? strtoupper(substr($nameParts[0], 0, 1)) : 'U';
                $lastInitial = isset($nameParts[count($nameParts) - 1]) ? strtoupper(substr($nameParts[count($nameParts) - 1], 0, 1)) : $firstInitial;
                $avatarInitials = $firstInitial.$lastInitial;

                $navigationContext = app(\App\Services\NavigationContextService::class)->build(Auth::user(), request()->route()?->getName());
                $featureNavigation = $navigationContext['items'];
                $view->with('navigationContext', $navigationContext);
                $view->with('featureNavigation', $featureNavigation);
                $globalSearchFeatures = array_merge([
                    ['label' => 'Dashboard', 'group' => 'Umum', 'icon' => 'house', 'route' => route('dashboard'), 'keywords' => 'dashboard beranda'],
                ], array_map(fn ($item) => [
                    'label' => $item['label'], 'group' => $item['group_label'], 'icon' => $item['icon'],
                    'route' => route($item['route']), 'keywords' => $item['keywords'],
                ], $featureNavigation));
                $user = Auth::user();
                $badges = [];
                if (in_array($user->role, ['admin', 'admin_warehouse', 'supervisi'], true)
                    && ($user->canAccess('not_full_request') || $user->canAccess('not_full_approval'))) {
                    $badges['exportNotFullPending'] = fn () => \App\Models\ExportNotFullRequest::pending()->count();
                }
                if ($user->canAccess('delivery_schedule')) {
                    $badges['pendingDeliveryCount'] = fn () => DeliveryOrder::where('status', 'approved')->count();
                }
                if ($user->canAccess('delivery_approval')) {
                    $badges['pendingApprovalCount'] = fn () => DeliveryOrder::where('status', 'pending')->count();
                }
                if ($user->canAccess('delivery_issues')) {
                    $badges['pendingScanIssueCount'] = fn () => DeliveryIssue::where('status', 'pending')->count()
                        + \App\Models\ExportPickingIssue::where('status', 'pending')->count();
                }
                if ($badges) {
                    $view->with(app(ReadCache::class)->remember('sidebar', implode('-', array_keys($badges)),
                        fn () => array_map(fn ($count) => $count(), $badges)));
                }
            }

            $view->with('avatarInitials', $avatarInitials);
            $view->with('globalSearchFeatures', $globalSearchFeatures);
        });
    }
}
