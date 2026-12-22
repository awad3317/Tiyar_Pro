<?php

use App\Http\Controllers\ExternalPartnerPortalController;
use App\Http\Controllers\PageController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Office\DashboardController;
use App\Http\Controllers\Office\ParcelController;
use App\Http\Controllers\Office\OutgoingParcelController;
use App\Http\Controllers\Office\IncomingTransitParcelController;
use App\Http\Controllers\Office\WhatsAppSettingsController;
use App\Http\Controllers\Office\BulkWhatsAppController;
use App\Http\Controllers\Office\FavoriteCustomerController;
use App\Http\Controllers\Office\Auth\LoginController;
use App\Http\Controllers\Office\ExternalPartnerLinkController;
use App\Http\Controllers\Office\ShipmentController;
use App\Http\Controllers\Office\GlobalSearchController;

use App\Http\Controllers\Admin\AuthController as AdminAuthController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\OfficeController as AdminOfficeController;
use App\Http\Controllers\Admin\ParcelController as AdminParcelController;
use App\Http\Controllers\Admin\WhatsappInstanceController as AdminWhatsappInstanceController;
use App\Http\Controllers\Admin\FeatureController as AdminFeatureController;
use App\Http\Controllers\Admin\FavoriteCustomerController as AdminFavoriteCustomerController;
use App\Http\Controllers\Admin\AccountantController as AdminAccountantController;
use App\Http\Controllers\Admin\ManifestController as AdminManifestController;
use App\Http\Controllers\Admin\ParcelEditLogController as AdminParcelEditLogController;
use App\Http\Controllers\Accountant\AuthController as AccountantAuthController;
use App\Http\Controllers\Accountant\DashboardController as AccountantDashboardController;
use App\Http\Controllers\Accountant\ParcelController as AccountantParcelController;
use App\Http\Controllers\Accountant\ManifestController as AccountantManifestController;



Route::get('/', [PageController::class, 'index'])->name('home');
Route::get('/about', [PageController::class, 'about'])->name('about');
Route::get('/portfolio', [PageController::class, 'portfolio'])->name('portfolio');
Route::get('/services', [PageController::class, 'services'])->name('services');
Route::get('/stats', [PageController::class, 'stats'])->name('stats');

Route::get('/login', fn() => redirect()->route('office.login'))->name('login');

