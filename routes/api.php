<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\ApiScheduleController;
use App\Http\Controllers\Api\ApiSettingsController;
use App\Http\Controllers\Api\ApiEventController;
use App\Http\Controllers\Api\ApiEventNotificationController;
use App\Http\Controllers\Api\ApiRoleController;
use App\Http\Controllers\Api\ApiEmailCampaignController;
use App\Http\Controllers\Api\ApiEmailListController;
use App\Http\Controllers\Api\ApiBackupController;
use App\Http\Controllers\ReportingController;
use App\Http\Controllers\Api\EventChatController;
use App\Http\Middleware\ApiAuthentication;

Route::post('/auth/mobile/start', [\App\Http\Controllers\Api\MobileAuthController::class, 'start'])->middleware('throttle:10,1');
Route::post('/auth/mobile/exchange', [\App\Http\Controllers\Api\MobileAuthController::class, 'exchange'])->middleware('throttle:30,1');
Route::get('/discovery/events', [\App\Http\Controllers\Api\PublicDiscoveryController::class, 'index'])->middleware('throttle:60,1');

Route::middleware([ApiAuthentication::class])->group(function () {
    Route::get('/auth/me', [\App\Http\Controllers\Api\MobileAuthController::class, 'me']);
    Route::post('/auth/logout', [\App\Http\Controllers\Api\MobileAuthController::class, 'logout']);
    Route::get('/schedules', [ApiScheduleController::class, 'index'])->middleware('ability:resources.view');
    //Route::post('/schedules', [ApiScheduleController::class, 'store']);
    //Route::put('/schedules/{schedule_id}', [ApiScheduleController::class, 'update']);

    Route::get('/roles', [ApiRoleController::class, 'index'])->middleware('ability:resources.view');
    Route::post('/roles', [ApiRoleController::class, 'store'])->middleware('ability:resources.manage');
    Route::delete('/roles/{role_id}', [ApiRoleController::class, 'destroy'])->middleware('ability:resources.manage');
    Route::delete('/roles/{role_id}/contacts/{contact}', [ApiRoleController::class, 'destroyContact'])->middleware('ability:resources.manage');

    Route::get('/events', [ApiEventController::class, 'index']);
    Route::get('/events/resources', [ApiEventController::class, 'resources'])->middleware('ability:resources.view');
    Route::post('/events/{subdomain}', [ApiEventController::class, 'store'])->middleware('ability:resources.manage');
    Route::post('/events/{event_id}/clone', [ApiEventController::class, 'clone']);
    Route::patch('/events/{event_id}', [ApiEventController::class, 'update']);
    Route::post('/events/{event_id}/owner', [ApiEventController::class, 'transferOwnership']);
    Route::delete('/events/{event_id}', [ApiEventController::class, 'destroy']);
    Route::post('/events/flyer/{event_id}', [ApiEventController::class, 'flyer'])->middleware('ability:resources.view');
    Route::get('/events/{event_id}/notifications', [ApiEventNotificationController::class, 'show'])->middleware('ability:resources.manage');
    Route::patch('/events/{event_id}/notifications', [ApiEventNotificationController::class, 'update'])->middleware('ability:resources.manage');
    Route::get('/events/{event_id}/chat', [EventChatController::class, 'index'])->middleware('throttle:60,1');
    Route::post('/events/{event_id}/chat', [EventChatController::class, 'store'])->middleware('throttle:30,1');
    Route::post('/events/{event_id}/chat/{message}/report', [EventChatController::class, 'report'])->middleware('throttle:30,1');
    Route::delete('/events/{event_id}/chat/{message}', [EventChatController::class, 'destroy'])->middleware('throttle:30,1');

    // Profile
    Route::patch('/profile', [\App\Http\Controllers\Api\ApiProfileController::class, 'update'])->middleware('ability:resources.manage');
    Route::delete('/profile', [\App\Http\Controllers\Api\ApiProfileController::class, 'destroy'])->middleware('ability:resources.manage');

    // Tickets
    Route::get('/tickets', [\App\Http\Controllers\Api\ApiTicketController::class, 'index'])->middleware('ability:resources.view');
    Route::get('/reports/orders', [ReportingController::class, 'apiOrders']);
    Route::get('/reports/export/{format}', [ReportingController::class, 'export'])->whereIn('format', ['csv', 'xlsx']);
    Route::get('/reports', [ReportingController::class, 'api']);
    Route::patch('/tickets/{sale_id}', [\App\Http\Controllers\Api\ApiTicketController::class, 'update'])->middleware('ability:resources.manage');
    Route::post('/tickets/scan', [\App\Http\Controllers\Api\ApiTicketController::class, 'scanByCode']);
    Route::post('/tickets/{sale_id}/scan', [\App\Http\Controllers\Api\ApiTicketController::class, 'scan'])->middleware('ability:resources.manage');
    Route::post('/tickets/{sale_id}/checkout', [\App\Http\Controllers\Api\ApiTicketController::class, 'checkout'])->middleware('ability:resources.manage');
    Route::post('/events/{event_id}/checkout', [\App\Http\Controllers\Api\ApiTicketController::class, 'createSale'])->middleware('ability:resources.manage');
    Route::post('/tickets/{sale_id}/reassign', [\App\Http\Controllers\Api\ApiTicketController::class, 'reassign'])->middleware('ability:resources.manage');
    Route::post('/tickets/{sale_id}/notes', [\App\Http\Controllers\Api\ApiTicketController::class, 'addNote'])->middleware('ability:resources.manage');

    // Talent/Performers
    Route::get('/talent', [\App\Http\Controllers\Api\ApiTalentController::class, 'index'])->middleware('ability:resources.view');
    Route::get('/talent/{id}', [\App\Http\Controllers\Api\ApiTalentController::class, 'show'])->middleware('ability:resources.view');
    Route::post('/talent', [\App\Http\Controllers\Api\ApiTalentController::class, 'store'])->middleware('ability:resources.manage');
    Route::put('/talent/{id}', [\App\Http\Controllers\Api\ApiTalentController::class, 'update'])->middleware('ability:resources.manage');
    Route::delete('/talent/{id}', [\App\Http\Controllers\Api\ApiTalentController::class, 'destroy'])->middleware('ability:resources.manage');

    // Venues
    Route::get('/venues', [\App\Http\Controllers\Api\ApiVenueController::class, 'index'])->middleware('ability:resources.view');
    Route::get('/venues/{id}', [\App\Http\Controllers\Api\ApiVenueController::class, 'show'])->middleware('ability:resources.view');
    Route::post('/venues', [\App\Http\Controllers\Api\ApiVenueController::class, 'store'])->middleware('ability:resources.manage');
    Route::put('/venues/{id}', [\App\Http\Controllers\Api\ApiVenueController::class, 'update'])->middleware('ability:resources.manage');
    Route::delete('/venues/{id}', [\App\Http\Controllers\Api\ApiVenueController::class, 'destroy'])->middleware('ability:resources.manage');

    // Check-ins
    Route::post('/checkins', [\App\Http\Controllers\Api\ApiCheckInController::class, 'store'])->middleware('ability:resources.manage');
    Route::get('/checkins', [\App\Http\Controllers\Api\ApiCheckInController::class, 'index'])->middleware('ability:resources.view');

    // Media library
    Route::get('/media', [\App\Http\Controllers\Api\ApiMediaLibraryController::class, 'list'])->middleware('ability:resources.view');
    Route::post('/media', [\App\Http\Controllers\Api\ApiMediaLibraryController::class, 'store'])->middleware('ability:resources.manage');
    Route::delete('/media/{asset}', [\App\Http\Controllers\Api\ApiMediaLibraryController::class, 'destroy'])->middleware('ability:resources.manage');
    Route::post('/media/{asset}/variant', [\App\Http\Controllers\Api\ApiMediaLibraryController::class, 'storeVariant'])->middleware('ability:resources.manage');
    Route::get('/media/tags', [\App\Http\Controllers\Api\ApiMediaLibraryController::class, 'tags'])->middleware('ability:resources.view');
    Route::post('/media/tags', [\App\Http\Controllers\Api\ApiMediaLibraryController::class, 'storeTag'])->middleware('ability:resources.manage');
    Route::delete('/media/tags/{tag}', [\App\Http\Controllers\Api\ApiMediaLibraryController::class, 'destroyTag'])->middleware('ability:resources.manage');
    Route::post('/media/{asset}/sync-tags', [\App\Http\Controllers\Api\ApiMediaLibraryController::class, 'syncTags'])->middleware('ability:resources.manage');

    // Role management (additional)
    Route::patch('/roles/{role_id}', [\App\Http\Controllers\Api\ApiRoleController::class, 'update'])->middleware('ability:resources.manage');
    Route::post('/roles/{role_id}/members', [\App\Http\Controllers\Api\ApiRoleController::class, 'storeMember'])->middleware('ability:resources.manage');
    Route::patch('/roles/{role_id}/members/{member_id}', [\App\Http\Controllers\Api\ApiRoleController::class, 'updateMember'])->middleware('ability:resources.manage');
    Route::delete('/roles/{role_id}/members/{member_id}', [\App\Http\Controllers\Api\ApiRoleController::class, 'destroyMember'])->middleware('ability:resources.manage');

    // Email lists + campaigns
    Route::post('/admin/lists/{listId}/subscribers', [ApiEmailListController::class, 'addSubscriber']);
    Route::post('/admin/campaigns', [ApiEmailCampaignController::class, 'store']);
    Route::post('/admin/campaigns/{campaignId}/send', [ApiEmailCampaignController::class, 'send']);
    Route::get('/admin/campaigns/{campaignId}', [ApiEmailCampaignController::class, 'show']);

    // Backups
    Route::get('/admin/backups', [ApiBackupController::class, 'index'])->middleware('ability:settings.manage');
    Route::post('/admin/backups', [ApiBackupController::class, 'store'])->middleware('ability:settings.manage');
    Route::post('/admin/backups/restore', [ApiBackupController::class, 'restore'])->middleware('ability:settings.manage');
});
