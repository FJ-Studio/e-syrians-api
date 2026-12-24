<?php

use App\Http\Middleware\CanVerify;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\PollController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\StatsController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\AudienceController;
use App\Http\Controllers\PasswordController;
use App\Http\Controllers\UserPollController;
use App\Http\Controllers\TwoFactorController;
use App\Http\Controllers\UserBlockController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\DiditWebhookController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\RecoveryCodeController;
use App\Http\Controllers\VerificationController;
use App\Http\Controllers\PromisePublicController;
use App\Http\Controllers\SecurityEventController;
use App\Http\Controllers\FeatureRequestController;
use App\Http\Middleware\RequirePromiseContributor;
use App\Http\Controllers\AccountDeletionController;
use App\Http\Controllers\IdentitySandboxController;
use App\Http\Controllers\PromiseTakedownController;
use App\Http\Middleware\ThrottlePromisePublicReads;
use App\Http\Controllers\DonationSettingsController;
use App\Http\Middleware\RequireCommunityVerification;
use App\Http\Controllers\SuspiciousActivityController;
use App\Http\Controllers\PromiseContributionController;
use App\Http\Controllers\IdentityVerificationController;
use App\Http\Middleware\EnsureAccountNotPendingDeletion;
use App\Http\Controllers\NotificationPreferenceController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

Route::get('/ping', function () {
    return response()->json(['message' => 'pong']);
})->name('ping');

Route::post('/webhooks/stripe/identity-verification', [IdentityVerificationController::class, 'stripeWebhook'])
    ->name('webhooks.stripe.identity-verification');

Route::post('/webhooks/didit/identity-verification', DiditWebhookController::class)
    ->middleware('throttle:didit-webhooks')
    ->name('webhooks.didit.identity-verification');

Route::get('/donations/settings', DonationSettingsController::class)
    ->middleware('throttle:60,1,donation_settings')
    ->name('donations.settings');

Route::post('/reports', [ReportController::class, 'store'])
    ->middleware(['auth:sanctum', EnsureAccountNotPendingDeletion::class, 'throttle:5,10,reports', 'recaptcha'])
    ->name('reports.store');

/*
|--------------------------------------------------------------------------
| Auth Routes (guest only)
|--------------------------------------------------------------------------
*/
Route::prefix('users')->group(function (): void {
    Route::middleware(['guest', 'throttle:6,1,register', 'recaptcha'])->post('/register', [AuthController::class, 'register'])->name('users.register');
    // Pre-registration email-availability probe used by the mobile
    // sign-up wizard (step 1 → Continue). reCAPTCHA-gated so the route
    // can't be abused as an "is this email registered?" oracle; 10/min
    // per-IP throttle is loose enough for honest typos but tight
    // enough that scanning a list is impractical.
    Route::middleware(['guest', 'throttle:10,1,email_check', 'recaptcha'])->post('/check-email-availability', [AuthController::class, 'checkEmailAvailability'])->name('users.check_email_availability');
    Route::middleware(['guest', 'throttle:6,1,login'])->post('/login', [AuthController::class, 'login']);
    Route::middleware(['guest', 'throttle:6,1,social_login'])->post('/login/social', [AuthController::class, 'socialLogin']);
    Route::middleware(['guest', 'throttle:2,1,forgot_password', 'recaptcha'])->post('/forgot-password', [PasswordController::class, 'forgot']);
    Route::middleware(['guest', 'throttle:2,1,reset_password', 'recaptcha'])->post('/reset-password', [PasswordController::class, 'reset']);

    // 2FA verification during login (no auth required, uses challenge token)
    Route::middleware(['guest', 'throttle:6,1'])->post('/2fa/verify', [TwoFactorController::class, 'verify']);
});

/*
|--------------------------------------------------------------------------
| Public User Routes
|--------------------------------------------------------------------------
*/
Route::prefix('users')->group(function (): void {
    Route::get('/first', [UserController::class, 'first']);
    Route::get('/verify/{user:uuid}', [UserController::class, 'show']);
});

