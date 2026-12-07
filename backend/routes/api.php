<?php

use App\Http\Controllers\Api\AccountingController;
use App\Http\Controllers\Api\ActivityController;
use App\Http\Controllers\Api\AdminAccountController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdminMessageController;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AppointmentRequestController;
use App\Http\Controllers\Api\AttachmentController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CalendarController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\ClinicUserController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\ForumController;
use App\Http\Controllers\Api\ImpersonationController;
use App\Http\Controllers\Api\ImportController;
use App\Http\Controllers\Api\MergeController;
use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\Api\MetaController;
use App\Http\Controllers\Api\NavCountController;
use App\Http\Controllers\Api\NotifyController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\OwnerEmailController;
use App\Http\Controllers\Api\OwnerMessageController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\PortalAuthController;
use App\Http\Controllers\Api\PortalController;
use App\Http\Controllers\Api\PortalPushController;
use App\Http\Controllers\Api\PortalShopController;
use App\Http\Controllers\Api\PrescriptionController;
use App\Http\Controllers\Api\ProductOrderController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\QuickStartController;
use App\Http\Controllers\Api\RecordController;
use App\Http\Controllers\Api\ScanRelayController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\StatusController;
use App\Http\Controllers\Api\StockController;
use App\Http\Controllers\Api\VetInviteController;
use App\Http\Controllers\Api\VisitController;
use App\Http\Middleware\EnsureActiveAccount;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureClinicOpen;
use App\Http\Middleware\EnsureClinicOwner;
use App\Http\Middleware\EnsureNotInMaintenance;
use App\Http\Middleware\EnsurePortalSession;
use App\Http\Middleware\EnsureSingleSession;
use App\Http\Middleware\UseTenant;
use App\Services\ForumService;
use App\Services\MergeService;
use App\Services\QuickStartService;
use App\Support\Registry;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login']);
// Public sign-up, while an administrator has it open (PATCH /admin/registration);
// closed, the controller answers 404. Throttled: each one makes an account.
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
// Whether the site is in maintenance: asked before the app shows anything, and by the login page.
Route::get('/status', [StatusController::class, '__invoke']);
// The landing page's contact form: no account, with an "are you human?" question.
Route::get('/contact/check', [MessageController::class, 'check']);
Route::post('/contact', [MessageController::class, 'contact']);
// An animal's owner confirming their email address, out of the message we sent
// them: no account, and no clinic — the token is the whole of it (codes repeat
// between clinics). Reading what the link is for and spending it are apart, so
// that a mail scanner following the link can't answer for the owner; both are
// throttled, there being no session to hold a guess down.
Route::middleware('throttle:30,1')->group(function () {
    Route::get('/owner-email/{token}', [OwnerEmailController::class, 'show'])->where('token', '[0-9a-f]{64}');
    Route::post('/owner-email/{token}/confirm', [OwnerEmailController::class, 'confirm'])->where('token', '[0-9a-f]{64}');
});

// A clinic account's forgotten password, from the login page: no session —
// that is what the person lacks — so the token is the whole of the last two,
// pinned to the shape it is minted in. Reading a link and spending it are
// apart, so that a mail scanner following it can't spend it. Throttled like
// the portal's link: there is an account at the end of it.
Route::middleware('throttle:10,1')->group(function () {
    Route::post('/password-link', [PasswordResetController::class, 'link']);
    Route::get('/password-reset/{token}', [PasswordResetController::class, 'look'])->where('token', '[0-9a-f]{64}');
    Route::post('/password-reset/{token}', [PasswordResetController::class, 'reset'])->where('token', '[0-9a-f]{64}');
});

