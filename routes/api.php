<?php

use App\Http\Controllers\UserController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\VendorCarryBeeCredintialController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\DeliveryCompanyController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderHistoryController;
use App\Http\Middleware\OrderHistoryAccess;
use App\Http\Controllers\OrderSettlementController;
use App\Http\Controllers\WalletTopupController;
use App\Http\Controllers\DeliveryAddressController;
use App\Http\Controllers\WishListController;
use App\Http\Controllers\BannerController;
use App\Http\Controllers\AttributeController;
use App\Http\Controllers\AddressController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ProductAttributeController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\EcommerceWebsiteLeadController;
use App\Http\Controllers\ProductDiscountController;
use App\Http\Middleware\ApiTokenAuth;
use App\Http\Controllers\UploadController;
use App\Http\Controllers\RelatedProductController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\ProductClicksController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\FacebookPostController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NoticeController;
use App\Http\Controllers\DocumentKycController;
use App\Http\Controllers\VendorController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TaskPriorityController;
use App\Http\Controllers\TaskTypeController;
use App\Http\Controllers\PriceUpdateLogController;
use App\Http\Controllers\ErrorLogController;
use App\Http\Controllers\UserBankAccountController;
use App\Http\Controllers\WithdrawController;
use App\Http\Controllers\SupportTicketController;
use App\Http\Controllers\CarrybeeWebhookController;
use App\Http\Controllers\DropshipperPayoutController;
use App\Http\Controllers\LandingPageOrderController;
use App\Http\Controllers\MuthobartaSmsController;
use App\Http\Controllers\ResellerProductPageController;
use App\Http\Controllers\ResellerStoreProfileController;
use App\Http\Controllers\SocialMediaTextContentController;
use App\Http\Controllers\ProductAssistantQaController;
use App\Http\Controllers\FeedPostController;
use App\Http\Controllers\PasswordResetOtpController;
use App\Http\Controllers\PasswordManagementController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\WhatsAppWebhookController;
use App\Http\Controllers\PartnerApiController;
use App\Http\Controllers\MarketerController;
use App\Http\Controllers\MobileAppVersionController;
use App\Models\TaskType;

// Authentication endpoints
Route::post('/auth/login', [AuthController::class, 'login'])->withoutMiddleware('token');
// Partner Portal F8: public partner (marketer) application — account stays blocked until an admin approves.
Route::post('/partner/apply', [\App\Http\Controllers\MarketerApplicationController::class, 'apply'])->withoutMiddleware('token')->middleware('throttle:5,1');
Route::post('/auth/login-as-vendor', [AuthController::class, 'loginAsVendor'])->middleware('admin:accounts');
Route::post('/auth/login-as-dropshipper', [AuthController::class, 'loginAsDropshipper']);
Route::post('/dropshipper-register', [UserController::class, 'dropshipperRegister'])->withoutMiddleware('token');

// Passive Income phase 1: seller team (referral). Code check is public for the sign-up form.
Route::get('/seller-team/code/{code}', [\App\Http\Controllers\SellerTeamController::class, 'checkCode'])->withoutMiddleware('token')->middleware('throttle:30,1');
Route::get('/seller-team/summary', [\App\Http\Controllers\SellerTeamController::class, 'summary']);
Route::get('/seller-team/members', [\App\Http\Controllers\SellerTeamController::class, 'members']);
Route::prefix('admin/seller-team')->middleware('admin:accounts')->group(function () {
    Route::get('/sellers', [\App\Http\Controllers\SellerTeamController::class, 'adminSellers']);
    Route::get('/users/{id}', [\App\Http\Controllers\SellerTeamController::class, 'adminUser'])->whereNumber('id');
    Route::put('/users/{id}/upline', [\App\Http\Controllers\SellerTeamController::class, 'adminSetUpline'])->whereNumber('id');
    Route::post('/users/{id}/verify', [\App\Http\Controllers\SellerTeamController::class, 'adminVerify'])->whereNumber('id');
    Route::post('/users/{id}/unverify', [\App\Http\Controllers\SellerTeamController::class, 'adminUnverify'])->whereNumber('id');
});

// Email OTP Password Reset (Public)
Route::post('/forgot-password', [PasswordResetOtpController::class, 'forgotPassword'])->withoutMiddleware('token');
Route::post('/reset-password', [PasswordResetOtpController::class, 'resetPassword'])->withoutMiddleware('token');
Route::post('/auth/forgot-password', [PasswordResetOtpController::class, 'forgotPassword'])->withoutMiddleware('token');
Route::post('/auth/reset-password', [PasswordResetOtpController::class, 'resetPassword'])->withoutMiddleware('token');

// Preserved Mobile SMS OTP Password Reset (Public)
Route::post('/auth/forgot-password-mobile', [AuthController::class, 'forgotPassword'])->withoutMiddleware('token');
Route::post('/auth/reset-password-mobile', [AuthController::class, 'resetPassword'])->withoutMiddleware('token');

Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

// Partner Portal F6: winning products with ad hook / angle / comparison photos (admins + product managers).
Route::middleware('admin')->group(function () {
    Route::get('/admin/winning-products', [\App\Http\Controllers\WinningProductController::class, 'adminIndex']);
    Route::get('/admin/products/{id}/winning', [\App\Http\Controllers\WinningProductController::class, 'adminShow'])->whereNumber('id');
    Route::post('/admin/products/{id}/winning', [\App\Http\Controllers\WinningProductController::class, 'adminSave'])->whereNumber('id');
    Route::delete('/admin/products/{id}/winning', [\App\Http\Controllers\WinningProductController::class, 'adminUnmark'])->whereNumber('id');
});
// Vendor panel: winning content for the vendor's own products (owner check in the controller)
Route::get('/vendor/products/{id}/winning', [\App\Http\Controllers\WinningProductController::class, 'vendorShow'])->whereNumber('id');
Route::post('/vendor/products/{id}/winning', [\App\Http\Controllers\WinningProductController::class, 'vendorSave'])->whereNumber('id');

// Partner Portal F4: sourcing team answers marketers' product requests (admins + product managers).
// Admin → Settings → Auto approval: separate switches for marketers, dropshippers and suppliers.
Route::prefix('admin/settings')->middleware('admin')->group(function () {
    Route::get('/auto-approval', [\App\Http\Controllers\AdminSettingsController::class, 'autoApproval']);
    Route::put('/auto-approval', [\App\Http\Controllers\AdminSettingsController::class, 'updateAutoApproval']);
    // Charge of each payment method for a wallet recharge
    Route::get('/deposit-charges', [\App\Http\Controllers\AdminSettingsController::class, 'depositCharges'])->middleware('admin:accounts');
    Route::put('/deposit-charges', [\App\Http\Controllers\AdminSettingsController::class, 'updateDepositCharges'])->middleware('admin:accounts');
});

Route::prefix('admin/sourcing-requests')->middleware('admin')->group(function () {
    Route::get('/', [\App\Http\Controllers\PartnerSourcingController::class, 'adminIndex']);
    Route::patch('/{id}', [\App\Http\Controllers\PartnerSourcingController::class, 'adminUpdate'])->whereNumber('id');
});

// Admin → Ecommerce Domains: client domains connected to the central storefront (read from the store API).
Route::get('/admin/ecommerce-stores', [\App\Http\Controllers\AdminEcommerceStoreController::class, 'index'])->middleware('admin');

