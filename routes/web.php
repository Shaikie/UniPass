<?php

use App\Http\Controllers\AcademicProfileController;
use App\Http\Controllers\AccountAccessController;
use App\Http\Controllers\AccountPrivacyController;
use App\Http\Controllers\CampaignParticipationController;
use App\Http\Controllers\CertificatesController;
use App\Http\Controllers\ContributionScheduleController;
use App\Http\Controllers\EventLifecycleController;
use App\Http\Controllers\EventOperationsController;
use App\Http\Controllers\FormalLeadershipController;
use App\Http\Controllers\GoogleAccessController;
use App\Http\Controllers\InstitutionAccessController;
use App\Http\Controllers\MarketplaceController;
use App\Http\Controllers\MembershipInvitationController;
use App\Http\Controllers\MfaController;
use App\Http\Controllers\OfflineCheckinController;
use App\Http\Controllers\OrganizationBrandingController;
use App\Http\Controllers\PartnerEventsController;
use App\Http\Controllers\PaymentReceiptController;
use App\Http\Controllers\PlatformController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\RevenueAnalyticsController;
use App\Http\Controllers\SandboxSettlementController;
use App\Http\Controllers\SandboxWebhookController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\TicketPromotionController;
use App\Http\Controllers\TicketTransferController;
use App\Http\Controllers\TicketWaitlistController;
use App\Http\Controllers\WalletTicketPdfController;
use App\Http\Controllers\WorkspaceController;
use Illuminate\Support\Facades\Route;

Route::get('/', [PlatformController::class, 'home'])->name('home');
Route::get('/login', [PlatformController::class, 'loginPage'])->middleware('guest')->name('login');
Route::get('/register', [PlatformController::class, 'registerPage'])->middleware('guest')->name('register');
Route::middleware('guest')->controller(AccountAccessController::class)->group(function () {
    Route::get('/forgot-password', 'forgot')->name('password.request');
    Route::post('/forgot-password', 'sendReset')->middleware('throttle:5,1')->name('password.email');
    Route::get('/reset-password/{token}', 'reset')->name('password.reset');
    Route::post('/reset-password', 'savePassword')->middleware('throttle:5,1')->name('password.update');
});
Route::middleware('auth')->controller(AccountAccessController::class)->group(function () {
    Route::get('/verify-email', 'verification')->name('verification.notice');
    Route::post('/verify-email', 'sendVerification')->middleware('throttle:5,1')->name('verification.send');
    Route::get('/verify-email/{id}/{hash}', 'verify')->middleware(['signed', 'throttle:5,1'])->name('verification.verify');
});
Route::get('/api/events', [PlatformController::class, 'events']);
Route::get('/api/campaigns', [PlatformController::class, 'campaigns']);
Route::post('/login', [PlatformController::class, 'login'])->middleware(['guest', 'throttle:login']);
Route::post('/register', [PlatformController::class, 'register'])->middleware(['guest', 'throttle:login']);
Route::post('/logout', [PlatformController::class, 'logout'])->middleware('auth');
Route::get('/settings/profile', [AcademicProfileController::class, 'show'])->middleware('auth');
Route::patch('/settings/profile', [AcademicProfileController::class, 'update'])->middleware(['auth', 'throttle:checkout']);
Route::get('/dashboard', [PlatformController::class, 'dashboard'])->middleware('auth');
Route::get('/wallet', [PlatformController::class, 'wallet'])->middleware('auth')->name('wallet');
Route::get('/wallet/payments/{payment}/receipt', PaymentReceiptController::class)->middleware(['auth', 'throttle:checkout']);
Route::get('/wallet/{publicId}/ticket.pdf', WalletTicketPdfController::class)
    ->where('publicId', '[0-9A-HJKMNP-TV-Z]{26}')->middleware(['auth', 'throttle:checkout']);
