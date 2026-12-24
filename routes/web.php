<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\EventTypeController;
use App\Http\Controllers\RoleContactController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\EventCommentController;
use App\Http\Controllers\GraphicController;
use App\Http\Controllers\MediaLibraryController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\ImageController;
use App\Http\Controllers\PublicStorageController;
use App\Http\Controllers\StripeController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\ReportingController;
use App\Http\Controllers\InvoiceNinjaController;
use App\Http\Controllers\AppController;
use App\Http\Controllers\Api\ApiSettingsController;
use App\Http\Controllers\EmailProviderWebhookController;
use App\Http\Controllers\PublicEmailSubscriptionController;
use App\Http\Controllers\PublicEmailSignupController;
use App\Http\Controllers\EmailCampaignController;
use App\Http\Controllers\EventEmailCampaignController;
use App\Http\Controllers\TermsController;
use App\Http\Controllers\PrivacyController;
use App\Http\Controllers\DiscoveryController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\GoogleCalendarController;
use App\Http\Controllers\GoogleCalendarWebhookController;
use App\Http\Controllers\UserManagementController;
use App\Http\Controllers\Api\EventChatController;
use Illuminate\Support\Facades\Route;

if (config('app.hosted')) {
    
    // Redirect all requests to planify.com to www.planify.com
    Route::group(['domain' => 'planify.com'], function () {
        Route::get('{path?}', function ($path = null) {
            return redirect('https://www.planify.com/' . ($path ? $path : ''), 301);
        })->where('path', '.*');
    });

    if (config('app.env') != 'local') {
        Route::domain('blog.planify.com')->group(function () {
            Route::get('/', [BlogController::class, 'index'])->name('blog.index');
            Route::get('/{slug}', [BlogController::class, 'show'])->name('blog.show');
        });
    }

    Route::domain('{subdomain}.planify.com')->where(['subdomain' => '^(?!www|app).*'])->group(function () {
        Route::get('/request', [RoleController::class, 'request'])->name('role.request');
        Route::get('/follow', [RoleController::class, 'follow'])->name('role.follow');
        Route::get('/guest-add', [EventController::class, 'showGuestImport'])->name('event.guest_import');
        Route::post('/guest-add', [EventController::class, 'guestImport'])->name('event.guest_import');
        Route::post('/guest-parse', [EventController::class, 'guestParse'])->name('event.guest_parse');
        Route::post('/guest-upload-image', [EventController::class, 'guestUploadImage'])->name('event.guest_upload_image');
        Route::get('/guest-search-youtube', [RoleController::class, 'guestSearchYouTube'])->name('role.guest_search_youtube');
        Route::get('/curate-event/{hash}', [EventController::class, 'curate'])->name('event.curate');
        Route::post('/checkout', [TicketController::class, 'checkout'])->name('event.checkout');
        Route::get('/checkout/success/{sale_id}/{date}', [TicketController::class, 'success'])->name('checkout.success');
        Route::get('/checkout/cancel/{sale_id}/{date}', [TicketController::class, 'cancel'])->name('checkout.cancel');
        Route::get('/payment/success/{sale_id}', [TicketController::class, 'paymentUrlSuccess'])->name('payment_url.success');
        Route::get('/payment/cancel/{sale_id}', [TicketController::class, 'paymentUrlCancel'])->name('payment_url.cancel');
        Route::post('/event/{hash}/comments', [EventCommentController::class, 'store'])->name('event.comments.store');
        Route::get('/{slug}', [RoleController::class, 'viewGuest'])->name('event.view_guest');
        Route::post('/event/access/{hash}', [RoleController::class, 'eventAccess'])->name('event.access');
        Route::get('/invite/{token}', [RoleController::class, 'inviteAccess'])->name('event.invite');
    });
} else {
    Route::match(['get', 'post'], '/update', [AppController::class, 'update'])->name('app.update');
    Route::post('/test_database', [AppController::class, 'testDatabase'])->name('app.test_database');
}

Route::get('/storage/{path}', PublicStorageController::class)
    ->where('path', '.*')
    ->name('storage.public');

require __DIR__ . '/auth.php';

Route::middleware('throttle:30,1')->group(function () {
    Route::get('/mobile/authorize/{id}', [\App\Http\Controllers\Auth\MobileAuthorizationController::class, 'show'])->name('mobile.authorize');
    Route::post('/mobile/authorize/{id}', [\App\Http\Controllers\Auth\MobileAuthorizationController::class, 'approve'])->name('mobile.approve');
    Route::get('/mobile/authorize/{id}/{provider}', [\App\Http\Controllers\Auth\MobileAuthorizationController::class, 'redirect'])->name('mobile.provider');
    Route::get('/mobile/callback/{provider}', [\App\Http\Controllers\Auth\MobileAuthorizationController::class, 'callback'])->name('mobile.callback');
    Route::post('/mobile/callback/apple', [\App\Http\Controllers\Auth\MobileAuthorizationController::class, 'applePost']);
});