// Hire Experts: dropshippers see experts' services (never who the expert is) and send the admin a hire request.
Route::prefix('dropshipper/freelance')->group(function () {
    Route::get('/services', [\App\Http\Controllers\FreelanceController::class, 'services']);
    // Ad experts: first name, level, checked screenshots and the final price
    Route::get('/experts', [\App\Http\Controllers\AdExpertController::class, 'index']);
    Route::get('/experts/{id}', [\App\Http\Controllers\AdExpertController::class, 'show'])->whereNumber('id');
    Route::get('/hires', [\App\Http\Controllers\FreelanceController::class, 'myHires']);
    Route::post('/hires', [\App\Http\Controllers\FreelanceController::class, 'requestHire'])->middleware('throttle:10,1');
    Route::get('/hires/{id}', [\App\Http\Controllers\FreelanceController::class, 'myHire'])->whereNumber('id');
    Route::get('/products', [\App\Http\Controllers\HireAssignmentController::class, 'products']);
    // Agree to the total: ad budget and service charge are locked in the wallet
    Route::post('/hires/{id}/money', [\App\Http\Controllers\HireMoneyController::class, 'agree'])->whereNumber('id')->middleware('throttle:20,1');
    Route::post('/hires/{id}/price', [\App\Http\Controllers\HireAssignmentController::class, 'answerPrice'])->whereNumber('id');
    Route::post('/hires/{id}/complete', [\App\Http\Controllers\FreelanceController::class, 'complete'])->whereNumber('id');
    Route::post('/hires/{id}/review', [\App\Http\Controllers\FreelanceController::class, 'review'])->whereNumber('id');
    Route::post('/hires/{id}/cancel', [\App\Http\Controllers\FreelanceController::class, 'dropshipperCancel'])->whereNumber('id');
    Route::post('/hires/{id}/updates', [\App\Http\Controllers\FreelanceController::class, 'dropshipperUpdate'])->whereNumber('id')->middleware('throttle:30,1');
});
// WhatsApp CRM (admin panel): inbox, chat, replies, notes.
Route::prefix('admin/whatsapp')->middleware('admin')->group(function () {
    Route::get('/status', [\App\Http\Controllers\AdminWhatsAppCrmController::class, 'status']);
    Route::get('/conversations', [\App\Http\Controllers\AdminWhatsAppCrmController::class, 'index']);
    Route::get('/conversations/{id}', [\App\Http\Controllers\AdminWhatsAppCrmController::class, 'show'])->whereNumber('id');
    Route::patch('/conversations/{id}', [\App\Http\Controllers\AdminWhatsAppCrmController::class, 'update'])->whereNumber('id');
    Route::post('/conversations/{id}/messages', [\App\Http\Controllers\AdminWhatsAppCrmController::class, 'send'])->whereNumber('id')->middleware('throttle:60,1');
    Route::post('/conversations/{id}/notes', [\App\Http\Controllers\AdminWhatsAppCrmController::class, 'addNote'])->whereNumber('id');
    // Link a chat to a ResellerBrain account by hand (or unlink a wrong automatic match)
    Route::get('/users/search', [\App\Http\Controllers\AdminWhatsAppCrmController::class, 'searchUsers']);
    Route::put('/conversations/{id}/user', [\App\Http\Controllers\AdminWhatsAppCrmController::class, 'linkUser'])->whereNumber('id');
    Route::get('/messages/{id}/media', [\App\Http\Controllers\AdminWhatsAppCrmController::class, 'media'])->whereNumber('id');
    // Message templates with placeholders ({name}, {business_name} ...) for leads, dropshippers and others
    Route::get('/templates', [\App\Http\Controllers\AdminWaTemplateController::class, 'index']);
    Route::post('/templates', [\App\Http\Controllers\AdminWaTemplateController::class, 'store']);
    Route::get('/templates/variables', [\App\Http\Controllers\AdminWaTemplateController::class, 'variables']);
    Route::post('/templates/render', [\App\Http\Controllers\AdminWaTemplateController::class, 'render']);
    Route::post('/templates/use', [\App\Http\Controllers\AdminWaTemplateController::class, 'recordUse']);
    Route::get('/templates/sends', [\App\Http\Controllers\AdminWaTemplateController::class, 'sends']);
    Route::put('/templates/{id}', [\App\Http\Controllers\AdminWaTemplateController::class, 'update'])->whereNumber('id');
    Route::delete('/templates/{id}', [\App\Http\Controllers\AdminWaTemplateController::class, 'destroy'])->whereNumber('id');
});
Route::prefix('admin/freelance')->middleware('admin')->group(function () {
    Route::get('/freelancers', [\App\Http\Controllers\FreelanceController::class, 'adminFreelancers']);
    Route::patch('/freelancers/{id}/verify', [\App\Http\Controllers\FreelanceController::class, 'adminVerify'])->whereNumber('id');
    // Ad experts: check screenshots and service pictures; markup and checked ad spend are for accounts admins
    Route::get('/experts/{id}', [\App\Http\Controllers\AdExpertController::class, 'adminShow'])->whereNumber('id')->middleware('admin:accounts');
    Route::patch('/experts/{id}', [\App\Http\Controllers\AdExpertController::class, 'adminSave'])->whereNumber('id')->middleware('admin:accounts');
    Route::patch('/proofs/{id}', [\App\Http\Controllers\AdExpertController::class, 'reviewProof'])->whereNumber('id')->middleware('admin:accounts');
    Route::patch('/services/{id}/images', [\App\Http\Controllers\AdExpertController::class, 'reviewService'])->whereNumber('id')->middleware('admin:accounts');
    Route::get('/pricing', [\App\Http\Controllers\AdExpertController::class, 'pricing'])->middleware('admin:accounts');
    Route::put('/pricing', [\App\Http\Controllers\AdExpertController::class, 'savePricing'])->middleware('admin:accounts');
    Route::get('/hires', [\App\Http\Controllers\FreelanceController::class, 'adminHires']);
    Route::get('/hires/{id}', [\App\Http\Controllers\FreelanceController::class, 'adminHire'])->whereNumber('id');
    Route::patch('/hires/{id}/status', [\App\Http\Controllers\FreelanceController::class, 'adminSetStatus'])->whereNumber('id');
    // Who runs which campaign for whom, and the daily ad results to check
    Route::get('/campaigns', [\App\Http\Controllers\CampaignMapController::class, 'index']);
    Route::get('/reports', [\App\Http\Controllers\HireReportController::class, 'index']);
    Route::patch('/reports/{reportId}', [\App\Http\Controllers\HireReportController::class, 'review'])->whereNumber('reportId');
    // Money of an ad job: check ad spend, pay the marketer
    Route::middleware('admin:accounts')->group(function () {
        Route::patch('/hires/{id}/spends/{spendId}', [\App\Http\Controllers\HireMoneyController::class, 'reviewSpend'])->whereNumber(['id', 'spendId']);
        Route::post('/hires/{id}/payments', [\App\Http\Controllers\HireMoneyController::class, 'addPayment'])->whereNumber('id');
        Route::post('/hires/{id}/outside-payments', [\App\Http\Controllers\HireMoneyController::class, 'addOutsidePayment'])->whereNumber('id');
        Route::delete('/hires/{id}/outside-payments/{topupId}', [\App\Http\Controllers\HireMoneyController::class, 'removeOutsidePayment'])->whereNumber(['id', 'topupId']);
        Route::delete('/hires/{id}/payments/{paymentId}', [\App\Http\Controllers\HireMoneyController::class, 'voidPayment'])->whereNumber(['id', 'paymentId']);
    });
    // Everything an expert does in the marketer panel, done by an admin for them (ActForExpert)
    Route::prefix('experts/{expert}/act')->whereNumber('expert')->middleware(\App\Http\Middleware\ActForExpert::class)->group(function () {
        Route::post('/hires/{id}/accept', [\App\Http\Controllers\FreelanceController::class, 'accept'])->whereNumber('id');
        Route::post('/hires/{id}/done', [\App\Http\Controllers\HireAssignmentController::class, 'workDone'])->whereNumber('id');
        Route::post('/hires/{id}/reports', [\App\Http\Controllers\HireReportController::class, 'store'])->whereNumber('id');
        Route::middleware('admin:accounts')->group(function () {
            Route::post('/hires/{id}/spends', [\App\Http\Controllers\HireMoneyController::class, 'addSpend'])->whereNumber('id');
            Route::get('/profile', [\App\Http\Controllers\FreelanceController::class, 'myListing']);
            Route::put('/profile', [\App\Http\Controllers\FreelanceController::class, 'saveListing']);
            Route::get('/ad-profile', [\App\Http\Controllers\AdExpertController::class, 'mine']);
            Route::put('/ad-profile', [\App\Http\Controllers\AdExpertController::class, 'save']);
            Route::post('/proofs', [\App\Http\Controllers\AdExpertController::class, 'addProof']);
            Route::delete('/proofs/{id}', [\App\Http\Controllers\AdExpertController::class, 'deleteProof'])->whereNumber('id');
            Route::get('/services', [\App\Http\Controllers\MarketerServiceController::class, 'index']);
            Route::post('/services', [\App\Http\Controllers\MarketerServiceController::class, 'store']);
            Route::post('/services/{id}', [\App\Http\Controllers\MarketerServiceController::class, 'update'])->whereNumber('id');
            Route::patch('/services/{id}/status', [\App\Http\Controllers\MarketerServiceController::class, 'setStatus'])->whereNumber('id');
            Route::delete('/services/{id}', [\App\Http\Controllers\MarketerServiceController::class, 'destroy'])->whereNumber('id');
        });
    });
    // Give the job to an expert, correct the form
    Route::get('/hires/{id}/experts', [\App\Http\Controllers\HireAssignmentController::class, 'candidates'])->whereNumber('id');
    Route::post('/hires/{id}/assign', [\App\Http\Controllers\HireAssignmentController::class, 'assign'])->whereNumber('id');
    Route::put('/hires/{id}/form', [\App\Http\Controllers\HireAssignmentController::class, 'saveForm'])->whereNumber('id');
    Route::get('/products', [\App\Http\Controllers\HireAssignmentController::class, 'adminProducts']);
    Route::post('/hires/{id}/updates', [\App\Http\Controllers\FreelanceController::class, 'adminUpdate'])->whereNumber('id');
    Route::post('/hires/{id}/not-done', [\App\Http\Controllers\HireAssignmentController::class, 'notDone'])->whereNumber('id');
    Route::post('/hires/{id}/cancel', [\App\Http\Controllers\FreelanceController::class, 'adminCancel'])->whereNumber('id');
});

// Dropshippers send the same product sourcing requests from their own panel.
Route::prefix('dropshipper/sourcing-requests')->group(function () {
    Route::get('/', [\App\Http\Controllers\PartnerSourcingController::class, 'dropshipperIndex']);
    Route::post('/', [\App\Http\Controllers\PartnerSourcingController::class, 'dropshipperStore'])->middleware('throttle:20,1');
    Route::delete('/{id}', [\App\Http\Controllers\PartnerSourcingController::class, 'dropshipperWithdraw'])->whereNumber('id');
});

Route::prefix('admin/marketers')->name('admin.marketers.')->middleware('admin:accounts')->group(function () {
    Route::get('/', [MarketerController::class, 'index'])->name('index');
    Route::post('/', [MarketerController::class, 'create'])->name('create');
    Route::patch('/{id}/suspension', [MarketerController::class, 'setSuspended'])->whereNumber('id')->name('suspension');
    // F8: partner applications and levels
    Route::post('/{id}/approve', [\App\Http\Controllers\MarketerApplicationController::class, 'approve'])->whereNumber('id')->name('approve');
    Route::post('/{id}/reject', [\App\Http\Controllers\MarketerApplicationController::class, 'reject'])->whereNumber('id')->name('reject');
    Route::patch('/{id}/level', [\App\Http\Controllers\MarketerApplicationController::class, 'setLevel'])->whereNumber('id')->name('level');
    // The marketer's page: papers, money, safe access
    Route::get('/{id}/overview', [\App\Http\Controllers\CampaignMapController::class, 'marketer'])->whereNumber('id')->name('overview');
    Route::get('/{id}/documents', [\App\Http\Controllers\MarketerDocumentController::class, 'forAdmin'])->whereNumber('id')->name('documents');
    Route::post('/{id}/documents', [\App\Http\Controllers\MarketerDocumentController::class, 'adminSave'])->whereNumber('id')->name('documents.save');
    Route::patch('/documents/{docId}', [\App\Http\Controllers\MarketerDocumentController::class, 'review'])->whereNumber('docId')->name('documents.review');
    Route::get('/documents/{docId}/file', [\App\Http\Controllers\MarketerDocumentController::class, 'adminFile'])->whereNumber('docId')->name('documents.file');
    Route::get('/{id}/money', [\App\Http\Controllers\MarketerPayoutController::class, 'forAdmin'])->whereNumber('id')->name('money');
    Route::get('/payouts/{kind}/{id}/slip', [\App\Http\Controllers\MarketerPayoutController::class, 'adminSlip'])->whereIn('kind', ['job', 'commission'])->whereNumber('id')->name('payouts.slip');
    Route::post('/payouts/{kind}/{id}/slip', [\App\Http\Controllers\MarketerPayoutController::class, 'saveSlip'])->whereIn('kind', ['job', 'commission'])->whereNumber('id')->name('payouts.slip.save');
    Route::post('/{id}/safe-access', [\App\Http\Controllers\SafeAccessController::class, 'start'])->whereNumber('id')->name('safe-access');
    Route::get('/{id}/audit', [\App\Http\Controllers\SafeAccessController::class, 'audit'])->whereNumber('id')->name('audit');
    Route::get('/{id}/clients', [MarketerController::class, 'adminClients'])->whereNumber('id')->name('clients.index');
    Route::patch('/clients/{id}/end', [MarketerController::class, 'endClient'])->whereNumber('id')->name('clients.end');
    // Partner Portal: commission lines, rates and payouts
    Route::get('/commissions', [\App\Http\Controllers\MarketerCommissionController::class, 'adminSummary'])->name('commissions.summary');
    Route::get('/commission-payouts', [\App\Http\Controllers\MarketerCommissionController::class, 'adminPayouts'])->name('commissions.payouts');
    Route::get('/commission-payouts/{invoiceId}', [\App\Http\Controllers\MarketerCommissionController::class, 'adminPayoutDetails'])->whereNumber('invoiceId')->name('commissions.payout');
    Route::post('/commission-payouts/{invoiceId}/pay', [\App\Http\Controllers\MarketerCommissionController::class, 'pay'])->whereNumber('invoiceId')->name('commissions.pay');
    Route::post('/commission-payouts/{invoiceId}/cancel', [\App\Http\Controllers\MarketerCommissionController::class, 'cancel'])->whereNumber('invoiceId')->name('commissions.cancel');
    Route::get('/{id}/commissions', [\App\Http\Controllers\MarketerCommissionController::class, 'adminCommissions'])->whereNumber('id')->name('commissions.index');
    Route::patch('/{id}/commission-rate', [\App\Http\Controllers\MarketerCommissionController::class, 'setRate'])->whereNumber('id')->name('commissions.rate');
    Route::post('/{id}/commission-payouts', [\App\Http\Controllers\MarketerCommissionController::class, 'createPayout'])->whereNumber('id')->name('commissions.create-payout');
});

