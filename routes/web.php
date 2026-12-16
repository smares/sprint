<?php

use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\AvatarController;
use App\Http\Controllers\ConfirmEmailController;
use App\Http\Controllers\GoogleAuthController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\InterfaceController;
use App\Http\Controllers\McpUploadController;
use App\Http\Controllers\ProgressiveWebAppController;
use App\Http\Controllers\ProjectExportController;
use App\Services\LocaleService;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Laravel\Passkeys\Http\Controllers\PasskeyLoginController;
use Laravel\Passkeys\Http\Controllers\PasskeyRegistrationController;
use NotificationChannels\WebPush\PushSubscription;

Route::post('/locale', function (Request $request): RedirectResponse {
    $locale = $request->validate(['locale' => ['required', Rule::in(LocaleService::codes())]])['locale'];

    $request->session()->put('locale', $locale);
    $request->user()?->update(['locale' => $locale]);

    return back();
})->name('locale.update');

Route::get('/health', HealthController::class)->middleware('throttle:60,1')->name('health');

// The upload link of the MCP tool add-attachment: called by an agent (curl) with the random key in the address as its only credential, so
// no session and no CSRF check; the controller looks up who the link was issued to and checks what they may change
Route::withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, AddQueuedCookiesToResponse::class, EncryptCookies::class])
    ->put('/mcp-uploads/{key}', McpUploadController::class)
    ->middleware('throttle:30,1')
    ->where('key', '[A-Za-z0-9]{40}')
    ->name('mcp.uploads.store');

Route::controller(ProgressiveWebAppController::class)->group(function () {
    // Fetched by the browser on its own (the manifest even without cookies): no session, which would otherwise be
    // started anew and stored for every such request
    Route::withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, AddQueuedCookiesToResponse::class, EncryptCookies::class])->group(function () {
        Route::get('/manifest.webmanifest', 'manifest')->name('pwa.manifest');
        Route::get('/sw.js', 'serviceWorker')->name('pwa.service-worker');
    });
    Route::get('/offline', 'offline')->name('offline');
});

Route::livewire('/login', 'pages::login')->name('login')->middleware('guest');

// Sign in with Google: only found while administrators have switched it on (the controller answers 404 otherwise)
Route::get('/auth/google/redirect', [GoogleAuthController::class, 'redirect'])->middleware(['guest', 'throttle:30,1'])->name('auth.google.redirect');
Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])->middleware('throttle:30,1')->name('auth.google.callback');
Route::livewire('/forgot-password', 'pages::forgot-password')->name('password.request')->middleware('guest');
Route::livewire('/reset-password/{token}', 'pages::reset-password')->name('password.reset')->middleware('guest');

// Counted per address: a sign-in takes two requests (options, then the passkey), and an office shares one address
Route::middleware(['guest', 'throttle:12,1'])->group(function () {
    Route::get('/passkeys/login/options', [PasskeyLoginController::class, 'index'])->name('passkey.login-options');
    Route::post('/passkeys/login', [PasskeyLoginController::class, 'store'])->name('passkey.login');
});

// Where the password.confirm middleware sends a browser whose confirmation ran out (requests that want JSON get 423):
// Fortify's own routes are off, and the password is confirmed on the security tab of the profile
Route::get('/user/confirm-password', fn () => to_route('profile', ['tab' => 'security']))->middleware('auth')->name('password.confirm');

Route::middleware(['auth', 'password.confirm', 'throttle:6,1'])->group(function () {
    Route::get('/user/passkeys/options', [PasskeyRegistrationController::class, 'index'])->name('passkey.registration-options');
    Route::post('/user/passkeys', [PasskeyRegistrationController::class, 'store'])->name('passkey.store');
});

Route::get('/email/confirm/{user}/{hash}', ConfirmEmailController::class)->middleware(['signed', 'throttle:6,1'])->name('email.confirm');

// A browser that still holds someone else's push subscription (their session ran out on a shared computer, app.js):
// the server forgets it, so their notifications stop showing on this device; this person can turn push on themselves.
Route::post('/push/forget-others', function (Request $request): Response {
    $endpoint = $request->validate(['endpoint' => ['required', 'string', 'max:'.PushSubscription::ENDPOINT_MAX_LENGTH]])['endpoint'];

    $subscription = PushSubscription::findByEndpoint($endpoint);

    if ($subscription instanceof PushSubscription && ! $request->user()->ownsPushSubscription($subscription)) {
        $subscription->delete();
    }

    return response()->noContent();
})->middleware(['auth', 'throttle:10,1'])->name('push.forget-others');

Route::post('/logout', function (Request $request) {
    // This browser's push subscription, if any (app.js): no notifications for the next person on a shared device
    if ($request->filled('push_endpoint')) {
        $request->user()->deletePushSubscription($request->string('push_endpoint')->toString());
    }

    Auth::logout();
    $request->session()->invalidate();
    $request->session()->regenerateToken();

    return to_route('login');
})->middleware('auth')->name('logout');

Route::livewire('/tasks/{task}/notifications/{user}', 'pages::tasks.notifications')
    ->name('tasks.notifications')
    ->middleware('signed');

Route::middleware('auth')->group(function () {
    Route::redirect('/', '/projects');

    Route::get('/auth/google/link', [GoogleAuthController::class, 'link'])->middleware('throttle:20,1')->name('auth.google.link');

    Route::patch('/interface', InterfaceController::class)->middleware('throttle:120,1')->name('interface.update');

    Route::livewire('/profile', 'pages::profile')->name('profile');
    Route::livewire('/inbox', 'pages::inbox')->name('inbox');
    Route::livewire('/search', 'pages::search')->name('search');
    Route::livewire('/projects', 'pages::projects.index')->name('projects.index');
    Route::livewire('/projects/{project}', 'pages::projects.show')->name('projects.show');
    Route::livewire('/projects/{project}/fields', 'pages::projects.fields')->name('projects.fields');
    Route::livewire('/projects/{project}/members', 'pages::projects.members')->name('projects.members');
    Route::livewire('/projects/{project}/automations', 'pages::projects.automations')->name('projects.automations');
    Route::livewire('/projects/{project}/board', 'pages::projects.board')->name('projects.board');
    Route::livewire('/projects/{project}/calendar', 'pages::projects.calendar')->name('projects.calendar');
    Route::livewire('/projects/{project}/timeline', 'pages::projects.timeline')->name('projects.timeline');
    Route::livewire('/projects/{project}/statistics', 'pages::projects.statistics')->name('projects.statistics');
    Route::middleware('can:administer')->prefix('admin')->group(function () {
        Route::livewire('/users', 'pages::admin.users')->name('admin.users');
        Route::livewire('/teams', 'pages::admin.teams')->name('admin.teams');
        Route::livewire('/sso', 'pages::admin.sso')->name('admin.sso');
    });

    Route::get('/projects/{project}/export', ProjectExportController::class)->name('projects.export');
    Route::get('/attachments/{attachment}', AttachmentController::class)->name('attachments.show');
    Route::get('/avatars/{user}', AvatarController::class)->name('avatars.show');

    Route::livewire('/tasks/mine', 'pages::tasks.mine')->name('tasks.mine');
    Route::livewire('/tasks/mine/board', 'pages::tasks.mine-board')->name('tasks.mine.board');
    Route::livewire('/workload', 'pages::workload')->name('workload');
    Route::livewire('/tasks/{task}', 'pages::tasks.show')->name('tasks.show');
});