// Someone a clinic has asked to join it, opening the link out of their mail:
// no account — that is what the link is for — and no clinic but the one the
// token names. Reading what the link is for and answering it are apart, so
// that a mail scanner following the link can't make an account for them.
// Throttled harder than the owner's pair: there is an account at the end of
// this one, and no session to hold a guess down.
Route::middleware('throttle:10,1')->group(function () {
    Route::get('/invitation/{token}', [ClinicUserController::class, 'show'])->where('token', '[0-9a-f]{64}');
    Route::post('/invitation/{token}/accept', [ClinicUserController::class, 'accept'])->where('token', '[0-9a-f]{64}');
});

// A phone lent to a desktop as its scanner [455]: no session — the phone is
// signed in to nothing, which is the point (one login per account) — so the
// token is the whole of it, pinned to the shape it is minted in. Reading the
// page and claiming the pairing are throttled as a link's are; a scan is a
// hand's speed, and sixty a minute is far past it.
Route::prefix('phone-scan/{token}')->where(['token' => '[0-9a-f]{64}'])->controller(ScanRelayController::class)->group(function () {
    Route::get('/', 'look')->middleware('throttle:30,1');
    Route::post('/claim', 'claim')->middleware('throttle:10,1');
    Route::post('/', 'push')->middleware('throttle:60,1');
});

// The owners' portal: an animal's owner reading their own pets' records, at
// every clinic that lists their email address. A world of its own — the
// 'portal' guard, not Sanctum's 'web' (config/auth.php), so a portal session
// reaches none of the clinic API below and a clinic session none of this; and
// no UseTenant, because an owner works in no clinic. What they may see is
// worked out from their address on every request (App\Support\PortalOwner).
Route::prefix('portal')->group(function () {
    // The public four. Throttled harder than a clinic's routes: there is an
    // account at the end of them and no session to hold a guess down. The token
    // is pinned to the shape it is minted in, so anything else is a 404 from the
    // route and never reaches a query.
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('/password-link', [PortalAuthController::class, 'link']);
        Route::get('/password/{token}', [PortalAuthController::class, 'look'])->where('token', '[0-9a-f]{64}');
        Route::post('/password/{token}', [PortalAuthController::class, 'setPassword'])->where('token', '[0-9a-f]{64}');
        Route::post('/login', [PortalAuthController::class, 'login']);
    });

    // Signed in as an owner. EnsurePortalSession turns away a session older than
    // the account's password, which is how a password set or reset signs the
    // other devices out; maintenance closes the portal as it closes the clinics.
    Route::middleware(['auth:portal', EnsurePortalSession::class, EnsureNotInMaintenance::class])->group(function () {
        Route::post('/logout', [PortalAuthController::class, 'logout'])->withoutMiddleware(EnsureNotInMaintenance::class);
        Route::get('/me', [PortalAuthController::class, 'me'])->withoutMiddleware(EnsureNotInMaintenance::class);
        Route::put('/me', [PortalAuthController::class, 'details']);
        Route::put('/me/locale', [PortalAuthController::class, 'locale']);
        Route::put('/me/password', [PortalAuthController::class, 'password']);
        Route::delete('/me', [PortalAuthController::class, 'close']);

        Route::get('/pets', [PortalController::class, 'pets']);
        Route::get('/pets/{clinic}/{id}', [PortalController::class, 'pet'])->whereNumber('clinic');
        Route::get('/pets/{clinic}/{id}/photo', [PortalController::class, 'photo'])->whereNumber('clinic');
        // The animal's history as a sheet, which is the clinic's own document
        // read the portal's way: /portal/pets/{clinic}/{id}/history in the app.
        Route::get('/pets/{clinic}/{id}/history', [PortalController::class, 'history'])->whereNumber('clinic');
        Route::get('/files/{id}', [PortalController::class, 'file'])->whereNumber('id');
        // What their clinics sell in the portal, and their own orders.
        Route::get('/shop', [PortalShopController::class, 'shop']);

        // The portal's only writes, and throttled on their own account: an ask
        // creates a row in a clinic's database, which nothing else out here
        // does. It is still not a record of anything the clinic did — see
        // App\Services\AppointmentRequestService. The devices beside them are
        // the owner's own and in no clinic at all
        // (App\Services\PortalPushService), and are listed and unlisted as
        // often as a browser is opened, which is why they share the throttle
        // rather than needing one of their own.
        Route::middleware('throttle:20,1')->group(function () {
            Route::post('/pets/{clinic}/{id}/request', [PortalController::class, 'requestAppointment'])->whereNumber('clinic');
            Route::delete('/requests/{clinic}/{id}', [PortalController::class, 'withdrawRequest'])->whereNumber('clinic');
            // An order to collect and pay for at the clinic: the second row the
            // portal creates, an ask like the first (App\Services\ProductOrderService).
            Route::post('/orders/{clinic}', [PortalShopController::class, 'order'])->whereNumber('clinic');
            Route::delete('/orders/{clinic}/{id}', [PortalShopController::class, 'withdraw'])->whereNumber('clinic');
            Route::get('/push', [PortalPushController::class, 'index']);
            Route::post('/push', [PortalPushController::class, 'store']);
            Route::post('/push/off', [PortalPushController::class, 'off']);
        });
    });
});