Route::prefix('marketer')->name('marketer.panel.')->group(function () {
    Route::get('/clients', [MarketerController::class, 'clients'])->name('clients');
    Route::post('/clients/create', [MarketerController::class, 'createClient'])->name('clients.create');
    Route::post('/clients', [MarketerController::class, 'createClient'])->name('clients.store');
    Route::get('/performance', [MarketerController::class, 'performance'])->name('performance');
    Route::get('/invitations', [MarketerController::class, 'invitations'])->name('invitations.index');
    Route::post('/invitations', [MarketerController::class, 'invite'])->middleware('throttle:10,1')->name('invitations.create');
    Route::delete('/invitations/{id}', [MarketerController::class, 'revokeInvitation'])->whereNumber('id')->name('invitations.revoke');
    // Partner Portal: overview cards + clients table, commission lines, payouts
    Route::get('/overview', [\App\Http\Controllers\MarketerCommissionController::class, 'overview'])->name('overview');
    Route::get('/commissions', [\App\Http\Controllers\MarketerCommissionController::class, 'myCommissions'])->name('commissions');
    Route::get('/commission-payouts', [\App\Http\Controllers\MarketerCommissionController::class, 'myPayouts'])->name('commission-payouts');
    Route::get('/commission-payouts/{invoiceId}', [\App\Http\Controllers\MarketerCommissionController::class, 'myPayoutDetails'])->whereNumber('invoiceId')->name('commission-payout');
    // F8: own partner profile (photo, logo, links, ad experience → level)
    Route::get('/profile', [\App\Http\Controllers\MarketerApplicationController::class, 'show'])->name('profile');
    Route::post('/profile', [\App\Http\Controllers\MarketerApplicationController::class, 'update'])->name('profile.update');
    // F6: winning products with creative angles
    Route::get('/winning-products', [\App\Http\Controllers\WinningProductController::class, 'marketerIndex'])->name('winning-products');
    // F7: tour milestones (progress only)
    Route::get('/tours', [\App\Http\Controllers\MarketerTourController::class, 'index'])->name('tours');
    // F5: pitch calculator data (maths runs in the browser)
    Route::get('/pitch/products', [\App\Http\Controllers\MarketerPitchController::class, 'products'])->name('pitch.products');
    Route::post('/pitch/products/{id}/star', [\App\Http\Controllers\MarketerPitchController::class, 'star'])->whereNumber('id')->name('pitch.star');
    Route::delete('/pitch/products/{id}/star', [\App\Http\Controllers\MarketerPitchController::class, 'unstar'])->whereNumber('id')->name('pitch.unstar');
    Route::get('/pitch/settings', [\App\Http\Controllers\MarketerPitchController::class, 'settings'])->name('pitch.settings');
    Route::put('/pitch/settings', [\App\Http\Controllers\MarketerPitchController::class, 'saveSettings'])->name('pitch.settings.save');
    // F4: product sourcing requests
    Route::get('/requirements', [\App\Http\Controllers\PartnerSourcingController::class, 'index'])->name('requirements');
    Route::post('/requirements', [\App\Http\Controllers\PartnerSourcingController::class, 'store'])->middleware('throttle:20,1')->name('requirements.store');
    Route::delete('/requirements/{id}', [\App\Http\Controllers\PartnerSourcingController::class, 'withdraw'])->whereNumber('id')->name('requirements.withdraw');
    // Freelance marketplace: own listing + hire requests from dropshippers
    Route::get('/freelance/profile', [\App\Http\Controllers\FreelanceController::class, 'myListing'])->name('freelance.profile');
    Route::put('/freelance/profile', [\App\Http\Controllers\FreelanceController::class, 'saveListing'])->name('freelance.profile.save');
    // Ad expert profile: first name, charge, dollar rate, screenshots
    Route::get('/freelance/ad-profile', [\App\Http\Controllers\AdExpertController::class, 'mine'])->name('freelance.ad-profile');
    Route::put('/freelance/ad-profile', [\App\Http\Controllers\AdExpertController::class, 'save'])->name('freelance.ad-profile.save');
    Route::post('/freelance/proofs', [\App\Http\Controllers\AdExpertController::class, 'addProof'])->middleware('throttle:40,1')->name('freelance.proofs.store');
    Route::delete('/freelance/proofs/{id}', [\App\Http\Controllers\AdExpertController::class, 'deleteProof'])->whereNumber('id')->name('freelance.proofs.destroy');
    // Services the partner offers (mockup, descriptions, ad-account proof, YouTube video)
    Route::get('/freelance/services', [\App\Http\Controllers\MarketerServiceController::class, 'index'])->name('freelance.services');
    Route::post('/freelance/services', [\App\Http\Controllers\MarketerServiceController::class, 'store'])->middleware('throttle:20,1')->name('freelance.services.store');
    Route::post('/freelance/services/{id}', [\App\Http\Controllers\MarketerServiceController::class, 'update'])->whereNumber('id')->middleware('throttle:30,1')->name('freelance.services.update');
    Route::patch('/freelance/services/{id}/status', [\App\Http\Controllers\MarketerServiceController::class, 'setStatus'])->whereNumber('id')->name('freelance.services.status');
    Route::delete('/freelance/services/{id}', [\App\Http\Controllers\MarketerServiceController::class, 'destroy'])->whereNumber('id')->name('freelance.services.destroy');
    Route::get('/freelance/hires', [\App\Http\Controllers\FreelanceController::class, 'freelancerHires'])->name('freelance.hires');
    Route::get('/freelance/hires/{id}', [\App\Http\Controllers\FreelanceController::class, 'freelancerHire'])->whereNumber('id')->name('freelance.hire');
    Route::post('/freelance/hires/{id}/accept', [\App\Http\Controllers\FreelanceController::class, 'accept'])->whereNumber('id')->name('freelance.accept');
    Route::post('/freelance/hires/{id}/decline', [\App\Http\Controllers\FreelanceController::class, 'decline'])->whereNumber('id')->name('freelance.decline');
    Route::post('/freelance/hires/{id}/cancel', [\App\Http\Controllers\FreelanceController::class, 'freelancerCancel'])->whereNumber('id')->name('freelance.cancel');
    Route::post('/freelance/hires/{id}/done', [\App\Http\Controllers\HireAssignmentController::class, 'workDone'])->whereNumber('id')->middleware('throttle:20,1')->name('freelance.done');
    Route::post('/freelance/hires/{id}/updates', [\App\Http\Controllers\FreelanceController::class, 'freelancerUpdate'])->whereNumber('id')->middleware('throttle:30,1')->name('freelance.updates');
    Route::post('/freelance/hires/{id}/spends', [\App\Http\Controllers\HireMoneyController::class, 'addSpend'])->whereNumber('id')->middleware('throttle:30,1')->name('freelance.spends');
    Route::delete('/freelance/hires/{id}/spends/{spendId}', [\App\Http\Controllers\HireMoneyController::class, 'deleteSpend'])->whereNumber(['id', 'spendId'])->name('freelance.spends.destroy');
    // Daily ad results of a running job
    Route::post('/freelance/hires/{id}/reports', [\App\Http\Controllers\HireReportController::class, 'store'])->whereNumber('id')->middleware('throttle:20,1')->name('freelance.reports');
    Route::delete('/freelance/hires/{id}/reports/{reportId}', [\App\Http\Controllers\HireReportController::class, 'destroy'])->whereNumber(['id', 'reportId'])->name('freelance.reports.destroy');
    // Private papers: NID and proof of being an ad expert
    Route::get('/documents', [\App\Http\Controllers\MarketerDocumentController::class, 'mine'])->name('documents');
    Route::post('/documents', [\App\Http\Controllers\MarketerDocumentController::class, 'save'])->middleware('throttle:20,1')->name('documents.save');
    Route::delete('/documents/{id}', [\App\Http\Controllers\MarketerDocumentController::class, 'destroy'])->whereNumber('id')->name('documents.destroy');
    Route::get('/documents/{id}/file', [\App\Http\Controllers\MarketerDocumentController::class, 'myFile'])->whereNumber('id')->name('documents.file');
    // Everything received, in one list
    Route::get('/payouts', [\App\Http\Controllers\MarketerPayoutController::class, 'mine'])->name('payouts');
    Route::get('/payouts/{kind}/{id}/slip', [\App\Http\Controllers\MarketerPayoutController::class, 'mySlip'])->whereIn('kind', ['job', 'commission'])->whereNumber('id')->name('payouts.slip');
    // An admin is inside this panel (SafeAccessController)
    Route::get('/safe-access', [\App\Http\Controllers\SafeAccessController::class, 'show'])->name('safe-access.show');
    Route::patch('/safe-access', [\App\Http\Controllers\SafeAccessController::class, 'mode'])->name('safe-access.mode');
    Route::delete('/safe-access', [\App\Http\Controllers\SafeAccessController::class, 'end'])->name('safe-access.end');
    // F2: where the marketer wants to be paid
    Route::get('/payment-accounts', [\App\Http\Controllers\MarketerPaymentAccountController::class, 'index'])->name('payment-accounts');
    Route::post('/payment-accounts', [\App\Http\Controllers\MarketerPaymentAccountController::class, 'store'])->middleware('throttle:20,1')->name('payment-accounts.store');
    Route::delete('/payment-accounts/{id}', [\App\Http\Controllers\MarketerPaymentAccountController::class, 'destroy'])->whereNumber('id')->name('payment-accounts.destroy');
});

Route::prefix('marketer-client')->group(function () {
    Route::get('/relationship', [MarketerController::class, 'relationship']);
    Route::post('/invitation/preview', [MarketerController::class, 'preview'])->middleware('throttle:15,1');
    Route::post('/invitation/accept', [MarketerController::class, 'accept'])->middleware('throttle:15,1');
    // Partner Portal F3: join a marketer with their public referral code
    Route::post('/referral/preview', [MarketerController::class, 'referralPreview'])->middleware('throttle:15,1');
    Route::post('/referral/accept', [MarketerController::class, 'referralAccept'])->middleware('throttle:15,1');
    Route::patch('/{id}/end', [MarketerController::class, 'endClient'])->whereNumber('id');
});
Route::get('/auth/tokens', [AuthController::class, 'listTokens']);
Route::delete('/auth/tokens/{id}', [AuthController::class, 'revokeToken']);
Route::get('/auth/check-admin', [AuthController::class, 'checkAdmin'])->middleware('admin');

// Mobile app update system. `check` is public so it works before login or
// with an expired token; managing releases is admin-only.
Route::get('/app-version/check', [MobileAppVersionController::class, 'check'])->withoutMiddleware('token');
Route::prefix('app-version')->middleware('admin')->group(function () {
    Route::get('/list', [MobileAppVersionController::class, 'index']);
    Route::post('/store', [MobileAppVersionController::class, 'store']);
    Route::post('/update/{id}', [MobileAppVersionController::class, 'update'])->whereNumber('id');
    Route::post('/toggle/{id}', [MobileAppVersionController::class, 'toggle'])->whereNumber('id');
});

// Lead management (admin CRM): every admin sees every lead.
Route::prefix('leads')->middleware('admin')->group(function () {
    Route::get('/', [LeadController::class, 'index']);
    Route::post('/', [LeadController::class, 'store']);
    Route::get('/stats', [LeadController::class, 'stats']);
    Route::get('/tags', [LeadController::class, 'tags']);
    Route::post('/tags', [LeadController::class, 'storeTag']);
    Route::get('/roles', [LeadController::class, 'roles']);
    Route::post('/roles', [LeadController::class, 'storeRole']);
    Route::post('/from-dropshipper/{userId}', [LeadController::class, 'fromDropshipper'])->whereNumber('userId');
    Route::get('/{id}', [LeadController::class, 'show'])->whereNumber('id');
    Route::put('/{id}', [LeadController::class, 'update'])->whereNumber('id');
    Route::delete('/{id}', [LeadController::class, 'destroy'])->whereNumber('id');
    Route::post('/{id}/contact', [LeadController::class, 'contact'])->whereNumber('id');
    // Nursing funnel: move the lead into "Take Care"
    Route::post('/{id}/take-care', [\App\Http\Controllers\NursingController::class, 'takeCare'])->whereNumber('id');
});

// Nursing funnel (admin): board, funnel report, one case, moves, notes
Route::prefix('nursing')->middleware('admin')->group(function () {
    Route::get('/', [\App\Http\Controllers\NursingController::class, 'index']);
    Route::get('/funnel', [\App\Http\Controllers\NursingController::class, 'funnel']);
    Route::get('/{id}', [\App\Http\Controllers\NursingController::class, 'show'])->whereNumber('id');
    Route::post('/{id}/stage', [\App\Http\Controllers\NursingController::class, 'stage'])->whereNumber('id');
    Route::post('/{id}/assign', [\App\Http\Controllers\NursingController::class, 'assign'])->whereNumber('id');
    Route::post('/{id}/note', [\App\Http\Controllers\NursingController::class, 'note'])->whereNumber('id');
    Route::put('/{id}/answers', [\App\Http\Controllers\NursingController::class, 'answers'])->whereNumber('id');
});

// Marketing channels (admin): visitors, new dropshippers and orders per channel
Route::get('/marketing-sources/report', [\App\Http\Controllers\MarketingSourceController::class, 'report'])->middleware('admin');

// Potential dropshippers (admin): scored by their last 14 days, and what the team did with them
Route::prefix('potential-dropshippers')->middleware('admin')->group(function () {
    Route::get('/', [\App\Http\Controllers\PotentialDropshipperController::class, 'index']);
    Route::get('/search', [\App\Http\Controllers\PotentialDropshipperController::class, 'search']);
    Route::patch('/{userId}', [\App\Http\Controllers\PotentialDropshipperController::class, 'update'])->whereNumber('userId');
    Route::post('/{userId}/invite-marketing', [\App\Http\Controllers\PotentialDropshipperController::class, 'inviteMarketing'])->whereNumber('userId')->middleware('throttle:60,1');
});

