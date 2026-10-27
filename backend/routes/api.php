<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AttachmentController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CalendarController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ImpersonationController;
use App\Http\Controllers\Api\ImportController;
use App\Http\Controllers\Api\MergeController;
use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\Api\MetaController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\RecordController;
use App\Http\Controllers\Api\StatusController;
use App\Http\Controllers\Api\StockController;
use App\Http\Controllers\Api\VisitController;
use App\Http\Middleware\EnsureActiveAccount;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureNotInMaintenance;
use App\Http\Middleware\UseTenant;
use App\Services\MergeService;
use App\Support\Registry;
use Illuminate\Support\Facades\Route;

// Login is rate-limited: 6 attempts per minute per IP.
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:6,1');
// Public sign-up is closed: no route, so POST /api/register is a 404. The
// controller and AuthService::register are left in place; to reopen, restore
// the route below and the 'sign-up' route in the app's app.routes.ts.
// Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:3,1');
// Whether the site is in maintenance: asked before the app shows anything, and by the login page.
Route::get('/status', [StatusController::class, '__invoke'])->middleware('throttle:60,1');
// The landing page's contact form: no account; 5 a minute from one address, with an "are you human?" question.
Route::get('/contact/check', [MessageController::class, 'check'])->middleware('throttle:30,1');
Route::post('/contact', [MessageController::class, 'contact'])->middleware('throttle:5,1');

// Everything else needs a login, and reads and writes only that user's clinic.
Route::middleware(['auth:sanctum', EnsureActiveAccount::class, EnsureNotInMaintenance::class, UseTenant::class])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->withoutMiddleware(EnsureActiveAccount::class);
    Route::get('/user', [AuthController::class, 'user']);

    // Admin "log in as account": spend a one-time token to open an account (admin only), and return to one's own.
    // The token is minted by POST /admin/accounts/{id}/impersonate; see App\Services\ImpersonationService.
    Route::post('/impersonate/start', [ImpersonationController::class, 'start'])->middleware('throttle:10,1');
    Route::post('/impersonate/stop', [ImpersonationController::class, 'stop']);
    // The user's own settings; guessing the current password is rate-limited like signing in.
    Route::put('/user/details', [ProfileController::class, 'details'])->middleware('throttle:6,1');
    Route::put('/user/password', [ProfileController::class, 'password'])->middleware('throttle:6,1');
    Route::put('/user/locale', [ProfileController::class, 'locale']);

    // Messages to whoever runs VetPal (suggestions, problems…), and the answers.
    Route::get('/support', [MessageController::class, 'index']);
    Route::post('/support', [MessageController::class, 'store'])->middleware('throttle:10,1');

    // Administration: the accounts and their plans, and the messages. Administrators only.
    Route::prefix('admin')->middleware(EnsureAdmin::class)->controller(AdminController::class)->group(function () {
        Route::get('/accounts', 'accounts');
        Route::patch('/accounts/{id}', 'updateAccount')->whereNumber('id');
        Route::post('/accounts/{id}/impersonate', 'impersonate')->whereNumber('id');
        Route::get('/messages', 'messages');
        Route::patch('/messages/{id}', 'updateMessage')->whereNumber('id');
        Route::patch('/maintenance', 'maintenance');
    });

    Route::get('/meta', MetaController::class);
    Route::get('/dashboard', DashboardController::class);
    Route::get('/calendar', CalendarController::class);
    Route::patch('/calendar/appointments/{id}', [CalendarController::class, 'move']);

    // Import from other software: read a CSV / Excel file, then import it with a column matching.
    Route::post('/import/analyze', [ImportController::class, 'analyze']);
    Route::post('/import/analyze-zip', [ImportController::class, 'analyzeZip']);
    Route::post('/import/run', [ImportController::class, 'run']);
    Route::get('/import/template/{table}', [ImportController::class, 'template']);
    Route::get('/export', [ImportController::class, 'export']);

    // A patient's files (lab results, imaging, letters) and photo.
    Route::controller(AttachmentController::class)->group(function () {
        Route::get('/patients/{id}/attachments', 'index');
        Route::post('/patients/{id}/attachments', 'store');
        Route::get('/attachments/{id}/file', 'show')->whereNumber('id');
        Route::delete('/attachments/{id}', 'destroy')->whereNumber('id');
        Route::delete('/patients/{id}/studies/{uid}', 'destroyStudy')->where('uid', '[0-9A-Za-z.\-]{1,64}');
        Route::get('/patients/{id}/photo', 'photo');
        Route::post('/patients/{id}/photo', 'setPhoto');
        Route::delete('/patients/{id}/photo', 'removePhoto');
    });

    // Merging duplicate species or breeds into one.
    Route::prefix('merge/{table}/{id}')->whereIn('table', MergeService::TABLES)->controller(MergeController::class)->group(function () {
        Route::get('/', 'preview');
        Route::post('/', 'merge');
    });

    Route::get('/stock/register', [StockController::class, 'register']);

    // A visit saved together with the materials used in it.
    Route::post('/visits', [VisitController::class, 'store']);
    Route::put('/visits/{id}', [VisitController::class, 'update']);

    // Generic CRUD; {table} only matches tables defined in the Registry.
    Route::prefix('records/{table}')->whereIn('table', array_keys(Registry::TABLES))
        ->controller(RecordController::class)->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store');
            Route::get('/options', 'options');
            Route::get('/next-id', 'nextId');
            Route::get('/{id}', 'show');
            Route::put('/{id}', 'update');
            Route::get('/{id}/delete-preview', 'deletePreview');
            Route::delete('/{id}', 'destroy');
        });
});