// Everything else needs a login, and reads and writes only that user's clinic.
// A clinic whose cancelled subscription has run out keeps its records and works
// in none of this: EnsureClinicOpen answers 403 to everything but the few routes
// that let it sign in, see what it pays and come back on a plan.
// EnsureSingleSession is the site's «one login per account» [285], where that is
// switched on: the session that signed in last is the one that works, and this
// is where an older one is told so. Signing **out** is left to it, as being
// deactivated is: a session on its way out needs no second reason to go.
Route::middleware(['auth:sanctum', EnsureActiveAccount::class, EnsureSingleSession::class, EnsureNotInMaintenance::class, EnsureClinicOpen::class, UseTenant::class])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])
        ->withoutMiddleware([EnsureActiveAccount::class, EnsureSingleSession::class]);
    Route::get('/user', [AuthController::class, 'user']);

    // Admin "log in as account": spend a one-time token to open an account (admin only), and return to one's own.
    // The token is minted by POST /admin/accounts/{id}/impersonate; see App\Services\ImpersonationService.
    Route::post('/impersonate/start', [ImpersonationController::class, 'start']);
    Route::post('/impersonate/stop', [ImpersonationController::class, 'stop']);
    // The user's own settings — their own name, password and language, whoever they are.
    Route::put('/user/details', [ProfileController::class, 'details']);
    Route::put('/user/password', [ProfileController::class, 'password']);
    Route::put('/user/locale', [ProfileController::class, 'locale']);
    // How full the clinic's space is and how many SMS it has left: read by anyone
    // working in it, because an upload and a message both depend on the answer.
    Route::get('/user/storage', [ProfileController::class, 'storage']);
    Route::get('/user/sms', [ProfileController::class, 'sms']);

    // What belongs to the account holder rather than to whoever is working today:
    // the money, and who may sign in at all (App\Http\Middleware\EnsureClinicOwner).
    Route::middleware(EnsureClinicOwner::class)->group(function () {
        // The practice's letterhead — its address, phone and ΑΦΜ — which heads
        // every prescription the clinic prints. The clinic's own details, so
        // they are the owner's to set and everyone in it prints the same ones.
        Route::put('/user/practice', [ProfileController::class, 'practice']);
        // The quick start on a new clinic's dashboard: which first steps are done,
        // the optional starter lists in the page's language, and putting it away.
        // The account holder's, as setting the practice up is.
        Route::get('/quick-start', [QuickStartController::class, 'state']);
        Route::post('/quick-start/hide', [QuickStartController::class, 'hide']);
        Route::post('/quick-start/show', [QuickStartController::class, 'show']);
        Route::post('/quick-start/{kit}', [QuickStartController::class, 'add'])
            ->whereIn('kit', QuickStartService::KITS)->middleware('throttle:10,1');
        // The clinic's own file space: at least what its plan comes with, in blocks it adds itself (not charged yet).
        // A package of SMS: picking one makes an order and hands back the token of
        // the page it is paid at, and only the payment adds the messages. Not
        // public, unlike an invitation's link — the payer has an account, so the
        // token narrows the search and never stands in for one. It is pinned to
        // the shape it is minted in, so a malformed one is a 404 from the route
        // and never reaches a query.
        Route::post('/user/sms', [OrderController::class, 'sms']);
        Route::post('/user/storage', [OrderController::class, 'space']);
        // The plan itself, bought the same way: the payment is what changes it,
        // and the change starts a charging period of its own. Which plans are
        // offered, and what moving to one would cost this clinic — the space its
        // files would need on a smaller plan included — is the read beside it.
        Route::get('/user/plans', [ProfileController::class, 'plans']);
        Route::post('/user/plan', [OrderController::class, 'plan']);
        // The month's trial, free and taken once: not a purchase either, so it
        // is entered here and not through an order and a payment page.
        Route::post('/user/trial', [ProfileController::class, 'trial']);
        // Leaving: the subscription ends with the period the clinic has paid for,
        // and until that day it can be taken back. Nothing is paid or refunded
        // either way (App\Services\SubscriptionService).
        Route::post('/user/cancel', [ProfileController::class, 'cancel']);
        Route::delete('/user/cancel', [ProfileController::class, 'keep']);
        Route::get('/user/orders/{token}', [OrderController::class, 'show'])->where('token', '[0-9a-f]{64}');
        Route::post('/user/orders/{token}/pay', [OrderController::class, 'pay'])->where('token', '[0-9a-f]{64}');
        Route::delete('/user/orders/{token}', [OrderController::class, 'cancel'])->where('token', '[0-9a-f]{64}');

        // What its months come to: the plan whole, the space by whole months of
        // it and the SMS it ordered, plus `next` — what the month after the one
        // running will come to. Nothing is charged automatically.
        Route::get('/user/bills', [ProfileController::class, 'bills']);

        // The people who work in the clinic, and the addresses asked to join it.
        Route::get('/user/people', [ClinicUserController::class, 'index']);
        Route::post('/user/people', [ClinicUserController::class, 'invite']);
        Route::delete('/user/people/{id}', [ClinicUserController::class, 'remove'])->whereNumber('id');
        Route::delete('/user/invitations/{id}', [ClinicUserController::class, 'cancel'])->whereNumber('id');
        Route::post('/user/invitations/{id}/resend', [ClinicUserController::class, 'resend'])->whereNumber('id');

        // A vet's card [441][442]: whether they sign in, inviting the address on it
        // (and taking that back), or linking the login already using it. The
        // holder's alone, the reading included: a colleague is not drawn the card.
        Route::get('/veterinarians/{id}/account', [ClinicUserController::class, 'vetAccount']);
        Route::middleware('throttle:20,1')->group(function () {
            Route::post('/veterinarians/{id}/account/invite', [ClinicUserController::class, 'inviteVet']);
            Route::post('/veterinarians/{id}/account/cancel', [ClinicUserController::class, 'cancelVet']);
            Route::post('/veterinarians/{id}/account/link', [ClinicUserController::class, 'linkVet']);
        });
    });

    // Whether a vet has an active login in the clinic, or an invitation waiting
    // [443][446]: one word for everybody in it, so a colleague knows whom to ask
    // the holder about.
    Route::get('/veterinarians/{id}/standing', [ClinicUserController::class, 'vetStanding']);

    // Telling an owner about an appointment or a reminder's occurrence, from the
    // calendar and the dashboard: an SMS off the clinic's own, or an email.
    Route::post('/notify/sms', [NotifyController::class, 'sms']);
    Route::post('/notify/email', [NotifyController::class, 'email']);
    // A whole day of them at once, from the dashboard's two buttons: everyone not
    // yet told about that day's appointments and the reminders due within five days.
    Route::post('/notify/all/{channel}', [NotifyController::class, 'all'])->whereIn('channel', ['sms', 'email']);
    // What the question before cancelling or deleting a record may offer: the
    // channels the owner may be told through that it is off (both false for a
    // record nothing is sent about, or an owner never told about it).
    Route::get('/notify/offer/{table}/{id}', [NotifyController::class, 'offer'])->whereIn('table', array_keys(Registry::TABLES));
    // What a saved record's own card draws its two buttons from (null for a record
    // nothing is ever sent about): the same answers the calendar and the dashboard
    // get for their rows, for the one record the card is showing.
    Route::get('/notify/state/{table}/{id}', [NotifyController::class, 'state'])->whereIn('table', array_keys(Registry::TABLES));

    // Sending an appointment to its vet as a calendar invitation (the calendar's
    // card and the appointment's own), and what the card draws the button from.
    Route::get('/appointments/{id}/vet-invite', [VetInviteController::class, 'state']);
    Route::post('/appointments/{id}/vet-invite', [VetInviteController::class, 'send'])->middleware('throttle:30,1');
    Route::post('/appointments/{id}/vet-invite/withdraw', [VetInviteController::class, 'withdraw'])->middleware('throttle:30,1');

    // Sending an owner the link that confirms their email address again (their card's own button).
    Route::post('/owners/{id}/email-confirmation', [OwnerEmailController::class, 'send']);
    // The clinic's own words to one owner, from the owner's card: not a /notify route,
    // since it tells them about no record and marks nothing as told. Email only.
    Route::post('/owners/{id}/message', [OwnerMessageController::class, 'send']);

    // Messages to whoever runs VetPal (suggestions, problems…), and the answers.
    Route::get('/support', [MessageController::class, 'index']);
    Route::post('/support', [MessageController::class, 'store']);

    // And what the clinic's **own** people say to each other [327]: one room per
    // practice, read by the dock on a timer and by nothing else
    // (App\Services\ChatService). Not behind EnsureClinicOwner — a colleague
    // invited into the clinic is half the point of there being a conversation
    // at all. The two writes are throttled by the minute: a message is typed by
    // hand, so sixty a minute is far past the fastest hand and far short of a
    // way to fill a table.
    // The desktop's end of a phone lent as its scanner [455]
    // (App\Services\ScanRelayService): the pairing is this session's own, so
    // nothing here names a clinic. The poll runs every few seconds while a
    // pairing is open, which is why it is not throttled as the writes are.
    Route::post('/scan-pairings', [ScanRelayController::class, 'open'])->middleware('throttle:20,1');
    Route::get('/scan-pairings/{id}', [ScanRelayController::class, 'poll'])->whereNumber('id');
    Route::delete('/scan-pairings/{id}', [ScanRelayController::class, 'close'])->whereNumber('id');

    Route::get('/chat', [ChatController::class, 'index']);
    Route::post('/chat', [ChatController::class, 'store'])->middleware('throttle:60,1');
    Route::post('/chat/seen', [ChatController::class, 'seen'])->middleware('throttle:60,1');
    // A like, and taking it back [332]: two addresses and not one toggle, so a
    // double press is the same press twice and never a like undone. Throttled
    // as the other writes are, and the id pinned to a number in the route, so
    // anything else is a 404 before a controller.
    Route::post('/chat/{id}/like', [ChatController::class, 'like'])
        ->whereNumber('id')->middleware('throttle:60,1');
    Route::post('/chat/{id}/like/off', [ChatController::class, 'unlike'])
        ->whereNumber('id')->middleware('throttle:60,1');

    // What the clinic's people did, and who did it [342]: read a day at a time
    // and polled while the panel is open (App\Services\ActivityService). Every
    // one of the practice reads it, so not behind EnsureClinicOwner; the one
    // write is this reader's own seen mark.
    Route::get('/activity', [ActivityController::class, 'index']);
    // The badge's live figure [343]: asked by every open tab every few
    // seconds, so it is one indexed COUNT and nothing more.
    Route::get('/activity/unseen', [ActivityController::class, 'unseen']);
    Route::post('/activity/seen', [ActivityController::class, 'seen'])->middleware('throttle:60,1');

    // The forum every account of the site shares [334]: boards, posts, one
    // level of replies, and a vote on each idea (App\Services\ForumService).
    // Signed in is the whole of the door — whoever is using the site is who is
    // writing — and it is the one thing in this group that is not the clinic's:
    // its tables have no tenant column and nothing in it reads a record.
    // A board is one of the service's own five and an id is a number, so
    // anything else is a 404 before a controller. The writes are throttled by
    // what a hand can do: a post is composed, a reply is typed, a vote is a
    // press.
    Route::prefix('forum')->controller(ForumController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('/boards/{board}', 'board')->whereIn('board', array_keys(ForumService::BOARDS));
        Route::post('/boards/{board}', 'store')->whereIn('board', array_keys(ForumService::BOARDS))
            ->middleware('throttle:10,1');
        Route::get('/posts/{id}', 'show')->whereNumber('id');
        Route::post('/posts/{id}/replies', 'reply')->whereNumber('id')->middleware('throttle:20,1');
        Route::delete('/posts/{id}', 'destroy')->whereNumber('id')->middleware('throttle:20,1');
        Route::delete('/replies/{id}', 'destroyReply')->whereNumber('id')->middleware('throttle:20,1');
        Route::post('/posts/{id}/vote', 'vote')->whereNumber('id')->middleware('throttle:60,1');
        Route::post('/posts/{id}/vote/off', 'unvote')->whereNumber('id')->middleware('throttle:60,1');
    });

    // Administration: the accounts and their plans, the messages, and the site
    // itself. Administrators only (App\Http\Middleware\EnsureAdmin), and split
    // by what it is about rather than held in one controller — the panel is a
    // section of the app now, not a page of it.
    Route::prefix('admin')->middleware(EnsureAdmin::class)->group(function () {
        // What the panel reads once, for every page of it, and the site's own two switches.
        Route::get('/bootstrap', [AdminController::class, 'bootstrap']);
        Route::patch('/maintenance', [AdminController::class, 'maintenance']);
        Route::patch('/single-session', [AdminController::class, 'singleSession']);
        Route::patch('/registration', [AdminController::class, 'registration']);
        Route::patch('/delivery', [AdminController::class, 'delivery']);
        // Our own balance with the SMS provider, asked of it live (polled by the panel's shell).
        Route::get('/sms-credits', [AdminController::class, 'smsCredits']);

        Route::controller(AdminAccountController::class)->group(function () {
            Route::get('/accounts', 'index');
            Route::get('/accounts/{id}', 'show')->whereNumber('id');
            Route::patch('/accounts/{id}', 'update')->whereNumber('id');
            Route::get('/accounts/{id}/log', 'log')->whereNumber('id');
            Route::get('/accounts/{id}/bills', 'bills')->whereNumber('id');
            Route::post('/accounts/{id}/impersonate', 'impersonate')->whereNumber('id');
        });

        // Every login, one row each (holders, colleagues, administrators), to find one and open the app as them.
        Route::get('/users', [AdminUserController::class, 'index']);

        Route::get('/messages', [AdminMessageController::class, 'index']);
        Route::patch('/messages/{id}', [AdminMessageController::class, 'update'])->whereNumber('id');
    });

    Route::get('/meta', MetaController::class);
    // One box for the whole clinic: the records matching what was typed, a few
    // of each table (App\Services\SearchService).
    Route::get('/search', SearchController::class);
    Route::get('/dashboard', DashboardController::class);
    // Everything the navbar draws, in one answer: the two badges — the asks
    // waiting and the animals in the ward — the clinic owner's two meters (how
    // full its file space is, how many SMS it has left) and this reader's
    // unread messages. Asked by every open page on a slow timer, so each figure
    // on it is one indexed read and never any of the lists behind them
    // (App\Http\Controllers\Api\NavCountController).
    Route::get('/nav-counts', NavCountController::class);
    Route::get('/calendar', CalendarController::class);
    // The calendar's other tab: the same week read as the ward (who was in).
    Route::get('/calendar/ward', [CalendarController::class, 'ward']);
    Route::patch('/calendar/appointments/{id}', [CalendarController::class, 'move']);
    // And the ward's own drag [248]: a stay pulled by the day it came in or the
    // day it went home to another of the week's days.
    Route::patch('/calendar/stays/{id}', [CalendarController::class, 'moveStay']);

    // What the owners' portal has asked for, and the clinic's two answers.
    // Reading and editing a request as a record is the generic API's work; only
    // the answers are here, each exactly-once (App\Services\AppointmentRequestService).
    Route::get('/appointment-requests/pending', [AppointmentRequestController::class, 'pending']);
    Route::post('/appointment-requests/{id}/booked', [AppointmentRequestController::class, 'booked']);
    Route::post('/appointment-requests/{id}/declined', [AppointmentRequestController::class, 'declined']);

    // And what owners have ordered from the portal: the card's read and its
    // three answers, each exactly-once (App\Services\ProductOrderService).
    Route::get('/product-orders/{id}', [ProductOrderController::class, 'show']);
    Route::post('/product-orders/{id}/ready', [ProductOrderController::class, 'ready']);
    Route::post('/product-orders/{id}/collected', [ProductOrderController::class, 'collected']);
    Route::post('/product-orders/{id}/declined', [ProductOrderController::class, 'declined']);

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
        // Sharing a patient's files with the animal's owner, or stopping: the tick
        // on the card, and the only thing that puts a file in the owners' portal.
        Route::post('/patients/{id}/attachments/share', 'share');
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
    // A scanned pack: its material, lot and expiry, read and matched (App\Support\Gs1).
    Route::get('/stock/scan', [StockController::class, 'scan']);

    // The clinic's own books: open to everyone in it, unlike VetPal's own bill.
    Route::get('/accounting/report', [AccountingController::class, 'report']);
    Route::get('/accounting/debtors', [AccountingController::class, 'debtors']);

    // A visit saved together with the materials used in it.
    Route::post('/visits', [VisitController::class, 'store']);
    Route::put('/visits/{id}', [VisitController::class, 'update']);

    // A prescription saved together with the medicines on it, and what the
    // printed sheet says. Nothing of this goes near the state's own platform:
    // it is for food-producing animals alone and admits no software, so for one
    // of those the prescription is issued on gov.gr and only its code is kept here.
    Route::post('/prescriptions', [PrescriptionController::class, 'store']);
    Route::put('/prescriptions/{id}', [PrescriptionController::class, 'update']);
    Route::get('/prescriptions/{id}/document', [PrescriptionController::class, 'document']);

    // The other three sheets the clinic prints and hands over: the statements
    // an owner signs (the GDPR information and consent, and the consents to
    // treatment, to anaesthesia and to euthanasia), an animal's clinical
    // history, and the report of one hospitalization — the stay with its
    // monitoring sheet, which the browser also draws as diagrams. Reads, all
    // three — a signed statement is paper the practice files, and nothing of
    // any of it is written here (App\Services\DocumentService).
    Route::get('/owners/{id}/statements', [DocumentController::class, 'statements']);
    Route::get('/patients/{id}/history', [DocumentController::class, 'history']);
    Route::get('/hospitalizations/{id}/report', [DocumentController::class, 'hospitalization']);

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