// Nursing funnel (dropshipper): Take Care form and setup tasks
Route::prefix('me/take-care')->group(function () {
    Route::get('/', [\App\Http\Controllers\TakeCareController::class, 'show']);
    Route::post('/form', [\App\Http\Controllers\TakeCareController::class, 'form']);
    Route::post('/tasks', [\App\Http\Controllers\TakeCareController::class, 'tasks']);
});

// Dashboard: products the team asked this dropshipper to advertise, and their answer
Route::get('/me/campaign-products', [\App\Http\Controllers\MyCampaignController::class, 'index']);
Route::post('/me/campaign-products/{id}/answer', [\App\Http\Controllers\MyCampaignController::class, 'store'])->whereNumber('id')->middleware('throttle:30,1');

// Support Tickets
Route::prefix('support-tickets')->group(function () {
    Route::post('/add', [SupportTicketController::class, 'addSupportTicket']);
    Route::get('/all', [SupportTicketController::class, 'getAllSupportTicket'])->middleware('admin');
    // People with a wrong password who have not signed in since (Support → Login Help)
    Route::get('/login-help', [\App\Http\Controllers\LoginHelpController::class, 'index'])->middleware('admin:accounts');
    Route::get('/user/{userId}', [SupportTicketController::class, 'getUserSupportTicket']);
    Route::get('/admin/user/{userId}', [SupportTicketController::class, 'adminUserTickets'])->whereNumber('userId')->middleware('admin');
    Route::put('/edit/{id}', [SupportTicketController::class, 'editTicket']);
    Route::post('/status-change/{id}', [SupportTicketController::class, 'changeTicketStatus'])->middleware('admin');
});

// Withdraw Requests
Route::prefix('withdraws')->group(function () {
    Route::post('/add', [WithdrawController::class, 'addWithdrawRequest']);
    Route::get('/all', [WithdrawController::class, 'getAllWithdrawRequest'])->middleware('admin:accounts');
    Route::get('/user/{id}', [WithdrawController::class, 'getUserWithdrawRequest']);
    Route::post('/status-change/{id}', [WithdrawController::class, 'withdrawStatusChange'])->middleware('admin:accounts');
    // Admin records a wallet payout made by hand (bKash, bank, cash) so the balance drops.
    Route::post('/admin-payout', [WithdrawController::class, 'adminWalletPayout'])->middleware('admin:accounts');
});

Route::prefix('reseller-store-profiles')->group(function () {
    Route::post('/add', [ResellerStoreProfileController::class, 'add']);
    Route::post('/update/{id}', [ResellerStoreProfileController::class, 'update']);
    Route::put('/update/{id}', [ResellerStoreProfileController::class, 'update']);
    Route::post('/{id}/meta-test', [ResellerStoreProfileController::class, 'metaTest']);
    Route::get('/reseller/{resellerId}', [ResellerStoreProfileController::class, 'getByReseller'])->withoutMiddleware('token');
    Route::get('/{id}', [ResellerStoreProfileController::class, 'details'])->withoutMiddleware('token');
});

Route::prefix('reseller-product-pages')->group(function () {
    Route::get('/list', [ResellerProductPageController::class, 'list']);
    Route::post('/add', [ResellerProductPageController::class, 'add']);
    Route::post('/create', [ResellerProductPageController::class, 'add']);
    Route::put('/update/{id}', [ResellerProductPageController::class, 'update']);
    Route::put('/design/{id}', [ResellerProductPageController::class, 'updateDesign']);
    Route::delete('/remove/{id}', [ResellerProductPageController::class, 'remove']);
    Route::get('/slug/{slug}', [ResellerProductPageController::class, 'getBySlug'])->withoutMiddleware('token');
    Route::get('/{id}', [ResellerProductPageController::class, 'details'])->withoutMiddleware('token');
});

Route::prefix('landing-page-orders')->group(function () {
    Route::get('/list', [LandingPageOrderController::class, 'list']);
    Route::post('/add', [LandingPageOrderController::class, 'add'])->withoutMiddleware('token');
    Route::post('/create', [LandingPageOrderController::class, 'add'])->withoutMiddleware('token');
    Route::get('/details/{id}', [LandingPageOrderController::class, 'details']);
    Route::put('/update/{id}', [LandingPageOrderController::class, 'update']);
    Route::delete('/delete/{id}', [LandingPageOrderController::class, 'delete']);
    Route::delete('/remove/{id}', [LandingPageOrderController::class, 'delete']);
    Route::post('/pass-order-to-reseller-brain/{id}', [LandingPageOrderController::class, 'passOrderToResellerBrain']);
});

// The logged-in user's own profile (reseller panel → Profile → Info / Contact)
Route::prefix('me/profile')->group(function () {
    Route::get('/', [\App\Http\Controllers\MyProfileController::class, 'show']);
    Route::put('/info', [\App\Http\Controllers\MyProfileController::class, 'updateInfo']);
    Route::put('/contact', [\App\Http\Controllers\MyProfileController::class, 'updateContact']);
});

Route::prefix('users')->group(function () {
    Route::post('/dropshipper-register', [UserController::class, 'dropshipperRegister'])->withoutMiddleware('token');
    Route::post('/create', [UserController::class, 'createUser'])->withoutMiddleware('token');
    Route::get('/admin-list', [UserController::class, 'listAdmins'])->middleware('admin');
    Route::get('/list', [UserController::class, 'listUsers'])->middleware('admin:orders');
    Route::get('/customers', [UserController::class, 'getCustomers'])->middleware('admin:orders');
    Route::get('/vendors', [UserController::class, 'getVendors'])->middleware('admin:orders');
    Route::get('/delivery-men', [UserController::class, 'getDeliveryMan'])->middleware('admin:orders');
    Route::get('/dropshippers', [UserController::class, 'getDropshipperList'])->middleware('admin:orders');
    Route::get('/dropshippers/leaderboard', [UserController::class, 'dropshipperLeaderboard'])->middleware('admin:orders');
    // Remove a dropshipper: full delete without money history, else close the account (keeps orders/money)
    Route::get('/dropshippers/removals', [\App\Http\Controllers\DropshipperRemovalController::class, 'index'])->middleware('admin:accounts');
    Route::get('/dropshippers/{id}/removal-check', [\App\Http\Controllers\DropshipperRemovalController::class, 'check'])->whereNumber('id')->middleware('admin:accounts');
    Route::post('/dropshippers/{id}/remove', [\App\Http\Controllers\DropshipperRemovalController::class, 'remove'])->whereNumber('id')->middleware('admin:accounts');
    Route::post('/login-as-dropshipper', [AuthController::class, 'loginAsDropshipper']);
    Route::get('/details/{id}', [UserController::class, 'getUserDetails']);
    Route::get('/getBalance/{id}', [UserController::class, 'getUserBalance']);
    Route::get('/{id}/payout-review', [UserController::class, 'payoutReview'])->middleware('admin:orders');
    Route::patch('/edituserprofile/{id}', [UserController::class, 'editUserProfile'])->middleware('admin:accounts');
    Route::post('/change-password', [PasswordManagementController::class, 'changeOwnPassword']);
    Route::post('/{id}/reset-password', [PasswordManagementController::class, 'adminResetPassword'])->whereNumber('id')->middleware('admin:accounts');
    Route::get('/password-logs', [PasswordManagementController::class, 'logs'])->middleware('admin:accounts');
    Route::put('/update/{id}', [UserController::class, 'updateUser']);
    Route::patch('/ban/{id}', [UserController::class, 'banToggle'])->middleware('admin:accounts');
    // Verified badge + "no reliability deposit" switch on a dropshipper
    Route::patch('/{id}/dropshipper-flags', [UserController::class, 'setDropshipperFlags'])->whereNumber('id')->middleware('admin:accounts');
    Route::patch('/unban/{id}', [UserController::class, 'unbanUser'])->middleware('admin:accounts');
    Route::patch('/{id}/employee-status', [UserController::class, 'setEmployeeStatus'])->whereNumber('id')->middleware('admin:accounts');
    Route::delete('/delete/{id}', [UserController::class, 'deleteUser'])->middleware('admin:accounts');
});

Route::prefix('categories')->group(function () {
    Route::post('/create', [CategoryController::class, 'createCategory'])->middleware('admin');
    Route::get('/list', [CategoryController::class, 'listCategories'])->withoutMiddleware('token');
    Route::get('/details/{id}', [CategoryController::class, 'getCategoryDetails']);
    Route::get('/children/{id}', [CategoryController::class, 'getCategoryChildren']);
    Route::get('/with-children', [CategoryController::class, 'getCategoryWithAllChildren']);
    Route::put('/update/{id}', [CategoryController::class, 'updateCategory'])->middleware('admin');
    Route::delete('/delete/{id}', [CategoryController::class, 'deleteCategory'])->middleware('admin');
});

Route::prefix('brands')->group(function () {
    Route::post('/create', [BrandController::class, 'createBrand']);
    Route::get('/list', [BrandController::class, 'listBrands']);
    Route::get('/details/{id}', [BrandController::class, 'getBrandDetails']);
    Route::put('/update/{id}', [BrandController::class, 'updateBrand'])->middleware('admin');
    Route::delete('/delete/{id}', [BrandController::class, 'deleteBrand']);
});