/*
|--------------------------------------------------------------------------
| Authenticated User Routes — accessible EVEN with pending deletion
|--------------------------------------------------------------------------
| During the 15-day grace period, `EnsureAccountNotPendingDeletion` locks
| every other authenticated route. The endpoints in this group must stay
| reachable so a pending user can cancel deletion, terminate their
| session, bootstrap a web NextAuth session (to land on the reactivate
| screen), or set a password (defense-in-depth for a hypothetical
| social-only pending flow):
|
|   - POST /logout                       (sign out)
|   - GET  /session-bootstrap            (NextAuth Credentials bootstrap)
|   - POST /password/send-otp            (set-password OTP send)
|   - POST /password/set                 (set-password submit)
|   - GET  /account/deletion-status      (poll deletion state)
|   - POST /account/request-deletion     (enter grace period)
|   - POST /account/cancel-deletion      (leave grace period)
*/
Route::prefix('users')->middleware(['auth:sanctum'])->group(function (): void {
    // Logout stays outside the not-pending-deletion gate: a user
    // who's requested deletion should still be able to sign out.
    Route::post('/logout', [AuthController::class, 'logout']);

    // Session-bootstrap endpoint for the web NextAuth Credentials
    // provider. Same UserResource payload as /users/me, but reachable
    // during the pending-deletion grace period so a signing-in user
    // can be routed to /account/deletion-pending instead of being
    // rejected at the Credentials.authorize() stage.
    Route::get('/session-bootstrap', [UserController::class, 'sessionBootstrap'])
        ->middleware(['throttle:30,1,session_bootstrap'])
        ->name('users.session-bootstrap');

    // Password set-up endpoints. Exempted from the pending-deletion
    // gate as defense-in-depth so that a social-only pending user can
    // theoretically set a password mid-grace-period and then cancel
    // the deletion. Not strictly reachable today (request-deletion
    // requires a password itself, so a passwordless user can't
    // enter the pending state), but keeping these unblocked makes
    // the middleware layer forward-compatible if that gate ever
    // changes.
    Route::middleware(['throttle:3,1,send-setup-otp', 'recaptcha'])->post('/password/send-otp', [PasswordController::class, 'sendSetupOtp']);
    Route::middleware(['throttle:3,1,set-password', 'recaptcha'])->post('/password/set', [PasswordController::class, 'setPassword']);

    Route::prefix('account')->group(function (): void {
        Route::get('/deletion-status', [AccountDeletionController::class, 'deletionStatus'])
            ->middleware(['throttle:30,1,deletion_status'])
            ->name('users.account.deletion-status');
        Route::post('/request-deletion', [AccountDeletionController::class, 'requestDeletion'])
            ->middleware(['throttle:5,1,request_deletion', 'recaptcha'])
            ->name('users.account.request-deletion');
        Route::post('/cancel-deletion', [AccountDeletionController::class, 'cancelDeletion'])
            ->middleware(['throttle:5,1,cancel_deletion', 'recaptcha'])
            ->name('users.account.cancel-deletion');
    });
});