Route::get('/sitemap.xml', [HomeController::class, 'sitemap'])->name('sitemap');
Route::get('/unsubscribe', [RoleController::class, 'showUnsubscribe'])->name('role.show_unsubscribe');
Route::post('/unsubscribe', [RoleController::class, 'unsubscribe'])
    ->name('role.unsubscribe')
    ->middleware('throttle:2,2');
Route::get('/user/unsubscribe', [RoleController::class, 'unsubscribeUser'])
    ->name('user.unsubscribe')
    ->middleware('throttle:2,2');
Route::post('/public/subscribe', [PublicEmailSubscriptionController::class, 'subscribe'])->name('public.subscribe');
Route::get('/public/subscribe', [PublicEmailSignupController::class, 'show'])->name('public.subscribe.form');
Route::get('/public/subscribe/event/{hash}', [PublicEmailSignupController::class, 'show'])->name('public.subscribe.event');
Route::get('/public/confirm', [PublicEmailSubscriptionController::class, 'confirm'])
    ->name('public.confirm')
    ->middleware(['signed.debug', 'signed:relative']);
Route::get('/public/unsubscribe', [PublicEmailSubscriptionController::class, 'unsubscribe'])
    ->name('public.unsubscribe')
    ->middleware(['signed.debug', 'signed:relative']);
Route::get('/.well-known/planify.json', [DiscoveryController::class, 'manifest'])
    ->name('well_known.planify');
Route::get('/branding.json', [DiscoveryController::class, 'branding'])
    ->name('branding.json');
Route::post('/clear-pending-request', [EventController::class, 'clearPendingRequest'])->name('event.clear_pending_request');

Route::get('/terms', [TermsController::class, 'show'])->name('terms.show');
Route::get('/privacy', [PrivacyController::class, 'show'])->name('privacy.show');
Route::view('/open-source-attribution', 'public.open-source-attribution')->name('open-source.attribution');

Route::post('/stripe/webhook', [StripeController::class, 'webhook'])->name('stripe.webhook')->middleware('throttle:60,1');
Route::post('/invoiceninja/webhook/{secret}', [InvoiceNinjaController::class, 'webhook'])->name('invoiceninja.webhook')->middleware('throttle:60,1');
Route::post('/webhooks/email-provider', [EmailProviderWebhookController::class, 'handle'])->name('email_provider.webhook')->middleware('throttle:60,1');

// Google Calendar webhook routes (no auth required)
Route::get('/google-calendar/webhook', [GoogleCalendarWebhookController::class, 'verify'])->name('google.calendar.webhook.verify')->middleware('throttle:10,1');
Route::post('/google-calendar/webhook', [GoogleCalendarWebhookController::class, 'handle'])->name('google.calendar.webhook.handle')->middleware('throttle:60,1');

Route::get('/release_tickets', [TicketController::class, 'release'])->name('release_tickets')->middleware('throttle:5,1');
Route::get('/translate_data', [AppController::class, 'translateData'])->name('translate_data')->middleware('throttle:5,1');

Route::get('/ticket/qr_code/{event_id}/{secret}', [TicketController::class, 'qrCode'])->name('ticket.qr_code')->middleware('throttle:100,1');
Route::get('/ticket/view/{event_id}/{secret}', [TicketController::class, 'view'])->name('ticket.view')->middleware('throttle:100,1');
Route::get('/ticket/wallet/apple/{event_id}/{secret}', [TicketController::class, 'appleWallet'])->name('ticket.wallet.apple')->middleware('throttle:50,1');
Route::get('/ticket/wallet/google/{event_id}/{secret}', [TicketController::class, 'googleWallet'])->name('ticket.wallet.google')->middleware('throttle:50,1');