Route::prefix('products')->group(function () {
    Route::post('/create', [ProductController::class, 'createProduct']);
    Route::post('/duplicate/{id}', [ProductController::class, 'duplicateProductAndCreate']);
    Route::patch('/approval/{id}', [ProductController::class, 'productApproval']);
    Route::post('/images/upload/{productId}', [ProductController::class, 'productImageUpload']);
    Route::get('/category/wise', [ProductController::class, 'listCategoryProducts']);
    Route::get('/list', [ProductController::class, 'listProducts']);
    Route::get('/list-home-product', [ProductController::class, 'listHomeProducts'])->withoutMiddleware('token');
    Route::get('/list/featured', [ProductController::class, 'listFeaturedProducts']);
    Route::get('/list/today-deal', [ProductController::class, 'listTodayDealProducts']);
    Route::get('/details/{id}', [ProductController::class, 'getProductDetails'])->withoutMiddleware('token');
    Route::post('/update/{id}', [ProductController::class, 'updateProduct']);
    // Star shown to sellers (5/4/3/2, 1 = low budget, 0 = automatic). Admin only.
    Route::patch('/{id}/star-rating', [ProductController::class, 'setStarRating'])->whereNumber('id')->middleware('admin');
    // Product command center: focus pin (admin_fav, top of admin list) + content checklist. Admin only.
    Route::get('/{id}/focus', [ProductController::class, 'focusStatus'])->whereNumber('id')->middleware('admin');
    Route::patch('/{id}/admin-fav', [ProductController::class, 'setAdminFav'])->whereNumber('id')->middleware('admin');
    // Product command center, phase 2: potential vendors (vendor or supplier lead) + stock requirements. Admin only.
    Route::middleware('admin')->group(function () {
        Route::get('/{id}/sourcing', [\App\Http\Controllers\ProductSourcingController::class, 'show'])->whereNumber('id');
        Route::get('/{id}/sourcing/candidates', [\App\Http\Controllers\ProductSourcingController::class, 'candidates'])->whereNumber('id');
        Route::post('/{id}/potential-vendors', [\App\Http\Controllers\ProductSourcingController::class, 'addPotential'])->whereNumber('id');
        Route::patch('/{id}/potential-vendors/{pid}', [\App\Http\Controllers\ProductSourcingController::class, 'updatePotential'])->whereNumber(['id', 'pid']);
        Route::delete('/{id}/potential-vendors/{pid}', [\App\Http\Controllers\ProductSourcingController::class, 'removePotential'])->whereNumber(['id', 'pid']);
        Route::post('/{id}/stock-requirements', [\App\Http\Controllers\ProductSourcingController::class, 'addRequirement'])->whereNumber('id');
        Route::patch('/{id}/stock-requirements/{rid}', [\App\Http\Controllers\ProductSourcingController::class, 'updateRequirement'])->whereNumber(['id', 'rid']);
        Route::delete('/{id}/stock-requirements/{rid}', [\App\Http\Controllers\ProductSourcingController::class, 'removeRequirement'])->whereNumber(['id', 'rid']);
        // Phase 4: weekly focus board (all pinned products, readiness score, this week's orders)
        Route::get('/focus-board', [\App\Http\Controllers\ProductFocusBoardController::class, 'index']);
        // Phase 3: campaign dropshippers + "send to dropshipper"
        Route::get('/{id}/campaign', [\App\Http\Controllers\ProductCampaignController::class, 'show'])->whereNumber('id');
        Route::get('/{id}/campaign/candidates', [\App\Http\Controllers\ProductCampaignController::class, 'candidates'])->whereNumber('id');
        Route::post('/{id}/campaign/send', [\App\Http\Controllers\ProductCampaignController::class, 'send'])->whereNumber('id');
        Route::post('/{id}/campaign-dropshippers', [\App\Http\Controllers\ProductCampaignController::class, 'add'])->whereNumber('id');
        Route::patch('/{id}/campaign-dropshippers/{cid}', [\App\Http\Controllers\ProductCampaignController::class, 'update'])->whereNumber(['id', 'cid']);
        Route::delete('/{id}/campaign-dropshippers/{cid}', [\App\Http\Controllers\ProductCampaignController::class, 'remove'])->whereNumber(['id', 'cid']);
    });
    // Change vendor (admin product page): also updates the auto SKU and open carts, logged.
    Route::get('/{id}/vendor-change/preview', [\App\Http\Controllers\ProductVendorChangeController::class, 'preview'])->whereNumber('id')->middleware('admin');
    Route::post('/{id}/vendor-change', [\App\Http\Controllers\ProductVendorChangeController::class, 'change'])->whereNumber('id')->middleware('admin');
    Route::get('/{id}/vendor-changes', [\App\Http\Controllers\ProductVendorChangeController::class, 'history'])->whereNumber('id')->middleware('admin');
    Route::delete('/delete/{id}', [ProductController::class, 'deleteProduct']);
    // Videos (many per product: links or uploaded files, optional variant)
    Route::get('/{id}/videos', [\App\Http\Controllers\ProductVideoController::class, 'index'])->whereNumber('id');
    Route::post('/{id}/videos', [\App\Http\Controllers\ProductVideoController::class, 'store'])->whereNumber('id');
    Route::post('/{id}/videos/reorder', [\App\Http\Controllers\ProductVideoController::class, 'reorder'])->whereNumber('id');
    Route::patch('/{id}/videos/{videoId}', [\App\Http\Controllers\ProductVideoController::class, 'update'])->whereNumber(['id', 'videoId']);
    Route::delete('/{id}/videos/{videoId}', [\App\Http\Controllers\ProductVideoController::class, 'destroy'])->whereNumber(['id', 'videoId']);
    // Images
    Route::post('/images/add/{id}', [ProductController::class, 'addProductImage']);
    Route::delete('/images/delete/{imageId}', [ProductController::class, 'deleteProductImage']);
});



Route::prefix('shops')->group(function () {
    Route::post('/create', [ShopController::class, 'createShop'])->middleware('admin:accounts');
    Route::get('/list', [ShopController::class, 'listShops']);
    Route::get('/details/{id}', [ShopController::class, 'getShopDetails']);
    Route::get('/products/{id}', [ShopController::class, 'getShopProducts']);
    Route::post('/update/{id}', [ShopController::class, 'updateShop'])->middleware('admin:accounts');
    Route::patch('/status/{id}', [ShopController::class, 'updateShopStatus'])->middleware('admin:accounts');
    Route::delete('/delete/{id}', [ShopController::class, 'deleteShop'])->middleware('admin:accounts');
});





Route::prefix('carts')->group(function () {
    Route::get('/active/{userId}', [CartController::class, 'getActiveCart']);
    Route::post('/items/add', [CartController::class, 'addItemToCart']);
    Route::put('/items/update/{itemId}', [CartController::class, 'updateCartItemQty']);
    Route::delete('/items/delete/{itemId}', [CartController::class, 'removeCartItem']);
    Route::patch('/items/note/{itemId}', [CartController::class, 'addNoteInCartItem']);
    Route::delete('/clear/{userId}', [CartController::class, 'clearCart']);
});





Route::prefix('admin/orders/history')->middleware(OrderHistoryAccess::class.':admin')->group(function () {
    Route::get('/', [OrderHistoryController::class, 'admin']);
    Route::get('/orders', [OrderHistoryController::class, 'adminOrders']);
});

Route::prefix('vendor/orders/history')->middleware(OrderHistoryAccess::class.':vendor')->group(function () {
    Route::get('/', [OrderHistoryController::class, 'vendor']);
    Route::get('/orders', [OrderHistoryController::class, 'vendorOrders']);
});

Route::prefix('orders')->group(function () {
    Route::post('/checkout', [OrderController::class, 'checkout'])->middleware('log.payment:checkout_advance');
    Route::get('/check-advance-requirement', [OrderController::class, 'checkAdvanceRequirement']);
    Route::post('/{id}/pay-advance', [OrderController::class, 'payAdvance'])->middleware('log.payment:advance_pay');
    Route::post('/{id}/approve-advance', [OrderController::class, 'approveAdvance'])->middleware(['log.payment:advance_approve', 'admin:orders']);
    // Admin takes the reliability deposit from the dropshipper's wallet balance
    Route::post('/{id}/advance-from-wallet', [OrderController::class, 'adminAdvanceFromWallet'])->middleware(['log.payment:advance_from_wallet', 'admin:orders']);
    Route::post('/{id}/reject-advance', [OrderController::class, 'rejectAdvance'])->middleware(['log.payment:advance_reject', 'admin:orders']);
    Route::patch('/{id}/admin-note', [OrderController::class, 'updateAdminNote'])->middleware('admin:orders');
    Route::get('/list/{userId}', [OrderController::class, 'listOrdersByUser']);
    Route::get('/all/orders', [OrderController::class, 'allOrders'])->middleware('admin:orders');
    Route::get('/replacement-products', [OrderController::class, 'replacementProducts'])->middleware('admin:orders');
    Route::put('/update/{id}', [OrderController::class, 'updateOrder'])->middleware('admin:orders');
    // Completed orders
    Route::get('/completed', [OrderController::class, 'completedOrders'])->middleware('admin:orders');
    Route::get('/completed/{userId}', [OrderController::class, 'completedOrdersByUser']);
    Route::get('/vendor/{vendorId}', [OrderController::class, 'vendorOrderList']);
    Route::get('/details/{id}', [OrderController::class, 'getOrderDetails']);
    Route::get('/{id}/courier-events', [OrderController::class, 'courierEvents']);
    Route::get('/{id}/completion-check', [OrderController::class, 'completionCheck'])->middleware('admin:orders');
    Route::post('/{id}/courier-review/approve', [OrderController::class, 'approveCourierReview'])->middleware('admin:orders');
    Route::get('/status-summary', [OrderController::class, 'orderStatusSummary']);
    Route::post('update/status/{id}', [OrderController::class, 'updateOrderStatus']);
    Route::post('/{id}/manual-carrybee-payment', [CarrybeeWebhookController::class, 'manualOrderPayment'])->middleware('admin:accounts');
    // Item status update (for vendor/admin workflows)
    Route::patch('/item/status/{id}', [OrderController::class, 'updateOrderItemStatus']);
});

// Dropshipper payout invoices: one invoice pays a dropshipper's profit for many orders.
Route::prefix('dropshipper-payouts')->group(function () {
    Route::get('/payable-orders', [DropshipperPayoutController::class, 'payableOrders'])->middleware('admin:orders');
    Route::post('/', [DropshipperPayoutController::class, 'store'])->middleware('admin:orders');
    Route::post('/{id}/pay', [DropshipperPayoutController::class, 'pay'])->middleware('admin:orders');
    Route::post('/{id}/cancel', [DropshipperPayoutController::class, 'cancel'])->middleware('admin:orders');
    // Admin sees all; a dropshipper sees only their own.
    Route::get('/', [DropshipperPayoutController::class, 'index']);
    Route::get('/{id}', [DropshipperPayoutController::class, 'show']);
});

Route::prefix('wallet')->group(function () {
    Route::post('/topup', [WalletTopupController::class, 'requestTopup'])->middleware('log.payment:recharge_request');
    Route::get('/topup/methods', [WalletTopupController::class, 'methods']);
    Route::get('/topup/my-history', [WalletTopupController::class, 'myTopups']);
    Route::get('/topup/all', [WalletTopupController::class, 'allTopups'])->middleware('admin:accounts');
    Route::post('/topup/{id}/approve', [WalletTopupController::class, 'approveTopup'])->middleware(['log.payment:recharge_approve', 'admin:accounts']);
    Route::post('/topup/{id}/reject', [WalletTopupController::class, 'rejectTopup'])->middleware(['log.payment:recharge_reject', 'admin:accounts']);
});

Route::prefix('order-settlements')->group(function () {
    Route::get('/list', [OrderSettlementController::class, 'list'])->middleware('admin:orders');
    Route::get('/order/{orderId}', [OrderSettlementController::class, 'getSettlementRequestByOrder'])->middleware('admin:orders');
    Route::get('/get-settlement-request-by-order/{orderId}', [OrderSettlementController::class, 'getSettlementRequestByOrder'])->middleware('admin:orders');
    Route::get('/get-settlment-request-by-order/{orderId}', [OrderSettlementController::class, 'getSettlementRequestByOrder'])->middleware('admin:orders');
    Route::post('/add-settled-trx-id/{id}', [OrderSettlementController::class, 'addSettledTrxId'])->middleware('admin:accounts');
    Route::post('/settled-trx-id/{id}', [OrderSettlementController::class, 'addSettledTrxId'])->middleware('admin:accounts');
    Route::post('/settle-nowe/{id}', [OrderSettlementController::class, 'settleNowe'])->middleware('admin:accounts');
    Route::post('/settle-now/{id}', [OrderSettlementController::class, 'settleNowe'])->middleware('admin:accounts');

    // Financial stake breakdown, editable adjustments, multi-order vendor invoice, and direct dropshipper disbursement
    Route::get('/orders/{orderId}/breakdown', [OrderSettlementController::class, 'getOrderBreakdown']);
    Route::post('/orders/{orderId}/update-breakdown', [OrderSettlementController::class, 'updateOrderBreakdown'])->middleware('admin:accounts');
    Route::post('/orders/{orderId}/disburse-reseller-profit', [OrderSettlementController::class, 'disburseDropshipperProfit'])->middleware('admin:orders');
    Route::post('/vendor-invoice', [OrderSettlementController::class, 'createVendorInvoice'])->middleware('admin:accounts');
    Route::get('/vendor-invoices', [OrderSettlementController::class, 'listVendorInvoices']);
    Route::get('/vendor-invoices/{id}', [OrderSettlementController::class, 'vendorInvoiceDetails']);
    Route::post('/vendor-invoices/{id}/pay', [OrderSettlementController::class, 'payVendorInvoice']);
    Route::post('/vendor-invoices/{id}/approve', [OrderSettlementController::class, 'approveVendorInvoice'])->middleware('admin:accounts');
    Route::post('/vendor-invoices/{id}/adjust', [OrderSettlementController::class, 'adjustVendorInvoice'])->middleware('admin:orders');
    Route::post('/vendor-invoices/{id}/reject', [OrderSettlementController::class, 'rejectVendorInvoice'])->middleware('admin:accounts');
    // Replace an unpaid vendor invoice with one built from CarryBee-matched figures
    Route::post('/vendor-invoices/{id}/reissue', [\App\Http\Controllers\CarrybeeReconcileController::class, 'reissue'])->middleware('admin:accounts');
    Route::get('/admin-payment-accounts', [OrderSettlementController::class, 'getAdminPaymentAccounts'])->middleware('admin:orders');
});

