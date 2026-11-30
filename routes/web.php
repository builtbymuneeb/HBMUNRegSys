<?php

use App\Http\Controllers\AmbassadorListController;
use App\Http\Controllers\AmbassadorProofController;
use App\Http\Controllers\CertificateController;
use App\Http\Controllers\CommitteeExportController;
use App\Http\Controllers\DelegateExportController;
use App\Http\Controllers\PaymentScreenshotController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\RolePreviewController;
use App\Http\Controllers\StudyGuideDownloadController;
use App\Http\Controllers\WhatsAppController;
use App\Http\Middleware\RecordPageView;
use App\Models\Committee;
use App\Models\Registration;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => view('welcome', [
    'committees' => Committee::ordered()->get(),
]))->middleware(RecordPageView::class)->name('home');

Route::view('links', 'links')->middleware(RecordPageView::class)->name('links');

// Open to everyone, including people already logged in (a campus ambassador registering as a delegate).
Route::livewire('register', 'pages::registration.create')->middleware(RecordPageView::class)->name('register');

Route::middleware('guest')->group(function () {
    Route::livewire('staff/join', 'pages::staff.join')->name('staff.join');
});

Route::livewire('status', 'pages::registration.status')->middleware(RecordPageView::class)->name('registration.status');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::view('dashboard', 'dashboard')->name('dashboard');

    Route::livewire('account/on-hold', 'pages::account.restricted')->name('account.restricted');

    Route::get('study-guides/{guide}', StudyGuideDownloadController::class)->name('study-guides.download');

    Route::post('push-subscriptions', [PushSubscriptionController::class, 'store'])->name('push-subscriptions.store');
    Route::delete('push-subscriptions', [PushSubscriptionController::class, 'destroy'])->name('push-subscriptions.destroy');

    Route::post('view-as', [RolePreviewController::class, 'store'])->name('role-preview.store');
    Route::delete('view-as', [RolePreviewController::class, 'destroy'])->name('role-preview.destroy');

    Route::get('ambassador-proof/{file}', AmbassadorProofController::class)->name('ambassador-proof');

    // Their own certificate once released; staff on the certificates page can open anyone's.
    Route::get('certificates/{certificate}/{format?}', [CertificateController::class, 'download'])->whereIn('format', ['pdf', 'png', 'preview'])->name('certificates.download');
});

Route::middleware(['auth', 'verified', 'can:use-ambassador-portal'])->prefix('ambassador')->name('ambassador.')->group(function () {
    Route::livewire('tasks', 'pages::ambassador.tasks')->name('tasks');
    Route::livewire('tasks/{task}', 'pages::ambassador.task')->name('tasks.show');
    Route::livewire('leaderboard', 'pages::ambassador.leaderboard')->name('leaderboard');
});

Route::middleware(['auth', 'verified'])->prefix('staff')->name('staff.')->group(function () {
    Route::livewire('registrations', 'pages::staff.registrations.index')
        ->can('viewAny', Registration::class)
        ->name('registrations.index');

    Route::livewire('registrations/{registration}', 'pages::staff.registrations.show')
        ->can('view', 'registration')
        ->name('registrations.show');

    Route::get('registrations/{registration}/payment-screenshots/{paymentScreenshot}', PaymentScreenshotController::class)
        ->scopeBindings()
        ->name('registrations.payment-screenshot');

    Route::get('whatsapp/contact/{registration}', [WhatsAppController::class, 'contact'])->name('whatsapp.contact');
    Route::get('whatsapp/account/{delegate}', [WhatsAppController::class, 'account'])->name('whatsapp.account');
    Route::get('whatsapp/allocation/{delegate}', [WhatsAppController::class, 'allocation'])->name('whatsapp.allocation');
    Route::get('whatsapp/ambassador/{ambassador}/welcome', [WhatsAppController::class, 'ambassadorWelcome'])->name('whatsapp.ambassador.welcome');
    Route::get('whatsapp/ambassador/{ambassador}/message', [WhatsAppController::class, 'ambassadorMessage'])->name('whatsapp.ambassador.message');
    Route::get('whatsapp/ambassador/{ambassador}/portal', [WhatsAppController::class, 'ambassadorPortal'])->name('whatsapp.ambassador.portal');

    Route::get('delegates/export', DelegateExportController::class)
        ->middleware("can:view-page,'registrations'")
        ->name('delegates.export');

    // Each page checks its own access, so an admin can open single pages to a team member.
    Route::livewire('allocations', 'pages::staff.allocations')->middleware("can:view-page,'allocations'")->name('allocations');
    Route::livewire('committees', 'pages::staff.committees.index')->middleware("can:view-page,'committees'")->name('committees');
    Route::get('committees/export', CommitteeExportController::class)->middleware("can:view-page,'committees'")->name('committees.export');
    Route::livewire('committees/{committee}', 'pages::staff.committees.show')->middleware("can:view-page,'committees'")->name('committees.show');
    Route::livewire('guides', 'pages::staff.guides')->middleware("can:view-page,'guides'")->name('guides');
    Route::livewire('announcements', 'pages::staff.announcements')->middleware("can:view-page,'announcements'")->name('announcements');
    Route::livewire('schedule', 'pages::staff.schedule')->middleware("can:view-page,'schedule'")->name('schedule');
    Route::livewire('emails', 'pages::staff.emails')->middleware("can:view-page,'emails'")->name('emails');
    Route::livewire('certificates', 'pages::staff.certificates')->middleware("can:view-page,'certificates'")->name('certificates');
    Route::get('certificates/designs/{template}/preview', [CertificateController::class, 'preview'])->middleware("can:view-page,'certificates'")->name('certificates.preview');

    Route::middleware("can:view-page,'ambassadors'")->group(function () {
        Route::livewire('ambassadors', 'pages::staff.ambassadors.index')->name('ambassadors');
        Route::get('ambassadors/list', AmbassadorListController::class)->name('ambassadors.list');
        Route::livewire('ambassadors/tasks', 'pages::staff.ambassadors.tasks')->name('ambassadors.tasks');
        Route::livewire('ambassadors/tasks/{task}', 'pages::staff.ambassadors.task')->name('ambassadors.tasks.show');
        Route::livewire('ambassadors/leaderboard', 'pages::staff.ambassadors.leaderboard')->name('ambassadors.leaderboard');
        Route::livewire('ambassadors/{ambassador}', 'pages::staff.ambassadors.show')->name('ambassadors.show');
    });

    Route::middleware('can:use-inbox')->group(function () {
        Route::livewire('inbox', 'pages::staff.inbox.index')->name('inbox');
        Route::livewire('inbox/{message}', 'pages::staff.inbox.show')->name('inbox.show');
    });

    Route::livewire('team', 'pages::staff.team')
        ->can('manage-staff')
        ->name('team');

    Route::livewire('analytics', 'pages::staff.analytics')
        ->can('manage-staff')
        ->name('analytics');
});

require __DIR__.'/settings.php';