Route::middleware(['auth', 'verified', 'active'])->group(function ()
{
    Route::get('/admin/licenses', [\App\Http\Controllers\OrganizationLicenseController::class, 'index'])->name('licenses.index');
    Route::post('/admin/licenses', [\App\Http\Controllers\OrganizationLicenseController::class, 'store'])->name('licenses.store');
    Route::delete('/admin/licenses/{license}', [\App\Http\Controllers\OrganizationLicenseController::class, 'destroy'])->whereUuid('license')->name('licenses.destroy');
    Route::get('/assets/images', [ImageController::class, 'index'])->name('images.index');
    Route::post('/assets/images', [ImageController::class, 'store'])->name('images.store');
    Route::delete('/assets/images/{image}', [ImageController::class, 'destroy'])->name('images.destroy');
    Route::get('/events/{hash}/view', [EventController::class, 'view'])->name('event.view');
    Route::post('/events/{hash}/invites', [EventController::class, 'sendInvites'])->name('event.invites.send');
    Route::post('/events/{hash}/comments/{comment}/approve', [EventCommentController::class, 'approve'])->name('event.comments.approve');
    Route::post('/events/{hash}/comments/{comment}/reject', [EventCommentController::class, 'reject'])->name('event.comments.reject');
    Route::post('/events/{hash}/comments/{comment}/delete', [EventCommentController::class, 'destroy'])->name('event.comments.delete');
    Route::get('/events/{hash}/chat', [EventChatController::class, 'webIndex'])->name('event.chat.index');
    Route::post('/events/{hash}/chat', [EventChatController::class, 'webStore'])->name('event.chat.store');
    Route::post('/events/{hash}/chat/{message}/report', [EventChatController::class, 'webReport'])->name('event.chat.report');
    Route::delete('/events/{hash}/chat/{message}', [EventChatController::class, 'webDestroy'])->name('event.chat.delete');
    Route::get('/events/{hash}/sales/export/{format}', [TicketController::class, 'exportEventSales'])
        ->whereIn('format', ['csv', 'xlsx'])
        ->name('events.sales.export');
    Route::post('/events/{hash}/guest-list', [EventController::class, 'updateGuestList'])->name('events.guest_list.update');
    Route::get('/events/{hash}/clone', [EventController::class, 'cloneConfirm'])->name('events.clone.confirm');
    Route::post('/events/{hash}/clone', [EventController::class, 'clone'])->name('events.clone');
    Route::post('/events/{hash}/owner', [EventController::class, 'transferOwnership'])->name('events.owner.transfer');
    Route::put('/events/{hash}/scanners', [EventController::class, 'updateScanners'])->name('events.scanners.update');
    Route::delete('/events/{hash}', [EventController::class, 'destroyFromHome'])->name('events.destroy');
    Route::get('/{subdomain}/event-email/{hash}', [EventEmailCampaignController::class, 'index'])->name('event.email.index');
    Route::get('/{subdomain}/event-email/{hash}/compose', [EventEmailCampaignController::class, 'create'])->name('event.email.create');
    Route::post('/{subdomain}/event-email/{hash}', [EventEmailCampaignController::class, 'store'])->name('event.email.store');
    Route::post('/{subdomain}/event-email/{hash}/subscribers', [EventEmailCampaignController::class, 'updateSubscribers'])->name('event.email.subscribers.update');
    Route::get('/{subdomain}/event-email/{hash}/export/{format}', [EventEmailCampaignController::class, 'exportSubscribers'])->name('event.email.export');
    Route::delete('/{subdomain}/event-email/{hash}/templates/{template}', [EventEmailCampaignController::class, 'templateDestroy'])->name('event.email.templates.destroy');
    Route::get('/{subdomain}/event-email/{hash}/{campaign}', [EventEmailCampaignController::class, 'show'])->name('event.email.show');
    Route::post('/{subdomain}/event-email/{hash}/{campaign}/recipients/{recipient}/review', [EventEmailCampaignController::class, 'reviewRecipient'])->name('event.email.recipient.review');
    Route::post('/{subdomain}/event-email/{hash}/{campaign}/worker-stopped', [EventEmailCampaignController::class, 'markWorkerStopped'])->name('event.email.worker-stopped');
    Route::post('/{subdomain}/event-email/{hash}/{campaign}/resume', [EventEmailCampaignController::class, 'resume'])->name('event.email.resume');
    Route::post('/{subdomain}/event-email/{hash}/{campaign}/requeue', [EventEmailCampaignController::class, 'requeue'])->name('event.email.requeue');
    Route::get('/manage/venues', [RoleController::class, 'venues'])->name('role.venues');
    Route::get('/manage/curators', [RoleController::class, 'curators'])->name('role.curators');
    Route::get('/manage/talent', [RoleController::class, 'talent'])->name('role.talent');
    Route::get('/manage/contacts', [RoleController::class, 'contacts'])->name('role.contacts');
    Route::get('/manage/contacts/export/{format}', [RoleContactController::class, 'export'])
        ->whereIn('format', ['csv', 'xlsx'])
        ->name('role.contacts.export');
    Route::post('/manage/contacts', [RoleContactController::class, 'store'])->name('role.contacts.store');
    Route::put('/manage/contacts/{role}/{contact}', [RoleContactController::class, 'update'])
        ->whereNumber('role')
        ->whereNumber('contact')
        ->name('role.contacts.update');
    Route::delete('/manage/contacts/{role}/{contact}', [RoleContactController::class, 'destroy'])
        ->whereNumber('role')
        ->whereNumber('contact')
        ->name('role.contacts.destroy');
    Route::get('/new/{type}', [RoleController::class, 'create'])->name('new');
    Route::post('/validate_address', [RoleController::class, 'validateAddress'])->name('validate_address')->middleware('throttle:25,1440');
    Route::post('/store', [RoleController::class, 'store'])->name('role.store');
    Route::get('/search-roles', [RoleController::class, 'search'])->name('role.search');
    Route::get('/search-events/{subdomain}', [RoleController::class, 'searchEvents'])->name('role.search_events');
    Route::get('/admin-edit-event/{hash}', [EventController::class, 'editAdmin'])->name('event.edit_admin');
    Route::get('/pages', [RoleController::class, 'pages'])->name('role.pages');
    Route::get('/tickets', [TicketController::class, 'tickets'])->name('tickets');
    Route::get('/sales', [TicketController::class, 'sales'])->name('sales');
    Route::get('/reports', [ReportingController::class, 'index'])->name('reports.index');
    Route::get('/reports/export/{format}', [ReportingController::class, 'export'])
        ->whereIn('format', ['csv', 'xlsx'])
        ->name('reports.export');
    Route::get('/sales/export/{format}', [TicketController::class, 'exportSales'])
        ->whereIn('format', ['csv', 'xlsx'])
        ->name('sales.export');
    Route::post('/sales/action/{sale_id}', [TicketController::class, 'handleAction'])->name('sales.action');
    Route::post('/sales/{sale_id}/mark-used', [TicketController::class, 'markUsed'])->name('sales.mark_used');
    Route::post('/sales/actions', [TicketController::class, 'handleBulkAction'])->name('sales.actions');

    Route::get('/media-library', [MediaLibraryController::class, 'index'])->name('media.index');
    Route::get('/media-library/assets', [MediaLibraryController::class, 'list'])->name('media.assets.index');
    Route::post('/media-library/assets', [MediaLibraryController::class, 'store'])
        ->middleware('ability:resources.manage')
        ->name('media.assets.store');
    Route::delete('/media-library/assets/{asset}', [MediaLibraryController::class, 'destroy'])
        ->whereNumber('asset')
        ->middleware('ability:resources.manage')
        ->name('media.assets.destroy');
    Route::post('/media-library/assets/{asset}/variants', [MediaLibraryController::class, 'storeVariant'])
        ->middleware('ability:resources.manage')
        ->name('media.assets.variants.store');
    Route::get('/media-library/tags', [MediaLibraryController::class, 'tags'])->name('media.tags.index');
    Route::post('/media-library/tags', [MediaLibraryController::class, 'storeTag'])
        ->middleware('ability:resources.manage')
        ->name('media.tags.store');
    Route::delete('/media-library/tags/{tag}', [MediaLibraryController::class, 'destroyTag'])
        ->whereNumber('tag')
        ->middleware('ability:resources.manage')
        ->name('media.tags.destroy');
    Route::post('/media-library/assets/{asset}/tags', [MediaLibraryController::class, 'syncTags'])
        ->middleware('ability:resources.manage')
        ->name('media.assets.tags.sync');

    Route::middleware('ability:settings.manage')->group(function () {
        Route::prefix('settings')->name('settings.')->group(function () {
            Route::get('/', [SettingsController::class, 'index'])->name('index');
        Route::get('/general', [SettingsController::class, 'general'])->name('general');
        Route::get('/updates', [SettingsController::class, 'updates'])->name('updates');
        Route::get('/logging', [SettingsController::class, 'logging'])->name('logging');
        Route::get('/branding', [SettingsController::class, 'branding'])->name('branding');
        Route::get('/home', [SettingsController::class, 'home'])->name('home');
        Route::get('/terms', [SettingsController::class, 'terms'])->name('terms');
        Route::get('/privacy', [SettingsController::class, 'privacy'])->name('privacy');
        Route::get('/integrations', [SettingsController::class, 'integrations'])->name('integrations');
        Route::get('/wallet', [SettingsController::class, 'wallet'])->name('wallet');
        Route::get('/email', [SettingsController::class, 'email'])->name('email');
        Route::get('/email-templates', [SettingsController::class, 'emailTemplates'])->name('email_templates');
        Route::get('/email-templates/{template}', [SettingsController::class, 'showEmailTemplate'])->name('email_templates.show');
        Route::get('/backups', [SettingsController::class, 'backups'])->name('backups');
        Route::patch('/general', [SettingsController::class, 'updateGeneral'])->name('general.update');
        Route::patch('/updates', [SettingsController::class, 'updateUpdates'])->name('updates.update');
        Route::patch('/logging', [SettingsController::class, 'updateLogging'])->name('logging.update');
        Route::patch('/branding', [SettingsController::class, 'updateBranding'])->name('branding.update');
        Route::patch('/home', [SettingsController::class, 'updateHome'])->name('home.update');
        Route::patch('/terms', [SettingsController::class, 'updateTerms'])->name('terms.update');
        Route::post('/terms/refresh', [SettingsController::class, 'refreshTermsFormatting'])->name('terms.refresh');
        Route::patch('/privacy', [SettingsController::class, 'updatePrivacy'])->name('privacy.update');
        Route::post('/privacy/refresh', [SettingsController::class, 'refreshPrivacyFormatting'])->name('privacy.refresh');
        Route::patch('/wallet/apple', [SettingsController::class, 'updateAppleWallet'])->name('wallet.apple.update');
        Route::patch('/wallet/google', [SettingsController::class, 'updateGoogleWallet'])->name('wallet.google.update');
        Route::patch('/email', [SettingsController::class, 'updateMail'])->name('mail.update');
        Route::post('/email/test', [SettingsController::class, 'testMail'])->name('mail.test');
        Route::post('/email/mass-email/test', [SettingsController::class, 'testMassEmailProvider'])->name('mail.mass_email.test');
        Route::patch('/email-templates/{template}', [SettingsController::class, 'updateMailTemplate'])->name('mail_templates.update');
        Route::post('/email-templates/{template}/test', [SettingsController::class, 'testMailTemplate'])->name('mail_templates.test');
        Route::get('/backups/list', [SettingsController::class, 'listBackups'])->name('backups.list');
        Route::post('/backups', [SettingsController::class, 'createBackup'])->name('backups.create');
        Route::post('/backups/settings', [SettingsController::class, 'updateBackupSettings'])->name('backups.settings');
        Route::post('/backups/restore', [SettingsController::class, 'restoreBackup'])->name('backups.restore');
        Route::get('/backups/{filename}', [SettingsController::class, 'downloadBackup'])->name('backups.download');

        Route::get('/event-types', [EventTypeController::class, 'index'])->name('event_types.index');
        Route::post('/event-types', [EventTypeController::class, 'store'])->name('event_types.store');
        Route::patch('/event-types/{eventType}', [EventTypeController::class, 'update'])
            ->whereNumber('eventType')
            ->name('event_types.update');
        Route::delete('/event-types/{eventType}', [EventTypeController::class, 'destroy'])
            ->whereNumber('eventType')
            ->name('event_types.destroy');
        });

        Route::get('/admin/blog', [BlogController::class, 'adminIndex'])->name('blog.admin.index');
        Route::get('/admin/blog/create', [BlogController::class, 'create'])->name('blog.create');
        Route::post('/admin/blog', [BlogController::class, 'store'])->name('blog.store');
        Route::get('/admin/blog/{blogPost}/edit', [BlogController::class, 'edit'])->name('blog.edit');
        Route::put('/admin/blog/{blogPost}', [BlogController::class, 'update'])->name('blog.update');
        Route::delete('/admin/blog/{blogPost}', [BlogController::class, 'destroy'])->name('blog.destroy');
        require __DIR__ . '/admin.php';

        Route::post('/admin/blog/generate-content', [BlogController::class, 'generateContent'])->name('blog.generate-content');
    });

    Route::get('/email', [EmailCampaignController::class, 'index'])->name('email.index');
    Route::prefix('email/recovery')->name('email.recovery.')->controller(\App\Http\Controllers\EmailCampaignRecoveryController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/{campaign}', 'show')->name('show');
        Route::post('/{campaign}/recipients/{recipient}/review', 'reviewRecipient')->name('recipient.review');
        Route::post('/{campaign}/worker-stopped', 'markWorkerStopped')->name('worker-stopped');
        Route::post('/{campaign}/resume', 'resume')->name('resume');
        Route::post('/{campaign}/requeue', 'requeue')->name('requeue');
    });
    Route::get('/email/compose', [EmailCampaignController::class, 'create'])->name('email.create');
    Route::post('/email', [EmailCampaignController::class, 'store'])->name('email.store');
    Route::get('/email/campaigns/{campaign}', [EmailCampaignController::class, 'show'])->name('email.campaigns.show');
    Route::post('/email/campaigns/{campaign}/recipients/{recipient}/review', [EmailCampaignController::class, 'reviewRecipient'])->name('email.campaigns.recipient.review');
    Route::post('/email/campaigns/{campaign}/worker-stopped', [EmailCampaignController::class, 'markWorkerStopped'])->name('email.campaigns.worker-stopped');
    Route::post('/email/campaigns/{campaign}/resume', [EmailCampaignController::class, 'resume'])->name('email.campaigns.resume');
    Route::post('/email/campaigns/{campaign}/requeue', [EmailCampaignController::class, 'requeue'])->name('email.campaigns.requeue');
    Route::get('/email/subscribers', [EmailCampaignController::class, 'subscribers'])->name('email.subscribers.index');
    Route::get('/email/subscribers/{subscriber}', [EmailCampaignController::class, 'subscriberShow'])->name('email.subscribers.show');
    Route::patch('/email/subscribers/{subscriber}', [EmailCampaignController::class, 'subscriberUpdate'])->name('email.subscribers.update');
    Route::patch('/email/subscribers', [EmailCampaignController::class, 'subscriberBulkUpdate'])->name('email.subscribers.bulk');
    Route::post('/email/subscribers/add', [EmailCampaignController::class, 'subscriberAdd'])->name('email.subscribers.add');
    Route::delete('/email/subscribers/{subscriber}/lists/{list}', [EmailCampaignController::class, 'subscriberRemoveList'])->name('email.subscribers.remove_list');
    Route::get('/email/subscribers/export/{format}', [EmailCampaignController::class, 'exportSubscribers'])->name('email.subscribers.export');
    Route::get('/email/templates', [EmailCampaignController::class, 'templates'])->name('email.templates.index');
    Route::delete('/email/templates/{template}', [EmailCampaignController::class, 'templateDestroy'])->name('email.templates.destroy');
    Route::get('/email/suppressions', [EmailCampaignController::class, 'suppressions'])->name('email.suppressions.index');
    Route::post('/email/suppressions', [EmailCampaignController::class, 'suppressionStore'])->name('email.suppressions.store');
    Route::delete('/email/suppressions/{suppression}', [EmailCampaignController::class, 'suppressionDestroy'])->name('email.suppressions.destroy');

    Route::middleware('ability:users.manage')->prefix('settings/users')->name('settings.users.')->group(function () {
        Route::get('/', [UserManagementController::class, 'index'])->name('index');

        Route::get('/create', [UserManagementController::class, 'create'])->name('create');
        Route::post('/', [UserManagementController::class, 'store'])->name('store');
        Route::get('/{user}/edit', [UserManagementController::class, 'edit'])
            ->whereNumber('user')
            ->name('edit');
        Route::patch('/{user}', [UserManagementController::class, 'update'])
            ->whereNumber('user')
            ->name('update');
        Route::delete('/{user}', [UserManagementController::class, 'destroy'])
            ->whereNumber('user')
            ->name('destroy');
    });

    Route::get('/account', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/account', [ProfileController::class, 'update'])->name('profile.update');
    Route::patch('/account/payments', [ProfileController::class, 'updatePayments'])->name('profile.update_payments');
    Route::delete('/account', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('/stripe/link', [StripeController::class, 'link'])->name('stripe.link');
    Route::get('/stripe/unlink', [StripeController::class, 'unlink'])->name('stripe.unlink');
    Route::get('/stripe/complete', [StripeController::class, 'complete'])->name('stripe.complete');
    Route::get('/invoiceninja/unlink', [InvoiceNinjaController::class, 'unlink'])->name('invoiceninja.unlink');
    Route::get('/payment_url/unlink', [ProfileController::class, 'unlinkPaymentUrl'])->name('profile.unlink_payment_url');
    
    // Google Calendar routes
    Route::get('/google-calendar/redirect', [GoogleCalendarController::class, 'redirect'])->name('google.calendar.redirect');
    Route::get('/google-calendar/callback', [GoogleCalendarController::class, 'callback'])->name('google.calendar.callback');
    Route::get('/google-calendar/disconnect', [GoogleCalendarController::class, 'disconnect'])->name('google.calendar.disconnect');
    Route::get('/google-calendar/calendars', [GoogleCalendarController::class, 'getCalendars'])->name('google.calendar.calendars');
    Route::post('/google-calendar/sync-events', [GoogleCalendarController::class, 'syncEvents'])->name('google.calendar.sync_events');
    Route::post('/google-calendar/sync-event/{eventId}', [GoogleCalendarController::class, 'syncEvent'])->name('google.calendar.sync_event');
    Route::delete('/google-calendar/unsync-event/{eventId}', [GoogleCalendarController::class, 'unsyncEvent'])->name('google.calendar.unsync_event');
    Route::post('/google-calendar/role/{subdomain}', [GoogleCalendarController::class, 'updateRoleCalendar'])->name('google.calendar.update_role');
    Route::post('/google-calendar/sync-direction/{subdomain}', [GoogleCalendarController::class, 'updateSyncDirection'])->name('google.calendar.sync_direction');
    Route::post('/google-calendar/sync-from-google/{subdomain}', [GoogleCalendarController::class, 'syncFromGoogleCalendar'])->name('google.calendar.sync_from_google');
    
    Route::get('/scan', [TicketController::class, 'scan'])->name('ticket.scan');
    Route::post('/ticket/view/{event_id}/{secret}', [TicketController::class, 'scanned'])->name('ticket.scanned');

    Route::get('/{subdomain}/change-plan/{plan_type}', [RoleController::class, 'changePlan'])->name('role.change_plan');
    Route::post('/{subdomain}/availability', [RoleController::class, 'availability'])->name('role.availability');
    Route::get('/{subdomain}/edit', [RoleController::class, 'edit'])->name('role.edit');
    Route::get('/{subdomain}/subscribe', [RoleController::class, 'subscribe'])->name('role.subscribe');
    Route::get('/{subdomain}/unfollow', [RoleController::class, 'unfollow'])->name('role.unfollow');
    Route::put('/{subdomain}/update', [RoleController::class, 'update'])->name('role.update');
    Route::get('/{subdomain}/delete', [RoleController::class, 'delete'])->name('role.delete');
    Route::get('/{subdomain}/delete-image', [RoleController::class, 'deleteImage'])->name('role.delete_image');
    Route::get('/{subdomain}/add-event', [EventController::class, 'create'])->name('event.create');
    Route::get('/{subdomain}/verify/{hash}', [RoleController::class, 'verify'])->name('role.verification.verify');
    Route::get('/{subdomain}/resend', [RoleController::class, 'resendVerify'])->name('role.verification.resend');    
    Route::get('/{subdomain}/resend-invite/{hash}', [RoleController::class, 'resendInvite'])->name('role.resend_invite');
    Route::post('/{subdomain}/store-event', [EventController::class, 'store'])->name('event.store');    
    Route::get('/{subdomain}/edit-event/{hash}', [EventController::class, 'edit'])->name('event.edit');
    Route::get('/{subdomain}/event-notifications/{hash}', [EventController::class, 'notifications'])->name('event.notifications');
    Route::get('/{subdomain}/delete-event/{hash}', [EventController::class, 'delete'])->name('event.delete');
    Route::put('/{subdomain}/update-event/{hash}', [EventController::class, 'update'])->name('event.update');
    Route::get('/{subdomain}/delete-event-image', [EventController::class, 'deleteImage'])->name('event.delete_image');
    Route::get('/{subdomain}/events-graphic', [GraphicController::class, 'generateGraphic'])->name('event.generate_graphic');
    Route::get('/{subdomain}/events-graphic/data', [GraphicController::class, 'generateGraphicData'])->name('event.generate_graphic_data');
    Route::get('/{subdomain}/events-graphic/download', [GraphicController::class, 'downloadGraphic'])->name('event.download_graphic');
    Route::get('/{subdomain}/clear-videos/{event_hash}/{role_hash}', [EventController::class, 'clearVideos'])->name('event.clear_videos');
    Route::get('/{subdomain}/requests/accept-event/{hash}', [EventController::class, 'accept'])->name('event.accept');
    Route::get('/{subdomain}/requests/decline-event/{hash}', [EventController::class, 'decline'])->name('event.decline');
    Route::post('/{subdomain}/profile/update-links', [RoleController::class, 'updateLinks'])->name('role.update_links');
    Route::post('/{subdomain}/profile/remove-links', [RoleController::class, 'removeLinks'])->name('role.remove_links');
    Route::get('/{subdomain}/followers/qr-code', [RoleController::class, 'qrCode'])->name('role.qr_code');
    Route::get('/{subdomain}/team/add-member', [RoleController::class, 'createMember'])->name('role.create_member');
    Route::post('/{subdomain}/team/add-member', [RoleController::class, 'storeMember'])->name('role.store_member');
    Route::patch('/{subdomain}/team/update-member/{hash}', [RoleController::class, 'updateMember'])->name('role.update_member');
    Route::get('/{subdomain}/team/remove-member/{hash}', [RoleController::class, 'removeMember'])->name('role.remove_member');
    Route::delete('/{subdomain}/uncurate-event/{hash}', [EventController::class, 'uncurate'])->name('event.uncurate');
    Route::get('/{subdomain}/import', [EventController::class, 'showImport'])->name('event.show_import');
    Route::post('/{subdomain}/parse', [EventController::class, 'parse'])->name('event.parse');    
    Route::post('/{subdomain}/import', [EventController::class, 'import'])->name('event.import');    
    Route::post('/{subdomain}/test-import', [RoleController::class, 'testImport'])->name('role.test_import');
    Route::get('/{subdomain}/search-youtube', [RoleController::class, 'searchYouTube'])->name('role.search_youtube');
    Route::get('/{subdomain}/match-videos', [RoleController::class, 'getTalentRolesWithoutVideos'])->name('role.talent_roles_without_videos');
    Route::post('/{subdomain}/save-video', [RoleController::class, 'saveVideo'])->name('role.save_video');
    Route::post('/{subdomain}/save-videos', [RoleController::class, 'saveVideos'])->name('role.save_videos');
    Route::get('/{subdomain}/{tab}', [RoleController::class, 'viewAdmin'])->name('role.view_admin')->where('tab', 'schedule|availability|requests|profile|followers|team|plan|videos');

    Route::post('/{subdomain}/upload-image', [EventController::class, 'uploadImage'])->name('event.upload_image');

    Route::patch('/api-settings', [ApiSettingsController::class, 'update'])->name('api-settings.update');
    Route::post('/api-settings/show-key', [ApiSettingsController::class, 'showApiKey'])->name('api-settings.show-key');

});

Route::get('/tmp/event-image/{filename?}', function ($filename = null) {
    if (!$filename) {
        abort(404);
    }
    
    // Prevent path traversal attacks
    $filename = basename($filename);
    
    // Only allow alphanumeric characters, hyphens, underscores, and dots
    if (!preg_match('/^[a-zA-Z0-9._-]+$/', $filename)) {
        abort(404);
    }
    
    // Ensure filename starts with 'event_' prefix for security
    if (!str_starts_with($filename, 'event_')) {
        abort(404);
    }

    $path = '/tmp/' . $filename;
    
    if (file_exists($path)) {
        return response()->file($path);
    }

    abort(404);
})->name('event.tmp_image');

if (config('app.hosted')) {
    Route::domain('{subdomain}.planify.com')->where(['subdomain' => '^(?!www|app).*'])->group(function () {
        Route::get('/', [RoleController::class, 'viewGuest'])->name('role.view_guest');
    });
} else {
    Route::get('/{subdomain}/request', [RoleController::class, 'request'])->name('role.request');
    Route::get('/{subdomain}/follow', [RoleController::class, 'follow'])->name('role.follow');
    Route::get('/{subdomain}/guest-add', [EventController::class, 'showGuestImport'])->name('event.guest_import');
    Route::post('/{subdomain}/guest-add', [EventController::class, 'guestImport'])->name('event.guest_import');
    Route::post('/{subdomain}/guest-parse', [EventController::class, 'guestParse'])->name('event.guest_parse');
    Route::post('/{subdomain}/guest-upload-image', [EventController::class, 'guestUploadImage'])->name('event.guest_upload_image');
    Route::get('/{subdomain}/guest-search-youtube', [RoleController::class, 'guestSearchYouTube'])->name('role.guest_search_youtube');
    Route::get('/{subdomain}/curate-event/{hash}', [EventController::class, 'curate'])->name('event.curate');
    Route::post('/{subdomain}/checkout', [TicketController::class, 'checkout'])->name('event.checkout');
    Route::get('/{subdomain}/checkout/success/{sale_id}', [TicketController::class, 'success'])->name('checkout.success');
    Route::get('/{subdomain}/checkout/cancel/{sale_id}', [TicketController::class, 'cancel'])->name('checkout.cancel');
    Route::get('/{subdomain}/payment/success/{sale_id}', [TicketController::class, 'paymentUrlSuccess'])->name('payment_url.success');
    Route::get('/{subdomain}/payment/cancel/{sale_id}', [TicketController::class, 'paymentUrlCancel'])->name('payment_url.cancel');
    Route::post('/{subdomain}/event/{hash}/comments', [EventCommentController::class, 'store'])->name('event.comments.store');
    Route::get('/{subdomain}', [RoleController::class, 'viewGuest'])->name('role.view_guest');
    Route::get('/{subdomain}/{slug}', [RoleController::class, 'viewGuest'])->name('event.view_guest');
    Route::post('/{subdomain}/event/access/{hash}', [RoleController::class, 'eventAccess'])->name('event.access');
    Route::get('/{subdomain}/invite/{token}', [RoleController::class, 'inviteAccess'])->name('event.invite');
}

if (config('app.env') == 'local') {
    Route::get('/blog', [BlogController::class, 'index'])->name('blog.index');
    Route::get('/blog/{slug}', [BlogController::class, 'show'])->name('blog.show');
}

Route::get('/home', [HomeController::class, 'landing'])->name('landing');
Route::get('/{slug?}', [HomeController::class, 'root'])->name('home');

if (app()->environment(['local', 'testing'])) {
    Route::post('/__test/seed', [\App\Http\Controllers\Test\TestHelpersController::class, 'seedE2eData']);
    Route::post('/__test/teardown', [\App\Http\Controllers\Test\TestHelpersController::class, 'teardownE2eData']);
}