Route::get('/wallet/{publicId}/code', [PlatformController::class, 'ticketCode'])->middleware(['auth', 'throttle:checkout']);
Route::get('/workspaces/{organization}', [WorkspaceController::class, 'show'])->middleware('auth');
Route::patch('/workspaces/{organization}/branding', OrganizationBrandingController::class)->middleware(['auth', 'throttle:checkout']);
Route::post('/api/events/{event}/ticket-categories', [WorkspaceController::class, 'category'])->middleware(['auth', 'throttle:checkout']);
Route::patch('/api/events/{event}/ticket-categories/{category}/sales-window', [WorkspaceController::class, 'categorySalesWindow'])->middleware(['auth', 'throttle:checkout']);
Route::get('/api/student-verifications', [PlatformController::class, 'studentVerificationStatus'])->middleware('auth');
Route::post('/api/student-verifications', [PlatformController::class, 'submitStudentVerification'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/student-verifications/{verification}/review', [PlatformController::class, 'reviewStudentVerification'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/ticket-categories/{category}/purchase', [PlatformController::class, 'purchase'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/ticket-categories/{category}/reserve', [PlatformController::class, 'reserve'])->middleware(['auth', 'throttle:checkout']);
Route::get('/api/events/{event}/offline-checkin', [OfflineCheckinController::class, 'manifest'])->middleware(['auth', 'throttle:scan']);
Route::post('/api/events/{event}/offline-checkin', [OfflineCheckinController::class, 'synchronize'])->middleware(['auth', 'throttle:scan']);
Route::post('/api/events/{event}/scan', [PlatformController::class, 'scan'])->middleware(['auth', 'throttle:scan']);
Route::middleware(['auth', 'throttle:checkout'])->controller(ContributionScheduleController::class)->group(function () {
    Route::get('/contribution-schedules', 'index');
    Route::post('/api/campaigns/{campaign}/schedules', 'create');
    Route::post('/contribution-schedules/{schedule}/installments/{installment}/pay', 'pay')->whereNumber(['schedule', 'installment']);
    Route::delete('/contribution-schedules/{schedule}', 'cancel')->whereNumber('schedule');
});
Route::post('/api/campaigns/{campaign}/contribute', [PlatformController::class, 'contribute'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/payments/{payment}/refund', [PlatformController::class, 'refund'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/payments/{payment}/late-refund', [PlatformController::class, 'refundLate'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/refunds/{refund}/decision', [PlatformController::class, 'decideRefund'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/expenses', [PlatformController::class, 'requestExpense'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/expenses/{expense}/decision', [PlatformController::class, 'approveExpense'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/handovers', [PlatformController::class, 'createHandover'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/handovers/{handover}/accept', [PlatformController::class, 'acceptHandover'])->middleware(['auth', 'throttle:checkout']);
Route::get('/api/notifications', [PlatformController::class, 'notifications'])->middleware('auth');
Route::post('/api/notifications/{notification}/read', [PlatformController::class, 'readNotification'])->middleware('auth');
Route::get('/settings/notifications', [PlatformController::class, 'notificationSettings'])->middleware('auth');
Route::put('/api/notification-preferences', [PlatformController::class, 'notificationPreference'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/events/{event}/seat-holds', [PlatformController::class, 'holdSeat'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/events', [PlatformController::class, 'createEvent'])->middleware(['auth', 'throttle:checkout']);
Route::patch('/api/events/{event}', [PlatformController::class, 'updateEvent'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/events/{event}/moderation', [EventOperationsController::class, 'decide'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/events/{event}/announcements', [EventOperationsController::class, 'post'])->middleware(['auth', 'throttle:checkout']);
Route::get('/api/events/{event}/announcements', [EventOperationsController::class, 'list'])->middleware('auth');
Route::post('/api/events/{event}/publish', [PlatformController::class, 'publishEvent'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/campaigns', [PlatformController::class, 'createCampaign'])->middleware(['auth', 'throttle:checkout']);
Route::patch('/api/campaigns/{campaign}', [PlatformController::class, 'updateCampaign'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/campaigns/{campaign}/publish', [PlatformController::class, 'publishCampaign'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/campaigns/{campaign}/review', [PlatformController::class, 'reviewCampaign'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/campaigns/{campaign}/close', [PlatformController::class, 'closeCampaign'])->middleware(['auth', 'throttle:checkout']);

Route::middleware(['auth', 'throttle:checkout'])->controller(CampaignParticipationController::class)->group(function () {
    Route::get('/campaigns/{campaign}/participation', 'show');
    Route::post('/campaigns/{campaign}/participation', 'join');
    Route::delete('/campaigns/{campaign}/participation', 'leave');
    Route::get('/workspaces/{organization}/campaigns/{campaign}/participants', 'roster');
});

Route::get('/api/events/{event}/seats', [PlatformController::class, 'availableSeats'])->middleware('auth');
Route::post('/api/events/{event}/seating', [WorkspaceController::class, 'seating'])->middleware(['auth', 'throttle:checkout']);

Route::prefix('/workspaces/{organization}/staff')->middleware('auth')->controller(StaffController::class)->group(function () {
    Route::get('/', 'show');
    Route::middleware('throttle:checkout')->group(function () {
        Route::post('/terms', 'createTerm');
        Route::patch('/memberships', 'updateMembership');
        Route::post('/assignments', 'assign');
        Route::delete('/assignments/{assignment}', 'revoke')->whereNumber('assignment');
    });
});

Route::post('/workspaces/{organization}/staff/invitations', [MembershipInvitationController::class, 'create'])->middleware(['auth', 'throttle:checkout']);
Route::delete('/workspaces/{organization}/staff/invitations/{invitation}', [MembershipInvitationController::class, 'revoke'])->whereNumber('invitation')->middleware(['auth', 'throttle:checkout']);
Route::get('/membership-invitations/{token}', [MembershipInvitationController::class, 'show'])->where('token', '[a-f0-9]{64}')->middleware(['auth', 'throttle:checkout'])->name('membership-invitation.show');
Route::post('/membership-invitations/{token}', [MembershipInvitationController::class, 'accept'])->where('token', '[a-f0-9]{64}')->middleware(['auth', 'throttle:checkout'])->name('membership-invitation.accept');
Route::middleware(['auth', 'throttle:checkout'])->controller(InstitutionAccessController::class)->group(function () {
    Route::get('/institutions/onboarding', 'onboarding');
    Route::post('/institutions/onboarding', 'apply');
    Route::get('/workspaces/{organization}/institution-billing', 'billing');
    Route::post('/workspaces/{organization}/institution-billing', 'stage');
});

Route::get('/workspaces/{organization}/reports', ReportsController::class)->middleware(['auth', 'throttle:checkout']);
Route::post('/workspaces/{organization}/sandbox-settlements', [SandboxSettlementController::class, 'propose'])->middleware(['auth', 'throttle:checkout']);
Route::post('/workspaces/{organization}/sandbox-settlements/{batch}/decision', [SandboxSettlementController::class, 'decide'])->whereNumber('batch')->middleware(['auth', 'throttle:checkout']);

Route::get('/verify/certificate/{code}', [CertificatesController::class, 'verify'])->where('code', '[a-f0-9]{64}')->middleware('throttle:30,1')->name('certificate.verify');
Route::middleware(['auth', 'throttle:checkout'])->controller(CertificatesController::class)->group(function () {
    Route::post('/api/events/{event}/complete', 'close');
    Route::post('/wallet/attendance/{event}', 'issue');
    Route::get('/wallet/attendance/print/{code}', 'print')->where('code', '[a-f0-9]{64}')->name('certificate.print');
    Route::delete('/api/events/{event}/certificates/{code}', 'revoke')->where('code', '[a-f0-9]{64}');
});

Route::get('/api/v1/organizations/{organization:slug}/events', PartnerEventsController::class)->middleware('throttle:partners');

Route::prefix('/workspaces/{organization}/marketplace')->middleware(['auth', 'throttle:checkout'])->controller(MarketplaceController::class)->group(function () {
    Route::get('/', 'show');
    Route::post('/vendors', 'apply');
    Route::post('/offers', 'submit');
    Route::post('/moderate/{target}/{id}', 'moderate')->whereIn('target', ['vendor', 'offer'])->whereNumber('id');
    Route::post('/offers/{offer}/reserve', 'reserve')->whereNumber('offer');
    Route::post('/reservations/{code}/checkout', 'checkout')->where('code', '[0-9A-HJKMNP-TV-Z]{26}');
    Route::post('/reservations/{code}/refund', 'requestRefund')->where('code', '[0-9A-HJKMNP-TV-Z]{26}');
    Route::post('/refunds/{id}/decision', 'decideRefund')->whereNumber('id');
    Route::patch('/reservations/{code}', 'updateReservation')->where('code', '[0-9A-HJKMNP-TV-Z]{26}');
});

Route::controller(MfaController::class)->group(function () {
    Route::get('/mfa/challenge', 'challenge')->middleware('guest')->name('mfa.challenge');
    Route::post('/mfa/challenge', 'complete')->middleware(['guest', 'throttle:mfa']);
    Route::middleware('auth')->group(function () {
        Route::get('/settings/security', 'settings');
        Route::post('/settings/security/revoke-other-sessions', 'revokeOtherSessions')->middleware('throttle:mfa');
        Route::post('/settings/security/setup', 'begin')->middleware('throttle:mfa');
        Route::post('/settings/security/enable', 'enable')->middleware('throttle:mfa');
    });
});

Route::post('/api/sandbox/webhooks/contributions', SandboxWebhookController::class)->middleware('throttle:120,1');

Route::controller(GoogleAccessController::class)->group(function () {
    Route::get('/oauth/google', 'start')->middleware(['guest', 'throttle:10,1']);
    Route::post('/settings/security/link-google', 'startLink')->middleware(['auth', 'throttle:mfa']);
    Route::get('/oauth/google/callback', 'callback')->middleware('throttle:20,1');
});

Route::post('/api/sandbox/webhooks/tickets', [SandboxWebhookController::class, 'tickets'])->middleware('throttle:120,1');

Route::get('/wallet/transfers', [TicketTransferController::class, 'index'])->middleware('auth');
Route::post('/api/tickets/{ticket}/transfers', [TicketTransferController::class, 'store'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/ticket-transfers/{transfer}/decision', [TicketTransferController::class, 'update'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/ticket-categories/{category}/waitlist', TicketWaitlistController::class)->middleware(['auth', 'throttle:checkout']);
Route::post('/api/ticket-categories/{category}/promo-quote', [TicketPromotionController::class, 'quote'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/events/{event}/promotions', [TicketPromotionController::class, 'manage'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/events/{event}/lifecycle', [EventLifecycleController::class, 'transition'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/events/{event}/cover', [EventLifecycleController::class, 'upload'])->middleware(['auth', 'throttle:checkout']);
Route::get('/events/{event}/cover', [EventLifecycleController::class, 'cover'])->middleware('throttle:120,1');
Route::get('/platform/revenue', [RevenueAnalyticsController::class, 'platform'])->middleware(['auth', 'throttle:checkout']);
Route::get('/workspaces/{organization}/analytics', [RevenueAnalyticsController::class, 'tenant'])->middleware(['auth', 'throttle:checkout']);
Route::get('/workspaces/{organization}/leadership', [FormalLeadershipController::class, 'show'])->middleware('auth');
Route::post('/api/workspaces/{organization}/leadership/positions', [FormalLeadershipController::class, 'position'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/workspaces/{organization}/leadership/handovers', [FormalLeadershipController::class, 'submit'])->middleware(['auth', 'throttle:checkout']);
Route::post('/api/workspaces/{organization}/leadership/handovers/{handover}', [FormalLeadershipController::class, 'decide'])->whereNumber('handover')->middleware(['auth', 'throttle:checkout']);
Route::get('/account/privacy', [AccountPrivacyController::class, 'show'])->middleware('auth');
Route::post('/account/privacy/export', [AccountPrivacyController::class, 'export'])->middleware(['auth', 'throttle:checkout']);
Route::post('/account/privacy/erasure', [AccountPrivacyController::class, 'requestErasure'])->middleware(['auth', 'throttle:checkout']);
Route::post('/account/privacy/erasure/{entry}/withdraw', [AccountPrivacyController::class, 'withdraw'])->whereNumber('entry')->middleware(['auth', 'throttle:checkout']);