Route::prefix('addresses')->group(function () {
    Route::post('/add', [DeliveryAddressController::class, 'addDeliveryAddress']);
    Route::get('/user/{userId}', [DeliveryAddressController::class, 'getAddressByUser']);
    Route::delete('/delete/{id}', [DeliveryAddressController::class, 'deleteAddress']);
    Route::patch('/inactive/{id}', [DeliveryAddressController::class, 'inactiveAddress']);
    Route::put('/update/{id}', [DeliveryAddressController::class, 'updateAddress']);
});


// Wishlist endpoints
Route::prefix('wishlists')->group(function () {
    Route::post('/add', [WishListController::class, 'addWishProduct']);
    Route::get('/list/{userId}', [WishListController::class, 'getWishList']);
    Route::delete('/delete/{id}', [WishListController::class, 'deleteWishedProduct']);
});

// Related products endpoints
Route::prefix('related-products')->group(function () {
    Route::post('/add', [RelatedProductController::class, 'addRelatedProduct'])->middleware('admin');
    Route::get('/list/{productId}', [RelatedProductController::class, 'getRelatedProduct'])->withoutMiddleware('token');
    Route::delete('/remove/{id}', [RelatedProductController::class, 'remove'])->middleware('admin');
});

// Review endpoints
Route::prefix('reviews')->group(function () {
    Route::post('/add', [ReviewController::class, 'addReview']);
    Route::get('/list', [ReviewController::class, 'getAllReview'])->withoutMiddleware('token');
    Route::get('/product/{productId}', [ReviewController::class, 'getReviewByProduct'])->withoutMiddleware('token');
    Route::get('/user/{userId}', [ReviewController::class, 'getReviewByUser']);
    Route::put('/update-by-user/{id}', [ReviewController::class, 'updateReviewByUser']);
    Route::delete('/remove/{id}', [ReviewController::class, 'removeReview']);
});


// Banner endpoints
Route::prefix('banners')->group(function () {
    Route::post('/add', [BannerController::class, 'addBanner'])->middleware('admin');
    Route::get('/active', [BannerController::class, 'getActiveBanner'])->withoutMiddleware('token');
    Route::delete('/remove/{id}', [BannerController::class, 'removeBanner'])->middleware('admin');
});


Route::prefix('attributes')->group(function () {
    Route::post('/create', [AttributeController::class, 'addAttribute'])->middleware('admin');
    Route::get('/list', [AttributeController::class, 'getAttributes']);
    Route::get('/details/{id}', [AttributeController::class, 'getAttributeWithValues']);
    Route::put('/update/{id}', [AttributeController::class, 'updateAttribute'])->middleware('admin');
    Route::delete('/delete/{id}', [AttributeController::class, 'deleteAttribute'])->middleware('admin');

    // Attribute Values
    Route::post('/values/create', [AttributeController::class, 'addAttributeValue'])->middleware('admin');
    Route::put('/values/update/{id}', [AttributeController::class, 'updateAttributeValue'])->middleware('admin');
    Route::delete('/values/delete/{id}', [AttributeController::class, 'deleteAttributeValue'])->middleware('admin');
});

Route::prefix('product-attributes')->group(function () {
    Route::post('/create', [ProductAttributeController::class, 'create']);
    Route::get('/list', [ProductAttributeController::class, 'list']);
    Route::get('/details/{id}', [ProductAttributeController::class, 'details'])->withoutMiddleware('token');
    Route::get('/by-product/{product_id}', [ProductAttributeController::class, 'getProductAttribute'])->withoutMiddleware('token');
    Route::put('/update/{id}', [ProductAttributeController::class, 'update']);
    Route::delete('/delete/{id}', [ProductAttributeController::class, 'delete']);
});

// Dropshipper clicked "Continue to Checkout" in the quick order modal (logged in; recorded for the admin report)
Route::post('/checkout-attempts', [\App\Http\Controllers\CheckoutAttemptController::class, 'store']);

// "Contact us" clicks (WhatsApp / call / email / form) for the admin activity report. Guests too.
Route::post('/activity/track', [\App\Http\Controllers\ActivityReportController::class, 'track'])->withoutMiddleware('token')->middleware('throttle:30,1');
// Dropshipper-panel page visits and button actions, sent in batches (logged-in users)
Route::post('/activity/events', [\App\Http\Controllers\ActivityEventController::class, 'store'])->middleware('throttle:30,1');
// Admin: one dropshipper's activity timeline (last 90 days)
Route::get('/admin/dropshippers/{id}/activity', [\App\Http\Controllers\ActivityEventController::class, 'timeline'])->whereNumber('id')->middleware('admin');

Route::prefix('reports')->group(function () {
    Route::get('/dashboard', [ReportController::class, 'dashboard'])->middleware('admin');
    Route::get('/cashflow-dashboard', [ReportController::class, 'cashflowDashboard'])->middleware('admin:accounts');
    // Admin dashboard: what waits for the team right now, most important first
    Route::get('/today-tasks', \App\Http\Controllers\AdminTodoController::class)->middleware('admin');
    // Quick order "Continue to Checkout" clicks: tried vs reached checkout vs ordered
    Route::get('/checkout-attempts', [\App\Http\Controllers\CheckoutAttemptController::class, 'index'])->middleware('admin:orders');
    // Activity report: what users did today / this week / this month, and who did it
    Route::get('/activity', [\App\Http\Controllers\ActivityReportController::class, 'index'])->middleware('admin');
    Route::get('/activity/hours', [\App\Http\Controllers\ActivityReportController::class, 'hours'])->middleware('admin');
    // Points per day (which day was better); only full admins change how many points an activity gives
    Route::get('/activity/points', [\App\Http\Controllers\ActivityReportController::class, 'points'])->middleware('admin');
    Route::put('/activity/points', [\App\Http\Controllers\ActivityReportController::class, 'savePoints'])->middleware('admin:accounts');
    Route::get('/activity/{key}/users', [\App\Http\Controllers\ActivityReportController::class, 'people'])->where('key', '[a-z_]+')->middleware('admin');
    // Dropshipper-panel activity: every action, funnel, top pages, who did what
    Route::get('/dropshipper-activity', [\App\Http\Controllers\ActivityEventController::class, 'index'])->middleware('admin');
    Route::get('/dropshipper-activity/pages', [\App\Http\Controllers\ActivityEventController::class, 'pages'])->middleware('admin');
    Route::get('/dropshipper-activity/{code}/users', [\App\Http\Controllers\ActivityEventController::class, 'people'])->where('code', '[a-z_.]+')->middleware('admin');
    // Who owes whom (CarryBee / vendor / admin / dropshipper) and the admin's final income
    Route::get('/money-board', [\App\Http\Controllers\AdminMoneyBoardController::class, 'index'])->middleware('admin:orders');
});

Route::prefix('ecommerce-website-leads')->group(function () {
    Route::post('/', [EcommerceWebsiteLeadController::class, 'store']);
    Route::get('/', [EcommerceWebsiteLeadController::class, 'index'])->middleware('admin');
    Route::post('/{id}/status', [EcommerceWebsiteLeadController::class, 'updateStatus'])->middleware('admin');
});

// Product Clicks Report endpoints
Route::prefix('product-clicks')->group(function () {
    Route::get('/report/monthwise', [ProductClicksController::class, 'monthwiseReport']);
    Route::get('/report/daywise', [ProductClicksController::class, 'daywiseReport']);
    Route::get('/report/last-7-days', [ProductClicksController::class, 'last7DaysReport']);
    Route::get('/leaderboard', [ProductClicksController::class, 'leaderboard']);
    Route::get('/leaderboard/dropshippers', [ProductClicksController::class, 'dropshipperLeaderboard'])->middleware('admin:orders');
    Route::get('/leaderboard/home', [ProductClicksController::class, 'homeLeaderboard'])->withoutMiddleware('token');
});

Route::prefix('product-discounts')->group(function () {
    Route::post('/create', [ProductDiscountController::class, 'create'])->middleware('admin');
    Route::get('/list', [ProductDiscountController::class, 'list']);
    Route::get('/details/{id}', [ProductDiscountController::class, 'details']);
    Route::put('/update/{id}', [ProductDiscountController::class, 'update'])->middleware('admin');
    Route::delete('/delete/{id}', [ProductDiscountController::class, 'delete'])->middleware('admin');
});

Route::prefix('price-update-logs')->group(function () {
    // Admin / product manager only: price history is internal.
    Route::get('/list', [PriceUpdateLogController::class, 'list'])->middleware('admin');
});

Route::prefix('error-logs')->group(function () {
    Route::get('/report/overall', [ErrorLogController::class, 'overallReport'])->middleware('admin:accounts');
    Route::get('/product-create', [ErrorLogController::class, 'productCreateLogs'])->middleware('admin:accounts');
    Route::get('/login', [ErrorLogController::class, 'loginLogs'])->middleware('admin:accounts');
    Route::get('/login-success', [ErrorLogController::class, 'loginSuccessLogs'])->middleware('admin:accounts');
    Route::get('/login-success/report', [ErrorLogController::class, 'loginSuccessReport'])->middleware('admin:accounts');
    Route::get('/registration', [ErrorLogController::class, 'registrationLogs'])->middleware('admin:accounts');
    Route::get('/order', [ErrorLogController::class, 'orderLogs'])->middleware('admin:accounts');
    // Failed wallet recharges / order advance payments (trx ids, amounts, who) — admins only
    Route::get('/payment', [ErrorLogController::class, 'paymentLogs'])->middleware('admin:accounts');
});

// Uploads
Route::prefix('uploads')->group(function () {
    Route::post('/image', [UploadController::class, 'uploadImage']);
    Route::get('/list', [UploadController::class, 'listUploads'])->middleware('admin');
    Route::get('/list/{userId}', [UploadController::class, 'listUploadsByUserId']);
    Route::get('/{id}', [UploadController::class, 'getUpload']);
    Route::delete('/{id}', [UploadController::class, 'deleteUpload']);
});

Route::prefix('deliveries')->group(function () {
    Route::post('/assign', [DeliveryController::class, 'assignDeliveryMan'])->middleware('admin:orders');
    Route::post('/unassign', [DeliveryController::class, 'unassignDeliveryMan'])->middleware('admin:orders');
    Route::get('/all/{deliveryManId}', [DeliveryController::class, 'getAllOrderByDeliveryMan']);
    Route::get('/assigned/{deliveryManId}', [DeliveryController::class, 'getAssignedDelivery']);
    Route::get('/completed/{deliveryManId}', [DeliveryController::class, 'getCompletedDelivery']);
    Route::get('/delivery-charge', [DeliveryController::class, 'calculateDeliveryCharge'])->withoutMiddleware('token');
});

Route::prefix('transactions')->group(function () {
    Route::get('/all', [TransactionController::class, 'allTransactions'])->middleware('admin:accounts');
    Route::get('/credit', [TransactionController::class, 'creditTransaction'])->middleware('admin:accounts');
    Route::get('/debit', [TransactionController::class, 'debitTransaction'])->middleware('admin:accounts');
    Route::get('/report', [TransactionController::class, 'transactionReport'])->middleware('admin:accounts');
    Route::get('/reseller', [TransactionController::class, 'resellerTransactions']);
    Route::get('/dropshipper/{dropshipperId}', [TransactionController::class, 'dropshipperTransactions'])->middleware('admin:accounts');
    Route::get('/reseller/advance-refunds', [TransactionController::class, 'resellerAdvanceRefunds'])
        ->middleware('admin:accounts');
    Route::get('/reseller/advance-history', [TransactionController::class, 'resellerAdvanceHistory'])
        ->middleware('admin:accounts');
});