/*
|--------------------------------------------------------------------------
| مسارات لوحة تحكم الإدارة المركزية (Super Admin)
|--------------------------------------------------------------------------
| معزولة تماماً وتعتمد على حارس auth:web وجدول users
*/
Route::prefix('admin')->name('admin.')->group(function () {

    // مسارات الزوار (غير المسجلين)
    Route::middleware('guest:web')->group(function () {
        Route::get('/login', [AdminAuthController::class, 'showLoginForm'])->name('login');
        Route::post('/login', [AdminAuthController::class, 'login'])->name('login.submit');
    });

    // مسارات المسؤولين المسجلين (auth:web)
    Route::middleware('auth:web')->group(function () {
        Route::post('/logout', [AdminAuthController::class, 'logout'])->name('logout');

        // لوحة التحكم الرئيسية والإحصائيات
        Route::get('/dashboard', [AdminDashboardController::class, 'index'])->name('dashboard');

        // إدارة المكاتب
        Route::resource('offices', AdminOfficeController::class);
        Route::get('/offices/{office}/features', [AdminOfficeController::class, 'features'])->name('offices.features');
        Route::put('/offices/{office}/features', [AdminOfficeController::class, 'updateFeatures'])->name('offices.features.update');
        Route::post('/offices/{office}/toggle-status', [AdminOfficeController::class, 'toggleStatus'])->name('offices.toggle_status');
        Route::post('/offices/{office}/toggle-daily-report', [AdminOfficeController::class, 'toggleDailyReport'])->name('offices.toggle_daily_report');
        Route::post('/offices/{office}/send-test-report', [AdminOfficeController::class, 'sendTestDailyReport'])->name('offices.send_test_daily_report');
        Route::post('/offices/{office}/update-password', [AdminOfficeController::class, 'updatePassword'])->name('offices.update_password');

        // إدارة كتالوج المميزات العامة
        Route::get('/features', [AdminFeatureController::class, 'index'])->name('features.index');
        Route::post('/features', [AdminFeatureController::class, 'store'])->name('features.store');
        Route::put('/features/{feature}', [AdminFeatureController::class, 'update'])->name('features.update');
        Route::post('/features/sync-all', [AdminFeatureController::class, 'syncAll'])->name('features.sync_all');

        // أدوات الواتساب المباشرة للمكتب (AJAX)
        Route::prefix('offices/{office}/whatsapp')->name('offices.whatsapp.')->group(function () {
            Route::get('/status', [AdminOfficeController::class, 'whatsappStatus'])->name('status');
            Route::post('/connect', [AdminOfficeController::class, 'whatsappConnect'])->name('connect');
            Route::get('/qr', [AdminOfficeController::class, 'whatsappQr'])->name('qr');
            Route::post('/pairing-code', [AdminOfficeController::class, 'whatsappPairingCode'])->name('pairing_code');
            Route::post('/disconnect', [AdminOfficeController::class, 'whatsappDisconnect'])->name('disconnect');
        });

        // مراقبة الطرود الشاملة (المستلمة والمرسلة)
        Route::get('/parcels', [AdminParcelController::class, 'index'])->name('parcels.index');
        Route::patch('/parcels/{parcel}/status', [AdminParcelController::class, 'updateStatus'])->name('parcels.update_status');
        Route::delete('/parcels/{parcel}', [AdminParcelController::class, 'destroy'])->name('parcels.destroy');
        Route::patch('/outgoing-parcels/{outgoingParcel}/status', [AdminParcelController::class, 'updateOutgoingStatus'])->name('outgoing_parcels.update_status');
        Route::delete('/outgoing-parcels/{outgoingParcel}', [AdminParcelController::class, 'destroyOutgoing'])->name('outgoing_parcels.destroy');

        // العملاء المميزين للمكاتب
        Route::get('/favorite-customers', [AdminFavoriteCustomerController::class, 'index'])->name('favorite_customers.index');

        // إدارة المحاسبين والرقابة على كشوفات السائقين وسجل تعديلات الطرود
        Route::get('/accountants', [AdminAccountantController::class, 'index'])->name('accountants.index');
        Route::post('/accountants', [AdminAccountantController::class, 'store'])->name('accountants.store');
        Route::put('/accountants/{accountant}', [AdminAccountantController::class, 'update'])->name('accountants.update');
        Route::post('/accountants/{accountant}/toggle-status', [AdminAccountantController::class, 'toggleStatus'])->name('accountants.toggle_status');
        Route::delete('/accountants/{accountant}', [AdminAccountantController::class, 'destroy'])->name('accountants.destroy');

        Route::get('/manifests', [AdminManifestController::class, 'index'])->name('manifests.index');
        Route::get('/manifests/{id}', [AdminManifestController::class, 'show'])
            ->whereNumber('id')
            ->name('manifests.show');

        Route::get('/parcel-edit-logs', [AdminParcelEditLogController::class, 'index'])->name('parcel_edit_logs.index');

        // إدارة الـ Instances للواتساب
        Route::resource('whatsapp-instances', AdminWhatsappInstanceController::class)->names('whatsapp_instances');
        Route::post('/whatsapp-instances/{whatsapp_instance}/toggle-status', [AdminWhatsappInstanceController::class, 'toggleStatus'])->name('whatsapp_instances.toggle_status');
        Route::post('/whatsapp-instances/{whatsapp_instance}/assign-office', [AdminWhatsappInstanceController::class, 'assignToOffice'])->name('whatsapp_instances.assign_office');
    });
});


