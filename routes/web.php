<?php

use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', [App\Http\Controllers\WelcomeController::class, 'index'])->middleware('guest')->name('welcome');

// Landing Page Routes
Route::get('/landing', function () {
    return Inertia::render('Landing');
})->middleware('guest')->name('landing');

Route::middleware(['2fa', 'auth', 'is_active'])->group(function () {
    Route::get('/', [App\Http\Controllers\DashboardController::class, 'index'])->name('dashboard');

    // A form someone set aside, kept server-side so it survives a refresh on any
    // device — see App\Http\Controllers\DraftController and the draft store.
    Route::get('/drafts', [App\Http\Controllers\DraftController::class, 'index']);
    Route::put('/drafts/{kind}', [App\Http\Controllers\DraftController::class, 'update']);
    Route::delete('/drafts/{kind}', [App\Http\Controllers\DraftController::class, 'destroy']);

    Route::resource('/sales-orders', App\Http\Controllers\Modules\SalesOrderController::class)->except(['create', 'edit']);
    Route::get('/reports', [App\Http\Controllers\Modules\ReportsController::class, 'index']);
    Route::post('/sales-orders/{id}/adjustment', [App\Http\Controllers\Modules\SalesOrderController::class, 'adjustment']);
    // Where an order stands, step by step. Serves external orders too — they are
    // the same records. Access is checked in the controller.
    Route::get('/sales-orders/{id}/timeline', [App\Http\Controllers\Modules\SalesOrderController::class, 'timeline']);
    Route::post('/sales-orders/{id}/delivery-decision', [App\Http\Controllers\Modules\SalesOrderController::class, 'deliveryDecision']);
    Route::post('/sales-orders/{id}/credit-decision', [App\Http\Controllers\Modules\SalesOrderController::class, 'creditDecision']);
    Route::resource('/sales-orders-external', App\Http\Controllers\Modules\SalesOrderExternalController::class)->except(['create', 'edit']);
    Route::post('/sales-orders-external/{id}/adjustment', [App\Http\Controllers\Modules\SalesOrderExternalController::class, 'adjustment']);
    Route::resource('/ar-invoices', App\Http\Controllers\Modules\ArInvoiceController::class)->except(['create', 'edit']);
    Route::resource('/employees', App\Http\Controllers\Modules\EmployeeController::class)->except(['create', 'edit'])
        ->middlewareFor(['index', 'show'], 'permission:employees,view')
        ->middlewareFor(['store', 'update'], 'permission:employees,encoder')
        ->middlewareFor('destroy', 'permission:employees,admin');
    Route::get('/employees/{id}/incentives-summary', [App\Http\Controllers\Modules\EmployeeController::class, 'incentivesSummary'])
        ->middleware('permission:employees,view');
    // The View Employee modal's at-a-glance figures; each part is further held
    // to the viewer's access to its own module.
    Route::get('/employees/{id}/overview', [App\Http\Controllers\Modules\EmployeeController::class, 'overview'])
        ->middleware('permission:employees,view');
    Route::resource('/customers', App\Http\Controllers\Modules\CustomerController::class)->except(['create', 'edit'])
        ->middlewareFor(['index', 'show'], 'permission:customers,view')
        ->middlewareFor(['store', 'update'], 'permission:customers,encoder')
        ->middlewareFor('destroy', 'permission:customers,admin');
    // The Active switch on the customer list. Same grant as editing.
    Route::patch('/customers/toggle-active/{id}', [App\Http\Controllers\Modules\CustomerController::class, 'toggleActive'])
        ->middleware('permission:customers,encoder');
    Route::get('/customers/{id}/details', [App\Http\Controllers\Modules\CustomerController::class, 'details'])
        ->middleware('permission:customers,view');
    Route::get('/customers/{id}/order-summary', [App\Http\Controllers\Modules\CustomerController::class, 'orderSummary'])
        ->middleware('permission:customers,view');
    Route::get('/customers/{id}/purchase-history', [App\Http\Controllers\Modules\CustomerController::class, 'purchaseHistory'])
        ->middleware('permission:customers,view');
    Route::get('/customers/{id}/issue-history', [App\Http\Controllers\Modules\CustomerController::class, 'issueHistory'])
        ->middleware('permission:customers,view');
    Route::resource('/suppliers', App\Http\Controllers\Libraries\SupplierController::class)->except(['create', 'edit']);
    Route::patch('/suppliers/{id}/toggle-active', [App\Http\Controllers\Libraries\SupplierController::class, 'toggleActive']);
    Route::patch('/suppliers/{id}/toggle-blacklist', [App\Http\Controllers\Libraries\SupplierController::class, 'toggleBlacklist']);
    Route::get('/suppliers/{id}/purchase-order-summary', [App\Http\Controllers\Libraries\SupplierController::class, 'purchaseOrderSummary']);
    Route::get('/suppliers/{id}/stock-return-summary', [App\Http\Controllers\Libraries\SupplierController::class, 'stockReturnSummary']);
    Route::get('/suppliers/{id}/stock-returns', [App\Http\Controllers\Libraries\SupplierController::class, 'stockReturns']);
    Route::resource('/receipts', App\Http\Controllers\Modules\ReceiptController::class)->except(['create', 'edit']);
    // A supervisor authorises a sensitive action with their own credentials.
    // Throttled at the route as well as in the service: this is the one endpoint
    // that takes a password from an already-logged-in session.
    Route::post('/supervisor-authorization', [App\Http\Controllers\SupervisorAuthorizationController::class, 'store'])
        ->middleware('throttle:10,1');

    Route::put('/receipts/{id}/confirm-check', [App\Http\Controllers\Modules\ReceiptController::class, 'confirmCheck']);
    Route::put('/receipts/{id}/turn-over', [App\Http\Controllers\Modules\ReceiptController::class, 'turnOver']);
    // Undoing a payment recorded against the wrong mode. Gated in the
    // controller on receipts/approver, like confirming a cheque.
    Route::put('/receipts/{id}/void', [App\Http\Controllers\Modules\ReceiptController::class, 'void']);
    // Fixing a mis-entered payment mode: voids the wrong receipt (kept, with a
    // reason) and re-records it with the right mode in one transaction. Also
    // approver-gated in the controller, since it voids.
    Route::put('/receipts/{id}/correct-mode', [App\Http\Controllers\Modules\ReceiptController::class, 'correctMode']);

    // A rep's read-only view of the checks they took. No actions here: clearing
    // a check belongs to Accounting, and a rep must not discharge their own.
    Route::get('/sales/check-monitoring', [App\Http\Controllers\Modules\CheckMonitoringController::class, 'index'])
        ->middleware('permission:sales,check_monitoring,view');

    // Remittances are prepared by Sales Reps (not just Administrators) and are
    // gated purely by the granular permission:sales,remittances,* middleware
    // below -- this route must not sit inside a role:Administrator group, or
    // that outer gate 403s every non-Administrator before the permission
    // check is ever reached.
    // only(): the controller implements no create/edit/update, so the full
    // resource registered three routes that threw on any request.
    Route::resource('/remittances', App\Http\Controllers\RemittanceController::class)
        ->only(['index', 'store', 'show', 'destroy'])
        ->middlewareFor(['index', 'show'], 'permission:sales,remittances,view')
        ->middlewareFor('store', 'permission:sales,remittances,encoder')
        ->middlewareFor('destroy', 'permission:sales,remittances,admin');
    Route::post('/remittances/{id}/approve', [App\Http\Controllers\RemittanceController::class, 'approve'])
        ->middleware('permission:sales,remittances,approver')->name('remittances.approve');
    Route::get('/remittances/{id}/print', [App\Http\Controllers\RemittanceController::class, 'printRemittance'])
        ->middleware('permission:sales,remittances,view');
    Route::post('/remittances/{id}/remit', [App\Http\Controllers\RemittanceController::class, 'remit'])
        ->middleware('permission:sales,remittances,approver')->name('remittances.remit');
    // Fix a receipt's payment mode while the remittance is still being verified.
    // Voids + re-records the receipt, so it is gated like the receipt void.
    Route::put('/remittances/{id}/receipts/{receiptId}/correct-mode', [App\Http\Controllers\RemittanceController::class, 'correctReceiptMode'])
        ->middleware('permission:sales,receipts,approver');

    // Make revenue reports available to all authenticated users (not just administrators)
    Route::get('/api/revenue-reports', [App\Http\Controllers\Modules\RevenueReportController::class, 'index']);

    Route::get('/notifications', [\App\Http\Controllers\NotificationController::class, 'index']);
    Route::patch('/notifications/read-all', [\App\Http\Controllers\NotificationController::class, 'markAllRead']);
    Route::patch('/notifications/{id}/read', [\App\Http\Controllers\NotificationController::class, 'markRead']);

    // Approvals inbox. No permission middleware on purpose: ApprovalService
    // filters every source by the caller's own 'approver' grant and re-checks it
    // before acting, so a module gate here would be both redundant and wrong —
    // the page spans several modules and nobody holds all of them.
    // Saves the signed-in user's own theme colour. Open to every user: it
    // changes their screen and nobody else's.
    Route::post('/system-theme', [\App\Http\Controllers\SystemThemeController::class, 'update']);
    // Which roles are responsible for a module, for the in-app guides.
    Route::get('/guides/roles', [\App\Http\Controllers\GuideController::class, 'roles']);
    Route::get('/approvals', [\App\Http\Controllers\ApprovalController::class, 'index']);
    // Registered before the generic {source}/{id} route so it is not captured by it.
    Route::get('/approvals/remittance-detail/{id}', [\App\Http\Controllers\ApprovalController::class, 'remittanceDetail'])->whereNumber('id');
    Route::get('/approvals/{source}/{id}', [\App\Http\Controllers\ApprovalController::class, 'show'])->whereNumber('id');
    Route::post('/approvals/{source}/{id}/decide', [\App\Http\Controllers\ApprovalController::class, 'decide']);

    // Gated by the granular permission: middleware on each route below.
    // Replenishment request workflow
    Route::get('/replenishments', [App\Http\Controllers\Modules\ReplenishmentController::class, 'index'])
        ->middleware('permission:accounting,petty_cash,view');
    Route::post('/replenishments', [App\Http\Controllers\Modules\ReplenishmentController::class, 'store'])
        ->middleware('permission:accounting,petty_cash,encoder');
    Route::get('/replenishments/{id}', [App\Http\Controllers\Modules\ReplenishmentController::class, 'show'])
        ->middleware('permission:accounting,petty_cash,view');
    Route::patch('/replenishments/{id}/submit', [App\Http\Controllers\Modules\ReplenishmentController::class, 'submit'])
        ->middleware('permission:accounting,petty_cash,encoder');
    Route::patch('/replenishments/{id}/approve', [App\Http\Controllers\Modules\ReplenishmentController::class, 'approve'])
        ->middleware('permission:accounting,petty_cash,approver');
    Route::patch('/replenishments/{id}/reject', [App\Http\Controllers\Modules\ReplenishmentController::class, 'reject'])
        ->middleware('permission:accounting,petty_cash,approver');

    // Gated by the granular permission: middleware on each route below.
    Route::resource('/users', App\Http\Controllers\System\UserController::class)->except(['create', 'edit'])
        ->middlewareFor('destroy', 'permission:user_management,admin')
        ->middlewareFor(['index', 'show'], 'permission:user_management,view')
        ->middlewareFor(['store', 'update'], 'permission:user_management,encoder');
    // Route::resource('/libraries/suppliers', App\Http\Controllers\Libraries\SupplierController::class)->except(['create', 'edit']);
    Route::resource('/libraries/roles', App\Http\Controllers\Libraries\RoleController::class)->except(['create', 'edit'])
        ->middlewareFor(['index', 'show'], 'permission:libraries,roles,view')
        ->middlewareFor(['store', 'update'], 'permission:libraries,roles,encoder')
        ->middlewareFor('destroy', 'permission:libraries,roles,admin');
    Route::get('/libraries/roles/{id}/permissions', [App\Http\Controllers\Libraries\RolePermissionController::class, 'show'])
        ->middleware('permission:libraries,roles,view');
    Route::post('/libraries/roles/{id}/permissions', [App\Http\Controllers\Libraries\RolePermissionController::class, 'update'])
        ->middleware('permission:libraries,roles,admin');
    Route::resource('/libraries/brands', App\Http\Controllers\Libraries\BrandController::class)->except(['create', 'edit'])
        ->middlewareFor(['index', 'show'], 'permission:libraries,brands,view')
        ->middlewareFor(['store', 'update'], 'permission:libraries,brands,encoder')
        ->middlewareFor('destroy', 'permission:libraries,brands,admin');
    Route::resource('/libraries/units', App\Http\Controllers\Libraries\UnitController::class)->except(['create', 'edit'])
        ->middlewareFor(['index', 'show'], 'permission:libraries,units,view')
        ->middlewareFor(['store', 'update'], 'permission:libraries,units,encoder')
        ->middlewareFor('destroy', 'permission:libraries,units,admin');
    Route::resource('/libraries/products', App\Http\Controllers\Libraries\ProductController::class)->except(['create', 'edit'])
        ->middlewareFor(['index', 'show'], 'permission:libraries,products,view')
        ->middlewareFor(['store', 'update'], 'permission:libraries,products,encoder')
        ->middlewareFor('destroy', 'permission:libraries,products,admin');
    Route::resource('/libraries/statuses', App\Http\Controllers\Libraries\StatusController::class)->except(['create', 'edit'])
        ->middlewareFor(['index', 'show'], 'permission:libraries,statuses,view')
        ->middlewareFor(['store', 'update'], 'permission:libraries,statuses,encoder')
        ->middlewareFor('destroy', 'permission:libraries,statuses,admin');
    Route::resource('/libraries/positions', App\Http\Controllers\Libraries\PositionController::class)->except(['create', 'edit'])
        ->middlewareFor(['index', 'show'], 'permission:employees,view')
        ->middlewareFor(['store', 'update'], 'permission:employees,encoder')
        ->middlewareFor('destroy', 'permission:employees,admin');
    Route::resource('/libraries/salaries', App\Http\Controllers\Libraries\SalaryController::class)->except(['create', 'edit'])
        ->middlewareFor(['index', 'show'], 'permission:employees,view')
        ->middlewareFor(['store', 'update'], 'permission:employees,encoder')
        ->middlewareFor('destroy', 'permission:employees,admin');
    Route::resource('/libraries/locations', App\Http\Controllers\Libraries\LocationController::class)->except(['create', 'edit'])
        ->middlewareFor(['index', 'show'], 'permission:libraries,locations,view')
        ->middlewareFor(['store', 'update'], 'permission:libraries,locations,encoder')
        ->middlewareFor('destroy', 'permission:libraries,locations,admin');
    Route::resource('/libraries/payroll-items', App\Http\Controllers\Libraries\PayrollItemController::class)->except(['create', 'edit'])
        ->middlewareFor(['show'], 'permission:payroll,payroll_settings,view')
        ->middlewareFor('index', 'permission:payroll,payroll_settings,view')
        ->middlewareFor(['store', 'update'], 'permission:payroll,payroll_settings,encoder')
        ->middlewareFor('destroy', 'permission:payroll,payroll_settings,admin');
    Route::resource('/libraries/packagings', App\Http\Controllers\Libraries\PackagingController::class)->except(['create', 'edit'])
        ->middlewareFor(['index', 'show'], 'permission:libraries,packagings,view')
        ->middlewareFor(['store', 'update'], 'permission:libraries,packagings,encoder')
        ->middlewareFor('destroy', 'permission:libraries,packagings,admin');

    Route::patch('/libraries/products/{id}/toggle-active', [App\Http\Controllers\Libraries\ProductController::class, 'toggleActive'])
        ->middleware('permission:libraries,products,encoder');
    Route::patch('/libraries/positions/{id}/toggle-active', [App\Http\Controllers\Libraries\PositionController::class, 'toggleActive'])
        ->middleware('permission:employees,encoder');
    Route::patch('/libraries/payroll-items/{id}/toggle-active', [App\Http\Controllers\Libraries\PayrollItemController::class, 'toggleActive'])
        ->middleware('permission:payroll,payroll_settings,encoder');


    // Petty cash funds: accounting permissions only, no role gate.
        Route::resource('/accounting/funds', App\Http\Controllers\Libraries\FundController::class)->only(['index', 'store', 'update'])
            ->middlewareFor('index', 'permission:accounting,petty_cash,view')
            ->middlewareFor(['store', 'update'], 'permission:accounting,petty_cash,encoder');
        Route::post('/accounting/funds/{id}/top-up', [App\Http\Controllers\Libraries\FundController::class, 'topUp'])
            ->middleware('permission:accounting,petty_cash,encoder');
        Route::patch('/accounting/funds/{id}/balance', [App\Http\Controllers\Libraries\FundController::class, 'adjustBalance'])
            ->middleware('permission:accounting,petty_cash,approver');
        Route::patch('/accounting/funds/{id}/toggle-active', [App\Http\Controllers\Libraries\FundController::class, 'toggleActive'])
            ->middleware('permission:accounting,petty_cash,encoder');


    // Gated by the granular permission: middleware on each route below.
    Route::get('/inventory', [App\Http\Controllers\InventoryManagementController::class, 'index'])
        ->middleware('permission:inventory,view');
    Route::get('/purchase-orders/next-po-number', [App\Http\Controllers\PurchaseOrderController::class, 'getNextPoNumber'])
        ->middleware('permission:inventory,purchase_orders,encoder');
    Route::resource('/purchase-orders', App\Http\Controllers\PurchaseOrderController::class)->except(['create', 'edit'])
        ->middlewareFor(['index', 'show'], 'permission:inventory,purchase_orders,view')
        ->middlewareFor(['store', 'update'], 'permission:inventory,purchase_orders,encoder')
        ->middlewareFor('destroy', 'permission:inventory,purchase_orders,admin');
    Route::put('/purchase-orders/{id}/status', [App\Http\Controllers\PurchaseOrderController::class, 'updateStatus'])
        ->middleware('permission:inventory,purchase_orders,approver');
    Route::patch('/purchase-orders/{id}/void', [App\Http\Controllers\PurchaseOrderController::class, 'void'])
        ->middleware('permission:inventory,purchase_orders,void');
    Route::resource('/stock-returns', App\Http\Controllers\StockReturnController::class)->except(['create', 'edit'])
        ->middlewareFor(['index', 'show'], 'permission:inventory,stock_returns,view')
        ->middlewareFor(['store', 'update'], 'permission:inventory,stock_returns,encoder')
        ->middlewareFor('destroy', 'permission:inventory,stock_returns,admin')
        ->middlewareFor(['index', 'show'], 'permission:inventory,stock_returns,view')
        ->middlewareFor('store', 'permission:inventory,stock_returns,encoder');
    Route::post('/stock-returns/{id}/approve', [App\Http\Controllers\StockReturnController::class, 'approve'])
        ->middleware('permission:inventory,stock_returns,approver');
    Route::post('/stock-returns/{id}/items/{itemId}/receive', [App\Http\Controllers\StockReturnController::class, 'receiveItem'])
        ->middleware('permission:inventory,stock_returns,approver');
    Route::patch('/stock-returns/{id}/void', [App\Http\Controllers\StockReturnController::class, 'void'])
        ->middleware('permission:inventory,stock_returns,void');
    Route::get('/purchase-orders/{id}/print', [App\Http\Controllers\PurchaseOrderController::class, 'printPO'])
        ->middleware('permission:inventory,purchase_orders,view');
    Route::get('/received-stocks/next-batch-code', [App\Http\Controllers\ReceivedStockController::class, 'getNextBatchCode'])
        ->middleware('permission:inventory,receiving,encoder');
    // Paying a supplier is a separate duty from receiving their goods, so it
    // answers to accounting/accounts_payable rather than inventory/receiving.
    // A warehouse manager can take a delivery in without being able to move money.
    Route::post('/received-stocks/{receivedStock}/pay', [App\Http\Controllers\ReceivedStockController::class, 'pay'])
        ->middleware('permission:accounting,accounts_payable,encoder');
    Route::resource('/received-stocks', App\Http\Controllers\ReceivedStockController::class)->except(['create', 'edit'])
        ->middlewareFor(['index', 'show'], 'permission:inventory,receiving,view')
        ->middlewareFor(['store', 'update'], 'permission:inventory,receiving,encoder')
        ->middlewareFor('destroy', 'permission:inventory,receiving,void');
    Route::resource('inventory-stocks', App\Http\Controllers\InventoryStockController::class)->except(['create', 'edit'])
        ->middlewareFor(['index', 'show'], 'permission:inventory,inventory_stocks,view')
        ->middlewareFor(['store', 'update'], 'permission:inventory,inventory_stocks,encoder')
        ->middlewareFor('destroy', 'permission:inventory,inventory_stocks,admin')
        ->middlewareFor(['index', 'show'], 'permission:inventory,inventory_stocks,view')
        ->middlewareFor('update', 'permission:inventory,inventory_stocks,encoder');
    Route::post('inventory-stocks/adjustment/{id}', [App\Http\Controllers\InventoryAdjustmentController::class, 'store'])
        ->middleware('permission:inventory,inventory_stocks,encoder');
    Route::post('/inventory-stocks/{id}/update-price', [App\Http\Controllers\InventoryStockController::class, 'update'])
        ->middleware('permission:inventory,inventory_stocks,encoder');
    Route::post('/inventory-stocks/conversions', [App\Http\Controllers\ProductConversionController::class, 'store'])
        ->middleware('permission:inventory,inventory_stocks,encoder');
    Route::post('/inventory-stocks/{id}/weight-loss', [App\Http\Controllers\WeightLossController::class, 'store'])
        ->middleware('permission:inventory,inventory_stocks,encoder');
    Route::post('/inventory-stocks/{id}/settings', [App\Http\Controllers\InventoryStockController::class, 'settings'])
        ->middleware('permission:inventory,inventory_stocks,admin');

    // Anyone who can open the price modal (a sales rep at Add Item included) may
    // ask for a price change; it only creates a pending request, and an approver
    // is what actually applies it.
    Route::post('/price-change-requests', [App\Http\Controllers\PriceChangeRequestController::class, 'store']);

    Route::middleware(['role:Administrator,Super Admin'])->group(function () {
        Route::patch('/app-settings/{key}', [App\Http\Controllers\AppSettingController::class, 'update']);
    });

    // Stock position report. Authorised in the controller against
    // inventory/inventory_stocks/view, so anyone who can see stock can report on it.
    Route::get('/inventory-report', [App\Http\Controllers\Modules\InventoryReportController::class, 'index']);

    // Gated by the granular permission: middleware on each route below.
    // Route::get('/receipts', [App\Http\Controllers\Libraries\ReceiptController::class, 'index']);
    // Route::get('/receipts/{id}/print', [App\Http\Controllers\Libraries\ReceiptController::class, 'print']);
    Route::resource('/payroll-settings', App\Http\Controllers\Modules\PayrollSettingController::class)->except(['create', 'edit'])
        ->middlewareFor(['index', 'show'], 'permission:payroll,payroll_settings,view')
        ->middlewareFor(['store', 'update'], 'permission:payroll,payroll_settings,encoder')
        ->middlewareFor('destroy', 'permission:payroll,payroll_settings,admin')
        ->middlewareFor('index', 'permission:payroll,payroll_settings,view')
        ->middlewareFor('update', 'permission:payroll,payroll_settings,encoder');
    Route::get('/payroll-templates/available-employees', [App\Http\Controllers\Modules\PayrollTemplateController::class, 'getAvailableEmployees'])
        ->middleware('permission:payroll,payroll_templates,view');
    Route::resource('/payroll-templates', App\Http\Controllers\Modules\PayrollTemplateController::class)->except(['create', 'edit'])
        ->middlewareFor(['show'], 'permission:payroll,payroll_templates,view')
        ->middlewareFor('index', 'permission:payroll,payroll_templates,view')
        ->middlewareFor(['store', 'update'], 'permission:payroll,payroll_templates,encoder')
        ->middlewareFor('destroy', 'permission:payroll,payroll_templates,admin');
    Route::post('/payroll-templates/{templateId}/add-employees', [App\Http\Controllers\Modules\PayrollTemplateController::class, 'addEmployees'])
        ->middleware('permission:payroll,payroll_templates,encoder');
    Route::delete('/payroll-templates/{templateId}/employees/{employeeId}', [App\Http\Controllers\Modules\PayrollTemplateController::class, 'removeEmployee'])
        ->middleware('permission:payroll,payroll_templates,encoder');
    // index only renders the Payroll page shell, whose tabs each filter themselves
    // by permission, so any payroll grant may open it -- gating it on
    // payroll_processing hid the whole page from a loans-only holder. The payroll
    // list data this same action serves via ?option=lists is Payroll Processing
    // data and keeps that submodule's own gate, enforced in the controller.
    Route::resource('/payrolls', App\Http\Controllers\Modules\PayrollController::class)->except(['create', 'edit'])
        ->middlewareFor('index', 'permission:payroll,*,view')
        ->middlewareFor('show', 'permission:payroll,payroll_processing,view')
        ->middlewareFor(['store', 'update'], 'permission:payroll,payroll_processing,encoder')
        ->middlewareFor('destroy', 'permission:payroll,payroll_processing,admin');
    Route::resource('/loans', App\Http\Controllers\Modules\LoanController::class)->except(['create', 'edit'])
        ->middlewareFor(['show'], 'permission:payroll,loans,view')
        ->middlewareFor('index', 'permission:payroll,loans,view')
        ->middlewareFor(['store', 'update'], 'permission:payroll,loans,encoder')
        ->middlewareFor('destroy', 'permission:payroll,loans,admin');
    Route::resource('/loan-payments', App\Http\Controllers\Modules\LoanPaymentController::class)->except(['create', 'edit'])
        ->middlewareFor(['show'], 'permission:payroll,loans,view')
        ->middlewareFor('index', 'permission:payroll,loans,view')
        ->middlewareFor(['store', 'update'], 'permission:payroll,loans,encoder')
        ->middlewareFor('destroy', 'permission:payroll,loans,admin');

    // Exposes the live cash position, so it needs the same guard as the rest of
    // Cash Management — it previously had no permission middleware at all.
    Route::get('/accounting/cash-on-hand', [App\Http\Controllers\Modules\CashManagementController::class, 'cashOnHand'])
        ->middleware('permission:accounting,cash_management,view');

    // Payment screens live in Inventory and Sales, not just Accounting, so the
    // list of bank accounts they offer as a destination cannot sit behind an
    // accounting grant — doing so left a warehouse manager or sales rep with an
    // empty bank dropdown and no way to record a transfer. The controller
    // authorises against "can record a payment" instead, and withholds balances
    // from anyone who can only collect.
    Route::get('/bank-accounts/payment-options', [App\Http\Controllers\Modules\BankAccountController::class, 'paymentOptions']);

    // Accounting is gated purely by the granular permission:accounting,*
    // middleware below. It deliberately sits outside the role:Administrator
    // group: while it was inside, RoleMiddleware rejected every non-Administrator
    // with 'Unauthorized' before the permission check ran, so accounting grants
    // assigned to a role had no effect at all.
    Route::middleware([])->group(function () {
        Route::get('/accounting', [App\Http\Controllers\Modules\AccountingController::class, 'index'])
            ->middleware('permission:accounting,financial_reports,view');
        Route::get('/accounting/general-ledger', [App\Http\Controllers\Modules\AccountingController::class, 'generalLedger'])
            ->middleware('permission:accounting,financial_reports,view');
        Route::get('/accounting/trial-balance', [App\Http\Controllers\Modules\AccountingController::class, 'trialBalance'])
            ->middleware('permission:accounting,financial_reports,view');
        Route::get('/accounting/profit-loss', [App\Http\Controllers\Modules\AccountingController::class, 'profitLoss'])
            ->middleware('permission:accounting,financial_reports,view');
        Route::get('/accounting/balance-sheet', [App\Http\Controllers\Modules\AccountingController::class, 'balanceSheet'])
            ->middleware('permission:accounting,financial_reports,view');
        Route::get('/accounting/cash-flow', [App\Http\Controllers\Modules\AccountingController::class, 'cashFlowStatement'])
            ->middleware('permission:accounting,financial_reports,view');
        Route::get('/accounting/accounts-receivable', [App\Http\Controllers\Modules\AccountingController::class, 'accountsReceivable'])
            ->middleware('permission:accounting,financial_reports,view');
        Route::get('/accounting/accounts-payable', [App\Http\Controllers\Modules\AccountingController::class, 'accountsPayable'])
            ->middleware('permission:accounting,financial_reports,view');
        Route::get('/accounting/settings', [App\Http\Controllers\Modules\AccountingController::class, 'settings'])
            ->middleware('permission:accounting,chart_of_accounts,view');
        Route::get('/accounting/chart-of-accounts', fn () => redirect('/accounting/settings'))
            ->middleware('permission:accounting,chart_of_accounts,view');
        Route::get('/accounting/bank-accounts', fn () => redirect('/accounting/settings'))
            ->middleware('permission:accounting,chart_of_accounts,view');
        Route::post('/accounting/accounts', [App\Http\Controllers\Modules\AccountingController::class, 'storeAccount'])
            ->middleware('permission:accounting,chart_of_accounts,encoder');
        Route::put('/accounting/accounts/{id}', [App\Http\Controllers\Modules\AccountingController::class, 'updateAccount'])
            ->middleware('permission:accounting,chart_of_accounts,encoder');
        Route::patch('/accounting/accounts/{id}/toggle', [App\Http\Controllers\Modules\AccountingController::class, 'toggleAccount'])
            ->middleware('permission:accounting,chart_of_accounts,encoder');
        Route::delete('/accounting/accounts/{id}', [App\Http\Controllers\Modules\AccountingController::class, 'destroyAccount'])
            ->middleware('permission:accounting,chart_of_accounts,admin');
        Route::get('/accounting/journal-entries', [App\Http\Controllers\Modules\AccountingController::class, 'journalEntries'])
            ->middleware('permission:accounting,journal_entries,view');
        Route::post('/accounting/journal-entries', [App\Http\Controllers\Modules\AccountingController::class, 'storeManualJournal'])
            ->middleware('permission:accounting,journal_entries,encoder');
        Route::get('/accounting/cash-management', [App\Http\Controllers\Modules\CashManagementController::class, 'index'])
            ->middleware('permission:accounting,cash_management,view');
        Route::get('/accounting/check-register', [App\Http\Controllers\Modules\CheckRegisterController::class, 'index'])
            ->middleware('permission:accounting,check_register,view');
        // Confirming and bouncing both move money (or decide that none moved),
        // so they sit a level above merely looking at the register.
        Route::put('/accounting/check-register/{id}/confirm', [App\Http\Controllers\Modules\CheckRegisterController::class, 'confirm'])
            ->middleware('permission:accounting,check_register,approver');
        Route::put('/accounting/check-register/{id}/bounce', [App\Http\Controllers\Modules\CheckRegisterController::class, 'bounce'])
            ->middleware('permission:accounting,check_register,approver');
        // Cancelling withdraws a pending cheque (the customer is paying another
        // way); like confirm/bounce it decides the money, so it sits at approver.
        Route::put('/accounting/check-register/{id}/cancel', [App\Http\Controllers\Modules\CheckRegisterController::class, 'cancel'])
            ->middleware('permission:accounting,check_register,approver');
        // A field transfer is confirmed by receipt id, not by a register row —
        // same act, same gate as confirming a check.
        Route::put('/accounting/check-register/transfers/{receiptId}/confirm', [App\Http\Controllers\Modules\CheckRegisterController::class, 'confirmTransfer'])
            ->middleware('permission:accounting,check_register,approver');
        Route::get('/accounting/petty-cash', [App\Http\Controllers\Modules\PettyCashController::class, 'index'])
            ->middleware('permission:accounting,petty_cash,view');
        Route::post('/accounting/petty-cash/vouchers', [App\Http\Controllers\Modules\PettyCashController::class, 'storeVoucher'])
            ->middleware('permission:accounting,petty_cash,encoder');
        Route::delete('/accounting/petty-cash/vouchers/{id}', [App\Http\Controllers\Modules\PettyCashController::class, 'voidVoucher'])
            ->middleware('permission:accounting,petty_cash,void');
        Route::get('/accounting/expenses', [App\Http\Controllers\Modules\GeneralExpenseController::class, 'index'])
            ->middleware('permission:accounting,expenses,view');
        Route::post('/accounting/expenses', [App\Http\Controllers\Modules\GeneralExpenseController::class, 'store'])
            ->middleware('permission:accounting,expenses,encoder');
        Route::put('/accounting/expenses/{id}', [App\Http\Controllers\Modules\GeneralExpenseController::class, 'update'])
            ->middleware('permission:accounting,expenses,encoder');
        Route::patch('/accounting/expenses/{id}/approve', [App\Http\Controllers\Modules\GeneralExpenseController::class, 'approve'])
            ->middleware('permission:accounting,expenses,approver');
        Route::patch('/accounting/expenses/{id}/void', [App\Http\Controllers\Modules\GeneralExpenseController::class, 'void'])
            ->middleware('permission:accounting,expenses,void');
        Route::delete('/accounting/expenses/{id}', [App\Http\Controllers\Modules\GeneralExpenseController::class, 'destroy'])
            ->middleware('permission:accounting,expenses,admin');
        Route::get('/accounting/bank-reconciliation', [App\Http\Controllers\Modules\BankReconciliationController::class, 'index'])
            ->middleware('permission:accounting,bank_reconciliation,view');
        Route::post('/accounting/bank-reconciliation', [App\Http\Controllers\Modules\BankReconciliationController::class, 'start'])
            ->middleware('permission:accounting,bank_reconciliation,encoder');
        Route::get('/accounting/bank-reconciliation/{id}', [App\Http\Controllers\Modules\BankReconciliationController::class, 'show'])
            ->middleware('permission:accounting,bank_reconciliation,view');
        Route::post('/accounting/bank-reconciliation/{id}/toggle-clear', [App\Http\Controllers\Modules\BankReconciliationController::class, 'toggleClear'])
            ->middleware('permission:accounting,bank_reconciliation,encoder');
        Route::post('/accounting/bank-reconciliation/{id}/finalize', [App\Http\Controllers\Modules\BankReconciliationController::class, 'finalize'])
            ->middleware('permission:accounting,bank_reconciliation,approver');
        Route::delete('/accounting/bank-reconciliation/{id}', [App\Http\Controllers\Modules\BankReconciliationController::class, 'destroy'])
            ->middleware('permission:accounting,bank_reconciliation,admin');
        Route::post('/accounting/fund-transfers', [App\Http\Controllers\Modules\CashManagementController::class, 'storeFundTransfer'])
            ->middleware('permission:accounting,cash_management,encoder');
        Route::delete('/accounting/fund-transfers/{id}', [App\Http\Controllers\Modules\CashManagementController::class, 'destroyFundTransfer'])
            ->middleware('permission:accounting,cash_management,admin');
        Route::post('/accounting/petty-cash/transactions', [App\Http\Controllers\Modules\CashManagementController::class, 'storePettyCashTransaction'])
            ->middleware('permission:accounting,petty_cash,encoder');
        Route::delete('/accounting/petty-cash/transactions/{id}', [App\Http\Controllers\Modules\CashManagementController::class, 'destroyPettyCashTransaction'])
            ->middleware('permission:accounting,petty_cash,admin');
        Route::post('/accounting/bank-deposits', [App\Http\Controllers\Modules\CashManagementController::class, 'storeDeposit'])
            ->middleware('permission:accounting,cash_management,encoder');
        Route::delete('/accounting/bank-deposits/{id}', [App\Http\Controllers\Modules\CashManagementController::class, 'destroyDeposit'])
            ->middleware('permission:accounting,cash_management,admin');
        Route::post('/accounting/bank-withdrawals', [App\Http\Controllers\Modules\CashManagementController::class, 'storeWithdrawal'])
            ->middleware('permission:accounting,cash_management,encoder');
        Route::delete('/accounting/bank-withdrawals/{id}', [App\Http\Controllers\Modules\CashManagementController::class, 'destroyWithdrawal'])
            ->middleware('permission:accounting,cash_management,admin');
        Route::get('/accounting/bank-accounts/list', [App\Http\Controllers\Modules\BankAccountController::class, 'list'])
            ->middleware('permission:accounting,chart_of_accounts,view');
        Route::post('/accounting/bank-accounts', [App\Http\Controllers\Modules\BankAccountController::class, 'store'])
            ->middleware('permission:accounting,chart_of_accounts,encoder');
        Route::put('/accounting/bank-accounts/{id}', [App\Http\Controllers\Modules\BankAccountController::class, 'update'])
            ->middleware('permission:accounting,chart_of_accounts,encoder');
        Route::patch('/accounting/bank-accounts/{id}/toggle', [App\Http\Controllers\Modules\BankAccountController::class, 'toggle'])
            ->middleware('permission:accounting,chart_of_accounts,encoder');
    });

    // Gated by the granular permission: middleware on each route below.
    Route::get('/payrolls/{id}/print', [App\Http\Controllers\Modules\PayrollController::class, 'printPayroll'])
        ->middleware('permission:payroll,payroll_processing,view');
    // Payslips for everyone on the payroll, or one with ?employee_id=.
    Route::get('/payrolls/{id}/payslips', [App\Http\Controllers\Modules\PayrollController::class, 'printPayslips'])
        ->middleware('permission:payroll,payroll_processing,view');
    // The full-page pay statement for one employee on the payroll.
    Route::get('/payrolls/{id}/statement/{employeeId}', [App\Http\Controllers\Modules\PayrollController::class, 'printStatement'])
        ->middleware('permission:payroll,payroll_processing,view');
    Route::get('/sales-incentives', [App\Http\Controllers\Modules\SalesIncentivesController::class, 'index'])
        ->middleware('permission:payroll,payroll_processing,view');
    Route::put('/payrolls/{id}/status', [App\Http\Controllers\Modules\PayrollController::class, 'updateStatus'])
        ->middleware('permission:payroll,payroll_processing,approver');
    // The loan statement: terms, cut-off deduction, payments and balance.
    Route::get('/loans/{id}/print', [App\Http\Controllers\Modules\LoanController::class, 'print'])
        ->middleware('permission:payroll,loans,view');
    // Only a blanket 'view' gate here — approve/reject vs. release require
    // different access levels ('approver' vs 'releaser'), enforced per-status
    // inside LoanClass::updateStatus().
    Route::put('/loans/{id}/status', [App\Http\Controllers\Modules\LoanController::class, 'updateStatus'])
        ->middleware('permission:payroll,loans,view');

    // Contact Management (Guest Messages) has no entry in the permission
    // catalogue, so it stays behind the Administrator role gate.
    Route::middleware(['role:Administrator'])->group(function () {
        Route::resource('/contacts', App\Http\Controllers\Modules\ContactController::class)->except(['create', 'edit']);
        Route::patch('/contacts/{id}/mark-read', [App\Http\Controllers\Modules\ContactController::class, 'markAsRead']);
    });
});

// Public route for submitting contact form from landing page
Route::post('/api/contacts', [App\Http\Controllers\Modules\ContactController::class, 'store']);

require __DIR__.'/auth.php';