/*
|--------------------------------------------------------------------------
| Authenticated User Routes — blocked during pending deletion
|--------------------------------------------------------------------------
*/
Route::prefix('users')->middleware(['auth:sanctum', EnsureAccountNotPendingDeletion::class])->group(function (): void {
    Route::prefix('identity-verification')->controller(IdentityVerificationController::class)->middleware('throttle:30,1,identity-verification')->group(function (): void {
        Route::get('/', 'show');
        Route::get('/history', 'history');
        Route::get('/checkout/{order}', 'checkoutStatus')->whereUuid('order');
        Route::post('/checkout', 'createCheckout')->middleware('throttle:5,1,identity-checkout');
        Route::post('/store-purchases', 'redeemStorePurchase')->middleware(['throttle:12,1,identity-store', 'recaptcha']);
        Route::post('/gift-code', 'giftCode');
        Route::post('/{credit}/gift', 'gift')->whereUuid('credit');
        Route::post('/{credit}/start', 'start')->whereUuid('credit');
        Route::post('/{credit}/refresh', 'refresh')->whereUuid('credit');
    });
    Route::prefix('identity-sandbox')->controller(IdentitySandboxController::class)->middleware('throttle:30,1,identity-sandbox')->group(function (): void {
        Route::get('/', 'show');
        Route::get('/history', 'history');
        Route::post('/claim', 'claim');
        Route::post('/store-purchases', 'redeemStorePurchase')->middleware(['throttle:12,1,identity-sandbox-store', 'recaptcha']);
        Route::post('/gift-code', 'giftCode');
        Route::post('/{credit}/gift', 'gift')->whereUuid('credit');
        Route::post('/{credit}/start', 'start')->whereUuid('credit');
        Route::post('/{credit}/refresh', 'refresh')->whereUuid('credit');
    });

    Route::get('/blocks', [UserBlockController::class, 'index'])->middleware('throttle:60,1');
    Route::put('/blocks/{uuid}', [UserBlockController::class, 'store'])->whereUuid('uuid')->middleware('throttle:30,1');
    Route::delete('/blocks/{uuid}', [UserBlockController::class, 'destroy'])->whereUuid('uuid')->middleware('throttle:30,1');

    // Current user
    Route::get('/me', [UserController::class, 'me'])->name('users.me');

    // Password management. `send-otp` and `set` live in the
    // pending-deletion-safe group above (defense-in-depth so a
    // social-only user could theoretically set a password mid-grace
    // period). `change-password` stays here — it needs a current
    // password and only makes sense for accounts in normal state.
    Route::middleware(['throttle:3,1,change-password', 'recaptcha'])->post('/change-password', [PasswordController::class, 'change']);

    // Email & verification
    Route::middleware(['throttle:1,1,change-email', 'recaptcha'])->post('/change-email', [ProfileController::class, 'changeEmail']);
    Route::middleware(['throttle:1,1,get-verification-email', 'recaptcha'])->post('/get-email-verification-link', [AuthController::class, 'getEmailVerificationLink']);

    // Notification preferences
    Route::middleware(['throttle:1,1,change-notifications', 'recaptcha'])->post('/change-notifications', [ProfileController::class, 'changeNotifications']);

    // Notifications
    Route::prefix('notifications')->group(function (): void {
        Route::get('/', [NotificationController::class, 'index']);
        Route::post('/mark-all-read', [NotificationController::class, 'markAllAsRead']);
        Route::post('/{id}/mark-read', [NotificationController::class, 'markAsRead']);
        Route::delete('/{id}', [NotificationController::class, 'destroy']);
    });

    Route::get('/notification-preferences', [NotificationPreferenceController::class, 'show']);
    Route::get('/security-events', [SecurityEventController::class, 'index']);
    Route::get('/sessions', [SessionController::class, 'index'])->middleware('throttle:60,1,sessions_read');
    Route::delete('/sessions', [SessionController::class, 'destroyOthers'])->middleware('throttle:15,1,sessions_write');
    Route::delete('/sessions/{session}', [SessionController::class, 'destroy'])->whereNumber('session')->middleware('throttle:15,1,sessions_write');
    Route::get('/announcements/{announcement}', [AnnouncementController::class, 'show'])->whereNumber('announcement');
    Route::patch('/notification-preferences', [NotificationPreferenceController::class, 'update'])
        ->middleware('throttle:60,1,notification_preferences');

    // Two-Factor Authentication
    Route::prefix('2fa')->group(function (): void {
        Route::get('/status', [TwoFactorController::class, 'status']);
        Route::post('/setup', [TwoFactorController::class, 'setup']);
        Route::post('/confirm', [TwoFactorController::class, 'confirm']);
        Route::post('/disable', [TwoFactorController::class, 'disable']);
    });

    // Recovery codes
    Route::get('/recovery-codes', [RecoveryCodeController::class, 'index']);
    Route::post('/recovery-codes/regenerate', [RecoveryCodeController::class, 'regenerate']);

    // User verification
    Route::post('/verify', [VerificationController::class, 'verify'])->middleware([CanVerify::class, 'recaptcha'])->name('users.verify');

    // User's polls, votes, reactions
    Route::get('/my-polls', [UserPollController::class, 'myPolls']);
    Route::get('/my-reactions', [UserPollController::class, 'myReactions']);
    Route::get('/my-votes', [UserPollController::class, 'myVotes']);

    // User's verifications
    Route::get('/my-verifications', [VerificationController::class, 'myVerifications']);
    Route::get('/my-verifiers', [VerificationController::class, 'myVerifiers']);
    // Cancel a verification the auth user previously sent. POST
    // (not DELETE) because the row stays in the DB — we soft-cancel
    // via `cancelled_at` + payload to preserve the audit trail.
    Route::post('/verifications/{verification}/cancel', [VerificationController::class, 'cancel'])
        ->name('users.verifications.cancel');

    // Expo Push registration, scoped to the current bearer-token session.
    //
    // POST   /users/devices             — register or re-register
    // DELETE /users/devices/{device}    — disable by public device UUID
    //
    // Throttled per-user (30 writes/min) to absorb a buggy SDK build
    // that re-registers on every notification — generous enough that
    // legitimate clients (one register at login, occasional re-register
    // on subscription change) never hit the limit.
    Route::middleware(['throttle:30,1,devices'])->group(function (): void {
        Route::post('/devices', [DeviceController::class, 'store'])->name('users.devices.store');
        // Raw string param (NOT implicit route-model binding). We
        // handle the "device not found" case ourselves and return
        // 204 either way — the spec says DELETE is idempotent and
        // must not leak whether a given device UUID exists.
        // Implicit binding would 404 before the controller runs,
        // which contradicts that contract.
        Route::delete('/devices/{device}', [DeviceController::class, 'destroy'])->whereUuid('device')->name('users.devices.destroy');
    });

    // Profile updates — all protected by reCAPTCHA except language (silent
    // preference toggle with no user-visible form).
    Route::middleware(['recaptcha'])->group(function (): void {
        Route::post('/update/basic-info', [ProfileController::class, 'updateBasicInfo'])->name('users.update.basic-info');
        Route::post('/update/social', [ProfileController::class, 'updateSocialLinks'])->name('users.update.social');
        Route::post('/update/avatar', [ProfileController::class, 'updateAvatar'])->name('users.update.avatar');
        Route::post('/update/address', [ProfileController::class, 'updateAddress'])->name('users.update.address');
        Route::post('/update/census', [ProfileController::class, 'updateCensus'])->name('users.update.census');
    });
    Route::post('/update/language', [ProfileController::class, 'updateLanguage'])->middleware(['throttle:4,1,change-language']);

    /*
    |----------------------------------------------------------------
    | Audiences — reusable identifier lists for poll audience gating.
    |----------------------------------------------------------------
    | RequireCommunityVerification gates the whole group: an unverified user has
    | no legitimate reason to hoard other people's national IDs,
    | and the only place these lists are useful is a poll (which
    | already requires verification to create).
    |
    | Writes are throttled per-route + require recaptcha, matching
    | the pattern used by profile updates and poll creation. Reads
    | are throttled but not recaptcha-gated.
    */
    Route::prefix('audiences')->middleware([RequireCommunityVerification::class])->group(function (): void {
        Route::get('/', [AudienceController::class, 'index'])
            ->middleware(['throttle:60,1,audiences_list']);
        Route::post('/', [AudienceController::class, 'store'])
            ->middleware(['throttle:10,1,audience_create', 'recaptcha']);
        Route::get('/{uuid}', [AudienceController::class, 'show'])
            ->middleware(['throttle:120,1,audiences_show']);
        Route::patch('/{uuid}', [AudienceController::class, 'update'])
            ->middleware(['throttle:20,1,audience_update', 'recaptcha']);
        Route::delete('/{uuid}', [AudienceController::class, 'destroy'])
            ->middleware(['throttle:10,1,audience_delete', 'recaptcha']);
        Route::post('/{uuid}/entries', [AudienceController::class, 'addEntries'])
            ->middleware(['throttle:30,1,audience_entries_add', 'recaptcha']);
        // Bulk-remove — one request per user action instead of N.
        // Kept separate from the per-id DELETE below because DELETE
        // with a request body is technically allowed but tooling-hostile;
        // POST /_bulk-remove signals intent and lets browsers, proxies,
        // and clients handle a body without surprise.
        Route::post('/{uuid}/entries/_bulk-remove', [AudienceController::class, 'removeEntries'])
            ->middleware(['throttle:20,1,audience_entries_bulk_remove', 'recaptcha']);
        Route::delete('/{uuid}/entries/{entry}', [AudienceController::class, 'removeEntry'])
            ->middleware(['throttle:60,1,audience_entries_remove', 'recaptcha'])
            ->whereNumber('entry');
        Route::post('/{uuid}/resolve', [AudienceController::class, 'refreshResolution'])
            ->middleware(['throttle:5,1,audience_resolve', 'recaptcha']);
    });
});