// Facebook endpoints
Route::prefix('facebook')->group(function () {
    // One-click page connect (FacebookConnectController). Facebook itself calls the callback and the
    // data-deletion URL, so those two run without our app token.
    Route::get('/connect/start', [\App\Http\Controllers\FacebookConnectController::class, 'start'])->middleware('throttle:20,1');
    Route::get('/connect/callback', [\App\Http\Controllers\FacebookConnectController::class, 'callback'])->withoutMiddleware('token')->middleware('throttle:30,1');
    Route::get('/connect/pending/{key}', [\App\Http\Controllers\FacebookConnectController::class, 'pending'])->where('key', '[A-Za-z0-9]{40}');
    Route::post('/connect/pending/{key}', [\App\Http\Controllers\FacebookConnectController::class, 'choose'])->where('key', '[A-Za-z0-9]{40}');
    Route::get('/my-pages', [\App\Http\Controllers\FacebookConnectController::class, 'myPages']);
    Route::post('/my-pages/{id}/check', [\App\Http\Controllers\FacebookConnectController::class, 'check'])->whereNumber('id')->middleware('throttle:30,1');
    Route::delete('/my-pages/{id}', [\App\Http\Controllers\FacebookConnectController::class, 'disconnect'])->whereNumber('id');
    Route::post('/data-deletion', [\App\Http\Controllers\FacebookConnectController::class, 'dataDeletion'])->withoutMiddleware('token')->middleware('throttle:30,1');
    // Phase 2: post a product to my connected page(s)
    Route::get('/products/{id}/draft', [\App\Http\Controllers\FacebookProductPostController::class, 'draft'])->whereNumber('id');
    Route::post('/products/{id}/publish', [\App\Http\Controllers\FacebookProductPostController::class, 'publish'])->whereNumber('id')->middleware('throttle:10,1');
    // Phase 3: post history, numbers from Facebook, cancel scheduled
    Route::get('/my-posts', [\App\Http\Controllers\FacebookPostHistoryController::class, 'index']);
    Route::post('/my-posts/refresh-stats', [\App\Http\Controllers\FacebookPostHistoryController::class, 'refreshStats'])->middleware('throttle:6,1');
    Route::delete('/my-posts/{id}', [\App\Http\Controllers\FacebookPostHistoryController::class, 'cancel'])->whereNumber('id');

    Route::post('/accounts/add', [FacebookPostController::class, 'addAccount']);
    Route::get('/accounts', [FacebookPostController::class, 'getAccounts']);

    Route::post('/pages/add', [FacebookPostController::class, 'addPage']);
    Route::get('/pages', [FacebookPostController::class, 'getPages']);

    Route::post('/posts/publish', [FacebookPostController::class, 'publishContent']);
    Route::get('/posts', [FacebookPostController::class, 'getContents']);
    Route::post('/posts/republish/{id}', [FacebookPostController::class, 'rePublish']);
    Route::delete('/posts/delete/{id}', [FacebookPostController::class, 'deleteContent']);
});

Route::prefix('vendors')->group(function () {
    Route::post('/register', [VendorController::class, 'vendorRegister'])->withoutMiddleware('token');
    Route::get('/list', [VendorController::class, 'getVendorList'])->withoutMiddleware('token');
    Route::get('/stores', [VendorController::class, 'getResellerStores'])->withoutMiddleware('token');
    Route::get('/vendor/id/{id}', [VendorController::class, 'getVendorId']);
    Route::get('/profile/{id}', [VendorController::class, 'getVendorProfile'])->withoutMiddleware('token');
    Route::put('/update/{id}', [VendorController::class, 'updateVendor']);
    Route::patch('/is-active/{id}', [VendorController::class, 'isActiveVendor'])->middleware('admin:accounts');
    Route::patch('/{id}/carrybee-store', [VendorController::class, 'setDefaultCarrybeeStore'])->middleware('admin:orders');
    Route::delete('/remove/{id}', [VendorController::class, 'removeVendor'])->middleware('admin:accounts');
    Route::get('/products/{vendor_id}', [VendorController::class, 'getVendorProductList'])->withoutMiddleware('token');
    Route::get('/dashboard/report/{vendor_id}', [VendorController::class, 'getVendorDashboardReport'])->withoutMiddleware('token');
});
Route::get('/public/vendors/list', [VendorController::class, 'getVendorList'])->withoutMiddleware('token');
Route::get('/public/vendors/dashboard/report/{vendor_id}', [VendorController::class, 'getVendorDashboardReport'])->withoutMiddleware('token');
Route::get('/reseller/stores', [VendorController::class, 'getResellerStores'])->withoutMiddleware('token');
Route::get('/stores', [VendorController::class, 'getResellerStores'])->withoutMiddleware('token');

Route::prefix('task-priorities')->group(function () {
    Route::post('/create', [TaskPriorityController::class, 'create'])->middleware('admin');
    Route::get('/list', [TaskPriorityController::class, 'list'])->middleware('admin');
    Route::get('/details/{id}', [TaskPriorityController::class, 'details'])->middleware('admin');
    Route::put('/update/{id}', [TaskPriorityController::class, 'update'])->middleware('admin');
    Route::delete('/delete/{id}', [TaskPriorityController::class, 'delete'])->middleware('admin');
});

Route::prefix('task-types')->group(function () {
    Route::post('/create', [TaskTypeController::class, 'create'])->middleware('admin');
    Route::get('/list', [TaskTypeController::class, 'list'])->middleware('admin');
    Route::get('/details/{id}', [TaskTypeController::class, 'details'])->middleware('admin');
    Route::put('/update/{id}', [TaskTypeController::class, 'update'])->middleware('admin');
    Route::delete('/delete/{id}', [TaskTypeController::class, 'delete'])->middleware('admin');
});

Route::prefix('tasks')->group(function () {
    Route::post('/create', [TaskController::class, 'create'])->middleware('admin');
    Route::post('/add-task-image', [TaskController::class, 'addTaskImage'])->middleware('admin');
    Route::post('/assign', [TaskController::class, 'assignTask'])->middleware('admin');
    Route::get('/list', [TaskController::class, 'list'])->middleware('admin');
    Route::get('/status-list', [TaskTypeController::class, 'statusList'])->middleware('admin');
    Route::get('/details/{id}', [TaskController::class, 'details'])->withoutMiddleware('token');
    Route::put('/update/{id}', [TaskController::class, 'update'])->middleware('admin');
    Route::patch('/update-status/{id}', [TaskController::class, 'updateStatus'])->middleware('admin');
    Route::delete('/delete/{id}', [TaskController::class, 'delete'])->middleware('admin');
});
Route::prefix('notifications')->group(function () {

    // Every user's notifications: admins only
    Route::get('/all-list', [NotificationController::class, 'getAllNotification'])->middleware('admin');
    Route::get('/user/{userId}', [NotificationController::class, 'getNotificationByUser']);
    Route::patch('/read-unread/{id}', [NotificationController::class, 'readUnread']);
    Route::patch('/mark-all-read/{userId}', [NotificationController::class, 'markAllAsReadByUser']);
    Route::post('/test-push', [NotificationController::class, 'testPushNotification'])->middleware('admin:accounts');
});

Route::prefix('notices')->group(function () {
    Route::get('/list', [NoticeController::class, 'list'])->middleware('admin:accounts');
    Route::get('/reseller', [NoticeController::class, 'resellerNotices']);
    Route::post('/add', [NoticeController::class, 'add'])->middleware('admin:accounts');
    Route::post('/create', [NoticeController::class, 'add'])->middleware('admin:accounts');
    Route::get('/details/{id}', [NoticeController::class, 'details'])->middleware('admin:accounts');
    Route::put('/update/{id}', [NoticeController::class, 'update'])->middleware('admin:accounts');
    Route::delete('/delete/{id}', [NoticeController::class, 'delete'])->middleware('admin:accounts');
    Route::delete('/remove/{id}', [NoticeController::class, 'delete'])->middleware('admin:accounts');
});

Route::prefix('documents-kyc')->group(function () {
    Route::get('/list', [DocumentKycController::class, 'list'])->middleware('admin:accounts');
    Route::get('/user/{userId}', [DocumentKycController::class, 'getByUser']);
    Route::post('/prepare-default/{userId}', [DocumentKycController::class, 'createDefaultForUser']);
    Route::post('/add', [DocumentKycController::class, 'add'])->withoutMiddleware('token');
    Route::post('/create', [DocumentKycController::class, 'add'])->withoutMiddleware('token');
    Route::get('/details/{id}', [DocumentKycController::class, 'details']);
    Route::post('/update/{id}', [DocumentKycController::class, 'update']);
    Route::put('/update/{id}', [DocumentKycController::class, 'update']);
    Route::delete('/delete/{id}', [DocumentKycController::class, 'delete'])->middleware('admin:accounts');
    Route::delete('/remove/{id}', [DocumentKycController::class, 'delete'])->middleware('admin:accounts');
});

Route::prefix('sms')->group(function () {
    Route::post('/send-message', [MuthobartaSmsController::class, 'sendMessage'])->middleware('admin:accounts');
});