Route::prefix('office')->name('office.')->group(function () {

    // مسارات الزوار (غير المسجلين)
    Route::middleware('guest:office')->group(function () {
        Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
        Route::post('/login', [LoginController::class, 'login'])->name('login.submit');
    });

    // مسارات المسجلين (داخل جلسة المكتب)
    Route::middleware('auth:office')->group(function () {
        Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

        // لوحة التحكم وتطبيق الطرود الرئيسي
        Route::get('/parcels', [ParcelController::class, 'index'])->name('parcels.index');
        Route::post('/parcels', [ParcelController::class, 'store'])->name('parcels.store');
        Route::post('/parcels/quick-send-sms', [ParcelController::class, 'quickSendSms'])->name('parcels.quick_send_sms');
        Route::post('/parcels/quick-send-single', [ParcelController::class, 'quickSendSingle'])->name('parcels.quick_send_single');
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('/global-search', GlobalSearchController::class)->name('global-search');

        // حالة بوابة الرسائل النصية وإعادة الإرسال بعد الشحن + إعدادات وتأكيد بوابة تيار SMS المحلية
        Route::get('/sms-gateway/status', [ParcelController::class, 'getSmsGatewayStatus'])->name('sms_gateway.status');
        Route::post('/sms-gateway/confirm-recharge', [ParcelController::class, 'confirmRechargeAndRetryToday'])->name('sms_gateway.confirm_recharge');
        Route::get('/local-sms/config', [ParcelController::class, 'getLocalSmsConfig'])->name('local-sms.config');
        Route::post('/parcels/{parcel}/local-sms-result', [ParcelController::class, 'reportLocalSmsResult'])->name('parcels.local-sms-result');

        // صفحة العملاء المميزين (PWA)
        Route::get('/favorite-customers', [FavoriteCustomerController::class, 'page'])->name('favorite_customers.index');

        // قسم الطرود الصادرة (محمي بتفعيل الميزة outgoing_parcels)
        Route::middleware('office.feature:outgoing_parcels')
            ->prefix('outgoing-parcels')
            ->name('outgoing-parcels.')
            ->group(function () {
                Route::get('/', [OutgoingParcelController::class, 'index'])->name('index');
                Route::get('/bootstrap', [OutgoingParcelController::class, 'bootstrap'])->name('bootstrap');
                Route::post('/sync', [OutgoingParcelController::class, 'sync'])->name('sync');
                Route::post('/', [OutgoingParcelController::class, 'store'])->name('store');
                Route::put('/{outgoingParcel}', [OutgoingParcelController::class, 'update'])->name('update');
                Route::post('/{outgoingParcel}/dispatch', [OutgoingParcelController::class, 'dispatch'])->name('dispatch');
                Route::post('/{outgoingParcel}/deliver-external', [OutgoingParcelController::class, 'deliverExternal'])->name('deliver-external');
                Route::post('/{outgoingParcel}/detach-shipment', [OutgoingParcelController::class, 'detachShipment'])->name('detach-shipment');
                Route::post('/{outgoingParcel}/cancel', [OutgoingParcelController::class, 'cancel'])->name('cancel');
                Route::get('/{outgoingParcel}/receipt', [ShipmentController::class, 'printParcelReceipt'])->name('receipt');
            });

        // الطرود القادمة في الطريق إلى هذا المكتب (متاحة لجميع المكاتب المسجلة)
        Route::prefix('transit-parcels')
            ->name('transit-parcels.')
            ->group(function () {
                Route::get('/', [IncomingTransitParcelController::class, 'index'])->name('index');
                Route::post('/{outgoingParcel}/receive', [IncomingTransitParcelController::class, 'receive'])->name('receive');
            });

        // الشحنات المرسلة (محمية بميزة sent_shipments)
        Route::middleware('office.feature:sent_shipments')
            ->prefix('shipments/sent')
            ->name('shipments.sent.')
            ->group(function () {
                Route::get('/', [ShipmentController::class, 'sentIndex'])->name('index');
                Route::post('/', [ShipmentController::class, 'store'])->name('store');
                Route::get('/bootstrap', [ShipmentController::class, 'bootstrapSent'])->name('bootstrap');
                Route::post('/sync', [ShipmentController::class, 'syncSent'])->name('sync');
                Route::post('/lookup-parcel', [ShipmentController::class, 'lookupParcel'])->name('lookup');
                Route::get('/{shipment}', [ShipmentController::class, 'showSent'])->name('show');
                Route::get('/{shipment}/print', [ShipmentController::class, 'printSent'])->name('print');
                Route::post('/{shipment}/dispatch', [ShipmentController::class, 'dispatch'])->name('dispatch');
                Route::post('/{shipment}/cancel', [ShipmentController::class, 'cancel'])->name('cancel');
                Route::post('/{shipment}/parcels/attach', [ShipmentController::class, 'attachParcels'])->name('attach-parcels');
                Route::post('/{shipment}/parcels/{outgoingParcel}/detach', [ShipmentController::class, 'detachParcel'])->name('detach-parcel');
            });

        // الشحنات المستلمة (متاحة لجميع المكاتب المسجلة)
        Route::prefix('shipments/received')
            ->name('shipments.received.')
            ->group(function () {
                Route::get('/', [ShipmentController::class, 'receivedIndex'])->name('index');
                Route::get('/{shipment}', [ShipmentController::class, 'showReceived'])->name('show');
                Route::post('/{shipment}/receive-parcel', [ShipmentController::class, 'receiveParcel'])->name('receive-parcel');
                Route::post('/{shipment}/reject', [ShipmentController::class, 'rejectReceived'])->name('reject');
            });

        // روابط المكاتب الخارجية (محمية بميزة external_partner_links)
        Route::middleware('office.feature:external_partner_links')
            ->prefix('external-partner-links')
            ->name('external-partner-links.')
            ->group(function () {
                Route::get('/', [ExternalPartnerLinkController::class, 'index'])->name('index');
                Route::post('/', [ExternalPartnerLinkController::class, 'store'])->name('store');
                Route::put('/{externalPartnerLink}', [ExternalPartnerLinkController::class, 'update'])->name('update');
                Route::post('/{externalPartnerLink}/toggle-active', [ExternalPartnerLinkController::class, 'toggleActive'])->name('toggle-active');
                Route::post('/{externalPartnerLink}/regenerate-token', [ExternalPartnerLinkController::class, 'regenerateToken'])->name('regenerate-token');
                Route::delete('/{externalPartnerLink}', [ExternalPartnerLinkController::class, 'destroy'])->name('destroy');
            });

        // تبويب الإرسال الجماعي السريع للواتساب (ميزة مؤقتة محمية بـ bulk_whatsapp_tab)
        Route::middleware('office.feature:bulk_whatsapp_tab')
            ->prefix('bulk-whatsapp')
            ->name('bulk_whatsapp.')
            ->group(function () {
                Route::get('/', [BulkWhatsAppController::class, 'index'])->name('index');
                Route::get('/queue-status', [BulkWhatsAppController::class, 'queueStatus'])->name('queue_status');
                Route::get('/preview-variant', [BulkWhatsAppController::class, 'previewVariant'])->name('preview_variant');
                Route::post('/send', [BulkWhatsAppController::class, 'send'])->name('send');
                Route::post('/cancel-pending', [BulkWhatsAppController::class, 'cancelPending'])->name('cancel_pending');
            });

        // إعدادات الواتساب (Evolution API)
        Route::prefix('whatsapp')->name('whatsapp.')->group(function () {
            Route::get('/', [WhatsAppSettingsController::class, 'index'])->name('index');
            Route::get('/status', [WhatsAppSettingsController::class, 'status'])->name('status');
            Route::post('/connect', [WhatsAppSettingsController::class, 'connect'])->name('connect');
            Route::get('/qr', [WhatsAppSettingsController::class, 'qrCode'])->name('qr');
            Route::post('/pairing-code', [WhatsAppSettingsController::class, 'pairingCode'])->name('pairing_code');
            Route::post('/disconnect', [WhatsAppSettingsController::class, 'disconnect'])->name('disconnect');
            Route::post('/save', [WhatsAppSettingsController::class, 'saveSettings'])->name('save');
        });

        // مسارات الـ API الخاصة بالمزامنة وقراءة البيانات للـ PWA بدون نت
        Route::prefix('api')->name('api.')->group(function () {
            Route::get('/parcels', [ParcelController::class, 'getParcelsData'])->name('parcels');
            Route::post('/parcels/sync', [ParcelController::class, 'syncUpdates'])->name('parcels.sync');
            Route::match(['put', 'patch'], '/parcels/{parcel}', [ParcelController::class, 'update'])->name('parcels.update');
            Route::post('/parcels/{parcel}/resend-sms', [ParcelController::class, 'resendSms'])->name('parcels.resend_sms');
            Route::post('/parcels/{parcel}/mark-manual-sms', [ParcelController::class, 'markManualSms'])->name('parcels.mark_manual_sms');
            Route::post('/parcels/{parcel}/resend-whatsapp', [ParcelController::class, 'resendWhatsapp'])->name('parcels.resend_whatsapp');

            // العملاء المميزون (لكل مكتب قائمته الخاصة)
            Route::get('/favorite-customers', [FavoriteCustomerController::class, 'index'])->name('favorite_customers.index');
            Route::post('/favorite-customers', [FavoriteCustomerController::class, 'store'])->name('favorite_customers.store');
            Route::match(['put', 'patch'], '/favorite-customers/{id}', [FavoriteCustomerController::class, 'update'])->name('favorite_customers.update');
            Route::delete('/favorite-customers/{id}', [FavoriteCustomerController::class, 'destroy'])->name('favorite_customers.destroy');
        });
    });
});