/*
|--------------------------------------------------------------------------
| Poll Routes
|--------------------------------------------------------------------------
*/
Route::prefix('polls')->group(function (): void {
    Route::get('/', [PollController::class, 'index']);
    Route::middleware(['auth:sanctum', EnsureAccountNotPendingDeletion::class])->group(function (): void {
        Route::get('/option-voters', [PollController::class, 'optionVoters']);
        Route::post('/', [PollController::class, 'store'])->middleware([RequireCommunityVerification::class, 'recaptcha']);
        // Creator-only edit payload. Must be declared BEFORE
        // `/{poll}` so the literal segment doesn't get swallowed by
        // the dynamic show route. Sits under auth:sanctum; the
        // controller checks ownership.
        Route::get('/{poll}/edit', [PollController::class, 'editPayload']);
        // Edit gate is in UpdatePollRequest::authorize (ownership +
        // zero-votes). Must be PATCH not POST so it doesn't collide
        // with the public `/{poll}` show route below.
        Route::patch('/{poll}', [PollController::class, 'update'])->middleware([RequireCommunityVerification::class, 'recaptcha']);
        // Uses `{pollId}` (not `{poll}`) on purpose: the
        // AppServiceProvider's `Route::bind('poll', …)` resolves
        // the parameter to a Poll model without the `public_polls`
        // global scope, but it does NOT apply `withTrashed()`.
        // Status toggles a soft-deleted poll (Activate flips it
        // back), so the controller has to do its own withTrashed
        // lookup. A different parameter name keeps the binding
        // out of the way and lets `int $pollId` resolve naturally.
        Route::post('/status/{pollId}', [PollController::class, 'status'])->middleware('recaptcha');
        Route::post('/vote', [PollController::class, 'vote'])->middleware([RequireCommunityVerification::class, 'recaptcha']);
        Route::post('/react', [PollController::class, 'react'])->middleware([RequireCommunityVerification::class, 'recaptcha']);
    });
    Route::get('/audience', [PollController::class, 'audience']);
    Route::get('/{poll}', [PollController::class, 'show']);
});