Route::prefix('delivery-companies')->group(function () {
    Route::post('/add', [DeliveryCompanyController::class, 'addDeliveryCompany'])->middleware('admin:orders');
    Route::get('/list', [DeliveryCompanyController::class, 'getDeliveryCompany'])->middleware('admin:orders');
    Route::put('/update/{id}', [DeliveryCompanyController::class, 'updateDeliveryCompany'])->middleware('admin:orders');

    // Carrybee third-party API proxy
    Route::get('/carrybee/cities', [DeliveryCompanyController::class, 'carrybeeCities'])->withoutMiddleware('token');
    Route::get('/carrybee/track/{consignmentId}', [DeliveryCompanyController::class, 'carrybeeTrackOrder'])->withoutMiddleware('token');
    Route::get('/carrybee/{vendorId}/cities/{cityId}/zones', [DeliveryCompanyController::class, 'carrybeeZones']);
    Route::get('/carrybee/{vendorId}/cities/{cityId}/zones/{zoneId}/areas', [DeliveryCompanyController::class, 'carrybeeAreas']);
    Route::get('/carrybee/{vendorId}/area-suggestion', [DeliveryCompanyController::class, 'carrybeeAreaSuggestion']);
    Route::get('/carrybee/{vendorId}/stores', [DeliveryCompanyController::class, 'carrybeeGetStores']);
    Route::post('/carrybee/{vendorId}/stores', [DeliveryCompanyController::class, 'carrybeeCreateStore'])->middleware('admin:orders');
    Route::get('/carrybee/{vendorId}/orders', [DeliveryCompanyController::class, 'carrybeeGetOrders'])->middleware('admin:orders');
    Route::get('/assigned-orders/{vendorId}', [DeliveryCompanyController::class, 'getAssinedDeliveryOrderList'])->middleware('admin:orders');
    Route::post('/carrybee/{vendorId}/orders', [DeliveryCompanyController::class, 'carrybeeCreateOrder']);
    Route::post('/carrybee/{vendorId}/orders/{consignmentId}/cancel', [DeliveryCompanyController::class, 'carrybeeCancelOrder']);
    Route::get('/carrybee/{vendorId}/orders/{consignmentId}/details', [DeliveryCompanyController::class, 'carrybeeOrderDetails'])->withoutMiddleware('token');
    Route::post('/carrybee/{vendorId}/address-details', [DeliveryCompanyController::class, 'carrybeeAddressDetails']);
    // Admin → CarryBee Invoices: every account's invoices, grouped and summed (cached 10 min, ?refresh=1).
    Route::get('/carrybee/all-invoices', [\App\Http\Controllers\CarrybeeInvoiceReportController::class, 'index'])->middleware('admin:orders');
    // Return charges dropshippers will give to the admin: list, mark received, undo (ReturnChargeReceiptService)
    Route::get('/carrybee/return-charges', [\App\Http\Controllers\ReturnChargeController::class, 'index'])->middleware('admin:orders');
    Route::post('/carrybee/return-charges/receive', [\App\Http\Controllers\ReturnChargeController::class, 'receive'])->middleware('admin:accounts');
    Route::post('/carrybee/return-charges/receipts/{id}/undo', [\App\Http\Controllers\ReturnChargeController::class, 'undo'])->middleware('admin:accounts');
    // Match our payouts with CarryBee's final invoices (CarrybeeReconcileService). {account} = platform | vendor-{id}
    Route::get('/carrybee/reconcile/{account}', [\App\Http\Controllers\CarrybeeReconcileController::class, 'report'])->middleware('admin:orders');
    Route::post('/carrybee/reconcile/{account}/sync', [\App\Http\Controllers\CarrybeeReconcileController::class, 'sync'])->middleware('admin:orders');
    Route::post('/carrybee/reconcile/orders/{orderId}/penalty', [\App\Http\Controllers\CarrybeeReconcileController::class, 'penalty'])->middleware('admin:accounts');
    Route::post('/carrybee/reconcile/flags/{id}/resolve', [\App\Http\Controllers\CarrybeeReconcileController::class, 'resolveFlag'])->middleware('admin:accounts');
    Route::get('/carrybee/{vendorId}/invoices', [DeliveryCompanyController::class, 'carrybeeInvoiceList'])->middleware('admin:orders');
    Route::get('/carrybee/{vendorId}/invoices/{invoiceId}', [DeliveryCompanyController::class, 'carrybeeInvoiceDetails'])->middleware('admin:orders');
    // Carrybee Webhook & Payment Notification Endpoints
    Route::post('/carrybee/webhook', [CarrybeeWebhookController::class, 'handle'])->withoutMiddleware('token');
    Route::get('/carrybee/unacknowledged-paid-orders', [CarrybeeWebhookController::class, 'getUnacknowledgedPaidOrders'])->middleware('admin:orders');
    Route::post('/carrybee/acknowledge-paid-order/{id}', [CarrybeeWebhookController::class, 'acknowledgePaidOrder'])->middleware('admin:orders');
    Route::post('/carrybee/test-webhook', [CarrybeeWebhookController::class, 'testWebhook'])->middleware('admin:orders');
    Route::get('/carrybee/webhook-events', [CarrybeeWebhookController::class, 'getWebhookEvents'])->middleware('admin:orders');
    Route::post('/carrybee/webhook-events/{id}/reprocess', [CarrybeeWebhookController::class, 'reprocessEvent'])->middleware('admin:orders');
    Route::get('/carrybee/webhook-health', [CarrybeeWebhookController::class, 'webhookHealth'])->middleware('admin:orders');
    Route::post('/carrybee/catch-up', [CarrybeeWebhookController::class, 'runCatchUp'])->middleware('admin:orders');
    Route::post('/carrybee/manual-order-payment/{id}', [CarrybeeWebhookController::class, 'manualOrderPayment'])->middleware('admin:accounts');
    // Order Drafts
    Route::post('/carrybee/order-drafts', [DeliveryCompanyController::class, 'orderDraftSave']);
    Route::get('/carrybee/order-drafts', [DeliveryCompanyController::class, 'orderDraftList'])->middleware('admin:orders');
    Route::get('/carrybee/order-drafts/{id}', [DeliveryCompanyController::class, 'orderDraftDetails'])->middleware('admin:orders');
    Route::put('/carrybee/order-drafts/{id}', [DeliveryCompanyController::class, 'orderDraftUpdate'])->middleware('admin:orders');
    Route::delete('/carrybee/order-drafts/{id}', [DeliveryCompanyController::class, 'orderDraftDelete'])->middleware('admin:orders');
});
Route::prefix('address')->group(function () {

    Route::get('/divisions', [AddressController::class, 'divisionsList'])->withoutMiddleware('token');
    Route::get('/districts/{id}', [AddressController::class, 'getDistrictList'])->withoutMiddleware('token');
    Route::get('/upazilas/{districtId}', [AddressController::class, 'getUpazilasByDistrict'])->withoutMiddleware('token');
});
Route::prefix('paymentmethods')->group(function () {

    Route::get('/get-payment-methods', [UserBankAccountController::class, 'getPaymentMethod']);
    Route::get('/get-user-bank-accounts/{id}', [UserBankAccountController::class, 'getUserBankAccount']);
    Route::post('/add-user-bank-account', [UserBankAccountController::class, 'addUserBankAccount']);
    Route::put('/update-user-bank-account/{id}', [UserBankAccountController::class, 'updateUserBankAccount'])->whereNumber('id');
    Route::delete('/delete-user-bank-account/{id}', [UserBankAccountController::class, 'deleteUserBankAccount'])->whereNumber('id');
    Route::post('/add-payment-method', [UserBankAccountController::class, 'addPaymentMethod'])->middleware('admin:accounts');
});

// CarryBee login keys: admins only.
Route::prefix('vendor-carrybee-credentials')->middleware('admin:orders')->group(function () {
    Route::post('/add', [VendorCarryBeeCredintialController::class, 'add']);
    Route::get('/list', [VendorCarryBeeCredintialController::class, 'list']);
    Route::get('/{id}', [VendorCarryBeeCredintialController::class, 'details']);
    Route::put('/update/{id}', [VendorCarryBeeCredintialController::class, 'update']);
    Route::delete('/delete/{id}', [VendorCarryBeeCredintialController::class, 'delete']);
});

Route::prefix('social-media-text-contents')->group(function () {
    Route::get('/list', [SocialMediaTextContentController::class, 'list']);
    Route::get('/product/{productId}', [SocialMediaTextContentController::class, 'getByProduct'])->withoutMiddleware('token');
    Route::get('/details/{id}', [SocialMediaTextContentController::class, 'details']);
    Route::post('/add', [SocialMediaTextContentController::class, 'add']);
    Route::post('/create', [SocialMediaTextContentController::class, 'add']);
    Route::post('/update/{id}', [SocialMediaTextContentController::class, 'update']);
    Route::put('/update/{id}', [SocialMediaTextContentController::class, 'update']);
    Route::patch('/toggle-active/{id}', [SocialMediaTextContentController::class, 'toggleActive']);
    Route::delete('/delete/{id}', [SocialMediaTextContentController::class, 'delete']);
    Route::delete('/remove/{id}', [SocialMediaTextContentController::class, 'delete']);
});

Route::prefix('product-assistant-qas')->group(function () {
    Route::get('/list', [ProductAssistantQaController::class, 'list']);
    Route::get('/product/{productId}', [ProductAssistantQaController::class, 'getByProduct'])->withoutMiddleware('token');
    Route::get('/details/{id}', [ProductAssistantQaController::class, 'details']);
    Route::post('/add', [ProductAssistantQaController::class, 'add']);
    Route::post('/create', [ProductAssistantQaController::class, 'add']);
    Route::post('/update/{id}', [ProductAssistantQaController::class, 'update']);
    Route::put('/update/{id}', [ProductAssistantQaController::class, 'update']);
    Route::patch('/toggle-active/{id}', [ProductAssistantQaController::class, 'toggleActive']);
    Route::delete('/delete/{id}', [ProductAssistantQaController::class, 'delete']);
    Route::delete('/remove/{id}', [ProductAssistantQaController::class, 'delete']);
});

Route::prefix('webhooks/whatsapp')->group(function () {
    Route::get('/', [WhatsAppWebhookController::class, 'verify'])->withoutMiddleware('token');
    Route::post('/', [WhatsAppWebhookController::class, 'handle'])->withoutMiddleware('token');
});

// Alias for direct CarryBee Webhook URL
Route::post('/carrybee/webhook', [CarrybeeWebhookController::class, 'handle'])->withoutMiddleware('token');

// Feed Marketing Posts & Community Endpoints
Route::prefix('feed-posts')->group(function () {
    Route::get('/', [FeedPostController::class, 'index'])->withoutMiddleware('token');
    Route::get('/list', [FeedPostController::class, 'index'])->withoutMiddleware('token');
    Route::get('/details/{id}', [FeedPostController::class, 'show'])->withoutMiddleware('token');
    Route::post('/create', [FeedPostController::class, 'store'])->middleware('admin');
    Route::post('/add', [FeedPostController::class, 'store'])->middleware('admin');
    Route::post('/update/{id}', [FeedPostController::class, 'update'])->middleware('admin');
    Route::put('/update/{id}', [FeedPostController::class, 'update'])->middleware('admin');
    Route::delete('/delete/{id}', [FeedPostController::class, 'destroy'])->middleware('admin');
    Route::delete('/remove/{id}', [FeedPostController::class, 'destroy'])->middleware('admin');

    // Facebook Reactions
    Route::post('/{id}/react', [FeedPostController::class, 'react']);

    // Comments & Nested Replies
    Route::get('/{id}/comments', [FeedPostController::class, 'getComments'])->withoutMiddleware('token');
    Route::post('/{id}/comments', [FeedPostController::class, 'addComment']);
    Route::delete('/comments/{commentId}', [FeedPostController::class, 'deleteComment']);

    // Direct Facebook Page Sharing
    Route::post('/{id}/share-to-page', [FeedPostController::class, 'shareToFacebookPage']);
});

// Legacy support alias for /getPostByType
Route::get('/getPostByType/{type}', [FeedPostController::class, 'index'])->withoutMiddleware('token');

// ==========================================
// CLAUDE CONNECTOR: a dropshipper signs in and Claude can read (only read) products, their orders and wallet.
// It has its own keys (ConnectorAuthService), so no website login token here. See docs/claude-connector.md.
// mcp-admin is the same for admins on the server's list, with other tools and an extra code at sign-in.
// ==========================================
$claudeConnector = function () {
    Route::match(['get', 'post', 'delete'], '/', [\App\Http\Controllers\McpController::class, 'handle']);
    Route::controller(\App\Http\Controllers\ConnectorOAuthController::class)->group(function () {
        Route::get('/.well-known/oauth-protected-resource', 'resourceMetadata');
        Route::get('/.well-known/openid-configuration', 'serverMetadata');
        Route::get('/.well-known/oauth-authorization-server', 'serverMetadata');
        Route::get('/oauth/jwks', 'jwks');
        Route::get('/oauth/authorize', 'showSignIn')->middleware('throttle:60,1,connector-page');
        Route::post('/oauth/authorize', 'signIn')->middleware('throttle:20,1,connector-login');
        // These three are called by Claude's own servers, so many people share one IP address.
        Route::post('/oauth/register', 'register')->middleware('throttle:300,1,connector-register');
        Route::post('/oauth/token', 'token')->middleware('throttle:600,1,connector-token');
        Route::post('/oauth/revoke', 'revoke')->middleware('throttle:300,1,connector-revoke');
    });
};
Route::prefix('mcp')->withoutMiddleware('token')->group($claudeConnector);
Route::prefix('mcp-admin')->withoutMiddleware('token')->group($claudeConnector);

// "Claude AI" page in the dropshipper panel (website login, not a Claude key)
Route::get('/connector/claude', [\App\Http\Controllers\ConnectorConnectionController::class, 'show']);
Route::delete('/connector/claude', [\App\Http\Controllers\ConnectorConnectionController::class, 'destroy']);
// The same page in the admin panel, with the log of uses
Route::get('/connector/claude-admin', [\App\Http\Controllers\ConnectorConnectionController::class, 'showAdmin'])->middleware('admin:accounts');
Route::delete('/connector/claude-admin', [\App\Http\Controllers\ConnectorConnectionController::class, 'destroyAdmin'])->middleware('admin:accounts');

// ==========================================
// PARTNER EXTERNAL API (B2B E-COMMERCE CLIENT SITES)
// ==========================================
Route::prefix('partner/v1')
    ->withoutMiddleware('token')
    ->middleware(\App\Http\Middleware\PartnerApiAuth::class)
    ->group(function () {
        Route::get('/auth/verify', [PartnerApiController::class, 'verifyAuth']);
        Route::get('/categories', [PartnerApiController::class, 'categories']);
        Route::get('/products', [PartnerApiController::class, 'products']);
        Route::get('/products/{id}', [PartnerApiController::class, 'productDetails']);
        Route::post('/orders/create', [PartnerApiController::class, 'createOrder']);
        Route::get('/orders/{orderNumber}/status', [PartnerApiController::class, 'orderStatus']);
        Route::post('/webhook/test', [PartnerApiController::class, 'testWebhook']);
    });

// ==========================================
// RESELLERBRAIN PARTNER STORE MANAGEMENT (DROPSHIPPER DASHBOARD)
// ==========================================
Route::prefix('partner/store')->group(function () {
    Route::get('/', [PartnerApiController::class, 'getStore']);
    Route::post('/save', [PartnerApiController::class, 'saveStore']);
    Route::post('/regenerate-secret', [PartnerApiController::class, 'regenerateSecret']);
});




