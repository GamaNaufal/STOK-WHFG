<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
// use App\Http\Controllers\BoxController; // DISABLED - fitur tidak dipakai
use App\Http\Controllers\DeliveryAssignController;
use App\Http\Controllers\DeliveryPickController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\StockInputController;
use App\Http\Controllers\StockViewController;
use App\Http\Controllers\StockWithdrawalController;
use Illuminate\Support\Facades\Route;

// Auth Routes
Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
Route::get('/stock-opname-notices', [\App\Http\Controllers\StockOpnameController::class, 'notices'])
    ->middleware(['auth', 'active', \App\Http\Middleware\ReadOnlySession::class])->name('stock-opname-notices');

// Protected Routes
Route::middleware(['auth', 'active', 'features', \App\Http\Middleware\CheckStockFreeze::class])->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/details', [DashboardController::class, 'details'])->name('dashboard.details');

    foreach (['domestic' => ['stock-opname', 'stock-opname.'], 'export' => ['export/stock-opname', 'export.stock-opname.']] as $scope => [$prefix, $name]) {
        Route::prefix($prefix)->name($name)->group(function () use ($scope) {
            $controller = \App\Http\Controllers\StockOpnameController::class;
            Route::get('/', [$controller, 'index'])->defaults('scope', $scope)->name('index');
            Route::post('announce', [$controller, 'announce'])->defaults('scope', $scope)->name('announce');
            Route::post('/', [$controller, 'start'])->defaults('scope', $scope)->name('start');
            Route::get('{opname}', [$controller, 'show'])->whereNumber('opname')->defaults('scope', $scope)->name('show');
            Route::get('{opname}/excel', [$controller, 'export'])->whereNumber('opname')->defaults('scope', $scope)->name('export');
            Route::post('{opname}/scan', [$controller, 'scan'])->whereNumber('opname')->defaults('scope', $scope)->name('scan');
            Route::post('{opname}/refresh', [$controller, 'refresh'])->whereNumber('opname')->defaults('scope', $scope)->name('refresh');
            Route::post('{opname}/finish', [$controller, 'finish'])->whereNumber('opname')->defaults('scope', $scope)->name('finish');
            Route::post('{opname}/pause', [$controller, 'pause'])->whereNumber('opname')->defaults('scope', $scope)->name('pause');
            Route::post('{opname}/resume-schedule', [$controller, 'scheduleResume'])->whereNumber('opname')->defaults('scope', $scope)->name('resume-schedule');
            Route::post('{opname}/resume', [$controller, 'resume'])->whereNumber('opname')->defaults('scope', $scope)->name('resume');
        });
    }

    Route::patch('delivery-announcements/{announcement}/status', [\App\Http\Controllers\DeliveryAnnouncementController::class, 'status'])
        ->whereNumber('announcement')->name('delivery-announcements.status');
    Route::resource('delivery-announcements', \App\Http\Controllers\DeliveryAnnouncementController::class)
        ->parameters(['delivery-announcements' => 'announcement'])->except('destroy');

    // Profile Routes - Available to all authenticated users
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');

    Route::get('part-settings/search', [\App\Http\Controllers\PartSettingController::class, 'search'])->name('part-settings.search');
    Route::resource('part-settings', \App\Http\Controllers\PartSettingController::class)->except(['show']);

    Route::get('/access-management', [\App\Http\Controllers\FeatureAccessController::class, 'index'])->name('access.index');
    Route::put('/access-management', [\App\Http\Controllers\FeatureAccessController::class, 'update'])->name('access.update');

    // Feature access is enforced centrally using config/feature_access.php.
    // Admin Routes - User Management
    Route::group([], function () {
        // CRUD Users (Kelola User)
        Route::resource('users', \App\Http\Controllers\UserController::class);
    });

    // Export locations retain independent permissions and server-selected scope.
    Route::prefix('export')->name('export.')->group(function () {
        Route::get('pallet-print/planned/{deliveryPlan}/{pallet}/details', [\App\Http\Controllers\ExportPalletPrintController::class, 'plannedDetails'])->whereNumber(['deliveryPlan', 'pallet'])->name('pallet-print.planned.details');
        Route::get('pallet-print/planned/{deliveryPlan}/{pallet}/label', [\App\Http\Controllers\ExportPalletPrintController::class, 'plannedLabel'])->whereNumber(['deliveryPlan', 'pallet'])->name('pallet-print.planned.label');
        Route::get('pallet-print/physical/{physical}/details', [\App\Http\Controllers\ExportPalletPrintController::class, 'physicalDetails'])->whereNumber('physical')->name('pallet-print.physical.details');
        Route::get('pallet-print/physical/{physical}/label', [\App\Http\Controllers\ExportPalletPrintController::class, 'physicalLabel'])->whereNumber('physical')->name('pallet-print.physical.label');
        Route::get('locations/search', [\App\Http\Controllers\MasterLocationController::class, 'apiSearchAvailable'])->name('locations.search');
        Route::resource('locations', \App\Http\Controllers\MasterLocationController::class)->except(['show', 'create']);
    });

    Route::prefix('export')->name('export.')->group(function () {
        Route::get('move-pallet', [\App\Http\Controllers\ExportMovePalletController::class, 'index'])->name('move-pallet.index');
        Route::get('move-pallet/search', [\App\Http\Controllers\ExportMovePalletController::class, 'search'])->name('move-pallet.search');
        Route::get('move-pallet/locations', [\App\Http\Controllers\ExportMovePalletController::class, 'locations'])->name('move-pallet.locations');
        Route::post('move-pallet/store', [\App\Http\Controllers\ExportMovePalletController::class, 'store'])->name('move-pallet.store');
        Route::get('merge-pallet', [\App\Http\Controllers\ExportPalletMergeController::class, 'index'])->name('merge.index');
        Route::post('merge-pallet/preview', [\App\Http\Controllers\ExportPalletMergeController::class, 'preview'])->name('merge.preview');
        Route::post('merge-pallet', [\App\Http\Controllers\ExportPalletMergeController::class, 'store'])->name('merge.store');
        Route::get('merge-pallet/result/{token}', [\App\Http\Controllers\ExportPalletMergeController::class, 'result'])->whereUuid('token')->name('merge.result');
        Route::get('delivery-plans/template', [\App\Http\Controllers\ExportDeliveryPlanController::class, 'template'])->name('delivery-plans.template');
        Route::post('delivery-plans/import-excel', [\App\Http\Controllers\ExportDeliveryPlanController::class, 'importExcel'])->name('delivery-plans.import-excel');
        Route::get('delivery-plans/{deliveryPlan}/print', [\App\Http\Controllers\ExportPlanPrintController::class, 'delivery'])->whereNumber('deliveryPlan')->name('delivery-plans.print');
        Route::get('delivery-plans/{deliveryPlan}/deletion-preview', [\App\Http\Controllers\ExportDeliveryPlanController::class, 'deletionPreview'])->whereNumber('deliveryPlan')->name('delivery-plans.deletion-preview');
        Route::get('delivery-plans/{deliveryPlan}/revision', [\App\Http\Controllers\ExportDeliveryPlanController::class, 'revision'])->whereNumber('deliveryPlan')->name('delivery-plans.revision');
        Route::post('delivery-plans/{deliveryPlan}/revision/{revision}', [\App\Http\Controllers\ExportDeliveryPlanController::class, 'applyRevision'])->whereNumber(['deliveryPlan', 'revision'])->name('delivery-plans.revision-apply');
        Route::delete('delivery-plans/{deliveryPlan}/revision/{revision}', [\App\Http\Controllers\ExportDeliveryPlanController::class, 'discardRevision'])->whereNumber(['deliveryPlan', 'revision'])->name('delivery-plans.revision-discard');
        Route::resource('delivery-plans', \App\Http\Controllers\ExportDeliveryPlanController::class);
        Route::get('pallet-plans', [\App\Http\Controllers\ExportPalletPlanController::class, 'index'])->name('pallet-plans.index');
        Route::get('pallet-plans/{deliveryPlan}', [\App\Http\Controllers\ExportPalletPlanController::class, 'show'])->name('pallet-plans.show');
        Route::get('pallet-plans/{deliveryPlan}/edit', [\App\Http\Controllers\ExportPalletPlanController::class, 'edit'])->name('pallet-plans.edit');
        Route::get('pallet-plans/{deliveryPlan}/print', [\App\Http\Controllers\ExportPlanPrintController::class, 'pallets'])->whereNumber('deliveryPlan')->name('pallet-plans.print');
        Route::get('pallet-plans/{deliveryPlan}/pallets/{pallet}/print', [\App\Http\Controllers\ExportPlanPrintController::class, 'pallets'])->whereNumber('deliveryPlan')->whereNumber('pallet')->name('pallet-plans.print-pallet');
        Route::put('pallet-plans/{deliveryPlan}', [\App\Http\Controllers\ExportPalletPlanController::class, 'update'])->name('pallet-plans.update');
        Route::post('pallet-plans/{deliveryPlan}/transition', [\App\Http\Controllers\ExportPalletPlanController::class, 'transition'])->name('pallet-plans.transition');
        Route::post('pallet-plans/{deliveryPlan}/pallets/{pallet}/unconfirm', [\App\Http\Controllers\ExportPalletPlanController::class, 'unconfirm'])->whereNumber('pallet')->name('pallet-plans.unconfirm');
        Route::post('pallet-plans/{deliveryPlan}/pallets/{pallet}/revise', [\App\Http\Controllers\ExportPalletPlanController::class, 'revise'])->whereNumber('pallet')->name('pallet-plans.revise');
        Route::post('pallet-plans/{deliveryPlan}/stock-allocation/{notice}/acknowledge', [\App\Http\Controllers\ExportPalletPlanController::class, 'acknowledgeStock'])->whereNumber('notice')->name('pallet-plans.acknowledge-stock');
        Route::get('fulfillment', [\App\Http\Controllers\ExportFulfillmentController::class, 'index'])->name('fulfillment.index');
        Route::get('fulfillment/placement-queue', [\App\Http\Controllers\ExportFulfillmentController::class, 'placementQueue'])->name('fulfillment.placement-queue');
        Route::controller(\App\Http\Controllers\ExportPalletCalibrationController::class)
            ->prefix('fulfillment/placement-queue/{delivery}/calibration')->name('fulfillment.calibration.')->group(function () {
                Route::get('/', 'edit')->whereNumber('delivery')->name('edit');
                Route::post('preview', 'preview')->whereNumber('delivery')->name('preview');
                Route::put('/', 'save')->whereNumber('delivery')->name('save');
            });
        Route::get('fulfillment/returns/{deliveryPlan}/{position}', [\App\Http\Controllers\ExportFulfillmentController::class, 'returnForm'])->whereNumber(['deliveryPlan', 'position'])->name('fulfillment.returns.show');
        Route::post('fulfillment/returns/{deliveryPlan}/{position}', [\App\Http\Controllers\ExportFulfillmentController::class, 'confirmReturn'])->whereNumber(['deliveryPlan', 'position'])->name('fulfillment.returns.confirm');
        Route::get('fulfillment/placement-queue/{notice}/pallets/{pallet}', [\App\Http\Controllers\ExportReceivingTransactionController::class, 'recommendation'])->whereNumber(['notice', 'pallet'])->name('fulfillment.placement.show');
        Route::post('fulfillment/placement-queue/{notice}/pallets/{pallet}/start', [\App\Http\Controllers\ExportReceivingTransactionController::class, 'startPicking'])->whereNumber(['notice', 'pallet'])->name('fulfillment.placement.start');
        Route::get('fulfillment/placement-queue/{notice}/pallets/{pallet}/print', [\App\Http\Controllers\ExportReceivingTransactionController::class, 'printRecommendation'])->whereNumber(['notice', 'pallet'])->name('fulfillment.placement.print');
        Route::get('fulfillment/placement-queue/pallets/{pallet}', [\App\Http\Controllers\ExportReceivingTransactionController::class, 'previousDeliveryPlacement'])->whereNumber('pallet')->name('fulfillment.placement-legacy');
        Route::get('fulfillment/placement-queue/pallets/{pallet}/print', [\App\Http\Controllers\ExportReceivingTransactionController::class, 'printPreviousDeliveryPlacement'])->whereNumber('pallet')->name('fulfillment.placement-legacy-print');
        Route::get('receiving', [\App\Http\Controllers\ExportStockReceivingController::class, 'index'])->name('receiving.index');
        Route::get('receiving/transactions/{batch}', [\App\Http\Controllers\ExportReceivingTransactionController::class, 'show'])->whereNumber('batch')->name('receiving.transactions.show');
        Route::match(['get', 'post'], 'receiving/transactions/{batch}/print', [\App\Http\Controllers\ExportReceivingTransactionController::class, 'printBatch'])->whereNumber('batch')->name('receiving.transactions.print');
        Route::get('receiving/transactions/box/{stockBox}', [\App\Http\Controllers\ExportReceivingTransactionController::class, 'legacy'])->whereNumber('stockBox')->name('receiving.transactions.legacy');
        Route::match(['get', 'post'], 'receiving/transactions/box/{stockBox}/print', [\App\Http\Controllers\ExportReceivingTransactionController::class, 'printLegacy'])->whereNumber('stockBox')->name('receiving.transactions.legacy-print');
        Route::get('receiving/recommendations/{notice}/pallets/{pallet}', [\App\Http\Controllers\ExportReceivingTransactionController::class, 'recommendation'])->whereNumber(['notice', 'pallet'])->name('receiving.transactions.recommendation');
        Route::post('receiving/recommendations/{notice}/pallets/{pallet}/start-picking', [\App\Http\Controllers\ExportReceivingTransactionController::class, 'startPicking'])->whereNumber(['notice', 'pallet'])->name('receiving.transactions.start-picking');
        Route::get('receiving/recommendations/{notice}/pallets/{pallet}/print', [\App\Http\Controllers\ExportReceivingTransactionController::class, 'printRecommendation'])->whereNumber(['notice', 'pallet'])->name('receiving.transactions.recommendation-print');
        Route::get('stock', [\App\Http\Controllers\ExportStockController::class, 'index'])->name('stock.index');
        Route::get('customers/options', [\App\Http\Controllers\ExportCustomerController::class, 'options'])->name('customers.options');
        Route::get('customers/address-options', [\App\Http\Controllers\ExportCustomerController::class, 'addressOptions'])->name('customers.address-options');
        Route::patch('customers/{customer}/restore', [\App\Http\Controllers\ExportCustomerController::class, 'restore'])->withTrashed()->name('customers.restore');
        Route::resource('customers', \App\Http\Controllers\ExportCustomerController::class)->except(['show']);
        Route::post('stock/customer-reservations', [\App\Http\Controllers\ExportCustomerStockController::class, 'change'])->name('stock.customer-reservations');
        Route::get('stock/legacy-allocations', [\App\Http\Controllers\ExportCustomerStockController::class, 'legacyReview'])->name('stock.legacy-review');
        Route::post('stock/legacy-allocations/{commitment}', [\App\Http\Controllers\ExportCustomerStockController::class, 'resolveLegacy'])->whereNumber('commitment')->name('stock.resolve-legacy');
        Route::post('fulfillment/{deliveryPlan}/customer', [\App\Http\Controllers\ExportCustomerStockController::class, 'link'])->whereNumber('deliveryPlan')->name('customer-delivery.link');
        Route::get('fulfillment/{deliveryPlan}/customer-exceptions', [\App\Http\Controllers\ExportCustomerStockController::class, 'exception'])->whereNumber('deliveryPlan')->name('customer-exceptions.preview');
        Route::post('fulfillment/{deliveryPlan}/customer-exceptions', [\App\Http\Controllers\ExportCustomerStockController::class, 'createException'])->whereNumber('deliveryPlan')->name('customer-exceptions.store');
        Route::post('fulfillment/{deliveryPlan}/customer-exceptions/{exception}/cancel', [\App\Http\Controllers\ExportCustomerStockController::class, 'cancelException'])->whereNumber(['deliveryPlan', 'exception'])->name('customer-exceptions.cancel');
        Route::get('picking-verification', [\App\Http\Controllers\ExportPickingController::class, 'index'])->name('picking.index');
        Route::get('picking-verification/{pallet}', [\App\Http\Controllers\ExportPickingController::class, 'helper'])->whereNumber('pallet')->name('picking.show');
        Route::post('picking-verification/{pallet}/seek', [\App\Http\Controllers\ExportPickingController::class, 'seek'])->whereNumber('pallet')->name('picking.seek');
        Route::get('receiving/picking/{pallet}', [\App\Http\Controllers\ExportPickingController::class, 'show'])->whereNumber('pallet')->name('receiving.picking.show');
        Route::post('receiving/picking/{pallet}/scan', [\App\Http\Controllers\ExportPickingController::class, 'scan'])->whereNumber('pallet')->name('receiving.picking.scan');
        Route::post('receiving/picking/{pallet}/verify', [\App\Http\Controllers\ExportPickingController::class, 'beginVerification'])->whereNumber('pallet')->name('receiving.picking.verify');
        Route::post('receiving/picking/{pallet}/cancel-verification', [\App\Http\Controllers\ExportPickingController::class, 'cancelVerification'])->whereNumber('pallet')->name('receiving.picking.cancel-verification');
        Route::post('receiving/picking/issues/{issue}/return', [\App\Http\Controllers\ExportPickingController::class, 'confirmReturn'])->whereNumber('issue')->name('receiving.picking.return');
        Route::get('stock/export-excel', [\App\Http\Controllers\ExportStockController::class, 'export'])->name('stock.export');
        Route::get('stock/pallets/{pallet}/boxes', [\App\Http\Controllers\ExportStockController::class, 'palletBoxes'])->where('pallet', '[0-9]+|unplaced')->name('stock.pallet-boxes');
        $stockAdmin = \App\Http\Controllers\ExportStockAdminController::class;
        Route::get('stock/box-history', [$stockAdmin, 'history'])->name('stock.box-history');
        Route::get('stock/{stockBox}/manage', [$stockAdmin, 'box'])->whereNumber('stockBox')->name('stock.box-manage');
        Route::patch('stock/{stockBox}', [$stockAdmin, 'updateBox'])->whereNumber('stockBox')->name('stock.box-update');
        Route::delete('stock/{stockBox}', [$stockAdmin, 'deleteBox'])->whereNumber('stockBox')->name('stock.box-delete');
        Route::get('stock/damaged-replacements/{replacement}', [$stockAdmin, 'damagedReplacement'])->whereNumber('replacement')->name('stock.damaged-replacement');
        Route::post('stock/damaged-replacements/{replacement}', [$stockAdmin, 'assignDamagedReplacement'])->whereNumber('replacement')->name('stock.damaged-assign');
        Route::post('stock/box-deletions/preview', [$stockAdmin, 'previewBoxDeletion'])->name('stock.box-delete-batch-preview');
        Route::post('stock/box-deletions', [$stockAdmin, 'deleteBoxBatch'])->name('stock.box-delete-batch-confirm');
        Route::controller(\App\Http\Controllers\StockBoxMoveBatchController::class)->group(function () {
            Route::get('stock/box-moves/destinations', 'destinations')->defaults('scope', 'export')->name('stock.box-move-batch-destinations');
            Route::post('stock/box-moves/preview', 'preview')->defaults('scope', 'export')->name('stock.box-move-batch-preview');
            Route::post('stock/box-moves', 'confirm')->defaults('scope', 'export')->name('stock.box-move-batch-confirm');
        });
        Route::get('stock/pallets/{pallet}/manage', [$stockAdmin, 'pallet'])->whereNumber('pallet')->name('stock.pallet-manage');
        Route::patch('stock/pallets/{pallet}/limit', [$stockAdmin, 'updatePalletLimit'])->whereNumber('pallet')->name('stock.pallet-limit');
        Route::delete('stock/pallets/{pallet}', [$stockAdmin, 'deletePallet'])->whereNumber('pallet')->name('stock.pallet-delete');
        Route::get('stock/{stockBox}', [\App\Http\Controllers\ExportStockController::class, 'show'])->whereNumber('stockBox')->name('stock.show');
        Route::post('receiving/batches', [\App\Http\Controllers\ExportStockReceivingController::class, 'start'])->name('receiving.batches.start');
        Route::get('receiving/batches/{batch}', [\App\Http\Controllers\ExportStockReceivingController::class, 'batchState'])->name('receiving.batches.state');
        Route::post('receiving/batches/{batch}/scan', [\App\Http\Controllers\ExportStockReceivingController::class, 'scan'])->name('receiving.batches.scan');
        Route::delete('receiving/batches/{batch}/items/{item}', [\App\Http\Controllers\ExportStockReceivingController::class, 'remove'])->name('receiving.batches.remove');
        Route::delete('receiving/batches/{batch}', [\App\Http\Controllers\ExportStockReceivingController::class, 'discard'])->name('receiving.batches.discard');
        Route::post('receiving/batches/{batch}/process', [\App\Http\Controllers\ExportStockReceivingController::class, 'process'])->name('receiving.batches.process');
        Route::post('receiving/place-bulk', [\App\Http\Controllers\ExportStockReceivingController::class, 'placeBulk'])->name('receiving.place-bulk');
        Route::post('receiving/check-box', [\App\Http\Controllers\ExportStockReceivingController::class, 'checkBox'])->name('receiving.check-box');
        Route::get('receiving/part', [\App\Http\Controllers\ExportStockReceivingController::class, 'part'])->name('receiving.part');
        Route::post('receiving', [\App\Http\Controllers\ExportStockReceivingController::class, 'store'])->name('receiving.store');
        Route::post('receiving/{stockBox}/place', [\App\Http\Controllers\ExportStockReceivingController::class, 'place'])->name('receiving.place');
        Route::get('fulfillment/{deliveryPlan}', [\App\Http\Controllers\ExportFulfillmentController::class, 'show'])->name('fulfillment.show');
        Route::get('fulfillment/{deliveryPlan}/pallets/{pallet}/ready', [\App\Http\Controllers\ExportFulfillmentActionController::class, 'readyForm'])->name('fulfillment.ready-form');
        Route::post('fulfillment/{deliveryPlan}/pallets/{pallet}/ready', [\App\Http\Controllers\ExportFulfillmentActionController::class, 'ready'])->name('fulfillment.ready');
        Route::match(['get', 'post'], 'fulfillment/{deliveryPlan}/pallets/{pallet}/revision', [\App\Http\Controllers\ExportFulfillmentActionController::class, 'revise'])->name('fulfillment.revise');
        Route::post('fulfillment/{deliveryPlan}/pallets/{pallet}/reduce', [\App\Http\Controllers\ExportFulfillmentActionController::class, 'reduce'])->name('fulfillment.reduce');
        Route::post('fulfillment/{deliveryPlan}/pallets/{pallet}/reopen', [\App\Http\Controllers\ExportFulfillmentActionController::class, 'reopen'])->name('fulfillment.reopen');
        Route::post('fulfillment/{deliveryPlan}/complete', [\App\Http\Controllers\ExportFulfillmentActionController::class, 'complete'])->whereNumber('deliveryPlan')->name('fulfillment.complete');
        Route::get('fulfillment/{deliveryPlan}/cancel', [\App\Http\Controllers\ExportFulfillmentActionController::class, 'cancelForm'])->whereNumber('deliveryPlan')->name('fulfillment.cancel-form');
        Route::post('fulfillment/{deliveryPlan}/cancel', [\App\Http\Controllers\ExportFulfillmentActionController::class, 'cancel'])->whereNumber('deliveryPlan')->name('fulfillment.cancel');
    });

    // Master Locations - Admin Warehouse + Admin IT
    Route::group([], function () {
        Route::resource('locations', \App\Http\Controllers\MasterLocationController::class)
            ->except(['show', 'create']);
    });

    // Stock Input Routes (Warehouse Operator/Admin Warehouse/Admin) - Scan QR Box
    Route::group([], function () {
        Route::get('/stock-input', [StockInputController::class, 'index'])->block(lockSeconds: 10, waitSeconds: 10)->name('stock-input.index');
        Route::post('/stock-input/scan-box', [StockInputController::class, 'scanBox'])->block(lockSeconds: 10, waitSeconds: 10)->name('stock-input.scan-box');
        Route::post('/stock-input/scan-barcode', [StockInputController::class, 'scanBarcode'])->block(lockSeconds: 10, waitSeconds: 10)->name('stock-input.scan-barcode');
        Route::post('/stock-input/scan-part', [StockInputController::class, 'scanPartNumber'])->block(lockSeconds: 10, waitSeconds: 10)->name('stock-input.scan-part');
        Route::get('/stock-input/search-existing-pallet', [StockInputController::class, 'searchExistingPallet'])->middleware(\App\Http\Middleware\ReadOnlySession::class)->name('stock-input.search-existing-pallet');
        Route::post('/stock-input/select-existing-pallet', [StockInputController::class, 'selectExistingPallet'])->block(lockSeconds: 10, waitSeconds: 10)->name('stock-input.select-existing-pallet');
        Route::get('/stock-input/get-pallet-data', [StockInputController::class, 'getCurrentPalletData'])->middleware(\App\Http\Middleware\ReadOnlySession::class)->block(lockSeconds: 10, waitSeconds: 10)->name('stock-input.get-pallet-data');
        Route::post('/stock-input/clear-session', [StockInputController::class, 'clearSession'])->block(lockSeconds: 10, waitSeconds: 10)->name('stock-input.clear-session');
        Route::post('/stock-input/store', [StockInputController::class, 'store'])->block(lockSeconds: 10, waitSeconds: 10)->name('stock-input.store');
        Route::get('/stock-pallets/{pallet}/details/print', [StockViewController::class, 'printPalletDetail'])
            ->whereNumber('pallet')->middleware(\App\Http\Middleware\ReadOnlySession::class)->name('stock-pallets.print');
        Route::get('/stock-pallets/{pallet}/label', \App\Http\Controllers\StockPalletLabelController::class)
            ->whereNumber('pallet')->name('stock-pallets.label');
        Route::get('/stock-input/label-tujuan', [\App\Http\Controllers\StockPalletLabelController::class, 'destination'])
            ->name('stock-input.destination-label');
    });

    // Box Not Full Request (Warehouse Operator/Admin Warehouse/Admin)
    Route::get('/box-not-full/export/{exportRequest}', [\App\Http\Controllers\ExportNotFullController::class, 'show'])->name('box-not-full.export.show');
    Route::post('/box-not-full/export', [\App\Http\Controllers\ExportNotFullController::class, 'store'])->name('box-not-full.export.store');
    Route::post('/box-not-full/export/{exportRequest}/approve', [\App\Http\Controllers\ExportNotFullController::class, 'approve'])->name('box-not-full.export.approve');
    Route::post('/box-not-full/export/{exportRequest}/reject', [\App\Http\Controllers\ExportNotFullController::class, 'reject'])->name('box-not-full.export.reject');
    Route::group([], function () {
        Route::get('/box-not-full', [\App\Http\Controllers\NotFullBoxRequestController::class, 'create'])->name('box-not-full.create');
        Route::post('/box-not-full', [\App\Http\Controllers\NotFullBoxRequestController::class, 'store'])->name('box-not-full.store');
    });

    // Box Not Full Approvals (Supervisi & Admin)
    Route::group([], function () {
        Route::get('/box-not-full/approvals', [\App\Http\Controllers\NotFullBoxRequestController::class, 'approvals'])->name('box-not-full.approvals');
        Route::post('/box-not-full/{id}/approve', [\App\Http\Controllers\NotFullBoxRequestController::class, 'approve'])->name('box-not-full.approve');
        Route::post('/box-not-full/{id}/reject', [\App\Http\Controllers\NotFullBoxRequestController::class, 'reject'])->name('box-not-full.reject');
    });

    // Delivery Stock Routes (Sales, PPC, Warehouse, Admin) - Replaces Stock Withdrawal
    Route::middleware('auth')->group(function () {

        // Main Dashboard (Schedule Only)
        Route::get('/delivery-stock', [\App\Http\Controllers\DeliveryOrderController::class, 'index'])->name('delivery.index');
        Route::post('/delivery-stock/{id}/split', [\App\Http\Controllers\DeliveryOrderController::class, 'split'])->name('delivery.split');
        Route::post('/delivery-stock/{id}/restore-split', [\App\Http\Controllers\DeliveryOrderController::class, 'restoreSplit'])->name('delivery.restore-split');

        // Sales Side (Input & History)
        Route::get('/delivery-stock/sales-input', [\App\Http\Controllers\DeliveryOrderController::class, 'createOrder'])->name('delivery.create');
        Route::post('/delivery-stock/store', [\App\Http\Controllers\DeliveryOrderController::class, 'store'])->name('delivery.store');
        Route::get('/delivery-stock/{id}/edit', [\App\Http\Controllers\DeliveryOrderController::class, 'edit'])->name('delivery.edit');
        Route::put('/delivery-stock/{id}', [\App\Http\Controllers\DeliveryOrderController::class, 'update'])->name('delivery.update');

        // PPC Side (Approvals)
        Route::get('/delivery-stock/approvals', [\App\Http\Controllers\DeliveryOrderController::class, 'pendingApprovals'])->name('delivery.approvals');
        Route::get('/delivery-stock/{id}/approval-impact', [\App\Http\Controllers\DeliveryOrderController::class, 'approvalImpact'])->name('delivery.approval-impact');
        Route::post('/delivery-stock/{id}/status', [\App\Http\Controllers\DeliveryOrderController::class, 'updateStatus'])->name('delivery.status');
        Route::delete('/delivery-stock/{id}', [\App\Http\Controllers\DeliveryOrderController::class, 'destroy'])->name('delivery.destroy');

        // Read-only fulfillment and stock previews. Only picking completion issues stock.
        Route::group([], function () {
            Route::get('/delivery-stock/{id}/fulfill', [StockWithdrawalController::class, 'fulfillOrder'])->name('delivery.fulfill');
            Route::get('/delivery-stock/{id}/fulfill-data', [\App\Http\Controllers\DeliveryOrderController::class, 'fulfillData'])->name('delivery.fulfill-data');
            Route::post('/stock-withdrawal/search', [StockWithdrawalController::class, 'searchParts'])->name('stock-withdrawal.search');
            Route::post('/stock-withdrawal/preview', [StockWithdrawalController::class, 'preview'])->name('stock-withdrawal.preview');
        });

        // Picklist + Scan Flow
        Route::get('/delivery-stock/picking-verification', [DeliveryPickController::class, 'verificationIndex'])->name('delivery.pick.verification');
        Route::post('/delivery-stock/{id}/start-verification', [DeliveryPickController::class, 'startVerification'])->name('delivery.pick.start-verification');
        Route::post('/delivery-stock/{id}/start-pick', [DeliveryPickController::class, 'startPick'])->name('delivery.pick.start');
        Route::get('/delivery-stock/{order}/pick/{session}/pdf', [DeliveryPickController::class, 'pdf'])->name('delivery.pick.pdf');
        Route::get('/delivery-stock/{order}/pick/{session}/print-preview', [DeliveryPickController::class, 'printPreview'])->name('delivery.pick.print-preview');
        Route::get('/delivery-stock/{order}/pick/{session}/verify', [DeliveryPickController::class, 'showVerificationScan'])->name('delivery.pick.verify');
        Route::get('/delivery-stock/{order}/pick/{session}/scan', [DeliveryPickController::class, 'showScan'])->name('delivery.pick.scan');
        Route::post('/delivery-pick/{session}/cancel', [DeliveryPickController::class, 'cancel'])->name('delivery.pick.cancel');
        Route::post('/delivery-pick/{session}/verify-scan', [DeliveryPickController::class, 'verifyScanBox'])->name('delivery.pick.verify.scan');
        Route::post('/delivery-pick/{session}/verification-activity', [DeliveryPickController::class, 'verificationActivity'])->name('delivery.pick.verify.activity');
        Route::post('/delivery-pick/{session}/scan', [DeliveryPickController::class, 'scanBox'])->name('delivery.pick.scan.submit');
        Route::post('/delivery-pick/{session}/complete', [DeliveryPickController::class, 'complete'])->name('delivery.pick.complete');

    });

    // Merge Pallet Routes (Warehouse Operator + Admin Warehouse + Admin)
    Route::group([], function () {
        Route::get('/merge-pallet', [\App\Http\Controllers\MergePalletController::class, 'index'])->name('merge-pallet.index');
        Route::get('/merge-pallet/search', [\App\Http\Controllers\MergePalletController::class, 'searchPallet'])->name('merge-pallet.search');
        Route::post('/merge-pallet/store', [\App\Http\Controllers\MergePalletController::class, 'store'])->name('merge-pallet.store');
        Route::get('/move-pallet', [\App\Http\Controllers\MovePalletController::class, 'index'])->name('move-pallet.index');
        Route::get('/move-pallet/search', [\App\Http\Controllers\MovePalletController::class, 'searchPallet'])->name('move-pallet.search');
        Route::post('/move-pallet/store', [\App\Http\Controllers\MovePalletController::class, 'store'])->name('move-pallet.store');
    });

    // Stock View Routes (Warehouse Operator, PPC, Admin Warehouse, Supervisi, Admin)
    Route::group([], function () {
        Route::get('/stock-view', [StockViewController::class, 'index'])->name('stock-view.index');
        Route::get('/stock-view/suggestions', [StockViewController::class, 'suggestions'])
            ->middleware(\App\Http\Middleware\ReadOnlySession::class)->name('stock-view.suggestions');
        Route::get('/stock-view/export-part', [StockViewController::class, 'exportByPart'])->name('stock-view.export-part');
        Route::get('/stock-view/export-box-id', [StockViewController::class, 'exportByBoxId'])->name('stock-view.export-box-id');
        Route::get('/stock-view/export-pallet', [StockViewController::class, 'exportByPallet'])->name('stock-view.export-pallet');
        Route::get('/stock-view/boxes/{boxId}/history', [StockViewController::class, 'boxHistory'])->name('stock-view.box-history');
        Route::get('/stock-view/pallets/{palletId}/history', [StockViewController::class, 'palletHistory'])->name('stock-view.pallet-history');
    });

    // Delivery Assignment Routes (Warehouse Operator, Admin Warehouse, Admin)
    Route::group([], function () {
        Route::get('/delivery-assign', [DeliveryAssignController::class, 'index'])->name('delivery-assign.index');
        Route::get('/delivery-assign/delivery-orders/{deliveryOrderId}/parts', [DeliveryAssignController::class, 'deliveryOrderParts'])->name('delivery-assign.delivery-order-parts');
        Route::get('/delivery-assign/search', [DeliveryAssignController::class, 'search'])->name('delivery-assign.search');
        Route::get('/delivery-assign/pallets/search', [DeliveryAssignController::class, 'searchPalletsForNewBoxInput'])->name('delivery-assign.search-new-box-pallets');
        Route::get('/delivery-assign/pallets/{palletId}/boxes', [DeliveryAssignController::class, 'palletBoxes'])->name('delivery-assign.pallet-boxes');
        Route::post('/delivery-assign/preview', [DeliveryAssignController::class, 'preview'])->name('delivery-assign.preview');
        Route::post('/delivery-assign/assign', [DeliveryAssignController::class, 'assign'])->name('delivery-assign.assign');
    });

    Route::group([], function () {
        Route::post('/stock-view/boxes/{boxId}/update', [StockViewController::class, 'updateBox'])->name('stock-view.box-update');
    });

    Route::group([], function () {
        Route::post('/stock-view/box-deletions/preview', [StockViewController::class, 'previewBoxDeletion'])->name('stock-view.box-delete-batch-preview');
        Route::post('/stock-view/box-deletions', [StockViewController::class, 'deleteBoxBatch'])->name('stock-view.box-delete-batch-confirm');
        Route::controller(\App\Http\Controllers\StockBoxMoveBatchController::class)->group(function () {
            Route::get('/stock-view/box-moves/destinations', 'destinations')->defaults('scope', 'local')->name('stock-view.box-move-batch-destinations');
            Route::post('/stock-view/box-moves/preview', 'preview')->defaults('scope', 'local')->name('stock-view.box-move-batch-preview');
            Route::post('/stock-view/box-moves', 'confirm')->defaults('scope', 'local')->name('stock-view.box-move-batch-confirm');
        });
        Route::delete('/stock-view/boxes/{boxId}', [StockViewController::class, 'deleteBox'])->name('stock-view.box-delete');
        Route::delete('/stock-view/pallets/{palletId}', [StockViewController::class, 'deletePallet'])->name('stock-view.pallet-delete');
    });

    // Reports - Supervisi + Admin IT
    Route::group([], function () {
        foreach ([
            'audit' => ['/audit-trail/export-jobs', 'audit.jobs.'],
            'shipment' => ['/reports/shipment-export-jobs', 'reports.shipment-jobs.'],
        ] as $kind => [$path, $prefix]) {
            $controller = \App\Http\Controllers\ReportExportController::class;
            Route::post($path, [$controller, 'start'])->defaults('kind', $kind)->name($prefix.'start.export');
            Route::get($path.'/{report}', [$controller, 'status'])->whereUuid('report')->defaults('kind', $kind)->name($prefix.'status.export');
            Route::get($path.'/{report}/file', [$controller, 'file'])->whereUuid('report')->defaults('kind', $kind)->name($prefix.'file.export');
            Route::post($path.'/{report}/retry', [$controller, 'retry'])->whereUuid('report')->defaults('kind', $kind)->name($prefix.'retry.export');
        }
        Route::get('/reports/shipments/{shipment}/export', [\App\Http\Controllers\ShipmentReportController::class, 'export'])->name('reports.shipments.export');
        Route::get('/reports/shipments/{shipment}', [\App\Http\Controllers\ShipmentReportController::class, 'show'])->name('reports.shipments.show');
        Route::get('/reports/withdrawal', [ReportController::class, 'withdrawalReport'])->name('reports.withdrawal');
        Route::get('/reports/shipment-support/{component}', [\App\Http\Controllers\ShipmentReportController::class, 'support'])
            ->whereIn('component', ['summary', 'operators'])->middleware(\App\Http\Middleware\ReadOnlySession::class)->name('reports.shipment-support');
        Route::get('/reports/stock-input', [ReportController::class, 'stockInputReport'])->name('reports.stock-input');
        Route::get('/reports/records', [\App\Http\Controllers\WarehouseReportController::class, 'index'])->name('reports.records');
        Route::get('/reports/records/operators', [\App\Http\Controllers\WarehouseReportController::class, 'operators'])
            ->middleware(\App\Http\Middleware\ReadOnlySession::class)->name('reports.records.operators');
        Route::get('/reports/records/export', [\App\Http\Controllers\WarehouseReportController::class, 'export'])->name('reports.records.export');
        Route::get('/reports/records/{record}', [\App\Http\Controllers\WarehouseReportController::class, 'detail'])->whereNumber('record')->name('reports.records.detail');
        Route::get('/reports/operational/export', [ReportController::class, 'exportOperationalExcel'])->name('reports.operational.export');

        Route::get('/expired-box', [\App\Http\Controllers\ExpiredBoxController::class, 'index'])->name('expired-box.index');
        Route::prefix('export/expired-box')->name('export.expired-box.')->controller(\App\Http\Controllers\ExpiredBoxWorkspaceController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/new', 'create')->name('transactions.create');
            Route::get('/bulk/review', 'review')->name('bulk.review');
            Route::post('/bulk', 'store')->name('bulk.store');
            Route::get('/transactions/{transaction}', 'show')->name('transactions.show');
            Route::post('/transactions/{transaction}', 'update')->name('transactions.update');
            Route::post('/transactions/{transaction}/scan', 'scan')->name('transactions.scan');
            Route::get('/handling/{handling}', 'handling')->name('show');
            Route::get('/handling/{handling}/trace', 'trace')->name('trace');
        });
        Route::get('/expired-box/new', [\App\Http\Controllers\ExpiredBoxTransactionController::class, 'create'])->name('expired-box.transactions.create');
        Route::get('/expired-box/transactions/{transaction}', [\App\Http\Controllers\ExpiredBoxTransactionController::class, 'show'])->name('expired-box.transactions.show');
        Route::post('/expired-box/transactions/{transaction}', [\App\Http\Controllers\ExpiredBoxTransactionController::class, 'update'])->name('expired-box.transactions.update');
        Route::post('/expired-box/transactions/{transaction}/scan', [\App\Http\Controllers\ExpiredBoxTransactionController::class, 'scan'])->name('expired-box.transactions.scan');
        Route::get('/expired-box/transactions/{transaction}/print', [\App\Http\Controllers\ExpiredBoxTransactionController::class, 'print'])->name('expired-box.transactions.print');
        Route::get('/expired-box/bulk/review', [\App\Http\Controllers\ExpiredBoxController::class, 'bulkReview'])->name('expired-box.bulk.review');
        Route::post('/expired-box/bulk', [\App\Http\Controllers\ExpiredBoxController::class, 'bulkStore'])->name('expired-box.bulk.store');
        Route::post('/expired-box/{box}/handle', [\App\Http\Controllers\ExpiredBoxController::class, 'handle'])->name('expired-box.handle');
        Route::get('/expired-box/handling/{handling}', [\App\Http\Controllers\ExpiredBoxController::class, 'show'])->name('expired-box.show');
        Route::post('/expired-box/handling/{handling}/qa', [\App\Http\Controllers\ExpiredBoxController::class, 'qa'])->name('expired-box.qa');
        Route::post('/expired-box/handling/{handling}/packing', [\App\Http\Controllers\ExpiredBoxController::class, 'packing'])->name('expired-box.packing');
        Route::post('/expired-box/handling/{handling}/receive', [\App\Http\Controllers\ExpiredBoxController::class, 'receive'])->name('expired-box.receive');
        Route::get('/expired-box/handling/{handling}/print', [\App\Http\Controllers\ExpiredBoxController::class, 'print'])->name('expired-box.print');
        Route::get('/expired-box/handling/{handling}/trace', [\App\Http\Controllers\ExpiredBoxController::class, 'trace'])->name('expired-box.trace');

        // Audit Trail Report
        Route::get('/audit-trail', [\App\Http\Controllers\AuditController::class, 'index'])->name('audit.index');
        Route::get('/audit-trail/support/{component}', [\App\Http\Controllers\AuditController::class, 'support'])
            ->whereIn('component', ['summary', 'operators'])->middleware(\App\Http\Middleware\ReadOnlySession::class)->name('audit.support');
        Route::get('/audit-trail/export', [\App\Http\Controllers\AuditController::class, 'export'])->name('audit.export');
        Route::get('/audit-trail/{log}', [\App\Http\Controllers\AuditController::class, 'show'])->whereNumber('log')->name('audit.show');

        // Export
        Route::get('/reports/withdrawal-export', [ReportController::class, 'exportWithdrawalCsv'])->name('reports.withdrawal.export');
        Route::get('/reports/stock-input-export', [ReportController::class, 'exportStockInputCsv'])->name('reports.stock-input.export');
    });

    // Scan Issue Notifications (Admin Warehouse + Admin IT)
    Route::group([], function () {
        Route::get('/delivery-scan-issues', [DeliveryPickController::class, 'issues'])->name('delivery.pick.issues');
        Route::post('/delivery-scan-issues/export/{issue}/approve', [\App\Http\Controllers\ExportPickingIssueController::class, 'approve'])->whereNumber('issue')->name('delivery.pick.export-issue.approve');
        Route::post('/delivery-scan-issues/export/{issue}/input-error', [\App\Http\Controllers\ExportPickingIssueController::class, 'resolveInputError'])->whereNumber('issue')->name('delivery.pick.export-issue.input-error');
        Route::post('/delivery-scan-issues/{issue}/approve', [DeliveryPickController::class, 'approveIssue'])->name('delivery.pick.issue.approve');
        Route::get('/delivery-completions/{completion}/redo-options', [DeliveryPickController::class, 'redoOptions'])->name('delivery.pick.redo-options');
        Route::post('/delivery-completions/{completion}/redo', [DeliveryPickController::class, 'redo'])->name('delivery.pick.redo');
    });

    Route::group([], function () {
        Route::get('/delivery-locks', [DeliveryPickController::class, 'lockManagement'])->name('delivery.pick.locks');
        Route::post('/delivery-locks/{session}/terminate', [DeliveryPickController::class, 'terminateLock'])->name('delivery.pick.lock.terminate');
    });

    // API Routes (Accessible by auth users, usually consumed by frontend scripts on allowed pages)
    Route::get('/api/stock/by-part', [StockViewController::class, 'apiGetStockByPart'])->name('api.stock.by-part');
    Route::get('/api/stock/part-detail/{partNumber}', [StockViewController::class, 'apiGetPartDetail'])->name('api.stock.part-detail');
    Route::get('/api/stock/pallet-detail/{palletId}', [StockViewController::class, 'apiGetPalletDetail'])->name('api.stock.pallet-detail');
    Route::get('/api/locations/search', [\App\Http\Controllers\MasterLocationController::class, 'apiSearchAvailable'])->middleware(\App\Http\Middleware\ReadOnlySession::class)->name('api.locations.search'); // Search Available Locations

});