/*
|--------------------------------------------------------------------------
| Feature Request Routes
|--------------------------------------------------------------------------
*/
Route::prefix('feature-requests')->group(function (): void {
    Route::get('/', [FeatureRequestController::class, 'index']);
    Route::middleware(['auth:sanctum', EnsureAccountNotPendingDeletion::class])->group(function (): void {
        Route::post('/', [FeatureRequestController::class, 'store'])
            ->middleware([RequireCommunityVerification::class, 'throttle:5,10,feature_request_store', 'recaptcha']);
        Route::post('/vote', [FeatureRequestController::class, 'vote'])
            ->middleware([RequireCommunityVerification::class, 'throttle:30,1,feature_request_vote', 'recaptcha']);
        Route::delete('/vote/{id}', [FeatureRequestController::class, 'unvote'])
            ->middleware([RequireCommunityVerification::class, 'throttle:30,1,feature_request_vote', 'recaptcha'])
            ->whereNumber('id');

        // Admin-only moderation + timeline transitions. Gated by Spatie's
        // role middleware (registered automatically by spatie/laravel-permission).
        Route::middleware(['role:admin'])->group(function (): void {
            Route::post('/{id}/timeline', [FeatureRequestController::class, 'timeline'])
                ->whereNumber('id');
            Route::delete('/{id}', [FeatureRequestController::class, 'destroy'])
                ->whereNumber('id');
            Route::post('/{id}/restore', [FeatureRequestController::class, 'restore'])
                ->whereNumber('id');
        });
    });
    Route::get('/{featureRequest}', [FeatureRequestController::class, 'show'])
        ->whereNumber('featureRequest');
});