/*
|--------------------------------------------------------------------------
| رابط عرض الكشف العام للسائق (محمي بتوقيع رقمي Signed URL)
|--------------------------------------------------------------------------
*/
Route::get('/driver-manifest/{manifest}', [AccountantManifestController::class, 'publicDriverView'])
    ->name('driver.manifest.public')
    ->middleware('signed');

/*
|--------------------------------------------------------------------------
| بوابة المكاتب الخارجية العامة لإرسال كشوفات الطرود (/p/{token})
|--------------------------------------------------------------------------
*/
Route::prefix('p/{token}')
    ->name('partner.portal.')
    ->group(function () {
        Route::get('/', [ExternalPartnerPortalController::class, 'show'])
            ->name('show');

        Route::post('/verify-pin', [ExternalPartnerPortalController::class, 'verifyPin'])
            ->name('verify-pin');

        Route::post('/shipments', [ExternalPartnerPortalController::class, 'store'])
            ->middleware('throttle:partner-portal-shipments')
            ->name('shipments.store');

        Route::get('/shipments/{shipment}', [ExternalPartnerPortalController::class, 'success'])
            ->whereUuid('shipment')
            ->name('shipments.success');
    });

/*
|--------------------------------------------------------------------------
| مسارات تطبيق المحاسبين المستقل (Accountant App)
|--------------------------------------------------------------------------
| معزولة تماماً وتعتمد على حارس auth:accountant وميدل وير accountant.auth
*/
Route::prefix('accountant')->name('accountant.')->group(function () {

    // مسارات الزوار (غير المسجلين في حارس المحاسب)
    Route::middleware('guest:accountant')->group(function () {
        Route::get('/login', [AccountantAuthController::class, 'showLoginForm'])->name('login');
        Route::post('/login', [AccountantAuthController::class, 'login'])->name('login.submit');
    });

    // مسارات المحاسبين المسجلين والمفعلين (accountant.auth)
    Route::middleware('accountant.auth')->group(function () {
        Route::post('/logout', [AccountantAuthController::class, 'logout'])->name('logout');

        Route::get('/', [AccountantDashboardController::class, 'index'])->name('home');
        Route::get('/dashboard', [AccountantDashboardController::class, 'index'])->name('dashboard');

        // شاشة الطرود غير المصنفة للمحاسب
        Route::get('/parcels', [AccountantParcelController::class, 'index'])->name('parcels.index');

        // شاشة كشوفات السائقين للمحاسب وتفاصيل الكشف والخصومات والتصفية
        Route::get('/manifests', [AccountantManifestController::class, 'index'])->name('manifests.index');
        Route::get('/manifests/{id}', [AccountantManifestController::class, 'show'])
            ->whereNumber('id')
            ->name('manifests.show');

        // مسارات الـ API الخاصة بطرود المحاسب، السائقين، الكشوفات، وسجل التعديلات
        Route::prefix('api')->name('api.')->group(function () {
            Route::get('/parcels', [AccountantParcelController::class, 'listData'])->name('parcels.list');
            Route::match(['put', 'patch'], '/parcels/{id}', [AccountantParcelController::class, 'update'])
                ->whereUuid('id')
                ->name('parcels.update');
            Route::get('/parcels/{id}/logs', [AccountantParcelController::class, 'logs'])
                ->whereUuid('id')
                ->name('parcels.logs');

            // كشوفات السائقين وقائمة السائقين والخصومات والتصفية
            Route::get('/manifests', [AccountantManifestController::class, 'listData'])->name('manifests.list');
            Route::post('/manifests', [AccountantManifestController::class, 'store'])->name('manifests.store');
            Route::get('/manifests/{id}', [AccountantManifestController::class, 'showData'])
                ->whereNumber('id')
                ->name('manifests.show_data');
            Route::match(['put', 'patch'], '/manifests/{id}', [AccountantManifestController::class, 'update'])
                ->whereNumber('id')
                ->name('manifests.update');
            Route::post('/manifests/{id}/assign-parcels', [AccountantManifestController::class, 'assignParcels'])
                ->whereNumber('id')
                ->name('manifests.assign_parcels');
            Route::delete('/manifests/{id}/parcels/{parcelId}', [AccountantManifestController::class, 'removeParcel'])
                ->whereNumber('id')
                ->whereUuid('parcelId')
                ->name('manifests.remove_parcel');
            Route::post('/manifests/{id}/deductions', [AccountantManifestController::class, 'storeDeduction'])
                ->whereNumber('id')
                ->name('manifests.deductions.store');
            Route::match(['put', 'patch'], '/manifests/{id}/deductions/{deductionId}', [AccountantManifestController::class, 'updateDeduction'])
                ->whereNumber('id')
                ->whereNumber('deductionId')
                ->name('manifests.deductions.update');
            Route::delete('/manifests/{id}/deductions/{deductionId}', [AccountantManifestController::class, 'destroyDeduction'])
                ->whereNumber('id')
                ->whereNumber('deductionId')
                ->name('manifests.deductions.destroy');
            Route::post('/manifests/{id}/toggle-settlement', [AccountantManifestController::class, 'toggleSettlement'])
                ->whereNumber('id')
                ->name('manifests.toggle_settlement');
            Route::get('/drivers-list', [AccountantManifestController::class, 'driversList'])->name('drivers.list');
        });
    });
});