/*
|--------------------------------------------------------------------------
| Promise Tracker — private contributions and editorial publication
|--------------------------------------------------------------------------
*/
Route::name('promise-tracker.')
    ->controller(PromiseContributionController::class)
    ->middleware(['auth:sanctum', EnsureAccountNotPendingDeletion::class, 'cache.headers:private;no_store'])
    ->group(function (): void {
        Route::middleware('throttle:60,1,promise_contribution_reads')->group(function (): void {
            Route::get('/users/promise-contributions', 'mine')->name('mine');
            Route::get('/promise-contributions/{uuid}', 'show')->whereUuid('uuid')->name('show');
        });

        Route::middleware([RequirePromiseContributor::class, 'throttle:20,1,promise_contribution_writes', 'recaptcha'])->group(function (): void {
            Route::post('/promise-submissions', 'store')->name('store');
            Route::post('/promise-directory-submissions', 'storeDirectoryProposal')->name('directory.store');
            Route::patch('/promise-contributions/{uuid}', 'edit')->whereUuid('uuid')->name('edit');
            Route::post('/promise-contributions/{uuid}/submit', 'submit')->whereUuid('uuid')->name('submit');
            Route::post('/promises/{uuid}/updates', 'storeTimelineUpdate')->whereUuid('uuid')->name('timeline.store');
        });

        Route::prefix('editorial')->name('editorial.')->middleware('role:admin')->group(function (): void {
            Route::middleware('throttle:60,1,promise_editorial_reads')->group(function (): void {
                Route::get('/promise-contributions', 'queue')->name('queue');
                Route::get('/promise-contributions/{uuid}', 'showForReview')->whereUuid('uuid')->name('show');
                Route::get('/promises/{uuid}', 'showWorkingPromise')->whereUuid('uuid')->name('working.show');
            });
            Route::middleware(['throttle:20,1,promise_editorial_writes', 'recaptcha'])->group(function (): void {
                Route::post('/promises', 'store')->name('working.store');
                Route::patch('/promises/{uuid}', 'editWorkingPromise')->whereUuid('uuid')->name('working.edit');
                Route::post('/promise-contributions/{uuid}/{decision}', 'decide')->whereUuid('uuid')
                    ->whereIn('decision', ['approve', 'reject', 'request-changes'])->name('decide');
                Route::post('/promises/{uuid}/unpublish', [PromiseTakedownController::class, 'promise'])
                    ->whereUuid('uuid')->name('promise.unpublish');
                Route::post('/promises/{uuid}/deadline-revisions', 'stageDeadlineRevision')
                    ->whereUuid('uuid')->name('promise.deadline-revisions.store');
                Route::post('/promises/{uuid}/assessments', 'stageAssessment')
                    ->whereUuid('uuid')->name('promise.assessments.store');
                Route::post('/promise-updates/{uuid}/unpublish', [PromiseTakedownController::class, 'timelineUpdate'])
                    ->whereUuid('uuid')->name('update.unpublish');
            });
        });
    });

Route::prefix('promises')->name('promise-tracker.public.')
    ->controller(PromisePublicController::class)
    ->middleware(ThrottlePromisePublicReads::class.':60,1,promise_public_reads')
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/calendar', 'calendar')->name('calendar');
        Route::get('/options', 'options')->name('options');
        Route::get('/officials', 'officials')->name('officials.index');
        Route::get('/officials/{uuid}', 'official')->whereUuid('uuid')->name('officials.show');
        Route::get('/institutions', 'institutions')->name('institutions.index');
        Route::get('/institutions/{uuid}', 'institution')->whereUuid('uuid')->name('institutions.show');
        Route::get('/{uuid}', 'show')->whereUuid('uuid')->name('show');
        Route::get('/{uuid}/updates', 'updates')->whereUuid('uuid')->name('updates');
        Route::get('/{uuid}/history', 'history')->whereUuid('uuid')->name('history');
    });

/*
|--------------------------------------------------------------------------
| Stats & Email Verification
|--------------------------------------------------------------------------
*/
Route::get('/stats', [StatsController::class, 'index'])->middleware((['throttle:10,1']));

Route::middleware(['guest', 'throttle:6,1,verify_email'])
    ->get('/verify-email', [AuthController::class, 'verifyEmail'])
    ->name('verification.verify');

/*
|--------------------------------------------------------------------------
| Internal API Routes (Cloud Function webhooks)
|--------------------------------------------------------------------------
*/
Route::prefix('internal')->middleware(['internal-api'])->group(function (): void {
    Route::post('/suspicious-activity', [SuspiciousActivityController::class, 'store']);
});
